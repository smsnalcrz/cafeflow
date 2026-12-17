<?php

/**

 * transactions_api.php - Daily transaction records & E-receipt details API

 *

 * GET ?date=YYYY-MM-DD           -> List transactions for selected day with line summaries

 * GET ?transaction_id=123        -> Detailed e-receipt data for a single transaction

 * GET ?all=1                     -> List all transactions

 */

require_once __DIR__ . '/../core/db.php';

require_once __DIR__ . '/../core/auth.php';

require_once __DIR__ . '/../core/analytics_common.php';



// RBAC: Requires authenticated user (both Barista and Manager can inspect transactions & e-receipts)

$currentUser = require_login();
$userRole = strtolower(trim((string) ($currentUser['role'] ?? 'barista')));
release_session_lock();



require_method('GET');



$pdo = db();

$tz = new DateTimeZone('Asia/Manila');



cf_analytics_validate_scalar_params($_GET, [
    'transaction_id', 'date', 'start', 'end', 'start_date', 'end_date',
    'month', 'year', 'range', 'search', 'q', 'limit', 'payment_method', 'category',
], 400);

$tsCol = db_qi($pdo, 'timestamp');

// 1. Single Transaction E-Receipt
if (array_key_exists('transaction_id', $_GET) && trim($_GET['transaction_id']) !== '') {
    $txId = as_int(trim($_GET['transaction_id']), 1, 2147483647);
    if ($txId === null) {
        fail(422, 'Invalid transaction_id parameter.');
    }
    $st = $pdo->prepare(

        "SELECT transaction_id, cashier_user_id, total_amount, amount_paid, change_due,

                subtotal, tax, discount, discount_type, discount_rate, discount_id_no, discount_reason,

                status, payment_method, reference_number, cancelled_by_user_id, cancelled_at, cancellation_reason, {$tsCol}

           FROM transactions

          WHERE transaction_id = ?"

    );

    $st->execute([$txId]);

    $tx = $st->fetch();

    if (!$tx) {

        fail(404, 'Transaction not found.');

    }



    $itemStmt = $pdo->prepare(

        'SELECT ti.id, ti.product_id, ti.product_name, ti.quantity, ti.unit_price,

                mp.name AS current_name, mp.price AS current_price, mp.category

           FROM transaction_items ti

           LEFT JOIN menu_products mp ON mp.product_id = ti.product_id

          WHERE ti.transaction_id = ?

          ORDER BY ti.id ASC'

    );

    $itemStmt->execute([$txId]);

    $rawItems = $itemStmt->fetchAll();



    $items = [];

    $computedSubtotal = 0;

    foreach ($rawItems as $it) {

        $name = !empty($it['product_name']) ? $it['product_name'] : (!empty($it['current_name']) ? $it['current_name'] : 'Item #' . $it['product_id']);

        $unitPrice = (float) $it['unit_price'] > 0 ? (float) $it['unit_price'] : (float) ($it['current_price'] ?? 0);

        $qty = (int) $it['quantity'];

        $lineTotal = round($unitPrice * $qty, 2);

        $computedSubtotal += $lineTotal;



        $items[] = [

            'product_id' => (int) $it['product_id'],

            'name'       => $name,

            'category'   => $it['category'] ?? 'General',

            'quantity'   => $qty,

            'unit_price' => $unitPrice,

            'line_total' => $lineTotal,

        ];

    }



    $dt = new DateTimeImmutable($tx['timestamp'], $tz);

    $totalAmount = (float) $tx['total_amount'];

    $amountPaid = $tx['amount_paid'] !== null ? (float) $tx['amount_paid'] : $totalAmount;

    $changeDue = $tx['change_due'] !== null ? (float) $tx['change_due'] : max(0, $amountPaid - $totalAmount);



    send_json([

        'success'  => true,

        'business' => [

            'name'     => 'DK Cafe',

            'system'   => 'CafeFlow POS & Inventory',

            'address'  => 'Matabungkay, Lian, Batangas, Philippines',

            'contact'  => 'Tel: (+63) 9088-888-5061 · @dkmatabungkay',

        ],

        'receipt'  => [

            'transaction_id' => (int) $tx['transaction_id'],

            'receipt_no'     => sprintf('#%05d', $tx['transaction_id']),

            'timestamp'      => $dt->format('Y-m-d H:i:s'),

            'formatted_date' => $dt->format('l, F j, Y'),

            'formatted_time' => $dt->format('g:i:s A'),

            'status'               => $tx['status'],

            'payment_method'       => $tx['payment_method'],

            'reference_number'     => $tx['reference_number'] ?? null,

            'discount_type'        => $tx['discount_type'] ?? 'none',

            'discount_rate'        => (float) ($tx['discount_rate'] ?? 0),

            'discount_id_no'       => $tx['discount_id_no'] ?? null,

            'discount_reason'      => $tx['discount_reason'] ?? null,

            'cancelled_by_user_id' => $tx['cancelled_by_user_id'] ? (int) $tx['cancelled_by_user_id'] : null,

            'cancelled_at'         => $tx['cancelled_at'] ?? null,

            'cancellation_reason'  => $tx['cancellation_reason'] ?? null,

            'items'                => $items,

            'subtotal'             => $computedSubtotal,

            'tax'                  => (float) ($tx['tax'] ?? 0),

            'discount'             => (float) ($tx['discount'] ?? 0),

            'total_amount'         => $totalAmount,

            'amount_paid'          => $amountPaid,

            'change_due'           => $changeDue,

        ],

    ]);

}



