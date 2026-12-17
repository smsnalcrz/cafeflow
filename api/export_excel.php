<?php
/**
 * export_excel.php - Exports CafeFlow transactions & analytics into Enterprise Multi-Sheet Excel (.xlsx).
 *
 * Supported Query Parameters:
 *   GET ?date=YYYY-MM-DD
 *   GET ?start=YYYY-MM-DD&end=YYYY-MM-DD
 *   GET ?all=1
 *   GET ?type=sales|predictive|inventory
 */
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/analytics_common.php';

// RBAC: Both Barista and Manager can export sales reports; Predictive is strictly Manager-only
$currentUser = require_role(['barista', 'manager']);
$userRole = strtolower(trim((string) ($currentUser['role'] ?? 'barista')));
require_method('GET');

$pdo = db();
$tz = new DateTimeZone('Asia/Manila');

cf_analytics_validate_scalar_params($_GET, [
    'range', 'date', 'start', 'end', 'start_date', 'end_date',
    'type', 'mode', 'month', 'year', 'cutoff_date', 'payment_method', 'category', 'all', 'legacy',
], 400);

$dateParam  = isset($_GET['date'])  ? trim($_GET['date'])  : null;
$typeParam  = isset($_GET['type']) && trim($_GET['type']) !== '' ? strtolower(trim($_GET['type'])) : 'sales';
$allParam   = !empty($_GET['all']);

if (!in_array($typeParam, ['sales', 'predictive', 'inventory'], true)) {
    fail(422, 'Unsupported export type. Supported types are sales, predictive, and inventory.');
}

if ($typeParam === 'predictive' && $userRole !== 'manager') {
    fail(403, 'Access denied: Predictive Machine Learning Analytics exports are restricted to Store Managers.');
}

$expPay = 'all';
$expCat = 'all';
if ($typeParam === 'sales') {
    $startParam = cf_analytics_resolve_alias($_GET, 'start', 'start_date', 400);
    $endParam   = cf_analytics_resolve_alias($_GET, 'end', 'end_date', 400);
    $expPay = isset($_GET['payment_method']) && trim($_GET['payment_method']) !== '' ? strtolower(trim($_GET['payment_method'])) : 'all';
    $expCat = isset($_GET['category']) && trim($_GET['category']) !== '' ? strtolower(trim($_GET['category'])) : 'all';
    if (!in_array($expPay, ['all', 'cash', 'gcash'], true) || !in_array($expCat, ['all', 'drinks', 'snacks'], true)) {
        fail(422, 'Unsupported payment_method or category parameter.');
    }
} else {
    $startParam = isset($_GET['start']) ? trim($_GET['start']) : null;
    $endParam   = isset($_GET['end'])   ? trim($_GET['end'])   : null;
    if ($typeParam === 'predictive' && isset($_GET['category']) && trim((string) $_GET['category']) !== '') {
        $predCat = strtolower(trim((string) $_GET['category']));
        if (!in_array($predCat, ['all', 'drinks', 'snacks'], true)) {
            fail(422, 'Unsupported predictive category filter.');
        }
        $expCat = $predCat;
    }
}

function is_valid_iso_date(?string $str): bool {
    if (!$str || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $str, $m)) {
        return false;
    }
    $y = (int) $m[1];
    $mo = (int) $m[2];
    $d = (int) $m[3];
    return $y >= 2000 && $y <= 2100 && checkdate($mo, $d, $y);
}

// Resolve ?range=... shortcuts on sales exports (e.g., ?range=7days&start=YYYY-MM-DD, ?range=month, ?range=year)
$salesRangeParam = ($typeParam === 'sales' && isset($_GET['range']) && trim((string) $_GET['range']) !== '')
    ? strtolower(trim((string) $_GET['range']))
    : null;
