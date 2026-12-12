<?php
/**
 * Test Cancel Reasons: Unprepared vs Spillage/Waste during Pending
 */
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/auth.php';

$pdo = db();

$barista = $pdo->query("SELECT user_id, username, role FROM users WHERE role = 'barista' AND status = 'active' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$manager = $pdo->query("SELECT user_id, username, role FROM users WHERE role = 'manager' AND status = 'active' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

$createActorSession = static function (array $actor): array {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $_SESSION = [];
    session_id('cfvoid' . bin2hex(random_bytes(10)));
    init_session();
    $_SESSION['user_id'] = $actor['user_id'];
    $_SESSION['username'] = $actor['username'];
    $_SESSION['role'] = $actor['role'];
    $_SESSION['status'] = 'active';
    $_SESSION['last_activity'] = time();
    $token = get_csrf_token();
    $cookie = session_name() . '=' . session_id();
    session_write_close();
    return ['csrf' => $token, 'cookie' => $cookie];
};

$baristaAuth = $createActorSession($barista);
$managerAuth = $createActorSession($manager);
$csrf = $baristaAuth['csrf'];

// Capture today's waste_report_summary snapshot so tests leave summary rows untouched
$summarySnapshot = $pdo->query("SELECT summary_hour, period_type, total_events, total_items_wasted, total_cost_cents, total_income_loss_cents FROM waste_report_summary WHERE summary_date = CURRENT_DATE")->fetchAll(PDO::FETCH_ASSOC);

// Find sample inventory item
$inv = $pdo->query("SELECT item_id, current_stock FROM inventory WHERE current_stock > 10 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$itemId = (int) $inv['item_id'];
$initialStock = (float) $inv['current_stock'];

// TEST 1: Cancel with No-Waste Reason (e.g. Customer change of mind)
$pdo->beginTransaction();
$pdo->prepare("INSERT INTO transactions (cashier_user_id, total_amount, amount_paid, change_due, subtotal, status, payment_method, stock_deducted) VALUES (?, 100, 100, 0, 100, 'Pending', 'Cash', 1)")
    ->execute([(int)$barista['user_id']]);
$tx1 = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO order_ingredients (transaction_id, item_id, item_name, unit, amount_used) VALUES (?, ?, 'Beans', 'g', 15.0)")->execute([$tx1, $itemId]);
$pdo->prepare("UPDATE inventory SET current_stock = current_stock - 15.0 WHERE item_id = ?")->execute([$itemId]);
$pdo->commit();

// Cancel via cURL with is_waste = false
$ch = curl_init('http://localhost/cafeflow/api/cancel_order.php');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
    'csrf_token'     => $csrf,
    'transaction_id' => $tx1,
    'reason'         => 'Customer changed mind (Not prepared)',
    'is_waste'       => false
]));
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'Cookie: ' . $baristaAuth['cookie']
]);
$res1 = json_decode(curl_exec($ch), true);
curl_close($ch);

$stock1 = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = {$itemId}")->fetchColumn();
$wasteCount1 = (int) $pdo->query("SELECT COUNT(*) FROM waste_log WHERE transaction_id = {$tx1}")->fetchColumn();

echo "TEST 1 (No-waste cancel): " . ($res1['success'] ? 'SUCCESS' : 'FAIL') . "\n";
echo "  Inventory restored: " . ($res1['inventory_reversed'] ? 'YES' : 'NO') . "\n";
echo "  Stock matches initial: " . (round($stock1, 2) === round($initialStock, 2) ? 'YES' : 'NO') . "\n";
echo "  Waste entries logged: {$wasteCount1} (Expected: 0)\n";

// TEST 2: Cancel with Waste/Spillage Reason (e.g. Accidental spillage / Dropped drink)
$realProd = $pdo->query("SELECT product_id, name, price FROM menu_products LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$pId = (int) $realProd['product_id'];

$pdo->beginTransaction();
$pdo->prepare("INSERT INTO transactions (cashier_user_id, total_amount, amount_paid, change_due, subtotal, status, payment_method, stock_deducted) VALUES (?, 100, 100, 0, 100, 'Pending', 'Cash', 1)")
    ->execute([(int)$barista['user_id']]);
$tx2 = (int) $pdo->lastInsertId();
// Insert a transaction item so waste logger knows what product was wasted
$pdo->prepare("INSERT INTO transaction_items (transaction_id, product_id, product_name, quantity, unit_price) VALUES (?, ?, ?, 1, 100.00)")->execute([$tx2, $pId, $realProd['name']]);
$pdo->prepare("INSERT INTO order_ingredients (transaction_id, item_id, item_name, unit, amount_used) VALUES (?, ?, 'Beans', 'g', 15.0)")->execute([$tx2, $itemId]);
$pdo->prepare("UPDATE inventory SET current_stock = current_stock - 15.0 WHERE item_id = ?")->execute([$itemId]);
$pdo->commit();

$stockBeforeCancel2 = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = {$itemId}")->fetchColumn();

// Cancel via cURL with is_waste = true
$ch = curl_init('http://localhost/cafeflow/api/cancel_order.php');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
    'csrf_token'     => $csrf,
    'transaction_id' => $tx2,
    'reason'         => 'Accidental spillage / Dropped drink (Waste)',
    'is_waste'       => true
]));
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'Cookie: ' . $baristaAuth['cookie']
]);
$res2 = json_decode(curl_exec($ch), true);
curl_close($ch);

