<?php
/**
 * CafeFlow - Sales Report API
 *
 * GET report.php?range=today|week|7days|month|date|year|custom
 *   &date=YYYY-MM-DD&start=YYYY-MM-DD&end=YYYY-MM-DD&start_date=YYYY-MM-DD&end_date=YYYY-MM-DD
 *   &month=YYYY-MM&year=YYYY&payment_method=all|cash|gcash&category=all|drinks|snacks
 */
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/report_analytics.php';

// RBAC: Both Barista and Manager can view operational sales reports; annual & custom ranges are manager-only
$currentUser = require_role(['barista', 'manager']);
release_session_lock();

require_method('GET');

$userRole = strtolower(trim((string) ($currentUser['role'] ?? 'barista')));
$tz = cf_analytics_tz();
$now = new DateTimeImmutable('now', $tz);

cf_analytics_validate_scalar_params($_GET, [
    'range',
    'date',
    'month',
    'year',
    'start',
    'end',
    'start_date',
    'end_date',
    'format',
    'payment_method',
    'category',
], 400);

$rangeParam = is_string($_GET['range'] ?? null) ? strtolower(trim($_GET['range'])) : null;
$dateParam  = is_string($_GET['date'] ?? null)  ? trim($_GET['date'])  : null;
$monthParam = is_string($_GET['month'] ?? null) ? trim($_GET['month']) : null;
$yearParam  = is_string($_GET['year'] ?? null)  ? trim($_GET['year'])  : null;
$startParam = cf_analytics_resolve_alias($_GET, 'start', 'start_date', 400);
$endParam   = cf_analytics_resolve_alias($_GET, 'end', 'end_date', 400);

$format = is_string($_GET['format'] ?? null) ? trim(strtolower($_GET['format'])) : 'json';
if ($format === '') {
    $format = 'json';
}
if ($format !== 'json') {
    fail(422, 'Unsupported report format.');
}

$paymentMethod = is_string($_GET['payment_method'] ?? null) && trim($_GET['payment_method']) !== ''
    ? strtolower(trim($_GET['payment_method']))
    : 'all';
if (!in_array($paymentMethod, ['all', 'cash', 'gcash'], true)) {
    fail(422, 'Unsupported payment_method filter. Supported values are all, cash, and gcash.');
}

$categoryFilter = is_string($_GET['category'] ?? null) && trim($_GET['category']) !== ''
    ? strtolower(trim($_GET['category']))
    : 'all';
if (!in_array($categoryFilter, ['all', 'drinks', 'snacks'], true)) {
    fail(422, 'Unsupported category filter. Supported values are all, drinks, and snacks.');
}

// Strict parser YYYY-MM-DD within 2000..2100
$parseDate = static fn(?string $str, DateTimeZone $tzObj): ?DateTimeImmutable => cf_analytics_parse_iso_date($str, $tzObj);

if ($yearParam !== null && $yearParam !== '' && !preg_match('/^\d{4}$/', $yearParam)) {
    fail(400, 'Invalid year. Must be a 4-digit year between 2000 and 2100.');
}
if (($endParam !== null && $endParam !== '') && ($startParam === null || $startParam === '')) {
    fail(400, 'Start date is required when end date is specified.');
}
if ($rangeParam === 'custom' && (($startParam === null || $startParam === '') || ($endParam === null || $endParam === ''))) {
    fail(400, 'Both start and end dates are required for custom range.');
}

$rangeType = 'today';
$label = '';
$startDateStr = '';
$endDateStr = '';
$rawYear = (int) $now->format('Y');

