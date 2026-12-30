<?php

declare(strict_types=1);

/**
 * The IT role is authoritative only when the account is explicitly designated
 * in the protected-account registry; a role name alone is not sufficient.
 */
function auth_is_it_super_admin(PDO $pdo, ?array $user = null): bool
{
    $user ??= auth_current_user($pdo);
    return $user !== null && auth_user_is_designated_it_super_admin($pdo, $user);
}

/**
 * Resolve an account's role grants or explicit per-user allowlist.
 * An empty custom allowlist is distinct from inheriting role grants.
 */
function auth_effective_permissions(PDO $pdo, array $user): array
{
    $userId = (int)($user['id'] ?? $user['user_id'] ?? 0);
    $roleId = (int)($user['role_id'] ?? 0);
    if ($userId <= 0 || $roleId <= 0) {
        return [];
    }

    $modeQuery = $pdo->prepare('SELECT mode FROM app_user_permission_modes WHERE user_id = ? LIMIT 1');
    $modeQuery->execute([$userId]);
    $mode = $modeQuery->fetchColumn();
    if ($mode === false) {
        $legacyOverride = $pdo->prepare('SELECT 1 FROM app_user_permissions WHERE user_id = ? LIMIT 1');
        $legacyOverride->execute([$userId]);
        $mode = $legacyOverride->fetchColumn() === false ? 'inherit' : 'custom';
    }

    if ($mode === 'custom') {
        $query = $pdo->prepare('SELECT module_name, permission_name FROM app_user_permissions WHERE user_id = ?');
        $query->execute([$userId]);
    } else {
        $query = $pdo->prepare('SELECT module_name, permission_name FROM app_role_permissions WHERE role_id = ?');
        $query->execute([$roleId]);
    }

    $permissions = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $grant) {
        $permissions[(string)$grant['module_name']][(string)$grant['permission_name']] = true;
    }

    $roleName = (string)($user['role'] ?? $user['role_name'] ?? '');
    $isDesignatedSuperAdmin = auth_user_is_designated_it_super_admin($pdo, $user);
    if (strcasecmp($roleName, 'Manager') === 0) {
        unset($permissions['User Accounts']['delete'], $permissions['User Accounts']['deactivate']);
    }

    if (!$isDesignatedSuperAdmin) {
        foreach ($permissions as &$modulePermissions) {
            unset($modulePermissions['manage_mappings']);
        }
        unset($modulePermissions);
        foreach ([
            'IT Maintenance & Recovery Center',
            'System Diagnostics',
        ] as $technicalModule) {
            unset($permissions[$technicalModule]);
        }
        foreach ([
            'manage_maintenance',
            'manage_security_pin_recovery',
            'manage_backup_retention',
            'manage_backup_storage',
            'view_system_diagnostics',
            'view_error_logs',
        ] as $technicalPermission) {
            foreach ($permissions as &$modulePermissions) {
                unset($modulePermissions[$technicalPermission]);
            }
            unset($modulePermissions);
        }
    }

    return $permissions;
}

/** Apply role boundaries after resolving role grants and personal overrides.
 * The SQL scope always uses the daily_sales_reports alias r.
 */
function auth_shift_access(PDO $pdo, array $user): array
{
    $permissions = auth_effective_permissions($pdo, $user);
    $grants = $permissions['Daily Sales / Shift Summary'] ?? [];
    $id = (int)($user['id'] ?? 0);
    $role = (string)($user['role'] ?? $user['role_name'] ?? '');
    $view = $id > 0 && !empty($grants['view']);
    $prepare = $view && !empty($grants['add']);
    $manager = $view && auth_user_is_manager(['role' => $role]);
    $admin = $view && strcasecmp($role, 'Admin') === 0;
    $check = $manager && !empty($grants['check']);
    $canVerify = ($manager || $admin) && !empty($grants['check'])
        && !empty($permissions['General Ledger']['post']);
    $adminScope = "(r.created_by_user_id = $id AND r.status IN ('Open','Returned','Returned for Correction','Submitted','Submitted for Review'))
        OR (r.status IN ('Checked','Cash Received') AND EXISTS (
            SELECT 1
            FROM app_users report_owner
            JOIN app_roles report_owner_role ON report_owner_role.id=report_owner.role_id
            JOIN app_users report_verifier ON report_verifier.id=r.verified_by_user_id
            JOIN app_roles report_verifier_role ON report_verifier_role.id=report_verifier.role_id
            WHERE report_owner.id=r.created_by_user_id
              AND (report_verifier_role.name='Manager'
                OR (report_owner_role.name='Admin' AND report_verifier.id=report_owner.id))
        ))";
    $scope = match (true) {
        !$view => '0=1',
        $manager => "r.status IN ('Submitted','Submitted for Review','Checked','Cash Received') OR (r.status IN ('Open','Returned','Returned for Correction') AND r.created_by_user_id = $id)",
        $admin => $adminScope,
        $prepare => "r.created_by_user_id = $id OR r.status IN ('Checked','Cash Received')",
        default => "r.status IN ('Checked','Cash Received')",
    };
    return [
        'view' => $view,
        'prepare' => $prepare,
        'submit' => $prepare && !empty($grants['submit']),
        'check' => $canVerify,
        'self_check' => $canVerify,
        'return' => $manager && !empty($grants['return']),
        'cash' => $check,
        'history' => $view && strcasecmp($role, 'Admin') === 0,
        'scope' => $scope,
        'statuses' => !$view ? [] : ($manager ? ['Open','Submitted','Returned','Checked']
            : ($prepare ? ['Open','Submitted','Returned','Checked'] : ['Checked'])),
    ];
}

