<?php

declare(strict_types=1);

/**
 * Check whether a role has a specific permission
 * for a module in the accounting system.
 *
 * Example:
 * userCan($pdo, $roleId, 'Inventory', 'stock_in');
 */
function userCan(
    PDO $pdo,
    int $roleId,
    string $moduleName,
    string $permissionName
): bool {
    $user = auth_current_user($pdo);
    if ($roleId <= 0 || $user === null || (int)$user['role_id'] !== $roleId) {
        return false;
    }

    try {
        $overrideCheck = $pdo->prepare("
            SELECT 1
            FROM app_user_permissions
            WHERE user_id = :user_id
              AND module_name = :module_name
              AND permission_name = :permission_name
            LIMIT 1
        ");
        $overrideCheck->execute([
            'user_id' => (int)$user['id'],
            'module_name' => $moduleName,
            'permission_name' => $permissionName,
        ]);
        if ($overrideCheck->fetchColumn() !== false) {
            return true;
        }

        $overrideExists = $pdo->prepare("
            SELECT 1 FROM app_user_permissions WHERE user_id = :user_id LIMIT 1
        ");
        $overrideExists->execute(['user_id' => (int)$user['id']]);
        if ($overrideExists->fetchColumn() !== false) {
            return false;
        }
    } catch (Throwable) {
        // Preserve role permissions if the optional override table is unavailable.
    }

    $sql = "
        SELECT 1
        FROM app_role_permissions
        WHERE role_id = :role_id
          AND module_name = :module_name
          AND permission_name = :permission_name
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        'role_id' => $roleId,
        'module_name' => $moduleName,
        'permission_name' => $permissionName,
    ]);

    return $stmt->fetchColumn() !== false;
}

/**
 * Require a specific permission before continuing.
 * Call this before processing protected page actions.
 */
function requirePermission(
    PDO $pdo,
    int $roleId,
    string $moduleName,
    string $permissionName
): void {
    $user = auth_require_login($pdo);
    if (
        $roleId <= 0 ||
        (int)$user['role_id'] !== $roleId ||
        !userCan($pdo, (int)$user['role_id'], $moduleName, $permissionName)
    ) {
        http_response_code(403);

        exit(
            'Access denied. You do not have permission '
            . 'to perform this action.'
        );
    }
}

/** Require a permission using the role freshly loaded from the active account. */
function auth_require_permission(PDO $pdo, string $moduleName, string $permissionName): void
{
    $user = auth_require_login($pdo);
    requirePermission($pdo, (int)$user['role_id'], $moduleName, $permissionName);
}

/** Permission check for presentation only; every write must also be guarded server-side. */
function auth_user_can(PDO $pdo, string $moduleName, string $permissionName): bool
{
    $user = auth_current_user($pdo);
    return $user !== null && userCan($pdo, (int)$user['role_id'], $moduleName, $permissionName);
}
