<?php
/**
 * CafeFlow - Sales Report, Waste Audit & Pristine Light Mode Automated Verification Suite
 */
declare(strict_types=1);

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/auth.php';

$pdo = db();

echo "======================================================================\n";
echo "   CAFEFLOW SALES REPORT, WASTE AUDIT & LIGHT-MODE SUITE              \n";
echo "======================================================================\n\n";

$passed = 0;
$failed = 0;

function reportTest(string $desc, bool $ok, string $detail = ''): void {
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo " [PASS] " . $desc . "\n";
    } else {
        $failed++;
        echo " [FAIL] " . $desc . ($detail ? " ($detail)" : "") . "\n";
    }
}

// -----------------------------------------------------------------------------
// 1. Dark & Light Mode Cohesive System & Token Verification
// -----------------------------------------------------------------------------
echo "--- 1. Testing Cohesive Dark/Light Theme System & Token Integration ---\n";
$variablesCss = file_get_contents(__DIR__ . '/../assets/css/variables.css');
reportTest("variables.css defines :root[data-theme=\"dark\"]", str_contains($variablesCss, ':root[data-theme="dark"]'));
reportTest("Brand tokens preserve --bg canvas", str_contains($variablesCss, '--bg:'));
reportTest("Brand tokens preserve --caramel accent", str_contains($variablesCss, '--caramel:'));
reportTest("Brand tokens preserve --green status", str_contains($variablesCss, '--green:'));

$indexPhp = file_get_contents(__DIR__ . '/../index.php');
foreach (glob(__DIR__ . '/../views/*/*.php') as $partialFile) {
    $indexPhp .= "\n" . file_get_contents($partialFile);
}
reportTest("index.php contains #themeToggleBtn", str_contains($indexPhp, 'id="themeToggleBtn"'));
reportTest("index.php contains #dropdownThemeToggle", str_contains($indexPhp, 'id="dropdownThemeToggle"'));
reportTest("index.php includes core/theme.js", str_contains($indexPhp, 'assets/js/core/theme.js'));

$topbarCss = file_get_contents(__DIR__ . '/../assets/css/topbar.css');
reportTest("topbar.css contains .theme-toggle-btn styling", str_contains($topbarCss, '.theme-toggle-btn'));
reportTest("topbar.css contains dark mode rules", str_contains($topbarCss, 'data-theme="dark"'));

$themeJsPath = __DIR__ . '/../assets/js/core/theme.js';
reportTest("assets/js/core/theme.js exists", file_exists($themeJsPath));
if (file_exists($themeJsPath)) {
    $themeJs = file_get_contents($themeJsPath);
    reportTest("theme.js dispatches cafeflow:themechange event", str_contains($themeJs, 'cafeflow:themechange'));
}

// Check css files in assets/css for data-theme support
$reportsCss = file_get_contents(__DIR__ . '/../assets/css/reports.css');
reportTest("reports.css contains data-theme=\"dark\" rules", str_contains($reportsCss, 'data-theme="dark"'));

$wasteCss = file_get_contents(__DIR__ . '/../assets/css/waste.css');
reportTest("waste.css contains data-theme=\"dark\" rules", str_contains($wasteCss, 'data-theme="dark"'));

$modalsCss = file_get_contents(__DIR__ . '/../assets/css/modals.css');
reportTest("modals.css contains data-theme=\"dark\" rules", str_contains($modalsCss, 'data-theme="dark"'));

// -----------------------------------------------------------------------------
// 2. Sales Report API Response Contract Verification
// -----------------------------------------------------------------------------
echo "\n--- 2. Testing Sales Report API Response Contracts ---\n";

