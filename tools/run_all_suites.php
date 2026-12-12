<?php
declare(strict_types=1);

$suites = [
    'test_reports_suite.php',
    'test_audit_suite.php',
    'test_2fa_suite.php',
    'test_waste_suite.php',
    'test_checkout_e2e.php',
    'test_remember_me_suite.php',
    'test_forgot_password_suite.php',
    'test_bug_hunt_fixes.php',
    'test_cancel_reasons.php',
    'test_security_and_edge_cases.php',
    'test_audit_resilience_and_mock_guard.php',
    'test_predictive_suite.php',
    'test_validation_audit_suite.php',
];

$allPassed = true;
$passedCount = 0;
$failedCount = 0;
echo "Running All " . count($suites) . " Test Suites..." . PHP_EOL;

foreach ($suites as $suite) {
    $path = __DIR__ . '/' . $suite;
    if (!file_exists($path)) {
        echo "[-] Skipping missing $suite" . PHP_EOL;
        continue;
    }
    $output = [];
    $code = 0;
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path) . ' 2>&1';
    exec($cmd, $output, $code);
    $joined = implode(PHP_EOL, $output);
    $hasFailureOutput = ($joined === '')
        || (bool) preg_match('/(?:^|\R)\s*\[FAIL\]/m', $joined)
        || (bool) preg_match('/\b(?:Fatal|Parse) error:|Uncaught\s+(?:[A-Za-z0-9_\\\\]*(?:Error|Exception|Throwable))|PDOException:|\[CafeFlow Error\]|\bFailed:\s*[1-9]\d*\b|\b[1-9]\d*\s+FAILED\b/', $joined);

    if ($code === 0 && !$hasFailureOutput) {
        echo "[PASS] $suite" . PHP_EOL;
        $passedCount++;
    } else {
        $reason = $code !== 0 ? "Exit code: $code" : 'Failure marker detected in output';
        echo "[FAIL] $suite ($reason)" . PHP_EOL;
        echo implode(PHP_EOL, array_slice($output, -10)) . PHP_EOL;
        $allPassed = false;
        $failedCount++;
    }
}

if ($allPassed && $passedCount > 0) {
    echo PHP_EOL . ">>> ALL {$passedCount} TEST SUITES PASSED 100%! <<<" . PHP_EOL;
} else {
    echo PHP_EOL . ">>> {$failedCount} TEST SUITE(S) FAILED ({$passedCount} passed)! <<<" . PHP_EOL;
    exit(1);
}