// 2. Daily / Period / Filtered Transactions List

$dateParam  = isset($_GET['date'])  ? trim($_GET['date'])  : null;
$startParam = cf_analytics_resolve_alias($_GET, 'start', 'start_date', 400);
$endParam   = cf_analytics_resolve_alias($_GET, 'end', 'end_date', 400);
$monthParam = isset($_GET['month']) ? trim($_GET['month']) : null;
$yearParam  = isset($_GET['year'])  ? trim($_GET['year'])  : null;
$rangeParam = isset($_GET['range']) && trim($_GET['range']) !== '' ? strtolower(trim($_GET['range'])) : null;
$allParam   = !empty($_GET['all']);
$paymentMethodFilter = isset($_GET['payment_method']) && trim($_GET['payment_method']) !== ''
    ? strtolower(trim($_GET['payment_method']))
    : 'all';
if (!in_array($paymentMethodFilter, ['all', 'cash', 'gcash'], true)) {
    fail(422, 'Unsupported payment_method filter.');
}
$categoryFilter = isset($_GET['category']) && trim($_GET['category']) !== ''
    ? strtolower(trim($_GET['category']))
    : 'all';
if (!in_array($categoryFilter, ['all', 'drinks', 'snacks'], true)) {
    fail(422, 'Unsupported category filter.');
}
$limitParam = null;
if (isset($_GET['limit']) && trim($_GET['limit']) !== '') {
    $limitParam = as_int(trim($_GET['limit']), 1, 10000);
    if ($limitParam === null) {
        fail(422, 'Invalid limit parameter (must be 1 to 10000).');
    }
}
$offsetParam = 0;
if (isset($_GET['offset']) && trim($_GET['offset']) !== '') {
    $parsedOffset = as_int(trim($_GET['offset']), 0, 1000000);
    if ($parsedOffset === null) {
        fail(422, 'Invalid offset parameter (must be 0 to 1000000).');
    }
    $offsetParam = $parsedOffset;
}
if ($rangeParam !== null && !in_array($rangeParam, ['today', 'week', '7days', 'month', 'year', 'date', 'custom'], true)) {
    fail(422, 'Unsupported range parameter.');
}
if (($endParam !== null && $endParam !== '') && ($startParam === null || $startParam === '')) {
    fail(400, 'Start date is required when end date is specified.');
}
if (($startParam !== null && $startParam !== '') && ($endParam === null || $endParam === '') && !in_array($rangeParam, ['7days', 'week'], true)) {
    fail(400, 'End date is required when start date is specified.');
}

// Unified ledger: include all recorded transactions seamlessly
$includeMock = true;
$mockFilterSql = '';

$where = '';
$params = [];
$startDateStr = '';
$endDateStr   = '';
$periodLabel  = '';

$strictDate = static function (mixed $val, DateTimeZone $tz): ?DateTimeImmutable {
    if (!is_string($val) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $val, $m)) {
        return null;
    }
    $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3];
    if ($y < 2000 || $y > 2100 || !checkdate($mo, $d, $y)) {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $val, $tz);
    return ($dt && $dt->format('Y-m-d') === $val) ? $dt : null;
};

