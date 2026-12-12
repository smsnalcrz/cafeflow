<?php
/**
 * products_api.php - Product management API for CafeFlow POS.
 *
 * GET  -> List all products and distinct categories with cup sizes & raw-inventory stock states
 * POST -> Add, update, delete products or quick update stock (supports multipart/form-data with image upload)
 */
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/recipe_engine.php';

// RBAC: Only Baristas are authorized to access the Products management module
require_role('barista');

$pdo = db();

const UPLOADS_DIR = __DIR__ . '/../uploads/products/';
const ALLOWED_EXTS = ['jpg', 'jpeg', 'png', 'webp'];
const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp'];
const MAX_IMAGE_BYTES = 4 * 1024 * 1024; // 4MB (safely within Vercel 4.5MB serverless body limit)

// -----------------------------------------------------------------------------
// GET: Fetch products list
// -----------------------------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    release_session_lock();
    $rows = $pdo->query(
        'SELECT p.product_id, p.name, p.category, p.price, p.image_url,
                p.stock_quantity, p.track_stock, p.has_sizes, p.price_12oz, p.price_16oz, p.price_22oz,
                p.linked_inventory_id, p.deduction_amount,
                i.name AS linked_inventory_name, i.current_stock, i.restock_threshold, i.unit_measure
           FROM menu_products p
           LEFT JOIN inventory i ON i.item_id = p.linked_inventory_id
          ORDER BY p.category ASC, p.name ASC'
    )->fetchAll();

    // Fetch multi-ingredient linkages if present
    $allIngs = $pdo->query(
        'SELECT pi.product_id, pi.item_id, pi.deduction_amount,
                i.name AS item_name, i.current_stock, i.unit_measure, i.restock_threshold
           FROM product_ingredients pi
           JOIN inventory i ON i.item_id = pi.item_id
          ORDER BY pi.id ASC'
    )->fetchAll();
    $ingsByProd = [];
    $rawIngsByProd = [];
    foreach ($allIngs as $ing) {
        $ingsByProd[$ing['product_id']][] = [
            'item_id'           => (int) $ing['item_id'],
            'name'              => $ing['item_name'],
            'current_stock'     => (float) $ing['current_stock'],
            'unit_measure'      => $ing['unit_measure'],
            'restock_threshold' => (float) $ing['restock_threshold'],
            'deduction_amount'  => (float) $ing['deduction_amount'],
        ];
        $rawIngsByProd[(int) $ing['product_id']][] = [
            'item_id'          => (int) $ing['item_id'],
            'deduction_amount' => (float) $ing['deduction_amount'],
            'name'             => $ing['item_name'],
            'unit_measure'     => $ing['unit_measure'],
            'current_stock'    => (float) $ing['current_stock'],
        ];
    }

    // Preload inventory stock map once to avoid N+1 queries during stock evaluation
    $invStockRows = $pdo->query('SELECT item_id, current_stock, restock_threshold FROM inventory')->fetchAll();
    $invItemMap = [];
    foreach ($invStockRows as $invRow) {
        $invItemMap[(int) $invRow['item_id']] = $invRow;
    }

    // Fetch size-specific prices
    $spRows = $pdo->query('SELECT product_id, size_code, size_label, size_oz, price FROM product_size_prices ORDER BY size_oz ASC, id ASC')->fetchAll();
    $sizesByProd = [];
    foreach ($spRows as $sp) {
        $label = $sp['size_label'];
        if ($sp['size_code'] === '16oz' && ($label === 'Large' || empty($label))) {
            $label = 'Tall';
        }
        $isHot = str_contains(strtolower($label ?? ''), 'hot') || str_contains(strtolower($sp['size_code'] ?? ''), 'hot') || (int)$sp['size_oz'] === 12;
        $temp = $isHot ? 'Hot' : 'Cold';
        $sizesByProd[(int) $sp['product_id']][] = [
            'code'  => $sp['size_code'],
            'label' => $label,
            'oz'    => (int) $sp['size_oz'],
            'temp'  => $temp,
            'price' => (float) $sp['price'],
        ];
    }

    $products = [];
    $categorySet = [];

    foreach ($rows as $r) {
        $category = trim($r['category'] ?? '') !== '' ? trim($r['category']) : 'General';
        $categorySet[$category] = true;

        $pId = (int) $r['product_id'];
        $linkedIngredients = $ingsByProd[$pId] ?? [];
        $linkedIds = array_map(static fn($item) => $item['item_id'], $linkedIngredients);

        $sizes = $sizesByProd[$pId] ?? [];
        $isFood     = (bool) preg_match('/croffle|pastry|sandwich|snack|meal|dessert|bakery/i', $category);
        $isBeverage = !$isFood;
        $hasSizes   = !empty($sizes) ? true : (bool) ((int) ($r['has_sizes'] ?? ($isBeverage ? 1 : 0)));

        $isCoffee = (strtolower($category) === 'coffee');

        if (empty($sizes) && $hasSizes) {
            if ($isCoffee) {
                $p12 = $r['price_12oz'] !== null ? (float) $r['price_12oz'] : (float) $r['price'];
                $p16 = $r['price_16oz'] !== null ? (float) $r['price_16oz'] : (float) $r['price'];
                $sizes = [
                    ['code' => '12oz', 'label' => '12oz Hot', 'oz' => 12, 'temp' => 'Hot', 'price' => $p12],
                    ['code' => '16oz', 'label' => '16oz Cold', 'oz' => 16, 'temp' => 'Cold', 'price' => $p16],
                ];
            } else {
                $p16 = $r['price_16oz'] !== null ? (float) $r['price_16oz'] : (float) $r['price'];
                $p22 = $r['price_22oz'] !== null ? (float) $r['price_22oz'] : ($p16 + 20.0);
                $sizes = [
                    ['code' => '16oz', 'label' => '16oz Cold', 'oz' => 16, 'temp' => 'Cold', 'price' => $p16],
                    ['code' => '22oz', 'label' => '22oz Cold', 'oz' => 22, 'temp' => 'Cold', 'price' => $p22],
                ];
            }
        }

        // Always evaluate real-time stock state dynamically from preloaded raw inventory
        $evalRow = $r;
        $evalRow['preloaded_ingredients'] = $rawIngsByProd[$pId] ?? [];
        $state = evaluate_product_stock_state($evalRow, $pdo, $invItemMap);

        $firstIng = !empty($linkedIngredients) ? $linkedIngredients[0] : null;

        $products[] = [
            'product_id'            => (int) $r['product_id'],
            'name'                  => $r['name'],
            'category'              => $category,
            'price'                 => (float) $r['price'],
            'image_url'             => $r['image_url'],
            'stock_quantity'        => (float) ($r['stock_quantity'] ?? 0),
            'track_stock'           => 1, // Consistently tracked via raw inventory
            'has_sizes'             => $hasSizes,
            'price_12oz'            => $r['price_12oz'] !== null ? (float) $r['price_12oz'] : null,
            'price_16oz'            => $r['price_16oz'] !== null ? (float) $r['price_16oz'] : ($sizes[0]['price'] ?? (float) $r['price']),
            'price_22oz'            => $isCoffee ? null : ($r['price_22oz'] !== null ? (float) $r['price_22oz'] : ($sizes[1]['price'] ?? null)),
            'sizes'                 => $sizes,
            'linked_inventory_id'   => $r['linked_inventory_id'] !== null ? (int) $r['linked_inventory_id'] : ($firstIng ? $firstIng['item_id'] : null),
            'linked_inventory_name' => $r['linked_inventory_name'] ?? ($firstIng ? $firstIng['name'] : null),
            'deduction_amount'      => (float) ($r['deduction_amount'] ?? ($firstIng ? $firstIng['deduction_amount'] : 0)),
            'unit_measure'          => $r['unit_measure'] ?? ($firstIng ? $firstIng['unit_measure'] : 'pcs'),
            'stock_state'           => $state,
            'ingredients'           => $linkedIngredients,
            'linked_inventory_ids'  => $linkedIds,
        ];
    }

    $defaultCategories = ['Coffee', 'Milk Series', 'Milk Tea', 'Fruit Tea / Lemonade', 'Croffle Classic', 'Croffle Premium', 'Sandwich', 'Pastry', 'Snacks'];
    $allCategories = array_values(array_unique(array_merge($defaultCategories, array_keys($categorySet))));

    send_json([
        'success'    => true,
        'products'   => $products,
        'categories' => $allCategories,
    ]);
}

