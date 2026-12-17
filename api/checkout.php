<?php

/**

 * POST checkout.php

 * Body: {

 *   "payment_method": "Cash"|"GCash",

 *   "items": [

 *     { "product_id": 1, "quantity": 1, "size_code": "16oz", "size_label": "Large", "size_oz": 16 },

 *     { "product_id": 1, "quantity": 2, "size_code": "22oz", "size_label": "Grande", "size_oz": 22 }

 *   ],

 *   "amount_paid": 430.00

 * }

 *

 * Creates a Pending transaction plus its receipt lines with cup-size-specific pricing.

 * Checks raw inventory sufficiency before order entry.

 */

require_once __DIR__ . '/../core/db.php';

require_once __DIR__ . '/../core/auth.php';

require_once __DIR__ . '/../core/recipe_engine.php';



// RBAC: Only Baristas are authorized to process orders and POS transactions

$user = require_role('barista');

$cashierId = (int) $user['user_id'];



require_method('POST');

$body = read_json();



$csrf = $body['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);

if (!validate_csrf_token($csrf)) {

    fail(403, 'CSRF security token invalid or missing.');

}

// Release PHP file-session lock early so concurrent requests do not serialize at session_start()
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}



$method = $body['payment_method'] ?? null;
if (!in_array($method, ['Cash', 'GCash'], true)) {
    fail(422, 'Choose Cash or GCash.');
}

$pdo = db();

$tsCol = db_qi($pdo, 'timestamp');
$idempotencyKey = null;
if (array_key_exists('idempotency_key', $body) && $body['idempotency_key'] !== null) {
    $rawKey = cf_str($body['idempotency_key']);
    if ($rawKey === null) {
        fail(422, 'Invalid idempotency key format.');
    }
    $trimmedKey = trim($rawKey);
    if ($trimmedKey !== '') {
        if (strlen($trimmedKey) > 64 || !preg_match('/^[A-Za-z0-9_\-]+$/', $trimmedKey)) {
            fail(422, 'Invalid idempotency key format.');
        }
        $idempotencyKey = $trimmedKey;
    }
}
if ($idempotencyKey !== null) {
    // Validated; replay & payload parity check executes after request payload parsing and before stock checks.
}



$rawItems = $body['items'] ?? null;

if (!is_array($rawItems) || $rawItems === [] || count($rawItems) > 50) {

    fail(422, 'The cart is empty.');

}



// Group cart items by product_id + size_code so multiple cup sizes of the same product are preserved.

$wanted = []; // key => [ 'product_id' => int, 'quantity' => int, 'size_code' => ?string, 'size_label' => ?string, 'size_oz' => ?int ]

foreach ($rawItems as $row) {

    if (!is_array($row)) {

        fail(422, 'Invalid cart item.');

    }

    $productId = as_int($row['product_id'] ?? null, 1, 4294967295);

    $quantity  = as_int($row['quantity'] ?? null, 1, 99);

    if ($productId === null || $quantity === null) {

        fail(422, 'Invalid cart item.');

    }



    $sizeCode = isset($row['size_code']) && is_string($row['size_code']) ? substr(trim($row['size_code']), 0, 30) : null;

    $sizeLabel = isset($row['size_label']) && is_string($row['size_label']) ? substr(trim($row['size_label']), 0, 50) : null;

    $sizeOz = as_int($row['size_oz'] ?? null, 1, 128);



    $groupSize = ($sizeCode !== null && $sizeCode !== '') ? strtolower($sizeCode) : ($sizeOz ? ($sizeOz . 'oz') : 'default');
    $groupLabel = ($sizeLabel !== null && $sizeLabel !== '') ? strtolower($sizeLabel) : '';
    $key = $productId . ':' . $groupSize . ':' . $groupLabel;

    if (!isset($wanted[$key])) {

        $wanted[$key] = [

            'product_id' => $productId,

            'quantity'   => $quantity,

            'size_code'  => $sizeCode,

            'size_label' => $sizeLabel,

            'size_oz'    => $sizeOz,

        ];

    } else {

        $wanted[$key]['quantity'] += $quantity;

    }



    if ($wanted[$key]['quantity'] > 99) {

        fail(422, 'Quantity too large for one item.');

    }

}



$pdo = db();

$productIds = array_values(array_unique(array_column($wanted, 'product_id')));