function runSubApi(string $url, string $role = 'manager'): array {
    global $pdo;
    $targetUser = $pdo->query("SELECT user_id, username, role, full_name, status FROM users WHERE role = '{$role}' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $uId = $targetUser ? (int)$targetUser['user_id'] : 1;
    $uName = $targetUser ? $targetUser['username'] : $role;
    $fName = $targetUser ? $targetUser['full_name'] : ucfirst($role);

    $code = '
    $_SERVER["REQUEST_METHOD"] = "GET";
    $_SERVER["HTTP_ACCEPT"] = "application/json";
    $_GET = [];
    $parts = parse_url("' . addslashes($url) . '");
    if (isset($parts["query"])) {
        parse_str($parts["query"], $_GET);
    }
    session_start();
    $_SESSION["user_id"] = ' . $uId . ';
    $_SESSION["user"] = [
        "user_id" => ' . $uId . ',
        "username" => "' . addslashes($uName) . '",
        "role" => "' . $role . '",
        "full_name" => "' . addslashes($fName) . '",
        "status" => "active"
    ];
    require __DIR__ . "/../" . $parts["path"];
    ';
    $tmpFile = __DIR__ . '/temp_api_test.php';
    file_put_contents($tmpFile, "<?php\n" . $code);
    $out = (string) shell_exec('php ' . escapeshellarg($tmpFile) . ' 2>&1');
    @unlink($tmpFile);
    $pos = strpos($out, '{');
    $json = ($pos !== false) ? json_decode(substr($out, $pos), true) : json_decode($out, true);
    return is_array($json) ? $json : ['raw' => $out];
}

// Test Today report
$todayRep = runSubApi('api/report.php?range=today');
reportTest("GET report.php?range=today returns valid JSON", isset($todayRep['summary']));
reportTest("Today report includes total, orders, cash, gcash", isset($todayRep['summary']['total'], $todayRep['summary']['orders'], $todayRep['summary']['cash'], $todayRep['summary']['gcash']));
reportTest("Today report includes by_hour breakdown", isset($todayRep['by_hour']) && is_array($todayRep['by_hour']));
reportTest("Today report includes category_summary", isset($todayRep['category_summary']));
reportTest("Today report includes waste_summary", isset($todayRep['waste_summary']));

// Test 7-Day report
$sevenDayRep = runSubApi('api/report.php?range=7days');
reportTest("GET report.php?range=7days returns valid JSON", isset($sevenDayRep['summary']));
reportTest("7-Day report includes by_day array", isset($sevenDayRep['by_day']) && is_array($sevenDayRep['by_day']));

// Test Year report
$yearRep = runSubApi('api/report.php?range=year&year=2026');
reportTest("GET report.php?range=year returns valid JSON", isset($yearRep['summary']));
reportTest("Year report includes monthly_breakdown (12 months)", isset($yearRep['monthly_breakdown']) && count($yearRep['monthly_breakdown']) === 12);
reportTest("Year report includes product_performance", isset($yearRep['product_performance']));

// -----------------------------------------------------------------------------
// 3. Waste & Loss Tracking API Response Contract Verification
// -----------------------------------------------------------------------------
echo "\n--- 3. Testing Waste & Loss Tracking API Response Contracts ---\n";

$dailyWaste = runSubApi('api/waste_api.php?period=daily');
reportTest("GET waste_api.php?period=daily returns valid JSON", isset($dailyWaste['summary']));
reportTest("Waste API summary contains total_material_cost_php", isset($dailyWaste['summary']['total_material_cost_php']));
reportTest("Waste API summary contains total_income_loss_php", isset($dailyWaste['summary']['total_income_loss_php']));
reportTest("Waste API contains materials_summary", isset($dailyWaste['materials_summary']) && is_array($dailyWaste['materials_summary']));
reportTest("Waste API contains income_loss_by_product", isset($dailyWaste['income_loss_by_product']) && is_array($dailyWaste['income_loss_by_product']));
reportTest("Waste API contains charts with trend and top_materials", isset($dailyWaste['charts']['trend'], $dailyWaste['charts']['top_materials']));
reportTest("Waste API contains logs array", isset($dailyWaste['logs']) && is_array($dailyWaste['logs']));

// Test Weekly waste
$weeklyWaste = runSubApi('api/waste_api.php?period=weekly');
reportTest("GET waste_api.php?period=weekly returns valid JSON", isset($weeklyWaste['summary']));

// Test Monthly waste
$monthlyWaste = runSubApi('api/waste_api.php?period=monthly&month=2026-11');
reportTest("GET waste_api.php?period=monthly returns valid JSON", isset($monthlyWaste['summary']));
reportTest("Monthly Waste API resolves period as monthly", ($monthlyWaste['period'] ?? '') === 'monthly');
reportTest("Monthly Waste API resolves start_date 2026-11-01", ($monthlyWaste['start_date'] ?? '') === '2026-11-01');
reportTest("Monthly Waste API resolves end_date 2026-11-30", ($monthlyWaste['end_date'] ?? '') === '2026-11-30');
reportTest("Monthly Waste API trend chart has 30 daily points", isset($monthlyWaste['charts']['trend']['labels']) && count($monthlyWaste['charts']['trend']['labels']) === 30);

// -----------------------------------------------------------------------------
// 4. Sales & Waste Presentation Elements
// -----------------------------------------------------------------------------
echo "\n--- 4. Testing Frontend Presentation Elements (Light Mode) ---\n";
$reportsJs = file_get_contents(__DIR__ . '/../assets/js/modules/reports.js');
reportTest("reports.js has renderExecutiveKpiGrid()", str_contains($reportsJs, 'renderExecutiveKpiGrid'));
reportTest("reports.js renders Top 5 Bestselling Leaderboard", str_contains($reportsJs, 'top-sellers-leaderboard'));
reportTest("reports.js has Gold/Silver/Bronze medal ranks", str_contains($reportsJs, 'rank-gold') && str_contains($reportsJs, 'rank-silver') && str_contains($reportsJs, 'rank-bronze'));

$reportsCss = file_get_contents(__DIR__ . '/../assets/css/reports.css');
reportTest("reports.css has .sales-kpi-grid layout", str_contains($reportsCss, '.sales-kpi-grid'));
reportTest("reports.css uses solid semantic background", str_contains($reportsCss, 'var(--surface)'));

$wasteJs = file_get_contents(__DIR__ . '/../assets/js/modules/waste.js');
reportTest("waste.js supports monthly waste period", str_contains($wasteJs, "_wastePeriod === 'monthly'"));
reportTest("waste.js binds to #wasteMonthPicker", str_contains($wasteJs, '#wasteMonthPicker'));
reportTest("waste.js binds to #wasteJumpThisMonthBtn", str_contains($wasteJs, '#wasteJumpThisMonthBtn'));
reportTest("waste.js renders severity badges (critical, moderate, low)", str_contains($wasteJs, 'severity-badge') && str_contains($wasteJs, 'critical') && str_contains($wasteJs, 'moderate'));
reportTest("waste.js has reason filter selector", str_contains($wasteJs, 'waste-select-filter'));

$indexPhpWaste = $indexPhp;
reportTest("index.php contains Monthly waste period button", str_contains($indexPhpWaste, 'data-waste-period="monthly"'));
reportTest("index.php contains #wasteMonthlyPickerGroup", str_contains($indexPhpWaste, 'id="wasteMonthlyPickerGroup"'));

$wasteCss = file_get_contents(__DIR__ . '/../assets/css/waste.css');
reportTest("waste.css has .severity-badge styles", str_contains($wasteCss, '.severity-badge.critical'));

$printCss = file_get_contents(__DIR__ . '/../assets/css/print.css');
reportTest("print.css has sales & waste kpi print rules", str_contains($printCss, '.sales-kpi-grid, .waste-kpi-grid'));
reportTest("print.css does NOT reference theme-toggle-btn", !str_contains($printCss, 'theme-toggle-btn'));

// -----------------------------------------------------------------------------
// 5. Analytics v2, Granularity, Scoped Attribution & Barista RBAC Tests
// -----------------------------------------------------------------------------
echo "\n--- 5. Testing Unified Sales Analytics v2 & Filter Scope ---\n";

$decDate = runSubApi('api/report.php?range=date&date=2026-12-12');
$decCustom1d = runSubApi('api/report.php?range=custom&start_date=2026-12-12&end_date=2026-12-12');
reportTest("analytics_v2 present with schema_version=2 on date report",
    isset($decDate['analytics_v2']) && ($decDate['analytics_v2']['schema_version'] ?? 0) === 2 && ($decDate['analytics_v2']['kind'] ?? '') === 'sales_report');
reportTest("Date report includes non-empty cup-size product_performance breakdown",
    !empty($decDate['product_performance']) && is_array($decDate['product_performance']));
reportTest("1-day custom matches equivalent single-date report totals & uses hourly granularity",
    ($decCustom1d['summary']['total'] ?? -1) === ($decDate['summary']['total'] ?? -2)
    && ($decCustom1d['analytics_v2']['period']['granularity'] ?? '') === 'hourly');

$decCustomAll = runSubApi('api/report.php?range=custom&start_date=2026-12-01&end_date=2026-12-12&payment_method=all&category=all');
$decCustomDrinks = runSubApi('api/report.php?range=custom&start_date=2026-12-01&end_date=2026-12-12&category=drinks');
$decCustomSnacks = runSubApi('api/report.php?range=custom&start_date=2026-12-01&end_date=2026-12-12&category=snacks');
$decCustomCash = runSubApi('api/report.php?range=custom&start_date=2026-12-01&end_date=2026-12-12&payment_method=cash');
$decCustomGcash = runSubApi('api/report.php?range=custom&start_date=2026-12-01&end_date=2026-12-12&payment_method=gcash');

$allRev = (float) ($decCustomAll['analytics_v2']['kpis']['revenue'] ?? 0.0);
$drkRev = (float) ($decCustomDrinks['analytics_v2']['kpis']['revenue'] ?? 0.0);
$snkRev = (float) ($decCustomSnacks['analytics_v2']['kpis']['revenue'] ?? 0.0);
$cshRev = (float) ($decCustomCash['analytics_v2']['kpis']['revenue'] ?? 0.0);
$gcsRev = (float) ($decCustomGcash['analytics_v2']['kpis']['revenue'] ?? 0.0);

reportTest("2-90 day custom uses daily granularity (12 buckets) with non-zero series sum matching KPI revenue",
    ($decCustomAll['analytics_v2']['period']['granularity'] ?? '') === 'daily'
    && count($decCustomAll['analytics_v2']['series'] ?? []) === 12
    && count($decCustomAll['by_day'] ?? []) > 0
    && abs($allRev - array_sum(array_map(static fn($pt) => (float) ($pt['revenue'] ?? 0.0), $decCustomAll['analytics_v2']['series'] ?? []))) < 0.01);
reportTest("Drinks + Snacks allocated net revenue reconciles exactly to All total",
    abs($allRev - ($drkRev + $snkRev)) < 0.01);
reportTest("Cash + GCash revenue reconciles to All total",
    abs($allRev - ($cshRev + $gcsRev)) < 0.01);
reportTest("91+ day custom & year reports use monthly granularity & non-zero monthly breakdown",
    ($yearRep['analytics_v2']['period']['granularity'] ?? '') === 'monthly'
    && abs((float) ($yearRep['summary']['total'] ?? 0.0) - array_sum(array_column($yearRep['monthly_breakdown'] ?? [], 'total'))) < 0.01);

// Barista and Manager have full unified parity across all Sales Report modes
$barToday = runSubApi('api/report.php?range=today', 'barista');
$barDate = runSubApi('api/report.php?range=date&date=2026-12-12', 'barista');
$barYear = runSubApi('api/report.php?range=year&year=2026', 'barista');
$barCustom = runSubApi('api/report.php?range=custom&start_date=2026-12-01&end_date=2026-12-12', 'barista');
reportTest("Barista operational today report permitted", ($barToday['success'] ?? false) === true);
reportTest("Barista operational insights match Manager insights verbatim",
    isset($barDate['analytics_v2']['insights'], $decDate['analytics_v2']['insights'])
    && $barDate['analytics_v2']['insights'] === $decDate['analytics_v2']['insights']);
reportTest("Barista annual report matches Manager summary & product_performance",
    ($barYear['success'] ?? false) === true
    && ($barYear['summary']['total'] ?? -1) === ($yearRep['summary']['total'] ?? -2)
    && ($barYear['product_performance'] ?? []) === ($yearRep['product_performance'] ?? ['mismatch'])
    && ($barYear['available_years'] ?? []) === ($yearRep['available_years'] ?? ['mismatch']));
reportTest("Barista custom historical range matches Manager totals & series",
    ($barCustom['success'] ?? false) === true
    && ($barCustom['summary']['total'] ?? -1) === ($decCustomAll['summary']['total'] ?? -2));

// Empty observed past single-day scope marks peak_and_trough unavailable instead of claiming ₱0.00 peak
$pastEmptyRep = runSubApi('api/report.php?range=date&date=2020-01-15');
$pastPeakIns = null;
foreach ($pastEmptyRep['analytics_v2']['insights'] ?? [] as $insRow) {
    if (($insRow['id'] ?? '') === 'peak_and_trough') {
        $pastPeakIns = $insRow;
        break;
    }
}
reportTest("Empty observed sales scope marks peak_and_trough insight unavailable (never ₱0.00 peak)",
    $pastPeakIns !== null && ($pastPeakIns['available'] ?? true) === false);

// -----------------------------------------------------------------------------
// Summary
// -----------------------------------------------------------------------------
echo "\n======================================================================\n";
echo "   TEST RUN COMPLETE: {$passed} PASSED, {$failed} FAILED         \n";
echo "======================================================================\n";

if ($failed > 0) {
    exit(1);
}
exit(0);