function shift_display_status(string $status): string
{
    return match ($status) {
        'Returned for Correction' => 'Returned',
        'Submitted for Review' => 'Submitted',
        'Cash Received' => 'Checked',
        default => $status,
    };
}

function auth_user_has_permission(PDO $pdo, array $user, string $moduleName, string $permissionName): bool
{
    $permissions = auth_effective_permissions($pdo, $user);
    return !empty($permissions[$moduleName][$permissionName]);
}

/**
 * Compatibility wrapper for existing callers that check the current account's role ID.
 */
function userCan(
    PDO $pdo,
    int $roleId,
    string $moduleName,
    string $permissionName
): bool {
    $user = auth_current_user($pdo);
    return $roleId > 0
        && $user !== null
        && (int)$user['role_id'] === $roleId
        && auth_user_has_permission($pdo, $user, $moduleName, $permissionName);
}

/**
 * Send an HTTP 403 Access Denied response appropriate for AJAX, POST, or browser GET requests.
 * Browser GET requests display an Access Denied notice and redirect to the user's authorized page.
 */
function auth_deny_access(
    PDO $pdo,
    string $message = 'Access denied. You do not have permission to perform this action.',
    ?bool $forceJson = null
): void {
    http_response_code(403);
    $isJson = $forceJson ?? auth_request_expects_json();

    if ($isJson) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
        }
        echo json_encode(['success' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $isPartial = ($_GET['register_partial'] ?? '') === '1' || ($_GET['revenue_charts_partial'] ?? '') === '1';
    if ($method !== 'GET' || $isPartial) {
        exit($message);
    }

    $landingPage = auth_default_landing_page($pdo) ?? 'login.php';
    $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $safeLanding = htmlspecialchars($landingPage, ENT_QUOTES, 'UTF-8');
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=UTF-8');
        header('Refresh: 3; url=' . $landingPage);
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta http-equiv="refresh" content="3;url=' . $safeLanding . '">'
        . '<title>' . app_page_title($pdo, 'Access Denied') . '</title>'
        . '<style>'
        . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;'
        . 'background:#f8fafc;color:#1e293b;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;}'
        . '.card{max-width:460px;width:100%;background:#fff;border:1px solid #e2e8f0;border-radius:12px;'
        . 'padding:36px 32px;text-align:center;box-shadow:0 10px 25px -5px rgba(8,48,107,.08);}'
        . '.icon{width:52px;height:52px;border-radius:50%;background:#fef2f2;color:#dc2626;'
        . 'display:inline-flex;align-items:center;justify-content:center;margin-bottom:16px;font-size:24px;font-weight:700;}'
        . 'h1{margin:0 0 10px;color:#08306B;font-size:22px;}'
        . 'p{margin:0 0 22px;color:#475569;font-size:14px;line-height:1.55;}'
        . 'a{display:inline-block;background:#08306B;color:#fff;text-decoration:none;font-weight:600;'
        . 'font-size:14px;padding:10px 20px;border-radius:8px;}'
        . '.note{margin:16px 0 0;font-size:12px;color:#64748b;}'
        . '</style></head><body><main class="card">'
        . '<div class="icon" aria-hidden="true">!</div>'
        . '<h1>Access Denied</h1>'
        . '<p>' . $safeMessage . '</p>'
        . '<a href="' . $safeLanding . '">Return to My Page</a>'
        . '<p class="note">Redirecting automatically in 3 seconds...</p>'
        . '</main><script>setTimeout(function(){window.location.replace(' . json_encode($landingPage) . ');},3000);</script>'
        . '</body></html>';
    exit;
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
        auth_deny_access(
            $pdo,
            'Access denied. You do not have permission to perform this action.'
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

/** Choose a safe default page that the signed-in user can access. */
function auth_default_landing_page(PDO $pdo): ?string
{
    if (function_exists('app_general_setting') && function_exists('app_landing_destinations')) {
        $configured = app_general_setting($pdo, 'default_landing_page');
        $registered = app_landing_destinations();
        if ($configured !== '' && isset($registered[$configured])) {
            [$module, $permission] = $registered[$configured];
            if (auth_user_can($pdo, $module, $permission)) return $configured;
        }
    }

    $destinations = [
        ['Dashboard', 'view', 'index.php'],
        ['Collections & Revenue', 'view', 'collections.php'],
        ['Purchase & Payables', 'view', 'purchases.php'],
        ['Inventory', 'view', 'inventory.php'],
        ['Expenses', 'view', 'expenses.php'],
        ['General Ledger', 'view', 'general_ledger.php'],
        ['Chart of Accounts', 'view', 'general_ledger.php?tab=chart-of-accounts'],
        ['Financial Reports', 'view', 'general_ledger.php?tab=financial-reports'],
        ['User Accounts', 'view', 'settings.php'],
        ['Settings', 'view', 'settings.php'],
    ];

    foreach ($destinations as [$module, $permission, $path]) {
        if (auth_user_can($pdo, $module, $permission)) {
            return $path;
        }
    }

    return null;
}

function auth_resolve_login_redirect(PDO $pdo, string $target): string
{
    $targetPage = basename((string)(parse_url($target, PHP_URL_PATH) ?: ''));
    if ($targetPage !== 'index.php') {
        return $target;
    }

    return auth_default_landing_page($pdo) ?? $target;
}