if ($salesRangeParam !== null) {
    if (!in_array($salesRangeParam, ['today', 'date', '7days', '7day', 'week', 'month', 'year', 'custom'], true)) {
        fail(422, 'Unsupported range parameter for sales export.');
    }
    if ($salesRangeParam === '7days' || $salesRangeParam === '7day' || $salesRangeParam === 'week') {
        $baseStart = $startParam ?: ($dateParam ?: (new DateTimeImmutable('today', $tz))->modify('-6 days')->format('Y-m-d'));
        if (!is_valid_iso_date($baseStart)) {
            fail(422, 'Invalid start date for 7-day export. Use YYYY-MM-DD.');
        }
        $startParam = $baseStart;
        if ($endParam === null || $endParam === '') {
            $endParam = (new DateTimeImmutable($baseStart, $tz))->modify('+6 days')->format('Y-m-d');
        }
    } elseif ($salesRangeParam === 'month') {
        $mRaw = isset($_GET['month']) && trim((string) $_GET['month']) !== '' ? trim((string) $_GET['month']) : (new DateTimeImmutable('today', $tz))->format('Y-m');
        if (cf_valid_iso_month($mRaw, 2000, 2100) === null) {
            fail(422, 'Invalid month parameter. Use YYYY-MM.');
        }
        $dtM = DateTimeImmutable::createFromFormat('!Y-m-d', $mRaw . '-01', $tz);
        $startParam = $dtM->format('Y-m-d');
        $endParam = $dtM->modify('+1 month -1 day')->format('Y-m-d');
    } elseif ($salesRangeParam === 'year') {
        if ($userRole !== 'manager') {
            fail(403, 'Annual sales exports are restricted to store managers.');
        }
        $yRaw = isset($_GET['year']) && trim((string) $_GET['year']) !== '' ? trim((string) $_GET['year']) : (new DateTimeImmutable('today', $tz))->format('Y');
        $yrInt = as_int($yRaw, 2000, 2100);
        if ($yrInt === null) {
            fail(422, 'Invalid year parameter (2000-2100).');
        }
        $startParam = sprintf('%04d-01-01', $yrInt);
        $endParam = sprintf('%04d-12-31', $yrInt);
    } elseif ($salesRangeParam === 'today') {
        $dateParam = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
        $startParam = null;
        $endParam = null;
    }
}

/**
 * Locate verified Python executable that contains openpyxl and pymysql.
 */
function get_python_binary(): string {
    static $resolved = null;
    if ($resolved !== null) {
        return $resolved;
    }

    $envPython = function_exists('env_value') ? trim((string) env_value('PYTHON_BIN', '')) : '';
    $candidates = array_values(array_filter([
        $envPython !== '' ? $envPython : null,
        'python3',
        'python',
        'py -3',
        'py',
    ]));

    foreach ($candidates as $cand) {
        $testCmd = (str_contains($cand, ' ') && !str_starts_with($cand, '"') ? '"' . $cand . '"' : escapeshellcmd($cand))
                 . ' -c "import openpyxl, pymysql; print(\'OK\')" 2>&1';
        $out = [];
        $rc = -1;
        @exec($testCmd, $out, $rc);
        if ($rc === 0 && !empty($out) && trim($out[0]) === 'OK') {
            $resolved = $cand;
            return $cand;
        }
    }

    $resolved = 'python';
    return $resolved;
}

// Prepare date range & filename suffix
$periodLabel = '';
$filenameSuffix = '';

if ($allParam) {
    if ($typeParam === 'sales' && $userRole !== 'manager') {
        fail(403, 'Full historical sales exports are restricted to store managers.');
    }
    $periodLabel = 'All Available Transactions';
    $filenameSuffix = 'All_' . date('Ymd_His');
} elseif ($startParam !== null && $startParam !== '' || $endParam !== null && $endParam !== '') {
    if (!is_valid_iso_date($startParam) || !is_valid_iso_date($endParam)) {
        fail(422, 'Both start and end dates must be valid YYYY-MM-DD dates.');
    }
    if ($startParam > $endParam) {
        fail(422, 'Start date cannot be after end date.');
    }
    $spanDays = (int) (new DateTimeImmutable($startParam, $tz))->diff(new DateTimeImmutable($endParam, $tz))->days + 1;
    if ($typeParam === 'sales' && $userRole !== 'manager' && $spanDays > 31) {
        fail(403, 'Annual and multi-month sales exports are restricted to store managers.');
    }
    $periodLabel = "$startParam to $endParam";
    $filenameSuffix = "{$startParam}_to_{$endParam}";
} elseif ($dateParam !== null && $dateParam !== '') {
    if (!is_valid_iso_date($dateParam)) {
        fail(422, 'Invalid date parameter. Use YYYY-MM-DD.');
    }
    $periodLabel = $dateParam;
    $filenameSuffix = $dateParam;
    $startParam = null;
    $endParam = null;
} else {
    $today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
    $dateParam = $today;
    $startParam = null;
    $endParam = null;
    $periodLabel = $today;
    $filenameSuffix = $today;
}

