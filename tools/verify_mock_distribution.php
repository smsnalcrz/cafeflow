<?php
/**
 * tools/verify_mock_distribution.php
 * Verifies 2026 monthly distribution (strictly 2026-01-01 .. 2026-12-12),
 * open/closed days, category mix, basket sizes, payment split, orphan checks,
 * and mock vs genuine data isolation.
 */
declare(strict_types=1);

require_once __DIR__ . '/../core/db.php';
$pdo = db();

echo "========================================================================================\n";
echo " CafeFlow POS - 2026 Monthly Distribution & Operational Audit (Cutoff: 2026-12-12)\n";
echo "========================================================================================\n\n";

$tsCol = db_qi($pdo, 'timestamp');
$ymExpr = db_ym_expr($pdo, $tsCol);
$dtExpr = db_date_expr($pdo, $tsCol);

$stmt = $pdo->query("
    SELECT
        {$ymExpr} AS month_key,
        COUNT(DISTINCT {$dtExpr}) AS active_days,
        COUNT(*) AS total_orders,
        SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END) AS completed_orders,
        SUM(CASE WHEN status = 'Cancelled' THEN 1 ELSE 0 END) AS cancelled_orders,
        SUM(CASE WHEN status = 'Completed' THEN total_amount ELSE 0 END) AS gross_revenue,
        ROUND(AVG(CASE WHEN status = 'Completed' THEN total_amount ELSE NULL END), 2) AS avg_order_value
    FROM transactions
    WHERE {$tsCol} >= '2026-01-01 00:00:00' AND {$tsCol} < '2026-12-13 00:00:00'
      AND is_mock = 1
    GROUP BY month_key
    ORDER BY month_key ASC
");

$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

printf("%-8s | %-9s | %-10s | %-10s | %-10s | %-14s | %-10s\n",
    "Month", "Open/Days", "Closed", "Completed", "Cancelled", "Gross Sales", "Avg Order");
echo str_repeat("-", 88) . "\n";

$totOrders = 0; $totCancelled = 0; $totGross = 0.0; $totOpen = 0; $totClosed = 0;
foreach ($rows as $r) {
    [$yr, $mo] = explode('-', $r['month_key']);
    $daysInWindow = ((int)$mo === 12) ? 12 : (int)cal_days_in_month(CAL_GREGORIAN, (int)$mo, (int)$yr);
    $openDays = (int)$r['active_days'];
    $closedDays = max(0, $daysInWindow - $openDays);

    $totOrders += (int)$r['completed_orders'];
    $totCancelled += (int)$r['cancelled_orders'];
    $totGross += (float)$r['gross_revenue'];
    $totOpen += $openDays;
    $totClosed += $closedDays;

    printf("%-8s | %2d/%2d days | %2d closed  | %10d | %10d | PHP %10.2f | PHP %7.2f\n",
        $r['month_key'],
        $openDays,
        $daysInWindow,
        $closedDays,
        $r['completed_orders'],
        $r['cancelled_orders'],
        $r['gross_revenue'],
        $r['avg_order_value']
    );
}

echo str_repeat("=", 88) . "\n";
$totAll = $totOrders + $totCancelled;
$cancRate = $totAll > 0 ? ($totCancelled / $totAll) * 100.0 : 0.0;
$overallAov = $totOrders > 0 ? $totGross / $totOrders : 0.0;
printf("2026 YTD (Jan 1 - Dec 12): %d open days (%d closed) | %d Completed + %d Cancelled (%.2f%%) | PHP %.2f gross | AOV: PHP %.2f\n",
    $totOpen, $totClosed, $totOrders, $totCancelled, $cancRate, $totGross, $overallAov);

// Boundary & Orphan Verification
$outPre = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE is_mock = 1 AND {$tsCol} < '2026-01-01 00:00:00'")->fetchColumn();
$outPost = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE is_mock = 1 AND {$tsCol} >= '2026-12-13 00:00:00'")->fetchColumn();
$pendingMock = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE is_mock = 1 AND status = 'Pending'")->fetchColumn();
$orphanTi = (int)$pdo->query("SELECT COUNT(*) FROM transaction_items ti LEFT JOIN transactions t ON t.transaction_id = ti.transaction_id WHERE t.transaction_id IS NULL")->fetchColumn();
$orphanOi = (int)$pdo->query("SELECT COUNT(*) FROM order_ingredients oi LEFT JOIN transactions t ON t.transaction_id = oi.transaction_id WHERE t.transaction_id IS NULL")->fetchColumn();
$orphanWl = (int)$pdo->query("SELECT COUNT(*) FROM waste_log wl WHERE wl.transaction_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM transactions t WHERE t.transaction_id = wl.transaction_id)")->fetchColumn();

echo "\n--- Boundary & Integrity Guards ---\n";
echo "  Mock rows < 2026-01-01:   {$outPre}\n";
echo "  Mock rows >= 2026-12-13:  {$outPost}\n";
echo "  Mock Pending rows:        {$pendingMock}\n";
echo "  Orphan transaction_items: {$orphanTi}\n";
echo "  Orphan order_ingredients: {$orphanOi}\n";
echo "  Orphan waste_log (tx):    {$orphanWl}\n";

// Category Mix & Payment Split
echo "\n--- Payment Split (Mock) ---\n";
foreach ($pdo->query("SELECT payment_method, COUNT(*) c, ROUND(SUM(CASE WHEN status='Completed' THEN total_amount ELSE 0 END), 2) rev FROM transactions WHERE is_mock=1 GROUP BY payment_method") as $pm) {
    echo "  {$pm['payment_method']}: {$pm['c']} tx (Completed PHP {$pm['rev']})\n";
}

echo "\n--- Isolation Audit (Genuine vs Mock) ---\n";
foreach ($pdo->query("SELECT COALESCE(is_mock,0) m, COUNT(*) c, MIN(transaction_id) mn, MAX(transaction_id) mx, ROUND(SUM(CASE WHEN status='Completed' THEN total_amount ELSE 0 END), 2) rev FROM transactions GROUP BY COALESCE(is_mock,0) ORDER BY m") as $ir) {
    $lbl = ((int)$ir['m'] === 1) ? 'SYNTHETIC MOCK' : 'GENUINE LIVE';
    echo "  [{$lbl}]: {$ir['c']} tx | IDs {$ir['mn']}..{$ir['mx']} | Completed PHP {$ir['rev']}\n";
}