// -----------------------------------------------------------------------------
// POST: Add / Update / Delete / Quick stock
// -----------------------------------------------------------------------------
require_method('POST');

// Handle either multipart/form-data, urlencoded, or application/json
$isFormPost = !empty($_POST) || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/x-www-form-urlencoded');
if ($isFormPost) {
    $data = $_POST;
} else {
    $data = read_json();
}

$csrf = $data['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (!validate_csrf_token($csrf)) {
    fail(403, 'CSRF security token invalid or missing.');
}

$actionRaw = $data['action'] ?? '';
if (!is_string($actionRaw)) {
    fail(422, 'Invalid action.');
}
$action = trim($actionRaw);

function supabase_storage_config(): ?array
{
    $url = rtrim((string) env_value('SUPABASE_URL', ''), '/');
    $key = trim((string) env_value('SUPABASE_SERVICE_ROLE_KEY', ''));
    $bucket = trim((string) env_value('SUPABASE_STORAGE_BUCKET', 'product-images'), '/');
    if ($url === '' || $key === '' || $bucket === '') {
        return null;
    }
    return ['url' => $url, 'key' => $key, 'bucket' => $bucket];
}

function supabase_storage_headers(string $apiKey, array $extra = []): array
{
    $headers = [
        'apikey: ' . $apiKey,
        'User-Agent: CafeFlow-Server/1.0',
    ];
    // Supabase opaque sb_secret_/sb_publishable_ keys must NOT be passed as Bearer JWTs
    if (!str_starts_with($apiKey, 'sb_secret_') && !str_starts_with($apiKey, 'sb_publishable_')) {
        $headers[] = 'Authorization: Bearer ' . $apiKey;
    }
    foreach ($extra as $h) {
        $headers[] = $h;
    }
    return $headers;
}