if ($typeParam === 'predictive') {
    $pm = isset($_GET['mode']) ? strtolower(trim($_GET['mode'])) : '';
    if ($pm !== '' && !in_array($pm, ['daily', '7days', 'month', 'year', 'custom'], true)) {
        fail(422, 'Unsupported predictive mode. Choose daily, 7days, month, year, or custom.');
    }
    if (isset($_GET['cutoff_date']) && trim($_GET['cutoff_date']) !== '' && !is_valid_iso_date(trim($_GET['cutoff_date']))) {
        fail(422, 'Invalid cutoff_date parameter. Use YYYY-MM-DD.');
    }
    if (isset($_GET['start_date']) && trim($_GET['start_date']) !== '' && !is_valid_iso_date(trim($_GET['start_date']))) {
        fail(422, 'Invalid start_date parameter. Use YYYY-MM-DD.');
    }
    if (isset($_GET['end_date']) && trim($_GET['end_date']) !== '' && !is_valid_iso_date(trim($_GET['end_date']))) {
        fail(422, 'Invalid end_date parameter. Use YYYY-MM-DD.');
    }
    if ($pm === 'custom') {
        $sdP = trim((string) ($_GET['start_date'] ?? ''));
        $edP = trim((string) ($_GET['end_date'] ?? ''));
        if (!is_valid_iso_date($sdP) || !is_valid_iso_date($edP) || $sdP > $edP) {
            fail(422, 'Valid start_date and end_date are required for custom predictive export.');
        }
        $pSpan = (int) (new DateTimeImmutable($sdP, $tz))->diff(new DateTimeImmutable($edP, $tz))->days + 1;
        if ($pSpan > 365) {
            fail(422, 'Custom predictive export cannot exceed 365 inclusive days.');
        }
    }
    if (isset($_GET['month']) && trim($_GET['month']) !== '' && cf_valid_iso_month(trim($_GET['month']), 2000, 2100) === null) {
        fail(422, 'Invalid month parameter. Use YYYY-MM.');
    }
    if (isset($_GET['year']) && trim($_GET['year']) !== '' && as_int(trim($_GET['year']), 2000, 2100) === null) {
        fail(422, 'Invalid year parameter (2000-2100).');
    }
}

$tempFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cf_xlsx_' . uniqid() . '.xlsx';

// Explicit CSV fallback option (?legacy=1)
if (!empty($_GET['legacy'])) {
    if ($typeParam === 'predictive') {
        require_once __DIR__ . '/../core/predictive_csv_fallback.php';
        exit;
    }
    if ($typeParam === 'inventory') {
        require_once __DIR__ . '/../core/inventory_csv_fallback.php';
        exit;
    }
    require_once __DIR__ . '/../core/legacy_excel_fallback.php';
    exit;
}

// Prepare download filename
$filterSuffix = '';
if ($typeParam === 'sales') {
    if ($expPay !== 'all') {
        $filterSuffix .= '_' . $expPay;
    }
    if ($expCat !== 'all') {
        $filterSuffix .= '_' . $expCat;
    }
}
if ($typeParam === 'inventory') {
    $filename = 'DK_Cafe_Inventory_Stock_Report_' . date('Ymd_His') . '.xlsx';
} elseif ($typeParam === 'predictive') {
    $filename = 'DK_Cafe_Executive_Predictive_Forecast_' . $filenameSuffix . '.xlsx';
} else {
    $filename = 'DK_Cafe_Executive_Sales_Audit_' . $filenameSuffix . $filterSuffix . '.xlsx';
}

// Primary engine: Pure-PHP native OpenXML (.xlsx) workbook aligned with live PHP models
try {
    require_once __DIR__ . '/../core/xlsx_generator.php';
    release_session_lock();

    if ($typeParam === 'inventory') {
        cafeflow_export_inventory_xlsx($pdo, $tempFile);
    } elseif ($typeParam === 'predictive') {
        $predMode = strtolower(trim((string) ($_GET['mode'] ?? '')));
        if (!in_array($predMode, ['daily', '7days', 'month', 'year', 'custom'], true)) {
            if (!empty($_GET['date']) && !$startParam) {
                $predMode = 'daily';
            } elseif ($startParam && $endParam) {
                $spanDays = (int) (new DateTimeImmutable($startParam))->diff(new DateTimeImmutable($endParam))->format('%a') + 1;
                $predMode = $spanDays <= 7 ? '7days' : ($spanDays <= 31 ? 'month' : 'year');
            } else {
                $predMode = 'daily';
            }
        }
        $predParams = $_GET;
        if ($predMode === '7days' && empty($predParams['start_date']) && $startParam) {
            $predParams['start_date'] = $startParam;
        }
        if ($predMode === 'month' && empty($predParams['month']) && $startParam) {
            $predParams['month'] = substr($startParam, 0, 7);
        }
        if ($predMode === 'year' && empty($predParams['year']) && $startParam) {
            $predParams['year'] = (int) substr($startParam, 0, 4);
        }
        $predParams['category'] = $expCat;
        cafeflow_export_predictive_xlsx($pdo, $tempFile, $predMode, $predParams);
    } else {
        cafeflow_export_sales_xlsx($pdo, $tempFile, [
            'all'            => $allParam,
            'start'          => $startParam,
            'end'            => $endParam,
            'date'           => $dateParam,
            'payment_method' => $expPay,
            'category'       => $expCat,
            'include_mock'   => true,
        ]);
    }

    if (file_exists($tempFile) && filesize($tempFile) > 0) {
        if (!headers_sent()) {
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . filesize($tempFile));
            header('Cache-Control: max-age=0, no-cache, must-revalidate');
            header('Pragma: public');
        }
        readfile($tempFile);
        @unlink($tempFile);
        exit;
    }
} catch (Throwable $xlsxErr) {
    error_log('[CafeFlow Native XLSX Export] ' . $xlsxErr->getMessage());
    if (file_exists($tempFile)) {
        @unlink($tempFile);
    }
}

