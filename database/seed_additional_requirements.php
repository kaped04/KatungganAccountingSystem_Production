<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';

function seed_account(PDO $pdo, string $fullName, string $username, string $roleName, string $password): void
{
    $roleStmt = $pdo->prepare('SELECT id FROM app_roles WHERE name=? LIMIT 1');
    $roleStmt->execute([$roleName]);
    $roleId = $roleStmt->fetchColumn();
    if (!$roleId) {
        throw new RuntimeException("Required role '{$roleName}' does not exist.");
    }

    $check = $pdo->prepare('SELECT id FROM app_users WHERE username=? LIMIT 1');
    $check->execute([$username]);
    $existingId = $check->fetchColumn();
    $hash = password_hash($password, PASSWORD_DEFAULT);

    if ($existingId) {
        $update = $pdo->prepare("
            UPDATE app_users
            SET full_name=?, role_id=?, status='Active', password_hash=?, must_change_password=0,
                failed_login_attempts=0, locked_until=NULL
            WHERE id=?
        ");
        $update->execute([$fullName, (int)$roleId, $hash, (int)$existingId]);
        echo "[UPDATED] {$fullName} ({$username})\n";
        return;
    }

    $insert = $pdo->prepare("
        INSERT INTO app_users(full_name,username,password_hash,role_id,status,must_change_password,failed_login_attempts)
        VALUES(?,?,?,?, 'Active',0,0)
    ");
    $insert->execute([$fullName, $username, $hash, (int)$roleId]);
    echo "[CREATED] {$fullName} ({$username})\n";
}

try {
    $pdo->beginTransaction();

    seed_account($pdo, 'Anne', 'anne', 'Staff', auth_default_temporary_password());
    seed_account($pdo, 'Jaryl', 'jaryl', 'Staff', auth_default_temporary_password());
    seed_account($pdo, 'Kim', 'kim', 'Staff', auth_default_temporary_password());
    seed_account($pdo, 'Tin', 'tin', 'Manager', auth_default_temporary_password());

    $staffPerms = [
        'anne' => [
            'Collections & Revenue' => ['view','add','edit','export'],
            'Daily Sales / Shift Summary' => ['submit'],
        ],
        'jaryl' => [
            'Purchase & Payables' => ['view','add','edit','receive_delivery','record_payment','export'],
            'Inventory' => ['view','add','edit','stock_in','stock_out','receive_delivery','export'],
        ],
        'kim' => [
            'Collections & Revenue' => ['view','add','edit','export'],
            'Daily Sales / Shift Summary' => ['submit'],
            'Purchase & Payables' => ['view','add','edit','receive_delivery','record_payment','export'],
            'Expenses' => ['view','add','edit','export'],
            'Inventory' => ['view','add','edit','stock_in','stock_out','receive_delivery','export'],
        ],
    ];

    $insertUserPerm = $pdo->prepare("
        INSERT INTO app_user_permissions (user_id,module_name,permission_name)
        VALUES (?,?,?)
        ON DUPLICATE KEY UPDATE permission_name=VALUES(permission_name)
    ");
    foreach ($staffPerms as $username => $modules) {
        $userStmt = $pdo->prepare('SELECT id FROM app_users WHERE username=? LIMIT 1');
        $userStmt->execute([$username]);
        $userId = (int)$userStmt->fetchColumn();
        if (!$userId) continue;
        $pdo->prepare('DELETE FROM app_user_permissions WHERE user_id=?')->execute([$userId]);
        foreach ($modules as $module => $permissions) {
            foreach ($permissions as $permission) {
                $insertUserPerm->execute([$userId, $module, $permission]);
            }
        }
    }

    $managerRole = $pdo->prepare("SELECT id FROM app_roles WHERE name='Manager' LIMIT 1");
    $managerRole->execute();
    $managerId = (int)$managerRole->fetchColumn();
    if ($managerId) {
        $pdo->prepare('DELETE FROM app_role_permissions WHERE role_id=?')->execute([$managerId]);

        $copyPerm = $pdo->prepare("
            INSERT IGNORE INTO app_role_permissions(role_id,module_name,permission_name)
            SELECT ?, module_name, permission_name
            FROM app_role_permissions
            WHERE role_id=?
              AND module_name NOT IN ('User Accounts','Settings','Audit Log')
        ");
        $copyPerm->execute([$managerId, 1]);

        $grantReviewPermission = $pdo->prepare(
            "INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
             VALUES (?, 'Daily Sales / Shift Summary', ?)"
        );
        foreach (['check', 'return'] as $permission) {
            $grantReviewPermission->execute([$managerId, $permission]);
        }

        $pdo->prepare("
            INSERT IGNORE INTO app_role_permissions(role_id,module_name,permission_name)
            VALUES (?, 'User Accounts', 'reset_liza_password')
        ")->execute([$managerId]);

    }

    $pdo->commit();
    echo "Additional role and permission setup completed.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, '[ERROR] ' . $e->getMessage() . "\n");
    exit(1);
}