$stock2 = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = {$itemId}")->fetchColumn();
$wasteCount2 = (int) $pdo->query("SELECT COUNT(*) FROM waste_log WHERE transaction_id = {$tx2}")->fetchColumn();

echo "TEST 2 (Spillage/Waste cancel): " . ($res2['success'] ? 'SUCCESS' : 'FAIL') . "\n";
echo "  Inventory reversed: " . ($res2['inventory_reversed'] ? 'YES' : 'NO (Expected NO)') . "\n";
echo "  Stock remained deducted: " . (round($stock2, 2) === round($stockBeforeCancel2, 2) ? 'YES' : 'NO') . "\n";
echo "  Waste entries logged: {$wasteCount2} (Expected: > 0)\n";

// TEST 3 & 4: Completed Order Voiding by BOTH Barista and Manager (with order_ingredients snapshot)
$manager = $pdo->query("SELECT user_id, username, role FROM users WHERE role = 'manager' AND status = 'active' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

$runCompletedVoidCheck = function (array $actor, array $actorAuth, string $label) use ($pdo, $itemId, $pId, $realProd): array {
    // Capture current stock baseline right before creating completed test tx
    $stockBefore = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = {$itemId}")->fetchColumn();

    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO transactions (cashier_user_id, total_amount, amount_paid, change_due, subtotal, status, payment_method, stock_deducted) VALUES (?, 120, 120, 0, 120, 'Completed', 'Cash', 1)")
        ->execute([(int)$actor['user_id']]);
    $txId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO transaction_items (transaction_id, product_id, product_name, quantity, unit_price, size_code, size_label, size_oz) VALUES (?, ?, ?, 1, 120.00, '16oz', '16oz', 16)")
        ->execute([$txId, $pId, $realProd['name']]);
    // Insert snapshot row with custom unit 'g' to prove snapshot table `unit` column is read cleanly (no fallback!)
    $pdo->prepare("INSERT INTO order_ingredients (transaction_id, item_id, item_name, unit, amount_used) VALUES (?, ?, 'VoidSnapshotTestItem', 'g', 18.50)")
        ->execute([$txId, $itemId]);
    $pdo->commit();

    $actorCsrf = $actorAuth['csrf'];
    $sessCookie = $actorAuth['cookie'];

    // Cleanup helper runs even if assertion fails
    $cleanupTx = static function () use ($pdo, $txId): void {
        $pdo->prepare("DELETE FROM waste_log WHERE transaction_id = ?")->execute([$txId]);
        $pdo->prepare("DELETE FROM order_ingredients WHERE transaction_id = ?")->execute([$txId]);
        $pdo->prepare("DELETE FROM transaction_items WHERE transaction_id = ?")->execute([$txId]);
        $pdo->prepare("DELETE FROM audit_logs WHERE action = 'order_void' AND target_type = 'transaction' AND target_id = ?")->execute([(string)$txId]);
        $pdo->prepare("DELETE FROM transactions WHERE transaction_id = ?")->execute([$txId]);
    };

    $ch = curl_init('http://localhost/cafeflow/api/cancel_order.php');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'csrf_token'     => $actorCsrf,
        'transaction_id' => $txId,
        'reason'         => 'Customer return / Taste complaint (Waste)',
        'is_waste'       => true,
    ]));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Cookie: ' . $sessCookie,
    ]);
    $raw = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $res = json_decode((string) $raw, true) ?: [];

    // Re-void attempt should return HTTP 409 (already Voided)
    $ch2 = curl_init('http://localhost/cafeflow/api/cancel_order.php');
    curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch2, CURLOPT_POST, true);
    curl_setopt($ch2, CURLOPT_POSTFIELDS, json_encode([
        'csrf_token'     => $actorCsrf,
        'transaction_id' => $txId,
        'reason'         => 'Duplicate void attempt',
    ]));
    curl_setopt($ch2, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Cookie: ' . $sessCookie,
    ]);
    curl_exec($ch2);
    $httpCodeDup = (int) curl_getinfo($ch2, CURLINFO_HTTP_CODE);
    curl_close($ch2);

    $txRow = $pdo->query("SELECT status, cancelled_by_user_id FROM transactions WHERE transaction_id = {$txId}")->fetch(PDO::FETCH_ASSOC);
    $wlRows = $pdo->query("SELECT item_name, amount_wasted, wasted_by_user_id FROM waste_log WHERE transaction_id = {$txId}")->fetchAll(PDO::FETCH_ASSOC);
    $stockAfter = (float) $pdo->query("SELECT current_stock FROM inventory WHERE item_id = {$itemId}")->fetchColumn();

    $ok = ($httpCode === 200)
        && !empty($res['success'])
        && ($txRow['status'] ?? '') === 'Voided'
        && (int)($txRow['cancelled_by_user_id'] ?? 0) === (int)$actor['user_id']
        && count($wlRows) === 1
        && ($wlRows[0]['item_name'] ?? '') === 'VoidSnapshotTestItem'
        && abs((float)$wlRows[0]['amount_wasted'] - 18.50) < 0.01
        && round($stockAfter, 2) === round($stockBefore, 2)
        && ($httpCodeDup === 409);

    echo "{$label}: " . ($ok ? 'SUCCESS' : 'FAIL') . " (HTTP={$httpCode}, Status=" . ($txRow['status'] ?? 'N/A') . ", SnapshotWasteRows=" . count($wlRows) . ", DupHTTP={$httpCodeDup})\n";

    $cleanupTx();

    if (!$ok) {
        fwrite(STDERR, "{$label} failed! Response: {$raw}\n");
        exit(1);
    }
    return [$txId];
};

