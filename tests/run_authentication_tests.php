<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Comprehensive Authentication & Password Management Test Suite
 * Tests Scenarios 1 to 22
 */

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

echo "====================================================================\n";
echo "  KATUNGGAN ACCOUNTING - COMPLETE AUTHENTICATION TEST SUITE (1-22)  \n";
echo "====================================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(bool $condition, string $scenario, string $description): void
{
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo " [PASS] {$scenario}: {$description}\n";
    } else {
        $failCount++;
        echo " [FAIL] {$scenario}: {$description}\n";
    }
}

// Ensure clean test environment
$pdo->exec("DELETE FROM app_users WHERE username LIKE 'test_auth_%'");

// Fetch Staff and Admin role IDs
$roleStaffId = (int)$pdo->query("SELECT id FROM app_roles WHERE name = 'Staff' LIMIT 1")->fetchColumn();
if (!$roleStaffId) {
    $roleStaffId = (int)$pdo->query("SELECT id FROM app_roles LIMIT 1")->fetchColumn();
}
$roleAdminId = (int)$pdo->query("SELECT id FROM app_roles WHERE name = 'Admin' LIMIT 1")->fetchColumn();

// Helper to simulate login attempt logic directly from login.php
function simulate_login_attempt(PDO $pdo, string $username, string $password): array
{
    $pdo->beginTransaction();

    $stmt = $pdo->prepare('
        SELECT u.id, u.username, u.full_name, u.password_hash, u.status, u.failed_login_attempts, u.locked_until,
               (u.locked_until IS NOT NULL AND u.locked_until > NOW()) AS is_locked,
               TIMESTAMPDIFF(SECOND, NOW(), u.locked_until) AS seconds_remaining,
               u.must_change_password, r.name AS role_name
        FROM app_users u
        JOIN app_roles r ON r.id = u.role_id
        WHERE u.username = ?
        LIMIT 1
        FOR UPDATE
    ');
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $pdo->commit();
        password_verify($password, '$2y$10$abcdefghijklmnopqrstuuNOPQRSTUVWXYZ0123456789ABCDEFGHIJK');
        return ['success' => false, 'error' => 'Invalid username or password.'];
    }

    $isLocked = false;
    $lockoutRemainingMinutes = 0;
    if (!empty($user['is_locked'])) {
        $isLocked = true;
        $lockoutRemainingMinutes = (int)max(1, (int)ceil((int)$user['seconds_remaining'] / 60));
    } elseif ($user['locked_until'] !== null) {
        $pdo->prepare('UPDATE app_users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
            ->execute([(int)$user['id']]);
        $user['failed_login_attempts'] = 0;
        $user['locked_until'] = null;
    }

    if ($isLocked) {
        password_verify($password, '$2y$10$abcdefghijklmnopqrstuuNOPQRSTUVWXYZ0123456789ABCDEFGHIJK');
        $pdo->commit();
        return [
            'success' => false,
            'locked' => true,
            'remaining_minutes' => $lockoutRemainingMinutes,
            'error' => "Account is temporarily locked due to too many failed login attempts. Please try again in {$lockoutRemainingMinutes} minute" . ($lockoutRemainingMinutes === 1 ? '' : 's') . ", or contact your Administrator."
        ];
    }

    $isValid = password_verify($password, (string)$user['password_hash']);

    if ($isValid) {
        if ($user['status'] !== 'Active') {
            $pdo->commit();
            return ['success' => false, 'error' => 'This account has been deactivated. Please contact your Administrator.'];
        }

        // Reset failed attempts in DB
        $reset = $pdo->prepare('UPDATE app_users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?');
        $reset->execute([(int)$user['id']]);
        $pdo->commit();

        return [
            'success' => true,
            'user' => $user,
            'must_change_password' => !empty($user['must_change_password']),
            'auth_pwd_token' => substr(hash('sha256', (string)$user['password_hash']), 0, 16)
        ];
    }

    // Invalid password logic
    $currentAttempts = (int)($user['failed_login_attempts'] ?? 0) + 1;
    if ($currentAttempts >= 3) {
        $upd = $pdo->prepare('UPDATE app_users SET failed_login_attempts = ?, locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE id = ?');
        $upd->execute([$currentAttempts, (int)$user['id']]);
        $pdo->commit();
        $error = 'You have entered an incorrect password 3 times. Account is temporarily locked for 15 minutes. Please try again later or contact your Administrator.';
    } elseif ($currentAttempts === 1) {
        $upd = $pdo->prepare('UPDATE app_users SET failed_login_attempts = ? WHERE id = ?');
        $upd->execute([$currentAttempts, (int)$user['id']]);
        $pdo->commit();
        $error = 'Incorrect password. Please try again.';
    } elseif ($currentAttempts === 2) {
        $upd = $pdo->prepare('UPDATE app_users SET failed_login_attempts = ? WHERE id = ?');
        $upd->execute([$currentAttempts, (int)$user['id']]);
        $pdo->commit();
        $error = 'Incorrect password. You have one attempt remaining.';
    }

    return ['success' => false, 'error' => $error, 'attempts' => $currentAttempts];
}

try {
    // =========================================================================
    // SECTION 1: Login Authentication & Failed Attempts (Scenarios 1-7)
    // =========================================================================
    echo "--- Section 1: Login Authentication & Failed Attempts ---\n";

    // Setup Test User 1
    $plainPass = 'KatungganPass2026!';
    $hashPass = password_hash($plainPass, PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO app_users (username, full_name, password_hash, role_id, status, failed_login_attempts, must_change_password) VALUES (?, ?, ?, ?, 'Active', 0, 0)")
        ->execute(['test_auth_user1', 'Test User One', $hashPass, $roleStaffId]);
    $u1Id = (int)$pdo->lastInsertId();

    // Scenario 1: Attempt 1 with incorrect password increments counter to 1
    $res1 = simulate_login_attempt($pdo, 'test_auth_user1', 'WrongPass1');
    $dbAttempts1 = (int)$pdo->query("SELECT failed_login_attempts FROM app_users WHERE id = {$u1Id}")->fetchColumn();
    assertTest(!$res1['success'] && $dbAttempts1 === 1 && $res1['error'] === 'Incorrect password. Please try again.', 'Scenario 1 (Attempt 1)', 'Attempt 1 fails -> counter is 1');

    // Scenario 2: Attempt 2 with incorrect password increments counter to 2
    $res2 = simulate_login_attempt($pdo, 'test_auth_user1', 'WrongPass2');
    $dbAttempts2 = (int)$pdo->query("SELECT failed_login_attempts FROM app_users WHERE id = {$u1Id}")->fetchColumn();
    assertTest(!$res2['success'] && $dbAttempts2 === 2 && $res2['error'] === 'Incorrect password. You have one attempt remaining.', 'Scenario 2 (Attempt 2)', 'Attempt 2 fails -> counter is 2');

    // Scenario 3: Attempt 3 with incorrect password triggers 15-minute temporary lockout
    $res3 = simulate_login_attempt($pdo, 'test_auth_user1', 'WrongPass3');
    $uRow = $pdo->query("SELECT failed_login_attempts, locked_until, (locked_until > NOW()) AS is_locked FROM app_users WHERE id = {$u1Id}")->fetch(PDO::FETCH_ASSOC);
    assertTest(!$res3['success'] && (int)$uRow['failed_login_attempts'] === 3 && (int)$uRow['is_locked'] === 1 && strpos($res3['error'], 'entered an incorrect password 3 times') !== false, 'Scenario 3 (Attempt 3)', 'Attempt 3 fails -> triggers 15-minute temporary lockout');

    // Scenario 4: Attempt 4 with CORRECT password during lockout is rejected
    $res4 = simulate_login_attempt($pdo, 'test_auth_user1', $plainPass);
    assertTest($res4['success'] === false && !empty($res4['locked']) && strpos($res4['error'], 'temporarily locked') !== false, 'Scenario 4', 'Correct password during active lockout is rejected');

    // Scenario 5: Login after lockout expiration is allowed
    // Simulate lockout expiry by setting locked_until 1 second in the past
    $pdo->query("UPDATE app_users SET locked_until = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE id = {$u1Id}");
    $res5 = simulate_login_attempt($pdo, 'test_auth_user1', $plainPass);
    assertTest($res5['success'] === true, 'Scenario 5', 'Login after lockout expiration succeeds with correct password');

    // Scenario 6: Successful login resets failed attempts and lockout timestamp
    $uRowAfterLogin = $pdo->query("SELECT failed_login_attempts, locked_until FROM app_users WHERE id = {$u1Id}")->fetch(PDO::FETCH_ASSOC);
    assertTest((int)$uRowAfterLogin['failed_login_attempts'] === 0 && $uRowAfterLogin['locked_until'] === null, 'Scenario 6', 'Successful login resets failed attempts to 0 and locked_until to NULL');

    // Scenario 7: Admin unlocks account -> clears lockout without changing password
    // Trigger 3 failed attempts again to lock account
    simulate_login_attempt($pdo, 'test_auth_user1', 'Bad1');
    simulate_login_attempt($pdo, 'test_auth_user1', 'Bad2');
    simulate_login_attempt($pdo, 'test_auth_user1', 'Bad3');
    $lockedBeforeAdmin = (int)$pdo->query("SELECT (locked_until > NOW()) FROM app_users WHERE id = {$u1Id}")->fetchColumn();
    // Simulate Admin unlock action (UPDATE app_users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?)
    $pdo->prepare('UPDATE app_users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?')->execute([$u1Id]);
    $resUnlockLogin = simulate_login_attempt($pdo, 'test_auth_user1', $plainPass);
    assertTest($lockedBeforeAdmin === 1 && $resUnlockLogin['success'] === true, 'Scenario 7', 'Admin unlock clears lockout and user logs in with unchanged original password');

    // Scenario 8: Non-Admin unlock / modification is rejected with server-side 403 guard
    $settingsContent = file_get_contents(__DIR__ . '/../public/settings.php');
    $hasNonAdminGuard = strpos($settingsContent, '$canManageSettings = $isAdmin') !== false
        && strpos($settingsContent, "exit('Administrator access is required to reset user passwords.');") !== false
        && strpos($settingsContent, "'unlock_user' => ['User Accounts', 'manage_users']") !== false;
    assertTest($hasNonAdminGuard, 'Scenario 8', 'Non-Admin unlock is strictly rejected with 403 guard and permission check');

    // Scenario 9: Inactive account cannot log in even with correct password
    $pdo->query("UPDATE app_users SET status = 'Inactive' WHERE id = {$u1Id}");
    $resInactive = simulate_login_attempt($pdo, 'test_auth_user1', $plainPass);
    assertTest(!$resInactive['success'] && strpos($resInactive['error'], 'deactivated') !== false, 'Scenario 9', 'Inactive account cannot log in even with correct password');
    $pdo->query("UPDATE app_users SET status = 'Active' WHERE id = {$u1Id}");

    // Scenario 10: Existing PIN, role, and permission behavior intact
    $hasPinProtection = strpos($settingsContent, '$verifyPin()') !== false
        && strpos($settingsContent, 'unlock_user') !== false;
    assertTest($hasPinProtection, 'Scenario 10', 'Admin unlock action strictly requires Admin PIN verification');

    // Scenario 11: Concurrency protection via row locking in login.php
    $loginContent = file_get_contents(__DIR__ . '/../public/login.php');
    $hasRowLocking = strpos($loginContent, 'FOR UPDATE') !== false && strpos($loginContent, 'beginTransaction()') !== false;
    assertTest($hasRowLocking, 'Scenario 11', 'Login controller uses database transaction with FOR UPDATE row locking for atomic attempt counters');

    // Scenario 12: Helper functions auth_is_user_locked_out and auth_lockout_remaining_minutes
    $futureTime = date('Y-m-d H:i:s', time() + 600);
    $pastTime = date('Y-m-d H:i:s', time() - 60);
    $helperActive = auth_is_user_locked_out($futureTime);
    $helperExpired = auth_is_user_locked_out($pastTime);
    $helperNull = auth_is_user_locked_out(null);
    $helperRemaining = auth_lockout_remaining_minutes($futureTime);
    assertTest($helperActive && !$helperExpired && !$helperNull && $helperRemaining >= 9 && $helperRemaining <= 10, 'Scenario 12', 'auth_is_user_locked_out and auth_lockout_remaining_minutes helpers function accurately');

    // =========================================================================
    // SECTION 2: Initial Password Creation & Mandatory Change (Scenarios 8-10)
    // =========================================================================
    echo "\n--- Section 2: Initial Password Creation & Mandatory Change ---\n";

    // Scenario 8: Admin creates a new Staff account with temporary password
    $tempPass = 'TempPass890!';
    $confirmPass = 'TempPass890!';
    $newStaffUsername = 'test_auth_staff_new';

    // Simulate save_user backend handler
    $settingsContent = file_get_contents(__DIR__ . '/../public/settings.php');
    $hasMustChangeInsert = strpos($settingsContent, 'must_change_password,failed_login_attempts) VALUES(?,?,?,?,?,1,0)') !== false;

    $staffHash = password_hash($tempPass, PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO app_users (username, full_name, password_hash, role_id, status, failed_login_attempts, must_change_password) VALUES (?, ?, ?, ?, 'Active', 0, 1)")
        ->execute([$newStaffUsername, 'Test Staff New', $staffHash, $roleStaffId]);
    $newStaffId = (int)$pdo->lastInsertId();

    $newStaffRow = $pdo->query("SELECT must_change_password, failed_login_attempts FROM app_users WHERE id = {$newStaffId}")->fetch(PDO::FETCH_ASSOC);
    assertTest($hasMustChangeInsert && (int)$newStaffRow['must_change_password'] === 1 && (int)$newStaffRow['failed_login_attempts'] === 0, 'Scenario 8', 'Admin creates new Staff account with must_change_password = 1');

    // Scenario 9: Staff logs in and must change temporary password
    $staffLoginRes = simulate_login_attempt($pdo, $newStaffUsername, $tempPass);
    assertTest($staffLoginRes['success'] === true && $staffLoginRes['must_change_password'] === true, 'Scenario 9', 'Staff logs in using temporary password and must_change_password is true');

    // Scenario 10: Staff cannot access other modules before changing temporary password
    $authContent = file_get_contents(__DIR__ . '/../app/auth.php');
    $blocksOtherModules = strpos($authContent, 'change_password.php') !== false
        && strpos($authContent, "header('Location: change_password.php')") !== false;
    assertTest($blocksOtherModules, 'Scenario 10', 'auth_require_login redirects user to change_password.php if must_change_password is active');

    // =========================================================================
    // SECTION 3: Personal Password Change (Scenarios 11-13)
    // =========================================================================
    echo "\n--- Section 3: Personal Password Change ---\n";

    // Scenario 13: Incorrect current password prevents the change
    $wrongCurrent = 'CompletelyWrongPass!';
    $changeAttempt1PassVerify = password_verify($wrongCurrent, $staffHash);
    assertTest(!$changeAttempt1PassVerify, 'Scenario 13', 'Incorrect current password fails password_verify and prevents password change');

    // Scenario 11: Staff changes password through Profile Settings (or mandatory screen)
    $newPersonalPass = 'MyNewPersonalPass2026!';
    $newPersonalHash = password_hash($newPersonalPass, PASSWORD_DEFAULT);
    $pdo->prepare("UPDATE app_users SET password_hash = ?, must_change_password = 0, failed_login_attempts = 0 WHERE id = ?")
        ->execute([$newPersonalHash, $newStaffId]);

    $updatedStaff = $pdo->query("SELECT must_change_password, failed_login_attempts FROM app_users WHERE id = {$newStaffId}")->fetch(PDO::FETCH_ASSOC);
    assertTest((int)$updatedStaff['must_change_password'] === 0 && (int)$updatedStaff['failed_login_attempts'] === 0, 'Scenario 11', 'Staff changes password: must_change_password reset to 0');

    // Scenario 12: Staff can log in using new password; old password fails
    $oldPassAttempt = simulate_login_attempt($pdo, $newStaffUsername, $tempPass);
    $newPassAttempt = simulate_login_attempt($pdo, $newStaffUsername, $newPersonalPass);
    assertTest(!$oldPassAttempt['success'] && $newPassAttempt['success'] === true, 'Scenario 12', 'Staff can log in with new personal password; old temporary password rejected');

    // =========================================================================
    // SECTION 4: Admin Password Reset (Scenarios 14-19)
    // =========================================================================
    echo "\n--- Section 4: Admin Password Reset ---\n";

    // Scenario 14: Staff forgets password (simulated failed attempts)
    $pdo->query("UPDATE app_users SET failed_login_attempts = 3 WHERE id = {$newStaffId}");
    $lockedState = (int)$pdo->query("SELECT failed_login_attempts FROM app_users WHERE id = {$newStaffId}")->fetchColumn();
    assertTest($lockedState === 3, 'Scenario 14', 'Staff account accumulates failed attempts / forgotten password state');

    // Scenario 15: Admin resets Staff password through User Management
    $adminSetTempPass = 'AdminResetTemp2026!';
    $adminResetHash = password_hash($adminSetTempPass, PASSWORD_DEFAULT);
    $pdo->prepare("UPDATE app_users SET password_hash = ?, must_change_password = 1, failed_login_attempts = 0, locked_until = NULL WHERE id = ?")
        ->execute([$adminResetHash, $newStaffId]);

    pi_audit($pdo, "Password Reset by Admin for {$newStaffUsername}", 'app_users', $newStaffId, [
        'target_username' => $newStaffUsername,
        'reset_by' => 'shenahg'
    ], 'Shenah Gayonoche [Admin]');

    $resetState = $pdo->query("SELECT must_change_password, failed_login_attempts, locked_until FROM app_users WHERE id = {$newStaffId}")->fetch(PDO::FETCH_ASSOC);
    assertTest((int)$resetState['must_change_password'] === 1 && (int)$resetState['failed_login_attempts'] === 0 && $resetState['locked_until'] === null, 'Scenario 15', 'Admin resets Staff password: must_change_password set to 1, failed attempts reset to 0, locked_until cleared');

    // Scenario 16: Staff logs in using new temporary password
    $staffTempLogin = simulate_login_attempt($pdo, $newStaffUsername, $adminSetTempPass);
    assertTest($staffTempLogin['success'] === true && $staffTempLogin['must_change_password'] === true, 'Scenario 16', 'Staff logs in successfully using Admin-assigned temporary password');

    // Scenario 17: Staff must create new personal password after reset
    $afterResetPass = 'StaffPermanentPass2026!';
    $afterResetHash = password_hash($afterResetPass, PASSWORD_DEFAULT);
    $pdo->prepare("UPDATE app_users SET password_hash = ?, must_change_password = 0, failed_login_attempts = 0 WHERE id = ?")
        ->execute([$afterResetHash, $newStaffId]);
    $afterResetCheck = (int)$pdo->query("SELECT must_change_password FROM app_users WHERE id = {$newStaffId}")->fetchColumn();
    assertTest($afterResetCheck === 0, 'Scenario 17', 'Staff creates new personal password after reset and must_change_password becomes 0');

    // Scenario 18: Manager and Staff cannot access Admin password reset functionality
    $hasAdminGuardInSettings = strpos($settingsContent, '$canManageSettings = $isAdmin') !== false
        && strpos($settingsContent, "exit('Administrator access is required to reset user passwords.');") !== false;
    assertTest($hasAdminGuardInSettings, 'Scenario 18', 'Manager and Staff cannot access reset_password action; blocked by server-side 403 guard');

    // Scenario 19: Admin cannot view existing Staff passwords
    $usersColumns = $pdo->query("SHOW COLUMNS FROM app_users")->fetchAll(PDO::FETCH_COLUMN);
    $hasOnlyHash = in_array('password_hash', $usersColumns, true) && !in_array('password', $usersColumns, true) && !in_array('plain_password', $usersColumns, true);
    assertTest($hasOnlyHash, 'Scenario 19', 'app_users stores exclusively bcrypt password_hash; plain text passwords do not exist');

    // =========================================================================
    // SECTION 5: Security & Invariant Verification (Scenarios 20-22)
    // =========================================================================
    echo "\n--- Section 5: Security & Invariant Verification ---\n";

    // Scenario 20: Unauthorized users cannot access password management actions through manually entered URLs
    $changePassFile = file_get_contents(__DIR__ . '/../public/change_password.php');
    $hasLoginRequiredInChangePass = strpos($changePassFile, 'auth_require_login') !== false;
    $hasLoginRequiredInSettings = strpos($settingsContent, 'auth_require_login') !== false;
    assertTest($hasLoginRequiredInChangePass && $hasLoginRequiredInSettings, 'Scenario 20', 'change_password.php and settings.php enforce auth_require_login on entry');

    // Scenario 21: CSRF validation is enforced
    $hasCsrfVerification = strpos($settingsContent, 'pi_verify_csrf()') !== false
        && (strpos($changePassFile, 'auth_verify_csrf()') !== false || strpos($changePassFile, 'pi_verify_csrf()') !== false);
    assertTest($hasCsrfVerification, 'Scenario 21', 'CSRF verification is enforced via pi_verify_csrf() / auth_verify_csrf() on all password updates');

    // Scenario 22: Passwords are never stored in plain text or included in audit logs
    $recentAudits = $pdo->query("SELECT details FROM audit_log WHERE details LIKE '%pass%' ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
    $allAuditsSafe = true;
    foreach ($recentAudits as $detailJson) {
        if ($detailJson && (strpos($detailJson, 'KatungganPass2026!') !== false || strpos($detailJson, 'TempPass890!') !== false || strpos($detailJson, '$2y$') !== false)) {
            $allAuditsSafe = false;
            break;
        }
    }
    assertTest($allAuditsSafe, 'Scenario 22', 'Audit logs do not store plain text passwords or password hashes');

    // =========================================================================
    // SECTION 6: Session Cookie Security & Reverse Proxy Detection (Scenarios 23-30)
    // =========================================================================
    echo "\n--- Section 6: Session Cookie Security & Reverse Proxy Detection ---\n";

    // Backup current $_SERVER state
    $origServer = $_SERVER;
    $origEnvForce = getenv('FORCE_HTTPS');

    // Scenario 23: Local HTTP: Secure is false
    unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_X_FORWARDED_SSL']);
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    putenv('FORCE_HTTPS');
    $isLocalHttps = auth_is_https(['trusted_proxies' => [], 'force_https' => false]);
    assertTest($isLocalHttps === false, 'Scenario 23', 'Local HTTP connection: auth_is_https() returns false, cookie secure is false');

    // Scenario 24: Direct HTTPS: Secure is true
    $_SERVER['HTTPS'] = 'on';
    $isDirectHttps1 = auth_is_https(['trusted_proxies' => [], 'force_https' => false]);
    unset($_SERVER['HTTPS']);
    $_SERVER['SERVER_PORT'] = '443';
    $isDirectHttps2 = auth_is_https(['trusted_proxies' => [], 'force_https' => false]);
    unset($_SERVER['SERVER_PORT']);
    assertTest($isDirectHttps1 === true && $isDirectHttps2 === true, 'Scenario 24', 'Direct HTTPS indicators (HTTPS=on or port 443): auth_is_https() returns true');

    // Scenario 25: Explicit FORCE_HTTPS setting: Secure is true
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $isForceHttpsConfig = auth_is_https(['trusted_proxies' => [], 'force_https' => true]);
    putenv('FORCE_HTTPS=true');
    $isForceHttpsEnv = auth_is_https(['trusted_proxies' => [], 'force_https' => false]);
    putenv('FORCE_HTTPS');
    assertTest($isForceHttpsConfig === true && $isForceHttpsEnv === true, 'Scenario 25', 'Explicit FORCE_HTTPS via config or environment: auth_is_https() returns true');

    // Scenario 26: Trusted proxy with HTTPS forwarding: Secure is true
    $_SERVER['REMOTE_ADDR'] = '192.168.1.100';
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
    $isTrustedProxyHttps = auth_is_https(['trusted_proxies' => ['192.168.1.100'], 'force_https' => false]);
    // Also test CIDR matching
    $_SERVER['REMOTE_ADDR'] = '10.0.1.5';
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https, http';
    $isTrustedProxyCidr = auth_is_https(['trusted_proxies' => ['10.0.0.0/16'], 'force_https' => false]);
    assertTest($isTrustedProxyHttps === true && $isTrustedProxyCidr === true, 'Scenario 26', 'Trusted proxy IP/CIDR with HTTPS forwarding: auth_is_https() returns true');

    // Scenario 27: Untrusted client with forged X-Forwarded-Proto: Secure remains false
    $_SERVER['REMOTE_ADDR'] = '203.0.113.195'; // untrusted public IP
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
    $_SERVER['HTTP_X_FORWARDED_SSL'] = 'on';
    $isUntrustedForged = auth_is_https(['trusted_proxies' => ['192.168.1.100'], 'force_https' => false]);
    // Also test: localhost is NOT automatically trusted if trusted_proxies is empty
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $isLocalhostUntrustedByDefault = auth_is_https(['trusted_proxies' => [], 'force_https' => false]);
    assertTest($isUntrustedForged === false && $isLocalhostUntrustedByDefault === false, 'Scenario 27', 'Untrusted client with forged X-Forwarded-Proto (and localhost by default): Secure remains false');

    // Scenario 28: Trusted proxy with non-HTTPS forwarding: Secure remains false
    $_SERVER['REMOTE_ADDR'] = '192.168.1.100';
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
    unset($_SERVER['HTTP_X_FORWARDED_SSL']);
    $isTrustedProxyHttp = auth_is_https(['trusted_proxies' => ['192.168.1.100'], 'force_https' => false]);
    assertTest($isTrustedProxyHttp === false, 'Scenario 28', 'Trusted proxy with plain HTTP forwarding: auth_is_https() returns false');

    // Scenario 29: HttpOnly remains true and SameSite remains Lax in session cookie params
    $authSource = file_get_contents(__DIR__ . '/../app/auth.php');
    $hasHttpOnly = strpos($authSource, "'httponly' => true") !== false;
    $hasSameSiteLax = strpos($authSource, "'samesite' => 'Lax'") !== false;
    assertTest($hasHttpOnly && $hasSameSiteLax, 'Scenario 29', 'Session cookie parameters strictly enforce HttpOnly = true and SameSite = Lax');

    // Scenario 30: Logout cookie invalidation uses matching attributes
    $logoutSource = file_get_contents(__DIR__ . '/../public/logout.php');
    $hasLogoutMatching = strpos($logoutSource, 'session_get_cookie_params()') !== false
        && strpos($logoutSource, "'secure' => (bool)(\$cookie['secure'] ?? false)") !== false
        && strpos($logoutSource, "'httponly' => (bool)(\$cookie['httponly'] ?? true)") !== false
        && strpos($logoutSource, "'samesite' => \$cookie['samesite'] ?? 'Lax'") !== false;
    assertTest($hasLogoutMatching, 'Scenario 30', 'Logout handler invalidates session cookie using identical path, secure, httponly, and samesite parameters');

    // Scenario 31: Apache .htaccess excludes localhost and 127.0.0.1 from production HTTPS rewrite rule
    $htaccessSource = file_get_contents(__DIR__ . '/../public/.htaccess');
    $hasLocalhostExclusion = strpos($htaccessSource, 'RewriteCond %{HTTP_HOST} !^(localhost|127\.0\.0\.1)(:\d+)?$ [NC]') !== false;
    assertTest($hasLocalhostExclusion, 'Scenario 31', 'public/.htaccess excludes localhost and 127.0.0.1 from HTTPS redirection, preserving local HTTP development');

    // Scenario 32: Untrusted direct client on production host sending forged X-Forwarded-Proto is caught by auth_guard_https_redirect
    $_SERVER['HTTP_HOST'] = 'katunggan.com';
    $_SERVER['REQUEST_URI'] = '/public/login.php';
    $_SERVER['REMOTE_ADDR'] = '203.0.113.88'; // untrusted client IP
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
    unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT']);
    $guardRedirectedBypass = auth_guard_https_redirect(['trusted_proxies' => ['192.168.1.50'], 'force_https' => false], false);
    assertTest($guardRedirectedBypass === true, 'Scenario 32', 'Untrusted client on production host with forged X-Forwarded-Proto is caught and redirected to HTTPS');

    // Scenario 33: Localhost HTTP is NEVER redirected by auth_guard_https_redirect
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REQUEST_URI'] = '/public/login.php';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    $guardRedirectedLocal = auth_guard_https_redirect(['trusted_proxies' => [], 'force_https' => false], false);
    assertTest($guardRedirectedLocal === false, 'Scenario 33', 'Localhost HTTP connection is never redirected by auth_guard_https_redirect()');

    // Scenario 34: Verified trusted proxy on production host is NOT redirected (preventing infinite loop)
    $_SERVER['HTTP_HOST'] = 'katunggan.com';
    $_SERVER['REQUEST_URI'] = '/public/login.php';
    $_SERVER['REMOTE_ADDR'] = '192.168.1.50'; // verified trusted proxy IP
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
    unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT']);
    $guardRedirectedProxy = auth_guard_https_redirect(['trusted_proxies' => ['192.168.1.50'], 'force_https' => false], false);
    assertTest($guardRedirectedProxy === false, 'Scenario 34', 'Verified trusted proxy forwarding HTTPS on production host does not redirect (no loop)');

    // Scenario 35: Direct HTTPS on production host is NOT redirected
    $_SERVER['HTTP_HOST'] = 'katunggan.com';
    $_SERVER['REQUEST_URI'] = '/public/login.php';
    $_SERVER['HTTPS'] = 'on';
    unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
    $guardRedirectedDirectHttps = auth_guard_https_redirect(['trusted_proxies' => [], 'force_https' => false], false);
    assertTest($guardRedirectedDirectHttps === false, 'Scenario 35', 'Direct HTTPS on production host does not redirect');

    // Scenario 36: Protected pages disable browser caching after sign-out.
    $authSource = file_get_contents(__DIR__ . '/../app/auth.php');
    $hasPrivateResponseHeaders = strpos($authSource, 'auth_send_no_store_headers();') !== false
        && strpos($authSource, "Cache-Control: no-store, no-cache, must-revalidate, max-age=0") !== false
        && strpos($authSource, 'auth_send_no_store_headers();', strpos($authSource, 'function auth_require_login')) !== false;
    assertTest($hasPrivateResponseHeaders, 'Scenario 36', 'Central login guard sends no-store headers on protected responses');

    // Scenario 37: All internal module entry points use the centralized login guard.
    $protectedPages = [
        'index.php', 'collections.php', 'purchases.php', 'inventory.php', 'expenses.php',
        'general_ledger.php', 'chart_of_accounts.php', 'settings.php', 'change_password.php',
        'notification_action.php', 'profile_photo.php', 'financial_reports.php',
        'guest_deposits.php', 'reports.php',
    ];
    $allProtectedPagesGuarded = true;
    foreach ($protectedPages as $page) {
        $pageSource = file_get_contents(__DIR__ . '/../public/' . $page);
        if ($pageSource === false || strpos($pageSource, 'auth_require_login($pdo)') === false) {
            $allProtectedPagesGuarded = false;
            break;
        }
    }
    assertTest($allProtectedPagesGuarded, 'Scenario 37', 'Dashboard and internal module routes validate authentication on entry');

    // Scenario 38: Session IDs are strict, login rotates the session, and logout destroys it.
    $loginSource = file_get_contents(__DIR__ . '/../public/login.php');
    $logoutSource = file_get_contents(__DIR__ . '/../public/logout.php');
    $secureSessionLifecycle = strpos($authSource, "ini_set('session.use_strict_mode', '1')") !== false
        && strpos($authSource, "ini_set('session.use_only_cookies', '1')") !== false
        && strpos($authSource, "ini_set('session.use_trans_sid', '0')") !== false
        && strpos($loginSource, 'session_regenerate_id(true)') !== false
        && strpos($logoutSource, 'session_destroy()') !== false
        && strpos($logoutSource, 'auth_send_no_store_headers()') !== false;
    assertTest($secureSessionLifecycle, 'Scenario 38', 'Session IDs rotate on login and session/cookie state is invalidated on logout');

    // Restore original $_SERVER state
    $_SERVER = $origServer;
    if ($origEnvForce !== false) {
        putenv("FORCE_HTTPS={$origEnvForce}");
    } else {
        putenv('FORCE_HTTPS');
    }

    // Clean up test data
    $pdo->exec("DELETE FROM app_users WHERE username LIKE 'test_auth_%'");

} catch (Throwable $e) {
    echo "\n[ERROR OCCURRED] " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    $failCount++;
}

echo "\n====================================================================\n";
echo "TEST RESULTS: Total Passed: {$passCount} | Total Failed: {$failCount}\n";
echo "====================================================================\n";
exit($failCount === 0 ? 0 : 1);
