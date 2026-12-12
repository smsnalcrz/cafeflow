<?php
/**
 * CafeFlow - Authentication API
 * Handles login, session inspection, and logout for authorized personnel.
 * Public account registration is permanently disabled.
 */
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/totp.php';

$pdo = db();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// -----------------------------------------------------------------------------
// GET: Current Authenticated User (Session Check)
// -----------------------------------------------------------------------------
if ($method === 'GET') {
    $user = current_user();
    if (!$user) {
        $pending = get_pending_2fa();
        $pendingReset = get_pending_password_reset();
        send_json([
            'success'             => false,
            'authenticated'       => false,
            'requires_2fa'        => $pending !== null,
            'reenroll_required'   => ($pending['mode'] ?? '') === 'reenroll',
            'pending_username'    => $pending['username'] ?? ($pendingReset['username'] ?? ''),
            'pending_reset'       => $pendingReset !== null,
            'pending_reset_stage' => $pendingReset['stage'] ?? null,
            'csrf_token'          => get_csrf_token()
        ]);
    }

    send_json([
        'success'       => true,
        'authenticated' => true,
        'user'          => [
            'user_id'    => (int) $user['user_id'],
            'full_name'  => $user['full_name'],
            'username'   => $user['username'],
            'email'      => $user['email'],
            'role'       => strtolower($user['role']),
            'status'     => $user['status'],
            'created_at' => $user['created_at'],
            'last_login' => $user['last_login']
        ],
        'csrf_token'    => get_csrf_token()
    ]);
}

// -----------------------------------------------------------------------------
// POST: Login, Logout (Registration Permanently Disabled)
// -----------------------------------------------------------------------------
require_method('POST');
init_session();

// Handle both JSON body and form-urlencoded
$isForm = !empty($_POST) || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/x-www-form-urlencoded');
$data = $isForm ? $_POST : read_json();

