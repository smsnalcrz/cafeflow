<?php
/**
 * CafeFlow - Core Authentication & RBAC Engine
 *
 * Centralized session handling, password authentication, role-based access
 * control (Barista vs Manager), CSRF token defense, and rate-limited brute force protection.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/audit.php';

if (!defined('AUTH_SESSION_NAME')) {
    define('AUTH_SESSION_NAME', 'cafeflow_session');
}

if (!defined('SESSION_IDLE_TIMEOUT')) {
    define('SESSION_IDLE_TIMEOUT', 1800); // 30 minutes idle inactivity threshold
}

if (!defined('REMEMBER_ME_COOKIE_NAME')) {
    define('REMEMBER_ME_COOKIE_NAME', 'cafeflow_remember');
}

if (!defined('REMEMBER_ME_DURATION')) {
    define('REMEMBER_ME_DURATION', 86400); // 24 hours (1 day) expiration for maximum POS device security
}

if (!class_exists('CafeFlowDbSessionHandler')) {
    /**
     * Stateless-safe PHP session handler backed by `php_sessions` (PostgreSQL / MySQL).
     * Enabled automatically on Vercel serverless or PostgreSQL deployments, or via SESSION_DRIVER=db.
     */
    class CafeFlowDbSessionHandler implements SessionHandlerInterface
    {
        private PDO $pdo;
        private int $ttl;
        private ?string $lastReadId = null;
        private ?string $lastReadData = null;

        public function __construct(PDO $pdo, int $ttl = 86400)
        {
            $this->pdo = $pdo;
            $this->ttl = $ttl;
        }

        public function open(string $path, string $name): bool
        {
            return true;
        }

        public function close(): bool
        {
            return true;
        }

        public function read(string $id): string|false
        {
            try {
                $stmt = $this->pdo->prepare('SELECT payload FROM php_sessions WHERE session_id = ? AND expires_at >= ? LIMIT 1');
                $stmt->execute([$id, time()]);
                $data = $stmt->fetchColumn();
                $payload = is_string($data) ? $data : '';
                if ($payload !== '') {
                    $this->lastReadId = $id;
                    $this->lastReadData = $payload;
                } else {
                    $this->lastReadId = null;
                    $this->lastReadData = null;
                }
                return $payload;
            } catch (Throwable $e) {
                error_log('[CafeFlow DbSession read] ' . $e->getMessage());
                return '';
            }
        }

        public function write(string $id, string $data): bool
        {
            if ($data !== '' && $this->lastReadId === $id && $this->lastReadData === $data) {
                return true;
            }
            try {
                $expiresAt = time() + $this->ttl;
                if (db_is_pgsql($this->pdo)) {
                    $stmt = $this->pdo->prepare('
                        INSERT INTO php_sessions (session_id, payload, expires_at)
                        VALUES (?, ?, ?)
                        ON CONFLICT (session_id) DO UPDATE SET
                            payload = EXCLUDED.payload,
                            expires_at = EXCLUDED.expires_at
                    ');
                } else {
                    $stmt = $this->pdo->prepare('
                        INSERT INTO php_sessions (session_id, payload, expires_at)
                        VALUES (?, ?, ?)
                        ON DUPLICATE KEY UPDATE
                            payload = VALUES(payload),
                            expires_at = VALUES(expires_at)
                    ');
                }
                $ok = $stmt->execute([$id, $data, $expiresAt]);
                if ($ok) {
                    $this->lastReadId = $id;
                    $this->lastReadData = $data;
                }
                return $ok;
            } catch (Throwable $e) {
                error_log('[CafeFlow DbSession write] ' . $e->getMessage());
                return false;
            }
        }

        public function destroy(string $id): bool
        {
            if ($this->lastReadId === $id) {
                $this->lastReadId = null;
                $this->lastReadData = null;
            }
            try {
                $stmt = $this->pdo->prepare('DELETE FROM php_sessions WHERE session_id = ?');
                return $stmt->execute([$id]);
            } catch (Throwable $e) {
                error_log('[CafeFlow DbSession destroy] ' . $e->getMessage());
                return false;
            }
        }

        public function gc(int $max_lifetime): int|false
        {
            try {
                $stmt = $this->pdo->prepare('DELETE FROM php_sessions WHERE expires_at < ?');
                $stmt->execute([time()]);
                return $stmt->rowCount();
            } catch (Throwable $e) {
                error_log('[CafeFlow DbSession gc] ' . $e->getMessage());
                return false;
            }
        }
    }
}

/**
 * Registers database-backed PHP sessions when running on Vercel serverless or PostgreSQL.
 */
function configure_session_handler(): void
{
    static $configured = false;
    if ($configured || session_status() !== PHP_SESSION_NONE) {
        return;
    }
    $configured = true;

    $sessionDriver = strtolower(trim((string) env_value('SESSION_DRIVER', '')));
    $useDb = ($sessionDriver === 'db')
        || ($sessionDriver !== 'files' && (db_configured_driver() === 'pgsql' || is_serverless_runtime()));

    if (!$useDb) {
        return;
    }

    try {
        $pdo = db();
        session_set_save_handler(new CafeFlowDbSessionHandler($pdo, REMEMBER_ME_DURATION), true);
    } catch (Throwable $e) {
        error_log('[CafeFlow SessionHandler fallback] ' . $e->getMessage());
    }
}

/**
 * Initializes secure PHP session with hardened cookie settings.
 */
function init_session(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        configure_session_handler();
        if (!headers_sent()) {
            $isHttps = is_https_request();

            session_name(AUTH_SESSION_NAME);
            session_set_cookie_params([
                'lifetime' => 0,              // Valid until browser session ends
                'path'     => '/',
                'domain'   => '',
                'secure'   => $isHttps,
                'httponly' => true,           // Protect against XSS session theft
                'samesite' => 'Lax'           // Protect against CSRF
            ]);
        }
        if (@session_start() && empty($_SESSION['audit_identity_v2'])) {
            // A pre-upgrade session, including pending 2FA, may have appeared in an audit export.
            if ($_SESSION) {
                $_SESSION = [];
                session_regenerate_id(true);
            }
            $_SESSION['audit_identity_v2'] = true;
        }
    }
}