$marks = implode(',', array_fill(0, count($productIds), '?'));



$stmt = $pdo->prepare("SELECT product_id, name, category, price, has_sizes, price_12oz, price_16oz, price_22oz FROM menu_products WHERE product_id IN ($marks)");

$stmt->execute($productIds);

$productRows = $stmt->fetchAll();

$productsMap = [];

foreach ($productRows as $pr) {

    $productsMap[$pr['product_id']] = $pr;

}



if (count($productsMap) !== count($productIds)) {

    fail(422, 'An item in the cart is no longer on the menu. Please refresh.');

}



// Fetch any size-specific prices defined in product_size_prices

$spStmt = $pdo->prepare("SELECT product_id, size_code, size_label, size_oz, price FROM product_size_prices WHERE product_id IN ($marks)");

$spStmt->execute($productIds);

$sizePrices = $spStmt->fetchAll();

$sizePriceMap = []; // [product_id][size_code] => row and [product_id][size_code|size_label] => row
$prodSizesList = []; // [product_id] => [['code'=>..., 'label'=>..., 'oz'=>..., 'price'=>...], ...]

foreach ($sizePrices as $sp) {

    $pId = (int) $sp['product_id'];
    $rowInfo = [
        'code'  => (string)$sp['size_code'],
        'label' => (string)($sp['size_label'] ?? ''),
        'oz'    => (int)$sp['size_oz'],
        'price' => (float)$sp['price'],
    ];
    $prodSizesList[$pId][] = $rowInfo;

    $sizePriceMap[$pId][strtolower($sp['size_code'])] = $rowInfo;

    $sizePriceMap[$pId][strtolower($sp['size_code']) . '|' . strtolower((string)($sp['size_label'] ?? ''))] = $rowInfo;

    if (!empty($sp['size_label'])) {
        $sizePriceMap[$pId]['lbl|' . strtolower((string)$sp['size_label'])] = $rowInfo;
    }

}

// Catalog price & size resolution completed above; stock availability check deferred until after idempotency replay.



// Calculate total cents and verify inventory availability

$totalCents = 0;

$orderLines = [];

$aggregatedConsumption = []; // item_id => ['name' => ..., 'amount' => ..., 'unit' => ...]



foreach ($wanted as $item) {

    $pId = $item['product_id'];

    $prod = $productsMap[$pId];

    $qty = $item['quantity'];

    $sCode = $item['size_code'];

    $sLabel = $item['size_label'];

    $sOz = $item['size_oz'];



    // Determine unit price dynamically based on cup size (Strict server-side validation)
    $unitPrice = null;
    $hasSizes = !empty($prod['has_sizes']);

    if ($hasSizes) {
        $lcCode = strtolower((string)($sCode ?? ''));
        $lcLabel = strtolower((string)($sLabel ?? ''));
        $isHotReq = str_contains($lcLabel, 'hot') || str_contains($lcCode, 'hot');
        $matchedRow = null;

        if ($lcCode !== '' && isset($sizePriceMap[$pId][$lcCode . '|' . $lcLabel])) {
            $matchedRow = $sizePriceMap[$pId][$lcCode . '|' . $lcLabel];
        } elseif ($lcLabel !== '' && isset($sizePriceMap[$pId]['lbl|' . $lcLabel])) {
            $matchedRow = $sizePriceMap[$pId]['lbl|' . $lcLabel];
        } elseif ($isHotReq && $sOz && isset($sizePriceMap[$pId][$sOz . 'oz_hot'])) {
            $matchedRow = $sizePriceMap[$pId][$sOz . 'oz_hot'];
        } elseif ($lcCode !== '' && isset($sizePriceMap[$pId][$lcCode])) {
            $matchedRow = $sizePriceMap[$pId][$lcCode];
        } elseif ($sOz && isset($sizePriceMap[$pId][$sOz . 'oz'])) {
            $matchedRow = $sizePriceMap[$pId][$sOz . 'oz'];
        }

        if ($matchedRow !== null) {
            $unitPrice = $matchedRow['price'];
            $sCode = $matchedRow['code'];
            if ($sLabel === null || $sLabel === '') {
                $sLabel = $matchedRow['label'];
            }
            if ($sOz === null) {
                $sOz = $matchedRow['oz'];
            }
        } elseif (($lcCode === '12oz' || $sOz === 12) && isset($prod['price_12oz']) && $prod['price_12oz'] !== null) {
            $unitPrice = (float) $prod['price_12oz'];
        } elseif (($lcCode === '16oz' || $sOz === 16) && isset($prod['price_16oz']) && $prod['price_16oz'] !== null) {
            $unitPrice = (float) $prod['price_16oz'];
        } elseif (($lcCode === '22oz' || $sOz === 22) && isset($prod['price_22oz']) && $prod['price_22oz'] !== null) {
            $unitPrice = (float) $prod['price_22oz'];
        }

        if ($unitPrice === null) {
            $badSize = $sCode ?: ($sLabel ?: ($sOz ? "{$sOz}oz" : 'unspecified'));
            fail(422, "Invalid size variant '{$badSize}' for product \"{$prod['name']}\".");
        }
    } else {
        $unitPrice = (float) $prod['price'];
        $sCode = null;
        $sLabel = null;
        $sOz = null;
    }



    $lineCents = (int) round($unitPrice * 100) * $qty;

    $totalCents += $lineCents;



    // Build friendly item name with cup size

    $displayName = $prod['name'];

    if ($sLabel && $sOz) {

        $displayName .= " ($sLabel - {$sOz}oz)";

    } elseif ($sLabel) {

        $displayName .= " ($sLabel)";

    }



    $orderLines[] = [

        'product_id'   => $pId,

        'product_name' => $displayName,

        'quantity'     => $qty,

        'unit_price'   => number_format($unitPrice, 2, '.', ''),

        'size_code'    => $sCode,

        'size_label'   => $sLabel,

        'size_oz'      => $sOz,

    ];



    // Compute required raw materials for this item

    $itemCons = calculate_product_consumption($prod, $sCode, $qty, $pdo, $sLabel);

    foreach ($itemCons as $c) {

        $cId = $c['item_id'];

        if (!isset($aggregatedConsumption[$cId])) {

            $aggregatedConsumption[$cId] = [

                'name'   => $c['name'],

                'unit'   => $c['unit'],

                'amount' => 0.0,

            ];

        }

        $aggregatedConsumption[$cId]['amount'] += (float) $c['amount'];

    }

}



