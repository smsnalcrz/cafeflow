<?php
/**
 * CafeFlow POS — Comprehensive Validation Audit Regression Suite
 *
 * Exercises HTTP-layer boundary, type, range, precision, RBAC, duplicate,
 * rollback, and cross-database validation rules across Barista, Manager,
 * Reports, Predictive Analytics, Exports, Auth/2FA, and Beacon endpoints.
 *
 * All temporary test rows created during execution are cleaned up in finally{}.
 *
 * Run: php tools/test_validation_audit_suite.php
 */
declare(strict_types=1);

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/csv.php';

$pdo = db();
$passed = 0;
$failed = 0;

function vtest(string $name, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo " [PASS] $name\n";
    } else {
        $failed++;
        echo " [FAIL] $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

echo "======================================================================\n";
echo "   CAFEFLOW COMPREHENSIVE VALIDATION AUDIT REGRESSION SUITE           \n";
echo "======================================================================\n\n";

// -----------------------------------------------------------------------------
// 1. Shared Validators & Formula Injection Defense
// -----------------------------------------------------------------------------
echo "--- 1. Shared Validators & Formula Injection Defense ---\n";

vtest('as_int accepts clean integer string', as_int('42', 1, 100) === 42);
vtest('as_int rejects leading whitespace', as_int(' 42', 1, 100) === null);
vtest('as_int rejects scientific notation 1e2', as_int('1e2', 1, 200) === null);
vtest('as_int rejects plus sign +42', as_int('+42', 1, 100) === null);
vtest('as_int rejects array input', as_int(['42'], 1, 100) === null);
vtest('as_decimal rejects scientific notation 1e5', as_decimal('1e5', 0, 999999, 2) === null);
vtest('as_decimal rejects 3 decimal places', as_decimal('10.123', 0, 999999, 2) === null);
vtest('as_decimal rejects leading plus +10.00', as_decimal('+10.00', 0, 999999, 2) === null);
vtest('as_decimal accepts 10.50 formatted cleanly', as_decimal('10.50', 0, 999999, 2) === '10.50');
vtest('cf_bool strictly parses true/false strings', cf_bool('true') === true && cf_bool('false') === false && cf_bool('off') === false);
vtest('cf_bool rejects invalid string "maybe"', cf_bool('maybe') === null);
vtest('cf_bool rejects non-empty array', cf_bool(['1']) === null);
vtest('cf_valid_iso_date rejects Feb 30 2026', cf_valid_iso_date('2026-02-30') === null);
vtest('cf_valid_iso_date accepts Feb 29 2024 leap day', cf_valid_iso_date('2024-02-29') === '2024-02-29');
vtest('cf_valid_iso_month rejects 2026-13', cf_valid_iso_month('2026-13') === null);
vtest('cf_escape_like escapes % and _', cf_escape_like('100%_test') === '100\\%\\_test');

$csvTmp = fopen('php://memory', 'r+');
write_spreadsheet_csv_row($csvTmp, ['=CMD()', '+1+1', '-2+3', '@SUM(A1)', 'Normal Text']);
rewind($csvTmp);
$csvLine = stream_get_contents($csvTmp);
fclose($csvTmp);
vtest('CSV formula guard prefixes dangerous =,+,-,@ cells', str_contains($csvLine, "'=CMD()") && str_contains($csvLine, "'+1+1") && str_contains($csvLine, "'-2+3") && str_contains($csvLine, "'@SUM(A1)"));

// -----------------------------------------------------------------------------
// 2. Resolve HTTP Transport (Apache localhost or Ephemeral php -S with NUL logs)
// -----------------------------------------------------------------------------
$proc = null;
$concProcs = [];
$baseUrl = '';
$probeCtx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 2, 'ignore_errors' => true]]);
$configuredDbEnv = env_value('DB_NAME');
$forceEphemeral = ($configuredDbEnv !== null && $configuredDbEnv !== 'cafeflow') || env_value('CF_FORCE_EPHEMERAL_HTTP') === '1';
if (!$forceEphemeral && @file_get_contents('http://127.0.0.1/cafeflow/api/auth_api.php', false, $probeCtx) !== false) {
    $baseUrl = 'http://127.0.0.1/cafeflow';
} else {
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        fwrite(STDERR, "Failed to allocate local port: $errstr\n");
        exit(1);
    }
    $addr = stream_socket_get_name($sock, false);
    fclose($sock);
    [, $port] = explode(':', $addr);

    $docRoot = realpath(__DIR__ . '/..');
    $nullSink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $cmd = escapeshellarg(PHP_BINARY) . ' -S ' . escapeshellarg("127.0.0.1:$port") . ' -t ' . escapeshellarg($docRoot);
    $proc = proc_open($cmd, [
        0 => ['file', $nullSink, 'r'],
        1 => ['file', $nullSink, 'w'],
        2 => ['file', $nullSink, 'w'],
    ], $pipes, $docRoot, null, ['bypass_shell' => PHP_OS_FAMILY === 'Windows']);
    if (!is_resource($proc)) {
        fwrite(STDERR, "Failed to start ephemeral PHP server\n");
        exit(1);
    }
    $baseUrl = "http://127.0.0.1:$port";
    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        $fp = @fsockopen('127.0.0.1', (int) $port, $e1, $e2, 0.2);
        if ($fp) {
            fclose($fp);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        proc_terminate($proc);
        fwrite(STDERR, "Ephemeral HTTP server did not become ready in time\n");
        exit(1);
    }
}

$createdUserIds = [];
$createdItemIds = [];
$createdProdIds = [];
$createdTxIds = [];
$jarDir = sys_get_temp_dir();
$mgrJar = tempnam($jarDir, 'cf_mgr_');
$barJar = tempnam($jarDir, 'cf_bar_');
$bar2Jar = tempnam($jarDir, 'cf_bar2_');
$anonJar = tempnam($jarDir, 'cf_anon_');

