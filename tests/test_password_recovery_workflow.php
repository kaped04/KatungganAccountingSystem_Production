<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';

$passed = 0;
$failed = 0;

function password_test_assert(bool $condition, string $description): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$description}\n";
    } else {
        $failed++;
        echo "[FAIL] {$description}\n";
    }
}

$loginSource = file_get_contents(__DIR__ . '/../public/login.php');
$settingsSource = file_get_contents(__DIR__ . '/../public/settings.php');
$authSource = file_get_contents(__DIR__ . '/../app/auth.php');
$changePasswordSource = file_get_contents(__DIR__ . '/../public/change_password.php');

password_test_assert(
    auth_default_temporary_password() === 'user123',
    'System default temporary password is designated'
);
password_test_assert(
    is_string($loginSource)
        && str_contains($loginSource, 'Forgot Password?')
        && str_contains($loginSource, 'Only an Administrator can reset user passwords.')
        && str_contains($loginSource, 'forgotPasswordModal'),
    'Login page contains the Administrator-contact recovery message'
);
password_test_assert(
    is_string($loginSource)
        && str_contains($loginSource, '$showForgotPassword = true;')
        && str_contains($loginSource, '$_SESSION[\'login_failed_attempts\']'),
    'Forgot Password option follows failed-login attempt tracking'
);
password_test_assert(
    is_string($settingsSource)
        && str_contains($settingsSource, "\$_POST['temporary_password']")
        && str_contains($settingsSource, "\$_POST['temporary_password_confirm']")
        && str_contains($settingsSource, 'must_change_password=1')
        && str_contains($settingsSource, "'password_set_by_admin' => true")
        && str_contains($settingsSource, 'id="resetTemporaryPassword"')
        && str_contains($settingsSource, 'id="resetTemporaryPasswordConfirm"')
        && !str_contains($settingsSource, 'reset_to_default')
        && !str_contains($settingsSource, 'reset_liza_password'),
    'Admin reset action accepts a chosen temporary password and requires a change at next login'
);
password_test_assert(
    is_string($settingsSource)
        && str_contains($settingsSource, 'change_personal_password')
        && str_contains($settingsSource, 'password_verify($curPass')
        && str_contains($settingsSource, 'password_hash($newPass'),
    'Authenticated personal password change remains available'
);
password_test_assert(
    is_string($changePasswordSource)
        && str_contains($changePasswordSource, 'auth_require_login')
        && str_contains($changePasswordSource, 'must_change_password'),
    'Forced temporary-password change remains authenticated'
);

$regularAccounts = $pdo->query(
    "SELECT u.username, u.must_change_password, u.password_hash, r.name AS role_name
     FROM app_users u
     JOIN app_roles r ON r.id = u.role_id
     WHERE u.username IN ('tin', 'anne', 'kim', 'jaryl')
     ORDER BY u.username"
)->fetchAll(PDO::FETCH_ASSOC);

$regularFlagsCleared = count($regularAccounts) === 4;
foreach ($regularAccounts as $account) {
    if ((int)$account['must_change_password'] !== 0) {
        $regularFlagsCleared = false;
    }
}
password_test_assert($regularFlagsCleared, 'Existing regular-user legacy forced-change flags are cleared');

foreach ($regularAccounts as $account) {
    if (in_array($account['username'], ['tin', 'kim', 'jaryl'], true)) {
        password_test_assert(
            password_verify(auth_default_temporary_password(), (string)$account['password_hash']),
            "{$account['username']} has the current default temporary password hash"
        );
    }
}

$adminGuard = is_string($settingsSource)
    && str_contains($settingsSource, '$canManageSettings = $isAdmin')
    && str_contains($settingsSource, "exit('Administrator access is required to reset user passwords.');")
    && str_contains($settingsSource, 'auth_require_permission($pdo, $requiredPermission[0], $requiredPermission[1]);');
password_test_assert($adminGuard, 'Administrative reset actions remain server-side guarded');

$columns = $pdo->query('SHOW COLUMNS FROM app_users')->fetchAll(PDO::FETCH_COLUMN);
password_test_assert(
    in_array('password_hash', $columns, true)
        && !in_array('password', $columns, true)
        && !in_array('plain_password', $columns, true),
    'Passwords are stored only as hashes'
);

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
