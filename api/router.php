<?php
/**
 * CafeFlow - Unified Vercel Serverless PHP Router
 *
 * Consolidates root pages and api/*.php endpoints into a single Vercel Function
 * (`api/router.php` during Vercel builds) so deployments fit cleanly within Vercel
 * Hobby plan function limits while leaving local XAMPP paths untouched.
 */
declare(strict_types=1);

$rootDir = dirname(__DIR__);
chdir($rootDir);

$target = '';
if (isset($_GET['__cf_target']) && is_string($_GET['__cf_target'])) {
    $target = trim($_GET['__cf_target'], "/ \t\r\n");
    unset($_GET['__cf_target'], $_REQUEST['__cf_target']);
}

if ($target === '') {
    $reqPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $target = ltrim($reqPath, '/');
}

// Root & authentication entrypoints
if ($target === '' || $target === 'index.php') {
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['PHP_SELF'] = '/index.php';
    require $rootDir . '/index.php';
    return;
}

if ($target === 'login.php' || $target === 'login') {
    $_SERVER['SCRIPT_NAME'] = '/login.php';
    $_SERVER['PHP_SELF'] = '/login.php';
    require $rootDir . '/login.php';
    return;
}

if ($target === 'logout.php' || $target === 'logout') {
    $_SERVER['SCRIPT_NAME'] = '/logout.php';
    $_SERVER['PHP_SELF'] = '/logout.php';
    require $rootDir . '/logout.php';
    return;
}

// API endpoints (copied from api/*.php into _api_src/*.php during Vercel build)
if (preg_match('#^api/([A-Za-z0-9_\-]+\.php)$#', $target, $m)) {
    $file = $m[1];
    if ($file === 'router.php') {
        http_response_code(404);
        exit('Not found');
    }
    $candidate = $rootDir . '/_api_src/' . $file;
    if (!is_file($candidate)) {
        $candidate = $rootDir . '/api/' . $file;
    }
    if (is_file($candidate)) {
        $_SERVER['SCRIPT_NAME'] = '/api/' . $file;
        $_SERVER['PHP_SELF'] = '/api/' . $file;
        require $candidate;
        return;
    }
}

http_response_code(404);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['success' => false, 'error' => 'Endpoint not found.']);