function handle_image_upload(?array $file): ?string
{
    if (!$file || !isset($file['error']) || is_array($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        if ($file && isset($file['error']) && is_array($file['error'])) {
            fail(400, 'Invalid upload payload.');
        }
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        fail(400, 'Image upload failed. Error code: ' . $file['error']);
    }
    if ((int)($file['size'] ?? 0) > MAX_IMAGE_BYTES) {
        fail(400, 'Image file size must be 4MB or less.');
    }
    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        fail(400, 'Invalid uploaded file.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($tmpPath);
    if (!in_array($mime, ALLOWED_MIMES, true)) {
        fail(400, 'Invalid image format. Allowed formats: JPG, JPEG, PNG, WebP.');
    }
    if (@getimagesize($tmpPath) === false) {
        fail(400, 'Uploaded file is not a valid readable image.');
    }

    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if ($ext === 'jpeg') $ext = 'jpg';
    if (!in_array($ext, ALLOWED_EXTS, true)) {
        fail(400, 'Invalid image file extension. Allowed: .jpg, .png, .webp.');
    }

    $safeName = 'prod_' . bin2hex(random_bytes(6)) . '_' . time() . '.' . $ext;

    $sb = supabase_storage_config();
    if ($sb !== null) {
        if (!function_exists('curl_init')) {
            fail(500, 'cURL extension is required for Supabase Storage uploads.');
        }
        $bytes = @file_get_contents($tmpPath);
        if ($bytes === false) {
            fail(500, 'Failed to read uploaded image.');
        }
        $endpoint = "{$sb['url']}/storage/v1/object/{$sb['bucket']}/{$safeName}";
        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $bytes,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => supabase_storage_headers($sb['key'], [
                'Content-Type: ' . $mime,
                'x-upsert: true',
            ]),
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($httpCode < 200 || $httpCode >= 300) {
            error_log("[CafeFlow Supabase Storage Upload Error] HTTP {$httpCode} ({$curlErr}): " . (string) $resp);
            fail(500, 'Failed to upload product image to cloud storage.');
        }
        return "{$sb['url']}/storage/v1/object/public/{$sb['bucket']}/{$safeName}";
    }

    if (is_serverless_runtime()) {
        fail(500, 'Supabase Storage credentials (SUPABASE_URL, SUPABASE_SERVICE_ROLE_KEY) are not configured.');
    }

    if (!is_dir(UPLOADS_DIR) && !mkdir(UPLOADS_DIR, 0755, true) && !is_dir(UPLOADS_DIR)) {
        fail(500, 'Cannot create upload directory.');
    }

    $targetPath = UPLOADS_DIR . $safeName;

    if (!move_uploaded_file($tmpPath, $targetPath)) {
        fail(500, 'Failed to save uploaded image.');
    }

    return 'uploads/products/' . $safeName;
}

function parse_bool_flag(mixed $val): bool
{
    $parsed = cf_bool($val);
    return $parsed ?? false;
}

function parse_incoming_sizes(array $data, bool $isCoffee, bool $isBeverage): array
{
    if (!array_key_exists('sizes_json', $data) || $data['sizes_json'] === null || $data['sizes_json'] === '') {
        return [];
    }
    $raw = $data['sizes_json'];
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            fail(422, 'Invalid cup sizes JSON payload.');
        }
    } elseif (is_array($raw)) {
        $decoded = $raw;
    } else {
        fail(422, 'Invalid cup sizes format.');
    }

    if (!$isBeverage && !empty($decoded)) {
        fail(422, 'Food, pastry, and snack categories must use fixed pricing rather than beverage cup sizes.');
    }

    foreach ($decoded as $s) {
        if (!is_array($s)) {
            fail(422, 'All cup size entries must be valid objects.');
        }
        $ozVal = as_int($s['oz'] ?? null, 1, 128);
        if ($ozVal === null) {
            fail(422, 'Cup size oz must be a valid integer between 1 and 128.');
        }
        if ($isCoffee && !in_array($ozVal, [12, 16], true)) {
            fail(422, 'DK Cafe Coffee items exclusively use 12oz Hot and 16oz Cold (22oz is not permitted for Coffee).');
        }
        $sPrice = as_decimal($s['price'] ?? null, 0.00, 999999.99);
        if ($sPrice === null) {
            fail(422, 'All cup size prices must be valid amounts of 0.00 or more (up to 999,999.99).');
        }
    }
    return $decoded;
}