// 1. Specific Year (?range=year&year=YYYY or ?year=YYYY)
if ($rangeParam === 'year' || ($yearParam !== null && $yearParam !== '' && preg_match('/^\d{4}$/', $yearParam) && !$monthParam)) {
    if ($userRole !== 'manager') {
        fail(403, 'Annual strategic analytics are restricted to store managers.');
    }
    $rawYear = (int) ($yearParam !== null && $yearParam !== '' ? $yearParam : $now->format('Y'));
    if ($rawYear < 2000 || $rawYear > 2100) {
        fail(400, 'Invalid year. Must be between 2000 and 2100.');
    }
    $dtStart   = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-01-01', $rawYear), $tz);
    $dtEnd     = $dtStart->modify('+1 year');
    $dtEndUser = $dtEnd->modify('-1 day');

    $rangeType    = 'year';
    $label        = sprintf('Year %04d (Annual Analytics)', $rawYear);
    $startDateStr = $dtStart->format('Y-m-d');
    $endDateStr   = $dtEndUser->format('Y-m-d');
}
// 2. Specific Month (?month=YYYY-MM or ?range=month&month=YYYY-MM)
elseif ($monthParam || ($rangeParam === 'month' && ($monthParam || ($startParam && preg_match('/^\d{4}-\d{2}$/', $startParam))))) {
    $rawMonth = $monthParam ?? $startParam;
    if (cf_valid_iso_month($rawMonth, 2000, 2100) === null) {
        fail(400, 'Invalid month format or range. Use YYYY-MM between 2000 and 2100.');
    }
    preg_match('/^(\d{4})-(\d{2})$/', (string) $rawMonth, $m);
    $year = (int) $m[1];
    $month = (int) $m[2];

    $dtStart   = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-%02d-01', $year, $month), $tz);
    $dtEnd     = $dtStart->modify('+1 month');
    $dtEndUser = $dtEnd->modify('-1 day');

    $rangeType    = 'month';
    $label        = $dtStart->format('F Y');
    $startDateStr = $dtStart->format('Y-m-d');
    $endDateStr   = $dtEndUser->format('Y-m-d');
}
// 3. Specific 7-Day Window (?range=7days&start=YYYY-MM-DD)
elseif ($rangeParam === '7days' || $rangeParam === '7day' || $rangeParam === 'week_custom' || ($rangeParam === 'week' && ($startParam || $dateParam))) {
    $rawStart = $startParam ?? $dateParam;
    if ($rawStart) {
        $dtStart = $parseDate($rawStart, $tz);
        if (!$dtStart) {
            fail(400, 'Invalid start date format. Use YYYY-MM-DD.');
        }
    } else {
        $dtStart = (new DateTimeImmutable('today', $tz))->modify('-6 days');
    }
    $dtEnd     = $dtStart->modify('+7 days');
    $dtEndUser = $dtStart->modify('+6 days');

    $rangeType    = '7days';
    $label        = $dtStart->format('M j, Y') . ' – ' . $dtEndUser->format('M j, Y') . ' (7 Days)';
    $startDateStr = $dtStart->format('Y-m-d');
    $endDateStr   = $dtEndUser->format('Y-m-d');
}
// 4. Specific Single Date (?range=date&date=YYYY-MM-DD or ?start=YYYY-MM-DD without end)
elseif ($rangeParam === 'date' || ($dateParam !== null && $dateParam !== '') || ($startParam && !$endParam && $rangeParam !== 'custom')) {
    $rawDate = ($dateParam !== null && $dateParam !== '') ? $dateParam : $startParam;
    $dtStart = $parseDate($rawDate, $tz);
    if (!$dtStart) {
        fail(400, 'Invalid date format. Use YYYY-MM-DD.');
    }
    $dtEnd     = $dtStart->modify('+1 day');
    $dtEndUser = $dtStart;

    $rangeType    = 'date';
    $label        = $dtStart->format('l, F j, Y');
    $startDateStr = $dtStart->format('Y-m-d');
    $endDateStr   = $dtStart->format('Y-m-d');
}
// 5. Custom Range (?range=custom&start_date=YYYY-MM-DD&end_date=YYYY-MM-DD or ?start=...&end=...)
elseif ($rangeParam === 'custom' || ($startParam && $endParam)) {
    if ($userRole !== 'manager') {
        fail(403, 'Custom historical date ranges require manager authorization.');
    }
    $dtStart   = $parseDate($startParam, $tz);
    $dtEndUser = $parseDate($endParam, $tz);
    if (!$dtStart || !$dtEndUser) {
        fail(400, 'Invalid date format. Use YYYY-MM-DD.');
    }
    if ($dtEndUser < $dtStart) {
        fail(400, 'End date cannot be before start date.');
    }
    $inclusiveDays = (int) $dtStart->diff($dtEndUser)->days + 1;
    if ($inclusiveDays > 730) {
        fail(422, 'Custom report range cannot exceed 730 inclusive days.');
    }
    $dtEnd = $dtEndUser->modify('+1 day');

    $rangeType    = 'custom';
    $startDateStr = $dtStart->format('Y-m-d');
    $endDateStr   = $dtEndUser->format('Y-m-d');
    $label        = ($startDateStr === $endDateStr)
        ? $dtStart->format('l, F j, Y')
        : ($dtStart->format('M j, Y') . ' – ' . $dtEndUser->format('M j, Y'));
}
// 6. Presets ('today', 'week', 'month', 'year')
else {
    $preset = ($rangeParam !== null && $rangeParam !== '') ? $rangeParam : 'today';
    if ($preset === 'today') {
        $dtStart      = new DateTimeImmutable('today', $tz);
        $dtEnd        = $dtStart->modify('+1 day');
        $dtEndUser    = $dtStart;
        $rangeType    = 'today';
        $label        = 'Today (' . $dtStart->format('M j, Y') . ')';
        $startDateStr = $dtStart->format('Y-m-d');
        $endDateStr   = $dtStart->format('Y-m-d');
    } elseif ($preset === 'week') {
        $todayDt      = new DateTimeImmutable('today', $tz);
        $dtEnd        = $todayDt->modify('+1 day');
        $dtStart      = $todayDt->modify('-6 days');
        $dtEndUser    = $todayDt;
        $rangeType    = 'week';
        $label        = 'Last 7 days (' . $dtStart->format('M j') . ' – ' . $todayDt->format('M j, Y') . ')';
        $startDateStr = $dtStart->format('Y-m-d');
        $endDateStr   = $todayDt->format('Y-m-d');
    } elseif ($preset === 'month') {
        $dtStart      = new DateTimeImmutable('first day of this month 00:00:00', $tz);
        $dtEnd        = $dtStart->modify('+1 month');
        $dtEndUser    = $dtEnd->modify('-1 day');
        $rangeType    = 'month';
        $label        = 'This month (' . $dtStart->format('F Y') . ')';
        $startDateStr = $dtStart->format('Y-m-d');
        $endDateStr   = $dtEndUser->format('Y-m-d');
    } elseif ($preset === 'year') {
        if ($userRole !== 'manager') {
            fail(403, 'Annual strategic analytics are restricted to store managers.');
        }
        $rawYear      = (int) $now->format('Y');
        $dtStart      = DateTimeImmutable::createFromFormat('!Y-m-d', sprintf('%04d-01-01', $rawYear), $tz);
        $dtEnd        = $dtStart->modify('+1 year');
        $dtEndUser    = $dtEnd->modify('-1 day');
        $rangeType    = 'year';
        $label        = sprintf('Year %04d (Annual Analytics)', $rawYear);
        $startDateStr = $dtStart->format('Y-m-d');
        $endDateStr   = $dtEndUser->format('Y-m-d');
    } else {
        fail(422, 'Unknown report range.');
    }
}