// Check if raw inventory has sufficient stock before accepting order (after idempotency check)



// -----------------------------------------------------------------------------

// Financial Calculation Engine: Subtotal, VAT, and Philippine Senior/PWD Discounts

// -----------------------------------------------------------------------------

$subtotal = round($totalCents / 100, 2);

$rawDiscountType = $body['discount_type'] ?? 'none';
if (!is_string($rawDiscountType)) {
    fail(422, 'Invalid discount type.');
}
$discountType = strtolower(trim($rawDiscountType));
if (!in_array($discountType, ['none', 'senior_pwd', 'custom_percent', 'custom_fixed'], true)) {
    fail(422, 'Unsupported discount type.');
}

$discountIdNo = null;

$discountReason = null;

$discountRate = 0.00;

$discount = 0.00;

$tax = 0.00;

$total = $subtotal;



if ($discountType === 'senior_pwd') {
    // Senior Citizen (RA 9994) & PWD (RA 10754) 20% Discount
    $rawIdNum = cf_str($body['discount_id_no'] ?? null);
    $idNum = $rawIdNum !== null ? trim($rawIdNum) : '';
    if ($idNum === '' || cf_str_len($idNum) < 3) {
        fail(422, 'Senior Citizen / PWD ID or Booklet Number (minimum 3 characters) is required to avail the 20% discount.');
    }
    if (strlen($idNum) > 100) {
        fail(422, 'Senior Citizen / PWD ID or Booklet Number must not exceed 100 characters.');
    }
    $discountIdNo = $idNum;
    $discountReason = 'Senior Citizen / PWD Discount (20%)';
    $discountRate = 20.00;

    // Direct 20% discount on gross subtotal (No VAT)
    $discount = round($subtotal * 0.20, 2);
    $tax = 0.00; // No VAT
    $total = round($subtotal - $discount, 2);
} elseif ($discountType === 'custom_percent') {
    $rate = as_decimal($body['discount_rate'] ?? null, 1.0, 50.0);
    if ($rate === null) {
        fail(422, 'Promotional discount percentage must be between 1% and 50%.');
    }
    $rawDiscReason = $body['discount_reason'] ?? 'Promotional Discount';
    if (!is_string($rawDiscReason)) {
        fail(422, 'Invalid discount reason.');
    }
    $cleanDiscReason = trim($rawDiscReason);
    if (strlen($cleanDiscReason) > 255) {
        fail(422, 'Discount reason must not exceed 255 characters.');
    }
    $discountRate = (float)$rate;
    $discount = round($subtotal * ($discountRate / 100), 2);
    $discountedBase = max(0, $subtotal - $discount);
    $tax = 0.00; // No VAT
    $total = round($discountedBase, 2);
    $discountReason = $cleanDiscReason !== '' ? $cleanDiscReason : 'Promotional Discount';
} elseif ($discountType === 'custom_fixed') {
    if ($subtotal <= 0.0) {
        fail(422, 'Order subtotal must be greater than ₱0.00 to apply a fixed discount.');
    }
    $maxFixed = in_array(strtolower($user['role'] ?? ''), ['manager', 'admin'], true)
        ? $subtotal
        : round($subtotal * 0.50, 2);
    $fixedAmt = as_decimal($body['discount_amount'] ?? null, 0.01, max(0.01, $maxFixed));
    if ($fixedAmt === null) {
        fail(422, in_array(strtolower($user['role'] ?? ''), ['manager', 'admin'], true)
            ? 'Promotional discount amount must be greater than 0 and not exceed order subtotal.'
            : 'Cashier fixed discount cannot exceed 50% of order subtotal without manager authorization.');
    }
    $rawDiscReason = $body['discount_reason'] ?? 'Fixed Discount Voucher';
    if (!is_string($rawDiscReason)) {
        fail(422, 'Invalid discount reason.');
    }
    $cleanDiscReason = trim($rawDiscReason);
    if (strlen($cleanDiscReason) > 255) {
        fail(422, 'Discount reason must not exceed 255 characters.');
    }
    $discount = (float)$fixedAmt;
    $discountRate = $subtotal > 0 ? round(($discount / $subtotal) * 100, 2) : 0.00;
    $discountedBase = max(0, $subtotal - $discount);
    $tax = 0.00; // No VAT
    $total = round($discountedBase, 2);
    $discountReason = $cleanDiscReason !== '' ? $cleanDiscReason : 'Fixed Discount Voucher';
} else {
    $discountType = 'none';
    $discount = 0.00;
    $discountRate = 0.00;
    $tax = 0.00; // No VAT
    $total = $subtotal;
}