$scriptPath = __DIR__ . '/../core/excel_generator.py';
$returnCode = 1;
$cmdOutput = [];

if (!is_serverless_runtime() && function_exists('exec') && file_exists($scriptPath)) {
    $cliArgs = escapeshellarg($scriptPath) . ' --output ' . escapeshellarg($tempFile);

    if ($typeParam === 'inventory') {
        $cliArgs .= ' --type inventory';
    } elseif ($typeParam === 'predictive') {
        $cliArgs .= ' --type predictive';
        if ($allParam) {
            $cliArgs .= ' --all';
        } elseif ($startParam && $endParam) {
            $cliArgs .= ' --start ' . escapeshellarg($startParam) . ' --end ' . escapeshellarg($endParam);
        } elseif ($dateParam) {
            $cliArgs .= ' --date ' . escapeshellarg($dateParam);
        } else {
            $cliArgs .= ' --all';
        }
        // Predictive models calibrate from the full historical operating baseline
        $cliArgs .= ' --include-mock';
    } else {
        // Default: Sales Audit & Management Workbook (all 7 sheets)
        $cliArgs .= ' --type sales';
        if ($allParam) {
            $cliArgs .= ' --all';
        } elseif ($startParam && $endParam) {
            $cliArgs .= ' --start ' . escapeshellarg($startParam) . ' --end ' . escapeshellarg($endParam);
        } elseif ($dateParam) {
            $cliArgs .= ' --date ' . escapeshellarg($dateParam);
        }
        $cliArgs .= ' --include-mock';
    }

    $pythonBin = get_python_binary();
    $pyExecutable = (str_contains($pythonBin, ' ') && !str_starts_with($pythonBin, '"')) ? '"' . $pythonBin . '"' : escapeshellcmd($pythonBin);
    $cmd = "$pyExecutable $cliArgs 2>&1";
    @exec($cmd, $cmdOutput, $returnCode);
}

if ($returnCode === 0 && file_exists($tempFile) && filesize($tempFile) > 0) {
    if (!headers_sent()) {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($tempFile));
        header('Cache-Control: max-age=0, no-cache, must-revalidate');
        header('Pragma: public');
    }
    readfile($tempFile);
    @unlink($tempFile);
    exit;
}

// Log error details for store administrators
error_log("CafeFlow Excel Generator Execution Failure (code $returnCode): " . implode("\n", $cmdOutput));

// If legacy format was explicitly requested, or Python/openpyxl is unavailable, use dependency-free CSV export
if (!empty($_GET['legacy']) || $returnCode !== 0) {
    if ($typeParam === 'predictive') {
        require_once __DIR__ . '/../core/predictive_csv_fallback.php';
        exit;
    }
    if ($typeParam === 'inventory') {
        require_once __DIR__ . '/../core/inventory_csv_fallback.php';
        exit;
    }
    require_once __DIR__ . '/../core/legacy_excel_fallback.php';
    exit;
}

// Return clean, informative error instead of silently outputting a crippled 1-sheet file
http_response_code(500);
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'success' => false,
    'error'   => 'Unable to generate Executive 7-Sheet Excel workbook. Please check server logs or contact support.',
    'details' => !empty($cmdOutput) ? end($cmdOutput) : 'Unknown Python process error',
]);
if (file_exists($tempFile)) {
    @unlink($tempFile);
}
exit;