// Also purge any stray test tx left from a previous interrupted run
$strayIds = $pdo->query("SELECT DISTINCT transaction_id FROM order_ingredients WHERE item_name = 'VoidSnapshotTestItem'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($strayIds as $sid) {
    $pdo->prepare("DELETE FROM waste_log WHERE transaction_id = ?")->execute([$sid]);
    $pdo->prepare("DELETE FROM order_ingredients WHERE transaction_id = ?")->execute([$sid]);
    $pdo->prepare("DELETE FROM transaction_items WHERE transaction_id = ?")->execute([$sid]);
    $pdo->prepare("DELETE FROM transactions WHERE transaction_id = ?")->execute([$sid]);
}

$runCompletedVoidCheck($manager, $managerAuth, 'TEST 3 (Manager Completed Void)');
$runCompletedVoidCheck($barista, $baristaAuth, 'TEST 4 (Barista Completed Void)');

// Cleanup test rows
$pdo->prepare("DELETE FROM waste_log WHERE transaction_id IN (?, ?)")->execute([$tx1, $tx2]);
$pdo->prepare("DELETE FROM order_ingredients WHERE transaction_id IN (?, ?)")->execute([$tx1, $tx2]);
$pdo->prepare("DELETE FROM transaction_items WHERE transaction_id IN (?, ?)")->execute([$tx1, $tx2]);
$pdo->prepare("DELETE FROM audit_logs WHERE action = 'order_cancel' AND target_type = 'transaction' AND target_id IN (?, ?)")->execute([(string)$tx1, (string)$tx2]);
$pdo->prepare("DELETE FROM transactions WHERE transaction_id IN (?, ?)")->execute([$tx1, $tx2]);
// Restore original stock & waste_report_summary baseline for today
$pdo->prepare("UPDATE inventory SET current_stock = ? WHERE item_id = ?")->execute([$initialStock, $itemId]);
$pdo->exec("DELETE FROM waste_report_summary WHERE summary_date = CURRENT_DATE");
$restoreSummary = $pdo->prepare("INSERT INTO waste_report_summary (summary_date, summary_hour, period_type, total_events, total_items_wasted, total_cost_cents, total_income_loss_cents) VALUES (CURRENT_DATE, ?, ?, ?, ?, ?, ?)");
foreach ($summarySnapshot as $sRow) {
    $restoreSummary->execute([
        $sRow['summary_hour'],
        $sRow['period_type'],
        $sRow['total_events'],
        $sRow['total_items_wasted'],
        $sRow['total_cost_cents'],
        $sRow['total_income_loss_cents'],
    ]);
}
echo "Cleaned up all test data.\n";