$actionRaw = cf_str($data['action'] ?? null);
$action = $actionRaw !== null ? trim($actionRaw) : '';
$clientIp = get_client_ip();
$csrfRaw = $data['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
$csrfTokenInput = is_string($csrfRaw) ? $csrfRaw : null;

// Enforce CSRF on session-bound POST actions
if (in_array($action, ['verify_2fa', 'cancel_2fa', 'forgot_password_verify', 'forgot_password_complete', 'cancel_reset'], true)) {
    if ((PHP_SAPI !== 'cli' || !empty($_SESSION['csrf_token'])) && !validate_csrf_token($csrfTokenInput)) {
        fail(403, 'CSRF security token invalid or missing. Please refresh and try again.');
    }
}

// -----------------------------------------------------------------------------
// 1. Action: Login
// -----------------------------------------------------------------------------
if ($action === 'login') {
    $idRaw = $data['identifier'] ?? ($data['username'] ?? null);
    $pwRaw = $data['password'] ?? null;
    if (!is_string($idRaw) || !is_string($pwRaw)) {
        fail(422, 'Username/email and password must be text values.');
    }
    $identifier = trim($idRaw);
    $password   = $pwRaw;

    if ($identifier === '' || $password === '') {
        fail(422, 'Please enter both username/email and password.');
    }
    if (cf_str_len($identifier) > 100 || strlen($password) > 256) {
        fail(422, 'Login credentials exceed maximum allowed length.');
    }

    // Rate limiting check: max 5 failed attempts in last 15 minutes
    if (is_login_rate_limited($clientIp, $identifier, $pdo)) {
        fail(429, 'Too many failed login attempts. For security reasons, please wait 15 minutes before trying again.');
    }

    // Lookup user by username or email
    $stmt = $pdo->prepare('
        SELECT user_id, full_name, username, email, password_hash, role, status,
               two_factor_secret, two_factor_enabled, two_factor_confirmed_at,
               two_factor_recovery_codes, two_factor_last_used_step, two_factor_reenroll_required
          FROM users
         WHERE (username = ? OR email = ?)
         LIMIT 1
    ');
    $stmt->execute([$identifier, $identifier]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        record_login_attempt($clientIp, $identifier, false, $pdo);
        fail(401, 'Invalid username/email or password.');
    }

    // Check account status
    if ($user['status'] === 'pending') {
        record_login_attempt($clientIp, $identifier, false, $pdo);
        fail(403, 'Your account registration is currently pending approval by a Manager.');
    }
    if ($user['status'] !== 'active') {
        record_login_attempt($clientIp, $identifier, false, $pdo);
        fail(403, 'This account has been deactivated. Please contact an authorized administrator.');
    }

    // Clear primary login rate limiting counter on valid credentials
    record_login_attempt($clientIp, $identifier, true, $pdo);

    $rememberRaw = $data['remember_me'] ?? false;
    if ($rememberRaw === '' || $rememberRaw === null) {
        $rememberMe = false;
    } else {
        $parsedRemember = cf_bool($rememberRaw);
        if ($parsedRemember === null) {
            fail(422, 'Invalid remember_me option.');
        }
        $rememberMe = $parsedRemember;
    }

    // Case A: Administrative reset requires 2FA re-enrollment
    if (!empty($user['two_factor_reenroll_required'])) {
        init_session();
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        $_SESSION['pending_2fa'] = [
            'user_id'     => (int) $user['user_id'],
            'username'    => $user['username'],
            'full_name'   => $user['full_name'],
            'mode'        => 'reenroll',
            'remember_me' => $rememberMe,
            'created_at'  => time()
        ];

        send_json([
            'success'           => true,
            'requires_2fa'      => true,
            'reenroll_required' => true,
            'username'          => $user['username'],
            'message'           => 'Administrative reset requires Two-Factor Authentication re-enrollment.',
            'csrf_token'        => get_csrf_token()
        ]);
    }

    // Case B: 2FA is active on this account
    if (!empty($user['two_factor_enabled'])) {
        // If this device was remembered within 24 hours, bypass the 2FA challenge!
        if (function_exists('is_device_remembered') && is_device_remembered((int)$user['user_id'], $pdo)) {
            clear_pending_2fa();
            login_user($user, 'password_remembered_device');
            if ($rememberMe) {
                set_remember_me_token((int) $user['user_id'], $pdo);
            }

            $role = strtolower($user['role']);
            $redirect = 'index.php';

            send_json([
                'success'    => true,
                'message'    => 'Signed in successfully. Welcome back, ' . htmlspecialchars($user['full_name']) . '!',
                'redirect'   => $redirect,
                'user'       => [
                    'user_id'   => (int) $user['user_id'],
                    'full_name' => $user['full_name'],
                    'username'  => $user['username'],
                    'email'     => $user['email'],
                    'role'      => $role,
                    'status'    => $user['status']
                ],
                'csrf_token' => get_csrf_token()
            ]);
        }

        init_session();
        if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        $_SESSION['pending_2fa'] = [
            'user_id'     => (int) $user['user_id'],
            'username'    => $user['username'],
            'full_name'   => $user['full_name'],
            'mode'        => 'login',
            'remember_me' => $rememberMe,
            'created_at'  => time()
        ];

        send_json([
            'success'           => true,
            'requires_2fa'      => true,
            'reenroll_required' => false,
            'username'          => $user['username'],
            'message'           => 'Two-factor authentication required.',
            'csrf_token'        => get_csrf_token()
        ]);
    }

    // Case C: Standard password-only login (2FA disabled)
    clear_pending_2fa();
    login_user($user);
    if ($rememberMe) {
        set_remember_me_token((int) $user['user_id'], $pdo);
    }

    // Determine target redirect based on RBAC
    $role = strtolower($user['role']);
    $redirect = 'index.php';

    send_json([
        'success'    => true,
        'message'    => 'Signed in successfully. Welcome back, ' . htmlspecialchars($user['full_name']) . '!',
        'redirect'   => $redirect,
        'user'       => [
            'user_id'   => (int) $user['user_id'],
            'full_name' => $user['full_name'],
            'username'  => $user['username'],
            'email'     => $user['email'],
            'role'      => $role,
            'status'    => $user['status']
        ],
        'csrf_token' => get_csrf_token()
    ]);
}

// -----------------------------------------------------------------------------
// 2. Action: Verify 2FA Challenge (TOTP Code or Recovery Code)
// -----------------------------------------------------------------------------
if ($action === 'verify_2fa') {
    $pending = get_pending_2fa();
    if (!$pending || empty($pending['user_id'])) {
        clear_pending_2fa();
        fail(401, 'Two-factor authentication session expired or invalid. Please sign in again.');
    }

    $pendingUserId = (int) $pending['user_id'];

    // Retrieve target user securely from session-stored ID
    $stmt = $pdo->prepare('
        SELECT user_id, full_name, username, email, role, status,
               two_factor_secret, two_factor_enabled, two_factor_last_used_step, two_factor_recovery_codes
          FROM users
         WHERE user_id = ?
         LIMIT 1
    ');
    $stmt->execute([$pendingUserId]);
    $user = $stmt->fetch();

    if (!$user || $user['status'] !== 'active' || empty($user['two_factor_enabled'])) {
        clear_pending_2fa();
        fail(401, 'Two-factor authentication session is invalid.');
    }

    // Enforce 2FA brute force rate limiting (max 5 failed attempts in 15 mins)
    if (is_2fa_rate_limited($pendingUserId, $clientIp, $pdo)) {
        fail(429, 'Too many failed 2FA verification attempts. Please wait 15 minutes before trying again.');
    }

    $rawCode = $data['code'] ?? '';
    $rawRecovery = $data['recovery_code'] ?? '';
    if (!is_string($rawCode) || !is_string($rawRecovery)) {
        fail(422, 'Authentication code must be a text value.');
    }
    $code = trim($rawCode);
    $recoveryCode = trim($rawRecovery);

    if ($code !== '' && $recoveryCode !== '') {
        fail(422, 'Submit either a 6-digit authenticator code or a recovery code, not both.');
    }

    $verified = false;

    // Method A: One-time Recovery Code
    if ($recoveryCode !== '') {
        if (!preg_match('/^[A-Za-z0-9]{4}-?[A-Za-z0-9]{4}$/', $recoveryCode)) {
            record_2fa_attempt($pendingUserId, $clientIp, 'recovery', false, $pdo);
            fail(422, 'Invalid recovery code format. Expected 8-character code (XXXX-XXXX).');
        }
        $burned = totp_verify_and_burn_recovery_code($pdo, $pendingUserId, $recoveryCode);
        if (!$burned) {
            record_2fa_attempt($pendingUserId, $clientIp, 'recovery', false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }
        record_2fa_attempt($pendingUserId, $clientIp, 'recovery', true, $pdo);
        $verified = true;
    }
    // Method B: 6-Digit Authenticator TOTP Code
    elseif ($code !== '') {
        if (!preg_match('/^\d{6}$/', $code)) {
            record_2fa_attempt($pendingUserId, $clientIp, 'totp', false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        try {
            $secret = totp_decrypt_secret($user['two_factor_secret'] ?? '');
        } catch (Throwable) {
            record_2fa_attempt($pendingUserId, $clientIp, 'totp', false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        $lastStep = $user['two_factor_last_used_step'] !== null ? (int) $user['two_factor_last_used_step'] : null;
        $matchedStep = totp_find_matching_step($secret, $code, null, 1, $lastStep);

        if ($matchedStep === null) {
            record_2fa_attempt($pendingUserId, $clientIp, 'totp', false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        // Enforce atomic replay protection in database
        $upStep = $pdo->prepare('
            UPDATE users 
               SET two_factor_last_used_step = ? 
             WHERE user_id = ? 
               AND (two_factor_last_used_step IS NULL OR two_factor_last_used_step < ?)
        ');
        $upStep->execute([$matchedStep, $pendingUserId, $matchedStep]);

        if ($upStep->rowCount() === 0) {
            // Concurrent request already claimed this step
            record_2fa_attempt($pendingUserId, $clientIp, 'totp', false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        record_2fa_attempt($pendingUserId, $clientIp, 'totp', true, $pdo);
        $verified = true;
    } else {
        fail(422, 'Please enter your authentication code.');
    }

    if (!$verified) {
        fail(401, 'Invalid authentication code. Please try again.');
    }

    // 2FA Verified! Clear pending state and establish fully authenticated session
    $rememberMe = !empty($pending['remember_me']);
    clear_pending_2fa();
    login_user($user, 'password_2fa');
    if ($rememberMe) {
        set_remember_me_token((int) $user['user_id'], $pdo);
    }

    $role = strtolower($user['role']);
    $redirect = 'index.php';

    send_json([
        'success'    => true,
        'message'    => 'Signed in successfully. Welcome back, ' . htmlspecialchars($user['full_name']) . '!',
        'redirect'   => $redirect,
        'user'       => [
            'user_id'   => (int) $user['user_id'],
            'full_name' => $user['full_name'],
            'username'  => $user['username'],
            'email'     => $user['email'],
            'role'      => $role,
            'status'    => $user['status']
        ],
        'csrf_token' => get_csrf_token()
    ]);
}

// -----------------------------------------------------------------------------
// 3. Action: Cancel Pending 2FA Authentication
// -----------------------------------------------------------------------------
if ($action === 'cancel_2fa') {
    clear_pending_2fa();
    send_json([
        'success' => true,
        'message' => 'Two-factor verification cancelled.'
    ]);
}

// -----------------------------------------------------------------------------
// 4. Action: Register (PERMANENTLY DISABLED)
// -----------------------------------------------------------------------------
if ($action === 'register') {
    fail(403, 'Public account registration is permanently disabled. Employee accounts must be provisioned by an authorized Manager.');
}

// -----------------------------------------------------------------------------
// 5. Action: Logout
// -----------------------------------------------------------------------------
if ($action === 'logout') {
    if ((PHP_SAPI !== 'cli' || !empty($_SESSION['user_id'])) && !validate_csrf_token($csrfTokenInput)) {
        fail(403, 'CSRF security token invalid or missing. Please refresh and try again.');
    }
    clear_pending_2fa();
    clear_pending_password_reset();
    logout_user();
    send_json([
        'success'  => true,
        'message'  => 'Successfully signed out.',
        'redirect' => 'login.php'
    ]);
}

// -----------------------------------------------------------------------------
// 6. Action: Login via 2FA (Direct TOTP / Recovery Code Sign-In)
// -----------------------------------------------------------------------------
if ($action === 'login_via_2fa') {
    $idRaw = $data['identifier'] ?? ($data['username'] ?? null);
    $rawCode = $data['code'] ?? '';
    $rawRecovery = $data['recovery_code'] ?? '';
    if (!is_string($idRaw) || !is_string($rawCode) || !is_string($rawRecovery)) {
        fail(422, 'Identifier and authentication code must be text values.');
    }
    $identifier = trim($idRaw);
    $code = trim($rawCode);
    $recoveryCode = trim($rawRecovery);

    if ($identifier === '' || cf_str_len($identifier) > 100) {
        fail(422, 'Please enter a valid username or email address (1 to 100 characters).');
    }
    if ($code === '' && $recoveryCode === '') {
        fail(422, 'Please enter your 6-digit Google Authenticator code or recovery code.');
    }
    if ($code !== '' && $recoveryCode !== '') {
        fail(422, 'Submit either a 6-digit authenticator code or a recovery code, not both.');
    }
    $rememberRaw = $data['remember_me'] ?? false;
    if ($rememberRaw === '' || $rememberRaw === null) {
        $directRememberMe = false;
    } else {
        $parsedDirectRemember = cf_bool($rememberRaw);
        if ($parsedDirectRemember === null) {
            fail(422, 'Invalid remember_me option.');
        }
        $directRememberMe = $parsedDirectRemember;
    }

    if (is_login_rate_limited($clientIp, $identifier, $pdo)) {
        fail(429, 'Too many failed login attempts. Please wait 15 minutes before trying again.');
    }

    $stmt = $pdo->prepare('
        SELECT user_id, full_name, username, email, password_hash, role, status,
               two_factor_secret, two_factor_enabled, two_factor_confirmed_at,
               two_factor_recovery_codes, two_factor_last_used_step, two_factor_reenroll_required
          FROM users
         WHERE (username = ? OR email = ?)
         LIMIT 1
    ');
    $stmt->execute([$identifier, $identifier]);
    $user = $stmt->fetch();

    if (!$user) {
        record_login_attempt($clientIp, $identifier, false, $pdo);
        fail(401, 'Invalid username or authentication code.');
    }

    if ($user['status'] !== 'active') {
        record_login_attempt($clientIp, $identifier, false, $pdo);
        fail(403, 'This account is not active. Please contact an authorized administrator.');
    }

    if (empty($user['two_factor_enabled'])) {
        fail(400, 'Two-Factor Authentication is not enabled for this account. Please sign in using your password.');
    }

    if (!empty($user['two_factor_reenroll_required'])) {
        fail(400, 'Administrative reset requires Two-Factor Authentication re-enrollment. Please sign in with your password.');
    }

    $userId = (int) $user['user_id'];
    if (is_2fa_rate_limited($userId, $clientIp, $pdo)) {
        fail(429, 'Too many failed 2FA verification attempts. Please wait 15 minutes before trying again.');
    }

    $verified = false;
    if ($recoveryCode !== '') {
        if (!preg_match('/^[A-Za-z0-9]{4}-?[A-Za-z0-9]{4}$/', $recoveryCode)) {
            record_2fa_attempt($userId, $clientIp, 'recovery', false, $pdo);
            record_login_attempt($clientIp, $identifier, false, $pdo);
            fail(422, 'Invalid recovery code format. Expected 8-character code (XXXX-XXXX).');
        }
        $burned = totp_verify_and_burn_recovery_code($pdo, $userId, $recoveryCode);
        if (!$burned) {
            record_2fa_attempt($userId, $clientIp, 'recovery', false, $pdo);
            record_login_attempt($clientIp, $identifier, false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }
        record_2fa_attempt($userId, $clientIp, 'recovery', true, $pdo);
        $verified = true;
    } elseif ($code !== '') {
        if (!preg_match('/^\d{6}$/', $code)) {
            record_2fa_attempt($userId, $clientIp, 'totp', false, $pdo);
            record_login_attempt($clientIp, (string)$user['username'], false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        try {
            $secret = totp_decrypt_secret($user['two_factor_secret'] ?? '');
        } catch (Throwable) {
            record_2fa_attempt($userId, $clientIp, 'totp', false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        $lastStep = $user['two_factor_last_used_step'] !== null ? (int) $user['two_factor_last_used_step'] : null;
        $matchedStep = totp_find_matching_step($secret, $code, null, 1, $lastStep);

        if ($matchedStep === null) {
            record_2fa_attempt($userId, $clientIp, 'totp', false, $pdo);
            record_login_attempt($clientIp, $identifier, false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        $upStep = $pdo->prepare('
            UPDATE users 
               SET two_factor_last_used_step = ? 
             WHERE user_id = ? 
               AND (two_factor_last_used_step IS NULL OR two_factor_last_used_step < ?)
        ');
        $upStep->execute([$matchedStep, $userId, $matchedStep]);
        if ($upStep->rowCount() === 0) {
            record_2fa_attempt($userId, $clientIp, 'totp', false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        record_2fa_attempt($userId, $clientIp, 'totp', true, $pdo);
        $verified = true;
    }

    if (!$verified) {
        fail(401, 'Invalid authentication code. Please try again.');
    }

    record_login_attempt($clientIp, $identifier, true, $pdo);
    log_security_audit($pdo, $userId, $userId, 'login_via_2fa', ['method' => $recoveryCode ? 'recovery' : 'totp']);

    clear_pending_2fa();
    clear_pending_password_reset();
    login_user($user, 'direct_2fa');
    if ($directRememberMe) {
        set_remember_me_token((int) $user['user_id'], $pdo);
    }

    send_json([
        'success'    => true,
        'message'    => 'Signed in successfully via Two-Factor Authentication. Welcome back, ' . htmlspecialchars($user['full_name']) . '!',
        'redirect'   => 'index.php',
        'user'       => [
            'user_id'   => (int) $user['user_id'],
            'full_name' => $user['full_name'],
            'username'  => $user['username'],
            'email'     => $user['email'],
            'role'      => strtolower($user['role']),
            'status'    => $user['status']
        ],
        'csrf_token' => get_csrf_token()
    ]);
}

// -----------------------------------------------------------------------------
// 7. Action: Forgot Password - Step 1: Initialize
// -----------------------------------------------------------------------------
if ($action === 'forgot_password_init') {
    $idRaw = $data['identifier'] ?? ($data['username'] ?? null);
    if (!is_string($idRaw)) {
        fail(422, 'Username or email must be a text value.');
    }
    $identifier = trim($idRaw);

    if ($identifier === '' || cf_str_len($identifier) > 100) {
        fail(422, 'Please enter a valid username or email address (1 to 100 characters).');
    }

    if (is_login_rate_limited($clientIp, $identifier, $pdo)) {
        fail(429, 'Too many failed attempts. Please wait 15 minutes before trying again.');
    }

    $stmt = $pdo->prepare('
        SELECT user_id, full_name, username, email, role, status,
               two_factor_enabled, two_factor_reenroll_required
          FROM users
         WHERE (username = ? OR email = ?)
         LIMIT 1
    ');
    $stmt->execute([$identifier, $identifier]);
    $user = $stmt->fetch();

    if (!$user) {
        record_login_attempt($clientIp, $identifier, false, $pdo);
        fail(404, 'No account found with that username or email address.');
    }

    if ($user['status'] !== 'active') {
        fail(403, 'This account is not active. Please contact an authorized administrator.');
    }

    if (empty($user['two_factor_enabled'])) {
        fail(400, 'Two-Factor Authentication is not enabled for this account. Self-service password reset requires active 2FA. Please ask your Store Manager to reset your password.');
    }

    if (!empty($user['two_factor_reenroll_required'])) {
        fail(400, 'Two-Factor Authentication re-enrollment is pending for this account. Please ask your Store Manager to reset your password.');
    }

    init_session();
    if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) {
        @session_regenerate_id(true);
    }
    $_SESSION['pending_password_reset'] = [
        'user_id'    => (int) $user['user_id'],
        'username'   => $user['username'],
        'full_name'  => $user['full_name'],
        'stage'      => 'awaiting_2fa',
        'created_at' => time()
    ];

    send_json([
        'success'      => true,
        'requires_2fa' => true,
        'username'     => $user['username'],
        'message'      => 'Enter your Google Authenticator code to verify your identity.',
        'csrf_token'   => get_csrf_token()
    ]);
}

// -----------------------------------------------------------------------------
// 8. Action: Forgot Password - Step 2: Verify 2FA
// -----------------------------------------------------------------------------
if ($action === 'forgot_password_verify') {
    $pending = get_pending_password_reset();
    if (!$pending || empty($pending['user_id']) || ($pending['stage'] ?? '') !== 'awaiting_2fa') {
        clear_pending_password_reset();
        fail(401, 'Password reset session has expired or is invalid. Please start again.');
    }

    $userId = (int) $pending['user_id'];
    $stmt = $pdo->prepare('
        SELECT user_id, full_name, username, status, two_factor_secret, two_factor_enabled,
               two_factor_last_used_step, two_factor_recovery_codes
          FROM users
         WHERE user_id = ?
         LIMIT 1
    ');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user || $user['status'] !== 'active' || empty($user['two_factor_enabled'])) {
        clear_pending_password_reset();
        fail(401, 'User account is not eligible for password reset.');
    }

    if (is_2fa_rate_limited($userId, $clientIp, $pdo)) {
        fail(429, 'Too many failed 2FA verification attempts. Please wait 15 minutes before trying again.');
    }

    $rawCode = $data['code'] ?? '';
    $rawRecovery = $data['recovery_code'] ?? '';
    if (!is_string($rawCode) || !is_string($rawRecovery)) {
        fail(422, 'Authentication code must be a text value.');
    }
    $code = trim($rawCode);
    $recoveryCode = trim($rawRecovery);
    if ($code !== '' && $recoveryCode !== '') {
        fail(422, 'Submit either a 6-digit authenticator code or a recovery code, not both.');
    }
    $verified = false;

    if ($recoveryCode !== '') {
        if (!preg_match('/^[A-Za-z0-9]{4}-?[A-Za-z0-9]{4}$/', $recoveryCode)) {
            record_2fa_attempt($userId, $clientIp, 'recovery', false, $pdo);
            fail(422, 'Invalid recovery code format. Expected 8-character code (XXXX-XXXX).');
        }
        $burned = totp_verify_and_burn_recovery_code($pdo, $userId, $recoveryCode);
        if (!$burned) {
            record_2fa_attempt($userId, $clientIp, 'recovery', false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }
        record_2fa_attempt($userId, $clientIp, 'recovery', true, $pdo);
        $verified = true;
    } elseif ($code !== '') {
        if (!preg_match('/^\d{6}$/', $code)) {
            record_2fa_attempt($userId, $clientIp, 'totp', false, $pdo);
            record_login_attempt($clientIp, (string)$user['username'], false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        try {
            $secret = totp_decrypt_secret($user['two_factor_secret'] ?? '');
        } catch (Throwable) {
            record_2fa_attempt($userId, $clientIp, 'totp', false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        $lastStep = $user['two_factor_last_used_step'] !== null ? (int) $user['two_factor_last_used_step'] : null;
        $matchedStep = totp_find_matching_step($secret, $code, null, 1, $lastStep);

        if ($matchedStep === null) {
            record_2fa_attempt($userId, $clientIp, 'totp', false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        $upStep = $pdo->prepare('
            UPDATE users 
               SET two_factor_last_used_step = ? 
             WHERE user_id = ? 
               AND (two_factor_last_used_step IS NULL OR two_factor_last_used_step < ?)
        ');
        $upStep->execute([$matchedStep, $userId, $matchedStep]);
        if ($upStep->rowCount() === 0) {
            record_2fa_attempt($userId, $clientIp, 'totp', false, $pdo);
            fail(401, 'Invalid authentication code. Please try again.');
        }

        record_2fa_attempt($userId, $clientIp, 'totp', true, $pdo);
        $verified = true;
    } else {
        fail(422, 'Please enter your authentication code.');
    }

    if (!$verified) {
        fail(401, 'Invalid authentication code. Please try again.');
    }

    $_SESSION['pending_password_reset']['stage'] = 'awaiting_new_password';
    log_security_audit($pdo, $userId, $userId, 'forgot_password_2fa_verified', ['method' => $recoveryCode ? 'recovery' : 'totp']);

    send_json([
        'success'    => true,
        'message'    => 'Two-Factor Authentication verified. Please enter your new password.',
        'username'   => $user['username'],
        'csrf_token' => get_csrf_token()
    ]);
}

// -----------------------------------------------------------------------------
// 9. Action: Forgot Password - Step 3: Complete Reset (Set New Password)
// -----------------------------------------------------------------------------
if ($action === 'forgot_password_complete') {
    $pending = get_pending_password_reset();
    if (!$pending || empty($pending['user_id']) || ($pending['stage'] ?? '') !== 'awaiting_new_password') {
        clear_pending_password_reset();
        fail(401, 'Password reset session has expired or is unauthorized. Please start again.');
    }

    $userId = (int) $pending['user_id'];
    $newPasswordRaw = $data['new_password'] ?? null;
    $confirmPasswordRaw = $data['confirm_password'] ?? null;
    if (!is_string($newPasswordRaw) || !is_string($confirmPasswordRaw)) {
        fail(422, 'Password fields must be text values.');
    }
    $newPassword = $newPasswordRaw;
    $confirmPassword = $confirmPasswordRaw;

    if (strlen($newPassword) < 6) {
        fail(422, 'New password must be at least 6 characters long.');
    }
    if (strlen($newPassword) > 72) {
        fail(422, 'New password cannot exceed 72 characters.');
    }
    if ($newPassword !== $confirmPassword) {
        fail(422, 'Passwords do not match. Please re-enter your new password.');
    }

    $stmt = $pdo->prepare('SELECT user_id, full_name, username, email, role, status FROM users WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user || $user['status'] !== 'active') {
        clear_pending_password_reset();
        fail(403, 'Account is inactive or not found.');
    }

    // Update password hash ONLY and revoke existing sessions/remembered tokens
    $passHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $nowExpr = db_now_expr($pdo);
    $upStmt = $pdo->prepare("UPDATE users SET password_hash = ?, updated_at = {$nowExpr} WHERE user_id = ?");
    $upStmt->execute([$passHash, $userId]);
    revoke_user_sessions_and_tokens($pdo, $userId, 'revoked');

    log_security_audit($pdo, $userId, $userId, 'forgot_password_reset_success');
    clear_pending_password_reset();

    // Automatically establish authenticated session
    login_user($user);

    send_json([
        'success'    => true,
        'message'    => 'Password has been reset successfully. Welcome back, ' . htmlspecialchars($user['full_name']) . '!',
        'redirect'   => 'index.php',
        'user'       => [
            'user_id'   => (int) $user['user_id'],
            'full_name' => $user['full_name'],
            'username'  => $user['username'],
            'email'     => $user['email'],
            'role'      => strtolower($user['role']),
            'status'    => $user['status']
        ],
        'csrf_token' => get_csrf_token()
    ]);
}

// -----------------------------------------------------------------------------
// 10. Action: Cancel Password Reset
// -----------------------------------------------------------------------------
if ($action === 'cancel_reset') {
    clear_pending_password_reset();
    send_json([
        'success' => true,
        'message' => 'Password reset cancelled.'
    ]);
}

fail(400, 'Unknown authentication action.');
