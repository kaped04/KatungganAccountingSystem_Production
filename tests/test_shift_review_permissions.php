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

    echo "[PASS] Manager and Admin can check and return shift reports.\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION = $originalSession;
}