function insert_product_sizes(PDO $pdo, int $productId, bool $isCoffee, array $incomingSizes, ?string $price12oz, ?string $price16oz, ?string $price22oz): void
{
    $insSp = $pdo->prepare('INSERT INTO product_size_prices (product_id, size_code, size_label, size_oz, price) VALUES (?, ?, ?, ?, ?)');
    if (!empty($incomingSizes)) {
        $seen = [];
        foreach ($incomingSizes as $s) {
            if (!is_array($s)) {
                fail(422, 'Invalid cup size specification.');
            }
            $sOz = as_int($s['oz'] ?? 16, 1, 128);
            if ($sOz === null) {
                fail(422, 'Cup size oz must be a positive integer.');
            }
            $rawTemp = $s['temp'] ?? 'Cold';
            if (!is_string($rawTemp)) {
                fail(422, 'Invalid cup size temperature.');
            }
            $sTemp = trim($rawTemp);
            $rawCode = $s['code'] ?? ($sOz . 'oz' . (strtolower($sTemp) === 'hot' ? '_hot' : ''));
            $rawLabel = $s['label'] ?? ($sOz . 'oz ' . $sTemp);
            if (!is_string($rawCode) || !is_string($rawLabel)) {
                fail(422, 'Cup size code and label must be text strings.');
            }
            $sCode = trim($rawCode);
            $sLabel = trim($rawLabel);
            if ($sCode === '' || strlen($sCode) > 30 || $sLabel === '' || strlen($sLabel) > 50) {
                fail(422, 'Invalid cup size code (1-30 chars) or label (1-50 chars).');
            }
            $sPrice = as_decimal($s['price'] ?? null, 0.00, 999999.99);
            if ($sPrice === null) {
                fail(422, 'Invalid cup size price.');
            }
            $uniqKey = strtolower($sCode . '|' . $sLabel);
            if (isset($seen[$uniqKey])) {
                fail(422, "Duplicate cup size option '{$sLabel}'.");
            }
            $seen[$uniqKey] = true;
            $insSp->execute([$productId, $sCode, $sLabel, $sOz, $sPrice]);
        }
    } elseif ($isCoffee && $price12oz !== null && $price16oz !== null) {
        $insSp->execute([$productId, '12oz', '12oz Hot', 12, $price12oz]);
        $insSp->execute([$productId, '16oz', '16oz Cold', 16, $price16oz]);
    } elseif (!$isCoffee && $price16oz !== null && $price22oz !== null) {
        $insSp->execute([$productId, '16oz', 'Tall', 16, $price16oz]);
        $insSp->execute([$productId, '22oz', 'Grande', 22, $price22oz]);
    }
}

function safe_delete_image(?string $url): void
{
    if (!$url) return;

    $sb = supabase_storage_config();
    if ($sb !== null && function_exists('curl_init')) {
        $publicPrefix = "{$sb['url']}/storage/v1/object/public/{$sb['bucket']}/";
        if (str_starts_with($url, $publicPrefix)) {
            $objectName = ltrim(substr($url, strlen($publicPrefix)), '/');
            if ($objectName !== '' && !str_contains($objectName, '..')) {
                $endpoint = "{$sb['url']}/storage/v1/object/{$sb['bucket']}/{$objectName}";
                $ch = curl_init($endpoint);
                curl_setopt_array($ch, [
                    CURLOPT_CUSTOMREQUEST  => 'DELETE',
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 10,
                    CURLOPT_HTTPHEADER     => supabase_storage_headers($sb['key']),
                ]);
                @curl_exec($ch);
                curl_close($ch);
            }
            return;
        }
    }

    $filename = basename($url);
    if ($filename === '' || $filename === '.' || $filename === '..') return;
    $fullPath = UPLOADS_DIR . $filename;
    $realUploads = realpath(UPLOADS_DIR);
    $realFile = realpath($fullPath);
    if ($realFile && $realUploads && str_starts_with($realFile, $realUploads) && is_file($realFile)) {
        @unlink($realFile);
    }
}