// -----------------------------------------------------------------------------

// Payment Validation & Anti-Underpayment Safeguards

// -----------------------------------------------------------------------------

$referenceNumber = null;

if ($method === 'Cash') {

    $amountPaidInput = as_decimal($body['amount_paid'] ?? null, 0, 9999999.99);

    if ($amountPaidInput === null) {

        fail(422, 'Please enter a valid cash amount tendered (₱0.00 to ₱9,999,999.99, up to 2 decimals).');

    }

    $amountPaid = (float)$amountPaidInput;

    if ($amountPaid < (float)$total) {

        fail(422, sprintf(

            'Insufficient payment amount: Order total is ₱%s, but only ₱%s was tendered (short by ₱%s).',

            number_format($total, 2),

            number_format($amountPaid, 2),

            number_format($total - $amountPaid, 2)

        ));

    }

    $changeDue = round($amountPaid - (float)$total, 2);

} elseif ($method === 'GCash') {
    $rawRef = $body['reference_number'] ?? null;
    if (!is_string($rawRef)) {
        fail(422, 'GCash Reference Number must be a 10-digit numeric string (letters, decimals, and scientific notation are not allowed).');
    }
    $ref = trim($rawRef);
    if (!preg_match('/^[0-9]{10}$/', $ref)) {
        fail(422, 'A valid GCash Reference Number (exactly 10 numeric digits) is required for GCash transactions.');
    }
    $referenceNumber = $ref;
    $amountPaid = (float)$total;
    $changeDue = 0.00;
} else {
    fail(422, 'Unsupported payment method.');
}

/**
 * Checks whether the DB-level unique index uq_tx_active_ref is present on `transactions`.
 * When absent (e.g. unmigrated DB or failed migration), callers retain FOR UPDATE locking.
 */
