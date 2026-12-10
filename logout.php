<?php
/**
 * CafeFlow - Logout handler
 */
require_once __DIR__ . '/core/db.php';
require_once __DIR__ . '/core/auth.php';

init_session();
if (!empty($_SESSION['user_id'])) {
    $token = $_POST['csrf_token'] ?? $_GET['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    if (!validate_csrf_token(is_string($token) ? $token : null)) {
        http_response_code(403);
        header('Location: index.php?error=csrf');
        exit;
    }
}

logout_user();
header('Location: login.php?logged_out=1');
exit;