$startStr = $dtStart->format('Y-m-d 00:00:00');
$endStr   = $dtEnd->format('Y-m-d 00:00:00');
$requestedDays = (int) $dtStart->diff($dtEndUser)->days + 1;
$granularity = cf_analytics_granularity($requestedDays);

// Unified ledger policy preserved: include all recorded transactions (historical/seeded & live POS)
$filterOnlyReal = false;
$mockFilterSql = '';

$pdo = db();
$tsCol = db_qi($pdo, 'timestamp');
$dateWasteExpr = db_date_expr($pdo, 'wl.wasted_at');
$yearTxExpr = db_year_expr($pdo, $tsCol);

// -----------------------------------------------------------------------------
// Unified Scoped Scan (Summary, Series, Products, Payments, Categories)
// -----------------------------------------------------------------------------
$scan = cf_report_scan_window(
    $pdo,
    $startStr,
    $endStr,
    $granularity,
    $paymentMethod,
    $categoryFilter,
    $mockFilterSql
);

$analyticsV2 = cf_report_build_analytics_v2($pdo, [
    'dt_start'        => $dtStart,
    'dt_end_user'     => $dtEndUser,
    'dt_end_excl'     => $dtEnd,
    'now_manila'      => $now,
    'payment_method'  => $paymentMethod,
    'category'        => $categoryFilter,
    'role'            => $userRole,
    'mock_filter_sql' => $mockFilterSql,
], $scan);