function parse_incoming_ingredients(array $data): array
{
    $res = []; // item_id => deduction_amount (decimal string)
    if (array_key_exists('ingredients_json', $data) && $data['ingredients_json'] !== null && $data['ingredients_json'] !== '') {
        $raw = $data['ingredients_json'];
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                fail(422, 'Invalid ingredients JSON payload.');
            }
        } elseif (is_array($raw)) {
            $decoded = $raw;
        } else {
            fail(422, 'Invalid ingredients format.');
        }

        foreach ($decoded as $it) {
            if (!is_array($it)) {
                fail(422, 'Each ingredient entry must be a valid object.');
            }
            $itemId = as_int($it['item_id'] ?? null, 1, 2147483647);
            if ($itemId === null) {
                fail(422, 'Invalid ingredient item ID.');
            }
            if (isset($res[$itemId])) {
                fail(422, "Duplicate ingredient supply ID #{$itemId} is not allowed.");
            }
            $deduct = as_decimal($it['deduction_amount'] ?? null, 0.01, 999999.99);
            if ($deduct === null) {
                fail(422, 'Ingredient deduction amount must be greater than 0 (up to 999,999.99).');
            }
            $res[$itemId] = $deduct;
        }
    } elseif (isset($data['linked_inventory_ids'])) {
        if (!is_array($data['linked_inventory_ids'])) {
            fail(422, 'Invalid linked_inventory_ids list.');
        }
        foreach ($data['linked_inventory_ids'] as $id) {
            $itemId = as_int($id, 1, 2147483647);
            if ($itemId === null) {
                fail(422, 'Invalid linked inventory ID.');
            }
            if (isset($res[$itemId])) {
                fail(422, 'Duplicate ingredient entries are not allowed.');
            }
            $res[$itemId] = '1.00';
        }
    } elseif (isset($data['linked_inventory_id']) && $data['linked_inventory_id'] !== '' && $data['linked_inventory_id'] !== null) {
        $itemId = as_int($data['linked_inventory_id'], 1, 2147483647);
        if ($itemId === null) {
            fail(422, 'Invalid linked inventory ID.');
        }
        $deduct = as_decimal($data['deduction_amount'] ?? 1, 0.01, 999999.99);
        if ($deduct === null) {
            fail(422, 'Ingredient deduction amount must be greater than 0.');
        }
        $res[$itemId] = $deduct;
    }
    return $res;
}

function verify_product_ingredient_ids_exist(PDO $pdo, array $incomingIngs): void
{
    if (empty($incomingIngs)) {
        return;
    }
    $ids = array_keys($incomingIngs);
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT item_id FROM inventory WHERE item_id IN ($marks)");
    $st->execute($ids);
    $found = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $missing = array_diff($ids, $found);
    if (!empty($missing)) {
        fail(422, 'Referenced raw supply ID #' . reset($missing) . ' does not exist in inventory.');
    }
}