if ($allParam) {
    if ($userRole !== 'manager') {
        fail(403, 'Full historical ledger access is restricted to managers.');
    }
    $where = 'WHERE 1=1' . $mockFilterSql;
    $periodLabel = 'All Available Transactions';
} elseif ($rangeParam === 'year' || ($yearParam !== null && $yearParam !== '' && !$monthParam && !$dateParam)) {
    if ($userRole !== 'manager') {
        fail(403, 'Annual transaction history is restricted to managers.');
    }
    if ($yearParam !== null && $yearParam !== '') {
        if (!is_string($yearParam) || !preg_match('/^\d{4}$/', $yearParam)) {
            fail(400, 'Invalid year. Must be a 4-digit year between 2000 and 2100.');
        }
        $rawYear = (int)$yearParam;
    } else {
        $rawYear = (int)(new DateTimeImmutable('now', $tz))->format('Y');
    }
    if ($rawYear < 2000 || $rawYear > 2100) {
        fail(400, 'Invalid year. Must be between 2000 and 2100.');
    }
    $dtStart = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-01-01', $rawYear), $tz);
    $dtEnd   = $dtStart->modify('+1 year');
    $lastDay = $dtEnd->modify('-1 day');
    $where   = "WHERE {$tsCol} >= :start AND {$tsCol} < :end" . $mockFilterSql;
    $params[':start'] = $dtStart->format('Y-m-d 00:00:00');
    $params[':end']   = $dtEnd->format('Y-m-d 00:00:00');
    $startDateStr = $dtStart->format('Y-m-d');
    $endDateStr   = $lastDay->format('Y-m-d');
    $periodLabel  = sprintf('Year %04d', $rawYear);
} elseif ($startParam && $endParam) {
    $dtStart = $strictDate($startParam, $tz);
    $dtEndIn = $strictDate($endParam, $tz);
    if (!$dtStart || !$dtEndIn || $dtStart > $dtEndIn) {
        fail(400, 'Invalid start/end date range.');
    }
    $inclusiveDays = (int) $dtStart->diff($dtEndIn)->days + 1;
    if ($userRole !== 'manager' && ($rangeParam === 'custom' || $inclusiveDays > 31)) {
        fail(403, 'Extended custom historical date ranges are restricted to managers.');
    }
    if ($inclusiveDays > 730) {
        fail(422, 'Custom date range cannot exceed 730 inclusive days.');
    }
    $where = "WHERE {$tsCol} >= :start AND {$tsCol} < :end" . $mockFilterSql;
    $params[':start'] = $dtStart->format('Y-m-d 00:00:00');
    $params[':end']   = $dtEndIn->modify('+1 day')->format('Y-m-d 00:00:00');
    $startDateStr = $dtStart->format('Y-m-d');
    $endDateStr   = $dtEndIn->format('Y-m-d');
    $periodLabel  = ($startDateStr === $endDateStr) ? $startDateStr : "$startDateStr to $endDateStr";
} elseif ($dateParam !== null && $dateParam !== '') {
    $dtSingle = $strictDate($dateParam, $tz);
    if (!$dtSingle) {
        fail(400, 'Invalid date parameter. Use YYYY-MM-DD.');
    }
    $where = "WHERE {$tsCol} >= :start AND {$tsCol} < :end" . $mockFilterSql;
    $params[':start'] = $dtSingle->format('Y-m-d 00:00:00');
    $params[':end']   = $dtSingle->modify('+1 day')->format('Y-m-d 00:00:00');
    $startDateStr = $dtSingle->format('Y-m-d');
    $endDateStr   = $startDateStr;
    $periodLabel  = $startDateStr;
} elseif ($monthParam !== null && $monthParam !== '') {
    if (!is_string($monthParam) || !preg_match('/^(\d{4})-(\d{2})$/', $monthParam, $mm) || (int)$mm[1] < 2000 || (int)$mm[1] > 2100 || (int)$mm[2] < 1 || (int)$mm[2] > 12) {
        fail(400, 'Invalid month parameter. Use YYYY-MM.');
    }
    $dtStart = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-01', (int)$mm[1], (int)$mm[2]), $tz);
    $dtEnd   = $dtStart->modify('+1 month');
    $lastDay = $dtEnd->modify('-1 day');
    $where   = "WHERE {$tsCol} >= :start AND {$tsCol} < :end" . $mockFilterSql;
    $params[':start'] = $dtStart->format('Y-m-d 00:00:00');
    $params[':end']   = $dtEnd->format('Y-m-d 00:00:00');
    $startDateStr = $dtStart->format('Y-m-d');
    $endDateStr   = $lastDay->format('Y-m-d');
    $periodLabel  = $dtStart->format('F Y');
} elseif ($rangeParam === '7days' || $rangeParam === 'week') {
    $dtStart = $startParam ? $strictDate($startParam, $tz) : (new DateTimeImmutable('today', $tz))->modify('-6 days');
    if ($startParam && !$dtStart) {
        fail(400, 'Invalid start date parameter. Use YYYY-MM-DD.');
    }
    $dtEnd   = $dtStart->modify('+7 days');
    $lastDay = $dtStart->modify('+6 days');
    $where   = "WHERE {$tsCol} >= :start AND {$tsCol} < :end" . $mockFilterSql;
    $params[':start'] = $dtStart->format('Y-m-d 00:00:00');
    $params[':end']   = $dtEnd->format('Y-m-d 00:00:00');
    $startDateStr = $dtStart->format('Y-m-d');
    $endDateStr   = $lastDay->format('Y-m-d');
    $periodLabel  = $dtStart->format('M j, Y') . ' – ' . $lastDay->format('M j, Y');
} else {
    // Default to today
    $today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
    $where = "WHERE {$tsCol} >= :start AND {$tsCol} < :end" . $mockFilterSql;
    $params[':start'] = $today . ' 00:00:00';
    $params[':end']   = (new DateTimeImmutable($today, $tz))->modify('+1 day')->format('Y-m-d 00:00:00');
    $startDateStr = $today;
    $endDateStr   = $today;
    $periodLabel  = $today;
}

