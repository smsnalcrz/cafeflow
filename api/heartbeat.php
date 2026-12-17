<?php
/**
 * CafeFlow - Client Heartbeat API
 *
 * Pings active session lifecycle, keeps duration_seconds updated,
 * and maintains live online status.
 */
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/auth.php';

require_method('POST');

$user = current_user(false, false);
if (!$user) {
    send_json([
        'success' => false,
        'error'   => 'Session expired or invalid. Please sign in again.',
        'code'    => 'UNAUTHENTICATED'
    ], 401);
}

$rawInput = file_get_contents('php://input');
$data = [];
if (is_string($rawInput) && trim($rawInput) !== '') {
    $decoded = json_decode($rawInput, true);
    if (!is_array($decoded)) {
        send_json([
            'success' => false,
            'error'   => 'Invalid JSON payload.'
        ], 400);
    }
    $data = $decoded;
}

// Enforce CSRF token on session heartbeat mutations
$token = $data['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (!is_string($token) || !validate_csrf_token($token)) {
    send_json([
        'success' => false,
        'error'   => 'Invalid CSRF token.',
        'code'    => 'INVALID_CSRF'
    ], 403);
}

$sessId = $_SESSION['audit_tracking_id'] ?? null;
if (!is_string($sessId) || trim($sessId) === '') {
    // Recover tracking ID cleanly if an active authenticated session lost it
    $sessId = bin2hex(random_bytes(32));
    $_SESSION['audit_tracking_id'] = $sessId;
}
release_session_lock();

try {
    $pdo = db();
    $ip = get_client_ip();
    $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? 'CLI/Unknown', 0, 255);

    // Recover a missing tracking row, and leave closed sessions untouched.
    $nowMsExpr = db_now_expr($pdo, true);
    $durExpr = db_diff_seconds_expr($pdo, 'login_at', $nowMsExpr);
    if (db_is_pgsql($pdo)) {
        $sql = "
            INSERT INTO user_sessions (
                session_id, user_id, ip_address, user_agent, auth_method, login_at, last_heartbeat_at, duration_seconds
            ) VALUES (?, ?, ?, ?, 'password', {$nowMsExpr}, {$nowMsExpr}, 0)
            ON CONFLICT (session_id) DO UPDATE SET
                last_heartbeat_at = CASE WHEN user_sessions.logout_at IS NULL THEN {$nowMsExpr} ELSE user_sessions.last_heartbeat_at END,
                duration_seconds  = CASE WHEN user_sessions.logout_at IS NULL THEN GREATEST(0, CAST(EXTRACT(EPOCH FROM ({$nowMsExpr} - user_sessions.login_at)) AS BIGINT)) ELSE user_sessions.duration_seconds END,
                ip_address        = CASE WHEN user_sessions.logout_at IS NULL THEN EXCLUDED.ip_address ELSE user_sessions.ip_address END,
                user_agent        = CASE WHEN user_sessions.logout_at IS NULL THEN EXCLUDED.user_agent ELSE user_sessions.user_agent END
        ";
    } else {
        $sql = "
            INSERT INTO user_sessions (
                session_id, user_id, ip_address, user_agent, auth_method, login_at, last_heartbeat_at, duration_seconds
            ) VALUES (?, ?, ?, ?, 'password', {$nowMsExpr}, {$nowMsExpr}, 0)
            ON DUPLICATE KEY UPDATE
                last_heartbeat_at = CASE WHEN logout_at IS NULL THEN {$nowMsExpr} ELSE last_heartbeat_at END,
                duration_seconds  = CASE WHEN logout_at IS NULL THEN GREATEST(0, {$durExpr}) ELSE duration_seconds END,
                ip_address        = CASE WHEN logout_at IS NULL THEN VALUES(ip_address) ELSE ip_address END,
                user_agent        = CASE WHEN logout_at IS NULL THEN VALUES(user_agent) ELSE user_agent END
        ";
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$sessId, (int)$user['user_id'], $ip, $ua]);

    // Retrieve active duration
    $durStmt = $pdo->prepare('SELECT duration_seconds FROM user_sessions WHERE session_id = ? AND logout_at IS NULL');
    $durStmt->execute([$sessId]);
    $sessInfo = $durStmt->fetch(PDO::FETCH_ASSOC);
    if (!$sessInfo) {
        logout_user('revoked');
        send_json(['success' => false, 'error' => 'Session expired or invalid.', 'code' => 'UNAUTHENTICATED'], 401);
    }

    send_json([
        'success'        => true,
        'session_id'     => audit_public_session_id($sessId),
        'active_seconds' => (int)($sessInfo['duration_seconds'] ?? 0),
        'server_time'    => date('Y-m-d H:i:s')
    ]);
} catch (Throwable $e) {
    send_json([
        'success' => false,
        'error'   => 'Unable to update session heartbeat.'
    ], 500);
}