function cf_checkout_has_active_ref_index(PDO $pdo): bool
{
    try {
        if (db_is_pgsql($pdo)) {
            $stmt = $pdo->query("SELECT 1 FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'transactions' AND indexname = 'uq_tx_active_ref' LIMIT 1");
            return (bool) $stmt->fetchColumn();
        }
        $stmt = $pdo->query("SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'transactions' AND index_name = 'uq_tx_active_ref' LIMIT 1");
        return (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function cf_checkout_normalize_lines(array $lines): array
{
    $norm = [];
    foreach ($lines as $l) {
        $norm[] = sprintf(
            '%d:%d:%s:%s:%d',
            (int) ($l['product_id'] ?? 0),
            (int) ($l['quantity'] ?? 0),
            strtolower((string) ($l['size_code'] ?? '')),
            strtolower((string) ($l['size_label'] ?? '')),
            (int) ($l['size_oz'] ?? 0)
        );
    }
    sort($norm);
    return $norm;
}

function cf_checkout_payload_matches(
    array $existingTx,
    array $txLines,
    array $orderLines,
    string $method,
    ?string $referenceNumber,
    float $amountPaid,
    string $discountType,
    float $discountRate,
    ?string $discountIdNo,
    float $discount
): bool {
    if (($existingTx['payment_method'] ?? '') !== $method) {
        return false;
    }
    if (($existingTx['reference_number'] ?? null) !== $referenceNumber) {
        return false;
    }
    if ($method === 'Cash' && abs((float) ($existingTx['amount_paid'] ?? 0) - $amountPaid) >= 0.005) {
        return false;
    }
    $storedDiscType = strtolower((string) ($existingTx['discount_type'] ?? 'none'));
    if ($storedDiscType !== $discountType) {
        return false;
    }
    if ($discountType === 'senior_pwd' && ($existingTx['discount_id_no'] ?? null) !== $discountIdNo) {
        return false;
    }
    if ($discountType === 'custom_percent' && abs((float) ($existingTx['discount_rate'] ?? 0) - $discountRate) >= 0.005) {
        return false;
    }
    if ($discountType === 'custom_fixed' && abs((float) ($existingTx['discount'] ?? 0) - $discount) >= 0.005) {
        return false;
    }
    return cf_checkout_normalize_lines($txLines) === cf_checkout_normalize_lines($orderLines);
}

function cf_checkout_try_idempotent_replay(
    PDO $pdo,
    string $tsCol,
    ?string $idempotencyKey,
    array $orderLines,
    string $method,
    ?string $referenceNumber,
    float $amountPaid,
    string $discountType,
    float $discountRate,
    ?string $discountIdNo,
    float $discount
): void {
    if ($idempotencyKey === null || $idempotencyKey === '') {
        return;
    }
    $stmt = $pdo->prepare("SELECT transaction_id, total_amount, amount_paid, change_due, subtotal, tax, discount, discount_type, discount_rate, discount_id_no, status, payment_method, reference_number, {$tsCol} FROM transactions WHERE idempotency_key = ? LIMIT 1");
    $stmt->execute([$idempotencyKey]);
    $existingTx = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$existingTx) {
        return;
    }
    $txItemsStmt = $pdo->prepare("SELECT product_id, product_name, quantity, unit_price, size_code, size_label, size_oz FROM transaction_items WHERE transaction_id = ?");
    $txItemsStmt->execute([(int) $existingTx['transaction_id']]);
    $txLines = $txItemsStmt->fetchAll(PDO::FETCH_ASSOC);

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if (!cf_checkout_payload_matches($existingTx, $txLines, $orderLines, $method, $referenceNumber, $amountPaid, $discountType, $discountRate, $discountIdNo, $discount)) {
        fail(409, 'Idempotency key has already been used for a different checkout payload.');
    }

    send_json([
        'success'           => true,
        'transaction_id'    => (int) $existingTx['transaction_id'],
        'total'             => number_format((float) $existingTx['total_amount'], 2, '.', ''),
        'amount_paid'       => number_format((float) $existingTx['amount_paid'], 2, '.', ''),
        'change_due'        => number_format((float) $existingTx['change_due'], 2, '.', ''),
        'subtotal'          => number_format((float) $existingTx['subtotal'], 2, '.', ''),
        'tax'               => number_format((float) $existingTx['tax'], 2, '.', ''),
        'discount'          => number_format((float) $existingTx['discount'], 2, '.', ''),
        'discount_type'     => $existingTx['discount_type'],
        'status'            => $existingTx['status'],
        'payment_method'    => $existingTx['payment_method'],
        'reference_number'  => $existingTx['reference_number'],
        'lines'             => $txLines,
        'idempotent_replay' => true,
        'message'           => 'Order Sent to Queue (Idempotent Replay)'
    ]);
}

cf_checkout_try_idempotent_replay(
    $pdo,
    $tsCol,
    $idempotencyKey,
    $orderLines,
    $method,
    $referenceNumber,
    $amountPaid,
    $discountType,
    $discountRate,
    $discountIdNo,
    $discount
);

// Verify product and raw inventory availability only for non-replay checkouts
foreach ($productRows as $pr) {
    $prId = (int) $pr['product_id'];
    $pr['sizes'] = $prodSizesList[$prId] ?? [];
    if (evaluate_product_stock_state($pr, $pdo) === 'out') {
        fail(422, "Cannot place order: \"{$pr['name']}\" is out of stock.");
    }
}

$sufficiency = verify_inventory_sufficiency($aggregatedConsumption, $pdo);
if (!$sufficiency['ok']) {
    fail(422, 'Cannot place order: ' . $sufficiency['error']);
}

$hasActiveRefIndex = ($method === 'GCash') ? cf_checkout_has_active_ref_index($pdo) : false;

$pdo->beginTransaction();
try {
    // Prevent duplicate GCash reference within active (Pending or Completed) orders.
    // When DB unique constraint uq_tx_active_ref is verified present, use a non-locking pre-check
    // to avoid InnoDB gap-lock deadlocks; otherwise retain FOR UPDATE as fallback guard.
    if ($method === 'GCash') {
        $dupSql = $hasActiveRefIndex
            ? "SELECT transaction_id FROM transactions WHERE reference_number = ? AND status IN ('Pending', 'Completed') LIMIT 1"
            : "SELECT transaction_id FROM transactions WHERE reference_number = ? AND status IN ('Pending', 'Completed') FOR UPDATE";
        $dupCheck = $pdo->prepare($dupSql);
        $dupCheck->execute([$referenceNumber]);
        $dupTx = $dupCheck->fetchColumn();
        if ($dupTx) {
            cf_checkout_try_idempotent_replay(
                $pdo,
                $tsCol,
                $idempotencyKey,
                $orderLines,
                $method,
                $referenceNumber,
                $amountPaid,
                $discountType,
                $discountRate,
                $discountIdNo,
                $discount
            );
            fail(409, "GCash reference number '{$referenceNumber}' has already been recorded for Transaction #{$dupTx}.");
        }
    }

    // Atomic inventory verification and reservation in deterministic sorted order (Deadlock Prevention)
    if (!empty($aggregatedConsumption)) {
        $invIds = array_keys($aggregatedConsumption);
        sort($invIds); // ASC sorting strictly prevents deadlocks under concurrent checkout
        $marks = implode(',', array_fill(0, count($invIds), '?'));

        $invLockStmt = $pdo->prepare("SELECT item_id, name, current_stock, unit_measure FROM inventory WHERE item_id IN ($marks) ORDER BY item_id ASC FOR UPDATE");
        $invLockStmt->execute($invIds);
        $lockedInventory = [];
        foreach ($invLockStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $lockedInventory[(int)$row['item_id']] = $row;
        }

        foreach ($aggregatedConsumption as $cId => $req) {
            $itemRow = $lockedInventory[$cId] ?? null;
            $avail = $itemRow ? (float)$itemRow['current_stock'] : 0.0;
            $needed = (float)$req['amount'];
            if ($avail < $needed) {
                $shortage = round($needed - $avail, 2);
                fail(422, sprintf(
                    'Cannot place order: Insufficient stock for "%s". Order requires %s %s, but only %s %s available (short by %s %s).',
                    $req['name'],
                    number_format($needed, 2),
                    $req['unit'],
                    number_format(max(0, $avail), 2),
                    $req['unit'],
                    number_format($shortage, 2),
                    $req['unit']
                ));
            }
        }

        // Deduct atomically with conditional guard
        $deductStmt = $pdo->prepare('UPDATE inventory SET current_stock = GREATEST(0, current_stock - ?) WHERE item_id = ? AND current_stock >= ?');
        foreach ($aggregatedConsumption as $cId => $req) {
            $deductStmt->execute([$req['amount'], $cId, $req['amount']]);
            if ($deductStmt->rowCount() === 0) {
                fail(422, "Cannot place order: Stock for \"{$req['name']}\" was modified by a concurrent transaction. Please retry.");
            }
        }
    }

    $pdo->prepare(
        "INSERT INTO transactions (
            cashier_user_id, total_amount, amount_paid, change_due,
            subtotal, tax, discount, discount_type, discount_rate, discount_id_no, discount_reason,
            status, payment_method, reference_number, idempotency_key, stock_deducted
         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?, ?, ?, 1)"
    )->execute([
        $cashierId,
        number_format($total, 2, '.', ''),
        number_format($amountPaid, 2, '.', ''),
        number_format($changeDue, 2, '.', ''),
        number_format($subtotal, 2, '.', ''),
        number_format($tax, 2, '.', ''),
        number_format($discount, 2, '.', ''),
        $discountType,
        number_format($discountRate, 2, '.', ''),
        $discountIdNo,
        $discountReason,
        $method,
        $referenceNumber,
        $idempotencyKey
    ]);
    $transactionId = db_last_insert_id($pdo, 'transactions', 'transaction_id');

    $insert = $pdo->prepare(
        'INSERT INTO transaction_items (transaction_id, product_id, product_name, quantity, unit_price, size_code, size_label, size_oz)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($orderLines as $line) {
        $insert->execute([
            $transactionId,
            $line['product_id'],
            $line['product_name'],
            $line['quantity'],
            $line['unit_price'],
            $line['size_code'],
            $line['size_label'],
            $line['size_oz'],
        ]);
    }

    // Record immutable ingredient consumption snapshot
    if (!empty($aggregatedConsumption)) {
        $oiStmt = $pdo->prepare('INSERT INTO order_ingredients (transaction_id, item_id, item_name, unit, amount_used) VALUES (?, ?, ?, ?, ?)');
        foreach ($aggregatedConsumption as $cId => $c) {
            $oiStmt->execute([$transactionId, $cId, $c['name'], $c['unit'], $c['amount']]);
        }
    }

    $pdo->commit();

    audit_log(
        'pos_order',
        'order_checkout',
        "Ring up Order #{$transactionId} ({$method}) - " . count($orderLines) . " item(s) - ₱" . number_format($total, 2, '.', ''),
        'transaction',
        (string) $transactionId,
        [
            'tx_id'          => $transactionId,
            'total'          => (float) $total,
            'subtotal'       => (float) $subtotal,
            'discount'       => (float) $discount,
            'discount_type'  => $discountType,
            'payment_method' => $method,
            'items_count'    => count($orderLines)
        ],
        $pdo,
        $user
    );

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {

        $pdo->rollBack();

    }

    // Handle concurrent unique violations cleanly: idempotent replay first, then duplicate active GCash reference
    if ($e instanceof PDOException && db_is_unique_violation($e)) {
        cf_checkout_try_idempotent_replay(
            $pdo,
            $tsCol,
            $idempotencyKey,
            $orderLines,
            $method,
            $referenceNumber,
            $amountPaid,
            $discountType,
            $discountRate,
            $discountIdNo,
            $discount
        );
        if ($method === 'GCash' && $referenceNumber !== null) {
            $dupStmt = $pdo->prepare("SELECT transaction_id FROM transactions WHERE reference_number = ? AND status IN ('Pending', 'Completed') LIMIT 1");
            $dupStmt->execute([$referenceNumber]);
            $dupTx = $dupStmt->fetchColumn();
            if ($dupTx) {
                fail(409, "GCash reference number '{$referenceNumber}' has already been recorded for Transaction #{$dupTx}.");
            }
        }
    }

    throw $e;

}



send_json([

    'success'          => true,

    'transaction_id'   => $transactionId,

    'subtotal'         => number_format($subtotal, 2, '.', ''),

    'discount'         => number_format($discount, 2, '.', ''),

    'discount_type'    => $discountType,

    'tax'              => number_format($tax, 2, '.', ''),

    'total'            => number_format($total, 2, '.', ''),

    'amount_paid'      => number_format($amountPaid, 2, '.', ''),

    'change_due'       => number_format($changeDue, 2, '.', ''),

    'payment_method'   => $method,

    'reference_number' => $referenceNumber,

    'message'          => 'Order Sent to Queue',

]);