// Optional payment_method and category filters (composable with period & search)
if ($paymentMethodFilter === 'cash') {
    $where .= " AND payment_method = 'Cash'";
} elseif ($paymentMethodFilter === 'gcash') {
    $where .= " AND payment_method = 'GCash'";
}
if ($categoryFilter !== 'all') {
    $catSqlExpr = cf_analytics_macro_category_sql("COALESCE(mp_cat.category, 'Other')");
    $targetMacro = $categoryFilter === 'drinks' ? "'drinks'" : "'snacks'";
    $where .= " AND transaction_id IN (
        SELECT ti_cat.transaction_id
          FROM transaction_items ti_cat
          LEFT JOIN menu_products mp_cat ON mp_cat.product_id = ti_cat.product_id
         WHERE ({$catSqlExpr}) = {$targetMacro}
    )";
}

// Optional search filter by receipt #, payment method, status, reference #, or item name
$searchParam = trim($_GET['search'] ?? ($_GET['q'] ?? ''));
if ($searchParam !== '') {
    if (cf_str_len($searchParam) > 100) {
        fail(422, 'Search query cannot exceed 100 characters.');
    }
    $cleanId = ltrim($searchParam, '#');
    $escaped = cf_escape_like($searchParam);
    $like = '%' . $escaped . '%';
    $ilike = db_ilike($pdo);
    if (ctype_digit($cleanId)) {
        if (strlen($cleanId) <= 10 && (int) $cleanId >= 1 && (int) $cleanId <= 2147483647) {
            $where .= " AND (transaction_id = :s_id OR reference_number {$ilike} :s_ref)";
            $params[':s_id'] = (int) $cleanId;
            $params[':s_ref'] = $like;
        } else {
            $where .= " AND reference_number {$ilike} :s_ref";
            $params[':s_ref'] = $like;
        }
    } else {
        $where .= " AND (payment_method {$ilike} :s_pay
                     OR status {$ilike} :s_stat
                     OR reference_number {$ilike} :s_ref
                     OR discount_type {$ilike} :s_disc
                     OR transaction_id IN (
                         SELECT ti_sub.transaction_id FROM transaction_items ti_sub 
                         LEFT JOIN menu_products mp_sub ON mp_sub.product_id = ti_sub.product_id 
                         WHERE ti_sub.product_name {$ilike} :s_item1 OR mp_sub.name {$ilike} :s_item2
                     ))";
        $params[':s_pay']   = $like;
        $params[':s_stat']  = $like;
        $params[':s_ref']   = $like;
        $params[':s_disc']  = $like;
        $params[':s_item1'] = $like;
        $params[':s_item2'] = $like;
    }
}

$effectiveLimit = $limitParam !== null ? $limitParam : ($rangeParam === 'year' && empty($searchParam) ? 250 : null);
$limitSql = '';
if ($effectiveLimit !== null) {
    $limitSql = 'LIMIT ' . ($effectiveLimit + 1) . ($offsetParam > 0 ? (' OFFSET ' . $offsetParam) : '');
}