// -----------------------------------------------------------------------------
// Available completed sales years (managers only for annual selector)
// -----------------------------------------------------------------------------
$availableYears = [];
if ($userRole === 'manager') {
    try {
        $yrSql = "SELECT DISTINCT {$yearTxExpr} AS yr FROM transactions WHERE status = 'Completed' ORDER BY yr DESC";
        $yStmt = $pdo->query($yrSql);
        $availableYears = array_map(static fn($r): int => (int) $r['yr'], $yStmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (\Throwable $e) {
        $availableYears = [];
    }
    if (empty($availableYears)) {
        $availableYears = [(int) $now->format('Y')];
    }
}

// -----------------------------------------------------------------------------
// Waste & Loss Tracking for reporting window (store-wide for date window)
// -----------------------------------------------------------------------------
$wasteMockJoin = $filterOnlyReal ? ' LEFT JOIN transactions t ON t.transaction_id = wl.transaction_id ' : '';
$wasteMockWhere = $filterOnlyReal
    ? " AND ((wl.transaction_id IS NULL AND wl.reason NOT LIKE '%[Mock]%') OR (wl.transaction_id IS NOT NULL AND (t.is_mock = 0 OR t.is_mock IS NULL)))"
    : '';

$wasteStmt = $pdo->prepare("
    SELECT
        COUNT(DISTINCT wl.waste_id)        AS total_waste_events,
        COUNT(DISTINCT wl.transaction_id) AS distinct_cancelled_orders,
        COALESCE(SUM(wl.cost_cents), 0)    AS total_material_cost_cents,
        COALESCE(SUM(wl.estimated_cost_php), 0.00) AS total_material_cost_php,
        COALESCE(SUM(CASE WHEN wl.unit = 'g' THEN wl.amount_wasted ELSE 0 END), 0.00)   AS total_wasted_g,
        COALESCE(SUM(CASE WHEN wl.unit = 'ml' THEN wl.amount_wasted ELSE 0 END), 0.00)  AS total_wasted_ml,
        COALESCE(SUM(CASE WHEN wl.unit = 'pcs' THEN wl.amount_wasted ELSE 0 END), 0.00) AS total_wasted_pcs
    FROM waste_log wl
    {$wasteMockJoin}
    WHERE wl.wasted_at >= :start AND wl.wasted_at < :end {$wasteMockWhere}
");
$wasteStmt->execute([':start' => $startStr, ':end' => $endStr]);
$wSum = $wasteStmt->fetch(PDO::FETCH_ASSOC) ?: [
    'total_waste_events' => 0,
    'distinct_cancelled_orders' => 0,
    'total_material_cost_cents' => 0,
    'total_material_cost_php' => 0.0,
    'total_wasted_g' => 0.0,
    'total_wasted_ml' => 0.0,
    'total_wasted_pcs' => 0.0,
];

$cancelledLossStmt = $pdo->prepare("
    SELECT
        COUNT(transaction_id) AS cancelled_orders,
        COALESCE(SUM(total_amount), 0.00) AS income_loss_php
    FROM transactions
    WHERE COALESCE(cancelled_at, {$tsCol}) >= :start AND COALESCE(cancelled_at, {$tsCol}) < :end
      AND status IN ('Cancelled', 'Voided') {$mockFilterSql}
");
$cancelledLossStmt->execute([':start' => $startStr, ':end' => $endStr]);
$cLoss = $cancelledLossStmt->fetch(PDO::FETCH_ASSOC) ?: ['cancelled_orders' => 0, 'income_loss_php' => 0.0];

$wasteTrendStmt = $pdo->prepare("
    SELECT
        {$dateWasteExpr} AS waste_date,
        COUNT(DISTINCT wl.waste_id) AS events,
        COALESCE(SUM(wl.estimated_cost_php), 0.00) AS cost_php
    FROM waste_log wl
    {$wasteMockJoin}
    WHERE wl.wasted_at >= :start AND wl.wasted_at < :end {$wasteMockWhere}
    GROUP BY waste_date
    ORDER BY waste_date ASC
");
$wasteTrendStmt->execute([':start' => $startStr, ':end' => $endStr]);
$wasteTrend = $wasteTrendStmt->fetchAll(PDO::FETCH_ASSOC);

// -----------------------------------------------------------------------------
// Legacy Breakdowns (Preserving Exact Shapes from Scoped Scan)
// -----------------------------------------------------------------------------
$days = [];
foreach ($scan['day_stats'] as $dStr => $dData) {
    $days[] = [
        'day'    => $dStr,
        'orders' => (int) $dData['orders'],
        'total'  => round($dData['net_cents'] / 100.0, 2),
        'cash'   => round($dData['cash_cents'] / 100.0, 2),
        'gcash'  => round($dData['gcash_cents'] / 100.0, 2),
    ];
}
usort($days, static fn($a, $b): int => strcmp((string) $b['day'], (string) $a['day']));

$hours = [];
if ($rangeType === 'date' || $rangeType === 'today' || $startDateStr === $endDateStr) {
    foreach ($scan['hour_stats'] as $hNum => $hData) {
        $hours[] = [
            'hour'   => (int) $hNum,
            'orders' => (int) $hData['orders'],
            'total'  => round($hData['net_cents'] / 100.0, 2),
        ];
    }
    usort($hours, static fn($a, $b): int => $a['hour'] <=> $b['hour']);
}

$monthlyBreakdown = [];
$bestMonth = null;
$lowestMonth = null;
$bestDay = null;

if ($rangeType === 'year') {
    $dayCountByMonth = [];
    foreach ($scan['day_stats'] as $dStr => $ignored) {
        $mk = substr($dStr, 0, 7);
        $dayCountByMonth[$mk] = ($dayCountByMonth[$mk] ?? 0) + 1;
    }

    $prevRevenue = null;
    $maxMonthRev = -1.0;
    $minMonthRev = PHP_FLOAT_MAX;

    for ($m = 1; $m <= 12; $m++) {
        $dtM = DateTimeImmutable::createFromFormat('!Y-n', sprintf('%04d-%d', $rawYear, $m), $tz);
        $mKey = sprintf('%04d-%02d', $rawYear, $m);
        $mName = $dtM->format('M');
        $mFullName = $dtM->format('F');
        $daysInMonth = (int) $dtM->format('t');

        $mData = $scan['month_stats'][$mKey] ?? null;
        $orders = $mData ? (int) $mData['orders'] : 0;
        $rev = $mData ? round($mData['net_cents'] / 100.0, 2) : 0.0;
        $cash = $mData ? round($mData['cash_cents'] / 100.0, 2) : 0.0;
        $gcash = $mData ? round($mData['gcash_cents'] / 100.0, 2) : 0.0;
        $activeDays = (int) ($dayCountByMonth[$mKey] ?? 0);

        $momGrowth = null;
        if ($prevRevenue !== null && $prevRevenue > 0) {
            $momGrowth = round((($rev - $prevRevenue) / $prevRevenue) * 100, 1);
        }

        $monthlyBreakdown[] = [
            'month_num'         => $m,
            'month'             => $mKey,
            'month_name'        => $mName,
            'month_full'        => $mFullName,
            'days_in_month'     => $daysInMonth,
            'operating_days'    => $activeDays,
            'orders'            => $orders,
            'total'             => $rev,
            'cash'              => $cash,
            'gcash'             => $gcash,
            'avg_daily_revenue' => $activeDays > 0 ? round($rev / $activeDays, 2) : 0.0,
            'aov'               => $orders > 0 ? round($rev / $orders, 2) : 0.0,
            'mom_growth_pct'    => $momGrowth,
        ];

        if ($orders > 0) {
            if ($rev > $maxMonthRev) {
                $maxMonthRev = $rev;
                $bestMonth = ['month' => $mKey, 'name' => $mFullName, 'total' => $rev, 'orders' => $orders];
            }
            if ($rev < $minMonthRev) {
                $minMonthRev = $rev;
                $lowestMonth = ['month' => $mKey, 'name' => $mFullName, 'total' => $rev, 'orders' => $orders];
            }
        }
        $prevRevenue = $rev;
    }

    if (!empty($days)) {
        $bestDayVal = -1.0;
        foreach ($days as $d) {
            if ($d['total'] > $bestDayVal) {
                $bestDayVal = $d['total'];
                $bestDay = ['date' => $d['day'], 'total' => $d['total'], 'orders' => $d['orders']];
            }
        }
    }
}

$productPerformance = [];
if ($rangeType === 'year') {
    $totalYearItemsRevenue = max(1.0, (float) $scan['revenue']);
    foreach ($scan['variants'] as $vr) {
        $grossRev = round($vr['gross_cents'] / 100.0, 2);
        $allocRev = round($vr['net_cents'] / 100.0, 2);
        $avgPrice = $vr['row_count'] > 0 ? round($vr['unit_price_sum'] / $vr['row_count'], 2) : 0.0;
        $productPerformance[] = [
            'name'              => $vr['name'],
            'category'          => $vr['category'],
            'macro_category'    => $vr['macro_category'],
            'size_code'         => $vr['size_code'],
            'size_label'        => $vr['size_label'],
            'size_oz'           => $vr['size_oz'],
            'qty'               => $vr['qty'],
            'revenue'           => $grossRev,
            'allocated_revenue' => $allocRev,
            'avg_unit_price'    => $avgPrice,
            'revenue_share_pct' => round(($grossRev / $totalYearItemsRevenue) * 100, 2),
        ];
    }
}

$totOrders = (int) $scan['orders'];
$totSales = (float) $scan['revenue'];
$operatingDays = (int) $scan['operating_days'];
$totalCalendarDays = ($rangeType === 'year') ? ((int) $dtStart->format('L') ? 366 : 365) : max(1, $requestedDays);
$firstDate = !empty($days) ? $days[count($days) - 1]['day'] : null;
$lastDate = !empty($days) ? $days[0]['day'] : null;
$mockOrders = (int) $scan['mock_orders'];
$realOrders = (int) $scan['real_orders'];

$dataHealth = [
    'dataset_type'        => ($mockOrders + $realOrders > 0) ? 'actual' : 'empty',
    'is_mock'             => $mockOrders > 0,
    'mock_orders'         => $mockOrders,
    'real_orders'         => $realOrders,
    'operating_days'      => $operatingDays,
    'total_calendar_days' => $totalCalendarDays,
    'coverage_pct'        => round(($operatingDays / max(1, $totalCalendarDays)) * 100, 1),
    'first_date'          => $firstDate,
    'last_date'           => $lastDate,
];

$drinksMacro = $scan['macro_summary']['drinks'];
$snacksMacro = $scan['macro_summary']['snacks'];
$drinksRevGross = round($drinksMacro['gross_cents'] / 100.0, 2);
$snacksRevGross = round($snacksMacro['gross_cents'] / 100.0, 2);
$totalCatQty = ($categoryFilter === 'snacks' ? 0 : $drinksMacro['units']) + ($categoryFilter === 'drinks' ? 0 : $snacksMacro['units']);
$totalCatRev = ($categoryFilter === 'snacks' ? 0.0 : $drinksRevGross) + ($categoryFilter === 'drinks' ? 0.0 : $snacksRevGross);

$topItemsLegacy = [];
foreach (array_slice($scan['products'], 0, 100) as $pr) {
    $topItemsLegacy[] = [
        'product_id'        => $pr['product_id'],
        'name'              => $pr['name'],
        'category'          => $pr['category'],
        'macro_category'    => $pr['macro_category'],
        'qty'               => $pr['units'],
        'revenue'           => $pr['gross_revenue'],
        'allocated_revenue' => $pr['revenue'],
        'distinct_orders'   => $pr['distinct_orders'],
    ];
}

send_json([
    'success'             => true,
    'range'               => $rangeType,
    'label'               => $label,
    'start_date'          => $startDateStr,
    'end_date'            => $endDateStr,
    'year'                => ($rangeType === 'year' ? $rawYear : null),
    'available_years'     => $availableYears,
    'summary'             => [
        'orders'            => $totOrders,
        'items_sold'        => (int) $scan['units'],
        'total'             => $totSales,
        'total_discount'    => (float) $scan['discount'],
        'cash'              => (float) $scan['cash'],
        'gcash'             => (float) $scan['gcash'],
        'other_payment'     => (float) $scan['other_payment'],
        'pending'           => (int) $scan['status_counts']['pending'],
        'cancelled'         => (int) $scan['status_counts']['cancelled'],
        'voided'            => (int) $scan['status_counts']['voided'],
        'real_orders'       => $realOrders,
        'mock_orders'       => $mockOrders,
        'real_total'        => (float) $scan['real_total'],
        'mock_total'        => (float) $scan['mock_total'],
        'include_mock'      => !$filterOnlyReal,
        'aov'               => $totOrders > 0 ? round($totSales / $totOrders, 2) : 0.0,
        'avg_daily_revenue' => $operatingDays > 0 ? round($totSales / $operatingDays, 2) : 0.0,
        'best_month'        => $bestMonth,
        'lowest_month'      => $lowestMonth,
        'best_day'          => $bestDay,
    ],
    'data_health'         => $dataHealth,
    'monthly_breakdown'   => $monthlyBreakdown,
    'product_performance' => $productPerformance,
    'top_items'           => $topItemsLegacy,
    'category_summary'    => [
        'drinks_qty'             => $categoryFilter === 'snacks' ? 0 : (int) $drinksMacro['units'],
        'drinks_revenue'         => $categoryFilter === 'snacks' ? 0.0 : $drinksRevGross,
        'drinks_net_revenue'     => $categoryFilter === 'snacks' ? 0.0 : round($drinksMacro['net_cents'] / 100.0, 2),
        'drinks_distinct_orders' => $categoryFilter === 'snacks' ? 0 : (int) $drinksMacro['orders'],
        'snacks_qty'             => $categoryFilter === 'drinks' ? 0 : (int) $snacksMacro['units'],
        'snacks_revenue'         => $categoryFilter === 'drinks' ? 0.0 : $snacksRevGross,
        'snacks_net_revenue'     => $categoryFilter === 'drinks' ? 0.0 : round($snacksMacro['net_cents'] / 100.0, 2),
        'snacks_distinct_orders' => $categoryFilter === 'drinks' ? 0 : (int) $snacksMacro['orders'],
        'total_qty'              => $totalCatQty,
        'total_revenue'          => round($totalCatRev, 2),
    ],
    'by_day'              => $days,
    'by_hour'             => $hours,
    'by_category'         => array_map(static fn(array $r): array => [
        'category'          => $r['category'],
        'qty'               => (int) $r['qty'],
        'revenue'           => round($r['gross_cents'] / 100.0, 2),
        'allocated_revenue' => round($r['net_cents'] / 100.0, 2),
    ], $scan['sub_categories']),
    'waste_summary'       => [
        'events_count'              => (int) ($wSum['total_waste_events'] ?? 0),
        'cancelled_orders'          => (int) ($cLoss['cancelled_orders'] ?? 0),
        'total_income_loss_php'     => (float) ($cLoss['income_loss_php'] ?? 0.0),
        'total_material_cost_php'   => (float) ($wSum['total_material_cost_php'] ?? 0.0),
        'total_material_cost_cents' => (int) ($wSum['total_material_cost_cents'] ?? 0),
        'total_wasted_g'            => (float) ($wSum['total_wasted_g'] ?? 0.0),
        'total_wasted_kg'           => round(((float) ($wSum['total_wasted_g'] ?? 0.0)) / 1000, 2),
        'total_wasted_ml'           => (float) ($wSum['total_wasted_ml'] ?? 0.0),
        'total_wasted_pcs'          => (float) ($wSum['total_wasted_pcs'] ?? 0.0),
        'trend'                     => $wasteTrend,
        'scope_note'                => 'Store-wide waste and cancelled-order loss for the selected calendar period (not filtered by sales payment method or category).',
    ],
    'analytics_v2'        => $analyticsV2,
]);
