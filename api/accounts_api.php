<?php
/**
 * CafeFlow - Account Management API
 *
 * Full account administration for authorized Baristas and Managers:
 * overview statistics, accounts directory, role assignment, status updates,
 * credential resets, and self-demotion / last-manager safety guards.
 */
require_once __DIR__ . '/../core/db.php';
require_once __DIR__ . '/../core/auth.php';

$pdo = db();
$currentUser = require_role('manager'); // Account Management restricted to Managers only
$currentRole = strtolower($currentUser['role']);
$currentUserId = (int) $currentUser['user_id'];

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// -----------------------------------------------------------------------------
// GET: List Accounts and Directory Overview Stats
// -----------------------------------------------------------------------------
if ($method === 'GET') {
    release_session_lock();
    $rows = $pdo->query("
        SELECT user_id, full_name, username, email, role, status, created_at, updated_at, last_login,
               two_factor_enabled, two_factor_confirmed_at, two_factor_reenroll_required
          FROM users
         ORDER BY 
           CASE status 
             WHEN 'pending' THEN 1 
             WHEN 'active' THEN 2 
             ELSE 3 
           END ASC,
           role ASC,
           created_at DESC
    ")->fetchAll();

    $total = count($rows);
    $baristas = 0;
    $managers = 0;
    $active = 0;
    $pending = 0;
    $inactive = 0;

    $items = [];
    foreach ($rows as $r) {
        $uRole = strtolower($r['role']);
        $uStatus = strtolower($r['status']);

        if ($uRole === 'barista') $baristas++;
        if ($uRole === 'manager') $managers++;

        if ($uStatus === 'active') $active++;
        elseif ($uStatus === 'pending') $pending++;
        elseif ($uStatus === 'inactive') $inactive++;

        $twoFactorStatus = 'disabled';
        if (!empty($r['two_factor_reenroll_required'])) {
            $twoFactorStatus = 're-enrollment';
        } elseif (!empty($r['two_factor_enabled'])) {
            $twoFactorStatus = 'enabled';
        }

        $items[] = [
            'user_id'                      => (int) $r['user_id'],
            'full_name'                    => $r['full_name'],
            'username'                     => $r['username'],
            'email'                        => $r['email'] ?? '',
            'role'                         => $uRole,
            'status'                       => $uStatus,
            'created_at'                   => $r['created_at'],
            'updated_at'                   => $r['updated_at'],
            'last_login'                   => $r['last_login'],
            'two_factor_enabled'           => (bool) $r['two_factor_enabled'],
            'two_factor_confirmed_at'      => $r['two_factor_confirmed_at'],
            'two_factor_reenroll_required' => (bool) $r['two_factor_reenroll_required'],
            'two_factor_status'            => $twoFactorStatus,
            'is_self'                      => ((int) $r['user_id'] === $currentUserId)
        ];
    }

    send_json([
        'success'  => true,
        'overview' => [
            'total'    => $total,
            'baristas' => $baristas,
            'managers' => $managers,
            'active'   => $active,
            'pending'  => $pending,
            'inactive' => $inactive
        ],
        'items'    => $items,
        'current_user' => [
            'user_id' => $currentUserId,
            'role'    => $currentRole
        ],
        'csrf_token' => get_csrf_token()
    ]);
}

// -----------------------------------------------------------------------------
// POST: Create, Update, Toggle Status, Reset Password
// -----------------------------------------------------------------------------
require_method('POST');

$isForm = !empty($_POST) || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/x-www-form-urlencoded');
$data = $isForm ? $_POST : read_json();

// Validate CSRF token for state changes
$csrfToken = $data['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (!is_string($csrfToken) || !validate_csrf_token($csrfToken)) {
    fail(403, 'CSRF security token invalid or missing. Please refresh and try again.');
}

$actionRaw = cf_str($data['action'] ?? null);
$action = $actionRaw !== null ? trim($actionRaw) : '';
if ($action === '') {
    fail(422, 'Account management action is required.');
}

// -----------------------------------------------------------------------------
// 1. Action: Create Account
// -----------------------------------------------------------------------------
if ($action === 'create') {
    $fullNameRaw = cf_str($data['full_name'] ?? null);
    $usernameRaw = cf_str($data['username'] ?? null);
    $emailRaw    = array_key_exists('email', $data) && $data['email'] !== null ? cf_str($data['email']) : '';
    $roleRaw     = array_key_exists('role', $data) ? cf_str($data['role']) : 'barista';
    $statusRaw   = array_key_exists('status', $data) ? cf_str($data['status']) : 'active';
    $passwordRaw = $data['password'] ?? null;

    if ($fullNameRaw === null) {
        fail(422, 'Full Name must be a string.');
    }
    $fullName = trim($fullNameRaw);
    $fullNameLen = mb_strlen($fullName, 'UTF-8');
    if ($fullNameLen < 2 || $fullNameLen > 100) {
        fail(422, 'Full Name is required (2-100 characters).');
    }
    if ($usernameRaw === null || !preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', trim($usernameRaw))) {
        fail(422, 'Username must be 3-50 characters (letters, digits, underscore, dot, hyphen).');
    }
    $username = trim($usernameRaw);

    if ($emailRaw === null) {
        fail(422, 'Invalid email value.');
    }
    $email = trim($emailRaw);
    if (mb_strlen($email, 'UTF-8') > 100) {
        fail(422, 'Email address cannot exceed 100 characters.');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail(422, 'Invalid email address format.');
    }

    if ($roleRaw === null || !in_array($role = strtolower(trim($roleRaw)), ['barista', 'manager'], true)) {
        fail(422, 'Invalid role. Choose Barista or Manager.');
    }
    if ($statusRaw === null || !in_array($status = strtolower(trim($statusRaw)), ['active', 'inactive', 'pending'], true)) {
        fail(422, 'Invalid account status. Choose Active, Inactive, or Pending.');
    }
    if (!is_string($passwordRaw) || strlen($passwordRaw) < 6) {
        fail(422, 'Password must be at least 6 characters long.');
    }
    if (strlen($passwordRaw) > 72) {
        fail(422, 'Password cannot exceed 72 characters.');
    }
    $password = $passwordRaw;
    if (array_key_exists('confirm_password', $data) && (!is_string($data['confirm_password']) || $data['confirm_password'] !== $password)) {
        fail(422, 'Passwords do not match.');
    }

    // Check duplicate username (case-insensitive)
    $chkUser = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(?)');
    $chkUser->execute([$username]);
    if ((int) $chkUser->fetchColumn() > 0) {
        fail(422, 'Username is already in use.');
    }

    // Check duplicate email (case-insensitive)
    if ($email !== '') {
        $chkEmail = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = LOWER(?)');
        $chkEmail->execute([$email]);
        if ((int) $chkEmail->fetchColumn() > 0) {
            fail(422, 'Email address is already registered to another account.');
        }
    }

    $passHash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $pdo->prepare('
        INSERT INTO users (full_name, username, email, password_hash, role, status)
        VALUES (?, ?, ?, ?, ?, ?)
    ');
    $stmt->execute([$fullName, $username, $email ?: null, $passHash, $role, $status]);
    $newUserId = db_last_insert_id($pdo, 'users', 'user_id');

    audit_log(
        'account',
        'user_create',
        "Created staff account @{$username} ({$role})",
        'user',
        (string)$newUserId,
        ['role' => $role, 'username' => $username, 'status' => $status],
        $pdo
    );

    send_json([
        'success' => true,
        'message' => "Account for '{$fullName}' ({$role}) created successfully."
    ]);
}

// -----------------------------------------------------------------------------
// 2. Action: Update Account Information
// -----------------------------------------------------------------------------
if ($action === 'update') {
    $targetId = as_int($data['user_id'] ?? null, 1, 2147483647);
    if ($targetId === null) {
        fail(422, 'Invalid user ID.');
    }

    $stmt = $pdo->prepare('SELECT user_id, full_name, username, email, role, status FROM users WHERE user_id = ?');
    $stmt->execute([$targetId]);
    $target = $stmt->fetch();
    if (!$target) {
        fail(404, 'User account not found.');
    }

    $fullNameRaw = array_key_exists('full_name', $data) ? cf_str($data['full_name']) : $target['full_name'];
    $emailRaw    = array_key_exists('email', $data)
        ? ($data['email'] === null ? '' : cf_str($data['email']))
        : ($target['email'] ?? '');
    $roleRaw     = array_key_exists('role', $data) ? cf_str($data['role']) : $target['role'];
    $statusRaw   = array_key_exists('status', $data) ? cf_str($data['status']) : $target['status'];

    if ($fullNameRaw === null) {
        fail(422, 'Full Name must be a string.');
    }
    $fullName = trim($fullNameRaw);
    $fullNameLen = mb_strlen($fullName, 'UTF-8');
    if ($fullNameLen < 2 || $fullNameLen > 100) {
        fail(422, 'Full Name is required (2-100 characters).');
    }
    if ($emailRaw === null) {
        fail(422, 'Invalid email value.');
    }
    $email = trim($emailRaw);
    if (mb_strlen($email, 'UTF-8') > 100) {
        fail(422, 'Email address cannot exceed 100 characters.');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail(422, 'Invalid email address format.');
    }
    if ($roleRaw === null || !in_array($newRole = strtolower(trim($roleRaw)), ['barista', 'manager'], true)) {
        fail(422, 'Invalid role. Choose Barista or Manager.');
    }
    if ($statusRaw === null || !in_array($newStatus = strtolower(trim($statusRaw)), ['active', 'inactive', 'pending'], true)) {
        fail(422, 'Invalid account status.');
    }

    // Security Rules for Managers:
    // "A Manager must not be able to:
    //  - Change their own role or grant themselves additional permissions.
    //  - Deactivate their own account or remove the last active Manager account."
    if ($currentRole === 'manager') {
        if ($targetId === $currentUserId && $newRole !== 'manager') {
            fail(403, 'Security Rule: Managers are not permitted to alter their own role.');
        }
        if ($targetId === $currentUserId && $newStatus !== 'active') {
            fail(403, 'Security Rule: You cannot deactivate or suspend your own Manager account.');
        }
    }

    // Validate password & email before transaction
    $newPasswordRaw = $data['password'] ?? '';
    if ($newPasswordRaw !== null && !is_string($newPasswordRaw)) {
        fail(422, 'Password must be a string.');
    }
    $newPassword = (string) ($newPasswordRaw ?? '');
    if ($newPassword !== '' && strlen($newPassword) < 6) {
        fail(422, 'Password must be at least 6 characters long.');
    }
    if (strlen($newPassword) > 72) {
        fail(422, 'Password cannot exceed 72 characters.');
    }
    if ($newPassword !== '' && array_key_exists('confirm_password', $data) && (!is_string($data['confirm_password']) || $data['confirm_password'] !== $newPassword)) {
        fail(422, 'Passwords do not match.');
    }

    $pdo->beginTransaction();
    try {
        // Lock target and verify last-active-manager invariant atomically
        $lockStmt = $pdo->prepare('SELECT user_id, role, status FROM users WHERE user_id = ? FOR UPDATE');
        $lockStmt->execute([$targetId]);
        $lockedTarget = $lockStmt->fetch();
        if (!$lockedTarget) {
            fail(404, 'User account not found.');
        }

        if ($lockedTarget['role'] === 'manager' && $lockedTarget['status'] === 'active' && ($newRole !== 'manager' || $newStatus !== 'active')) {
            $activeMgrRows = $pdo->query("SELECT user_id FROM users WHERE role = 'manager' AND status = 'active' FOR UPDATE")->fetchAll();
            if (count($activeMgrRows) <= 1) {
                fail(422, 'Security Rule: Cannot deactivate or change the role of the last active Manager account.');
            }
        }

        // Check duplicate email on other users (case-insensitive)
        if ($email !== '') {
            $chkEmail = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(email) = LOWER(?) AND user_id != ?');
            $chkEmail->execute([$email, $targetId]);
            if ((int) $chkEmail->fetchColumn() > 0) {
                fail(422, 'Email address is already in use by another account.');
            }
        }

        if ($newPassword !== '') {
            $passHash = password_hash($newPassword, PASSWORD_DEFAULT);
            $upStmt = $pdo->prepare('
                UPDATE users
                   SET full_name = ?, email = ?, role = ?, status = ?, password_hash = ?
                 WHERE user_id = ?
            ');
            $upStmt->execute([$fullName, $email ?: null, $newRole, $newStatus, $passHash, $targetId]);
        } else {
            $upStmt = $pdo->prepare('
                UPDATE users
                   SET full_name = ?, email = ?, role = ?, status = ?
                 WHERE user_id = ?
            ');
            $upStmt->execute([$fullName, $email ?: null, $newRole, $newStatus, $targetId]);
        }

        $securityChanged = ($newPassword !== '') || ($newRole !== $lockedTarget['role']) || ($newStatus !== 'active');
        if ($securityChanged) {
            revoke_user_sessions_and_tokens($pdo, $targetId, 'revoked');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if ($targetId === $currentUserId) {
        clear_auth_cache();
    }

    audit_log(
        'account',
        'user_update',
        "Updated staff account @{$target['username']} ({$newRole}, {$newStatus})",
        'user',
        (string)$targetId,
        ['role' => $newRole, 'status' => $newStatus, 'full_name' => $fullName],
        $pdo
    );

    send_json([
        'success' => true,
        'message' => "Account for '{$target['username']}' updated successfully."
    ]);
}

// -----------------------------------------------------------------------------
// 3. Action: Toggle Status (Activate / Deactivate / Approve)
// -----------------------------------------------------------------------------
if ($action === 'toggle_status') {
    $targetId = as_int($data['user_id'] ?? null, 1, 2147483647);
    $statusRaw = cf_str($data['status'] ?? null);
    $newStatus = $statusRaw !== null ? strtolower(trim($statusRaw)) : '';

    if ($targetId === null) {
        fail(422, 'Invalid user ID.');
    }
    if (!in_array($newStatus, ['active', 'inactive', 'pending'], true)) {
        fail(422, 'Invalid status.');
    }

    $stmt = $pdo->prepare('SELECT user_id, username, role, status FROM users WHERE user_id = ?');
    $stmt->execute([$targetId]);
    $target = $stmt->fetch();
    if (!$target) {
        fail(404, 'User account not found.');
    }

    // Manager self-deactivation guard
    if ($currentRole === 'manager' && $targetId === $currentUserId && $newStatus !== 'active') {
        fail(403, 'Security Rule: You cannot deactivate your own account.');
    }

    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare('SELECT user_id, username, role, status FROM users WHERE user_id = ? FOR UPDATE');
        $lockStmt->execute([$targetId]);
        $locked = $lockStmt->fetch();
        if (!$locked) {
            fail(404, 'User account not found.');
        }
        if ($locked['role'] === 'manager' && $locked['status'] === 'active' && $newStatus !== 'active') {
            $activeMgrRows = $pdo->query("SELECT user_id FROM users WHERE role = 'manager' AND status = 'active' FOR UPDATE")->fetchAll();
            if (count($activeMgrRows) <= 1) {
                fail(422, 'Security Rule: Cannot deactivate the last active Manager account.');
            }
        }

        $upStmt = $pdo->prepare('UPDATE users SET status = ? WHERE user_id = ?');
        $upStmt->execute([$newStatus, $targetId]);

        if ($newStatus !== 'active') {
            revoke_user_sessions_and_tokens($pdo, $targetId, 'revoked');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if ($targetId === $currentUserId) {
        clear_auth_cache();
    }

    audit_log(
        'account',
        'user_status_toggle',
        "Set account @{$target['username']} to {$newStatus}",
        'user',
        (string)$targetId,
        ['old_status' => $target['status'], 'new_status' => $newStatus, 'username' => $target['username']],
        $pdo
    );

    $statusLabel = ucfirst($newStatus);
    send_json([
        'success' => true,
        'message' => "Account '{$target['username']}' status set to {$statusLabel}."
    ]);
}

// -----------------------------------------------------------------------------
// 4. Action: Reset Password
// -----------------------------------------------------------------------------
if ($action === 'reset_password') {
    $targetId = as_int($data['user_id'] ?? null, 1, 2147483647);
    $newPasswordRaw = $data['new_password'] ?? null;
    $confirmPasswordRaw = $data['confirm_password'] ?? null;

    if ($targetId === null) {
        fail(422, 'Invalid user ID.');
    }
    if (!is_string($newPasswordRaw) || strlen($newPasswordRaw) < 6) {
        fail(422, 'New password must be at least 6 characters long.');
    }
    if (strlen($newPasswordRaw) > 72) {
        fail(422, 'New password cannot exceed 72 characters.');
    }
    if (!is_string($confirmPasswordRaw) || $newPasswordRaw !== $confirmPasswordRaw) {
        fail(422, 'Passwords do not match.');
    }
    $newPassword = $newPasswordRaw;

    $stmt = $pdo->prepare('SELECT user_id, username FROM users WHERE user_id = ?');
    $stmt->execute([$targetId]);
    $target = $stmt->fetch();
    if (!$target) {
        fail(404, 'User account not found.');
    }

    $passHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $pdo->beginTransaction();
    try {
        $upStmt = $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?');
        $upStmt->execute([$passHash, $targetId]);
        revoke_user_sessions_and_tokens($pdo, $targetId, 'revoked');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    audit_log(
        'account',
        'password_reset',
        "Reset password for staff account @{$target['username']}",
        'user',
        (string)$targetId,
        ['username' => $target['username']],
        $pdo
    );

    send_json([
        'success' => true,
        'message' => "Password for '{$target['username']}' has been reset successfully."
    ]);
}

// -----------------------------------------------------------------------------
// 5. Action: Delete Account (Manager Authorization Required)
// -----------------------------------------------------------------------------
if ($action === 'delete') {
    $targetId = as_int($data['user_id'] ?? null, 1, 2147483647);
    if ($targetId === null) {
        fail(422, 'Invalid user ID.');
    }

    $stmt = $pdo->prepare('SELECT user_id, username, role, status FROM users WHERE user_id = ?');
    $stmt->execute([$targetId]);
    $target = $stmt->fetch();
    if (!$target) {
        fail(404, 'User account not found.');
    }

    // Manager self-deletion guard
    if ($targetId === $currentUserId) {
        fail(403, 'Security Rule: You cannot delete your own Manager account.');
    }

    $pdo->beginTransaction();
    try {
        $lockStmt = $pdo->prepare('SELECT user_id, role, status FROM users WHERE user_id = ? FOR UPDATE');
        $lockStmt->execute([$targetId]);
        $locked = $lockStmt->fetch();
        if (!$locked) {
            fail(404, 'User account not found.');
        }
        if ($locked['role'] === 'manager' && $locked['status'] === 'active') {
            $activeMgrRows = $pdo->query("SELECT user_id FROM users WHERE role = 'manager' AND status = 'active' FOR UPDATE")->fetchAll();
            if (count($activeMgrRows) <= 1) {
                fail(422, 'Security Rule: Cannot delete the last active Manager account.');
            }
        }

        revoke_user_sessions_and_tokens($pdo, $targetId, 'revoked');
        $unlink = $pdo->prepare('UPDATE transactions SET cashier_user_id = NULL WHERE cashier_user_id = ?');
        $unlink->execute([$targetId]);

        $delStmt = $pdo->prepare('DELETE FROM users WHERE user_id = ?');
        $delStmt->execute([$targetId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    audit_log(
        'account',
        'user_delete',
        "Deleted staff account @{$target['username']} (#{$targetId})",
        'user',
        (string)$targetId,
        ['username' => $target['username'], 'role' => $target['role']],
        $pdo
    );

    send_json([
        'success' => true,
        'message' => "Account '{$target['username']}' deleted successfully."
    ]);
}

// -----------------------------------------------------------------------------
// 6. Action: Reset 2FA (Manager Authorization & Password Re-auth Required)
// -----------------------------------------------------------------------------
if ($action === 'reset_2fa') {
    $targetId = as_int($data['user_id'] ?? null, 1, 2147483647);
    if ($targetId === null) {
        fail(422, 'Invalid user ID.');
    }

    $managerPasswordRaw = $data['manager_password'] ?? ($data['password'] ?? null);
    if (!is_string($managerPasswordRaw) || $managerPasswordRaw === '' || strlen($managerPasswordRaw) > 256) {
        fail(422, 'Manager password confirmation is required to reset employee Two-Factor Authentication.');
    }
    $managerPassword = $managerPasswordRaw;

    $clientIp = get_client_ip();
    $mgrStmt = $pdo->prepare('SELECT username, password_hash FROM users WHERE user_id = ? LIMIT 1');
    $mgrStmt->execute([$currentUserId]);
    $mgrRow = $mgrStmt->fetch();
    $mgrUsername = (string) ($mgrRow['username'] ?? $currentUser['username'] ?? '');
    $mgrHash = (string) ($mgrRow['password_hash'] ?? '');

    if (is_login_rate_limited($clientIp, $mgrUsername, $pdo)) {
        fail(429, 'Too many failed password attempts. Please wait 15 minutes before trying again.');
    }

    if (!password_verify($managerPassword, $mgrHash)) {
        record_login_attempt($clientIp, $mgrUsername, false, $pdo);
        fail(401, 'Manager password verification failed. Please enter your correct password.');
    }
    record_login_attempt($clientIp, $mgrUsername, true, $pdo);

    $stmt = $pdo->prepare('SELECT user_id, username, full_name, role, status FROM users WHERE user_id = ? LIMIT 1');
    $stmt->execute([$targetId]);
    $target = $stmt->fetch();
    if (!$target) {
        fail(404, 'Employee account not found.');
    }

    // Reset 2FA credentials and flag for mandatory re-enrollment
    $pdo->beginTransaction();
    try {
        $up = $pdo->prepare('
            UPDATE users 
               SET two_factor_secret = NULL,
                   two_factor_enabled = 0,
                   two_factor_confirmed_at = NULL,
                   two_factor_recovery_codes = NULL,
                   two_factor_last_used_step = NULL,
                   two_factor_reenroll_required = 1
             WHERE user_id = ?
        ');
        $up->execute([$targetId]);

        // Clear any active failure counters & remembered device tokens
        $del = $pdo->prepare('DELETE FROM two_factor_attempts WHERE user_id = ?');
        $del->execute([$targetId]);

        revoke_user_sessions_and_tokens($pdo, $targetId, 'revoked');

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fail(500, 'Database error while resetting 2FA configuration.');
    }

    log_security_audit($pdo, $currentUserId, $targetId, 'admin_reset_2fa', [
        'target_username' => $target['username'],
        'target_role'     => $target['role']
    ]);

    send_json([
        'success' => true,
        'message' => "Two-Factor Authentication for '{$target['username']}' has been reset. The employee will be required to re-enroll upon their next sign-in."
    ]);
}

fail(400, 'Unknown account management action.');
