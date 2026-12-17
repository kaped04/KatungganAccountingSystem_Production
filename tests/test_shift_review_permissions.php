<?php

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';

$roleIds = [];
$roleStatement = $pdo->query("SELECT id, name FROM app_roles WHERE name IN ('Admin', 'Manager')");
foreach ($roleStatement->fetchAll(PDO::FETCH_ASSOC) as $role) {
    $roleIds[$role['name']] = (int)$role['id'];
}
if (empty($roleIds['Admin']) || empty($roleIds['Manager'])) {
    throw new RuntimeException('Admin and Manager roles are required for this test.');
}

$originalSession = $_SESSION;
$pdo->beginTransaction();

try {
    $insertUser = $pdo->prepare(
        "INSERT INTO app_users (username, full_name, password_hash, role_id, status)
         VALUES (?, 'Shift Review Permission Test', ?, ?, 'Active')"
    );

    foreach (['Manager', 'Admin'] as $roleName) {
        $username = '__shift_review_' . strtolower($roleName) . '_' . bin2hex(random_bytes(5));
        $insertUser->execute([
            $username,
            password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT),
            $roleIds[$roleName],
        ]);
        $testUserId = (int)$pdo->lastInsertId();

        auth_clear_identity();
        $_SESSION['auth_user_id'] = $testUserId;
        $_SESSION['user_id'] = $testUserId;

        foreach (['check', 'return'] as $permission) {
            if (!auth_user_can($pdo, 'Daily Sales / Shift Summary', $permission)) {
                throw new RuntimeException("{$roleName} must have shift {$permission} access.");
            }
        }
    }

    $collectionsSource = file_get_contents(__DIR__ . '/../public/collections.php');
    $managerCashGuard = is_string($collectionsSource)
        && str_contains($collectionsSource, 'in_array($authUser[\'role\'], [\'Admin\', \'Manager\'], true)')
        && str_contains($collectionsSource, 'checked_by_is_manager')
        && str_contains($collectionsSource, 'strcasecmp(trim((string)$report[\'checked_by\']), trim((string)$authUser[\'name\'])) === 0')
        && str_contains($collectionsSource, "checker_role.name = \\'Manager\\'");
    if (!$managerCashGuard) {
        throw new RuntimeException('Manager cash receipt must require a different Manager to verify the shift.');
    }

    echo "[PASS] Manager and Admin can check and return shift reports.\n";
    echo "[PASS] Managers can confirm cash only when a different Manager checked the shift.\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION = $originalSession;
}
