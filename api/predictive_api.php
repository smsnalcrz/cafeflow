<?php
/**
 * CafeFlow POS — Predictive Machine Learning Analytics API v3.0
 * -------------------------------------------------------------
 * Simplified, executive forecasting engine for DK Cafe:
 *   1. Predicted Sales (Expected vs. Actual)
 *   2. Products Sold (Expected demand & actual units sold)
 *   3. Materials / Ingredients Consumed (Recipe-driven raw ingredient burn)
 *   4. Peak Demand Intelligence (Peak hours, peak days, peak months)
 *   5. Model Evaluation (Outlier winsorization, hold-out accuracy audit)
 *
 * RBAC: Strictly restricted to Store Managers.
 */
declare(strict_types=1);

require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/recipe_engine.php';
require_once __DIR__ . '/../core/predictive_engine.php';

require_login();
require_method('GET');

$currentUser = current_user();
if (!$currentUser || $currentUser['role'] !== 'manager') {
    fail(403, 'Access denied: Predictive Machine Learning Analytics is restricted to Store Managers.');
}
release_session_lock();

$perfStart = microtime(true);
$pdo = db();

cf_analytics_validate_scalar_params($_GET, ['mode', 'date', 'start_date', 'end_date', 'month', 'year', 'as_of', 'cutoff_date', 'category'], 400);

$rawMode = isset($_GET['mode']) ? strtolower(trim($_GET['mode'])) : '';
if ($rawMode === '') {
    $mode = 'daily';
} elseif (!in_array($rawMode, ['daily', '7days', 'month', 'year', 'custom'], true)) {
    fail(422, 'Unsupported forecast mode. Supported modes are daily, 7days, month, year, and custom.');
} else {
    $mode = $rawMode;
}

$rawCategory = isset($_GET['category']) && trim($_GET['category']) !== ''
    ? strtolower(trim($_GET['category']))
    : 'all';
if (!in_array($rawCategory, ['all', 'drinks', 'snacks'], true)) {
    fail(422, 'Unsupported category filter. Supported values are all, drinks, and snacks.');
}

if (isset($_GET['cutoff_date']) && trim($_GET['cutoff_date']) !== '' && cf_valid_iso_date($_GET['cutoff_date'], 2020, 2035) === null) {
    fail(422, 'Invalid cutoff_date parameter. Use YYYY-MM-DD (2020 to 2035).');
}
if (isset($_GET['as_of']) && trim($_GET['as_of']) !== '' && cf_valid_iso_date($_GET['as_of'], 2020, 2035) === null) {
    fail(422, 'Invalid as_of parameter. Use YYYY-MM-DD (2020 to 2035).');
}
if (isset($_GET['date']) && trim($_GET['date']) !== '' && cf_valid_iso_date($_GET['date'], 2020, 2035) === null) {
    fail(422, 'Invalid date parameter. Use YYYY-MM-DD (2020 to 2035).');
}
if (isset($_GET['start_date']) && trim($_GET['start_date']) !== '' && cf_valid_iso_date($_GET['start_date'], 2020, 2035) === null) {
    fail(422, 'Invalid start_date parameter. Use YYYY-MM-DD (2020 to 2035).');
}
if (isset($_GET['end_date']) && trim($_GET['end_date']) !== '' && cf_valid_iso_date($_GET['end_date'], 2020, 2035) === null) {
    fail(422, 'Invalid end_date parameter. Use YYYY-MM-DD (2020 to 2035).');
}
if (isset($_GET['month']) && trim($_GET['month']) !== '' && cf_valid_iso_month($_GET['month'], 2020, 2035) === null) {
    fail(422, 'Invalid month parameter. Use YYYY-MM (2020 to 2035).');
}
if (isset($_GET['year']) && trim($_GET['year']) !== '' && as_int(trim($_GET['year']), 2020, 2035) === null) {
    fail(422, 'Invalid year parameter. Must be a 4-digit year between 2020 and 2035.');
}

if ($mode === 'custom') {
    $sdStr = trim((string) ($_GET['start_date'] ?? ''));
    $edStr = trim((string) ($_GET['end_date'] ?? ''));
    if ($sdStr === '' || $edStr === '') {
        fail(422, 'Both start_date and end_date are required for custom forecast mode.');
    }
    $tz = cf_analytics_tz();
    $dtS = cf_analytics_parse_iso_date($sdStr, $tz);
    $dtE = cf_analytics_parse_iso_date($edStr, $tz);
    if (!$dtS || !$dtE || $dtE < $dtS) {
        fail(422, 'Invalid custom forecast date range (end_date cannot be before start_date).');
    }
    $daysSpan = (int) $dtS->diff($dtE)->days + 1;
    if ($daysSpan > 365) {
        fail(422, 'Custom forecast horizon cannot exceed 365 inclusive days.');
    }
}

try {
    $report = predictive_generate_report($pdo, $mode, array_merge($_GET, ['category' => $rawCategory]));
    $report['execution_time_ms'] = round((microtime(true) - $perfStart) * 1000.0, 2);
    send_json($report);
} catch (InvalidArgumentException $e) {
    fail(422, $e->getMessage());
} catch (RuntimeException $e) {
    send_json([
        'success'           => false,
        'insufficient_data' => true,
        'code'              => 'INSUFFICIENT_DATA',
        'error'             => $e->getMessage(),
    ], 422);
} catch (Throwable $e) {
    error_log('[CafeFlow Predictive API] ' . $e->getMessage());
    fail(500, 'Unable to compute predictive forecast right now. Please try again.');
}
