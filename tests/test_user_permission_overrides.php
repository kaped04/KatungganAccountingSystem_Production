<?php

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';

$adminRoleId = (int)$pdo->query("SELECT id FROM app_roles WHERE name = 'Admin' LIMIT 1")->fetchColumn();
$staffRoleId = (int)$pdo->query("SELECT id FROM app_roles WHERE name = 'Staff' LIMIT 1")->fetchColumn();
if ($adminRoleId < 1 || $staffRoleId < 1) {
    throw new RuntimeException('The Admin and Staff roles are required for this test.');
}

$originalSession = $_SESSION;
$pdo->beginTransaction();

try {
    $username = '__permission_test_admin_' . bin2hex(random_bytes(5));
    $insertUser = $pdo->prepare(
        "INSERT INTO app_users (username, full_name, password_hash, role_id, status)
         VALUES (?, 'Permission Test Admin', ?, ?, 'Active')"
    );
    $insertUser->execute([
        $username,
        password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
        $adminRoleId,
    ]);
    $testAdminId = (int)$pdo->lastInsertId();

    $insertOverride = $pdo->prepare(
        'INSERT INTO app_user_permissions (user_id, module_name, permission_name) VALUES (?, ?, ?)'
    );
    $insertOverride->execute([$testAdminId, 'Inventory', 'view']);

    auth_clear_identity();
    $_SESSION['auth_user_id'] = $testAdminId;
    $_SESSION['user_id'] = $testAdminId;

    if (!auth_user_can($pdo, 'Collections & Revenue', 'add')) {
        throw new RuntimeException('An individual override must not remove fixed Admin access.');
    }
    echo "[PASS] Admin retains permissions when individual overrides exist.\n";
    if (!auth_user_can($pdo, 'User Accounts', 'manage_users')) {
        throw new RuntimeException('Admin must retain user-account management access.');
    }
    if (auth_resolve_login_redirect($pdo, 'index.php') !== 'index.php') {
        throw new RuntimeException('Admin should keep the Dashboard as the default destination.');
    }
    echo "[PASS] Admin retains user-account management access.\n";

    $staffUsername = '__permission_test_staff_' . bin2hex(random_bytes(5));
    $insertUser->execute([
        $staffUsername,
        password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
        $staffRoleId,
    ]);
    $testStaffId = (int)$pdo->lastInsertId();
    $insertOverride->execute([$testStaffId, 'Collections & Revenue', 'view']);
    $insertOverride->execute([$testStaffId, 'Daily Sales / Shift Summary', 'submit']);

    auth_clear_identity();
    $_SESSION['auth_user_id'] = $testStaffId;
    $_SESSION['user_id'] = $testStaffId;

    if (auth_user_can($pdo, 'Dashboard', 'view')) {
        throw new RuntimeException('A user-specific allowlist must not grant unrelated role permissions.');
    }
    if (auth_user_can($pdo, 'Collections & Revenue', 'add')) {
        throw new RuntimeException('A user-specific allowlist must only grant its assigned permission.');
    }
    if (!auth_user_can($pdo, 'Daily Sales / Shift Summary', 'submit')) {
        throw new RuntimeException('A specifically granted shift-submit permission must be accepted.');
    }
    if (auth_default_landing_page($pdo) !== 'collections.php') {
        throw new RuntimeException('A user without Dashboard access must be sent to an allowed module.');
    }
    if (auth_resolve_login_redirect($pdo, 'index.php') !== 'collections.php') {
        throw new RuntimeException('The login redirect must resolve to the permitted module.');
    }
    if (auth_resolve_login_redirect($pdo, 'purchases.php') !== 'purchases.php') {
        throw new RuntimeException('Explicit next-page redirects must be preserved.');
    }
    echo "[PASS] Restricted users land on their first permitted module.\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION = $originalSession;
}