$st = $pdo->prepare(

    "SELECT transaction_id, cashier_user_id, total_amount, amount_paid, change_due,

            subtotal, tax, discount, discount_type, discount_rate, discount_id_no,

            status, payment_method, reference_number, cancelled_at, cancellation_reason, {$tsCol}

       FROM transactions

      $where

      ORDER BY {$tsCol} DESC, transaction_id DESC {$limitSql}"

);

$st->execute($params);

$txRows = $st->fetchAll();

$hasMore = false;
if ($effectiveLimit !== null && count($txRows) > $effectiveLimit) {
    $hasMore = true;
    $txRows = array_slice($txRows, 0, $effectiveLimit);
}



if (empty($txRows)) {
    send_json([
        'success'      => true,
        'date'         => $dateParam ?? $startDateStr,
        'start_date'   => $startDateStr,
        'end_date'     => $endDateStr,
        'period'       => $periodLabel,
        'count'        => 0,
        'has_more'     => false,
        'next_offset'  => $offsetParam,
        'total_sales'  => 0.00,
        'transactions' => [],
    ]);
}



// Fetch items for all these transactions in one query for efficiency

$txIds = array_column($txRows, 'transaction_id');

$inMarks = implode(',', array_fill(0, count($txIds), '?'));



$itemsStmt = $pdo->prepare(

    "SELECT ti.transaction_id, ti.product_id, ti.product_name, ti.quantity, ti.unit_price,

            mp.name AS current_name, mp.price AS current_price

       FROM transaction_items ti

       LEFT JOIN menu_products mp ON mp.product_id = ti.product_id

      WHERE ti.transaction_id IN ($inMarks)

      ORDER BY ti.id ASC"

);

$itemsStmt->execute($txIds);

$allItems = $itemsStmt->fetchAll();



$itemsByTx = [];

foreach ($allItems as $it) {

    $tId = (int) $it['transaction_id'];

    $name = !empty($it['product_name']) ? $it['product_name'] : (!empty($it['current_name']) ? $it['current_name'] : 'Item #' . $it['product_id']);

    $price = (float) $it['unit_price'] > 0 ? (float) $it['unit_price'] : (float) ($it['current_price'] ?? 0);

    $qty = (int) $it['quantity'];



    $itemsByTx[$tId][] = [

        'product_id' => (int) $it['product_id'],

        'name'       => $name,

        'quantity'   => $qty,

        'unit_price' => $price,

        'line_total' => round($price * $qty, 2),

    ];

}



$totalDaySales = 0;

$transactions = [];



foreach ($txRows as $tx) {

    $tId = (int) $tx['transaction_id'];

    $tItems = $itemsByTx[$tId] ?? [];

    $total = (float) $tx['total_amount'];

    if (($tx['status'] ?? '') === 'Completed') {
        $totalDaySales += $total;
    }



    $summaryParts = [];

    $itemCount = 0;

    foreach ($tItems as $item) {

        $summaryParts[] = $item['quantity'] . '× ' . $item['name'];

        $itemCount += $item['quantity'];

    }



    $dt = new DateTimeImmutable($tx['timestamp'], $tz);

    $paid = $tx['amount_paid'] !== null ? (float) $tx['amount_paid'] : $total;

    $change = $tx['change_due'] !== null ? (float) $tx['change_due'] : max(0, $paid - $total);



    $transactions[] = [

        'transaction_id' => $tId,

        'receipt_no'     => sprintf('#%05d', $tId),

        'timestamp'      => $dt->format('Y-m-d H:i:s'),

        'formatted_time' => $dt->format('g:i A'),

        'formatted_date' => $dt->format('M j, Y'),

        'formatted_datetime' => $dt->format('M j, Y · g:i A'),

        'total_amount'   => $total,

        'amount_paid'    => $paid,

        'change_due'     => $change,

        'payment_method'   => $tx['payment_method'],
        'reference_number' => $tx['reference_number'] ?? null,

        'status'         => $tx['status'],

        'items_count'    => $itemCount,

        'items_summary'  => implode(', ', $summaryParts),

        'items'          => $tItems,

    ];

}



send_json([
    'success'      => true,
    'date'         => $dateParam ?? $startDateStr,
    'start_date'   => $startDateStr,
    'end_date'     => $endDateStr,
    'period'       => $periodLabel,
    'count'        => count($transactions),
    'has_more'     => $hasMore,
    'next_offset'  => $offsetParam + count($transactions),
    'total_sales'  => round($totalDaySales, 2),
    'transactions' => $transactions,
]);