switch (true) {
    case $action === 'add':
        $rawName = cf_str($data['name'] ?? null);
        $rawCat  = array_key_exists('category', $data) ? cf_str($data['category']) : 'Coffee';
        $name    = $rawName !== null ? trim($rawName) : '';
        $category = $rawCat !== null ? trim($rawCat) : '';
        if ($name === '' || strlen($name) > 100) {
            fail(422, 'Product name is required (1 to 100 characters).');
        }
        if ($category === '' || strlen($category) > 50) {
            fail(422, 'Product category is required (1 to 50 characters).');
        }

        $price    = as_decimal($data['price'] ?? null, 0.00, 999999.99);
        $stock    = as_decimal($data['stock_quantity'] ?? 0, 0.00, 999999.99);
        if ($stock === null) {
            fail(422, 'Invalid stock quantity.');
        }
        $track    = 1; // Always tracked via raw inventory

        $isBeverage = is_beverage_category($category);
        $hasSizes   = isset($data['has_sizes']) ? (int) parse_bool_flag($data['has_sizes']) : ($isBeverage ? 1 : 0);
        if (!$isBeverage && $hasSizes === 1) {
            fail(422, 'Food, pastry, and snack categories must use fixed pricing rather than beverage cup sizes.');
        }
        $isCoffee   = (strtolower($category) === 'coffee');
        $price12oz  = as_decimal($data['price_12oz'] ?? null, 0.00, 999999.99);
        $price16oz  = as_decimal($data['price_16oz'] ?? null, 0.00, 999999.99);
        $price22oz  = as_decimal($data['price_22oz'] ?? null, 0.00, 999999.99);

        $incomingSizes = parse_incoming_sizes($data, $isCoffee, $isBeverage);

        if ($hasSizes && !empty($incomingSizes)) {
            $minPrice = null;
            $price12oz = null;
            $price16oz = null;
            $price22oz = null;
            foreach ($incomingSizes as $s) {
                $pVal = as_decimal($s['price'] ?? null, 0.00, 999999.99);
                $ozVal = as_int($s['oz'] ?? 0, 1, 128);
                if ($minPrice === null || (float)$pVal < (float)$minPrice) {
                    $minPrice = $pVal;
                }
                if ($ozVal === 12 && $price12oz === null) $price12oz = $pVal;
                if ($ozVal === 16 && $price16oz === null) $price16oz = $pVal;
                if ($ozVal === 22 && $price22oz === null) $price22oz = $pVal;
            }
            $price = $minPrice ?? '0.00';
        } elseif ($hasSizes) {
            if ($isCoffee) {
                $price22oz = null;
                if ($price12oz === null && $price !== null) $price12oz = $price;
                if ($price16oz === null && $price12oz !== null) $price16oz = $price12oz;
                if ($price === null && $price12oz !== null) $price = $price12oz;
            } else {
                $price12oz = null;
                if ($price16oz === null && $price !== null) $price16oz = $price;
                if ($price22oz === null && $price16oz !== null) $price22oz = number_format((float) $price16oz + 20.0, 2, '.', '');
                if ($price === null && $price16oz !== null) $price = $price16oz;
            }
        }

        if ($price === null && !$hasSizes) {
            fail(422, 'Price must be a valid amount of 0.00 or more (up to 999,999.99).');
        }
        if ($hasSizes && empty($incomingSizes)) {
            if ($isCoffee && ($price12oz === null || $price16oz === null)) {
                fail(422, 'Both 12oz (Hot) and 16oz (Cold) prices must be valid amounts of 0.00 or more.');
            }
            if (!$isCoffee && ($price16oz === null || $price22oz === null)) {
                fail(422, 'Both 16oz and 22oz prices must be valid amounts of 0.00 or more.');
            }
        }

        // Handle ingredients and fallback link
        $incomingIngs  = parse_incoming_ingredients($data);
        verify_product_ingredient_ids_exist($pdo, $incomingIngs);
        $primaryInvId  = !empty($incomingIngs) ? array_key_first($incomingIngs) : null;
        $primaryDeduct = $primaryInvId !== null ? $incomingIngs[$primaryInvId] : '0.00';

        // Handle image upload
        $imageUrl = handle_image_upload($_FILES['image'] ?? null);

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO menu_products (name, category, price, image_url, stock_quantity, track_stock, has_sizes, price_12oz, price_16oz, price_22oz, linked_inventory_id, deduction_amount)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $name,
                $category,
                $price ?? ($isCoffee ? $price12oz : $price16oz),
                $imageUrl,
                $stock ?? '0.00',
                $track,
                $hasSizes,
                $price12oz,
                $price16oz,
                $price22oz,
                $primaryInvId,
                $primaryDeduct ?? '0.00'
            ]);

            $newId = db_last_insert_id($pdo, 'menu_products', 'product_id');

            // Save cup size records in product_size_prices
            if ($hasSizes) {
                insert_product_sizes($pdo, $newId, $isCoffee, $incomingSizes, $price12oz, $price16oz, $price22oz);
            }

            // Save linked ingredients
            if (!empty($incomingIngs)) {
                $insIng = $pdo->prepare('INSERT INTO product_ingredients (product_id, item_id, deduction_amount) VALUES (?, ?, ?)');
                foreach ($incomingIngs as $itemId => $amt) {
                    $insIng->execute([$newId, $itemId, $amt]);
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            safe_delete_image($imageUrl);
            if ($e instanceof ApiError) throw $e;
            fail(422, 'Failed to save product: verify ingredient IDs and cup size options.');
        }

        audit_log(
            'catalog',
            'product_create',
            "Added new menu product: {$name} ({$category})",
            'menu_product',
            (string)$newId,
            ['name' => $name, 'category' => $category, 'price' => $price, 'has_sizes' => $hasSizes],
            $pdo
        );

        send_json([
            'success'    => true,
            'message'    => 'Product created successfully.',
            'product_id' => $newId,
        ], 201);
        break;

    case $action === 'update':
        $productId = as_int($data['product_id'] ?? null, 1, 4294967295);
        if ($productId === null) {
            fail(422, 'Invalid product ID.');
        }

        // Find existing product
        $st = $pdo->prepare('SELECT * FROM menu_products WHERE product_id = ?');
        $st->execute([$productId]);
        $existing = $st->fetch();
        if (!$existing) {
            fail(404, 'Product not found.');
        }

        $rawName = array_key_exists('name', $data) ? cf_str($data['name']) : (string)$existing['name'];
        $rawCat  = array_key_exists('category', $data) ? cf_str($data['category']) : (string)$existing['category'];
        $name    = $rawName !== null ? trim($rawName) : '';
        $category = $rawCat !== null ? trim($rawCat) : '';
        if ($name === '' || strlen($name) > 100) {
            fail(422, 'Product name is required (1 to 100 characters).');
        }
        if ($category === '' || strlen($category) > 50) {
            fail(422, 'Product category is required (1 to 50 characters).');
        }

        $price    = as_decimal($data['price'] ?? $existing['price'], 0.00, 999999.99);
        $stock    = as_decimal($data['stock_quantity'] ?? $existing['stock_quantity'], 0.00, 999999.99);
        if ($stock === null) {
            fail(422, 'Invalid stock quantity.');
        }
        $track    = 1;

        $isBeverage = is_beverage_category($category);
        $hasSizes   = isset($data['has_sizes']) ? (int) parse_bool_flag($data['has_sizes']) : (int) ($existing['has_sizes'] ?? ($isBeverage ? 1 : 0));
        if (!$isBeverage && $hasSizes === 1) {
            fail(422, 'Food, pastry, and snack categories must use fixed pricing rather than beverage cup sizes.');
        }
        $isCoffee   = (strtolower($category) === 'coffee');
        $price12oz  = as_decimal($data['price_12oz'] ?? $existing['price_12oz'], 0.00, 999999.99);
        $price16oz  = as_decimal($data['price_16oz'] ?? $existing['price_16oz'], 0.00, 999999.99);
        $price22oz  = as_decimal($data['price_22oz'] ?? $existing['price_22oz'], 0.00, 999999.99);

        $incomingSizes = parse_incoming_sizes($data, $isCoffee, $isBeverage);

        if ($hasSizes && !empty($incomingSizes)) {
            $minPrice = null;
            $price12oz = null;
            $price16oz = null;
            $price22oz = null;
            foreach ($incomingSizes as $s) {
                $pVal = as_decimal($s['price'] ?? null, 0.00, 999999.99);
                $ozVal = as_int($s['oz'] ?? 0, 1, 128);
                if ($minPrice === null || (float)$pVal < (float)$minPrice) {
                    $minPrice = $pVal;
                }
                if ($ozVal === 12 && $price12oz === null) $price12oz = $pVal;
                if ($ozVal === 16 && $price16oz === null) $price16oz = $pVal;
                if ($ozVal === 22 && $price22oz === null) $price22oz = $pVal;
            }
            $price = $minPrice ?? '0.00';
        } elseif ($hasSizes) {
            if ($isCoffee) {
                $price22oz = null;
                if ($price12oz === null && $price !== null) $price12oz = $price;
                if ($price16oz === null && $price12oz !== null) $price16oz = $price12oz;
                if ($price === null && $price12oz !== null) $price = $price12oz;
            } else {
                $price12oz = null;
                if ($price16oz === null && $price !== null) $price16oz = $price;
                if ($price22oz === null && $price16oz !== null) $price22oz = number_format((float) $price16oz + 20.0, 2, '.', '');
                if ($price === null && $price16oz !== null) $price = $price16oz;
            }
        }

        if ($price === null && !$hasSizes) {
            fail(422, 'Price must be a valid amount of 0.00 or more (up to 999,999.99).');
        }
        if ($hasSizes && empty($incomingSizes)) {
            if ($isCoffee && ($price12oz === null || $price16oz === null)) {
                fail(422, 'Both 12oz (Hot) and 16oz (Cold) prices must be valid amounts of 0.00 or more.');
            }
            if (!$isCoffee && ($price16oz === null || $price22oz === null)) {
                fail(422, 'Both 16oz and 22oz prices must be valid amounts of 0.00 or more.');
            }
        }

        // Handle ingredients update
        $hasIngsParam = array_key_exists('ingredients_json', $data) || array_key_exists('linked_inventory_id', $data) || array_key_exists('linked_inventory_ids', $data);
        if ($hasIngsParam) {
            $incomingIngs  = parse_incoming_ingredients($data);
            verify_product_ingredient_ids_exist($pdo, $incomingIngs);
            $primaryInvId  = !empty($incomingIngs) ? array_key_first($incomingIngs) : null;
            $primaryDeduct = $primaryInvId !== null && isset($incomingIngs[$primaryInvId]) ? $incomingIngs[$primaryInvId] : '0.00';
        } else {
            $primaryInvId  = $existing['linked_inventory_id'];
            $primaryDeduct = $existing['deduction_amount'];
            $incomingIngs  = null;
        }

        $imageUrl = $existing['image_url'];
        $imageToDeleteAfterCommit = null;
        $newUploaded = handle_image_upload($_FILES['image'] ?? null);
        if ($newUploaded !== null) {
            $imageToDeleteAfterCommit = $existing['image_url'];
            $imageUrl = $newUploaded;
        } elseif (isset($data['remove_image']) && cf_bool($data['remove_image']) === true) {
            $imageToDeleteAfterCommit = $existing['image_url'];
            $imageUrl = null;
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'UPDATE menu_products
                    SET name = ?, category = ?, price = ?, image_url = ?,
                        stock_quantity = ?, track_stock = ?, has_sizes = ?, price_12oz = ?, price_16oz = ?, price_22oz = ?,
                        linked_inventory_id = ?, deduction_amount = ?
                  WHERE product_id = ?'
            );
            $stmt->execute([
                $name,
                $category,
                $price ?? ($isCoffee ? $price12oz : $price16oz),
                $imageUrl,
                $stock ?? '0.00',
                $track,
                $hasSizes,
                $price12oz,
                $price16oz,
                $price22oz,
                $primaryInvId,
                $primaryDeduct ?? '0.00',
                $productId
            ]);

            // Sync product_size_prices table
            $pdo->prepare('DELETE FROM product_size_prices WHERE product_id = ?')->execute([$productId]);
            if ($hasSizes) {
                insert_product_sizes($pdo, $productId, $isCoffee, $incomingSizes, $price12oz, $price16oz, $price22oz);
            }

            if ($incomingIngs !== null) {
                $pdo->prepare('DELETE FROM product_ingredients WHERE product_id = ?')->execute([$productId]);
                if (!empty($incomingIngs)) {
                    $insIng = $pdo->prepare('INSERT INTO product_ingredients (product_id, item_id, deduction_amount) VALUES (?, ?, ?)');
                    foreach ($incomingIngs as $itemId => $amt) {
                        $insIng->execute([$productId, $itemId, $amt]);
                    }
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($newUploaded !== null) {
                safe_delete_image($newUploaded);
            }
            if ($e instanceof ApiError) throw $e;
            fail(422, 'Failed to update product: verify ingredient IDs and cup size options.');
        }

        if ($imageToDeleteAfterCommit !== null) {
            safe_delete_image($imageToDeleteAfterCommit);
        }

        audit_log(
            'catalog',
            'product_update',
            "Updated menu product: {$name} (#{$productId})",
            'menu_product',
            (string)$productId,
            ['name' => $name, 'category' => $category, 'price' => $price, 'has_sizes' => $hasSizes],
            $pdo
        );

        send_json([
            'success' => true,
            'message' => 'Product updated successfully.',
        ]);
        break;

    case $action === 'delete':
        $productId = as_int($data['product_id'] ?? null, 1, 4294967295);
        if ($productId === null) {
            fail(422, 'Invalid product ID.');
        }

        $st = $pdo->prepare('SELECT name, price, image_url FROM menu_products WHERE product_id = ?');
        $st->execute([$productId]);
        $row = $st->fetch();
        if (!$row) {
            fail(404, 'Product not found.');
        }

        $pdo->beginTransaction();
        try {
            // Preserve snapshot name and unit_price in past transactions before unlinking
            $pdo->prepare(
                'UPDATE transaction_items
                    SET product_name = COALESCE(product_name, ?),
                        unit_price   = CASE WHEN unit_price = 0 THEN ? ELSE unit_price END
                  WHERE product_id = ?'
            )->execute([$row['name'], $row['price'], $productId]);

            // Unlink from past transactions so deletion never violates foreign keys or destroys sales history
            $pdo->prepare('UPDATE transaction_items SET product_id = NULL WHERE product_id = ?')->execute([$productId]);

            $pdo->prepare('DELETE FROM menu_products WHERE product_id = ?')->execute([$productId]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fail(409, 'Failed to delete product cleanly.');
        }

        safe_delete_image($row['image_url']);

        audit_log(
            'catalog',
            'product_delete',
            "Deleted menu product: {$row['name']} (#{$productId})",
            'menu_product',
            (string)$productId,
            ['name' => $row['name']],
            $pdo
        );

        send_json([
            'success' => true,
            'message' => 'Product deleted successfully.',
        ]);
        break;

    case $action === 'update_stock':
        $productId = as_int($data['product_id'] ?? null, 1, 4294967295);
        $stock     = as_decimal($data['stock_quantity'] ?? null, 0.00, 999999.99);
        if ($productId === null || $stock === null) {
            fail(422, 'Invalid product ID or stock quantity.');
        }

        $upd = $pdo->prepare('UPDATE menu_products SET stock_quantity = ? WHERE product_id = ?');
        $upd->execute([$stock, $productId]);
        if ($upd->rowCount() === 0) {
            $chk = $pdo->prepare('SELECT 1 FROM menu_products WHERE product_id = ?');
            $chk->execute([$productId]);
            if (!$chk->fetchColumn()) {
                fail(404, 'Product not found.');
            }
        }

        send_json([
            'success' => true,
            'message' => 'Stock updated.',
        ]);
        break;

    default:
        fail(422, 'Unknown action.');
}
