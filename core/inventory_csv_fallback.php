<?php
/**
 * CafeFlow - Raw Inventory & Recipe Mapping CSV Fallback Exporter
 * Used when ?type=inventory&legacy=1 or when .xlsx generation (ZipArchive/Python) is unavailable.
 */
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/csv.php';

require_role(['barista', 'manager']);

$pdo = isset($pdo) && ($pdo instanceof PDO) ? $pdo : db();
$tz = isset($tz) && ($tz instanceof DateTimeZone) ? $tz : new DateTimeZone('Asia/Manila');
$nowStr = (new DateTimeImmutable('now', $tz))->format('M j, Y g:i A');

$invRows = $pdo->query("
    SELECT item_id, name, current_stock, unit_measure, restock_threshold, is_active
      FROM inventory
     ORDER BY is_active DESC, (current_stock <= 0) DESC, (current_stock <= restock_threshold) DESC, name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$recipeRows = $pdo->query("
    SELECT pi.product_id, mp.name AS product_name, mp.category, mp.price,
           inv.name AS supply_name, pi.deduction_amount, inv.unit_measure
      FROM product_ingredients pi
      JOIN menu_products mp ON mp.product_id = pi.product_id
      JOIN inventory inv ON inv.item_id = pi.item_id
     ORDER BY mp.category ASC, mp.name ASC, inv.name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$filename = 'DK_Cafe_Inventory_Stock_Report_' . (new DateTimeImmutable('now', $tz))->format('Ymd_His') . '.csv';

if (!headers_sent()) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0, no-cache, must-revalidate');
    header('Pragma: public');
}

$out = fopen('php://output', 'wb');
fwrite($out, "\xEF\xBB\xBF");

write_spreadsheet_csv_row($out, ['DK CAFE · RAW SUPPLIES INVENTORY & REORDER AUDIT', "Generated: {$nowStr}"]);
write_spreadsheet_csv_row($out, []);
write_spreadsheet_csv_row($out, ['Item ID', 'Supply Name', 'Current Stock', 'Unit', 'Alert Threshold', 'Health Status', 'Operational State', 'Reorder Directive']);

foreach ($invRows as $inv) {
    $stk = (float) $inv['current_stock'];
    $thr = (float) $inv['restock_threshold'];
    $unit = (string) $inv['unit_measure'];
    if ($stk <= 0) {
        $stTxt = 'OUT OF STOCK';
        $dir = 'Replenish urgently (+' . number_format(max($thr, 1), 0) . " {$unit})";
    } elseif ($stk <= $thr) {
        $stTxt = 'LOW STOCK';
        $dir = 'Reorder soon (+' . number_format(max(0, ($thr * 2) - $stk), 0) . " {$unit})";
    } else {
        $stTxt = 'HEALTHY';
        $dir = 'Adequate';
    }
    write_spreadsheet_csv_row($out, [
        '#' . $inv['item_id'],
        (string) $inv['name'],
        number_format($stk, 2, '.', ''),
        $unit,
        number_format($thr, 2, '.', ''),
        $stTxt,
        !empty($inv['is_active']) ? 'Active' : 'Inactive',
        $dir,
    ]);
}

write_spreadsheet_csv_row($out, []);
write_spreadsheet_csv_row($out, ['DK CAFE · MENU PRODUCT RECIPE DEDUCTIONS (16oz Baseline)']);
write_spreadsheet_csv_row($out, ['Product ID', 'Menu Product', 'Category', 'Base Price (PHP)', 'Ingredient Supply', 'Base Deduction', 'Unit']);

foreach ($recipeRows as $rr) {
    write_spreadsheet_csv_row($out, [
        '#' . $rr['product_id'],
        (string) $rr['product_name'],
        (string) $rr['category'],
        number_format((float) $rr['price'], 2, '.', ''),
        (string) $rr['supply_name'],
        number_format((float) $rr['deduction_amount'], 2, '.', ''),
        (string) $rr['unit_measure'],
    ]);
}

fclose($out);