try {
    $httpReq = static function (string $method, string $path, string $cookieJar, mixed $body = null, ?string $csrf = null) use ($baseUrl): array {
        $ch = curl_init();
        $headers = ['Accept: application/json'];
        if ($csrf !== null) {
            $headers[] = 'X-CSRF-Token: ' . $csrf;
        }
        $opts = [
            CURLOPT_URL            => $baseUrl . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 3,
        ];
        if ($cookieJar !== '') {
            $opts[CURLOPT_COOKIEJAR]  = $cookieJar;
            $opts[CURLOPT_COOKIEFILE] = $cookieJar;
        }
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            if ($body !== null) {
                $content = is_string($body) ? $body : json_encode($body);
                $headers[] = 'Content-Type: application/json';
                $opts[CURLOPT_POSTFIELDS] = $content;
            }
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        $json = json_decode($raw, true);
        return ['status' => $status, 'raw' => $raw, 'json' => $json, 'err' => $err];
    };

    // Provision isolated Manager & Barista test users (2FA disabled for headless test login)
    $suffix = bin2hex(random_bytes(4));
    $testPass = 'ValAudit!2026';
    $testPassHash = password_hash($testPass, PASSWORD_DEFAULT);

    $insUser = $pdo->prepare('INSERT INTO users (full_name, username, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?, ?)');
    $mgrUsername = "va_mgr_{$suffix}";
    $barUsername = "va_bar_{$suffix}";
    $insUser->execute(['Validation Manager', $mgrUsername, "va_mgr_{$suffix}@test.local", $testPassHash, 'manager', 'active']);
    $mgrId = (int) db_last_insert_id($pdo, 'users', 'user_id');
    $createdUserIds[] = $mgrId;

    $insUser->execute(['Validation Barista', $barUsername, "va_bar_{$suffix}@test.local", $testPassHash, 'barista', 'active']);
    $barId = (int) db_last_insert_id($pdo, 'users', 'user_id');
    $createdUserIds[] = $barId;

    $mgrLogin = $httpReq('POST', '/api/auth_api.php', $mgrJar, [
        'action'     => 'login',
        'identifier' => $mgrUsername,
        'password'   => $testPass,
    ]);
    $mgrCsrf = (string) ($mgrLogin['json']['csrf_token'] ?? '');
    vtest('HTTP Setup: Manager session authenticated', $mgrLogin['status'] === 200 && $mgrCsrf !== '', "HTTP {$mgrLogin['status']} {$mgrLogin['raw']}");

    $barLogin = $httpReq('POST', '/api/auth_api.php', $barJar, [
        'action'     => 'login',
        'identifier' => $barUsername,
        'password'   => $testPass,
    ]);
    $barCsrf = (string) ($barLogin['json']['csrf_token'] ?? '');
    vtest('HTTP Setup: Barista session authenticated', $barLogin['status'] === 200 && $barCsrf !== '', "HTTP {$barLogin['status']} {$barLogin['raw']}");

    $bar2Username = "va_bar2_{$suffix}";
    $insUser->execute(['Validation Barista 2', $bar2Username, "va_bar2_{$suffix}@test.local", $testPassHash, 'barista', 'active']);
    $bar2Id = (int) db_last_insert_id($pdo, 'users', 'user_id');
    $createdUserIds[] = $bar2Id;
    $bar2Login = $httpReq('POST', '/api/auth_api.php', $bar2Jar, [
        'action'     => 'login',
        'identifier' => $bar2Username,
        'password'   => $testPass,
    ]);
    $bar2Csrf = (string) ($bar2Login['json']['csrf_token'] ?? '');
    vtest('HTTP Setup: Second Barista session authenticated', $bar2Login['status'] === 200 && $bar2Csrf !== '', "HTTP {$bar2Login['status']} {$bar2Login['raw']}");

    // -------------------------------------------------------------------------
    // 3. POS Checkout, Cancel & GCash 10-Digit Rule
    // -------------------------------------------------------------------------
    echo "\n--- 2. POS Checkout, Cash/GCash, Discounts & Cancel Validations ---\n";

    $insInv = $pdo->prepare('INSERT INTO inventory (name, current_stock, unit_measure, restock_threshold, is_active) VALUES (?, ?, ?, ?, 1)');
    $insInv->execute(["VA Milk {$suffix}", 500.00, 'ml', 50.00]);
    $milkId = (int) db_last_insert_id($pdo, 'inventory', 'item_id');
    $createdItemIds[] = $milkId;

    $insInv->execute(["VA 16oz Cups {$suffix}", 20.00, 'cups', 5.00]);
    $cupId = (int) db_last_insert_id($pdo, 'inventory', 'item_id');
    $createdItemIds[] = $cupId;

    // Barista owns product & inventory management in CafeFlow RBAC
    $sizesJson = json_encode([
        ['code' => '12oz_hot', 'oz' => 12, 'temp' => 'Hot',  'label' => '12oz Hot',  'price' => 100.00],
        ['code' => '16oz',     'oz' => 16, 'temp' => 'Cold', 'label' => '16oz Cold', 'price' => 120.00],
    ]);
    $addProdRes = $httpReq('POST', '/api/products_api.php', $barJar, [
        'action'           => 'add',
        'name'             => "VA Latte {$suffix}",
        'category'         => 'Coffee',
        'price'            => '100.00',
        'price_12oz'       => '100.00',
        'price_16oz'       => '120.00',
        'has_sizes'        => '1',
        'sizes_json'       => $sizesJson,
        'track_stock'      => '1',
        'ingredients_json' => json_encode([['item_id' => $milkId, 'deduction_amount' => 150.00]]),
    ], $barCsrf);
    $prodId = (int) ($addProdRes['json']['product_id'] ?? $pdo->query("SELECT product_id FROM menu_products WHERE name = " . $pdo->quote("VA Latte {$suffix}"))->fetchColumn());
    if ($prodId > 0) $createdProdIds[] = $prodId;
    vtest('HTTP Setup: Test Coffee beverage created cleanly via products_api (Barista)', in_array($addProdRes['status'], [200, 201], true) && $prodId > 0, "HTTP {$addProdRes['status']} {$addProdRes['raw']}");

    // Unauthenticated checkout blocked
    $r = $httpReq('POST', '/api/checkout.php', $anonJar, ['items' => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']]]);
    vtest('Checkout rejects unauthenticated request (401)', $r['status'] === 401, "HTTP {$r['status']}");

    // Non-object JSON list rejected
    $r = $httpReq('POST', '/api/checkout.php', $barJar, [['product_id' => $prodId]], $barCsrf);
    vtest('Checkout rejects sequential JSON list payload (400)', $r['status'] === 400, "HTTP {$r['status']}");

    // Invalid GCash formats rejected (9 digits, 11 digits, letters, decimal, sci notation, JSON int)
    foreach ([
        '9 digits'     => '012345678',
        '11 digits'    => '01234567890',
        'letters'      => '12345ABCDE',
        'decimal'      => '12345.6789',
        'sci notation' => '1e9',
        'JSON int'     => 1234567890,
    ] as $label => $badRef) {
        $r = $httpReq('POST', '/api/checkout.php', $barJar, [
            'payment_method'   => 'GCash',
            'reference_number' => $badRef,
            'items'            => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
        ], $barCsrf);
        vtest("GCash rejects invalid format ($label -> 422)", $r['status'] === 422, "HTTP {$r['status']} {$r['raw']}");
    }

    $milkStock = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = $milkId")->fetchColumn();
    vtest('Milk stock unchanged (500.00) after validation rejections', abs($milkStock - 500.0) < 0.001, "stock=$milkStock");

    // Valid GCash 10-digit with leading zero & alphanumeric Senior ID (use 12oz_hot to avoid depending on cold straw/lid stock)
    $gcashLeadingZero = '0' . str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT);
    $r = $httpReq('POST', '/api/checkout.php', $barJar, [
        'payment_method'   => 'GCash',
        'reference_number' => $gcashLeadingZero,
        'discount_type'    => 'senior_pwd',
        'discount_id_no'   => 'OSCA-2026-A',
        'items'            => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
    ], $barCsrf);
    $okTxId = (int) ($r['json']['transaction_id'] ?? 0);
    if ($okTxId > 0) $createdTxIds[] = $okTxId;
    vtest('GCash 10-digit with leading zero & alphanumeric Senior ID succeeds (200)', $r['status'] === 200 && ($r['json']['reference_number'] ?? '') === $gcashLeadingZero && abs((float)($r['json']['total'] ?? 0) - 80.0) < 0.01, "HTTP {$r['status']} {$r['raw']}");

    // Duplicate GCash reference rejected
    $rDup = $httpReq('POST', '/api/checkout.php', $barJar, [
        'payment_method'   => 'GCash',
        'reference_number' => $gcashLeadingZero,
        'items'            => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
    ], $barCsrf);
    vtest('Duplicate GCash reference rejected (409)', $rDup['status'] === 409, "HTTP {$rDup['status']} {$rDup['raw']}");

    // Short Senior ID rejected
    $rShortId = $httpReq('POST', '/api/checkout.php', $barJar, [
        'payment_method' => 'Cash',
        'amount_paid'    => 200,
        'discount_type'  => 'senior_pwd',
        'discount_id_no' => 'AB',
        'items'          => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
    ], $barCsrf);
    vtest('Short Senior/PWD ID (<3 chars) rejected (422)', $rShortId['status'] === 422, "HTTP {$rShortId['status']}");

    // Cash scientific notation rejected
    $rCashSci = $httpReq('POST', '/api/checkout.php', $barJar, [
        'payment_method' => 'Cash',
        'amount_paid'    => '1e5',
        'items'          => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
    ], $barCsrf);
    vtest('Cash rejects scientific notation "1e5" (422)', $rCashSci['status'] === 422, "HTTP {$rCashSci['status']}");

    // Cancel Order malformed reason / boolean guard
    $rCancelBadType = $httpReq('POST', '/api/cancel_order.php', $barJar, [
        'transaction_id' => $okTxId,
        'reason'         => ['array_reason'],
        'is_waste'       => false,
    ], $barCsrf);
    vtest('cancel_order rejects array reason cleanly (422)', $rCancelBadType['status'] === 422, "HTTP {$rCancelBadType['status']}");

    $rCancelBadBool = $httpReq('POST', '/api/cancel_order.php', $barJar, [
        'transaction_id' => $okTxId,
        'reason'         => 'Customer changed mind',
        'is_waste'       => 'not_a_bool',
    ], $barCsrf);
    vtest('cancel_order rejects invalid is_waste string cleanly (422)', $rCancelBadBool['status'] === 422, "HTTP {$rCancelBadBool['status']}");

    if ($okTxId > 0) {
        $httpReq('POST', '/api/cancel_order.php', $barJar, [
            'transaction_id' => $okTxId,
            'reason'         => 'Validation suite cleanup',
            'is_waste'       => false,
        ], $barCsrf);
    }

    // Cancelled order frees GCash reference number for reuse
    $rReuseAfterCancel = $httpReq('POST', '/api/checkout.php', $barJar, [
        'payment_method'   => 'GCash',
        'reference_number' => $gcashLeadingZero,
        'items'            => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
    ], $barCsrf);
    $reuseCancelTxId = (int) ($rReuseAfterCancel['json']['transaction_id'] ?? 0);
    if ($reuseCancelTxId > 0) $createdTxIds[] = $reuseCancelTxId;
    vtest('GCash reference reuse succeeds after Pending -> Cancelled (200)', $rReuseAfterCancel['status'] === 200, "HTTP {$rReuseAfterCancel['status']} {$rReuseAfterCancel['raw']}");

    // Completed order blocks duplicate (409), then Voided frees reference for reuse (200)
    if ($reuseCancelTxId > 0) {
        $rComp = $httpReq('POST', '/api/complete_order.php', $barJar, ['transaction_id' => $reuseCancelTxId], $barCsrf);
        vtest('complete_order marks GCash order Completed (200)', $rComp['status'] === 200, "HTTP {$rComp['status']}");

        $rDupCompleted = $httpReq('POST', '/api/checkout.php', $barJar, [
            'payment_method'   => 'GCash',
            'reference_number' => $gcashLeadingZero,
            'items'            => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
        ], $barCsrf);
        vtest('Completed GCash order still blocks duplicate reference (409)', $rDupCompleted['status'] === 409, "HTTP {$rDupCompleted['status']}");

        $rVoid = $httpReq('POST', '/api/cancel_order.php', $barJar, [
            'transaction_id' => $reuseCancelTxId,
            'reason'         => 'Validation void reuse check',
        ], $barCsrf);
        vtest('cancel_order voids Completed GCash order (200)', $rVoid['status'] === 200, "HTTP {$rVoid['status']}");

        $rReuseAfterVoid = $httpReq('POST', '/api/checkout.php', $barJar, [
            'payment_method'   => 'GCash',
            'reference_number' => $gcashLeadingZero,
            'items'            => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
        ], $barCsrf);
        $reuseVoidTxId = (int) ($rReuseAfterVoid['json']['transaction_id'] ?? 0);
        if ($reuseVoidTxId > 0) {
            $createdTxIds[] = $reuseVoidTxId;
            $httpReq('POST', '/api/cancel_order.php', $barJar, [
                'transaction_id' => $reuseVoidTxId,
                'reason'         => 'Validation void cleanup',
                'is_waste'       => false,
            ], $barCsrf);
        }
        vtest('GCash reference reuse succeeds after Completed -> Voided (200)', $rReuseAfterVoid['status'] === 200, "HTTP {$rReuseAfterVoid['status']} {$rReuseAfterVoid['raw']}");
    }

    // Idempotent retry & payload mismatch guard (including when stock reaches 0 after original checkout)
    $idemItemName = "VA Idem Stock {$suffix}";
    $pdo->prepare("INSERT INTO inventory (name, current_stock, unit_measure, restock_threshold, is_active) VALUES (?, 150.00, 'ml', 10.00, 1)")
        ->execute([$idemItemName]);
    $idemItemId = (int) db_last_insert_id($pdo, 'inventory', 'item_id');
    $createdItemIds[] = $idemItemId;

    $idemProdName = "VA Idem Food {$suffix}";
    $pdo->prepare("INSERT INTO menu_products (name, category, price, track_stock, has_sizes, linked_inventory_id, deduction_amount) VALUES (?, 'Food', 120.00, 1, 0, ?, 150.00)")
        ->execute([$idemProdName, $idemItemId]);
    $idemProdId = (int) db_last_insert_id($pdo, 'menu_products', 'product_id');
    $createdProdIds[] = $idemProdId;
    $pdo->prepare("INSERT INTO product_ingredients (product_id, item_id, deduction_amount) VALUES (?, ?, 150.00)")
        ->execute([$idemProdId, $idemItemId]);

    $idemRef = '0' . str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT);
    $idemKey = "va_idem_{$suffix}";
    $idemPayload = [
        'payment_method'   => 'GCash',
        'reference_number' => $idemRef,
        'idempotency_key'  => $idemKey,
        'items'            => [['product_id' => $idemProdId, 'quantity' => 1]],
    ];
    $rIdem1 = $httpReq('POST', '/api/checkout.php', $barJar, $idemPayload, $barCsrf);
    $idemTxId = (int) ($rIdem1['json']['transaction_id'] ?? 0);
    if ($idemTxId > 0) $createdTxIds[] = $idemTxId;
    $idemStockAfter = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = {$idemItemId}")->fetchColumn();
    vtest('Idempotency baseline checkout depletes item to 0.00 (200)', $rIdem1['status'] === 200 && abs($idemStockAfter) < 0.001, "HTTP {$rIdem1['status']} stock={$idemStockAfter}");

    $rIdemReplay = $httpReq('POST', '/api/checkout.php', $barJar, $idemPayload, $barCsrf);
    vtest('Lost-response retry with same idempotency_key replays 200 even at 0 stock', $rIdemReplay['status'] === 200 && ($rIdemReplay['json']['idempotent_replay'] ?? false) === true && (int) ($rIdemReplay['json']['transaction_id'] ?? 0) === $idemTxId, "HTTP {$rIdemReplay['status']} {$rIdemReplay['raw']}");

    $diffRefPayload = $idemPayload;
    $diffRefPayload['reference_number'] = '0' . str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT);
    $rIdemDiffRef = $httpReq('POST', '/api/checkout.php', $barJar, $diffRefPayload, $barCsrf);
    vtest('Same idempotency_key with different GCash reference rejected (409)', $rIdemDiffRef['status'] === 409, "HTTP {$rIdemDiffRef['status']} {$rIdemDiffRef['raw']}");

    $diffItemsPayload = $idemPayload;
    $diffItemsPayload['items'] = [['product_id' => $idemProdId, 'quantity' => 2]];
    $rIdemDiffQty = $httpReq('POST', '/api/checkout.php', $barJar, $diffItemsPayload, $barCsrf);
    vtest('Same idempotency_key with different item quantity rejected (409)', $rIdemDiffQty['status'] === 409, "HTTP {$rIdemDiffQty['status']} {$rIdemDiffQty['raw']}");

    $diffMethodPayload = [
        'payment_method'  => 'Cash',
        'amount_paid'     => 200.00,
        'idempotency_key' => $idemKey,
        'items'           => [['product_id' => $idemProdId, 'quantity' => 1]],
    ];
    $rIdemDiffMethod = $httpReq('POST', '/api/checkout.php', $barJar, $diffMethodPayload, $barCsrf);
    vtest('Same idempotency_key with different payment method rejected (409)', $rIdemDiffMethod['status'] === 409, "HTTP {$rIdemDiffMethod['status']} {$rIdemDiffMethod['raw']}");

    // True concurrent HTTP execution across 2 independent worker processes & 2 distinct barista sessions
    $startWorker = static function () use (&$concProcs): ?string {
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $e1, $e2);
        if (!$sock) return null;
        $addr = stream_socket_get_name($sock, false);
        fclose($sock);
        [, $wPort] = explode(':', $addr);
        $docRoot = realpath(__DIR__ . '/..');
        $nullSink = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $cmd = escapeshellarg(PHP_BINARY) . ' -S ' . escapeshellarg("127.0.0.1:{$wPort}") . ' -t ' . escapeshellarg($docRoot);
        $p = proc_open($cmd, [0 => ['file', $nullSink, 'r'], 1 => ['file', $nullSink, 'w'], 2 => ['file', $nullSink, 'w']], $pipes, $docRoot, null, ['bypass_shell' => PHP_OS_FAMILY === 'Windows']);
        if (!is_resource($p)) return null;
        $concProcs[] = $p;
        for ($i = 0; $i < 40; $i++) {
            $fp = @fsockopen('127.0.0.1', (int) $wPort, $x1, $x2, 0.2);
            if ($fp) {
                fclose($fp);
                return "http://127.0.0.1:{$wPort}";
            }
            usleep(50000);
        }
        return null;
    };

    $runMulti = static function (array $reqs): array {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($reqs as $idx => $req) {
            $ch = curl_init();
            $headers = ['Accept: application/json', 'Content-Type: application/json', 'X-CSRF-Token: ' . $req['csrf']];
            curl_setopt_array($ch, [
                CURLOPT_URL            => $req['url'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode($req['body']),
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_COOKIEJAR      => $req['jar'],
                CURLOPT_COOKIEFILE     => $req['jar'],
                CURLOPT_TIMEOUT        => 12,
                CURLOPT_CONNECTTIMEOUT => 4,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = $ch;
        }
        do {
            $mrc = curl_multi_exec($mh, $active);
            if ($active) {
                curl_multi_select($mh, 0.2);
            }
        } while ($active && $mrc === CURLM_OK);

        $results = [];
        foreach ($handles as $idx => $ch) {
            $raw = (string) curl_multi_getcontent($ch);
            $results[$idx] = [
                'status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'raw'    => $raw,
                'json'   => json_decode($raw, true),
            ];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
        return $results;
    };

    $wUrl1 = $startWorker();
    $wUrl2 = $startWorker();
    vtest('Concurrency Setup: Two parallel HTTP workers ready', $wUrl1 !== null && $wUrl2 !== null);
    if ($wUrl1 !== null && $wUrl2 !== null) {
        // 1. Concurrent identical GCash refs with DIFFERENT idempotency keys
        $stockBeforeConc = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = {$milkId}")->fetchColumn();
        $concRefDiff = '0' . str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT);
        $resDiff = $runMulti([
            [
                'url'  => $wUrl1 . '/api/checkout.php',
                'jar'  => $barJar,
                'csrf' => $barCsrf,
                'body' => [
                    'payment_method'   => 'GCash',
                    'reference_number' => $concRefDiff,
                    'idempotency_key'  => "va_conc_d1_{$suffix}",
                    'items'            => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
                ],
            ],
            [
                'url'  => $wUrl2 . '/api/checkout.php',
                'jar'  => $bar2Jar,
                'csrf' => $bar2Csrf,
                'body' => [
                    'payment_method'   => 'GCash',
                    'reference_number' => $concRefDiff,
                    'idempotency_key'  => "va_conc_d2_{$suffix}",
                    'items'            => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
                ],
            ],
        ]);
        foreach ($resDiff as $rr) {
            if (!empty($rr['json']['transaction_id'])) {
                $createdTxIds[] = (int) $rr['json']['transaction_id'];
            }
        }
        $statusesDiff = [$resDiff[0]['status'], $resDiff[1]['status']];
        sort($statusesDiff);
        $stockAfterConc = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = {$milkId}")->fetchColumn();
        $activeCountStmt = $pdo->prepare("SELECT COUNT(*) FROM transactions WHERE reference_number = ? AND status IN ('Pending', 'Completed')");
        $activeCountStmt->execute([$concRefDiff]);
        $activeConcCount = (int) $activeCountStmt->fetchColumn();
        vtest('Concurrent identical GCash ref + different keys yields strictly [200, 409]', $statusesDiff === [200, 409] && $activeConcCount === 1, 'statuses=' . json_encode($statusesDiff) . " active={$activeConcCount}");
        vtest('Concurrent GCash duplicate rejection deducts inventory once (112.50 for 12oz_hot)', abs(($stockBeforeConc - $stockAfterConc) - 112.5) < 0.001, "delta=" . ($stockBeforeConc - $stockAfterConc));

        // 2. Concurrent identical GCash refs with IDENTICAL idempotency key
        $stockBeforeSame = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = {$milkId}")->fetchColumn();
        $concRefSame = '0' . str_pad((string) random_int(100000000, 999999999), 9, '0', STR_PAD_LEFT);
        $sameKeyConc = "va_conc_same_{$suffix}";
        $resSame = $runMulti([
            [
                'url'  => $wUrl1 . '/api/checkout.php',
                'jar'  => $barJar,
                'csrf' => $barCsrf,
                'body' => [
                    'payment_method'   => 'GCash',
                    'reference_number' => $concRefSame,
                    'idempotency_key'  => $sameKeyConc,
                    'items'            => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
                ],
            ],
            [
                'url'  => $wUrl2 . '/api/checkout.php',
                'jar'  => $bar2Jar,
                'csrf' => $bar2Csrf,
                'body' => [
                    'payment_method'   => 'GCash',
                    'reference_number' => $concRefSame,
                    'idempotency_key'  => $sameKeyConc,
                    'items'            => [['product_id' => $prodId, 'quantity' => 1, 'size_code' => '12oz_hot']],
                ],
            ],
        ]);
        $txIdSame1 = (int) ($resSame[0]['json']['transaction_id'] ?? 0);
        $txIdSame2 = (int) ($resSame[1]['json']['transaction_id'] ?? 0);
        if ($txIdSame1 > 0) $createdTxIds[] = $txIdSame1;
        $stockAfterSame = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = {$milkId}")->fetchColumn();
        vtest('Concurrent identical GCash ref + same idempotency_key both return 200 with same transaction_id', $resSame[0]['status'] === 200 && $resSame[1]['status'] === 200 && $txIdSame1 > 0 && $txIdSame1 === $txIdSame2, "s=[{$resSame[0]['status']},{$resSame[1]['status']}] ids=[{$txIdSame1},{$txIdSame2}]");
        vtest('Concurrent identical idempotency_key deducts inventory once (112.50 for 12oz_hot)', abs(($stockBeforeSame - $stockAfterSame) - 112.5) < 0.001, "delta=" . ($stockBeforeSame - $stockAfterSame));
    }

    // -------------------------------------------------------------------------
    // 4. Products, Inventory & Manual Waste Validations
    // -------------------------------------------------------------------------
    echo "\n--- 3. Products, Inventory & Manual Waste Validations ---\n";

    $rProdMgr = $httpReq('POST', '/api/products_api.php', $mgrJar, ['action' => 'add', 'name' => 'Nope'], $mgrCsrf);
    vtest('products_api enforces Barista RBAC (Manager -> 403)', $rProdMgr['status'] === 403, "HTTP {$rProdMgr['status']}");

    $r22 = $httpReq('POST', '/api/products_api.php', $barJar, [
        'action'     => 'update',
        'product_id' => $prodId,
        'name'       => "VA Latte {$suffix}",
        'category'   => 'Coffee',
        'price'      => '100.00',
        'has_sizes'  => '1',
        'sizes_json' => json_encode([['code' => '22oz', 'oz' => 22, 'temp' => 'Cold', 'label' => '22oz Cold', 'price' => 140]]),
    ], $barCsrf);
    vtest('products_api rejects 22oz size for Coffee category (422)', $r22['status'] === 422, "HTTP {$r22['status']} {$r22['raw']}");

    $rFoodSz = $httpReq('POST', '/api/products_api.php', $barJar, [
        'action'     => 'add',
        'name'       => "VA Croffle {$suffix}",
        'category'   => 'Croffle Classic',
        'price'      => '95.00',
        'has_sizes'  => '1',
        'sizes_json' => json_encode([['code' => '16oz', 'oz' => 16, 'temp' => 'Cold', 'label' => '16oz', 'price' => 95]]),
    ], $barCsrf);
    vtest('products_api rejects cup sizes on Food/Croffle category (422)', $rFoodSz['status'] === 422, "HTTP {$rFoodSz['status']} {$rFoodSz['raw']}");

    $rBadBom = $httpReq('POST', '/api/products_api.php', $barJar, [
        'action'           => 'update',
        'product_id'       => $prodId,
        'name'             => "VA Latte {$suffix}",
        'category'         => 'Coffee',
        'price'            => '100.00',
        'has_sizes'        => '0',
        'ingredients_json' => '{broken json',
    ], $barCsrf);
    $bomCount = (int) $pdo->query("SELECT COUNT(*) FROM product_ingredients WHERE product_id = $prodId")->fetchColumn();
    vtest('products_api rejects malformed ingredients_json and preserves BOM', $rBadBom['status'] === 422 && $bomCount === 1, "HTTP {$rBadBom['status']} bom=$bomCount");

    // Note: inventory_api requires Barista role too (GET allowed barista/manager, POST barista)
    $rPkgFrac = $httpReq('POST', '/api/inventory_api.php', $barJar, [
        'action'    => 'update',
        'item_id'   => $cupId,
        'name'      => "VA 16oz Cups {$suffix}",
        'unit'      => 'cups',
        'stock'     => '10.5',
        'threshold' => '5',
    ], $barCsrf);
    vtest('inventory_api rejects fractional stock for packaging unit "cups" (422)', $rPkgFrac['status'] === 422, "HTTP {$rPkgFrac['status']} {$rPkgFrac['raw']}");

    $insInv->execute(["VA Banana {$suffix}", 10.00, 'pcs', 2.00]);
    $banId = (int) db_last_insert_id($pdo, 'inventory', 'item_id');
    $createdItemIds[] = $banId;
    $rBanDec = $httpReq('POST', '/api/inventory_api.php', $barJar, [
        'action'    => 'update',
        'item_id'   => $banId,
        'name'      => "VA Banana {$suffix}",
        'unit'      => 'pcs',
        'stock'     => '8.50',
        'threshold' => '2',
    ], $barCsrf);
    vtest('inventory_api preserves decimal quantity on non-packaging pcs item (Fresh banana)', $rBanDec['status'] === 200, "HTTP {$rBanDec['status']} {$rBanDec['raw']}");

    $rUnitChg = $httpReq('POST', '/api/inventory_api.php', $barJar, [
        'action'    => 'update',
        'item_id'   => $milkId,
        'name'      => "VA Milk {$suffix}",
        'unit'      => 'g',
        'stock'     => '500',
        'threshold' => '50',
    ], $barCsrf);
    vtest('inventory_api blocks unsafe unit change when linked to recipe (422)', $rUnitChg['status'] === 422, "HTTP {$rUnitChg['status']} {$rUnitChg['raw']}");

    $rWasteOver = $httpReq('POST', '/api/manual_waste.php', $barJar, [
        'item_id'          => $cupId,
        'item_name'        => "VA 16oz Cups {$suffix}",
        'unit'             => 'cups',
        'amount_wasted'    => 999,
        'deduct_inventory' => true,
        'reason'           => 'Spilled box test',
    ], $barCsrf);
    $cupAfterOver = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = $cupId")->fetchColumn();
    vtest('manual_waste rejects over-stock deduction without clamping stock (422)', $rWasteOver['status'] === 422 && abs($cupAfterOver - 20.0) < 0.001, "HTTP {$rWasteOver['status']} stock=$cupAfterOver");

    $rWasteCost = $httpReq('POST', '/api/manual_waste.php', $barJar, [
        'item_id'          => $milkId,
        'item_name'        => "VA Milk {$suffix}",
        'unit'             => 'ml',
        'amount_wasted'    => 10,
        'cost_php'         => 0,
        'deduct_inventory' => false,
        'reason'           => 'Bad cost test',
    ], $barCsrf);
    vtest('manual_waste rejects explicit cost_php=0 (422)', $rWasteCost['status'] === 422, "HTTP {$rWasteCost['status']}");

    $rWastePer = $httpReq('GET', '/api/waste_api.php?period=quarter', $mgrJar);
    vtest('waste_api rejects unsupported period=quarter (400/422)', in_array($rWastePer['status'], [400, 422], true), "HTTP {$rWastePer['status']}");

    // -------------------------------------------------------------------------
    // 5. Account Management Validations
    // -------------------------------------------------------------------------
    echo "\n--- 4. Account Management Validations ---\n";

    $rAccRbac = $httpReq('GET', '/api/accounts_api.php', $barJar);
    vtest('accounts_api blocks Barista (403)', $rAccRbac['status'] === 403, "HTTP {$rAccRbac['status']}");

    $rAccStat = $httpReq('POST', '/api/accounts_api.php', $mgrJar, [
        'action'     => 'create',
        'full_name'  => 'Bad Status Staff',
        'username'   => "badstat_{$suffix}",
        'role'       => 'barista',
        'status'     => 'superadmin',
        'password'   => 'Secret123!',
        'csrf_token' => $mgrCsrf,
    ], $mgrCsrf);
    vtest('accounts_api rejects unsupported status instead of activating (422)', $rAccStat['status'] === 422, "HTTP {$rAccStat['status']}");

    $rAccLongPw = $httpReq('POST', '/api/accounts_api.php', $mgrJar, [
        'action'     => 'create',
        'full_name'  => 'Long Pass Staff',
        'username'   => "longpw_{$suffix}",
        'role'       => 'barista',
        'status'     => 'active',
        'password'   => str_repeat('A', 73),
        'csrf_token' => $mgrCsrf,
    ], $mgrCsrf);
    vtest('accounts_api rejects password > 72 chars (422)', $rAccLongPw['status'] === 422, "HTTP {$rAccLongPw['status']}");

    $rSelfDemote = $httpReq('POST', '/api/accounts_api.php', $mgrJar, [
        'action'     => 'update',
        'user_id'    => $mgrId,
        'full_name'  => 'Validation Manager',
        'role'       => 'barista',
        'status'     => 'active',
        'csrf_token' => $mgrCsrf,
    ], $mgrCsrf);
    vtest('accounts_api blocks manager self-demotion (403)', $rSelfDemote['status'] === 403, "HTTP {$rSelfDemote['status']}");

    $rAccArr = $httpReq('POST', '/api/accounts_api.php', $mgrJar, [
        'action'     => 'create',
        'full_name'  => ['bad'],
        'username'   => "arr_{$suffix}",
        'role'       => 'barista',
        'status'     => 'active',
        'password'   => 'Secret123!',
        'csrf_token' => $mgrCsrf,
    ], $mgrCsrf);
    vtest('accounts_api rejects array full_name cleanly (422)', $rAccArr['status'] === 422, "HTTP {$rAccArr['status']}");

    $rAccUni = $httpReq('POST', '/api/accounts_api.php', $mgrJar, [
        'action'     => 'create',
        'full_name'  => 'José María Peña',
        'username'   => "va_uni_{$suffix}",
        'role'       => 'barista',
        'status'     => 'inactive',
        'password'   => 'Secret123!',
        'csrf_token' => $mgrCsrf,
    ], $mgrCsrf);
    $uniId = (int) $pdo->query("SELECT user_id FROM users WHERE username = " . $pdo->quote("va_uni_{$suffix}"))->fetchColumn();
    if ($uniId > 0) $createdUserIds[] = $uniId;
    vtest('accounts_api creates Unicode staff account & respects inactive status (200)', $rAccUni['status'] === 200 && $uniId > 0, "HTTP {$rAccUni['status']} {$rAccUni['raw']}");

    // -------------------------------------------------------------------------
    // 6. Reports, Transactions, Predictive Analytics, Exports & Audit Logs
    // -------------------------------------------------------------------------
    echo "\n--- 5. Reports, Transactions, Predictive, Exports & Audit Validations ---\n";

    $rTxInvalid = $httpReq('GET', '/api/transactions_api.php?transaction_id=notanint', $barJar);
    vtest('transactions_api?transaction_id=notanint fails 422 (no list fallthrough)', $rTxInvalid['status'] === 422, "HTTP {$rTxInvalid['status']}");

    $rTxOverflow = $httpReq('GET', '/api/transactions_api.php?transaction_id=999999999999', $barJar);
    vtest('transactions_api?transaction_id=999999999999 fails 422', $rTxOverflow['status'] === 422, "HTTP {$rTxOverflow['status']}");

    $rTxBigSearch = $httpReq('GET', '/api/transactions_api.php?search=9123456789', $barJar);
    vtest('transactions_api search 10-digit GCash ref > INT32 succeeds without overflow (200)', $rTxBigSearch['status'] === 200, "HTTP {$rTxBigSearch['status']}");

    $rRepBadYear = $httpReq('GET', '/api/report.php?year=abc', $mgrJar);
    vtest('report.php?year=abc fails 400', $rRepBadYear['status'] === 400, "HTTP {$rRepBadYear['status']}");

    $rRepRev = $httpReq('GET', '/api/report.php?start=2026-10-10&end=2026-10-01', $mgrJar);
    vtest('report.php reversed date range fails 400', $rRepRev['status'] === 400, "HTTP {$rRepRev['status']}");

    $rPredRbac = $httpReq('GET', '/api/predictive_api.php?mode=daily', $barJar);
    vtest('predictive_api blocks Barista (403)', $rPredRbac['status'] === 403, "HTTP {$rPredRbac['status']}");

    $rPredBadMode = $httpReq('GET', '/api/predictive_api.php?mode=hourly', $mgrJar);
    vtest('predictive_api rejects unsupported mode=hourly (422)', $rPredBadMode['status'] === 422, "HTTP {$rPredBadMode['status']}");

    $rPredBadCut = $httpReq('GET', '/api/predictive_api.php?mode=daily&cutoff_date=2026-99-99', $mgrJar);
    vtest('predictive_api rejects malformed cutoff_date (422)', $rPredBadCut['status'] === 422, "HTTP {$rPredBadCut['status']}");

    $rPredBadDate = $httpReq('GET', '/api/predictive_api.php?mode=daily&date=2026-02-30', $mgrJar);
    vtest('predictive_api rejects impossible date 2026-02-30 (422)', $rPredBadDate['status'] === 422, "HTTP {$rPredBadDate['status']}");

    $rPredBadMonth = $httpReq('GET', '/api/predictive_api.php?mode=month&month=2026-13', $mgrJar);
    vtest('predictive_api rejects month 2026-13 (422)', $rPredBadMonth['status'] === 422, "HTTP {$rPredBadMonth['status']}");

    $rPredFuture = $httpReq('GET', '/api/predictive_api.php?mode=daily&date=2027-01-15', $mgrJar);
    $sf = $rPredFuture['json']['sales_forecast'] ?? [];
    vtest('predictive_api allows valid future date 2027-01-15 with null actual_sales (200)', $rPredFuture['status'] === 200 && array_key_exists('actual_sales', $sf) && $sf['actual_sales'] === null, "HTTP {$rPredFuture['status']}");

    $rExpBarPred = $httpReq('GET', '/api/export_excel.php?type=predictive', $barJar);
    vtest('export_excel blocks Barista predictive export (403)', $rExpBarPred['status'] === 403, "HTTP {$rExpBarPred['status']}");

    $rExpBadType = $httpReq('GET', '/api/export_excel.php?type=secrets', $mgrJar);
    vtest('export_excel rejects unsupported export type (422)', $rExpBadType['status'] === 422, "HTTP {$rExpBadType['status']}");

    $rExpRev = $httpReq('GET', '/api/export_excel.php?type=sales&start=2026-12-10&end=2026-12-01', $mgrJar);
    vtest('export_excel rejects reversed date range (422)', $rExpRev['status'] === 422, "HTTP {$rExpRev['status']}");

    $rRepBarYear = $httpReq('GET', '/api/report.php?range=year&year=2026', $barJar);
    vtest('report.php allows Barista annual report (200)', $rRepBarYear['status'] === 200 && ($rRepBarYear['json']['success'] ?? false) === true, "HTTP {$rRepBarYear['status']}");

    $rRepBarCustom = $httpReq('GET', '/api/report.php?range=custom&start_date=2026-12-01&end_date=2026-12-10', $barJar);
    vtest('report.php allows Barista custom historical range (200)', $rRepBarCustom['status'] === 200 && ($rRepBarCustom['json']['success'] ?? false) === true, "HTTP {$rRepBarCustom['status']}");

    $rRepConflict = $httpReq('GET', '/api/report.php?start=2026-12-01&start_date=2026-12-02&end=2026-12-05', $mgrJar);
    vtest('report.php rejects conflicting start vs start_date alias (400)', $rRepConflict['status'] === 400, "HTTP {$rRepConflict['status']}");

    $rRepBadPay = $httpReq('GET', '/api/report.php?range=today&payment_method=crypto', $mgrJar);
    vtest('report.php rejects unsupported payment_method (422)', $rRepBadPay['status'] === 422, "HTTP {$rRepBadPay['status']}");

    $rRepBadCat = $httpReq('GET', '/api/report.php?range=today&category=merch', $mgrJar);
    vtest('report.php rejects unsupported category (422)', $rRepBadCat['status'] === 422, "HTTP {$rRepBadCat['status']}");

    $rTxBarAll = $httpReq('GET', '/api/transactions_api.php?all=1', $barJar);
    vtest('transactions_api allows Barista all=1 parity access (200)', $rTxBarAll['status'] === 200 && ($rTxBarAll['json']['success'] ?? false) === true, "HTTP {$rTxBarAll['status']}");

    $rExpBarAll = $httpReq('GET', '/api/export_excel.php?type=sales&all=1', $barJar);
    vtest('export_excel allows Barista all=1 sales export (200 PK .xlsx)', $rExpBarAll['status'] === 200 && str_starts_with($rExpBarAll['raw'], 'PK'), "HTTP {$rExpBarAll['status']} len=" . strlen($rExpBarAll['raw']));

    $rExpBarLong = $httpReq('GET', '/api/export_excel.php?type=sales&start=2026-01-01&end=2026-12-31', $barJar);
    vtest('export_excel allows Barista >31-day sales export (200 PK .xlsx)', $rExpBarLong['status'] === 200 && str_starts_with($rExpBarLong['raw'], 'PK'), "HTTP {$rExpBarLong['status']} len=" . strlen($rExpBarLong['raw']));

    $rExpFiltered = $httpReq('GET', '/api/export_excel.php?type=sales&date=2026-12-12&payment_method=cash&category=drinks', $mgrJar);
    vtest('export_excel supports filtered sales workbook export (200 PK .xlsx)', $rExpFiltered['status'] === 200 && str_starts_with($rExpFiltered['raw'], 'PK'), "HTTP {$rExpFiltered['status']} len=" . strlen($rExpFiltered['raw']));

    $rExpRange7 = $httpReq('GET', '/api/export_excel.php?type=sales&range=7days&start=2026-12-11', $mgrJar);
    vtest('export_excel resolves range=7days&start=... without requiring end param (200 PK .xlsx)', $rExpRange7['status'] === 200 && str_starts_with($rExpRange7['raw'], 'PK'), "HTTP {$rExpRange7['status']} len=" . strlen($rExpRange7['raw']));

    $rExpBadPay = $httpReq('GET', '/api/export_excel.php?type=sales&date=2026-12-12&payment_method=crypto', $mgrJar);
    vtest('export_excel rejects unsupported payment_method (422)', $rExpBadPay['status'] === 422, "HTTP {$rExpBadPay['status']}");

    $rPred366 = $httpReq('GET', '/api/predictive_api.php?mode=custom&start_date=2026-01-01&end_date=2027-01-01', $mgrJar);
    vtest('predictive_api rejects custom horizon > 365 days (422)', $rPred366['status'] === 422, "HTTP {$rPred366['status']}");

    $rPredRev = $httpReq('GET', '/api/predictive_api.php?mode=custom&start_date=2026-12-10&end_date=2026-12-01', $mgrJar);
    vtest('predictive_api rejects reversed custom dates (422)', $rPredRev['status'] === 422, "HTTP {$rPredRev['status']}");

    $rPredBadCat = $httpReq('GET', '/api/predictive_api.php?mode=daily&category=pastries', $mgrJar);
    vtest('predictive_api rejects unsupported category filter (422)', $rPredBadCat['status'] === 422, "HTTP {$rPredBadCat['status']}");

    $rAudPost = $httpReq('POST', '/api/audit_api.php', $mgrJar, ['action' => 'hack'], $mgrCsrf);
    vtest('audit_api blocks POST mutation (405)', $rAudPost['status'] === 405, "HTTP {$rAudPost['status']}");

    $rAudRev = $httpReq('GET', '/api/audit_api.php?date_from=2026-12-10&date_to=2026-12-01', $mgrJar);
    vtest('audit_api rejects date_from > date_to (422)', $rAudRev['status'] === 422, "HTTP {$rAudRev['status']}");

    // -------------------------------------------------------------------------
    // 7. Authentication, 2FA, Heartbeat & Beacon Type Safety
    // -------------------------------------------------------------------------
    echo "\n--- 6. Authentication, 2FA, Heartbeat & Beacon Validations ---\n";

    $rAuthArr = $httpReq('POST', '/api/auth_api.php', $anonJar, [
        'action'     => 'login',
        'identifier' => ['arr'],
        'password'   => '123',
    ]);
    vtest('auth_api login rejects array identifier cleanly (422, no TypeError)', $rAuthArr['status'] === 422, "HTTP {$rAuthArr['status']}");

    $rAuthRem = $httpReq('POST', '/api/auth_api.php', $anonJar, [
        'action'      => 'login',
        'identifier'  => $barUsername,
        'password'    => $testPass,
        'remember_me' => 'definitely_not_bool',
    ]);
    vtest('auth_api login rejects invalid remember_me value (422)', $rAuthRem['status'] === 422, "HTTP {$rAuthRem['status']}");

    $r2faInit = $httpReq('POST', '/api/2fa_api.php', $barJar, [
        'action'     => 'setup_init',
        'password'   => $testPass,
        'csrf_token' => $barCsrf,
    ], $barCsrf);
    vtest('2fa_api setup_init succeeds with valid password (200)', $r2faInit['status'] === 200, "HTTP {$r2faInit['status']} {$r2faInit['raw']}");

    $r2faType = $httpReq('POST', '/api/2fa_api.php', $barJar, [
        'action'     => 'setup_confirm',
        'code'       => 123456,
        'csrf_token' => $barCsrf,
    ], $barCsrf);
    vtest('2fa_api rejects numeric non-string TOTP code cleanly (422, no TypeError)', $r2faType['status'] === 422, "HTTP {$r2faType['status']} {$r2faType['raw']}");

    $rHbOk = $httpReq('POST', '/api/heartbeat.php', $barJar, ['csrf_token' => $barCsrf], $barCsrf);
    vtest('heartbeat.php returns 200 with session_id and active_seconds', $rHbOk['status'] === 200 && ($rHbOk['json']['success'] ?? false) === true && isset($rHbOk['json']['active_seconds']), "HTTP {$rHbOk['status']} {$rHbOk['raw']}");

    $rHbBadJson = $httpReq('POST', '/api/heartbeat.php', $barJar, '{bad-json', $barCsrf);
    vtest('heartbeat.php rejects malformed JSON payload (400)', $rHbBadJson['status'] === 400, "HTTP {$rHbBadJson['status']}");

    $rBeaconBadMeta = $httpReq('POST', '/api/audit_beacon.php', $barJar, [
        'metadata'   => 'not_an_object',
        'csrf_token' => $barCsrf,
    ], $barCsrf);
    vtest('audit_beacon rejects string metadata cleanly (422, no TypeError)', $rBeaconBadMeta['status'] === 422, "HTTP {$rBeaconBadMeta['status']}");

    $rBeaconHugeDwell = $httpReq('POST', '/api/audit_beacon.php', $barJar, [
        'metadata'   => ['from_view' => 'pos', 'to_view' => 'inventory', 'duration_prev_ms' => 999999999],
        'csrf_token' => $barCsrf,
    ], $barCsrf);
    vtest('audit_beacon rejects absurd dwell time > 24h (422)', $rBeaconHugeDwell['status'] === 422, "HTTP {$rBeaconHugeDwell['status']}");

} finally {
    foreach ($createdTxIds as $tid) {
        $pdo->prepare('DELETE FROM waste_log WHERE transaction_id = ?')->execute([$tid]);
        $pdo->prepare('DELETE FROM order_ingredients WHERE transaction_id = ?')->execute([$tid]);
        $pdo->prepare('DELETE FROM transaction_items WHERE transaction_id = ?')->execute([$tid]);
        $pdo->prepare('DELETE FROM transactions WHERE transaction_id = ?')->execute([$tid]);
    }
    foreach ($createdProdIds as $pid) {
        $pdo->prepare('DELETE FROM product_size_prices WHERE product_id = ?')->execute([$pid]);
        $pdo->prepare('DELETE FROM product_ingredients WHERE product_id = ?')->execute([$pid]);
        $pdo->prepare('DELETE FROM menu_products WHERE product_id = ?')->execute([$pid]);
    }
    foreach ($createdItemIds as $iid) {
        $pdo->prepare('DELETE FROM waste_log WHERE item_id = ?')->execute([$iid]);
        $pdo->prepare('DELETE FROM inventory WHERE item_id = ?')->execute([$iid]);
    }
    foreach ($createdUserIds as $uid) {
        $pdo->prepare('DELETE FROM audit_logs WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM user_remember_tokens WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM two_factor_attempts WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM security_audit_log WHERE actor_user_id = ? OR target_user_id = ?')->execute([$uid, $uid]);
        $pdo->prepare('DELETE FROM users WHERE user_id = ?')->execute([$uid]);
    }
    if (isset($suffix)) {
        $pdo->prepare('DELETE FROM login_attempts WHERE username LIKE ?')->execute(["%{$suffix}%"]);
    }
    foreach ([$mgrJar, $barJar, $bar2Jar, $anonJar] as $jar) {
        if ($jar && file_exists($jar)) @unlink($jar);
    }
    foreach ($concProcs as $cp) {
        if (is_resource($cp)) {
            @proc_terminate($cp);
            @proc_close($cp);
        }
    }
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
}

echo "\n======================================================================\n";
echo "   VALIDATION AUDIT SUITE COMPLETE: {$passed} PASSED, {$failed} FAILED\n";
echo "======================================================================\n";
exit($failed === 0 ? 0 : 1);