function clear_auth_cache(): void
{
    current_user(true);
}

/**
 * Returns current authenticated user record or null if not logged in.
 */
function current_user(bool $forceFresh = false, bool $touchActivity = true): ?array
{
    static $cachedUser = null;
    if ($forceFresh) {
        $cachedUser = null;
        return null;
    }

    init_session();
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    // Server-enforced idle session inactivity timeout
    $now = time();
    if (!empty($_SESSION['last_activity']) && ($now - (int)$_SESSION['last_activity']) > SESSION_IDLE_TIMEOUT) {
        $hasRememberToken = !empty($_COOKIE[REMEMBER_ME_COOKIE_NAME]);
        if ($hasRememberToken && is_device_remembered((int)$_SESSION['user_id'])) {
            if ($touchActivity && (empty($_SESSION['last_activity']) || ($now - (int)$_SESSION['last_activity']) >= 60)) {
        $_SESSION['last_activity'] = $now;
    }
        } else {
            logout_user('timeout');
            if (is_api_request()) {
                send_json([
                    'success' => false,
                    'error'   => 'Your session has expired due to 30 minutes of inactivity. Please sign in again.',
                    'code'    => 'SESSION_EXPIRED'
                ], 401);
            } else {
                header('Location: login.php?timeout=1');
                exit;
            }
        }
    }
    if ($touchActivity && (empty($_SESSION['last_activity']) || ($now - (int)$_SESSION['last_activity']) >= 60)) {
        $_SESSION['last_activity'] = $now;
    }

    if ($cachedUser !== null && $cachedUser['user_id'] === $_SESSION['user_id']) {
        return $cachedUser;
    }

    try {
        $pdo = db();
        $trackId = !empty($_SESSION['audit_tracking_id']) ? (string)$_SESSION['audit_tracking_id'] : null;
        if ($trackId !== null) {
            $stmt = $pdo->prepare('
                SELECT u.user_id, u.full_name, u.username, u.email, u.role, u.status, u.created_at, u.last_login,
                       u.two_factor_reenroll_required
                  FROM users u
                 WHERE u.user_id = ?
                   AND NOT EXISTS (
                       SELECT 1 FROM user_sessions WHERE session_id = ? AND logout_at IS NOT NULL
                   )
                 LIMIT 1');
            $stmt->execute([$_SESSION['user_id'], $trackId]);
        } else {
            $stmt = $pdo->prepare('
                SELECT u.user_id, u.full_name, u.username, u.email, u.role, u.status, u.created_at, u.last_login,
                       u.two_factor_reenroll_required
                  FROM users u
                 WHERE u.user_id = ?
                 LIMIT 1');
            $stmt->execute([$_SESSION['user_id']]);
        }
        $user = $stmt->fetch();

        // Inactive, pending, or forced-2FA-reenroll accounts cannot stay authenticated
        if (!$user || $user['status'] !== 'active' || !empty($user['two_factor_reenroll_required'])) {
            logout_user('revoked');
            return null;
        }

        // Keep session payload in sync with database
        $_SESSION['user_role'] = strtolower($user['role']);
        $_SESSION['user_name'] = $user['full_name'];
        $_SESSION['username']  = $user['username'];
        $cachedUser = $user;
        return $user;
    } catch (Throwable $e) {
        error_log('[CafeFlow Auth] ' . $e->getMessage());
        return null;
    }
}

/**
 * Releases the PHP file-based session lock for read-only endpoints so concurrent
 * AJAX requests from the same browser session execute in parallel without blocking.
 */
function release_session_lock(): void
{
    if (PHP_SAPI !== 'cli' && !defined('CAFEFLOW_TESTING') && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

/**
 * Alias for current_user() matching common naming conventions.
 */
function get_auth_user(): ?array
{
    return current_user();
}

/**
 * Checks whether user is currently authenticated.
 */
function is_authenticated(): bool
{
    return current_user() !== null;
}

/**
 * Returns current user role ('barista' or 'manager') or null.
 */
function current_user_role(): ?string
{
    $user = current_user();
    return $user ? strtolower($user['role']) : null;
}

/**
 * Helper to determine if current request is expecting an API response.
 */
function is_api_request(): bool
{
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if (str_contains($uri, '/api/')) {
        return true;
    }
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    if (str_contains($accept, 'application/json')) {
        return true;
    }
    $requestedWith = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
    return strtolower($requestedWith) === 'xmlhttprequest';
}

/**
 * Enforces authentication.
 * For API requests: sends HTTP 401 with JSON error.
 * For web requests: redirects to login.php.
 */
function require_login(bool $touchActivity = true): array
{
    $user = current_user(false, $touchActivity);
    if (!$user) {
        if (is_api_request()) {
            send_json([
                'success' => false,
                'error'   => 'Authentication required. Please sign in.',
                'code'    => 'UNAUTHENTICATED'
            ], 401);
        } else {
            $currentUri = (string) ($_SERVER['REQUEST_URI'] ?? 'index.php');
            // Strip internal Vercel router query parameter from post-login redirect URLs
            $currentUri = preg_replace('/([?&])__cf_target=[^&]*(&?)/', '$1', $currentUri) ?? $currentUri;
            $currentUri = str_replace('?&', '?', $currentUri);
            $currentUri = rtrim($currentUri, '?&');
            if ($currentUri === '') {
                $currentUri = '/';
            }
            $redirect = urlencode($currentUri);
            header("Location: login.php?redirect={$redirect}");
            exit;
        }
    }
    return $user;
}

/**
 * Enforces role authorization (RBAC).
 * e.g. require_role('barista') or require_role(['barista', 'manager'])
 *
 * For API requests: sends HTTP 403 with JSON error.
 * For web requests: redirects to index.php with error notice.
 */
function require_role(string|array $allowedRoles, bool $touchActivity = true): array
{
    $user = require_login($touchActivity);
    $allowed = is_array($allowedRoles) ? array_map('strtolower', $allowedRoles) : [strtolower($allowedRoles)];
    $currentRole = strtolower($user['role'] ?? '');

    if (!in_array($currentRole, $allowed, true)) {
        if (is_api_request()) {
            send_json([
                'success' => false,
                'error'   => 'Access denied. Your role (' . ucfirst($currentRole) . ') is not authorized for this operation.',
                'code'    => 'FORBIDDEN'
            ], 403);
        } else {
            header('Location: index.php?error=forbidden');
            exit;
        }
    }
    return $user;
}

/**
 * Logs in a user, regenerates session ID to prevent fixation, sets security tokens,
 * and initializes tracking in user_sessions and audit_logs.
 */
function login_user(array $user, string $authMethod = 'password'): void
{
    clear_auth_cache();
    init_session();
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_regenerate_id(true);
    }

    $sessId = 'aud_' . bin2hex(random_bytes(16));

    $_SESSION['user_id']    = (int) $user['user_id'];
    $_SESSION['user_role']  = strtolower($user['role']);
    $_SESSION['user_name']  = $user['full_name'];
    $_SESSION['username']   = $user['username'];
    $_SESSION['user_email'] = $user['email'] ?? '';
    $_SESSION['logged_at']     = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['csrf_token']    = bin2hex(random_bytes(32));
    $_SESSION['audit_tracking_id'] = $sessId;

    try {
        $pdo = db();
        $nowExpr = db_now_expr($pdo);
        $nowMsExpr = db_now_expr($pdo, true);

        $stmt = $pdo->prepare("UPDATE users SET last_login = {$nowExpr} WHERE user_id = ?");
        $stmt->execute([(int) $user['user_id']]);

        // Record active session in user_sessions
        $ip = get_client_ip();
        $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? 'CLI/Unknown', 0, 255);
        if (db_is_pgsql($pdo)) {
            $sessSql = "
                INSERT INTO user_sessions (
                    session_id, user_id, ip_address, user_agent, auth_method, login_at, last_heartbeat_at, duration_seconds
                ) VALUES (?, ?, ?, ?, ?, {$nowMsExpr}, {$nowMsExpr}, 0)
                ON CONFLICT (session_id) DO UPDATE SET
                    user_id = EXCLUDED.user_id,
                    last_heartbeat_at = {$nowMsExpr}
            ";
        } else {
            $sessSql = "
                INSERT INTO user_sessions (
                    session_id, user_id, ip_address, user_agent, auth_method, login_at, last_heartbeat_at, duration_seconds
                ) VALUES (?, ?, ?, ?, ?, {$nowMsExpr}, {$nowMsExpr}, 0)
                ON DUPLICATE KEY UPDATE
                    user_id = VALUES(user_id),
                    last_heartbeat_at = {$nowMsExpr}
            ";
        }
        $sessStmt = $pdo->prepare($sessSql);
        $sessStmt->execute([$sessId, (int) $user['user_id'], $ip, $ua, $authMethod]);

        audit_log(
            'security',
            'auth_login',
            'Signed in successfully via ' . $authMethod,
            'user',
            (string) $user['user_id'],
            ['auth_method' => $authMethod, 'username' => $user['username']],
            $pdo,
            $user
        );
    } catch (Throwable $e) {
        error_log('[CafeFlow Auth] ' . $e->getMessage());
    }
}

/**
 * Destroys session, updates logout timestamp/duration in user_sessions, and cleans up cookies.
 */
function logout_user(string $reason = 'user_logout'): void
{
    static $isLoggingOut = false;
    if ($isLoggingOut) {
        return;
    }
    $isLoggingOut = true;

    try {
        init_session();
        $sessId = $_SESSION['audit_tracking_id'] ?? null;
        $userId = !empty($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
        $username = $_SESSION['username'] ?? 'unknown';
        $role = $_SESSION['user_role'] ?? 'unknown';

        if ($sessId) {
            try {
                $pdo = db();
                $nowMsExpr = db_now_expr($pdo, true);
                $durExpr = db_diff_seconds_expr($pdo, 'login_at', $nowMsExpr);
                $stmt = $pdo->prepare("
                    UPDATE user_sessions
                       SET logout_at = {$nowMsExpr},
                           duration_seconds = GREATEST(0, {$durExpr}),
                           logout_reason = ?
                     WHERE session_id = ? AND logout_at IS NULL
                ");
                $stmt->execute([$reason, $sessId]);

                if ($stmt->rowCount() === 1) {
                    audit_log(
                        'security',
                        'auth_logout',
                        'User signed out (' . $reason . ')',
                        'user',
                        $userId !== null ? (string)$userId : null,
                        ['reason' => $reason],
                        $pdo,
                        ['user_id' => $userId, 'username' => $username, 'role' => $role]
                    );
                }
            } catch (Throwable $e) {
                error_log('[CafeFlow Auth Logout] ' . $e->getMessage());
            }
        }

        clear_auth_cache();
        // Note: Do not clear remember token here so trusted device status is preserved for 24h
        $_SESSION = [];
        if (!headers_sent() && ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_destroy();
        }
    } finally {
        $isLoggingOut = false;
    }
}

/**
 * Generates or returns active CSRF token.
 */
function get_csrf_token(): string
{
    init_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Validates CSRF token from header or request.
 */
function validate_csrf_token(mixed $token = null): bool
{
    init_session();
    if (empty($_SESSION['csrf_token'])) {
        return false;
    }
    if ($token === null) {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? null);
    }
    return is_string($token) && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Revokes all active sessions and remember-me tokens for a target user.
 */
function revoke_user_sessions_and_tokens(PDO $pdo, int $userId, string $reason = 'revoked'): void
{
    $nowMsExpr = db_now_expr($pdo, true);
    $durExpr = db_diff_seconds_expr($pdo, 'login_at', $nowMsExpr);
    $stmtSess = $pdo->prepare("
        UPDATE user_sessions
           SET logout_at = {$nowMsExpr},
               duration_seconds = GREATEST(0, {$durExpr}),
               logout_reason = ?
         WHERE user_id = ? AND logout_at IS NULL
    ");
    $stmtSess->execute([$reason, $userId]);

    $stmtTok = $pdo->prepare('DELETE FROM user_remember_tokens WHERE user_id = ?');
    $stmtTok->execute([$userId]);
}

/**
 * Rate limit check: blocks after 5 failed login attempts within 15 minutes.
 */
function is_login_rate_limited(string $ip, string $username, PDO $pdo): bool
{
    try {
        $cutoffExpr = db_ago_expr($pdo, db_now_expr($pdo), 15, 'MINUTE');
        $stmtIp = $pdo->prepare("
            SELECT COUNT(*)
              FROM login_attempts
             WHERE ip_address = ?
               AND success = 0
               AND attempt_time > {$cutoffExpr}
        ");
        $stmtIp->execute([$ip]);
        if ((int) $stmtIp->fetchColumn() >= 5) {
            return true;
        }

        // Only apply a cross-IP username lock at a higher distributed threshold so a
        // remote attacker cannot lock out a legitimate cafe IP with 5 guesses.
        if ($username !== '') {
            $stmtUser = $pdo->prepare("
                SELECT COUNT(*)
                  FROM login_attempts
                 WHERE username = ?
                   AND success = 0
                   AND attempt_time > {$cutoffExpr}
            ");
            $stmtUser->execute([$username]);
            if ((int) $stmtUser->fetchColumn() >= 15) {
                return true;
            }
        }
        return false;
    } catch (Throwable $e) {
        error_log('[CafeFlow RateLimit] ' . $e->getMessage());
        return false;
    }
}

/**
 * Records a login attempt.
 */
function record_login_attempt(string $ip, string $username, bool $success, PDO $pdo): void
{
    try {
        $stmt = $pdo->prepare('INSERT INTO login_attempts (ip_address, username, success) VALUES (?, ?, ?)');
        $stmt->execute([$ip, $username, $success ? 1 : 0]);
        if ($success) {
            // Only clear failed attempts matching BOTH this client IP and username so a user
            // logging into another account cannot reset brute-force counters on this IP.
            $del = $pdo->prepare('DELETE FROM login_attempts WHERE ip_address = ? AND username = ? AND success = 0');
            $del->execute([$ip, $username]);
        } else {
            // Task 11: Record failed authentication attempt in security audit trail
            audit_log(
                'security',
                'auth_login_failed',
                "Failed authentication attempt for username '{$username}' from {$ip}",
                'user',
                null,
                ['ip' => $ip, 'username' => $username, 'outcome' => 'rejected'],
                $pdo
            );
        }
    } catch (Throwable $e) {
        error_log('[CafeFlow RateLimit] ' . $e->getMessage());
    }
}

/**
 * Helper to obtain client IP safely (honors proxy headers behind Vercel Edge).
 */
function get_client_ip(): string
{
    if (function_exists('is_trusted_proxy') ? is_trusted_proxy() : is_serverless_runtime()) {
        $candidates = [];
        if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            $candidates[] = trim((string) $_SERVER['HTTP_X_REAL_IP']);
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            foreach (explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']) as $part) {
                $candidates[] = trim($part);
            }
        }
        foreach ($candidates as $cand) {
            if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_IP) !== false) {
                return substr($cand, 0, 45);
            }
        }
    }
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    return substr($ip, 0, 45);
}

/**
 * 2FA Rate limit check: blocks after 5 failed 2FA attempts within 15 minutes.
 */
function is_2fa_rate_limited(int $userId, string $ip, PDO $pdo): bool
{
    try {
        $cutoffExpr = db_ago_expr($pdo, db_now_expr($pdo), 15, 'MINUTE');
        $stmt = $pdo->prepare("
            SELECT
                SUM(CASE WHEN ip_address = ? THEN 1 ELSE 0 END) AS ip_fails,
                COUNT(*) AS account_fails
              FROM two_factor_attempts
             WHERE user_id = ?
               AND success = 0
               AND attempt_time > {$cutoffExpr}
        ");
        $stmt->execute([$ip, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return ((int)($row['ip_fails'] ?? 0) >= 5) || ((int)($row['account_fails'] ?? 0) >= 10);
    } catch (Throwable $e) {
        error_log('[CafeFlow 2FA RateLimit] ' . $e->getMessage());
        return false;
    }
}

/**
 * Records a 2FA verification attempt.
 */
function record_2fa_attempt(int $userId, string $ip, string $attemptType, bool $success, PDO $pdo): void
{
    try {
        $validType = in_array($attemptType, ['totp', 'recovery'], true) ? $attemptType : 'totp';
        $stmt = $pdo->prepare('INSERT INTO two_factor_attempts (user_id, ip_address, attempt_type, success) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, $ip, $validType, $success ? 1 : 0]);
        if ($success) {
            $del = $pdo->prepare('DELETE FROM two_factor_attempts WHERE user_id = ? AND ip_address = ? AND success = 0');
            $del->execute([$userId, $ip]);
        }
    } catch (Throwable $e) {
        error_log('[CafeFlow 2FA RateLimit] ' . $e->getMessage());
    }
}

/**
 * Records an entry in the security audit log, with dual-write bridge to primary audit_logs.
 */
function log_security_audit(PDO $pdo, ?int $actorUserId, ?int $targetUserId, string $action, ?array $metadata = null): void
{
    try {
        $ip = get_client_ip();
        $userAgent = substr($_SERVER['HTTP_USER_AGENT'] ?? 'CLI/Unknown', 0, 255);
        $metaJson = audit_metadata_json($metadata);

        $stmt = $pdo->prepare('
            INSERT INTO security_audit_log (actor_user_id, target_user_id, action, ip_address, user_agent, metadata)
            VALUES (?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([$actorUserId, $targetUserId, $action, $ip, $userAgent, $metaJson]);

        // Dual-write bridge to unified audit_logs
        $meta = is_array($metadata) ? $metadata : [];
        if ($targetUserId !== null) {
            $meta['target_user_id'] = $targetUserId;
        }
        $desc = 'Security event: ' . str_replace('_', ' ', $action);
        audit_log(
            'security',
            $action,
            $desc,
            'user',
            $targetUserId !== null ? (string)$targetUserId : ($actorUserId !== null ? (string)$actorUserId : null),
            $meta,
            $pdo
        );
    } catch (Throwable $e) {
        error_log('[CafeFlow Audit] ' . $e->getMessage());
    }
}

/**
 * Returns pending 2FA state from session, or null if not pending or expired (5 min).
 */
function get_pending_2fa(): ?array
{
    init_session();
    if (empty($_SESSION['pending_2fa']) || !is_array($_SESSION['pending_2fa'])) {
        return null;
    }
    $pending = $_SESSION['pending_2fa'];
    $createdAt = (int) ($pending['created_at'] ?? 0);
    // Strict 5-minute expiration
    if (time() - $createdAt > 300) {
        clear_pending_2fa();
        return null;
    }
    return $pending;
}

/**
 * Clears pending 2FA authentication state from session.
 */
function clear_pending_2fa(): void
{
    init_session();
    unset($_SESSION['pending_2fa']);
}

/**
 * Returns pending password reset state from session, or null if not pending or expired (5 min).
 */
function get_pending_password_reset(): ?array
{
    init_session();
    if (empty($_SESSION['pending_password_reset']) || !is_array($_SESSION['pending_password_reset'])) {
        return null;
    }
    $pending = $_SESSION['pending_password_reset'];
    $createdAt = (int) ($pending['created_at'] ?? 0);
    // Strict 5-minute expiration
    if (time() - $createdAt > 300) {
        clear_pending_password_reset();
        return null;
    }
    return $pending;
}

/**
 * Clears pending password reset state from session.
 */
function clear_pending_password_reset(): void
{
    init_session();
    unset($_SESSION['pending_password_reset']);
}

/**
 * Creates and sets a persistent remember-me token on device and database.
 */
function set_remember_me_token(int $userId, ?PDO $pdo = null, int $durationSeconds = REMEMBER_ME_DURATION): bool
{
    try {
        $db = $pdo ?: db();

        // Clean up expired tokens or existing selector for this client
        $oldCookie = $_COOKIE[REMEMBER_ME_COOKIE_NAME] ?? null;
        if ($oldCookie && is_string($oldCookie) && str_contains($oldCookie, ':')) {
            [$oldSelector] = explode(':', $oldCookie, 2);
            $db->prepare('DELETE FROM user_remember_tokens WHERE selector = ?')->execute([$oldSelector]);
        }
        $nowExpr = db_now_expr($db);
        $db->prepare("DELETE FROM user_remember_tokens WHERE user_id = ? AND expires_at <= {$nowExpr}")->execute([$userId]);

        $selector = bin2hex(random_bytes(8)); // 16 chars
        $validator = bin2hex(random_bytes(32)); // 64 chars
        $hashedValidator = hash('sha256', $validator);
        $expiresAt = date('Y-m-d H:i:s', time() + $durationSeconds);

        $stmt = $db->prepare('
            INSERT INTO user_remember_tokens (user_id, selector, hashed_validator, expires_at)
            VALUES (?, ?, ?, ?)
        ');
        $stmt->execute([$userId, $selector, $hashedValidator, $expiresAt]);

        $isHttps = is_https_request();

        if (!headers_sent()) {
            setcookie(
                REMEMBER_ME_COOKIE_NAME,
                $selector . ':' . $validator,
                [
                    'expires'  => time() + $durationSeconds,
                    'path'     => '/',
                    'domain'   => '',
                    'secure'   => $isHttps,
                    'httponly' => true,
                    'samesite' => 'Lax'
                ]
            );
        }
        $_COOKIE[REMEMBER_ME_COOKIE_NAME] = $selector . ':' . $validator;
        return true;
    } catch (Throwable $e) {
        error_log('[CafeFlow RememberMe Error] ' . $e->getMessage());
        return false;
    }
}

/**
 * Checks whether the current client device has a valid, non-expired trusted device token for the user.
 * Used to bypass 2FA challenges on recognized terminals within the 24-hour window.
 */
function is_device_remembered(int $userId, ?PDO $pdo = null): bool
{
    $cookie = $_COOKIE[REMEMBER_ME_COOKIE_NAME] ?? null;
    if (!$cookie || !is_string($cookie) || !str_contains($cookie, ':')) {
        return false;
    }

    [$selector, $validator] = explode(':', $cookie, 2);
    if (strlen($selector) !== 16 || strlen($validator) !== 64) {
        return false;
    }

    try {
        $db = $pdo ?: db();
        $nowExpr = db_now_expr($db);
        $stmt = $db->prepare("
            SELECT token_id, user_id, hashed_validator, expires_at
              FROM user_remember_tokens
             WHERE selector = ? AND user_id = ? AND expires_at > {$nowExpr}
             LIMIT 1
        ");
        $stmt->execute([$selector, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return false;
        }

        if (!hash_equals($row['hashed_validator'], hash('sha256', $validator))) {
            return false;
        }

        return true;
    } catch (Throwable $e) {
        error_log('[CafeFlow Device Trust Check Error] ' . $e->getMessage());
        return false;
    }
}

/**
 * Validates persistent remember-me cookie and authenticates user if valid.
 * Performs OWASP validator token rotation upon every successful check.
 */
function check_remember_me_token(?PDO $pdo = null): ?array
{
    $cookie = $_COOKIE[REMEMBER_ME_COOKIE_NAME] ?? null;
    if (!$cookie || !is_string($cookie) || !str_contains($cookie, ':')) {
        return null;
    }

    [$selector, $validator] = explode(':', $cookie, 2);
    if (strlen($selector) !== 16 || strlen($validator) !== 64) {
        return null;
    }

    try {
        $db = $pdo ?: db();
        $nowExpr = db_now_expr($db);
        $stmt = $db->prepare("
            SELECT t.token_id, t.user_id, t.hashed_validator, t.expires_at,
                   u.user_id, u.full_name, u.username, u.email, u.role, u.status
              FROM user_remember_tokens t
              JOIN users u ON u.user_id = t.user_id
             WHERE t.selector = ? AND t.expires_at > {$nowExpr}
             LIMIT 1
        ");
        $stmt->execute([$selector]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        if (!hash_equals($row['hashed_validator'], hash('sha256', $validator))) {
            // Tampered validator or stolen token: revoke token immediately
            clear_remember_me_token($db);
            return null;
        }

        if ($row['status'] !== 'active') {
            clear_remember_me_token($db);
            return null;
        }

        // Token rotation: regenerate validator for next request
        $newValidator = bin2hex(random_bytes(32));
        $newHashed = hash('sha256', $newValidator);
        $update = $db->prepare('UPDATE user_remember_tokens SET hashed_validator = ? WHERE token_id = ?');
        $update->execute([$newHashed, $row['token_id']]);

        $isHttps = is_https_request();
        $expireTime = strtotime($row['expires_at']);
        if (!headers_sent()) {
            setcookie(
                REMEMBER_ME_COOKIE_NAME,
                $selector . ':' . $newValidator,
                [
                    'expires'  => $expireTime,
                    'path'     => '/',
                    'domain'   => '',
                    'secure'   => $isHttps,
                    'httponly' => true,
                    'samesite' => 'Lax'
                ]
            );
        }
        $_COOKIE[REMEMBER_ME_COOKIE_NAME] = $selector . ':' . $newValidator;

        $user = [
            'user_id'   => (int)$row['user_id'],
            'full_name' => $row['full_name'],
            'username'  => $row['username'],
            'email'     => $row['email'],
            'role'      => $row['role'],
            'status'    => $row['status']
        ];

        login_user($user, 'remember_me');
        return $user;
    } catch (Throwable $e) {
        error_log('[CafeFlow RememberMe Check Error] ' . $e->getMessage());
        return null;
    }
}

/**
 * Invalidates persistent remember-me token from DB and deletes client cookie.
 */
function clear_remember_me_token(?PDO $pdo = null): void
{
    $cookie = $_COOKIE[REMEMBER_ME_COOKIE_NAME] ?? null;
    if ($cookie && is_string($cookie) && str_contains($cookie, ':')) {
        [$selector] = explode(':', $cookie, 2);
        try {
            $db = $pdo ?: db();
            $del = $db->prepare('DELETE FROM user_remember_tokens WHERE selector = ?');
            $del->execute([$selector]);
        } catch (Throwable $e) {
            // ignore
        }
    }

    if (!headers_sent()) {
        setcookie(REMEMBER_ME_COOKIE_NAME, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'domain'   => '',
            'secure'   => false,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
    }
    unset($_COOKIE[REMEMBER_ME_COOKIE_NAME]);
}
