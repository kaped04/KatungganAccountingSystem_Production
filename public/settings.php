<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/backup.php';
require_once __DIR__ . '/../app/user_security_pins.php';

$authUser = auth_require_login($pdo);
$currentUser = pi_current_user();
$isBusinessAdmin = auth_is_designated_business_admin($pdo, $authUser);
$isAdmin = strcasecmp((string)($authUser['role'] ?? ''), 'Admin') === 0;
$isItSuperAdmin = auth_is_it_super_admin($pdo, $authUser);
$isManager = auth_user_is_manager($authUser);
$isPrivilegedRoleName = static fn(string $name): bool => in_array(strtolower(trim($name)), ['admin', 'manager', 'accounting', 'it super admin'], true);
$roleHasProtectedAccount = static function (PDO $connection, int $roleId): bool {
    $check = $connection->prepare('SELECT 1 FROM app_users u JOIN app_protected_accounts p ON p.user_id=u.id WHERE u.role_id=? LIMIT 1');
    $check->execute([$roleId]);
    return (bool)$check->fetchColumn();
};
$canViewUserAccounts = auth_user_can($pdo, 'User Accounts', 'view');
$canManageUserAccounts = auth_user_can($pdo, 'User Accounts', 'manage_users');
$canManagePermissions = auth_user_can($pdo, 'User Accounts', 'manage_permissions');
$canManageSettings = auth_user_can($pdo, 'Settings', 'view')
    || $canViewUserAccounts
    || $canManagePermissions;
$generalSettingsRoleAllowed = in_array(strtolower(trim((string)($authUser['role'] ?? ''))), ['admin', 'manager', 'super admin'], true)
    || $isItSuperAdmin;
$canEditGeneralSettings = $generalSettingsRoleAllowed && auth_user_can($pdo, 'Settings', 'edit');
$canAccessBackups = backup_user_can_access($pdo, $authUser);

if (isset($_GET['download_backup_id'])) {
    if (!$canAccessBackups) {
        http_response_code(403);
        exit('Access denied. You do not have permission to access backups.');
    }
    $token = (string)($_GET['csrf'] ?? '');
    if (!hash_equals(pi_csrf_token(), $token)) {
        http_response_code(403);
        exit('Security check failed. Please reload the page.');
    }
    $backupId = filter_var($_GET['download_backup_id'], FILTER_VALIDATE_INT);
    if ($backupId) {
        $stmt = $pdo->prepare("SELECT * FROM database_backups WHERE id = ? LIMIT 1");
        $stmt->execute([$backupId]);
        $backup = $stmt->fetch(PDO::FETCH_ASSOC);
        if (
            $backup
            && $backup['status'] === 'Successful'
            && (string)($backup['database_name'] ?? '') === 'katunggan_accounting_production'
        ) {
            $filePath = backup_find_file((string)$backup['file_path'], (string)$backup['file_name']);
            $verification = $filePath
                ? backup_verify_file($filePath, (string)($backup['database_name'] ?? ''), (string)($backup['sha256'] ?? ''))
                : ['valid' => false];
            if ($filePath && is_file($filePath) && !empty($verification['valid'])) {
                pi_audit($pdo, 'Backup Downloaded', 'database_backups', (int)$backup['id'], [
                    'file_name' => $backup['file_name'],
                    'file_size' => (int)$backup['file_size'],
                ], $authUser['name'] . ' [' . $authUser['role'] . ']');

                header('Content-Description: File Transfer');
                header('Content-Type: application/sql');
                header('Content-Disposition: attachment; filename="' . basename($backup['file_name']) . '"');
                header('Expires: 0');
                header('Cache-Control: must-revalidate');
                header('Pragma: public');
                header('Content-Length: ' . (string)filesize($filePath));
                readfile($filePath);
                exit;
            }
        }
    }
    http_response_code(404);
    exit('Backup file not found.');
}

// Server-side enforcement: Deny access to backup section for non-admin users
$requestedNav = (string)($_GET['section'] ?? $_GET['tab'] ?? '');
if (in_array(strtolower($requestedNav), ['section-backups', 'backups', 'backup'], true)) {
    if (!$canAccessBackups) {
        auth_deny_access($pdo, 'Access denied. You do not have permission to access backups.');
    }
}
$changePasswordError = '';
$changePasswordNotice = (string)($_SESSION['change_password_notice'] ?? '');
unset($_SESSION['change_password_notice']);

$csrf = pi_csrf_token();
$resetPasswordSubmissionToken = (string)($_SESSION['user_password_reset_form_token'] ?? '');
if ($resetPasswordSubmissionToken === '') {
    $resetPasswordSubmissionToken = bin2hex(random_bytes(32));
    $_SESSION['user_password_reset_form_token'] = $resetPasswordSubmissionToken;
}

function settings_h($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }

function settings_audit_general_settings(PDO $pdo, array $user, string $action, array $details = []): bool
{
    try {
        $statement = $pdo->prepare("INSERT INTO audit_log (user_id, actor, action, entity, record_id, details, created_at)
            VALUES (?, ?, ?, 'app_security_settings', NULL, ?, NOW())");
        $statement->execute([
            (int)($user['id'] ?? 0),
            substr((string)($user['username'] ?? 'Unknown') . ' [' . (string)($user['role'] ?? 'User') . ']', 0, 100),
            substr($action, 0, 80),
            json_encode($details, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ]);
        return true;
    } catch (Throwable $auditError) {
        error_log('General Settings audit write failed: ' . $auditError->getMessage());
        return false;
    }
}

function settings_error_log_preview(): array
{
    $configuredPath = trim((string)ini_get('error_log'));
    if ($configuredPath === '' || in_array(strtolower($configuredPath), ['syslog', 'stderr'], true)) {
        return ['status' => 'No readable file-based PHP error log is configured.', 'lines' => []];
    }

    $path = realpath($configuredPath);
    if ($path === false || !is_file($path) || !is_readable($path)) {
        return ['status' => 'The configured PHP error log is not readable by the application.', 'lines' => []];
    }

    $handle = fopen($path, 'rb');
    if ($handle === false) {
        return ['status' => 'The configured PHP error log could not be opened.', 'lines' => []];
    }
    $size = filesize($path);
    if ($size > 32768) {
        fseek($handle, -32768, SEEK_END);
    }
    $contents = stream_get_contents($handle);
    fclose($handle);
    if ($contents === false) {
        return ['status' => 'The configured PHP error log could not be read.', 'lines' => []];
    }

    $lines = array_slice(preg_split('/\r\n|\r|\n/', $contents) ?: [], -60);
    foreach ($lines as &$line) {
        $line = preg_replace('/\b(password|pass|pin|token|secret|authorization|cookie)\b\s*(?:=|:)\s*[^,\s;]+/i', '$1=[REDACTED]', $line) ?? '';
    }
    unset($line);
    return ['status' => 'Showing at most the latest 60 lines; sensitive key/value fields are redacted.', 'lines' => $lines];
}

$action = (string)($_POST['action'] ?? '');
$isProfileInfoAction = ($action === 'update_profile_info');
$isPasswordChangeAction = in_array($action, ['verify_current_password', 'cancel_password_change_verification', 'change_personal_password'], true);
$isSelfAccountAction = $isProfileInfoAction || $isPasswordChangeAction;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $action === 'ajax_backup') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!auth_can_save_and_quit($pdo, $authUser)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'You do not have permission to use Save & Quit.']);
        exit;
    }
    $submittedCsrf = (string)($_POST['_csrf'] ?? '');
    if ($submittedCsrf === '' || !hash_equals(pi_csrf_token(), $submittedCsrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Security check failed. Please reload the page and try again.']);
        exit;
    }
    if (!$canAccessBackups) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'You do not have permission to access backups.']);
        exit;
    }

    try {
        $result = backup_create_sql_dump($pdo, 'Manual', $authUser['name'] . ' [' . $authUser['role'] . ']', (int)$authUser['id']);
        if (!$result['success']) {
            throw new RuntimeException((string)($result['error'] ?? 'Unable to create the database backup.'));
        }
        $result['download_url'] = 'settings.php?download_backup_id=' . (int)$result['id'] . '&csrf=' . rawurlencode(pi_csrf_token());
        unset($result['file_path'], $result['secondary_warning']);
        echo json_encode($result);
    } catch (Throwable $error) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $error->getMessage()]);
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $isSelfAccountAction) {
    $accountId = (int)$authUser['id'];

    if ($isProfileInfoAction) {
        header('Content-Type: application/json; charset=UTF-8');
        $submittedCsrf = (string)($_POST['_csrf'] ?? '');
        if ($submittedCsrf === '' || !hash_equals(pi_csrf_token(), $submittedCsrf)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Security check failed. Please reload the page and try again.']);
            exit;
        }

        $newFullName = trim((string)($_POST['full_name'] ?? ''));
        $newUsername = trim((string)($_POST['username'] ?? ''));

        try {
            if ($newFullName === '') {
                throw new RuntimeException('Full name cannot be empty.');
            }
            if (mb_strlen($newFullName, 'UTF-8') > 160) {
                throw new RuntimeException('Full name must not exceed 160 characters.');
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $newFullName)) {
                throw new RuntimeException('Full name contains invalid characters.');
            }
            if ($newUsername === '') {
                throw new RuntimeException('Username cannot be empty.');
            }
            if (!preg_match('/^[A-Za-z0-9_.-]{3,80}$/', $newUsername)) {
                throw new RuntimeException('Username must be 3–80 characters and contain only letters, digits, dots, dashes, or underscores.');
            }

            $dupStmt = $pdo->prepare('SELECT id FROM app_users WHERE LOWER(username) = LOWER(?) AND id <> ? LIMIT 1');
            $dupStmt->execute([$newUsername, $accountId]);
            if ($dupStmt->fetchColumn() !== false) {
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => 'That username is already taken. Please choose a different username.']);
                exit;
            }

            $currentStmt = $pdo->prepare('SELECT full_name, username FROM app_users WHERE id = ? AND status = \'Active\' LIMIT 1');
            $currentStmt->execute([$accountId]);
            $currentRow = $currentStmt->fetch(PDO::FETCH_ASSOC);
            if (!$currentRow) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Account not found. Please sign in again.']);
                exit;
            }

            $oldFullName = (string)$currentRow['full_name'];
            $oldUsername = (string)$currentRow['username'];

            // Update ONLY full_name and username for the currently authenticated user.
            $updateStmt = $pdo->prepare('UPDATE app_users SET full_name = ?, username = ? WHERE id = ?');
            $updateStmt->execute([$newFullName, $newUsername, $accountId]);

            $_SESSION['user_name'] = $newFullName;
            $_SESSION['auth_username'] = $newUsername;

            if ($oldFullName !== $newFullName || $oldUsername !== $newUsername) {
                pi_audit($pdo, 'User Updated Account Information', 'app_users', $accountId, [
                    'old_full_name' => $oldFullName,
                    'new_full_name' => $newFullName,
                    'old_username' => $oldUsername,
                    'new_username' => $newUsername,
                ], $newFullName . ' [' . $authUser['role'] . ']');
            }

            echo json_encode([
                'success' => true,
                'message' => 'Your account information has been updated successfully.',
                'full_name' => $newFullName,
                'username' => $newUsername,
            ]);
            exit;
        } catch (PDOException $error) {
            if ((string)$error->getCode() === '23000') {
                http_response_code(409);
                echo json_encode(['success' => false, 'error' => 'That username is already taken. Please choose a different username.']);
                exit;
            }
            error_log('Account information update failed: ' . $error->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'We could not update your account information. Please try again.']);
            exit;
        } catch (RuntimeException $error) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $error->getMessage()]);
            exit;
        }
    }

    if ($isPasswordChangeAction) {
        header('Content-Type: application/json; charset=UTF-8');
        $submittedCsrf = (string)($_POST['_csrf'] ?? '');
        if ($submittedCsrf === '' || !hash_equals(pi_csrf_token(), $submittedCsrf)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Security check failed. Please reload the page and try again.']);
            exit;
        }

        if ($action === 'cancel_password_change_verification') {
            unset($_SESSION['pwd_change_verified']);
            echo json_encode(['success' => true]);
            exit;
        }

        if ($action === 'verify_current_password') {
            $curPass = (string)($_POST['current_password'] ?? '');
            try {
                if ($curPass === '') {
                    throw new RuntimeException('Please enter your current password.');
                }

                $uStmt = $pdo->prepare('SELECT id, password_hash FROM app_users WHERE id = ? AND status = \'Active\' LIMIT 1');
                $uStmt->execute([$accountId]);
                $userRow = $uStmt->fetch(PDO::FETCH_ASSOC);
                if (!$userRow) {
                    unset($_SESSION['pwd_change_verified']);
                    http_response_code(404);
                    echo json_encode(['success' => false, 'error' => 'Account not found. Please sign in again.']);
                    exit;
                }

                if (!password_verify($curPass, (string)$userRow['password_hash'])) {
                    unset($_SESSION['pwd_change_verified']);
                    usleep(150000);
                    http_response_code(400);
                    echo json_encode(['success' => false, 'error' => 'Incorrect current password. Please try again.']);
                    exit;
                }

                $verificationToken = bin2hex(random_bytes(32));
                $_SESSION['pwd_change_verified'] = [
                    'user_id' => $accountId,
                    'token_hash' => hash('sha256', $verificationToken),
                    'pwd_token' => substr(hash('sha256', (string)$userRow['password_hash']), 0, 16),
                    'expires_at' => time() + 300,
                ];

                echo json_encode([
                    'success' => true,
                    'verification_token' => $verificationToken,
                    'expires_in' => 300,
                ]);
                exit;
            } catch (RuntimeException $error) {
                http_response_code(400);
                echo json_encode(['success' => false, 'error' => $error->getMessage()]);
                exit;
            } catch (Throwable $error) {
                error_log('Current password verification failed: ' . $error->getMessage());
                http_response_code(500);
                echo json_encode(['success' => false, 'error' => 'Unable to verify your current password right now. Please try again.']);
                exit;
            }
        }

        // Action: change_personal_password (Step 2 - strictly requires valid Step 1 server verification)
        $submittedToken = (string)($_POST['verification_token'] ?? '');
        $verification = $_SESSION['pwd_change_verified'] ?? null;
        $hasValidVerification = is_array($verification)
            && (int)($verification['user_id'] ?? 0) === $accountId
            && (int)($verification['expires_at'] ?? 0) >= time()
            && $submittedToken !== ''
            && is_string($verification['token_hash'] ?? null)
            && hash_equals($verification['token_hash'], hash('sha256', $submittedToken));

        if (!$hasValidVerification) {
            unset($_SESSION['pwd_change_verified']);
            http_response_code(403);
            echo json_encode([
                'success' => false,
                'restart_step1' => true,
                'error' => 'Your identity verification is missing or has expired. Please verify your current password again.',
            ]);
            exit;
        }

        $newPass = (string)($_POST['new_password'] ?? '');
        $cfmPass = (string)($_POST['confirm_password'] ?? '');

        try {
            if ($newPass === '' || $cfmPass === '') {
                throw new RuntimeException('Please enter and confirm your new password.');
            }
            $passwordPolicyError = auth_password_policy_error($newPass);
            if ($passwordPolicyError !== null) {
                throw new RuntimeException('New ' . strtolower($passwordPolicyError));
            }
            if ($newPass !== $cfmPass) {
                throw new RuntimeException('New password and confirmation password do not match.');
            }

            $uStmt = $pdo->prepare('SELECT id, username, password_hash FROM app_users WHERE id = ? AND status = \'Active\' LIMIT 1');
            $uStmt->execute([$accountId]);
            $userRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$userRow) {
                unset($_SESSION['pwd_change_verified']);
                http_response_code(404);
                echo json_encode(['success' => false, 'restart_step1' => true, 'error' => 'Account not found. Please sign in again.']);
                exit;
            }

            $currentPwdToken = substr(hash('sha256', (string)$userRow['password_hash']), 0, 16);
            if (!is_string($verification['pwd_token'] ?? null) || !hash_equals($verification['pwd_token'], $currentPwdToken)) {
                unset($_SESSION['pwd_change_verified']);
                http_response_code(403);
                echo json_encode([
                    'success' => false,
                    'restart_step1' => true,
                    'error' => 'Your account password changed in another session. Please verify your current password again.',
                ]);
                exit;
            }

            if (password_verify($newPass, (string)$userRow['password_hash'])) {
                throw new RuntimeException('New password cannot be the same as your current password.');
            }

            $newHash = password_hash($newPass, PASSWORD_DEFAULT);
            $updStmt = $pdo->prepare('UPDATE app_users SET password_hash = ?, password_changed_at = NOW(), must_change_password = 0, failed_login_attempts = 0, locked_until = NULL WHERE id = ?');
            $updStmt->execute([$newHash, $accountId]);

            // Single-use verification state: invalidate immediately after update
            unset($_SESSION['pwd_change_verified']);

            // Keep current session valid with new hash token
            $_SESSION['auth_pwd_token'] = substr(hash('sha256', $newHash), 0, 16);
            $_SESSION['must_change_password'] = false;

            pi_audit($pdo, 'User Changed Personal Password', 'app_users', $accountId, [
                'username' => $userRow['username'],
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');

            echo json_encode([
                'success' => true,
                'message' => 'Your password has been changed successfully.',
            ]);
            exit;
        } catch (RuntimeException $error) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $error->getMessage()]);
            exit;
        } catch (Throwable $error) {
            error_log('Personal password update failed: ' . $error->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'We could not update your password. Please try again.']);
            exit;
        }
    }

    pi_verify_csrf();

}

if (!$canManageSettings) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        auth_deny_access($pdo, 'Access denied. You do not have permission to access user management or system settings.');
    }
    $requestedRestrictedSection = strtolower(trim((string)($_GET['section'] ?? $_GET['tab'] ?? '')));
    if (
        in_array($requestedRestrictedSection, ['security', 'section-security', 'users', 'section-users', 'roles', 'section-roles', 'backups', 'section-backups', 'backup', 'maintenance', 'section-maintenance'], true)
        || isset($_GET['role'])
    ) {
        auth_deny_access($pdo, 'Access denied. You do not have permission to access user management or system settings.');
    }
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= app_page_title($pdo, 'Account') ?></title>
        <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">
        <link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>">
        <link rel="stylesheet" href="css/collections.css?v=<?= filemtime(__DIR__ . '/css/collections.css') ?>">
        <link rel="stylesheet" href="css/profile.css?v=<?= filemtime(__DIR__ . '/css/profile.css') ?>">
    </head>
    <body class="settings-page">
    <div class="page-layout">
        <?php require __DIR__ . '/../app/sidebar.php'; ?>
        <main class="main-content settings-main-content">
            <?php require __DIR__ . '/../app/header.php'; ?>
            <div class="settings-wrap">
                <div class="settings-layout">
                    <aside class="settings-nav-sidebar">
                        <h2 class="settings-nav-title">Account Settings</h2>
                        <div class="settings-nav-accent-line"></div>
                        <nav class="settings-nav-list" aria-label="Settings navigation">
                            <a href="#section-profile" class="settings-nav-link active" data-nav-target="section-profile">
                                Account
                            </a>
                        </nav>
                    </aside>
                    <div class="settings-content-area">
                        <section class="settings-page-section" id="section-profile">
                            <?php require __DIR__ . '/../app/account_section.php'; ?>
                        </section>
                    </div>
                </div>
            </div>
        </main>
    </div>
    <script src="js/settings-tabs.js?v=<?= filemtime(__DIR__ . '/js/settings-tabs.js') ?>" defer></script>
    </body>
    </html>
    <?php
    exit;
}

$modulePermissions = [
    'Dashboard' => ['view'],
    'Collections & Revenue' => ['view', 'add', 'edit', 'delete', 'export'],
    'Daily Sales / Shift Summary' => ['view', 'add', 'edit', 'export'],
    'Purchase & Payables' => ['view', 'add', 'edit', 'delete', 'export'],
    'Inventory' => ['view', 'add', 'edit', 'delete', 'export'],
    'Expenses' => ['view', 'add', 'edit', 'delete', 'export'],
    'General Ledger' => ['view', 'edit', 'export'],
    'Chart of Accounts' => ['view'],
    'Financial Reports' => ['view', 'export'],
    'User Accounts' => ['view', 'add', 'edit', 'delete'],
    'Settings' => ['view', 'edit'],
    'Database Backup & Restore' => ['view', 'add'],
];
$modules = array_keys($modulePermissions);
$permissions = ['view','add','edit','delete','export'];
$additionalPermissionChoices = [
    'Daily Sales / Shift Summary' => ['submit' => 'Submit', 'check' => 'Check', 'return' => 'Return for correction'],
    'Inventory' => ['stock_out' => 'Record stock out'],
    'Expenses' => ['void' => 'Void expense'],
    'General Ledger' => ['reverse' => 'Reverse journal'],
    'User Accounts' => ['manage_users' => 'Manage user accounts', 'manage_permissions' => 'Manage permissions', 'reset_password' => 'Reset passwords', 'deactivate' => 'Deactivate users'],
];
$messages = [];
$error = '';
$addUserFormValues = [
    'full_name' => '',
    'username' => '',
    'role_id' => '',
    'status' => 'Active',
];
$reopenAddUserAfterError = false;
$generalSettingsSaveError = '';
$generalSettingsAttemptLogged = false;
$generalSettingsToast = '';
$userAccountToast = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $generalSettingsToast = (string)($_SESSION['general_settings_toast'] ?? '');
    unset($_SESSION['general_settings_toast']);
    $userAccountToast = (string)($_SESSION['user_account_toast'] ?? '');
    unset($_SESSION['user_account_toast']);
}
try {
    $schemaReady = (bool)$pdo->query("SHOW TABLES LIKE 'app_security_settings'")->fetchColumn()
        && (bool)$pdo->query("SHOW TABLES LIKE 'app_users'")->fetchColumn()
        && (bool)$pdo->query("SHOW TABLES LIKE 'app_roles'")->fetchColumn()
        && (bool)$pdo->query("SHOW TABLES LIKE 'app_role_permissions'")->fetchColumn();
} catch (Throwable $e) { $schemaReady = false; }

if (!$schemaReady) {
    http_response_code(503);
    ?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= app_page_title($pdo, 'Settings setup required') ?></title><link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>"><link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>"><link rel="stylesheet" href="css/collections.css?v=<?= filemtime(__DIR__ . '/css/collections.css') ?>"><link rel="stylesheet" href="css/profile.css"></head><body><div class="page-layout"><?php require __DIR__.'/../app/sidebar.php'; ?><main class="main-content"><?php require __DIR__.'/../app/header.php'; ?><div class="settings-wrap"><header class="page-header"><div><h1 class="page-title">Settings &amp; User Accounts</h1><p class="page-description">The Settings database tables have not been installed yet.</p></div></header><div class="notice notice-error" role="alert">Verify <code>katunggan_accounting_production</code> is initialized, then reload this page.</div><?php require __DIR__.'/../app/account_section.php'; ?></div></main></div></body></html><?php exit;
}

$pinRow = $pdo->query("SELECT setting_value FROM app_security_settings WHERE setting_key='admin_pin_hash'")->fetchColumn();
$adminPinMustChange = (string)$pdo->query("SELECT setting_value FROM app_security_settings WHERE setting_key='admin_pin_must_change'")->fetchColumn() === '1';
$generalSettings = app_general_settings($pdo);
$generalFormValues = $generalSettings;
$pinExists = is_string($pinRow) && $pinRow !== '';
$managerPinState = $isManager ? user_security_pin_state($pdo, (int)$authUser['id']) : null;
$personalPinState = ($isManager || $isItSuperAdmin) ? user_security_pin_state($pdo, (int)$authUser['id']) : null;
// A short-lived, single-use grant links the two dialogs without retaining a PIN.
function settings_admin_pin_change(PDO $pdo, array $user, string $action, bool $businessAdmin): array
{
    $actor = (int)$user['id'];
    $grant = $_SESSION['admin_pin_change'] ?? null;
    $token = (string)($_POST['grant'] ?? '');
    $matches = $grant && $grant['actor'] === $actor && hash_equals($grant['token'], $token);
    if ($action === 'cancel_admin_pin_change') {
        if ($matches) unset($_SESSION['admin_pin_change']);
        return ['ok'=>true];
    }

    $pdo->beginTransaction();
    try {
        $hash = (string)$pdo->query("SELECT setting_value FROM app_security_settings
            WHERE setting_key='admin_pin_hash' FOR UPDATE")->fetchColumn();
        $version = hash('sha256', $hash);
        $recovered = $pdo->query("SELECT setting_value FROM app_security_settings
            WHERE setting_key='admin_pin_must_change'")->fetchColumn() === '1';
        if (!$businessAdmin && ($hash === '' || $recovered)) {
            throw new DomainException('The Business Administrator must complete PIN setup or recovery first.');
        }
        if ($action === 'verify_admin_pin_change') {
            unset($_SESSION['admin_pin_change']);
            $rate = auth_login_rate_state($pdo, 'username', 'admin-pin-change:' . $actor);
            if ($rate['locked_seconds'] > 0) {
                throw new DomainException('Too many attempts. Please try again later.');
            }
            $current = (string)($_POST['current_pin'] ?? '');
            $currentShapeValid = auth_security_pin_is_valid($current);
            if ($hash !== '' && (!$currentShapeValid || !password_verify($current, $hash))) {
                auth_login_rate_record_failure($pdo, 'username', $rate, 5, 900);
                settings_audit_general_settings($pdo, $user, 'Admin PIN verification failed');
                $pdo->commit();
                return ['error'=>$currentShapeValid
                    ? 'Incorrect Admin Security PIN. Please try again.'
                    : 'Enter exactly 4 digits for the current Admin Security PIN.'];
            }
            $pdo->prepare("DELETE FROM app_login_rate_limits WHERE scope='username' AND identifier_hash=?")
                ->execute([$rate['hash']]);
            $pdo->commit();
            $token = bin2hex(random_bytes(32));
            $_SESSION['admin_pin_change'] = compact('actor','version','token') + ['expires'=>time()+300];
            return ['grant'=>$token];
        }
        if (!$matches || $grant['expires'] <= time() || !hash_equals($grant['version'], $version)) {
            $pdo->rollBack();
            return ['restart'=>true, 'error'=>'Verification expired. Please start again.'];
        }
        $pin = (string)($_POST['pin'] ?? '');
        if (!auth_security_pin_is_valid($pin) || $pin !== ($_POST['pin_confirm'] ?? null)) {
            throw new DomainException('Enter two matching 4-digit PINs.');
        }
        if ($hash !== '' && password_verify($pin, $hash)) {
            throw new DomainException('Choose a PIN different from the current PIN.');
        }
        $pdo->prepare("INSERT INTO app_security_settings (setting_key,setting_value) VALUES ('admin_pin_hash',?)
            ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)")->execute([password_hash($pin, PASSWORD_DEFAULT)]);
        $pdo->exec("DELETE FROM app_security_settings WHERE setting_key='admin_pin_must_change'");
        if (!settings_audit_general_settings($pdo, $user, 'Admin Security PIN updated')) {
            throw new RuntimeException('Audit failed.');
        }
        $pdo->commit();
        unset($_SESSION['admin_pin_change']);
        return ['ok'=>true];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['error'=>$e instanceof DomainException ? $e->getMessage() : 'Unable to process the PIN change. Please try again.'];
    }
}


$canChangeAdminPin = $isBusinessAdmin && auth_user_can($pdo, 'Settings', 'edit');
$verifyPin = static function () use ($pinExists, $pinRow, $pdo, $authUser): void {
    if (!$pinExists) {
        throw new RuntimeException('Admin Security PIN has not been set yet. Please set an Admin PIN in the section below first.');
    }
    user_security_verify_admin_pin($pdo, $authUser, (string)($_POST['admin_pin'] ?? ''), 'Admin Security PIN Verification');
};
$requiresAccountPin = $isBusinessAdmin || $isManager;
$verifyAdminMutation = static function () use ($requiresAccountPin, $verifyPin, $adminPinMustChange): void {
    if ($requiresAccountPin) {
        if ($adminPinMustChange) {
            throw new RuntimeException('Your Admin Security PIN was recovered and must be changed before you can authorize account changes.');
        }
        $verifyPin();
    }
};
$verifyManagerRolePin = static function (string $purpose) use ($pdo, $authUser, $isManager): void {
    if (!$isManager) throw new RuntimeException('Only a Manager may use this PIN verification path.');
    $pin = (string)($_POST['manager_security_pin'] ?? '');
    if (!auth_security_pin_is_valid($pin)) {
        throw new RuntimeException('Enter your registered 4-digit Security PIN.');
    }
    user_security_verify_pin($pdo, $authUser, $pin, $purpose);
};
$canEditRoleAccess = static function (string $roleName, int $roleId) use ($authUser, $isManager, $isItSuperAdmin): bool {
    if ($roleName === '' || $roleName === 'Staff' || $roleName === 'IT Super Admin') return false;
    if ($roleName === 'Admin') return $isItSuperAdmin;
    if ($isItSuperAdmin) return true;
    if ($roleId === (int)($authUser['role_id'] ?? 0)) return false;
    if ($isManager && $roleName === 'Manager') return false;
    return true;
};
$roleEditGrantIsValid = static function (string $token, int $roleId) use ($authUser): bool {
    if (!preg_match('/\A[a-f0-9]{64}\z/', $token)) return false;
    $grant = $_SESSION['role_permission_edit_grants'][$token] ?? null;
    return is_array($grant)
        && hash_equals((string)($grant['token'] ?? ''), $token)
        && (int)($grant['user_id'] ?? 0) === (int)($authUser['id'] ?? 0)
        && (int)($grant['role_id'] ?? 0) === $roleId
        && (int)($grant['expires'] ?? 0) > time();
};
$roles = $pdo->query('SELECT id,name FROM app_roles ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$accountAssignableRoles = array_values(array_filter($roles, static function (array $role) use ($isItSuperAdmin, $isPrivilegedRoleName, $roleHasProtectedAccount, $pdo): bool {
    if ((string)$role['name'] === 'Staff' || $roleHasProtectedAccount($pdo, (int)$role['id'])) {
        return false;
    }
    if ($isItSuperAdmin) {
        return !in_array((string)$role['name'], ['Admin', 'IT Super Admin'], true);
    }
    return !$isPrivilegedRoleName((string)$role['name']);
}));
$accountAssignableRoleIds = array_values(array_map(static fn(array $role): int => (int)$role['id'], $accountAssignableRoles));
$mayResetAccount = static function (int $targetId) use ($pdo, $authUser, $isManager, $isAdmin, $isItSuperAdmin, $isPrivilegedRoleName): array {
    if ((!$isManager && !$isAdmin && !$isItSuperAdmin) || !auth_user_can($pdo, 'User Accounts', 'reset_password')) {
        throw new RuntimeException('You are not authorized to reset user passwords.');
    }
    if ($targetId < 1 || $targetId === (int)$authUser['id']) {
        throw new RuntimeException('Use the secure personal password-change workflow to update your own password.');
    }
    $query = $pdo->prepare('SELECT u.id, u.username, r.name AS role_name, p.account_type FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id WHERE u.id=? LIMIT 1');
    $query->execute([$targetId]);
    $target = $query->fetch(PDO::FETCH_ASSOC);
    if (!$target) throw new RuntimeException('User account not found.');
    if (strcasecmp((string)$target['role_name'], 'IT Super Admin') === 0) {
        throw new RuntimeException('The designated IT Super Admin cannot be reset from User Accounts.');
    }
    if (!$isItSuperAdmin && (strcasecmp((string)$target['role_name'], 'Admin') === 0
        || strcasecmp((string)($target['account_type'] ?? ''), 'business_admin') === 0)) {
        throw new RuntimeException('Only the designated IT Super Admin may reset a protected Admin account password.');
    }
    if ($isManager && ($isPrivilegedRoleName((string)$target['role_name']) || !empty($target['account_type']))) {
        throw new RuntimeException('Managers may reset only eligible ordinary employee accounts.');
    }
    return $target;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    pi_verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    if (in_array($action, ['verify_admin_pin_change','set_pin','cancel_admin_pin_change'], true)) {
        auth_send_no_store_headers();
        header('Content-Type: application/json; charset=UTF-8');
        if (!$canChangeAdminPin) {
            http_response_code(403);
            exit(json_encode(['error'=>'You cannot change the Admin Security PIN.']));
        }
        exit(json_encode(settings_admin_pin_change($pdo, $authUser, $action, $isBusinessAdmin)));
    }
    if (in_array($action, ['verify_password_reset_pin', 'cancel_password_reset_pin'], true)) {
        auth_send_no_store_headers();
        header('Content-Type: application/json; charset=UTF-8');
        try {
            auth_require_permission($pdo, 'User Accounts', 'reset_password');
            if (!$isManager && !$isAdmin && !$isItSuperAdmin) throw new RuntimeException('Only an authorized Admin, Manager, or IT Super Admin may reset user passwords.');
            $targetId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            if (!$targetId || $targetId < 1) throw new RuntimeException('Choose a valid user account.');
            $target = $mayResetAccount((int)$targetId);
            $grantToken = (string)($_POST['grant'] ?? '');
            if ($action === 'cancel_password_reset_pin') {
                $storedGrant = $_SESSION['user_password_reset_pin_grant'] ?? null;
                if (is_array($storedGrant)
                    && (int)($storedGrant['actor'] ?? 0) === (int)$authUser['id']
                    && (int)($storedGrant['target'] ?? 0) === (int)$targetId
                    && ($grantToken === '' || hash_equals((string)($storedGrant['token_hash'] ?? ''), hash('sha256', $grantToken)))) {
                    unset($_SESSION['user_password_reset_pin_grant']);
                }
                exit(json_encode(['ok' => true], JSON_THROW_ON_ERROR));
            }
            if ($isManager) {
                user_security_verify_pin($pdo, $authUser, (string)($_POST['security_pin'] ?? ''), 'Manager Password Reset PIN Verification');
            } else {
                user_security_verify_admin_pin($pdo, $authUser, (string)($_POST['security_pin'] ?? ''), 'Admin Password Reset PIN Verification');
            }
            $grantToken = bin2hex(random_bytes(32));
            $_SESSION['user_password_reset_pin_grant'] = [
                'token_hash' => hash('sha256', $grantToken),
                'actor' => (int)$authUser['id'],
                'target' => (int)$targetId,
                'operation' => 'reset_user_password',
                'expires' => time() + 180,
            ];
            exit(json_encode(['grant' => $grantToken], JSON_THROW_ON_ERROR));
        } catch (Throwable $pinError) {
            http_response_code(403);
            $message = $pinError instanceof PDOException
                ? 'Security PIN verification could not be completed. Please try again.'
                : $pinError->getMessage();
            exit(json_encode(['error' => $message], JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }
    $requiredPermission = [
        'recover_manager_pin' => ['IT Maintenance & Recovery Center', 'manage_security_pin_recovery'],
        'recover_admin_pin' => ['IT Maintenance & Recovery Center', 'manage_security_pin_recovery'],
        'save_permissions' => ['User Accounts', 'manage_permissions'],
        'verify_role_permissions_pin' => ['User Accounts', 'manage_permissions'],
        'rename_role' => ['User Accounts', 'manage_permissions'],
        'save_user' => ['User Accounts', (int)($_POST['id'] ?? 0) > 0 ? 'edit' : 'add'],
        'save_user_permissions' => ['User Accounts', 'manage_permissions'],
        'toggle_status' => ['User Accounts', 'deactivate'],
        'reset_password' => ['User Accounts', 'reset_password'],
        'unlock_user' => ['User Accounts', 'edit'],
        'delete_user' => ['User Accounts', 'delete'],
        'save_general_settings' => ['Settings', 'edit'],
        'update_backup_settings' => ['Settings', 'edit'],
        'toggle_maintenance' => ['IT Maintenance & Recovery Center', 'manage_maintenance'],
        'verify_legacy_backups' => ['Database Backup & Restore', 'manage_backup_retention'],
    ][$action] ?? null;

    if ($action === 'save_general_settings' && !$canEditGeneralSettings) {
        settings_audit_general_settings($pdo, $authUser, 'General Settings Update Denied', [
            'reason' => 'role_or_permission_denied',
        ]);
        http_response_code(403);
        exit('You do not have permission to modify General Settings.');
    }

    if ($action === 'change_own_security_pin') {
        if (!$isManager && !$isItSuperAdmin) {
            http_response_code(403);
            exit('Only an authorized account may set or change its own Security PIN.');
        }
    } elseif ($action === 'change_manager_pin') {
        if (!$isManager) {
            http_response_code(403);
            exit('Only a Manager may change their own Security PIN.');
        }
    } elseif ($action === 'recover_manager_pin') {
        if (!$isItSuperAdmin) {
            http_response_code(403);
            exit('Only the designated IT Super Admin may recover a Manager Security PIN.');
        }
    } elseif ($action === 'recover_admin_pin') {
        if (!$isItSuperAdmin) {
            http_response_code(403);
            exit('Only the designated IT Super Admin may recover the shared Admin Security PIN.');
        }
    } elseif (in_array($action, ['create_backup', 'restore_backup'], true)) {
        if (!$canAccessBackups) {
            http_response_code(403);
            exit('You do not have permission to access backups.');
        }
    } elseif ($action === 'update_backup_settings') {
        if (!$isItSuperAdmin) {
            http_response_code(403);
            exit('Only the designated IT Super Admin may change technical backup settings.');
        }
    } elseif ($action === 'toggle_maintenance') {
        if (!$isItSuperAdmin) {
            http_response_code(403);
            exit('Only the designated IT Super Admin may change maintenance mode.');
        }
    } elseif ($action === 'verify_legacy_backups') {
        if (!$isItSuperAdmin) {
            http_response_code(403);
            exit('Only the designated IT Super Admin may verify legacy backup metadata.');
        }
    } elseif ($requiredPermission === null) {
        http_response_code(400);
        exit('Unsupported settings action.');
    }

    if (!in_array($action, ['change_own_security_pin', 'change_manager_pin', 'create_backup', 'restore_backup'], true)) {
        auth_require_permission($pdo, $requiredPermission[0], $requiredPermission[1]);
    }
    if (in_array($action, ['save_user', 'toggle_status', 'reset_password', 'unlock_user', 'delete_user'], true)) {
        auth_require_permission($pdo, 'User Accounts', 'manage_users');
    }

    if ($action === 'verify_role_permissions_pin') {
        auth_send_no_store_headers();
        header('Content-Type: application/json; charset=UTF-8');
        try {
            $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$roleId || $roleId < 1) throw new RuntimeException('Choose a valid role.');
            $roleQuery = $pdo->prepare('SELECT name FROM app_roles WHERE id = ? LIMIT 1');
            $roleQuery->execute([(int)$roleId]);
            $roleName = $roleQuery->fetchColumn();
            if (!is_string($roleName) || !$canEditRoleAccess($roleName, (int)$roleId)) {
                throw new RuntimeException('You cannot edit permissions for this role.');
            }
            user_security_verify_account_pin(
                $pdo,
                $authUser,
                (string)($_POST['security_pin'] ?? ''),
                'Role Permissions PIN Verification'
            );
            foreach (($_SESSION['role_permission_edit_grants'] ?? []) as $oldGrantKey => $oldGrant) {
                if (!is_array($oldGrant)
                    || (int)($oldGrant['expires'] ?? 0) <= time()
                    || ((int)($oldGrant['user_id'] ?? 0) === (int)$authUser['id']
                        && (int)($oldGrant['role_id'] ?? 0) === (int)$roleId)) {
                    unset($_SESSION['role_permission_edit_grants'][$oldGrantKey]);
                }
            }
            $token = bin2hex(random_bytes(32));
            $_SESSION['role_permission_edit_grants'][$token] = [
                'token' => $token,
                'user_id' => (int)$authUser['id'],
                'role_id' => (int)$roleId,
                'expires' => time() + 300,
            ];
            exit(json_encode(['grant' => $token], JSON_THROW_ON_ERROR));
        } catch (Throwable $pinError) {
            http_response_code(403);
            $pinMessage = $pinError instanceof PDOException
                ? 'Security PIN verification could not be completed. Please try again.'
                : $pinError->getMessage();
            exit(json_encode(['error' => $pinMessage], JSON_INVALID_UTF8_SUBSTITUTE));
        }
    }

    try {
        if ($action === 'save_general_settings') {
            if ((string)($_POST['confirm_general_settings'] ?? '') !== '1') {
                throw new RuntimeException('Review and confirm the General Settings changes before saving.');
            }

            $pdo->beginTransaction();
            $rateState = auth_login_rate_state($pdo, 'username', 'general-settings:' . (int)$authUser['id'], null);
            if ((int)$rateState['locked_seconds'] > 0) {
                settings_audit_general_settings($pdo, $authUser, 'General Settings Verification Throttled', [
                    'reason' => 'temporary_lockout',
                    'role' => $authUser['role'],
                ]);
                $pdo->commit();
                $generalSettingsAttemptLogged = true;
                throw new RuntimeException('Too many incorrect password attempts. Please wait 15 minutes and try again.');
            }

            $password = (string)($_POST['current_password'] ?? '');
            $passwordQuery = $pdo->prepare("SELECT password_hash FROM app_users WHERE id = ? AND status = 'Active' LIMIT 1");
            $passwordQuery->execute([(int)$authUser['id']]);
            $storedPasswordHash = $passwordQuery->fetchColumn();
            if ($password === '' || !is_string($storedPasswordHash) || !password_verify($password, $storedPasswordHash)) {
                auth_login_rate_record_failure($pdo, 'username', $rateState, 5, 900);
                settings_audit_general_settings($pdo, $authUser, 'General Settings Verification Failed', [
                    'reason' => $password === '' ? 'empty_password' : 'incorrect_password',
                    'role' => $authUser['role'],
                ]);
                $pdo->commit();
                $generalSettingsAttemptLogged = true;
                throw new RuntimeException('The current password could not be verified. Please try again.');
            }

            $previousSettings = app_general_settings($pdo, true);
            $settingsForUpdate = $_POST;
            foreach (['system_name', 'business_name', 'currency_code', 'date_format', 'time_zone', 'default_landing_page'] as $readOnlyKey) {
                $settingsForUpdate[$readOnlyKey] = (string)($previousSettings[$readOnlyKey] ?? '');
            }
            $updatedSettings = app_update_general_settings($pdo, $settingsForUpdate);
            $settingLabels = [
                'system_name' => 'System Name',
                'business_name' => 'Business Name',
                'business_address' => 'Business Address',
                'business_contact' => 'Contact Number',
                'business_email' => 'Email Address',
                'currency_code' => 'Currency',
                'date_format' => 'Date Format',
                'time_zone' => 'Time Zone',
                'default_landing_page' => 'Default Landing Page',
            ];
            $changes = [];
            foreach ($settingLabels as $key => $label) {
                $oldValue = (string)($previousSettings[$key] ?? '');
                $newValue = (string)($updatedSettings[$key] ?? '');
                if ($oldValue !== $newValue) {
                    $changes[$label] = ['previous' => $oldValue, 'updated' => $newValue];
                }
            }

            $rateReset = $pdo->prepare("UPDATE app_login_rate_limits SET failed_attempts = 0, locked_until = NULL, window_started_at = NOW()
                WHERE scope = 'username' AND identifier_hash = ?");
            $rateReset->execute([(string)$rateState['hash']]);

            if (!$changes) {
                $pdo->commit();
                app_general_settings($pdo, true);
                app_apply_time_zone($pdo);
                header('Location: settings.php?tab=general', true, 303);
                exit;
            }
            $auditWritten = settings_audit_general_settings($pdo, $authUser, 'General Settings Updated', [
                'username' => $authUser['username'],
                'role' => $authUser['role'],
                'changes' => $changes,
            ]);
            if (!$auditWritten) {
                throw new RuntimeException('The audit record could not be saved, so General Settings were not changed. Please try again.');
            }
            $pdo->commit();
            app_general_settings($pdo, true);
            app_apply_time_zone($pdo);
            $_SESSION['general_settings_toast'] = 'General Settings saved successfully.';
            header('Location: settings.php?tab=general', true, 303);
            exit;
        } elseif (in_array($action, ['change_own_security_pin', 'change_manager_pin'], true)) {
            user_security_change_personal_pin(
                $pdo,
                $authUser,
                (string)($_POST['current_pin'] ?? ''),
                (string)($_POST['new_pin'] ?? ''),
                (string)($_POST['confirm_pin'] ?? '')
            );
            $messages[] = 'Your Security PIN has been changed successfully.';
        } elseif ($action === 'recover_manager_pin') {
            $targetManagerId = filter_var($_POST['target_user_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$targetManagerId || $targetManagerId < 1) {
                throw new RuntimeException('Choose an active Manager account.');
            }
            $targetManager = $pdo->prepare("SELECT full_name FROM app_users u JOIN app_roles r ON r.id=u.role_id WHERE u.id=? AND u.status='Active' AND r.name='Manager' LIMIT 1");
            $targetManager->execute([$targetManagerId]);
            $targetManagerName = $targetManager->fetchColumn();
            if (!is_string($targetManagerName)) {
                throw new RuntimeException('The selected active Manager account was not found.');
            }
            $temporaryManagerPin = user_security_provision_manager_pin($pdo, $authUser, (int)$targetManagerId);
            $messages[] = 'One-time Security PIN for ' . $targetManagerName . ': ' . $temporaryManagerPin . '. It must be changed on first use.';
        } elseif ($action === 'recover_admin_pin') {
            if (!$isItSuperAdmin) {
                throw new RuntimeException('Only the designated IT Super Admin may recover the shared Admin Security PIN.');
            }
            $temporaryAdminPin = (string)random_int(1000, 9999);
            $pdo->beginTransaction();
            try {
                $pdo->prepare("INSERT INTO app_security_settings (setting_key, setting_value) VALUES ('admin_pin_hash', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                    ->execute([password_hash($temporaryAdminPin, PASSWORD_DEFAULT)]);
                $pdo->prepare("INSERT INTO app_security_settings (setting_key, setting_value) VALUES ('admin_pin_must_change', '1') ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
                if (!settings_audit_general_settings($pdo, $authUser, 'Admin Security PIN Recovered', [
                    'method' => 'IT Super Admin one-time recovery',
                    'must_change' => true,
                ])) {
                    throw new RuntimeException('The Admin PIN recovery audit record could not be saved. No PIN was changed.');
                }
                $pdo->commit();
            } catch (Throwable $recoveryError) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $recoveryError;
            }
            $messages[] = 'One-time Admin Security PIN: ' . $temporaryAdminPin . '. It must be changed by the Business Administrator before protected account actions can continue.';
        } elseif ($action === 'save_permissions') {
            $roleId = (int)($_POST['role_id'] ?? 0);
            $switchToRoleId = filter_var($_POST['switch_to_role_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $requestedRoleName = array_key_exists('role_name', $_POST) ? trim((string)$_POST['role_name']) : null;
            $saveQuitAction = trim((string)($_POST['save_quit_after_save'] ?? ''));
            if ($saveQuitAction !== '' && (!in_array($saveQuitAction, ['backup_quit', 'backup_only', 'quit_no_backup'], true)
                || !auth_can_save_and_quit($pdo, $authUser))) {
                throw new RuntimeException('You are not authorized to continue Save & Quit after saving permissions.');
            }
            if ($roleId < 1) throw new RuntimeException('Choose a valid role.');
            $roleQ = $pdo->prepare('SELECT name FROM app_roles WHERE id=? LIMIT 1');
            $roleQ->execute([$roleId]);
            $roleName = $roleQ->fetchColumn();
            if (!$roleName) throw new RuntimeException('Choose a valid role.');
            if ($isManager && ($isPrivilegedRoleName((string)$roleName) || $roleHasProtectedAccount($pdo, $roleId))) {
                throw new RuntimeException('Managers may only change permissions for ordinary employee roles.');
            }
            if ($switchToRoleId > 0) {
                $switchRoleQuery = $pdo->prepare('SELECT name FROM app_roles WHERE id=? LIMIT 1');
                $switchRoleQuery->execute([$switchToRoleId]);
                $switchRoleName = $switchRoleQuery->fetchColumn();
                if (!is_string($switchRoleName) || $switchRoleName === '' || $switchRoleName === 'Staff') {
                    throw new RuntimeException('The selected role is no longer available. Your changes were not saved.');
                }
                if ($isManager && ($isPrivilegedRoleName($switchRoleName) || $roleHasProtectedAccount($pdo, $switchToRoleId))) {
                    throw new RuntimeException('Managers may only switch to ordinary employee roles. Your changes were not saved.');
                }
            }
            if ($roleName === 'Staff') {
                throw new RuntimeException('The Staff role is retired and cannot receive permission changes.');
            }
            if ($roleName === 'IT Super Admin') {
                throw new RuntimeException('IT Super Admin permissions are managed through the protected IT workflow.');
            }
            if ($roleName === 'Admin' && !$isItSuperAdmin) {
                throw new RuntimeException('Only the designated IT Super Admin may change Admin role permissions.');
            }
            if ($isManager && in_array($roleName, ['Admin', 'Manager'], true)) {
                throw new RuntimeException('Managers cannot change Admin or Manager role permissions.');
            }
            if ($isManager) {
                if ((int)$authUser['role_id'] === $roleId) {
                    throw new RuntimeException('Managers cannot change their own role permissions.');
                }
            } elseif ($roleId === (int)$authUser['role_id'] && !$isItSuperAdmin) {
                throw new RuntimeException('You cannot change your own role permissions.');
            }
            $roleGrantToken = (string)($_POST['role_edit_grant'] ?? '');
            if (!$canEditRoleAccess((string)$roleName, $roleId) || !$roleEditGrantIsValid($roleGrantToken, $roleId)) {
                throw new RuntimeException('Verify your personal Security PIN before editing this role. Please click Edit Permissions and try again.');
            }
            $submittedAccess = $_POST['access'] ?? [];
            $submittedExtras = $_POST['extra_permissions'] ?? [];
            if (!is_array($submittedAccess) || !is_array($submittedExtras)) {
                throw new RuntimeException('The submitted permission matrix is invalid. Please reload and try again.');
            }

            $requested = [];
            foreach ($submittedAccess as $module => $submitted) {
                if (!is_string($module) || !in_array($module, $modules, true) || !is_array($submitted)) {
                    throw new RuntimeException('An unsupported module was submitted. Please reload and try again.');
                }
                foreach ($submitted as $permission) {
                    if (!is_string($permission) || !in_array($permission, $permissions, true)) {
                        throw new RuntimeException('An unsupported permission was submitted. Please reload and try again.');
                    }
                    $requested[$module][$permission] = true;
                }
            }
            foreach ($submittedExtras as $module => $submitted) {
                if (!is_string($module) || !isset($additionalPermissionChoices[$module]) || !is_array($submitted)) {
                    throw new RuntimeException('An unsupported additional permission was submitted. Please reload and try again.');
                }
                foreach ($submitted as $permission) {
                    if (!is_string($permission) || !array_key_exists($permission, $additionalPermissionChoices[$module])) {
                        throw new RuntimeException('An unsupported additional permission was submitted. Please reload and try again.');
                    }
                    $requested[$module][$permission] = true;
                }
            }
    $actorRolePermissions = $isManager ? auth_effective_permissions($pdo, $authUser) : [];
            foreach ($requested as $module => $grants) {
        foreach (array_keys($grants) as $permission) {
            $isBasePermission = in_array($permission, $modulePermissions[$module] ?? [], true);
            $isExtraPermission = array_key_exists($permission, $additionalPermissionChoices[$module] ?? []);
            if (!$isBasePermission && !$isExtraPermission) {
                throw new RuntimeException('A permission is not available for the selected module. Please reload and try again.');
            }
        }
                if (array_intersect(['add', 'edit', 'delete', 'export'], array_keys($grants)) !== []) {
                    $requested[$module]['view'] = true;
                }
                foreach (array_keys($requested[$module]) as $permission) {
                    if ($isManager && $permission === 'delete' && $module === 'User Accounts') {
                        unset($requested[$module][$permission]);
                        continue;
                    }
                    if ($isManager && ($permission === 'deactivate' || empty($actorRolePermissions[$module][$permission]))) {
                        throw new RuntimeException('Managers cannot grant permissions they do not have themselves.');
                    }
                }
            }
            if ($roleName === 'Manager') {
                unset($requested['User Accounts']['delete'], $requested['User Accounts']['deactivate']);
            }

            $roleRename = null;
            if ($requestedRoleName !== null && $requestedRoleName !== $roleName) {
                if ($isManager && $isPrivilegedRoleName($requestedRoleName)) {
                    throw new RuntimeException('Managers cannot create or rename a role to a privileged system role.');
                }
                if (in_array($roleName, ['Admin', 'Manager', 'Staff', 'Accounting', 'IT Super Admin', 'Receptionist', 'Encoder', 'Pantry'], true)) {
                    throw new RuntimeException('Core system roles cannot be renamed.');
                }
                if ($requestedRoleName === '' || mb_strlen($requestedRoleName, 'UTF-8') > 40
                    || !preg_match('/\A[\p{L}\p{N}][\p{L}\p{N} &._-]*\z/u', $requestedRoleName)) {
                    throw new RuntimeException('Enter a role name of up to 40 letters, numbers, spaces, dots, dashes, or underscores.');
                }
                $duplicateRole = $pdo->prepare('SELECT 1 FROM app_roles WHERE name=? AND id<>? LIMIT 1');
                $duplicateRole->execute([$requestedRoleName, $roleId]);
                if ($duplicateRole->fetchColumn()) throw new RuntimeException('That role name is already in use.');
                $roleRename = $requestedRoleName;
            }

            $pdo->beginTransaction();
            $actorRolePermissions = $isManager ? auth_effective_permissions($pdo, $authUser) : [];
            $existingGrants = $pdo->prepare('SELECT module_name, permission_name FROM app_role_permissions WHERE role_id = ?');
            $existingGrants->execute([$roleId]);
            $preservedGrants = [];
            $beforeGrants = [];
            foreach ($existingGrants->fetchAll(PDO::FETCH_ASSOC) as $grant) {
                $module = (string)$grant['module_name'];
                $permission = (string)$grant['permission_name'];
                $beforeGrants[$module][] = $permission;
        $knownForModule = isset($modulePermissions[$module])
            && (in_array($permission, $modulePermissions[$module], true)
                || array_key_exists($permission, $additionalPermissionChoices[$module] ?? []));
                $managerCannotChange = $isManager
                    && empty($actorRolePermissions[$module][$permission]);
        $retiredModule = in_array($module, ['Guest Deposits', 'Reports', 'Payroll'], true);
        $retiredPermission = in_array($permission, [
            'stock_in', 'receive_delivery', 'manage_accounts', 'post',
            'adjust_stock', 'manage_catalog', 'approve_excess_delivery', 'reset_liza_password',
        ], true);
        if (!$retiredModule && !$retiredPermission && (!$knownForModule || $managerCannotChange)) {
            $preservedGrants[$module][$permission] = true;
        }
            }

            $pdo->prepare('DELETE FROM app_role_permissions WHERE role_id=?')->execute([$roleId]);
            $insert = $pdo->prepare('INSERT INTO app_role_permissions (role_id,module_name,permission_name) VALUES (?,?,?)');
            foreach ($requested as $module => $grants) {
                foreach (array_keys($grants) as $permission) {
                    $insert->execute([$roleId, $module, $permission]);
                }
            }
            foreach ($preservedGrants as $module => $grants) {
                foreach (array_keys($grants) as $permission) {
                    $insert->execute([$roleId, $module, $permission]);
                }
            }
            if ($roleRename !== null) {
                $pdo->prepare('UPDATE app_roles SET name=? WHERE id=?')->execute([$roleRename, $roleId]);
                pi_audit($pdo, 'Role Renamed', 'app_roles', $roleId, [
                    'old_name' => $roleName,
                    'new_name' => $roleRename,
                ], $authUser['name'] . ' [' . $authUser['role'] . ']');
            }
            $afterQuery = $pdo->prepare('SELECT module_name, permission_name FROM app_role_permissions WHERE role_id = ? ORDER BY module_name, permission_name');
            $afterQuery->execute([$roleId]);
            $afterGrants = [];
            foreach ($afterQuery->fetchAll(PDO::FETCH_ASSOC) as $grant) $afterGrants[(string)$grant['module_name']][] = (string)$grant['permission_name'];
            foreach ([$beforeGrants, $afterGrants] as &$grantState) {
                ksort($grantState);
                foreach ($grantState as &$grantNames) sort($grantNames, SORT_STRING);
                unset($grantNames);
            }
            unset($grantState);
            pi_audit($pdo, 'Role Permissions Updated', 'app_role_permissions', $roleId, [
                'role' => $roleName,
                'before' => $beforeGrants,
                'after' => $afterGrants,
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');
            $pdo->commit();
            unset($_SESSION['role_permission_edit_grants'][$roleGrantToken]);
            if ($saveQuitAction !== '') {
                header('Location: settings.php?tab=roles&role=' . $roleId . '&role_save_quit=' . rawurlencode($saveQuitAction), true, 303);
                exit;
            }
            if ($switchToRoleId > 0) {
                header('Location: settings.php?tab=roles&role=' . $switchToRoleId, true, 303);
                exit;
            }
            $messages[] = 'Role permissions updated.';
        } elseif ($action === 'save_user_permissions') {
            $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $mode = (string)($_POST['permission_mode'] ?? '');
            if (!$targetId || $targetId < 1 || $mode !== 'inherit') {
                throw new RuntimeException('Individual permission overrides are disabled. Users inherit permissions from their assigned role.');
            }
            if ($targetId === (int)$authUser['id']) {
                throw new RuntimeException('You cannot change your own permission override.');
            }

            $targetQuery = $pdo->prepare("
                SELECT u.id, u.role_id, r.name AS role_name, p.account_type
                FROM app_users u
                JOIN app_roles r ON r.id = u.role_id
                LEFT JOIN app_protected_accounts p ON p.user_id = u.id
                WHERE u.id = ?
                LIMIT 1
            ");
            $targetQuery->execute([$targetId]);
            $target = $targetQuery->fetch(PDO::FETCH_ASSOC);
            if (!$target) {
                throw new RuntimeException('User account not found.');
            }
            if (!empty($target['account_type']) || $target['role_name'] === 'IT Super Admin') {
                throw new RuntimeException('Protected administrator permissions cannot be changed here.');
            }
            if ($target['role_name'] === 'Admin' && !$isItSuperAdmin) {
                throw new RuntimeException('Only the designated IT Super Admin may manage protected Admin access.');
            }
            if ($isManager && ($isPrivilegedRoleName((string)$target['role_name']) || !empty($target['account_type']))) {
                throw new RuntimeException('Managers may only manage eligible lower-level accounts.');
            }
            if ($isManager) {
                $verifyManagerRolePin('Manager Role Permission Change');
            } elseif (!$isItSuperAdmin) {
                $verifyAdminMutation();
            }

            $pdo->beginTransaction();
            $pdo->prepare("
                INSERT INTO app_user_permission_modes (user_id, mode, updated_by, updated_at)
                VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE mode = VALUES(mode), updated_by = VALUES(updated_by), updated_at = NOW()
            ")->execute([$targetId, $mode, (int)$authUser['id']]);
            pi_audit($pdo, 'User Permission Overrides Disabled', 'app_user_permission_modes', $targetId, [
                'permission_mode' => 'inherit',
                'custom_history_preserved' => true,
                'role' => $target['role_name'],
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');
            $pdo->commit();
            $messages[] = 'The account now inherits its assigned role permissions. Historical custom grants were preserved.';
        } elseif ($action === 'rename_role') {
            $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
            $switchToRoleId = filter_var($_POST['switch_to_role_id'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $newRoleName = trim((string)($_POST['role_name'] ?? ''));
            $saveQuitAction = trim((string)($_POST['save_quit_after_save'] ?? ''));
            if ($saveQuitAction !== '' && (!in_array($saveQuitAction, ['backup_quit', 'backup_only', 'quit_no_backup'], true)
                || !auth_can_save_and_quit($pdo, $authUser))) {
                throw new RuntimeException('You are not authorized to continue Save & Quit after saving the role name.');
            }
            if (!$roleId || $roleId < 1) {
                throw new RuntimeException('Choose a valid role.');
            }

            $roleQuery = $pdo->prepare('SELECT name FROM app_roles WHERE id=? LIMIT 1');
            $roleQuery->execute([$roleId]);
            $oldRoleName = $roleQuery->fetchColumn();
            if (!is_string($oldRoleName) || $oldRoleName === '') {
                throw new RuntimeException('Choose a valid role.');
            }
            if ($switchToRoleId > 0) {
                $switchRoleQuery = $pdo->prepare('SELECT name FROM app_roles WHERE id=? LIMIT 1');
                $switchRoleQuery->execute([$switchToRoleId]);
                $switchRoleName = $switchRoleQuery->fetchColumn();
                if (!is_string($switchRoleName) || $switchRoleName === '' || $switchRoleName === 'Staff') {
                    throw new RuntimeException('The selected role is no longer available. Your changes were not saved.');
                }
            }
            if (in_array($oldRoleName, ['Admin', 'Manager', 'Staff', 'Accounting', 'IT Super Admin', 'Receptionist', 'Encoder', 'Pantry'], true)) {
                throw new RuntimeException('Core system roles cannot be renamed.');
            }
            if ($isManager && $roleHasProtectedAccount($pdo, (int)$roleId)) {
                throw new RuntimeException('Managers cannot rename a role assigned to a protected account.');
            }
            if ($isManager && $isPrivilegedRoleName($newRoleName)) {
                throw new RuntimeException('Managers cannot rename a role to a privileged system role.');
            }
            if ($isManager) {
                $verifyManagerRolePin('Manager Role Rename');
            } elseif (!$isItSuperAdmin) {
                $verifyAdminMutation();
            }
            if (
                $newRoleName === ''
                || mb_strlen($newRoleName, 'UTF-8') > 40
                || !preg_match('/\A[\p{L}\p{N}][\p{L}\p{N} &._-]*\z/u', $newRoleName)
            ) {
                throw new RuntimeException('Enter a role name of up to 40 letters, numbers, spaces, dots, dashes, or underscores.');
            }

            $duplicateRole = $pdo->prepare('SELECT 1 FROM app_roles WHERE name=? AND id<>? LIMIT 1');
            $duplicateRole->execute([$newRoleName, $roleId]);
            if ($duplicateRole->fetchColumn()) {
                throw new RuntimeException('That role name is already in use.');
            }

            $pdo->beginTransaction();
            $pdo->prepare('UPDATE app_roles SET name=? WHERE id=?')->execute([$newRoleName, $roleId]);
            pi_audit($pdo, 'Role Renamed', 'app_roles', (int)$roleId, [
                'old_name' => $oldRoleName,
                'new_name' => $newRoleName,
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');
            $pdo->commit();
            if ($saveQuitAction !== '') {
                header('Location: settings.php?tab=roles&role=' . (int)$roleId . '&role_save_quit=' . rawurlencode($saveQuitAction), true, 303);
                exit;
            }
            if ($switchToRoleId > 0) {
                header('Location: settings.php?tab=roles&role=' . $switchToRoleId, true, 303);
                exit;
            }
            $messages[] = "Role '{$oldRoleName}' renamed to '{$newRoleName}'. Historical transaction attribution is unchanged.";
        } elseif ($action === 'save_user') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id === 0 && (string)($_POST['confirm_user_creation'] ?? '') !== '1') {
                throw new RuntimeException('Review and confirm the new user account details before creating the account.');
            }
            if (!$isManager && !$isItSuperAdmin) $verifyAdminMutation();

            $name = trim((string)($_POST['full_name'] ?? ''));
            $username = trim((string)($_POST['username'] ?? ''));
            $roleId = (int)($_POST['role_id'] ?? 0);
            $status = (($_POST['status'] ?? 'Active') === 'Inactive') ? 'Inactive' : 'Active';

            if ($name === '' || !preg_match('/^[A-Za-z0-9_.-]{3,80}$/', $username)) {
                throw new RuntimeException('Enter a full name and valid username (3–80 letters, digits, dots, dashes, or underscores).');
            }
            $roleQ = $pdo->prepare('SELECT name FROM app_roles WHERE id=?'); $roleQ->execute([$roleId]); $roleName = $roleQ->fetchColumn();
            if (!$roleName) throw new RuntimeException('Choose a valid role.');
            if ($roleName === 'IT Super Admin') {
                throw new RuntimeException('IT Super Admin accounts can only be provisioned or transferred through the protected IT workflow.');
            }
            if ($roleName === 'Admin') {
                throw new RuntimeException('Admin accounts can only be assigned through the protected IT account workflow.');
            }
            if ($id === 0 && !in_array($roleId, $accountAssignableRoleIds, true)) {
                throw new RuntimeException('Choose a role that is currently available for account assignment.');
            }
            if ($isManager && $isPrivilegedRoleName((string)$roleName)) {
                throw new RuntimeException('Managers may only assign ordinary employee roles.');
            }

            $existing = null;
            if ($id) {
                $q = $pdo->prepare('SELECT u.id,u.full_name,u.username,u.role_id,u.status,r.name AS role_name,p.account_type FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id WHERE u.id=?');
                $q->execute([$id]);
                $existing = $q->fetch(PDO::FETCH_ASSOC);
                if (!$existing) throw new RuntimeException('User account not found.');
                if ((int)$existing['role_id'] !== $roleId && !in_array($roleId, $accountAssignableRoleIds, true)) {
                    throw new RuntimeException('Choose a role that is currently available for account assignment. The saved role was not changed.');
                }
                if (!$isItSuperAdmin && $isPrivilegedRoleName((string)$existing['role_name'])) {
                    throw new RuntimeException('Privileged system accounts cannot be edited through ordinary User Accounts management.');
                }
                if ($isManager && ($isPrivilegedRoleName((string)$existing['role_name']) || !empty($existing['account_type']))) {
                    throw new RuntimeException('Managers cannot modify privileged or protected accounts.');
                }
                if ($existing['role_name'] === 'Admin' && !$isItSuperAdmin) {
                    throw new RuntimeException('Only the designated IT Super Admin may modify a protected Admin account.');
                }
                if ($existing['role_name'] === 'Staff' && (int)$existing['role_id'] !== $roleId) {
                    throw new RuntimeException('This account has a saved role that is no longer available for new assignments. Its role was not changed. Confirm the intended replacement role before reassigning it.');
                }
                if ($id === (int)$authUser['id'] && (int)$existing['role_id'] !== $roleId) {
                    throw new RuntimeException('You cannot change your own assigned role.');
                }
                if (isset($_POST['status']) && (string)$_POST['status'] !== (string)$existing['status']) {
                    throw new RuntimeException('Account status must be changed using the separately authorized activate/deactivate action.');
                }
                $status = (string)$existing['status'];
            }

            if (!empty($existing['account_type'])) {
                throw new RuntimeException('Protected administrator accounts cannot be changed through standard user editing.');
            }
            if ($existing && $isManager && ($isPrivilegedRoleName((string)$existing['role_name']) || !empty($existing['account_type']) || $id === (int)$authUser['id'])) {
                throw new RuntimeException('Managers cannot edit protected Admin accounts or their own account here.');
            }
            if ($isManager && $isPrivilegedRoleName((string)$roleName)) {
                throw new RuntimeException('Managers may only assign eligible lower-level roles.');
            }
            if ($existing && (int)$existing['role_id'] !== $roleId) {
                auth_require_permission($pdo, 'User Accounts', 'manage_permissions');
                if ($isManager) {
                    $roleGrants = $pdo->prepare('SELECT module_name, permission_name FROM app_role_permissions WHERE role_id = ?');
                    $roleGrants->execute([$roleId]);
                    foreach ($roleGrants->fetchAll(PDO::FETCH_ASSOC) as $grant) {
                        if (!auth_user_has_permission($pdo, $authUser, (string)$grant['module_name'], (string)$grant['permission_name'])) {
                            throw new RuntimeException('Managers cannot assign a role that grants permissions they do not have themselves.');
                        }
                    }
                }
            }

            if ($existing) {
                if ($isManager && (int)$existing['role_id'] !== $roleId) {
                    $verifyManagerRolePin('Manager Account Role Assignment');
                }
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE app_users SET full_name=?,username=?,role_id=? WHERE id=?')->execute([$name,$username,$roleId,$id]);
                if (
                    $existing['full_name'] !== $name
                    || (string)$existing['username'] !== $username
                    || (int)$existing['role_id'] !== $roleId
                ) {
                    pi_audit($pdo, 'User Account Updated', 'app_users', $id, [
                        'old_full_name' => $existing['full_name'],
                        'new_full_name' => $name,
                        'old_username' => $existing['username'],
                        'new_username' => $username,
                        'old_role_id' => (int)$existing['role_id'],
                        'new_role_id' => $roleId,
                    ], $authUser['name'] . ' [' . $authUser['role'] . ']');
                }
                $pdo->commit();
                if ($id === (int)$authUser['id']) $_SESSION['user_name'] = $name;
                $messages[] = "User account '{$username}' updated successfully.";
            } else {
                $roleGrants = $pdo->prepare('SELECT module_name, permission_name FROM app_role_permissions WHERE role_id = ?');
                $roleGrants->execute([$roleId]);
                foreach ($roleGrants->fetchAll(PDO::FETCH_ASSOC) as $grant) {
                    if ($isManager && !auth_user_has_permission($pdo, $authUser, (string)$grant['module_name'], (string)$grant['permission_name'])) {
                        throw new RuntimeException('Managers cannot assign a role that grants permissions they do not have themselves.');
                    }
                }
                $password = (string)($_POST['password'] ?? '');
                $passwordConfirm = (string)($_POST['password_confirm'] ?? '');
                $passwordPolicyError = auth_password_policy_error($password);
                if ($passwordPolicyError !== null) {
                    throw new RuntimeException('New account temporary ' . strtolower($passwordPolicyError));
                }
                if ($password !== $passwordConfirm) {
                    throw new RuntimeException('Temporary password and confirm password do not match.');
                }
                if ($isManager) {
                    $verifyManagerRolePin('Manager Account Role Assignment');
                }
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $pdo->beginTransaction();
                $pdo->prepare('INSERT INTO app_users(full_name,username,password_hash,password_changed_at,role_id,status,must_change_password,failed_login_attempts) VALUES(?,?,?,NOW(),?,?,1,0)')->execute([$name,$username,$newHash,$roleId,$status]);
                $newUserId = (int)$pdo->lastInsertId();

                pi_audit($pdo, "User Created: {$username}", 'app_users', $newUserId, [
                    'username' => $username,
                    'full_name' => $name,
                    'role' => $roleName,
                    'must_change_password' => 1
                ], $authUser['name'] . ' [' . $authUser['role'] . ']');

                $pdo->commit();
                $_SESSION['user_account_toast'] = "New user account '{$username}' created successfully. The user will be required to change their temporary password upon first login.";
                header('Location: settings.php?tab=users', true, 303);
                exit;
            }
        } elseif ($action === 'toggle_status') {
            if ($isManager) throw new RuntimeException('Managers cannot activate or deactivate user accounts.');
            $id = (int)($_POST['id'] ?? 0);
            if ($id < 1 || $id === (int)$authUser['id']) {
                throw new RuntimeException('You cannot deactivate or reactivate your own account.');
            }
            $verifyAdminMutation();
            $q = $pdo->prepare('SELECT u.id, u.username, u.status, r.name AS role_name, p.account_type FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id WHERE u.id=?');
            $q->execute([$id]);
            $target = $q->fetch(PDO::FETCH_ASSOC);
            if (!$target) throw new RuntimeException('User account not found.');

            if (!empty($target['account_type']) || (!$isItSuperAdmin && $isPrivilegedRoleName((string)$target['role_name']))) {
                throw new RuntimeException('Protected administrator accounts cannot be activated or deactivated here.');
            }
            if ($target['role_name'] === 'Admin' && $target['status'] === 'Active') {
                throw new RuntimeException('An Admin account cannot be deactivated.');
            }

            $newStatus = ($target['status'] === 'Active') ? 'Inactive' : 'Active';
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE app_users SET status=?, failed_login_attempts=0, locked_until=NULL WHERE id=?")->execute([$newStatus, $id]);
            pi_audit($pdo, 'User Account Status Changed', 'app_users', $id, [
                'target_username' => $target['username'],
                'old_status' => $target['status'],
                'new_status' => $newStatus,
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');
            $pdo->commit();
            $messages[] = "User '{$target['username']}' status changed to {$newStatus}.";
        } elseif ($action === 'reset_password') {
            $submittedResetToken = (string)($_POST['reset_submission_token'] ?? '');
            $expectedResetToken = (string)($_SESSION['user_password_reset_form_token'] ?? '');
            if ($expectedResetToken === '' || $submittedResetToken === '' || !hash_equals($expectedResetToken, $submittedResetToken)) {
                throw new RuntimeException('This password reset request has already been used or expired. Reopen the reset form and try again.');
            }
            unset($_SESSION['user_password_reset_form_token']);

            $id = (int)($_POST['id'] ?? 0);
            $targetUser = $mayResetAccount($id);
            $submittedGrantToken = (string)($_POST['reset_pin_grant'] ?? '');
            $storedResetGrant = $_SESSION['user_password_reset_pin_grant'] ?? null;
            unset($_SESSION['user_password_reset_pin_grant']);
            if ($requiresAccountPin) {
                if (!is_array($storedResetGrant)
                    || $submittedGrantToken === ''
                    || !hash_equals((string)($storedResetGrant['token_hash'] ?? ''), hash('sha256', $submittedGrantToken))
                    || (int)($storedResetGrant['actor'] ?? 0) !== (int)$authUser['id']
                    || (int)($storedResetGrant['target'] ?? 0) !== $id
                    || (string)($storedResetGrant['operation'] ?? '') !== 'reset_user_password'
                    || (int)($storedResetGrant['expires'] ?? 0) <= time()) {
                    throw new RuntimeException('Security PIN verification has expired or was already used. Verify your PIN again.');
                }
            }

            $password = (string)($_POST['temporary_password'] ?? '');
            $passwordConfirm = (string)($_POST['temporary_password_confirm'] ?? '');
            $passwordPolicyError = auth_password_policy_error($password);
            if ($passwordPolicyError !== null) {
                throw new RuntimeException('Temporary ' . strtolower($passwordPolicyError));
            }
            if ($password !== $passwordConfirm) {
                throw new RuntimeException('Temporary password and confirmation do not match.');
            }

            $newHash = password_hash($password, PASSWORD_DEFAULT);
            if (!is_string($newHash)) {
                throw new RuntimeException('The temporary password could not be secured. Please try again.');
            }
            $pdo->beginTransaction();
            $updated = $pdo->prepare('UPDATE app_users SET password_hash=?, password_changed_at=NOW(), must_change_password=1, failed_login_attempts=0, locked_until=NULL WHERE id=?');
            $updated->execute([$newHash, $id]);
            if ($updated->rowCount() !== 1) {
                throw new RuntimeException('The selected account could not be updated. Reopen the reset form and try again.');
            }
            pi_audit($pdo, 'User Password Reset', 'app_users', $id, [
                'target_user_id' => $id,
                'target_role' => $targetUser['role_name'],
                'performed_by_user_id' => (int)$authUser['id'],
                'performed_by_role' => $authUser['role'],
                'result' => 'success',
                'password_change_required' => true,
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');
            $pdo->commit();
            $messages[] = "Password for '{$targetUser['username']}' was reset. The user must change it at next login.";
        } elseif ($action === 'unlock_user') {
            $verifyAdminMutation();
            $id = (int)($_POST['id'] ?? 0);
            $targetQ = $pdo->prepare('SELECT u.id, u.username, r.name AS role_name, p.account_type FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id WHERE u.id=?');
            $targetQ->execute([$id]);
            $targetUser = $targetQ->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser) {
                throw new RuntimeException('User account not found.');
            }
            if (!empty($targetUser['account_type']) || (!$isItSuperAdmin && $isPrivilegedRoleName((string)$targetUser['role_name']))) {
                throw new RuntimeException('Protected administrator accounts cannot be unlocked through standard user management.');
            }

            $pdo->prepare('UPDATE app_users SET failed_login_attempts=0, locked_until=NULL WHERE id=?')->execute([$id]);

            pi_audit($pdo, "User Account Unlocked by Admin: {$targetUser['username']}", 'app_users', $id, [
                'target_username' => $targetUser['username'],
                'target_role' => $targetUser['role_name'],
                'unlocked_by' => $authUser['username']
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');

            $messages[] = "User account '{$targetUser['username']}' has been unlocked successfully. Failed login attempts reset to 0.";
        } elseif ($action === 'delete_user') {
            if ($isManager) throw new RuntimeException('Managers cannot delete user accounts.');
            if ((string)($_POST['confirm_delete'] ?? '') !== (string)($_POST['id'] ?? '') || (int)($_POST['id'] ?? 0) <= 0) {
                throw new RuntimeException('Confirm the selected user account before deleting it.');
            }
            if ((int)$_POST['id'] === (int)$authUser['id']) {
                throw new RuntimeException('You cannot delete your own account.');
            }
            $verifyAdminMutation();
            $id = (int)($_POST['id'] ?? 0);
            $q = $pdo->prepare('SELECT u.username,r.name,p.account_type FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id WHERE u.id=?');
            $q->execute([$id]);
            $target = $q->fetch(PDO::FETCH_ASSOC);
            if (!$target) throw new RuntimeException('User account not found.');
            if (!empty($target['account_type']) || (!$isItSuperAdmin && $isPrivilegedRoleName((string)$target['name']))) {
                throw new RuntimeException('Protected administrator accounts cannot be deleted.');
            }
            $pdo->beginTransaction();
            pi_audit($pdo, 'User Account Deleted', 'app_users', $id, [
                'username' => $target['username'] ?? null,
                'role' => $target['name'],
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');
            $pdo->prepare('DELETE FROM app_users WHERE id=?')->execute([$id]);
            $pdo->commit();
            $messages[] = 'User account deleted successfully.';
        } elseif ($action === 'create_backup') {
            $result = backup_create_sql_dump($pdo, 'Manual', $authUser['name'] . ' [' . $authUser['role'] . ']', (int)$authUser['id']);
            if (!$result['success']) {
                throw new RuntimeException('Failed to generate database backup: ' . ($result['error'] ?? 'Unknown error'));
            }
            if (!empty($_POST['download_now'])) {
                header('Content-Description: File Transfer');
                header('Content-Type: application/sql');
                header('Content-Disposition: attachment; filename="' . basename($result['file_name']) . '"');
                header('Expires: 0');
                header('Cache-Control: must-revalidate');
                header('Pragma: public');
                header('Content-Length: ' . (string)$result['file_size']);
                readfile($result['file_path']);
                exit;
            }
            $msg = "Database backup '{$result['file_name']}' (" . backup_format_size($result['file_size']) . ") created and verified successfully.";
            if (!empty($result['secondary_warning'])) {
                $msg .= ' The configured secondary backup copy could not be completed; contact IT.';
            }
            $messages[] = $msg;
        } elseif ($action === 'update_backup_settings') {
            if (!$isItSuperAdmin) {
                throw new RuntimeException('Only the designated IT Super Admin may update technical backup settings.');
            }
            $autoEnabled = !empty($_POST['auto_enabled']);
            $scheduleTime = trim((string)($_POST['schedule_time'] ?? '22:00'));
            $retentionDays = max(1, min(365, (int)($_POST['retention_days'] ?? 30)));
            $secondaryDir = trim((string)($_POST['secondary_dir'] ?? ''));
            backup_update_settings($pdo, [
                'auto_enabled'   => $autoEnabled,
                'schedule_time'  => $scheduleTime,
                'retention_days' => $retentionDays,
                'secondary_dir'  => $secondaryDir,
            ], $authUser['name'] . ' [' . $authUser['role'] . ']', (int)$authUser['id']);
            $messages[] = 'Automatic daily backup settings updated successfully.';
        } elseif ($action === 'toggle_maintenance') {
            if (!$isItSuperAdmin) {
                throw new RuntimeException('Only the designated IT Super Admin may change maintenance mode.');
            }
            $enabled = (($_POST['maintenance_enabled'] ?? '') === '1') ? '1' : '0';
            $pdo->prepare("
                INSERT INTO app_security_settings (setting_key, setting_value)
                VALUES ('maintenance_mode_enabled', ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
            ")->execute([$enabled]);
            pi_audit(
                $pdo,
                $enabled === '1' ? 'Maintenance Mode Enabled' : 'Maintenance Mode Disabled',
                'app_security_settings',
                null,
                ['maintenance_mode_enabled' => $enabled],
                $authUser['name'] . ' [' . $authUser['role'] . ']'
            );
            $messages[] = $enabled === '1'
                ? 'Maintenance mode enabled. Only the designated IT Super Admin can access the application.'
                : 'Maintenance mode disabled.';
        } elseif ($action === 'verify_legacy_backups') {
            if (!$isItSuperAdmin) {
                throw new RuntimeException('Only the designated IT Super Admin may verify legacy backup metadata.');
            }
            $backfill = backup_backfill_legacy_metadata($pdo);
            pi_audit($pdo, 'Legacy Backup Metadata Verification Completed', 'database_backups', null, [
                'verified_count' => (int)$backfill['verified'],
                'unverified_count' => count($backfill['unverified']),
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');
            $messages[] = count($backfill['unverified']) === 0
                ? (int)$backfill['verified'] . ' legacy backup(s) verified successfully.'
                : (int)$backfill['verified'] . ' legacy backup(s) verified; ' . count($backfill['unverified']) . ' missing or invalid archive(s) remain unavailable for restore.';
        } elseif ($action === 'restore_backup') {
            $currentPassword = (string)($_POST['admin_password'] ?? '');
            if ($currentPassword === '') {
                throw new RuntimeException('Your current login password is required to authorize database restoration.');
            }
            if (empty($_POST['confirm_restore'])) {
                throw new RuntimeException('You must check the confirmation checkbox acknowledging that restoration replaces existing database records.');
            }

            $backupId = filter_var($_POST['existing_backup_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$backupId || $backupId < 1) {
                throw new RuntimeException('Select a verified production backup from server history.');
            }

            $stmt = $pdo->prepare("SELECT * FROM database_backups WHERE id = ? AND status = 'Successful' LIMIT 1");
            $stmt->execute([$backupId]);
            $backupRecord = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$backupRecord || (string)$backupRecord['database_name'] !== 'katunggan_accounting_production') {
                throw new RuntimeException('The selected backup is not a registered production archive.');
            }
            $restoreFilePath = backup_find_file((string)$backupRecord['file_path'], (string)$backupRecord['file_name']);
            if (!$restoreFilePath) {
                throw new RuntimeException('The selected backup archive file could not be found on the server.');
            }
            $verification = backup_verify_file(
                $restoreFilePath,
                (string)$backupRecord['database_name'],
                (string)($backupRecord['sha256'] ?? '')
            );
            if (empty($verification['valid'])) {
                throw new RuntimeException('The selected archive failed verification: ' . ($verification['reason'] ?? 'unknown verification error'));
            }

            $pinVerified = false;
            if ($isManager) {
                $pinVerified = user_security_verify_pin(
                    $pdo,
                    $authUser,
                    (string)($_POST['security_pin'] ?? ''),
                    'Database Restore PIN Verification'
                );
            }
            $restoreResult = backup_restore_sql(
                $pdo,
                $restoreFilePath,
                $currentPassword,
                $authUser,
                false,
                null,
                $pinVerified,
                $backupRecord
            );
            $messages[] = $restoreResult['message'];
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($action === 'reset_password') {
            $attemptTargetId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            try {
                pi_audit($pdo, 'User Password Reset Failed', 'app_users', $attemptTargetId && $attemptTargetId > 0 ? (int)$attemptTargetId : null, [
                    'performed_by_user_id' => (int)$authUser['id'],
                    'performed_by_role' => $authUser['role'],
                    'result' => 'failed',
                    'failure_category' => $e instanceof PDOException ? 'database_error' : 'validation_or_authorization_error',
                ], $authUser['name'] . ' [' . $authUser['role'] . ']');
            } catch (Throwable $auditError) {
                error_log('Unable to audit a failed user password reset.');
            }
        }
        if ($action === 'save_general_settings') {
            app_general_settings($pdo, true);
            app_apply_time_zone($pdo);
            if (!$generalSettingsAttemptLogged) {
                settings_audit_general_settings($pdo, $authUser, 'General Settings Update Failed', [
                    'username' => $authUser['username'],
                    'role' => $authUser['role'],
                    'reason' => $e instanceof PDOException ? 'database_error' : 'validation_or_confirmation_error',
                ]);
            }
            foreach (['business_address', 'business_contact', 'business_email'] as $key) {
                if (array_key_exists($key, $_POST)) $generalFormValues[$key] = trim((string)$_POST[$key]);
            }
            $generalSettingsSaveError = $e instanceof PDOException
                ? 'The settings could not be saved. Please review the values and try again.'
                : $e->getMessage();
            $error = '';
        } else {
            $error = $e instanceof PDOException && (string)$e->getCode() === '23000' ? 'That username is already in use.' : $e->getMessage();
            if ($action === 'save_user' && (int)($_POST['id'] ?? 0) === 0) {
                $addUserFormValues = [
                    'full_name' => trim((string)($_POST['full_name'] ?? '')),
                    'username' => trim((string)($_POST['username'] ?? '')),
                    'role_id' => (string)($_POST['role_id'] ?? ''),
                    'status' => (string)($_POST['status'] ?? 'Active'),
                ];
                $reopenAddUserAfterError = true;
            }
        }
    }
    if ($action === 'reset_password') {
        $resetPasswordSubmissionToken = bin2hex(random_bytes(32));
        $_SESSION['user_password_reset_form_token'] = $resetPasswordSubmissionToken;
    }
    $pinRow = $pdo->query("SELECT setting_value FROM app_security_settings WHERE setting_key='admin_pin_hash'")->fetchColumn();
    $pinExists = is_string($pinRow) && $pinRow !== '';
    $managerPinState = $isManager ? user_security_pin_state($pdo, (int)$authUser['id']) : null;
    $personalPinState = ($isManager || $isItSuperAdmin) ? user_security_pin_state($pdo, (int)$authUser['id']) : null;
}

$managerVisibleRoles = array_values(array_filter($roles, static function (array $role) use ($isManager, $isAdmin, $isPrivilegedRoleName, $roleHasProtectedAccount, $pdo): bool {
    if ($isManager) {
        return !$isPrivilegedRoleName((string)$role['name'])
            && !$roleHasProtectedAccount($pdo, (int)$role['id']);
    }
    if ($isAdmin && in_array(strtolower(trim((string)$role['name'])), ['it super admin', 'accounting'], true)) {
        return false;
    }
    return true;
}));
$roleDisplayPriority = ['IT Super Admin' => 0, 'Admin' => 1, 'Manager' => 2];
$roleDisplayOriginalPosition = [];
foreach ($managerVisibleRoles as $position => $role) $roleDisplayOriginalPosition[(int)$role['id']] = $position;
usort($managerVisibleRoles, static function (array $left, array $right) use ($roleDisplayPriority, $roleDisplayOriginalPosition): int {
    $leftPriority = $roleDisplayPriority[(string)$left['name']] ?? 3;
    $rightPriority = $roleDisplayPriority[(string)$right['name']] ?? 3;
    return ($leftPriority <=> $rightPriority)
        ?: (($roleDisplayOriginalPosition[(int)$left['id']] ?? 0) <=> ($roleDisplayOriginalPosition[(int)$right['id']] ?? 0));
});
$postedRoleId = in_array($action, ['rename_role', 'save_permissions'], true) ? (int)($_POST['role_id'] ?? 0) : 0;
$selectedRoleId = $postedRoleId > 0 ? $postedRoleId : (int)($_GET['role'] ?? ($managerVisibleRoles[0]['id'] ?? 0));
if (($isManager || $isAdmin) && !in_array($selectedRoleId, array_map(static fn(array $role): int => (int)$role['id'], $managerVisibleRoles), true)) {
    $selectedRoleId = (int)($managerVisibleRoles[0]['id'] ?? 0);
}
$roleStmt = $pdo->prepare('SELECT name FROM app_roles WHERE id=?'); $roleStmt->execute([$selectedRoleId]); $selectedRoleName = $roleStmt->fetchColumn() ?: '';
if ($selectedRoleName === 'Staff') {
    foreach ($roles as $role) {
        if ($role['name'] !== 'Staff') {
            $selectedRoleId = (int)$role['id'];
            $selectedRoleName = (string)$role['name'];
            break;
        }
    }
}
$selectedRoleCanEdit = $canEditRoleAccess((string)$selectedRoleName, $selectedRoleId);
$visibleRoleIds = array_values(array_unique(array_map(static fn(array $role): int => (int)$role['id'], $managerVisibleRoles)));
$roleAssignedNames = [];
if ($visibleRoleIds !== []) {
    $rolePlaceholders = implode(',', array_fill(0, count($visibleRoleIds), '?'));
    $assignedNamesQuery = $pdo->prepare("SELECT u.role_id, u.full_name, p.account_type
        FROM app_users u
        LEFT JOIN app_protected_accounts p ON p.user_id = u.id
        WHERE u.role_id IN ({$rolePlaceholders})
        ORDER BY u.full_name, u.id");
    $assignedNamesQuery->execute($visibleRoleIds);
    foreach ($assignedNamesQuery->fetchAll(PDO::FETCH_ASSOC) as $assignedUser) {
        if (!$isItSuperAdmin && (string)($assignedUser['account_type'] ?? '') === 'it_super_admin') continue;
        $roleAssignedNames[(int)$assignedUser['role_id']][] = (string)$assignedUser['full_name'];
    }
}
$ordinaryUserListingWhere = ($isAdmin || $isManager)
    ? "WHERE COALESCE(p.account_type, '') <> 'it_super_admin'"
    : '';
$users = $canViewUserAccounts
    ? $pdo->query("SELECT u.id,u.full_name,u.username,u.role_id,u.status,u.failed_login_attempts,u.locked_until,r.name AS role_name,p.account_type FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id {$ordinaryUserListingWhere} ORDER BY u.id DESC")->fetchAll(PDO::FETCH_ASSOC)
    : [];
$rolePermissionGrants = [];
if ($canManagePermissions || $canViewUserAccounts) {
    $roleGrantQuery = $pdo->query('SELECT role_id, module_name, permission_name FROM app_role_permissions');
    foreach ($roleGrantQuery->fetchAll(PDO::FETCH_ASSOC) as $grant) {
        $rolePermissionGrants[(int)$grant['role_id']][(string)$grant['module_name']][] = (string)$grant['permission_name'];
    }
}
$savedPermissions = [];
foreach ($rolePermissionGrants[$selectedRoleId] ?? [] as $module => $grants) {
    foreach ($grants as $permission) $savedPermissions[$module][$permission] = true;
}
$roleAccessStates = [];
foreach ($roles as $role) {
    $roleAccessStates[(int)$role['id']] = [];
    foreach ($rolePermissionGrants[(int)$role['id']] ?? [] as $module => $grants) {
        if ($module === 'Audit Log' || !in_array($module, $modules, true)) continue;
        foreach (array_unique($grants) as $permission) {
            if (in_array($permission, $modulePermissions[$module] ?? [], true) || array_key_exists($permission, $additionalPermissionChoices[$module] ?? [])) {
                $roleAccessStates[(int)$role['id']][$module][] = $permission;
            }
        }
    }
}
$roleEditorPermissions = $isManager ? auth_effective_permissions($pdo, $authUser) : [];
$postedRoleEditGrant = (string)($_POST['role_edit_grant'] ?? '');
$roleAccessEditorInEditMode = $action === 'save_permissions'
    && $error !== ''
    && $selectedRoleCanEdit
    && $roleEditGrantIsValid($postedRoleEditGrant, $selectedRoleId);
$roleAccessDisplayState = $roleAccessStates[$selectedRoleId] ?? [];
if ($action === 'save_permissions' && $error !== '' && $selectedRoleId > 0) {
    $roleAccessDisplayState = [];
    foreach ((array)($_POST['access'] ?? []) as $module => $grants) {
        if (!is_string($module) || !in_array($module, $modules, true) || !is_array($grants)) continue;
        foreach ($grants as $permission) {
            if (is_string($permission) && in_array($permission, $modulePermissions[$module] ?? [], true)) {
                $roleAccessDisplayState[$module][] = $permission;
            }
        }
    }
    foreach ((array)($_POST['extra_permissions'] ?? []) as $module => $grants) {
        if (!is_string($module) || !isset($additionalPermissionChoices[$module]) || !is_array($grants)) continue;
        foreach ($grants as $permission) {
            if (is_string($permission) && array_key_exists($permission, $additionalPermissionChoices[$module])) {
                $roleAccessDisplayState[$module][] = $permission;
            }
        }
    }
}
$maintenanceEnabled = (string)$pdo->query("
    SELECT setting_value FROM app_security_settings
    WHERE setting_key = 'maintenance_mode_enabled' LIMIT 1
")->fetchColumn() === '1';
$systemDiagnostics = [];
$errorLogPreview = ['status' => '', 'lines' => []];
if ($isItSuperAdmin) {
    $currentDatabase = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $tableCount = count($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    $backupDirectory = backup_get_storage_dir();
    $documentRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $backupPathReal = realpath($backupDirectory);
    $backupOutsideWebRoot = $backupPathReal !== false
        && ($documentRoot === false || strncasecmp($backupPathReal, $documentRoot . DIRECTORY_SEPARATOR, strlen($documentRoot . DIRECTORY_SEPARATOR)) !== 0);
    $systemDiagnostics = [
        ['Production database identity', $currentDatabase === 'katunggan_accounting_production' ? 'Healthy' : 'Unexpected database: ' . $currentDatabase],
        ['Database connectivity', 'Healthy'],
        ['Database tables detected', (string)$tableCount],
        ['Backup storage', is_dir($backupDirectory) && is_writable($backupDirectory) && $backupOutsideWebRoot ? 'Writable and outside web root' : 'Check storage location and permissions'],
        ['PHP version', PHP_VERSION],
        ['Maintenance mode', $maintenanceEnabled ? 'Enabled' : 'Disabled'],
    ];
    $errorLogPreview = settings_error_log_preview();
}
$itAccountAssignedAt = $canAccessBackups
    ? $pdo->query("SELECT assigned_at FROM app_protected_accounts WHERE account_type = 'it_super_admin' LIMIT 1")->fetchColumn()
    : false;
$backupSettings = $isItSuperAdmin ? backup_get_settings($pdo) : [];
$backupHistory = $canAccessBackups
    ? $pdo->query($isItSuperAdmin
        ? "SELECT * FROM database_backups WHERE database_name = 'katunggan_accounting_production' ORDER BY created_at DESC, id DESC LIMIT 50"
        : "SELECT id,backup_type,file_name,database_name,file_path,file_size,status,tables_count,records_count,created_by,created_at,verified_at,sha256 FROM database_backups WHERE database_name = 'katunggan_accounting_production' ORDER BY created_at DESC,id DESC LIMIT 50"
    )->fetchAll(PDO::FETCH_ASSOC)
    : [];
$lastSuccessfulBackup = null;
$lastAutoBackup = $isItSuperAdmin
    ? $pdo->query("SELECT * FROM database_backups WHERE backup_type = 'Automatic' ORDER BY created_at DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC)
    : null;
$availableSuccessfulBackups = [];
if ($canAccessBackups && is_string($itAccountAssignedAt) && $itAccountAssignedAt !== '') {
    $availableStmt = $pdo->prepare("
        SELECT id, file_name, database_name, sha256, file_path, file_size, created_at
        FROM database_backups
        WHERE database_name = 'katunggan_accounting_production'
          AND status = 'Successful'
          AND created_at >= ?
        ORDER BY created_at DESC
    ");
    $availableStmt->execute([$itAccountAssignedAt]);
    $availableSuccessfulBackups = $availableStmt->fetchAll(PDO::FETCH_ASSOC);
}

foreach ($backupHistory as &$backupRow) {
    $backupPath = backup_find_file((string)$backupRow['file_path'], (string)$backupRow['file_name']);
    $backupCheck = $backupPath
        ? backup_verify_file($backupPath, (string)($backupRow['database_name'] ?? ''), (string)($backupRow['sha256'] ?? ''))
        : ['valid' => false];
    $backupRow['_verified'] = !empty($backupCheck['valid']);
    $backupRow['_restore_compatible_window'] = is_string($itAccountAssignedAt)
        && (string)$backupRow['created_at'] >= $itAccountAssignedAt;
}
unset($backupRow);

$availableSuccessfulBackups = array_values(array_filter(
    $availableSuccessfulBackups,
    static function (array $backupRow): bool {
        $backupPath = backup_find_file((string)$backupRow['file_path'], (string)$backupRow['file_name']);
        if ($backupPath === null) {
            return false;
        }
        return !empty(backup_verify_file(
            $backupPath,
            (string)($backupRow['database_name'] ?? ''),
            (string)($backupRow['sha256'] ?? '')
        )['valid']);
    }
));
$lastSuccessfulBackup = $availableSuccessfulBackups[0] ?? null;

$requestedSectionParam = strtolower(trim((string)($_GET['section'] ?? $_GET['tab'] ?? '')));
if (
    !$canManagePermissions
    && (in_array($requestedSectionParam, ['roles', 'section-roles'], true) || isset($_GET['role']))
) {
    auth_deny_access($pdo, 'Access denied. You do not have permission to manage roles or permissions.');
}
if (!$isItSuperAdmin && in_array($requestedSectionParam, ['maintenance', 'section-maintenance'], true)) {
    auth_deny_access($pdo, 'Access denied. IT Maintenance is restricted to the designated IT Super Admin.');
}

$activeTab = 'profile';
if (isset($_GET['tab']) && in_array($_GET['tab'], ['general', 'profile', 'security', 'users', 'roles', 'backups', 'maintenance'], true)) {
    $activeTab = $_GET['tab'] === 'security' ? 'profile' : $_GET['tab'];
} elseif (isset($_GET['role'])) {
    $activeTab = 'roles';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postTab = (string)($_POST['tab'] ?? '');
    if (in_array($postTab, ['general', 'profile', 'security', 'users', 'roles', 'backups', 'maintenance'], true)) {
        $activeTab = $postTab === 'security' ? 'profile' : $postTab;
    } elseif ($action === 'save_general_settings') {
        $activeTab = 'general';
    } elseif (in_array($action, ['change_own_security_pin', 'change_manager_pin', 'recover_manager_pin', 'recover_admin_pin'], true)) {
        $activeTab = 'profile';
    } elseif (in_array($action, ['save_user', 'toggle_status', 'reset_password', 'delete_user'], true)) {
        $activeTab = 'users';
    } elseif ($action === 'save_permissions') {
        $activeTab = 'roles';
    } elseif ($action === 'rename_role') {
        $activeTab = 'roles';
    } elseif (in_array($action, ['create_backup', 'update_backup_settings', 'restore_backup', 'verify_legacy_backups'], true)) {
        $activeTab = 'backups';
    } elseif ($action === 'toggle_maintenance') {
        $activeTab = 'maintenance';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= app_page_title($pdo, 'Settings & User Accounts') ?></title>
    <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">
    <link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>">
    <link rel="stylesheet" href="css/collections.css?v=<?= filemtime(__DIR__ . '/css/collections.css') ?>">
    <link rel="stylesheet" href="css/profile.css?v=<?= filemtime(__DIR__ . '/css/profile.css') ?>">
    <style>
        .settings-section { background: #fff; border: 1px solid #eaedf3; border-radius: 14px; padding: 24px 28px; margin: 0 0 20px; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.03); }
        #addUserModal .modal-dialog { width: min(92vw, 780px); max-width: 780px; padding: 0; max-height: min(90vh, 820px); overflow-y: auto; box-sizing: border-box; }
        #addUserModal .modal-header { padding: 18px 28px; }
        #addUserModal .modal-body { padding: 20px 28px; overflow-x: hidden; }
        #addUserModal .form-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 20px; }
        #addUserModal .form-field { min-width: 0; }
        #addUserModal .form-field input,
        #addUserModal .form-field select,
        #addUserModal .password-field-wrapper { width: 100%; min-width: 0; box-sizing: border-box; }
        #addUserModal .password-field-wrapper input { min-width: 0; flex: 1 1 auto; }
        #addUserModal .password-toggle-btn { z-index: 4; pointer-events: auto; touch-action: manipulation; cursor: pointer; }
        #addUserModal .modal-footer { padding: 14px 28px; }
        @media (max-width: 640px) {
            #addUserModal .modal-dialog { width: calc(100vw - 24px); max-width: 780px; max-height: calc(100dvh - 24px); }
            #addUserModal .modal-header { padding: 16px 20px; }
            #addUserModal .modal-body { padding: 18px 20px; }
            #addUserModal .form-grid { grid-template-columns: minmax(0, 1fr); }
            #addUserModal .modal-footer { padding: 14px 20px; }
            #addUserModal .modal-footer .btn { flex: 1 1 auto; }
        }
        #editUserModal .modal-dialog { width: min(560px, calc(100vw - 32px)); padding: 0; max-height: min(88vh, 720px); }
        #editUserModal .modal-header { padding: 16px 20px; }
        #editUserModal .modal-body { padding: 18px 20px; }
        #editUserModal .form-grid { gap: 14px 16px; }
        #editUserModal .modal-footer { padding: 13px 20px; }
        #backupDetailsModal .modal-dialog { width: min(620px, calc(100vw - 32px)); padding: 0; max-height: min(88vh, 720px); }
        #backupDetailsModal .modal-header { padding: 16px 20px; }
        #backupDetailsModal .modal-body { padding: 16px 20px; }
        #backupDetailsModal .modal-footer { padding: 12px 20px; }
        #backupDetailsModal .backup-details-meta { gap: 10px 14px !important; margin-bottom: 12px !important; }
        #backupDetailsModal .backup-details-meta > div { min-width: 0; overflow-wrap: anywhere; }
        #resetPasswordModal .modal-dialog { width: min(480px, calc(100vw - 32px)); max-width: 480px; padding: 0; max-height: min(88vh, 760px); overflow-y: auto; }
        #resetPasswordModal .modal-header { padding: 16px 20px; }
        #resetPasswordModal .modal-body { display: grid; gap: 12px; padding: 16px 20px; }
        #resetPasswordModal .modal-body .form-field { margin: 0 !important; }
        #resetPasswordModal .modal-footer { gap: 8px; padding: 12px 20px 16px; }
        #resetPasswordPinModal .modal-dialog { width: min(380px, calc(100vw - 32px)); max-width: 380px; padding: 0; overflow-y: visible; }
        #resetPasswordPinModal .modal-header { padding: 16px 18px 12px; }
        #resetPasswordPinModal .modal-header h2 { margin-bottom: 4px; }
        #resetPasswordPinModal .modal-header p { font-size: 13px; line-height: 1.45; }
        #resetPasswordPinModal .modal-body { padding: 14px 18px 16px; }
        #resetPasswordPinModal .security-pin-digit-group { margin: 8px 0 6px; }
        #resetPasswordPinModal .security-pin-digit-group .pin-digit { height: 40px; min-height: 40px; }
        #resetPasswordPinModal .security-pin-toggle { width: 34px; height: 34px; min-height: 34px; margin: 0; padding: 7px; }
        #resetPasswordPinModal .security-pin-toggle:hover { background: #f1f5f9; color: #08306B; }
        #resetPasswordPinModal .security-pin-toggle svg { display: block; width: 18px; height: 18px; }
        #resetPasswordPinModal .security-pin-toggle svg[hidden] { display: none; }
        #resetPasswordPinModal .modal-footer { gap: 8px; padding: 12px 18px 16px; }
        #restoreBackupModal .modal-dialog { display: flex; flex-direction: column; width: min(620px, calc(100vw - 32px)); max-width: 620px; max-height: min(88vh, 720px); padding: 0; overflow: hidden; }
        #restoreBackupModal .modal-header { flex: 0 0 auto; padding: 16px 20px; }
        #restoreBackupModal .modal-header h2 { margin-bottom: 4px; }
        #restoreBackupModal .modal-header p { font-size: 13px; line-height: 1.45; }
        #restoreBackupForm { display: flex; flex: 1 1 auto; flex-direction: column; min-height: 0; }
        #restoreBackupForm .modal-body { display: grid; flex: 1 1 auto; gap: 12px; min-height: 0; overflow-y: auto; padding: 14px 20px; }
        #restoreBackupForm .form-field { min-width: 0; margin: 0 !important; }
        #restoreBackupForm .restore-warning { min-width: 0; padding: 10px 12px; border: 1px solid #fecaca; border-left: 4px solid #dc2626; border-radius: 8px; background: #fef2f2; color: #7f1d1d; }
        #restoreBackupForm .restore-warning.automatic { border-color: #bfdbfe; border-left-color: #2563eb; background: #eff6ff; color: #1e3a8a; }
        #restoreBackupForm .restore-warning strong { display: block; margin-bottom: 3px; font-size: 12px; }
        #restoreBackupForm .restore-warning p { margin: 0; font-size: 12px; line-height: 1.45; overflow-wrap: anywhere; }
        #restoreBackupForm .restore-backup-list { display: grid; gap: 7px; max-height: min(31vh, 250px); min-width: 0; overflow-x: hidden; overflow-y: auto; padding: 2px 4px 2px 2px; }
        #restoreBackupForm .restore-backup-option { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: start; gap: 8px 12px; min-width: 0; padding: 10px 12px; border: 1px solid #e2e8f0; border-radius: 8px; background: #fff; cursor: pointer; transition: border-color .15s ease, background .15s ease, box-shadow .15s ease; }
        #restoreBackupForm .restore-backup-option:hover { border-color: #94a3b8; background: #f8fafc; }
        #restoreBackupForm .restore-backup-option.is-selected { border-color: #08306B; background: #f1f5f9; box-shadow: 0 0 0 2px rgba(8, 48, 107, .1); }
        #restoreBackupForm .restore-backup-option input[type="radio"] { grid-column: 2; grid-row: 1; width: 17px; height: 17px; margin: 2px 0 0; accent-color: #08306B; }
        #restoreBackupForm .restore-backup-option-content { grid-column: 1; grid-row: 1; min-width: 0; }
        #restoreBackupForm .restore-backup-date { margin-bottom: 3px; color: #0f172a; font-size: 12px; font-weight: 700; }
        #restoreBackupForm .restore-backup-filename { margin-bottom: 5px; color: #334155; font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-size: 11px; line-height: 1.4; overflow-wrap: anywhere; word-break: break-word; }
        #restoreBackupForm .restore-backup-meta { display: flex; flex-wrap: wrap; gap: 3px 12px; color: #64748b; font-size: 11px; line-height: 1.4; }
        #restoreBackupForm .restore-backup-meta span { min-width: 0; overflow-wrap: anywhere; }
        #restoreBackupForm .restore-backup-empty { padding: 12px; border: 1px dashed #cbd5e1; border-radius: 8px; color: #64748b; font-size: 12px; }
        #restoreBackupForm .restore-password-label { display: block; margin-bottom: 5px; color: #334155; font-size: 12px; font-weight: 600; }
        #restoreBackupForm .restore-authorize-label { display: flex; align-items: flex-start; gap: 8px; min-width: 0; color: #7f1d1d; font-size: 12px; line-height: 1.4; }
        #restoreBackupForm .restore-authorize-label input { flex: 0 0 auto; margin: 2px 0 0; }
        #restoreBackupForm .modal-footer { flex: 0 0 auto; gap: 8px; padding: 12px 20px 16px; }
        @media (max-width: 520px) {
            #restoreBackupModal .modal-dialog { width: calc(100vw - 20px); max-height: 92vh; }
            #restoreBackupModal .modal-header { padding: 14px 16px; }
            #restoreBackupForm .modal-body { padding: 12px 16px; }
            #restoreBackupForm .modal-footer { flex-wrap: wrap; padding: 10px 16px 14px; }
            #restoreBackupForm .modal-footer > button { flex: 1 1 140px; }
        }
        @media (max-width: 480px) {
            #backupDetailsModal .backup-details-meta { grid-template-columns: minmax(0, 1fr) !important; }
        }
        .settings-section h2, .settings-tab-title { margin: 0 0 6px; color: #1e293b; font-size: 21px; font-weight: 700; font-family: 'Poppins', 'Segoe UI', sans-serif; letter-spacing: -0.01em; }
        .settings-form { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
        .settings-form label { display: flex; flex-direction: column; gap: 6px; color: #64748b; font-size: 13px; font-weight: 500; }
        .settings-form input, .settings-form select { min-height: 38px; padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 8px; font: inherit; color: inherit; }
        #generalSettingsForm { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); align-items: start; gap: 20px; }
        .general-settings-group { min-width: 0; padding: 18px; border: 1px solid #e8edf4; border-radius: 10px; background: #fff; }
        .general-settings-group h3 { margin: 0 0 14px; color: #1e293b; font-size: 14px; font-weight: 700; font-family: 'Poppins', 'Segoe UI', sans-serif; }
        .general-settings-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px 16px; }
        .general-settings-fields label { min-width: 0; }
        #generalSettingsForm .general-settings-fields input[readonly] { background: #f8fafc; color: #475569; cursor: default; }
        #generalSettingsForm .general-settings-fields input[name="system_name"],
        #generalSettingsForm .general-settings-fields input[name="business_name"] { background: #e9eef5; color: #334155; cursor: default; }
        #deleteAccountModal { display: none; position: fixed; inset: 0; z-index: 2300; align-items: center; justify-content: center; padding: 20px; background: rgba(15, 23, 42, .48); backdrop-filter: none; }
        #deleteAccountModal.show { display: flex; }
        #deleteAccountModal .system-confirm-card { width: min(100%, 430px); padding: 26px 28px; border: 1px solid #dbe3ec; border-radius: 14px; background: #fff; box-shadow: 0 20px 55px rgba(15, 23, 42, .22); font: 500 14px/1.55 Poppins, 'Segoe UI', Arial, sans-serif; }
        #deleteAccountModal .system-confirm-card h2 { margin: 0 0 8px; color: #0f172a; font-size: 20px; font-weight: 700; }
        #deleteAccountModal .system-confirm-card p { margin: 0; color: #475569; font-size: 14px; line-height: 1.55; }
        #deleteAccountModal .system-confirm-actions { display: flex; justify-content: flex-end; flex-wrap: wrap; gap: 10px; margin-top: 22px; }
        #deleteAccountModal .system-confirm-actions button { min-height: 40px; padding: 8px 16px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff; color: #334155; font: inherit; font-size: 13px; font-weight: 600; cursor: pointer; }
        #deleteAccountModal .system-confirm-actions .system-confirm-danger { border-color: #b91c1c; background: #b91c1c; color: #fff; }
        .general-settings-readonly-value { display: flex; min-height: 38px; align-items: center; padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc; color: #475569; font-size: 13px; font-weight: 500; }
        #generalSettingsForm .general-settings-actions { grid-column: 1 / -1; display: flex; justify-content: flex-end; align-items: center; gap: 10px; }
        #generalSettingsForm .general-settings-actions [hidden] { display: none !important; }
        #generalSettingsForm > .general-settings-group:first-of-type { grid-column: 1 / -1; }
        #generalSettingsForm > .general-settings-group:first-of-type .general-settings-fields { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        #generalSettingsForm > .general-settings-group { grid-column: 1 / -1; }
        #generalSettingsForm > .general-settings-confirm-overlay { grid-column: 1 / -1; }
        .account-security-pin-section { margin-top: 20px !important; }
        .account-security-pin-section > .profile-card-title { margin: 0 0 12px !important; }
        #account-security-pin #admin-pin-section,
        #account-security-pin #manager-pin-section { position: relative; z-index: 2; }
        #account-security-pin #admin-pin-section button,
        #account-security-pin #manager-pin-section button { position: relative; z-index: 3; pointer-events: auto; cursor: pointer; }
        .account-pin-recovery-section { margin-top: 16px; padding-top: 14px; border-top: 1px solid #eef2f7; }
        .account-pin-recovery-section .profile-card-title { margin: 0 0 6px !important; font-size: 14px !important; }
        .account-pin-recovery-section form label { display: grid; gap: 6px; max-width: 360px; margin-bottom: 10px; color: #475569; font-size: 13px; }
        @media (max-width: 760px) {
            #generalSettingsForm { grid-template-columns: minmax(0, 1fr); gap: 14px; }
            #generalSettingsForm > .general-settings-group:first-of-type { grid-column: auto; }
        }
        @media (max-width: 520px) {
            .general-settings-fields,
            #generalSettingsForm > .general-settings-group:first-of-type .general-settings-fields { grid-template-columns: minmax(0, 1fr); }
            .general-settings-group { padding: 15px; }
        }
        .settings-table-wrap { overflow-x: auto; }
        .settings-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .settings-table th, .settings-table td { padding: 12px 14px; border-bottom: 1px solid #f1f5f9; text-align: left; }
        .settings-table th { white-space: nowrap; font-size: 12px; font-weight: 600; color: #64748b; background: #f8fafc; text-transform: uppercase; letter-spacing: 0.03em; border-bottom: 1px solid #e2e8f0; }
        #section-roles .role-access-card { box-sizing: border-box; background: #fff; border: 1px solid #eaedf3; border-radius: 14px; padding: 24px 28px; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.03); font-family: Poppins, 'Segoe UI', sans-serif; }
        #section-roles .role-access-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 18px; flex-wrap: wrap; margin-bottom: 18px; }
        #section-roles .role-access-heading h2 { margin: 0 0 5px; color: #1e293b; font-size: 16px; font-weight: 700; }
        #section-roles .role-access-heading p { margin: 0; color: #64748b; font-size: 13px; line-height: 1.5; }
        #section-roles .role-access-pills { display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: 7px; }
        #section-roles .role-access-pill { border: 1px solid #e2e8f0; border-radius: 9999px; padding: 6px 14px; background: #fff; color: #475569; font: 400 12.5px/1.35 Poppins, 'Segoe UI', sans-serif; cursor: pointer; transition: background .15s ease, border-color .15s ease, color .15s ease; }
        #section-roles .role-access-pill { display: flex; flex-direction: column; align-items: flex-start; gap: 2px; max-width: 260px; text-align: left; }
        #section-roles .role-access-pill small { max-width: 100%; color: #64748b; font: 400 10.5px/1.35 Poppins, 'Segoe UI', sans-serif; overflow-wrap: anywhere; }
        #section-roles .role-access-pill[aria-selected="true"] small { color: #dbeafe; }
        #section-roles .role-access-pill:hover { border-color: #cbd5e1; background: #f8fafc; }
        #section-roles .role-access-pill[aria-selected="true"] { background: #08306b; border-color: #08306b; color: #fff; font-weight: 600; }
        #section-roles .role-access-pill:focus-visible, #section-roles .role-access-check:focus-visible { outline: 3px solid rgba(8, 48, 107, .22); outline-offset: 2px; }
        #section-roles .role-access-rename { display: flex; align-items: flex-end; gap: 9px; flex-wrap: wrap; margin: 0 0 16px; }
        #section-roles .role-access-rename[hidden], #section-roles [data-role-panel][hidden] { display: none !important; }
        #section-roles .role-access-rename label { display: flex; flex-direction: column; gap: 5px; color: #64748b; font-size: 12px; font-weight: 500; }
        #section-roles .role-access-rename input { box-sizing: border-box; min-height: 36px; min-width: min(280px, 70vw); padding: 7px 11px; border: 1px solid #e2e8f0; border-radius: 8px; color: #1e293b; font: inherit; }
        #section-roles .role-access-table-wrap { overflow-x: auto; }
        #section-roles .role-access-table { width: 100%; min-width: 740px; border-collapse: collapse; font-size: 13px; }
        #section-roles .role-access-table th { padding: 10px 8px; border-bottom: 1px solid #e2e8f0; color: #64748b; background: #fff; font-size: 11.5px; font-weight: 600; text-align: center; text-transform: uppercase; letter-spacing: .035em; white-space: nowrap; }
        #section-roles .role-access-table th:first-child { width: 34%; text-align: left; }
        #section-roles .role-access-table td { padding: 11px 8px; border-bottom: 1px solid #f1f5f9; color: #1e293b; text-align: center; vertical-align: middle; }
        #section-roles .role-access-table td:first-child { width: 34%; text-align: left; font-weight: 600; }
        #section-roles .role-access-table tbody tr:hover > td { background: #f8fafc; }
        #section-roles .role-access-table .role-extra-row td { padding-top: 7px; padding-bottom: 9px; }
        #section-roles .role-access-table .role-extra-row:hover > td { background: #fff; }
        #section-roles .role-access-check { width: 17px; height: 17px; margin: 0; accent-color: #08306b; cursor: pointer; vertical-align: middle; }
        #section-roles .role-extra-controls { display: flex; align-items: center; flex-wrap: wrap; gap: 7px 16px; }
        #section-roles .role-extra-controls > span { color: #64748b; font-size: 11.5px; font-weight: 600; }
        #section-roles .role-extra-controls label { display: inline-flex; align-items: center; gap: 6px; color: #475569; font-size: 12px; font-weight: 400; cursor: pointer; }
        #section-roles .role-access-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 18px; padding-top: 14px; border-top: 1px solid #eef2f7; }
        #section-roles .role-access-edit, #section-roles .role-access-cancel { min-height: 36px; padding: 7px 16px; border: 1px solid #e2e8f0; border-radius: 8px; background: #fff; color: #475569; font: 500 13px Poppins, 'Segoe UI', sans-serif; cursor: pointer; }
        #section-roles .role-access-edit:hover, #section-roles .role-access-cancel:hover { background: #f8fafc; }
        #section-roles .role-access-reset { min-height: 36px; padding: 7px 16px; border: 1px solid #e2e8f0; border-radius: 8px; background: #fff; color: #475569; font: 500 13px Poppins, 'Segoe UI', sans-serif; cursor: pointer; }
        #section-roles .role-access-reset:hover { background: #f8fafc; }
        #section-roles .role-access-save { min-height: 36px; padding: 8px 18px; border: 0; border-radius: 8px; background: #08306b; color: #fff; font: 600 13px Poppins, 'Segoe UI', sans-serif; cursor: pointer; }
        #section-roles .role-access-save:hover { background: #06234f; }
        #section-roles .role-access-save:disabled, #section-roles .role-access-reset:disabled { opacity: .65; cursor: wait; }
        #section-roles .role-access-unsaved { margin: 10px 0 0; color: #a16207; font-size: 12px; }
        #section-roles .role-access-restricted { display: flex; align-items: flex-start; gap: 13px; margin: 0 0 16px; padding: 18px 20px; border: 1px solid #dbe3ed; border-radius: 12px; background: #f8fafc; color: #334155; }
        #section-roles #rolePermissionEditor[hidden], #section-roles [data-role-restricted][hidden], #section-roles .role-access-actions [hidden] { display: none !important; }
        #section-roles .role-access-restricted-icon { flex: 0 0 38px; width: 38px; height: 38px; display: grid; place-items: center; border-radius: 10px; background: #e8eef7; color: #08306b; }
        #section-roles .role-access-restricted h3 { margin: 0 0 4px; color: #0f172a; font-size: 14px; font-weight: 700; }
        #section-roles .role-access-restricted p { margin: 0; color: #64748b; font-size: 13px; line-height: 1.5; }
        #rolePermissionPinModal .general-settings-confirm-dialog { width: min(100%, 420px); }
        #rolePermissionPinModal input { width: 100%; box-sizing: border-box; }
        @media (max-width: 700px) { #section-roles .role-access-card { padding: 18px 16px; } #section-roles .role-access-pills { justify-content: flex-start; } }
        .settings-notice { padding: 12px 16px; margin-bottom: 16px; border-radius: 10px; background: #ecfdf5; color: #166534; border: 1px solid #bbf7d0; font-size: 13px; }
        .settings-error { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
        .settings-small { font-size: 13px; color: #64748b; margin: 0 0 18px; line-height: 1.5; }
        .settings-toolbar { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 18px; }
        .settings-inline { display: inline-flex; align-items: center; gap: 8px; }
        .settings-row-actions { display: flex; gap: 6px; align-items: center; justify-content: flex-end; flex-wrap: wrap; }
        .btn.btn-sm { min-height: 30px; padding: 4px 10px; font-size: 12px; }
        .role-badge { display: inline-flex; align-items: center; padding: 2px 8px; border-radius: 12px; font-size: 11px; font-weight: 600; }
        .role-badge.role-admin { background: #ede9fe; color: #6d28d9; }
        .role-badge.role-manager { background: #fef3c7; color: #b45309; }
        .role-badge.role-staff { background: #e0f2fe; color: #0369a1; }
        .role-badge.role-accounting { background: #dcfce7; color: #15803d; }
        .pin-overlay { position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55); backdrop-filter: blur(3px); display: none; align-items: center; justify-content: center; padding: 16px; z-index: 1300; }
        .pin-overlay.open { display: flex; }
        .pin-dialog { background: #fff; border-radius: 14px; padding: 24px; width: min(100%, 420px); box-shadow: 0 25px 60px rgba(0,0,0,0.25); border: 1px solid #eaedf3; }
        .pin-verification-dialog { width: min(100%, 500px); box-sizing: border-box; text-align: center; }
        :is(.pin-verification-dialog, .admin-pin-change, .security-pin-digit-group) .pin-digit-row { display: flex; justify-content: center; gap: clamp(5px, 1vw, 8px); margin: 12px auto; }
        :is(.pin-verification-dialog, .admin-pin-change, .security-pin-digit-group) .pin-digit { flex: 0 1 38px; width: clamp(34px, 8vw, 42px); min-width: 0; height: 44px; min-height: 44px; padding: 0; border: 1.5px solid #cbd5e1; border-radius: 8px; background: #fff; color: #0f172a; font-size: 20px; font-weight: 700; letter-spacing: 0; text-align: center; }
        :is(.pin-verification-dialog, .admin-pin-change, .security-pin-digit-group) .pin-digit:focus { outline: none; border-color: #08306B; box-shadow: 0 0 0 3px rgba(8, 48, 107, 0.15); }
        .security-pin-digit-group { display: flex; justify-content: center; gap: 8px; margin: 12px 0; }
        .security-pin-label { display: block; color: #334155; font-size: 13px; font-weight: 600; }
        .security-pin-entry { position: relative; display: flex; align-items: center; width: 100%; min-width: 0; }
        .security-pin-entry .security-pin-digit-group { box-sizing: border-box; width: 100%; min-width: 0; padding-right: 42px; }
        .security-pin-toggle { position: absolute; top: 50%; right: 2px; z-index: 2; display: inline-flex; align-items: center; justify-content: center; width: 34px; height: 34px; min-width: 34px; padding: 7px; margin: 0; transform: translateY(-50%); border: 0; border-radius: 7px; background: transparent; color: #64748b; cursor: pointer; line-height: 1; touch-action: manipulation; }
        .security-pin-toggle:hover { background: #f1f5f9; color: #08306B; }
        .security-pin-toggle:focus-visible { outline: 2px solid #08306B; outline-offset: 1px; }
        .security-pin-toggle svg { display: block; width: 19px; height: 19px; flex: 0 0 auto; }
        .security-pin-toggle svg[hidden] { display: none; }
        .pin-verification-dialog .pin-dialog-actions { justify-content: center; }
        .pin-dialog h2 { margin: 0 0 6px; color: #1e293b; font-size: 18px; font-weight: 700; font-family: 'Poppins', 'Segoe UI', sans-serif; }
        .pin-dialog p { color: #64748b; margin: 0 0 16px; font-size: 13px; line-height: 1.5; }
        .pin-dialog input { width: 100%; box-sizing: border-box; min-height: 42px; font-size: 18px; letter-spacing: 0.25em; text-align: center; font-weight: bold; padding: 8px; border: 1.5px solid #e2e8f0; border-radius: 8px; }
        .pin-dialog-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 20px; }
        .general-settings-confirm-overlay { position: fixed; inset: 0; z-index: 1400; display: none; align-items: center; justify-content: center; padding: 18px; background: rgba(15, 23, 42, .48); }
        .general-settings-confirm-overlay.open { display: flex; }
        .general-settings-confirm-dialog { width: min(100%, 540px); max-height: min(90vh, 720px); overflow-y: auto; padding: 24px; border: 1px solid #dbe3ef; border-radius: 14px; background: #fff; box-shadow: 0 24px 64px rgba(15, 23, 42, .24); }
        #confirmAddUserModal .confirm-user-modal-header { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 6px; }
        #confirmAddUserModal .confirm-user-modal-title { display: flex; min-width: 0; align-items: center; gap: 10px; }
        #confirmAddUserModal .confirm-user-modal-title h2 { margin: 0; }
        #confirmAddUserModal .confirm-user-back, #confirmAddUserModal .confirm-user-close { display: inline-flex; flex: 0 0 36px; align-items: center; justify-content: center; width: 36px; height: 36px; padding: 0; border: 1px solid #e2e8f0; border-radius: 9px; background: #fff; color: #08306B; cursor: pointer; transition: background .15s ease, border-color .15s ease; }
        #confirmAddUserModal .confirm-user-back:hover, #confirmAddUserModal .confirm-user-close:hover { border-color: #cbd5e1; background: #f8fafc; }
        #confirmAddUserModal .confirm-user-back svg { width: 18px; height: 18px; }
        #confirmAddUserModal .confirm-user-close { color: #64748b; font-size: 22px; line-height: 1; }
        #confirmAddUserModal #confirmAddUserDescription { margin: 0 0 14px; }
        #confirmAddUserModal .general-settings-confirm-actions { margin-top: 14px; }
        .general-settings-confirm-dialog h2 { margin: 0 0 6px; color: #08306B; font-size: 20px; }
        .general-settings-confirm-dialog > p { margin: 0 0 16px; color: #64748b; font-size: 13px; line-height: 1.5; }
        .general-settings-change-list { display: grid; gap: 10px; max-height: 240px; overflow-y: auto; margin: 0 0 18px; }
        .general-settings-change { padding: 10px 12px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc; font-size: 12.5px; }
        .general-settings-change strong { display: block; margin-bottom: 4px; color: #0f172a; }
        .general-settings-change-values { display: grid; gap: 3px; color: #475569; overflow-wrap: anywhere; }
        .general-settings-password-label { display: block; margin-bottom: 6px; color: #334155; font-size: 13px; font-weight: 600; }
        #generalSettingsCurrentPassword { width: 100%; min-height: 42px; box-sizing: border-box; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font: inherit; }
        #generalSettingsCurrentPassword:focus { outline: 2px solid rgba(8, 48, 107, .2); border-color: #08306B; }
        .general-settings-confirm-error { padding: 9px 11px; border: 1px solid #fecaca; border-radius: 8px; background: #fef2f2; }
        .general-settings-saving-note { margin: 12px 0 0 !important; color: #08306B !important; }
        .general-settings-confirm-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 18px; }
        .general-settings-confirm-actions button { display: inline-flex; align-items: center; justify-content: center; gap: 9px; }
        .general-settings-save-spinner { width: 14px; height: 14px; border: 2px solid rgba(255,255,255,.45); border-top-color: #fff; border-radius: 50%; animation: general-settings-spin .7s linear infinite; }
        @keyframes general-settings-spin { to { transform: rotate(360deg); } }
        .general-settings-toast { position: fixed; z-index: 1500; top: 20px; right: 20px; max-width: min(420px, calc(100vw - 40px)); padding: 13px 18px; border: 1px solid #cbd8eb; border-left: 4px solid #08306B; border-radius: 9px; background: #fff; color: #08306B; box-shadow: 0 8px 24px rgba(15, 23, 42, .14); font-size: 13px; font-weight: 600; pointer-events: none; animation: general-settings-toast-in .16s ease-out; }
        @keyframes general-settings-toast-in { from { opacity: 0; transform: translateY(-5px); } to { opacity: 1; transform: translateY(0); } }
        @media (max-width: 560px) { .general-settings-toast { top: 12px; right: 12px; } .general-settings-confirm-dialog { padding: 19px; } .general-settings-confirm-actions { flex-direction: column-reverse; } .general-settings-confirm-actions button { width: 100%; } }
        .settings-extra-permissions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 9px; padding: 9px 10px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; }
        .settings-extra-permissions > span { width: 100%; color: #64748b; font-size: 11px; font-weight: 600; }
        .settings-extra-permissions label { display: inline-flex; align-items: center; gap: 5px; color: #334155; font-size: 11px; font-weight: 400; cursor: pointer; }
        .settings-extra-permissions input { width: 14px; height: 14px; margin: 0; }
        #admin-pin-section .btn-primary, .admin-pin-change .btn-primary {
            background: #08306B; color: white; font-family: Poppins, sans-serif;
        }
        .admin-pin-change .modal-dialog { width: min(100%, 480px); max-width: 480px; max-height: min(90dvh, 640px); overflow: auto; padding: 0; background: white; font-family: Poppins, sans-serif; }
        .admin-pin-change form { position: relative; min-width: 0; }
        .admin-pin-change .modal-header { padding: 16px 20px; }
        .admin-pin-change .modal-body { display: grid; gap: 13px; padding: 16px 20px; }
        .admin-pin-change .modal-footer { padding: 12px 20px 16px; }
        .admin-pin-change label { display: grid; min-width: 0; gap: 6px; margin: 0; font-size: 13px; font-weight: 600; color: #08306B; }
        .admin-pin-change .modal-footer button { position: relative; z-index: 2; pointer-events: auto; }
        #managerPinChangeModal .modal-dialog { width: min(480px, calc(100vw - 32px)); max-width: 480px; padding: 0; overflow: hidden; border: 1px solid #e2e8f0; border-radius: 14px; background: #fff; box-shadow: 0 20px 55px rgba(15, 23, 42, .18); }
        #managerPinChangeModal .modal-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; padding: 22px 28px 18px; border-bottom: 1px solid #e2e8f0; }
        #managerPinChangeModal .personal-pin-heading { display: flex; align-items: flex-start; gap: 11px; min-width: 0; }
        #managerPinChangeModal .personal-pin-heading > svg { flex: 0 0 20px; width: 20px; height: 20px; margin-top: 2px; color: #0b2545; }
        #managerPinChangeModal .modal-header h2 { margin: 0; color: #0f172a; font-size: 17px; font-weight: 700; }
        #managerPinChangeModal .modal-header p { margin: 5px 0 0; color: #64748b; font-size: 12px; line-height: 1.5; }
        #managerPinChangeModal .modal-body { display: grid; gap: 17px; padding: 22px 28px; }
        #managerPinChangeModal .modal-body label { display: grid; gap: 7px; min-width: 0; margin: 0; color: #334155; font-size: 13px; font-weight: 600; }
        #managerPinChangeModal .pin-label-help { color: #64748b; font-size: 11px; font-weight: 400; }
        #managerPinChangeModal .password-field-wrapper { position: relative; display: flex; align-items: center; width: 100%; min-width: 0; }
        #managerPinChangeModal .password-field-wrapper input { width: 100%; min-width: 0; height: 46px; box-sizing: border-box; padding: 10px 46px 10px 13px; border: 1px solid #cbd5e1; border-radius: 9px; color: #0f172a; font: inherit; font-size: 14px; }
        #managerPinChangeModal .password-field-wrapper input:focus { outline: none; border-color: #0b2545; box-shadow: 0 0 0 3px rgba(11, 37, 69, .12); }
        #managerPinChangeModal .password-toggle-btn { position: absolute; z-index: 2; top: 50%; right: 8px; transform: translateY(-50%); display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; padding: 5px; border: 0; border-radius: 6px; background: transparent; color: #64748b; cursor: pointer; touch-action: manipulation; }
        #managerPinChangeModal .password-toggle-btn:hover { background: #f1f5f9; color: #0b2545; }
        #managerPinChangeModal .password-toggle-btn svg { display: block; width: 19px; height: 19px; }
        #managerPinChangeModal .modal-footer { display: flex; justify-content: flex-end; align-items: center; gap: 12px; padding: 16px 28px 20px; border-top: 1px solid #e2e8f0; }
        #managerPinChangeModal .modal-footer .btn-primary { background: #0b2545; color: #fff; white-space: nowrap; }
        #managerPinChangeModal .modal-footer .btn-secondary { border: 1px solid #cbd5e1; background: #fff; color: #334155; white-space: nowrap; }
        @media (max-width: 520px) {
            #managerPinChangeModal .modal-dialog { width: calc(100vw - 24px); max-height: calc(100dvh - 24px); overflow-y: auto; }
            #managerPinChangeModal .modal-header, #managerPinChangeModal .modal-body { padding-left: 20px; padding-right: 20px; }
            #managerPinChangeModal .modal-footer { padding-left: 20px; padding-right: 20px; }
        }
        @media (max-width: 520px) {
            .admin-pin-change { padding: 12px; }
            .admin-pin-change .modal-dialog { width: 100%; max-height: calc(100dvh - 24px); }
            .admin-pin-change .modal-header, .admin-pin-change .modal-body { padding-left: 16px; padding-right: 16px; }
            .admin-pin-change .modal-footer { padding-left: 16px; padding-right: 16px; }
        }
    </style>
</head>
<body class="settings-page" data-initial-section="section-<?= settings_h($activeTab) ?>">
<div class="page-layout">
    <?php require __DIR__ . '/../app/sidebar.php'; ?>

    <main class="main-content settings-main-content">
        <?php require __DIR__ . '/../app/header.php'; ?>

        <div class="settings-wrap">
            <div class="settings-layout">
                <!-- Left Navigation Sidebar -->
                <aside class="settings-nav-sidebar">
                    <h2 class="settings-nav-title">Account Settings</h2>
                    <div class="settings-nav-accent-line"></div>
                    <nav class="settings-nav-list" aria-label="Settings navigation">
                        <a href="#section-profile" class="settings-nav-link <?= $activeTab === 'profile' ? 'active' : '' ?>" data-nav-target="section-profile" <?= $activeTab === 'profile' ? 'aria-current="page"' : '' ?>>
                        Account
                        </a>
                        <?php if (auth_user_can($pdo, 'Settings', 'view')): ?>
                            <a href="#section-general" class="settings-nav-link <?= $activeTab === 'general' ? 'active' : '' ?>" data-nav-target="section-general" <?= $activeTab === 'general' ? 'aria-current="page"' : '' ?>>
                                General Settings
                            </a>
                        <?php endif; ?>
                        <?php if ($canViewUserAccounts): ?>
                            <a href="#section-users" class="settings-nav-link <?= $activeTab === 'users' ? 'active' : '' ?>" data-nav-target="section-users" <?= $activeTab === 'users' ? 'aria-current="page"' : '' ?>>
                                User Accounts
                            </a>
                        <?php endif; ?>
                        <?php if ($canManagePermissions): ?>
                            <a href="#section-roles" class="settings-nav-link <?= $activeTab === 'roles' ? 'active' : '' ?>" data-nav-target="section-roles" <?= $activeTab === 'roles' ? 'aria-current="page"' : '' ?>>
                                Roles &amp; Permissions
                            </a>
                        <?php endif; ?>
                        <?php if ($canAccessBackups): ?>
                            <a href="#section-backups" class="settings-nav-link <?= $activeTab === 'backups' ? 'active' : '' ?>" data-nav-target="section-backups" <?= $activeTab === 'backups' ? 'aria-current="page"' : '' ?>>
                                Database Backup
                            </a>
                        <?php endif; ?>
                        <?php if ($isItSuperAdmin): ?>
                            <a href="#section-maintenance" class="settings-nav-link <?= $activeTab === 'maintenance' ? 'active' : '' ?>" data-nav-target="section-maintenance" <?= $activeTab === 'maintenance' ? 'aria-current="page"' : '' ?>>
                                IT Maintenance
                            </a>
                        <?php endif; ?>
                    </nav>
                </aside>

                <!-- Right Content Area -->
                <div class="settings-content-area">
                    <?php if ($generalSettingsToast !== ''): ?>
                        <div class="general-settings-toast" id="generalSettingsToast" role="status" aria-live="polite"><?= settings_h($generalSettingsToast) ?></div>
                    <?php endif; ?>
                    <?php if ($userAccountToast !== ''): ?>
                        <div class="general-settings-toast" id="userAccountToast" role="status" aria-live="polite"><?= settings_h($userAccountToast) ?></div>
                    <?php endif; ?>
                    <?php foreach ($messages as $msg): ?>
                        <div class="settings-notice" role="status"><?= settings_h($msg) ?></div>
                    <?php endforeach; ?>

                    <?php if ($error): ?>
                        <!-- Pop-up Alert Modal (displayed for invalid Admin PIN or action errors) -->
                        <div class="pin-overlay open" id="settingsErrorOverlay" role="dialog" aria-modal="true" aria-labelledby="settingsErrorTitle">
                            <div class="pin-dialog" style="text-align: center; max-width: 440px;">
                                <div style="width: 54px; height: 54px; border-radius: 50%; background: #fef2f2; color: #dc2626; display: flex; align-items: center; justify-content: center; margin: 0 auto 16px; box-shadow: 0 0 0 8px #fee2e2;">
                                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 26px; height: 26px;">
                                        <path d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"></path>
                                    </svg>
                                </div>
                                <h2 id="settingsErrorTitle" style="color: #0f172a; margin-bottom: 8px;">
                                    <?= stripos($error, 'PIN') !== false
                                        ? (($isManager || $isItSuperAdmin) ? 'Security PIN Verification Failed' : 'Admin Security PIN Invalid')
                                        : 'Action Notice' ?>
                                </h2>
                                <p id="settingsErrorMessage" class="validation-note">
                                    <?= settings_h($error) ?>
                                </p>
                                <div class="pin-dialog-actions" style="justify-content: center;">
                                    <button type="button" class="btn btn-primary" id="settingsErrorCloseBtn" style="min-width: 150px;">
                                        <?= (stripos($error, 'Current Admin PIN') !== false || ($isManager && stripos($error, 'PIN') !== false))
                                            ? 'Try Again'
                                            : 'OK, Got It' ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Section 1: Account -->
                    <section class="settings-page-section" id="section-profile" <?= $activeTab !== 'profile' ? 'hidden' : '' ?>>
                        <?php require __DIR__ . '/../app/account_section.php'; ?>
                        <?php if ($canChangeAdminPin || $isItSuperAdmin || $isManager): ?>
                            <div class="settings-section account-security-pin-section" id="account-security-pin">
                                <h3 class="profile-card-title">Security &amp; PIN</h3>
                                <?php if ($canChangeAdminPin): ?>
                                    <div id="admin-pin-section">
                                        <button type="button" class="btn btn-primary" id="changeAdminPin">Change Admin Security PIN</button>
                                    </div>
                                <?php endif; ?>
                                <?php if ($isManager || $isItSuperAdmin): ?>
                                    <div id="manager-pin-section">
                                        <p class="settings-small"><?= $personalPinState === null
                                            ? 'Set your personal Security PIN. It must contain exactly 4 digits.'
                                            : 'Your Security PIN must contain exactly 4 digits.' ?></p>
                                        <button type="button" class="btn btn-primary" id="changeManagerPin" data-open-modal="managerPinChangeModal">Change Security PIN</button>
                                    </div>
                                <?php endif; ?>
                                <?php if ($isItSuperAdmin): ?>
                                    <div id="admin-pin-recovery" class="account-pin-recovery-section">
                                        <h4 class="profile-card-title">Admin Security PIN Recovery</h4>
                                        <p class="settings-small">Issue a random one-time PIN for the shared Admin Security PIN. The Business Administrator must change it before protected account actions can continue.</p>
                                        <form method="post" data-system-confirm="Invalidate the current shared Admin Security PIN and issue a one-time recovery PIN?">
                                            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                            <input type="hidden" name="action" value="recover_admin_pin">
                                            <button class="btn btn-secondary" type="submit">Issue One-Time Admin PIN</button>
                                        </form>
                                    </div>
                                    <div id="manager-pin-recovery" class="account-pin-recovery-section">
                                        <h4 class="profile-card-title">Manager Security PIN Recovery</h4>
                                        <p class="settings-small">Provision or recover an active Manager's PIN. The one-time PIN is shown only in this IT-only session and must be changed on first use.</p>
                                        <form method="post" data-system-confirm="Issue a new one-time PIN and invalidate the selected Manager's current PIN?">
                                            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                            <input type="hidden" name="action" value="recover_manager_pin">
                                            <label>
                                                Manager account
                                                <select name="target_user_id" required>
                                                    <?php foreach ($pdo->query("SELECT u.id, u.full_name FROM app_users u JOIN app_roles r ON r.id=u.role_id WHERE r.name='Manager' AND u.status='Active' ORDER BY u.full_name")->fetchAll(PDO::FETCH_ASSOC) as $managerAccount): ?>
                                                        <option value="<?= (int)$managerAccount['id'] ?>"><?= settings_h($managerAccount['full_name']) ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </label>
                                            <button class="btn btn-secondary" type="submit">Issue One-Time PIN</button>
                                        </form>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </section>

                    <?php if (auth_user_can($pdo, 'Settings', 'view')): ?>
                    <section class="settings-page-section" id="section-general" <?= $activeTab !== 'general' ? 'hidden' : '' ?>>
                        <h2 class="settings-tab-title">General Settings</h2>
                        <p class="settings-small">Manage business contact information and review the system's regional display settings.</p>
                        <?php
                            $generalSettingsReady = count(array_intersect(app_general_setting_keys(), array_keys($generalSettings))) === count(app_general_setting_keys());
                            $generalValue = static fn(string $key): string => (string)($generalFormValues[$key] ?? '');
                            $generalOriginalValue = static fn(string $key): string => (string)($generalSettings[$key] ?? '');
                            $generalDateFormatLabels = ['m-d-Y' => 'MM-DD-YYYY', 'd-m-Y' => 'DD-MM-YYYY', 'Y-m-d' => 'YYYY-MM-DD', 'm/d/Y' => 'MM/DD/YYYY', 'd/m/Y' => 'DD/MM/YYYY'];
                            $generalCurrencySymbols = app_currency_symbols();
                            $generalEditingOnLoad = $generalSettingsSaveError !== '';
                        ?>
                        <?php if (!$generalSettingsReady): ?>
                            <div class="settings-notice settings-error" role="alert">General Settings are not initialized in the database. Apply <code>database/migrations/20261231_general_application_settings.sql</code> to load the initial values.</div>
                        <?php endif; ?>
                        <div class="settings-section">
                            <?php if ($generalSettingsSaveError !== ''): ?>
                                <div class="settings-notice settings-error general-settings-save-error" role="alert"><span class="validation-note"><?= settings_h($generalSettingsSaveError) ?></span></div>
                            <?php endif; ?>
                            <form method="post" id="generalSettingsForm" class="settings-form" style="align-items: stretch;" data-editing="<?= $generalEditingOnLoad ? '1' : '0' ?>" data-reopen-confirmation="<?= $generalSettingsSaveError !== '' ? '1' : '0' ?>">
                                <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                <input type="hidden" name="action" value="save_general_settings">
                                <input type="hidden" name="tab" value="general">
                                <input type="hidden" name="confirm_general_settings" id="confirmGeneralSettingsInput" value="0">
                                <div class="general-settings-group">
                                    <h3>Business Information</h3>
                                    <div class="general-settings-fields">
                                <label>System Name<input name="system_name" maxlength="120" required value="<?= settings_h($generalValue('system_name')) ?>" data-original="<?= settings_h($generalOriginalValue('system_name')) ?>" readonly></label>
                                <label>Business / Resort Name<input name="business_name" maxlength="150" required value="<?= settings_h($generalValue('business_name')) ?>" data-original="<?= settings_h($generalOriginalValue('business_name')) ?>" readonly></label>
                                <label>Business Address<input name="business_address" data-general-editable maxlength="200" value="<?= settings_h($generalValue('business_address')) ?>" data-original="<?= settings_h($generalOriginalValue('business_address')) ?>" readonly></label>
                                <label>Contact Number<input name="business_contact" data-general-editable maxlength="80" value="<?= settings_h($generalValue('business_contact')) ?>" data-original="<?= settings_h($generalOriginalValue('business_contact')) ?>" readonly></label>
                                <label>Email Address<input name="business_email" data-general-editable type="email" maxlength="150" value="<?= settings_h($generalValue('business_email')) ?>" data-original="<?= settings_h($generalOriginalValue('business_email')) ?>" readonly></label>
                                    </div>
                                </div>
                                <?php if ($canEditGeneralSettings): ?>
                                    <div class="general-settings-actions">
                                        <button class="btn btn-secondary" type="button" id="editGeneralSettingsBtn" <?= $generalEditingOnLoad ? 'hidden' : '' ?>>Edit</button>
                                        <button class="btn btn-secondary" type="button" id="cancelGeneralSettingsEditBtn" <?= $generalEditingOnLoad ? '' : 'hidden' ?>>Cancel</button>
                                        <button class="btn btn-primary" type="submit" id="openGeneralSettingsConfirmationBtn" <?= $generalEditingOnLoad ? '' : 'hidden' ?>>Save</button>
                                    </div>
                                    <div class="general-settings-confirm-overlay" id="generalSettingsConfirmModal" role="dialog" aria-modal="true" aria-labelledby="generalSettingsConfirmTitle" hidden>
                                        <div class="general-settings-confirm-dialog">
                                            <h2 id="generalSettingsConfirmTitle">Confirm Changes</h2>
                                            <p>Review and authorize these system-wide configuration changes.</p>
                                            <div class="general-settings-change-list" id="generalSettingsChangeList"></div>
                                            <label class="general-settings-password-label" for="generalSettingsCurrentPassword">Current Password</label>
                                            <input type="password" name="current_password" id="generalSettingsCurrentPassword" autocomplete="current-password">
                                            <div class="validation-note general-settings-confirm-error" id="generalSettingsConfirmError" role="alert" <?= $generalSettingsSaveError === '' ? 'hidden' : '' ?>><?= settings_h($generalSettingsSaveError) ?></div>
                                            <p class="general-settings-saving-note" id="generalSettingsSavingNote" hidden></p>
                                            <div class="general-settings-confirm-actions">
                                                <button type="button" class="btn btn-secondary" id="cancelGeneralSettingsConfirmationBtn">Cancel</button>
                                                <button type="submit" class="btn btn-primary" id="confirmGeneralSettingsSaveBtn">
                                                    <span class="general-settings-save-spinner" aria-hidden="true" hidden></span>
                                                    <span id="confirmGeneralSettingsSaveLabel">Confirm and Save Changes</span>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </form>
                        </div>
                    </section>
                    <?php endif; ?>

                    <?php if ($canViewUserAccounts): ?>
                    <!-- Section 3: User Accounts -->
                    <section class="settings-page-section" id="section-users" <?= $activeTab !== 'users' ? 'hidden' : '' ?>>
                        <div class="settings-tab-header-row">
                            <div>
                                <h2 class="settings-tab-title">User Accounts</h2>
                                <p class="settings-small" style="margin: 0;">Authorized administrator, manager, and staff accounts with system access.</p>
                            </div>
                            <?php if ($canManageUserAccounts && auth_user_can($pdo, 'User Accounts', 'add')): ?>
                                <button type="button" class="btn btn-primary" id="openAddUserBtn">+ Add User Account</button>
                            <?php endif; ?>
                        </div>
                        <div class="settings-section" id="user-accounts-section">
                            <div class="user-accounts-table-wrap">
                    <table class="settings-table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Username</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($users as $u):
                            $roleClass = 'role-' . strtolower((string)$u['role_name']);
                            $isTargetAdmin = ($u['role_name'] === 'Admin');
                            $isTargetPrivilegedRole = $isPrivilegedRoleName((string)$u['role_name']);
                            $isTargetProtected = !empty($u['account_type']) || (!$isItSuperAdmin && $isTargetPrivilegedRole);
                            $canResetTarget = $canManageUserAccounts
                                && $u['role_name'] !== 'IT Super Admin'
                                && ($isAdmin || $isManager || $isItSuperAdmin)
                                && (int)$u['id'] !== (int)$authUser['id']
                                && auth_user_can($pdo, 'User Accounts', 'reset_password')
                                && ($isItSuperAdmin || (!$isTargetPrivilegedRole && empty($u['account_type'])))
                                && (!$isManager || (!$isTargetPrivilegedRole && empty($u['account_type'])));
                            $canManageTarget = $canManageUserAccounts
                                && auth_user_can($pdo, 'User Accounts', 'edit')
                                && !$isTargetProtected
                                && $u['role_name'] !== 'Admin'
                                && (!$isManager || (int)$u['id'] !== (int)$authUser['id']);
                            $canDeactivateTarget = $canManageUserAccounts && !$isManager && auth_user_can($pdo, 'User Accounts', 'deactivate')
                                && !$isTargetProtected
                                && (int)$u['id'] !== (int)$authUser['id']
                                && !($isTargetAdmin && $u['status'] === 'Active');
                            $canDeleteTarget = $canManageUserAccounts && !$isManager && auth_user_can($pdo, 'User Accounts', 'delete')
                                && !$isTargetProtected
                                && (int)$u['id'] !== (int)$authUser['id']
                                && !$isTargetAdmin;
                            $isLocked = auth_is_user_locked_out($u['locked_until'] ?? null);
                            $lockRemaining = $isLocked ? auth_lockout_remaining_minutes($u['locked_until'] ?? null) : 0;
                        ?>
                            <tr>
                                <td><strong><?= settings_h($u['full_name']) ?></strong></td>
                                <td><?= settings_h($u['username']) ?></td>
                                <td><span class="role-badge <?= $roleClass ?>"><?= settings_h($u['role_name']) ?></span></td>
                                <td>
                                    <?php if ($isLocked): ?>
                                        <span class="status-pill status-cancelled" title="Locked until <?= settings_h($u['locked_until'] ?? '') ?>" style="background: #fef2f2; color: #b91c1c; border: 1px solid #fca5a5; font-weight: 600;">
                                            Locked (<?= $lockRemaining ?>m remaining)
                                        </span>
                                    <?php else: ?>
                                        <span class="status-pill <?= $u['status'] === 'Active' ? 'status-posted' : 'status-cancelled' ?>">
                                            <?= settings_h($u['status']) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align: right;">
                            <?php if ($canResetTarget || $canManageTarget || ($canManageTarget && $isLocked) || $canDeactivateTarget || $canDeleteTarget): ?>
                                    <div class="user-action-dropdown">
                                        <button type="button" class="btn btn-secondary btn-sm user-action-trigger" aria-label="More actions" aria-haspopup="true" aria-expanded="false">
                                            <span>Options</span>
                                            <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <polyline points="6 9 12 15 18 9"></polyline>
                                            </svg>
                                        </button>
                                        <div class="user-action-menu" hidden>
                                            <?php if ($canManageTarget && $isLocked): ?>
                                                <!-- Unlock Account button with PIN protection -->
                                                <form method="post" class="js-pin-protected-form" data-action-desc="unlocking account for <?= settings_h($u['username']) ?>" style="margin: 0;">
                                                    <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                                    <input type="hidden" name="action" value="unlock_user">
                                                    <input type="hidden" name="id" value="<?= $u['id'] ?>">
                                                    <button class="user-action-item text-primary" type="submit" style="color: #08306B; font-weight: 600;">
                                                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 9.9-1"/></svg>
                                                        <span>Unlock Account</span>
                                                    </button>
                                                </form>
                                                <div class="user-action-divider"></div>
                                            <?php endif; ?>

                                            <!-- Edit button -->
                                            <?php if ($canManageTarget): ?>
                                            <button type="button" class="user-action-item js-edit-user"
                                                    data-id="<?= (int)$u['id'] ?>"
                                                    data-fullname="<?= settings_h($u['full_name']) ?>"
                                                    data-username="<?= settings_h($u['username']) ?>"
                                                    data-role-id="<?= (int)$u['role_id'] ?>"
                                                    data-role-name="<?= settings_h($u['role_name']) ?>"
                                                    data-status="<?= settings_h($u['status']) ?>">
                                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>
                                                <span>Edit</span>
                                            </button>
                                            <?php endif; ?>

                                            <!-- Reset Password button -->
                                            <?php if ($canResetTarget): ?>
                                                <button type="button" class="user-action-item js-reset-pass"
                                                        data-id="<?= (int)$u['id'] ?>"
                                                        data-username="<?= settings_h($u['username']) ?>">
                                                    <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                                    <span>Reset Password</span>
                                                </button>
                                            <?php endif; ?>

                                            <?php if (($canManageTarget && $isLocked) && $canResetTarget): ?>
                                                <div class="user-action-divider"></div>
                                            <?php endif; ?>

                                            <!-- Deactivate / Activate button with PIN protection -->
                                            <?php if ($canDeactivateTarget): ?>
                                            <form method="post" class="<?= $requiresAccountPin ? 'js-pin-protected-form' : '' ?>" data-action-desc="<?= $u['status'] === 'Active' ? 'deactivating account for ' . settings_h($u['username']) : 'activating account for ' . settings_h($u['username']) ?>" style="margin: 0;">
                                                <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                                <input type="hidden" name="action" value="toggle_status">
                                                <input type="hidden" name="id" value="<?= $u['id'] ?>">
                                                <button class="user-action-item <?= $u['status'] === 'Active' ? 'text-warning' : 'text-success' ?>" type="submit"
                                                        <?= ($isTargetAdmin && $u['status'] === 'Active') ? 'disabled title="Admin accounts cannot be deactivated."' : '' ?>>
                                                    <?php if ($u['status'] === 'Active'): ?>
                                                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
                                                        <span>Deactivate</span>
                                                    <?php else: ?>
                                                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
                                                        <span>Activate</span>
                                                    <?php endif; ?>
                                                </button>
                                            </form>
                                            <?php endif; ?>

                                            <!-- Delete User button (non-admin accounts only) -->
                                            <?php if ($canDeleteTarget): ?>
                                                <form method="post" class="js-delete-account <?= $requiresAccountPin ? 'js-pin-protected-form' : '' ?>" data-username="<?= settings_h($u['username']) ?>" data-action-desc="deleting user account '<?= settings_h($u['username']) ?>'" style="margin: 0;">
                                                    <input type="hidden" name="confirm_delete" value="">
                                                    <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                                    <input type="hidden" name="action" value="delete_user">
                                                    <input type="hidden" name="id" value="<?= $u['id'] ?>">
                                                    <button class="user-action-item text-danger" type="submit">
                                                        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                                        <span>Delete</span>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <?php else: ?>
                                        <span class="settings-small">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <!-- Section 4: Roles & Permissions Matrix -->
        <?php if ($canManagePermissions): ?>
        <section class="settings-page-section" id="section-roles" <?= $activeTab !== 'roles' ? 'hidden' : '' ?>>
            <div class="settings-tab-header-row">
                <div>
                    <h2 class="settings-tab-title">Users &amp; Roles</h2>
                    <p class="settings-small" style="margin: 0;">Manage role access while preserving each role’s saved permissions.</p>
                </div>
            </div>
            <div class="role-access-card" id="roles-permissions-section">
                <div class="role-access-header">
                    <div class="role-access-heading">
                        <h2>Role Access Permissions</h2>
                        <p>Manage module access and actions for each assigned role.</p>
                    </div>
                    <div class="role-access-pills" role="tablist" aria-label="Select a role">
                        <?php foreach ($managerVisibleRoles as $role): ?>
                            <?php if ($role['name'] === 'Staff') continue; ?>
                            <?php $roleIsRenamable = !in_array($role['name'], ['Admin', 'Manager', 'Staff', 'Accounting', 'IT Super Admin', 'Receptionist', 'Encoder', 'Pantry'], true); ?>
                            <button type="button" class="role-access-pill" role="tab"
                                    aria-selected="<?= (int)$role['id'] === $selectedRoleId ? 'true' : 'false' ?>"
                                    aria-controls="rolePermissionEditor" data-role-id="<?= (int)$role['id'] ?>"
                                    data-role-name="<?= settings_h($role['name']) ?>"
                                    data-role-editable="<?= $canEditRoleAccess((string)$role['name'], (int)$role['id']) ? 'true' : 'false' ?>"
                                    data-role-renamable="<?= $roleIsRenamable ? 'true' : 'false' ?>">
                                <?= settings_h($role['name']) ?>
                                <small><?= !empty($roleAssignedNames[(int)$role['id']])
                                    ? 'Assigned to: ' . settings_h(implode(', ', $roleAssignedNames[(int)$role['id']]))
                                    : 'No user assigned.' ?></small>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <form method="post" id="roleAccessRenameForm" class="<?= $isBusinessAdmin ? 'js-pin-protected-form' : '' ?><?= $isManager ? ' js-manager-pin-confirm' : '' ?> role-access-rename"
                      data-action-desc="renaming role <?= settings_h($selectedRoleName) ?>" <?= $selectedRoleName === '' || in_array($selectedRoleName, ['Admin', 'Manager', 'Staff', 'Accounting', 'IT Super Admin', 'Receptionist', 'Encoder', 'Pantry'], true) ? 'hidden' : '' ?>>
                    <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                    <input type="hidden" name="action" value="rename_role">
                    <input type="hidden" name="tab" value="roles">
                    <input type="hidden" name="role_id" value="<?= $selectedRoleId ?>">
                    <input type="hidden" name="switch_to_role_id" value="">
                    <?php if ($isManager): ?><input type="hidden" name="manager_security_pin" value=""><?php endif; ?>
                    <label for="departmentRoleName">Department role name
                        <input type="text" name="role_name" id="departmentRoleName" value="<?= in_array($action, ['save_permissions', 'rename_role'], true) && $error !== '' ? settings_h((string)($_POST['role_name'] ?? $selectedRoleName)) : settings_h($selectedRoleName) ?>" maxlength="40" required>
                    </label>
                    <button class="btn btn-secondary" type="submit">Update Role Name</button>
                </form>

                <div class="role-access-restricted" data-role-restricted <?= $selectedRoleCanEdit ? 'hidden' : '' ?> role="status">
                    <div class="role-access-restricted-icon" aria-hidden="true">
                        <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><rect x="9" y="10" width="6" height="5" rx="1"/><path d="M10 10V8a2 2 0 1 1 4 0v2"/></svg>
                    </div>
                    <div><h3>Access Restricted</h3><p>You don't have permission to access this section. Please contact your IT Administrator for assistance.</p></div>
                </div>

                <form method="post" id="rolePermissionEditor"
                      data-action-desc="updating permissions for role <?= settings_h($selectedRoleName) ?>"
                      data-role-editable="<?= $selectedRoleCanEdit ? 'true' : 'false' ?>"
                      data-editing-on-load="<?= $roleAccessEditorInEditMode ? 'true' : 'false' ?>"
                      <?= !$selectedRoleCanEdit ? 'hidden' : '' ?>>
                    <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                    <input type="hidden" name="action" value="save_permissions">
                    <input type="hidden" name="tab" value="roles">
                    <input type="hidden" name="role_id" value="<?= $selectedRoleId ?>">
                    <input type="hidden" name="switch_to_role_id" value="">
                    <input type="hidden" name="role_edit_grant" value="<?= $roleAccessEditorInEditMode ? settings_h($postedRoleEditGrant) : '' ?>">

                    <div class="role-access-table-wrap">
                        <table class="role-access-table">
                            <thead>
                                <tr>
                                    <th scope="col">Module</th>
                                    <?php foreach ($permissions as $permission): ?>
                                        <th scope="col"><?= settings_h($permission) ?></th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($modules as $module): ?>
                                    <tr>
                                        <td><?= settings_h($module) ?></td>
                                        <?php foreach ($permissions as $permission): ?>
                                            <td>
                                                <?php if (in_array($permission, $modulePermissions[$module] ?? [], true)): ?>
                                                <?php $checked = in_array($permission, $roleAccessDisplayState[$module] ?? [], true); ?>
                                                <input class="role-access-check" type="checkbox"
                                                       name="access[<?= settings_h($module) ?>][]" value="<?= settings_h($permission) ?>"
                                                       data-role-permission data-module="<?= settings_h($module) ?>" data-permission="<?= settings_h($permission) ?>"
                                                       aria-label="<?= settings_h($module . ' ' . ucfirst($permission)) ?>" <?= $checked ? 'checked' : '' ?>
                                                       <?= (!$roleAccessEditorInEditMode || ($isManager && empty($roleEditorPermissions[$module][$permission]))) ? 'disabled' : '' ?>
                                                       <?= ($isManager && empty($roleEditorPermissions[$module][$permission])) ? 'data-permission-locked="true"' : '' ?>>
                                                <?php else: ?>
                                                <span class="role-access-unavailable" aria-label="Not applicable">—</span>
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                    </tr>
                                    <?php if (isset($additionalPermissionChoices[$module])): ?>
                                        <tr class="role-extra-row">
                                            <td colspan="<?= count($permissions) + 1 ?>">
                                                <div class="role-extra-controls">
                                                    <span>Additional permissions:</span>
                                                    <?php foreach ($additionalPermissionChoices[$module] as $permission => $label): ?>
                                                        <?php $checked = in_array($permission, $roleAccessDisplayState[$module] ?? [], true); ?>
                                                        <label>
                                                            <input class="role-access-check" type="checkbox" name="extra_permissions[<?= settings_h($module) ?>][]"
                                                                   value="<?= settings_h($permission) ?>" data-role-permission
                                                                   data-module="<?= settings_h($module) ?>" data-permission="<?= settings_h($permission) ?>"
                                                                   aria-label="<?= settings_h($module . ' ' . $label) ?>" <?= $checked ? 'checked' : '' ?>
                                                                   <?= (!$roleAccessEditorInEditMode || ($isManager && empty($roleEditorPermissions[$module][$permission]))) ? 'disabled' : '' ?>
                                                                   <?= ($isManager && empty($roleEditorPermissions[$module][$permission])) ? 'data-permission-locked="true"' : '' ?>>
                                                            <?= settings_h($label) ?>
                                                        </label>
                                                    <?php endforeach; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="role-access-unsaved" id="roleAccessUnsaved" role="status" hidden>Unsaved permission changes</p>
                    <div class="role-access-actions">
                        <button class="role-access-edit" type="button" id="roleAccessEdit" <?= $roleAccessEditorInEditMode ? 'hidden' : '' ?>>Edit Permissions</button>
                        <button class="role-access-reset" type="button" id="roleAccessReset" <?= !$roleAccessEditorInEditMode ? 'hidden' : '' ?>>Reset</button>
                        <button class="role-access-cancel" type="button" id="roleAccessCancel" <?= !$roleAccessEditorInEditMode ? 'hidden' : '' ?>>Cancel</button>
                        <button class="role-access-save" type="submit" id="roleAccessSave" <?= !$roleAccessEditorInEditMode ? 'hidden' : '' ?>>Save Access</button>
                    </div>
                </form>
                <div class="general-settings-confirm-overlay" id="rolePermissionPinModal" role="dialog" aria-modal="true" aria-labelledby="rolePermissionPinTitle" aria-describedby="rolePermissionPinDescription" aria-hidden="true">
                    <div class="general-settings-confirm-dialog">
                        <h2 id="rolePermissionPinTitle">Verify Security PIN</h2>
                        <p id="rolePermissionPinDescription">Enter your personal Security PIN to edit permissions for this role.</p>
                        <div class="form-field" style="margin-top: 14px;">
                            <span class="security-pin-label" id="rolePermissionPinLabel">Security PIN</span>
                            <div class="security-pin-entry">
                                <div class="pin-digit-row security-pin-digit-group" id="rolePermissionPinDigits" role="group" aria-labelledby="rolePermissionPinLabel">
                                    <?php for ($pinDigit = 1; $pinDigit <= 4; $pinDigit++): ?><input class="pin-digit" type="password" inputmode="numeric" pattern="[0-9]" maxlength="1" autocomplete="one-time-code" aria-label="Security PIN digit <?= $pinDigit ?> of 4"><?php endfor; ?>
                                </div>
                                <button type="button" class="security-pin-toggle" data-pin-toggle="rolePermissionPinDigits" aria-label="Show Security PIN" title="Show Security PIN" aria-pressed="false">
                                    <svg data-pin-eye="show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                                    <svg data-pin-eye="hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" hidden><path d="m3 3 18 18M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a15.8 15.8 0 0 1-3 3.8M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10.7 10.7 0 0 0 4-.8"/></svg>
                                </button>
                            </div>
                            <input type="hidden" id="rolePermissionPinInput" value="">
                            <div id="rolePermissionPinError" class="validation-note" role="alert" hidden></div>
                        </div>
                        <div class="general-settings-confirm-actions">
                            <button type="button" class="btn btn-secondary" id="rolePermissionPinCancel">Cancel</button>
                            <button type="button" class="btn btn-primary" id="rolePermissionPinVerify" disabled>Verify and Continue</button>
                        </div>
                    </div>
                </div>
            </div>
            <script type="application/json" id="roleAccessStates"><?= json_encode($roleAccessStates, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
            <script type="application/json" id="roleAccessDisplayState"><?= json_encode($roleAccessDisplayState, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
        </section>
        <?php endif; ?>

        <?php if ($canAccessBackups): ?>
        <!-- Section 5: Database Backup & Automatic Backup Section -->
        <section class="settings-page-section" id="section-backups" <?= $activeTab !== 'backups' ? 'hidden' : '' ?>>
            <h2 class="settings-tab-title">Database Backup &amp; Restore</h2>
            <p class="settings-small">Automatic daily backup schedule, manual database downloads, and disaster recovery restoration.</p>
            <div class="settings-section" id="database-backup-section">

                <!-- Summary Status Cards -->
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 16px; margin-bottom: 24px;">
                    <!-- Card 1: Last Successful Backup -->
                    <div style="padding: 18px 20px; background: #ffffff; border: 1px solid var(--border); border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.03);">
                        <div style="font-size: 11.5px; color: var(--muted); font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 10px;">
                            Last Successful Backup
                        </div>
                        <?php if ($lastSuccessfulBackup): ?>
                            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px;">
                                <span class="status-pill status-posted" style="font-size: 12px; font-weight: 600; padding: 3px 10px;">
                                    ● Successful
                                </span>
                                <span style="font-size: 13px; font-weight: 600; color: #475569;">
                                    <?= backup_format_size((int)$lastSuccessfulBackup['file_size']) ?>
                                </span>
                            </div>
                            <div style="font-size: 14.5px; font-weight: 600; color: #0f172a; margin-bottom: 3px;">
                                <?= pi_date($lastSuccessfulBackup['created_at']) ?>
                            </div>
                            <div style="font-size: 12px; color: var(--muted);">
                                <?= htmlspecialchars(pi_datetime($lastSuccessfulBackup['created_at']), ENT_QUOTES, 'UTF-8') ?>
                            </div>
                        <?php else: ?>
                            <div style="padding: 10px 0; color: var(--muted); font-size: 13px;">
                                No backups recorded yet.
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if ($isItSuperAdmin): ?>
                    <!-- Card 2: Automatic Daily Backup -->
                    <div style="padding: 18px 20px; background: #ffffff; border: 1px solid var(--border); border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.03);">
                        <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px;">
                            <div style="font-size: 11.5px; color: var(--muted); font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em;">
                                Automatic Daily Backup
                            </div>
                            <button type="button" class="btn btn-secondary btn-sm" id="openConfigureBackupBtn" style="font-size: 11.5px; padding: 2px 8px;">Configure</button>
                        </div>
                        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 8px;">
                            <span class="status-pill <?= !empty($backupSettings['auto_enabled']) ? 'status-posted' : 'status-cancelled' ?>" style="font-size: 12px; font-weight: 600; padding: 3px 10px;">
                                <?= !empty($backupSettings['auto_enabled']) ? '● Active' : '○ Inactive' ?>
                            </span>
                        </div>
                        <div style="font-size: 12.5px; color: #1e293b; line-height: 1.6;">
                            <div><strong>Schedule:</strong> Every day at <?= date('h:i A', strtotime($backupSettings['schedule_time'] ?? '22:00')) ?> (<?= htmlspecialchars(date_default_timezone_get(), ENT_QUOTES, 'UTF-8') ?>)</div>
                            <div><strong>Backup Retention:</strong> Latest <?= (int)($backupSettings['retention_days'] ?? 30) ?> daily backups</div>
                            <div style="font-size: 11.5px; color: var(--muted); margin-top: 3px;">
                                <?php if ($lastAutoBackup): ?>
                                    Last run: <?= pi_datetime($lastAutoBackup['created_at']) ?> (<?= settings_h($lastAutoBackup['status']) ?>)
                                <?php else: ?>
                                    Last run: Pending scheduled execution
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Card 3: Backup Actions -->
                    <div style="padding: 18px 20px; background: #ffffff; border: 1px solid var(--border); border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,0.03); display: flex; flex-direction: column; justify-content: center; gap: 8px;">
                        <div style="font-size: 11.5px; color: var(--muted); font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 2px;">
                            Backup Actions
                        </div>
                        <?php if ($lastSuccessfulBackup): ?>
                            <a href="settings.php?download_backup_id=<?= (int)$lastSuccessfulBackup['id'] ?>&csrf=<?= settings_h($csrf) ?>" class="btn btn-primary" style="justify-content: center; font-weight: 600; min-height: 38px;">
                                ⬇ Download Latest Backup
                            </a>
                        <?php else: ?>
                            <form method="post" style="margin: 0;">
                                <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                <input type="hidden" name="action" value="create_backup">
                                <input type="hidden" name="download_now" value="1">
                                <button type="submit" class="btn btn-primary" style="width: 100%; justify-content: center; font-weight: 600; min-height: 38px;">
                                    ⬇ Download Latest Backup
                                </button>
                            </form>
                        <?php endif; ?>

                        <div style="display: flex; gap: 8px;">
                            <form method="post" style="margin: 0; flex: 1;">
                                <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                <input type="hidden" name="action" value="create_backup">
                                <button type="submit" class="btn btn-secondary btn-sm" style="width: 100%; justify-content: center; min-height: 34px;">
                                    Backup Now
                                </button>
                            </form>
                            <button type="button" class="btn btn-secondary btn-sm" id="openRestoreBackupBtn" style="flex: 1; justify-content: center; color: #dc2626; border-color: #fca5a5; min-height: 34px;" <?= empty($availableSuccessfulBackups) || ($isManager && ($managerPinState === null || !empty($managerPinState['must_change']))) ? 'disabled' : '' ?>>
                                Restore Database
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Backup History Table (Simplified Presentation) -->
                <div class="backup-history-panel">
                <div class="backup-history-header">
                    <h3 style="margin: 0; font-size: 15px; font-weight: 600; color: var(--primary);">Backup History</h3>
                    <div class="settings-inline">
                        <span style="font-size: 12px; color: var(--muted);">Showing latest <?= count($backupHistory) ?> archives</span>
                        <?php if ($isItSuperAdmin): ?>
                            <form method="post" style="margin: 0;" data-system-confirm="Verify registered legacy backups and update metadata only for files that pass integrity verification?">
                                <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                <input type="hidden" name="action" value="verify_legacy_backups">
                                <button class="btn btn-secondary btn-sm" type="submit">Verify Legacy Archives</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="settings-table-wrap backup-table-wrap">
                    <table class="settings-table backup-history-table">
                        <thead>
                            <tr>
                                <th class="col-date">Date &amp; Time</th>
                                <th class="col-type">Backup Type</th>
                                <th class="col-size">File Size</th>
                                <th class="col-status">Status</th>
                                <th class="col-actions">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (empty($backupHistory)): ?>
                            <tr>
                                <td colspan="5" style="text-align: center; color: var(--muted); padding: 20px;">No database backups available yet.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($backupHistory as $b):
                                $ts = strtotime($b['created_at']);
                                $rowVerified = !empty($b['_verified']);
                                $typeClass = match($b['backup_type']) {
                                    'Automatic' => 'role-accounting',
                                    'Pre-Restore' => 'role-admin',
                                    default => 'role-staff',
                                };
                                $diskPath = backup_find_file((string)$b['file_path'], (string)$b['file_name']);
                            ?>
                                <tr>
                                    <td class="col-date">
                                        <div style="font-weight: 600; color: #0f172a; line-height: 1.25;"><?= htmlspecialchars(pi_date(date('Y-m-d', $ts)), ENT_QUOTES, 'UTF-8') ?></div>
                                        <div style="font-size: 11px; color: #64748b; line-height: 1.25;"><?= date('h:i:s A', $ts) ?></div>
                                    </td>
                                    <td class="col-type">
                                        <span class="role-badge <?= $typeClass ?>" style="font-size: 11px; padding: 2px 7px;"><?= settings_h($b['backup_type']) ?></span>
                                    </td>
                                    <td class="col-size"><?= $b['file_size'] > 0 ? backup_format_size((int)$b['file_size']) : '—' ?></td>
                                    <td class="col-status">
                                        <span class="status-pill <?= $b['status'] === 'Successful' && $rowVerified ? 'status-posted' : 'status-cancelled' ?>" style="font-size: 11px; padding: 2px 8px; white-space: nowrap;">
                                            <?= $b['status'] !== 'Successful' ? '✕ Failed' : ($rowVerified ? (!empty($b['_restore_compatible_window']) ? '● Verified' : '● Verified · Pre-IT') : '⚠ Unverified') ?>
                                        </span>
                                    </td>
                                    <td class="col-actions" style="text-align: right;">
                                        <div class="settings-row-actions" style="display: flex; gap: 6px; justify-content: flex-end; align-items: center; flex-wrap: nowrap;">
                                            <?php if ($b['status'] === 'Successful' && $rowVerified && $diskPath && is_file($diskPath)): ?>
                                                <a href="settings.php?download_backup_id=<?= (int)$b['id'] ?>&csrf=<?= settings_h($csrf) ?>" class="btn btn-secondary btn-sm" style="min-height: 26px; padding: 3px 8px; font-size: 11.5px;" title="Download SQL backup file">
                                                    Download
                                                </a>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-secondary btn-sm js-view-backup-details" style="min-height: 26px; padding: 3px 8px; font-size: 11.5px;"
                                                    data-id="<?= (int)$b['id'] ?>"
                                                    data-filename="<?= settings_h($b['file_name']) ?>"
                                                    data-type="<?= settings_h($b['backup_type']) ?>"
                                                    data-date="<?= htmlspecialchars(app_format_date(date('Y-m-d H:i:s', $ts), $pdo, true), ENT_QUOTES, 'UTF-8') ?>"
                                                    data-size="<?= backup_format_size((int)$b['file_size']) ?>"
                                                    data-status="<?= settings_h($b['status']) ?>"
                                                    data-tables="<?= (int)$b['tables_count'] ?>"
                                                    data-records="<?= (int)$b['records_count'] ?>"
                                                    data-error="<?= settings_h($b['error_details'] ?? '') ?>"
                                                    data-verified="<?= $rowVerified ? (!empty($b['_restore_compatible_window']) ? 'Verified' : 'Verified; predates IT protection') : 'Unverified' ?>"
                                                    data-download="<?= ($b['status'] === 'Successful' && $rowVerified && $diskPath && is_file($diskPath)) ? 'settings.php?download_backup_id=' . (int)$b['id'] . '&csrf=' . settings_h($csrf) : '' ?>">
                                                Details
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                </div>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($isItSuperAdmin): ?>
        <section class="settings-page-section" id="section-maintenance" <?= $activeTab !== 'maintenance' ? 'hidden' : '' ?>>
            <h2 class="settings-tab-title">IT Maintenance &amp; Recovery Center</h2>
            <p class="settings-small">Technical controls and bounded diagnostics are restricted to the designated IT Super Admin.</p>
            <div class="settings-section">
                <h3 class="profile-card-title">Maintenance Mode</h3>
                <p class="settings-small">When enabled, authenticated non-IT users are temporarily blocked from the application.</p>
                <form method="post" class="settings-inline" data-system-confirm="Change maintenance mode for all non-IT users?">
                    <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                    <input type="hidden" name="action" value="toggle_maintenance">
                    <label for="maintenanceEnabled" class="settings-small">Mode</label>
                    <select name="maintenance_enabled" id="maintenanceEnabled">
                        <option value="0" <?= $maintenanceEnabled ? '' : 'selected' ?>>Disabled</option>
                        <option value="1" <?= $maintenanceEnabled ? 'selected' : '' ?>>Enabled</option>
                    </select>
                    <button class="btn btn-primary" type="submit">Update Maintenance Mode</button>
                </form>
            </div>

            <div class="settings-section">
                <h3 class="profile-card-title">System Diagnostics</h3>
                <div class="settings-table-wrap">
                    <table class="settings-table">
                        <thead><tr><th>Check</th><th>Result</th></tr></thead>
                        <tbody>
                        <?php foreach ($systemDiagnostics as [$checkName, $checkResult]): ?>
                            <tr><td><?= settings_h($checkName) ?></td><td><?= settings_h($checkResult) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="settings-section">
                <h3 class="profile-card-title">Recent PHP Error Log</h3>
                <p class="settings-small"><?= settings_h($errorLogPreview['status']) ?></p>
                <?php if ($errorLogPreview['lines']): ?>
                    <pre style="max-height: 420px; overflow: auto; white-space: pre-wrap; word-break: break-word; padding: 14px; background: #0f172a; color: #e2e8f0; border-radius: 8px; font-size: 11px;"><?= settings_h(implode("\n", $errorLogPreview['lines'])) ?></pre>
                <?php else: ?>
                    <div class="settings-notice">No readable file-based error-log entries are available.</div>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>
</div>
</div>
    </main>
</div>

<?php if (auth_user_can($pdo, 'User Accounts', 'add') || auth_user_can($pdo, 'User Accounts', 'edit')): ?>
<!-- Modal: Add New User -->
<div class="modal" id="addUserModal" role="dialog" aria-modal="true" aria-labelledby="addUserTitle">
    <div class="modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="addUserTitle">Add New User Account</h2>
                <p>Register a staff, manager, or accounting user.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <form method="post" id="addUserForm" class="<?= $isBusinessAdmin ? 'js-pin-protected-form' : '' ?><?= $isManager ? ' js-manager-pin-confirm' : '' ?>" data-action-desc="creating a new user account">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="save_user">
            <input type="hidden" name="confirm_user_creation" id="confirmUserCreationInput" value="0">
            <?php if ($isManager): ?><input type="hidden" name="manager_security_pin" value=""><?php endif; ?>

            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-field full-width">
                        <label for="addFullName">Full Name <span style="color: var(--danger);">*</span></label>
                        <input type="text" name="full_name" id="addFullName" required maxlength="160" placeholder="e.g. Maria Santos" value="<?= settings_h($addUserFormValues['full_name']) ?>">
                    </div>

                    <div class="form-field">
                        <label for="addUsername">Username <span style="color: var(--danger);">*</span></label>
                        <input type="text" name="username" id="addUsername" required minlength="3" maxlength="80" pattern="[A-Za-z0-9_.-]{3,80}" placeholder="e.g. msantos" value="<?= settings_h($addUserFormValues['username']) ?>">
                    </div>

                    <div class="form-field">
                        <label for="addRoleId">Role <span style="color: var(--danger);">*</span></label>
                        <select name="role_id" id="addRoleId" required>
                            <?php foreach ($accountAssignableRoles as $role): ?>
                                <option value="<?= (int)$role['id'] ?>" <?= (string)$role['id'] === $addUserFormValues['role_id'] ? 'selected' : '' ?>><?= settings_h($role['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="addPassword">Temporary Password <span style="color: var(--danger);">*</span></label>
                        <div class="password-field-wrapper">
                            <input type="password" name="password" id="addPassword" required minlength="<?= AUTH_PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" placeholder="At least <?= AUTH_PASSWORD_MIN_LENGTH ?> characters">
                            <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password">
                                <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                                <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;">
                                    <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                                    <line x1="1" y1="1" x2="23" y2="23"></line>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div class="form-field">
                        <label for="addPasswordConfirm">Confirm Temporary Password <span style="color: var(--danger);">*</span></label>
                        <div class="password-field-wrapper">
                            <input type="password" name="password_confirm" id="addPasswordConfirm" required minlength="<?= AUTH_PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" placeholder="Confirm temporary password">
                            <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password">
                                <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                                <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;">
                                    <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                                    <line x1="1" y1="1" x2="23" y2="23"></line>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div class="form-field">
                        <label for="addStatus">Status <span style="color: var(--danger);">*</span></label>
                        <select name="status" id="addStatus" required>
                            <option value="Active" <?= $addUserFormValues['status'] !== 'Inactive' ? 'selected' : '' ?>>Active</option>
                            <option value="Inactive" <?= $addUserFormValues['status'] === 'Inactive' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Create User Account</button>
            </div>
        </form>
    </div>
</div>

<?php if (auth_user_can($pdo, 'User Accounts', 'add')): ?>
<div class="general-settings-confirm-overlay" id="confirmAddUserModal" role="dialog" aria-modal="true" aria-labelledby="confirmAddUserTitle" aria-describedby="confirmAddUserDescription">
    <div class="general-settings-confirm-dialog">
        <div class="confirm-user-modal-header">
            <div class="confirm-user-modal-title">
                <button type="button" class="confirm-user-back" id="cancelAddUserConfirmationBtn" aria-label="Back to Edit Details" title="Back to Edit Details">
                    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"/><path d="m12 19-7-7 7-7"/></svg>
                </button>
                <h2 id="confirmAddUserTitle">Confirm New User Account</h2>
            </div>
            <button type="button" class="confirm-user-close" id="closeAddUserConfirmationBtn" aria-label="Close dialog" title="Close">&times;</button>
        </div>
        <p id="confirmAddUserDescription">Review these details before creating the account. The temporary password will not be shown.</p>
        <div class="general-settings-change-list" id="confirmAddUserDetails"></div>
        <div class="general-settings-confirm-actions">
            <button type="button" class="btn btn-primary" id="confirmAddUserCreationBtn">Confirm and Create User</button>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Modal: Edit User -->
<div class="modal" id="editUserModal" role="dialog" aria-modal="true" aria-labelledby="editUserTitle">
    <div class="modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="editUserTitle">Edit User Account</h2>
                <p>Modify account information, role assignment, or status.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <form method="post" id="editUserForm" class="<?= $isBusinessAdmin ? 'js-pin-protected-form' : '' ?><?= $isManager ? ' js-manager-pin-confirm' : '' ?>" data-action-desc="updating user account details">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="save_user">
            <input type="hidden" name="id" id="editUserId" value="">
            <?php if ($isManager): ?><input type="hidden" name="manager_security_pin" value=""><?php endif; ?>

            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-field full-width">
                        <label for="editFullName">Full Name <span style="color: var(--danger);">*</span></label>
                        <input type="text" name="full_name" id="editFullName" required maxlength="160">
                    </div>

                    <div class="form-field">
                        <label for="editUsername">Username <span style="color: var(--danger);">*</span></label>
                        <input type="text" name="username" id="editUsername" required minlength="3" maxlength="80" pattern="[A-Za-z0-9_.-]{3,80}">
                    </div>

                    <div class="form-field">
                        <label for="editRoleId">Role <span style="color: var(--danger);">*</span></label>
                        <select name="role_id" id="editRoleId" required>
                            <?php foreach ($accountAssignableRoles as $role): ?>
                                <option value="<?= (int)$role['id'] ?>"><?= settings_h($role['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span id="editLegacyStaffRole" class="settings-small" hidden>This saved role is not available for new assignments. Saving other account details will preserve the current role.</span>
                        <input type="hidden" id="editLegacyStaffRoleId" value="" disabled>
                    </div>

                    <div class="form-field full-width">
                        <label for="editStatus">Status <span style="color: var(--danger);">*</span></label>
                        <select name="status" id="editStatus" required disabled>
                            <option value="Active">Active</option>
                            <option value="Inactive">Inactive</option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($isManager): ?>
<div class="general-settings-confirm-overlay" id="managerRolePinModal" role="dialog" aria-modal="true" aria-labelledby="managerRolePinTitle" aria-describedby="managerRolePinDescription" aria-hidden="true">
    <div class="general-settings-confirm-dialog">
        <h2 id="managerRolePinTitle">Verify Manager Security PIN</h2>
        <p id="managerRolePinDescription">Enter your personal 4-digit Security PIN to authorize this role or permission change.</p>
        <div class="form-field" style="margin-top: 14px;">
            <span class="security-pin-label" id="managerRolePinLabel">Security PIN</span>
            <div class="security-pin-entry">
                <div class="pin-digit-row security-pin-digit-group" id="managerRolePinDigits" role="group" aria-labelledby="managerRolePinLabel">
                    <?php for ($pinDigit = 1; $pinDigit <= 4; $pinDigit++): ?><input class="pin-digit" type="password" inputmode="numeric" pattern="[0-9]" maxlength="1" autocomplete="one-time-code" aria-label="Security PIN digit <?= $pinDigit ?> of 4"><?php endfor; ?>
                </div>
                <button type="button" class="security-pin-toggle" data-pin-toggle="managerRolePinDigits" aria-label="Show Security PIN" title="Show Security PIN" aria-pressed="false">
                    <svg data-pin-eye="show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                    <svg data-pin-eye="hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" hidden><path d="m3 3 18 18M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a15.8 15.8 0 0 1-3 3.8M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10.7 10.7 0 0 0 4-.8"/></svg>
                </button>
            </div>
            <input type="hidden" id="managerRolePinInput" value="">
            <div id="managerRolePinError" class="validation-note" role="alert" hidden></div>
        </div>
        <div class="general-settings-confirm-actions">
            <button type="button" class="btn btn-secondary" id="managerRolePinCancel">Cancel</button>
            <button type="button" class="btn btn-primary" id="managerRolePinAuthorize" disabled>Verify and Continue</button>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Modal: Reset Password -->
<div class="modal" id="resetPasswordPinModal" role="dialog" aria-modal="true" aria-labelledby="resetPasswordPinTitle">
    <div class="modal-dialog" style="width: min(430px, calc(100vw - 32px));">
        <div class="modal-header">
            <div><h2 id="resetPasswordPinTitle">Confirm Security PIN</h2><p>Enter your 4-digit Security PIN to authorize this action.</p></div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>
        <div class="modal-body">
            <input type="hidden" id="resetPinTargetId" value="">
            <span class="security-pin-label" id="resetPasswordPinLabel">Security PIN</span>
            <div class="security-pin-entry">
                <div class="pin-digit-row security-pin-digit-group" id="resetPasswordPinDigits" role="group" aria-labelledby="resetPasswordPinLabel">
                    <?php for ($pinDigit = 1; $pinDigit <= 4; $pinDigit++): ?><input class="pin-digit" type="password" inputmode="numeric" pattern="[0-9]" maxlength="1" autocomplete="one-time-code" aria-label="Security PIN digit <?= $pinDigit ?> of 4"><?php endfor; ?>
                </div>
                <button type="button" class="security-pin-toggle" data-pin-toggle="resetPasswordPinDigits" aria-label="Show Security PIN" title="Show Security PIN" aria-pressed="false">
                    <svg data-pin-eye="show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                    <svg data-pin-eye="hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" hidden><path d="m3 3 18 18M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a15.8 15.8 0 0 1-3 3.8M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10.7 10.7 0 0 0 4-.8"/></svg>
                </button>
            </div>
            <input type="hidden" id="resetPasswordSecurityPin" value="">
            <div id="resetPasswordPinError" class="validation-note" role="alert" hidden></div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
            <button type="button" class="btn btn-primary" id="verifyResetPasswordPin" disabled>Confirm</button>
        </div>
    </div>
</div>

<div class="modal" id="resetPasswordModal" role="dialog" aria-modal="true" aria-labelledby="resetPasswordTitle">
    <div class="modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="resetPasswordTitle">Reset User Password</h2>
                <p id="resetPasswordSubtitle">Enter a new temporary password for this account.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <form method="post" id="resetPasswordForm">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="reset_submission_token" value="<?= settings_h($resetPasswordSubmissionToken) ?>">
            <input type="hidden" name="action" value="reset_password">
            <input type="hidden" name="id" id="resetUserId" value="">
            <input type="hidden" name="reset_pin_grant" id="resetPasswordPinGrant" value="">

            <div class="modal-body">
                <div class="form-field full-width">
                    <label for="resetTemporaryPassword">New Temporary Password <span style="color: var(--danger);">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" name="temporary_password" id="resetTemporaryPassword" required minlength="<?= AUTH_PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" disabled>
                        <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password"><svg class="eye-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg><svg class="eye-hide" style="display:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 3 18 18M10.6 6.2A10.8 10.8 0 0 1 12 6c6.4 0 10 6 10 6a17 17 0 0 1-3.1 3.7M6.2 6.2C3.5 8 2 12 2 12s3.6 6 10 6c1.5 0 2.9-.3 4.1-.8"></path><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"></path></svg></button>
                    </div>
                </div>

                <div class="form-field full-width">
                    <label for="resetTemporaryPasswordConfirm">Confirm Temporary Password <span style="color: var(--danger);">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" name="temporary_password_confirm" id="resetTemporaryPasswordConfirm" required minlength="<?= AUTH_PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" disabled>
                        <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password"><svg class="eye-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg><svg class="eye-hide" style="display:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 3 18 18M10.6 6.2A10.8 10.8 0 0 1 12 6c6.4 0 10 6 10 6a17 17 0 0 1-3.1 3.7M6.2 6.2C3.5 8 2 12 2 12s3.6 6 10 6c1.5 0 2.9-.3 4.1-.8"></path><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"></path></svg></button>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary" id="submitResetPassword" disabled>Reset Password</button>
            </div>
        </form>
    </div>
</div>

<?php if ($canChangeAdminPin): ?>
<div class="modal admin-pin-change" id="adminPin-change" role="dialog" aria-modal="true" aria-labelledby="adminPinChangeTitle">
    <div class="modal-dialog">
        <form method="post" autocomplete="off" novalidate>
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <div class="modal-header">
                <div>
                    <h2 id="adminPinChangeTitle">Change Admin Security PIN</h2>
                    <p>Verify the current PIN, then choose a new 4-digit PIN.</p>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
                <div class="settings-notice settings-error" role="alert" hidden></div>
                <label>Current Admin Security PIN<?= $pinExists ? ' (4 digits)' : ' (not needed for first-time setup)' ?>
                    <input type="password" name="current_pin" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" <?= $pinExists ? 'required' : '' ?> autocomplete="off">
                </label>
                <label>New 4-Digit Security PIN
                    <input type="password" name="pin" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" required autocomplete="new-password">
                </label>
                <label>Confirm New 4-Digit Security PIN
                    <input type="password" name="pin_confirm" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" required autocomplete="new-password">
                </label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Save PIN</button>
            </div>
        </form>
    </div>
</div>
<div class="modal admin-pin-change" id="adminPin-success" role="dialog" aria-modal="true" aria-labelledby="adminPinSuccessTitle">
    <div class="modal-dialog">
        <div class="modal-header"><h2 id="adminPinSuccessTitle">Admin Security PIN updated</h2></div>
        <div class="modal-body" role="status">Your new PIN has been saved.</div>
        <div class="modal-footer"><button type="button" class="btn btn-primary" data-close-modal>OK</button></div>
    </div>
</div>
<?php endif; ?>

<?php if ($isManager || $isItSuperAdmin): ?>
<div class="modal" id="managerPinChangeModal" role="dialog" aria-modal="true" aria-labelledby="managerPinChangeTitle">
    <div class="modal-dialog" style="width: min(460px, calc(100vw - 32px));">
        <form method="post" autocomplete="off">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="change_own_security_pin">
            <div class="modal-header">
                <div class="personal-pin-heading">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="15" r="4"></circle><path d="m11 12 8-8 3 3-2 2 2 2-3 3-2-2-3 3"></path></svg>
                    <div><h2 id="managerPinChangeTitle">Change Security PIN</h2><p>Choose a new PIN containing exactly 4 digits.</p></div>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
                <?php if ($personalPinState !== null): ?>
                <label>Current Security PIN <span class="pin-label-help">(4 digits)</span>
                    <div class="password-field-wrapper">
                        <input type="password" name="current_pin" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" required autocomplete="current-password" placeholder="Enter your current PIN" title="Enter your 4-digit Security PIN.">
                        <button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN"><svg class="eye-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg><svg class="eye-hide" style="display:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 3 18 18M10.6 6.2A10.8 10.8 0 0 1 12 6c6.4 0 10 6 10 6a17 17 0 0 1-3.1 3.7M6.2 6.2C3.5 8 2 12 2 12s3.6 6 10 6c1.5 0 2.9-.3 4.1-.8"></path><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"></path></svg></button>
                    </div>
                </label>
                <?php endif; ?>
                <label>New 4-digit Security PIN
                    <div class="password-field-wrapper">
                        <input type="password" name="new_pin" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" required autocomplete="new-password" placeholder="Enter 4 digits">
                        <button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN"><svg class="eye-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg><svg class="eye-hide" style="display:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 3 18 18M10.6 6.2A10.8 10.8 0 0 1 12 6c6.4 0 10 6 10 6a17 17 0 0 1-3.1 3.7M6.2 6.2C3.5 8 2 12 2 12s3.6 6 10 6c1.5 0 2.9-.3 4.1-.8"></path><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"></path></svg></button>
                    </div>
                </label>
                <label>Confirm New 4-Digit Security PIN
                    <div class="password-field-wrapper">
                        <input type="password" name="confirm_pin" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" required autocomplete="new-password" placeholder="Re-enter 4 digits">
                        <button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN"><svg class="eye-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg><svg class="eye-hide" style="display:none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 3 18 18M10.6 6.2A10.8 10.8 0 0 1 12 6c6.4 0 10 6 10 6a17 17 0 0 1-3.1 3.7M6.2 6.2C3.5 8 2 12 2 12s3.6 6 10 6c1.5 0 2.9-.3 4.1-.8"></path><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"></path></svg></button>
                    </div>
                </label>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-close-modal>Cancel</button><button type="submit" class="btn btn-primary">Save PIN</button></div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="modal" id="deleteAccountModal" role="alertdialog" aria-modal="true" aria-labelledby="deleteAccountTitle" aria-describedby="deleteAccountMessage">
    <div class="system-confirm-card">
        <h2 id="deleteAccountTitle">Delete User Account?</h2>
        <p id="deleteAccountMessage"></p>
        <div class="system-confirm-actions">
            <button type="button" data-close-modal>Cancel</button>
            <button type="button" class="system-confirm-danger" id="confirmDeleteAccount">Yes, Delete Account</button>
        </div>
    </div>
</div>

<!-- Modal: Admin Security PIN Prompt Overlay -->
<div class="pin-overlay" id="pin-overlay" aria-hidden="true">
    <div class="pin-dialog pin-verification-dialog" role="dialog" aria-modal="true" aria-labelledby="pin-title" aria-describedby="pin-desc">
        <h2 id="pin-title">Admin Security Verification</h2>
        <p id="pin-desc">Please enter your Admin PIN to authorize this account action.</p>

        <?php if (!$pinExists): ?>
            <div class="settings-notice settings-error" style="margin-bottom: 14px;">
                No Admin PIN is set yet. Please set an Admin PIN in the Admin PIN section first before modifying accounts.
            </div>
            <div class="pin-dialog-actions">
                <button type="button" class="btn btn-secondary" id="pin-cancel">Close</button>
                <a href="#admin-pin-section" class="btn btn-primary" onclick="document.getElementById('pin-cancel').click();">Go to Set PIN</a>
            </div>
        <?php else: ?>
            <label style="display: block; margin-bottom: 8px; font-weight: 600; font-size: 13px; color: var(--text);">
                Enter your 4-digit Admin PIN
                        <div class="security-pin-entry">
                            <div class="pin-digit-row security-pin-digit-group" id="verificationPinDigits" role="group" aria-label="Admin PIN, exactly 4 digits">
                                <?php for ($pinDigit = 1; $pinDigit <= 4; $pinDigit++): ?>
                                    <input class="pin-digit" type="password" inputmode="numeric" pattern="[0-9]" minlength="1" maxlength="1" autocomplete="one-time-code" aria-label="Admin PIN digit <?= $pinDigit ?> of 4">
                                <?php endfor; ?>
                            </div>
                            <button type="button" class="security-pin-toggle" data-pin-toggle="verificationPinDigits" aria-label="Show Security PIN" title="Show Security PIN" aria-pressed="false">
                                <svg data-pin-eye="show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                                <svg data-pin-eye="hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" hidden><path d="m3 3 18 18M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a15.8 15.8 0 0 1-3 3.8M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10.7 10.7 0 0 0 4-.8"/></svg>
                            </button>
                </div>
                <input id="verification-pin" type="hidden" value="">
            </label>
            <div class="pin-dialog-actions">
                <button type="button" class="btn btn-secondary" id="pin-cancel">Cancel</button>
                <button type="button" class="btn btn-primary" id="pin-verify">Confirm &amp; Authorize</button>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($isItSuperAdmin): ?>
<!-- Modal: Configure Automatic Backup -->
<div class="modal" id="configureBackupModal" role="dialog" aria-modal="true" aria-labelledby="configureBackupTitle">
    <div class="modal-dialog" style="max-width: 580px;">
        <div class="modal-header">
            <div>
                <h2 id="configureBackupTitle">Configure Automatic Daily Backup</h2>
                <p>Manage the automated server backup schedule and retention policy.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <form method="post" id="configureBackupForm" class="js-pin-protected-form" data-action-desc="updating automatic backup settings">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="update_backup_settings">

            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-field full-width">
                        <label for="autoEnabledSelect">Automatic Daily Backup Status <span style="color: var(--danger);">*</span></label>
                        <select name="auto_enabled" id="autoEnabledSelect" required>
                            <option value="1" <?= !empty($backupSettings['auto_enabled']) ? 'selected' : '' ?>>Enabled (Active Daily Schedule)</option>
                            <option value="0" <?= empty($backupSettings['auto_enabled']) ? 'selected' : '' ?>>Disabled (Inactive)</option>
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="scheduleTimeInput">Scheduled Backup Time (<?= htmlspecialchars(date_default_timezone_get(), ENT_QUOTES, 'UTF-8') ?>) <span style="color: var(--danger);">*</span></label>
                        <input type="time" name="schedule_time" id="scheduleTimeInput" value="<?= settings_h($backupSettings['schedule_time'] ?? '22:00') ?>" required>
                        <small style="color: var(--muted); font-size: 11.5px; margin-top: 3px;">Default: 22:00 (10:00 PM).</small>
                    </div>

                    <div class="form-field">
                        <label for="retentionDaysInput">Retention Period (Days) <span style="color: var(--danger);">*</span></label>
                        <input type="number" name="retention_days" id="retentionDaysInput" min="1" max="365" value="<?= (int)($backupSettings['retention_days'] ?? 30) ?>" required>
                        <small style="color: var(--muted); font-size: 11.5px; margin-top: 3px;">Default: 30 days (older automatic backups safely purged).</small>
                    </div>

                    <div class="form-field full-width">
                        <label for="secondaryDirInput">Secondary Backup Directory <span style="color: var(--muted); font-weight: normal;">(Optional)</span></label>
                        <input type="text" name="secondary_dir" id="secondaryDirInput" value="<?= settings_h($backupSettings['secondary_dir'] ?? '') ?>" placeholder="e.g. D:\KatungganBackups or external drive path">
                        <small style="color: var(--muted); font-size: 11.5px; margin-top: 3px;">Copies successful backups to a secondary folder or external drive for extra redundancy.</small>
                    </div>

                    <div class="form-field full-width" style="margin-top: 6px;">
                        <details style="background: #f8fafc; border: 1px solid var(--border); border-radius: 8px; padding: 10px 14px;">
                            <summary style="cursor: pointer; font-size: 12px; font-weight: 600; color: var(--primary);">Server Cron Setup (Advanced)</summary>
                            <div style="margin-top: 10px;">
                                <p style="font-size: 12px; color: var(--muted); margin: 0 0 6px; line-height: 1.4;">
                                    Hostinger CLI Cron Command (Schedule at <strong><?= settings_h($backupSettings['schedule_time'] ?? '22:00') ?></strong>):
                                </p>
                                <div style="background: #0f172a; color: #38bdf8; padding: 8px 10px; border-radius: 5px; font-family: monospace; font-size: 11.5px; word-break: break-all; margin-bottom: 8px;">
                                    /usr/bin/php <?= settings_h(dirname(__DIR__)) ?>/app/cron/backup.php
                                </div>
                                <small style="color: var(--muted); font-size: 11px;">
                                    Web URL Cron endpoint:
                                    <br><code style="font-size: 10.5px; word-break: break-all; color: #64748b;"><?= settings_h((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . dirname($_SERVER['SCRIPT_NAME'] ?? '') . '/cron_backup.php?token=' . ($backupSettings['cron_token'] ?? '')) ?></code>
                                </small>
                            </div>
                        </details>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Save Backup Settings</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($canAccessBackups): ?>
<!-- Modal: Restore Database Backup -->
<div class="modal" id="restoreBackupModal" role="dialog" aria-modal="true" aria-labelledby="restoreBackupTitle">
    <div class="modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="restoreBackupTitle" style="color: #dc2626;">Restore Database Backup</h2>
                <p>Disaster recovery: restore the accounting database from an SQL archive.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <form method="post" id="restoreBackupForm">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="restore_backup">

            <div class="modal-body">
                <div class="restore-warning">
                    <strong>Critical System Warning</strong>
                    <p>Restoring a database backup replaces the current database contents with the contents of the selected backup. Changes made after that backup may be lost.</p>
                </div>
                <div class="restore-warning automatic">
                    <strong>Automatic Protection</strong>
                    <p>A pre-restore safety snapshot of the current database will be created automatically before restoration begins.</p>
                </div>

                <div class="form-field full-width" id="existingBackupSelectWrap">
                    <span class="restore-password-label">Select a verified production backup</span>
                    <div class="restore-backup-list" id="restoreBackupList" role="radiogroup" aria-label="Available verified backups">
                        <?php if (empty($availableSuccessfulBackups)): ?>
                            <div class="restore-backup-empty" role="status">No verified backups found on the server.</div>
                        <?php else: ?>
                            <?php foreach ($availableSuccessfulBackups as $ab): ?>
                                <label class="restore-backup-option">
                                    <span class="restore-backup-option-content">
                                        <span class="restore-backup-date"><?= settings_h(pi_datetime($ab['created_at'])) ?></span>
                                        <span class="restore-backup-filename"><?= settings_h($ab['file_name']) ?></span>
                                        <span class="restore-backup-meta">
                                            <span>Database: <?= settings_h($ab['database_name']) ?></span>
                                            <span>Size: <?= settings_h(backup_format_size((int)$ab['file_size'])) ?></span>
                                        </span>
                                    </span>
                                    <input type="radio" name="existing_backup_id" value="<?= (int)$ab['id'] ?>" required aria-label="Select backup <?= settings_h($ab['file_name']) ?>">
                                </label>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="form-field full-width">
                    <label class="restore-password-label" for="adminRestorePassword">Confirm Your Current Login Password <span style="color: var(--danger);">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" name="admin_password" id="adminRestorePassword" required autocomplete="current-password" placeholder="Enter your current login password">
                        <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                </div>

                <?php if ($isManager): ?>
                    <div class="form-field full-width">
                        <label class="restore-password-label" for="managerRestorePin">Your Security PIN <span style="color: var(--danger);">*</span></label>
                        <div class="password-field-wrapper">
                            <input type="password" name="security_pin" id="managerRestorePin" inputmode="numeric" pattern="[0-9]{4}" minlength="4" maxlength="4" required autocomplete="current-password" <?= $managerPinState === null || !empty($managerPinState['must_change']) ? 'disabled' : '' ?>>
                            <button type="button" class="password-toggle-btn" aria-label="Show Security PIN" title="Show Security PIN" <?= $managerPinState === null || !empty($managerPinState['must_change']) ? 'disabled' : '' ?>>
                                <svg class="eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                                <svg class="eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="display:none"><path d="m3 3 18 18M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a15.8 15.8 0 0 1-3 3.8M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10.7 10.7 0 0 0 4-.8"/></svg>
                            </button>
                        </div>
                        <?php if ($managerPinState === null || !empty($managerPinState['must_change'])): ?>
                            <small class="settings-notice settings-error validation-note">Set your provisioned one-time PIN to a personal PIN before restoring backups.</small>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div class="form-field full-width">
                    <label class="restore-authorize-label">
                        <input type="checkbox" name="confirm_restore" value="1" required id="confirmRestoreCheck">
                        <span>I understand that this action replaces current database records and authorize live restoration.</span>
                    </label>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-danger" id="confirmRestoreSubmitBtn" style="background: #dc2626; border-color: #b91c1c;" disabled <?= $isManager && ($managerPinState === null || !empty($managerPinState['must_change'])) ? 'data-pin-blocked="true"' : '' ?>>
                    ⚠️ Confirm &amp; Restore Live Database
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Backup Details & Verification View -->
<div class="modal" id="backupDetailsModal" role="dialog" aria-modal="true" aria-labelledby="backupDetailsTitle">
    <div class="modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="backupDetailsTitle">Backup Archive Details</h2>
                <p>Complete metadata and verification parameters for this backup.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <div class="modal-body">
            <div style="margin-bottom: 14px;">
                <label style="font-size: 11.5px; font-weight: 600; color: var(--muted); text-transform: uppercase; letter-spacing: 0.04em; display: block; margin-bottom: 4px;">Technical Archive Filename</label>
                <div id="detailsFileName" style="font-family: monospace; font-size: 12.5px; color: #0f172a; background: #f8fafc; border: 1px solid var(--border); border-radius: 6px; padding: 8px 12px; word-break: break-all;"></div>
            </div>

            <div class="backup-details-meta" style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; font-size: 13px; margin-bottom: 16px;">
                <div><strong>Backup Type:</strong> <span id="detailsType"></span></div>
                <div><strong>File Size:</strong> <span id="detailsSize"></span></div>
                <div><strong>Created Date &amp; Time:</strong> <span id="detailsDate"></span></div>
                <div><strong>Execution Status:</strong> <span id="detailsStatus"></span></div>
                <div><strong>Tables Count:</strong> <span id="detailsTables"></span></div>
                <div><strong>Total Records:</strong> <span id="detailsRecords"></span></div>
            </div>

            <div id="detailsErrorBox" style="display: none; background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; padding: 12px; border-radius: 6px; font-size: 12.5px;">
                <strong>Failure Details:</strong>
                <p id="detailsErrorText" style="margin: 4px 0 0; font-family: monospace; white-space: pre-wrap; word-break: break-all;"></p>
            </div>
        </div>

        <div class="modal-footer" style="display: flex; justify-content: space-between; align-items: center;">
            <a href="#" id="detailsDownloadBtn" class="btn btn-primary btn-sm" style="display: none;">⬇ Download Archive</a>
            <button type="button" class="btn btn-secondary" data-close-modal style="margin-left: auto;">Close</button>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
(() => {
    const pinExists = <?= $pinExists ? 'true' : 'false' ?>;
    const overlay = document.getElementById('pin-overlay');
    const pinInput = document.getElementById('verification-pin');
    const pinDigitInputs = Array.from(document.querySelectorAll('#verificationPinDigits .pin-digit'));
    const pinDesc = document.getElementById('pin-desc');
    let pendingForm = null;

    const syncAdminPinEntry = () => {
        if (pinInput) pinInput.value = pinDigitInputs.map((input) => input.value).join('');
    };
    const resetAdminPinEntry = () => {
        pinDigitInputs.forEach((input) => { input.value = ''; });
        if (pinInput) pinInput.value = '';
        resetAdminPromptPinVisibility();
    };
    const focusAdminPinEntry = () => {
        const nextInput = pinDigitInputs.find((input) => !input.value) || pinDigitInputs[0];
        if (nextInput) nextInput.focus();
    };

    function bindDigits(inputs, sync = () => {}, enter = null) {
        inputs.forEach((input, index) => {
            input.addEventListener('focus', () => input.select());
            input.addEventListener('input', () => {
                const digits = input.value.replace(/[^0-9]/g, '');
                if (digits.length > 1) {
                    digits.slice(0, inputs.length - index).split('').forEach((digit, offset) => {
                        inputs[index + offset].value = digit;
                    });
                } else {
                    input.value = digits;
                }
                sync();
                if (input.value) inputs[index + Math.max(1, digits.length)]?.focus();
            });
            input.addEventListener('paste', event => {
                event.preventDefault();
                const digits = event.clipboardData?.getData('text') || '';
                if (!/^[0-9]+$/.test(digits) || digits.length > inputs.length) return;
                inputs.forEach((box, i) => box.value = digits[i] || '');
                sync();
                inputs[Math.min(digits.length, inputs.length - 1)].focus();
            });
            input.addEventListener('keydown', event => {
                if (event.key === 'Enter' && enter) {
                    event.preventDefault();
                    enter();
                } else if (event.key === 'Backspace' && !input.value && index) {
                    event.preventDefault();
                    inputs[index - 1].value = '';
                    inputs[index - 1].focus();
                    sync();
                } else if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                    event.preventDefault();
                    inputs[index + (event.key === 'ArrowLeft' ? -1 : 1)]?.focus();
                }
            });
        });
    }
    function bindPinVisibility(toggle, inputs) {
        if (!toggle || !inputs.length) return () => {};
        const showEye = toggle.querySelector('[data-pin-eye="show"]');
        const hideEye = toggle.querySelector('[data-pin-eye="hide"]');
        const setVisible = visible => {
            inputs.forEach(input => { input.type = visible ? 'text' : 'password'; });
            if (showEye) showEye.hidden = visible;
            if (hideEye) hideEye.hidden = !visible;
            const label = visible ? 'Hide Security PIN' : 'Show Security PIN';
            toggle.setAttribute('aria-label', label);
            toggle.setAttribute('title', label);
            toggle.setAttribute('aria-pressed', visible ? 'true' : 'false');
        };
        toggle.addEventListener('click', event => {
            event.preventDefault();
            event.stopPropagation();
            setVisible(inputs[0]?.type === 'password');
        });
        setVisible(false);
        return () => setVisible(false);
    }
    function createSecurityPinWidget(rowId, hiddenId, confirmButtonId) {
        const row = document.getElementById(rowId);
        const hidden = document.getElementById(hiddenId);
        const inputs = Array.from(row?.querySelectorAll('.pin-digit') || []);
        const confirmButton = document.getElementById(confirmButtonId);
        const toggle = document.querySelector(`[data-pin-toggle="${rowId}"]`);
        const resetVisibility = bindPinVisibility(toggle, inputs);
        const sync = () => {
            const pin = inputs.map(input => input.value).join('');
            if (hidden) hidden.value = pin;
            if (confirmButton) confirmButton.disabled = !/^[0-9]{4}$/.test(pin);
        };
        bindDigits(inputs, sync, () => confirmButton?.click());
        sync();
        return {
            get value() { return hidden?.value || ''; },
            clear() {
                inputs.forEach(input => { input.value = ''; input.type = 'password'; });
                if (hidden) hidden.value = '';
                resetVisibility();
                sync();
            },
            focus() { (inputs.find(input => !input.value) || inputs[0])?.focus(); }
        };
    }
    window.KCRPinWidgetFactory = createSecurityPinWidget;
    bindDigits(pinDigitInputs, syncAdminPinEntry, () => document.getElementById('pin-verify')?.click());
    const adminPromptPinToggle = document.querySelector('[data-pin-toggle="verificationPinDigits"]');
    const resetAdminPromptPinVisibility = bindPinVisibility(adminPromptPinToggle, pinDigitInputs);

    // Preserve the existing field names while presenting each Security PIN as four digits.
    document.querySelectorAll('.admin-pin-change input[type=password]').forEach(field => {
        const row = document.createElement('span');
        row.className = 'pin-digit-row';
        row.dataset.pinCount = String(field.maxLength);
        row.setAttribute('role', 'group');
        const label = field.labels[0]?.textContent.trim() || 'PIN';
        row.setAttribute('aria-label', label);
        const form = field.form;
        const boxes = Array.from({length: field.maxLength}, (_, i) => {
            const box = document.createElement('input');
            box.className = 'pin-digit';
            box.type = 'password';
            box.inputMode = 'numeric';
            box.autocomplete = 'off';
            box.maxLength = 1;
            box.required = i < field.minLength && !(field.name === 'current_pin' && !pinExists && field.closest('.admin-pin-change'));
            box.setAttribute('aria-label', label + ', digit ' + (i + 1));
            if (!i && field.id) box.id = field.id;
            row.append(box);
            return box;
        });
        const pinEntry = document.createElement('div');
        pinEntry.className = 'security-pin-entry';
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'security-pin-toggle';
        toggle.setAttribute('aria-label', 'Show Security PIN');
        toggle.setAttribute('title', 'Show Security PIN');
        toggle.setAttribute('aria-pressed', 'false');
        toggle.innerHTML = '<svg data-pin-eye="show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg><svg data-pin-eye="hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" hidden><path d="m3 3 18 18M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.9 5.2A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a15.8 15.8 0 0 1-3 3.8M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7a10.7 10.7 0 0 0 4-.8"/></svg>';
        field.replaceWith(row);
        row.replaceWith(pinEntry);
        pinEntry.append(row, toggle);
        bindPinVisibility(toggle, boxes);
        bindDigits(boxes, () => {
            if (field.minLength === field.maxLength) return;
            const last = boxes.map(box => box.value !== '').lastIndexOf(true);
            boxes.forEach((box, i) => box.required = i < field.minLength || i <= last);
        });
        form.addEventListener('formdata', event => {
            event.formData.set(field.name, boxes.map(box => box.value).join(''));
        });
    });

    const userAccountToast = document.getElementById('userAccountToast');
    if (userAccountToast) window.setTimeout(() => userAccountToast.remove(), 4000);

    const addUserForm = document.getElementById('addUserForm');
    const confirmAddUserModal = document.getElementById('confirmAddUserModal');
    const confirmAddUserDetails = document.getElementById('confirmAddUserDetails');
    const confirmUserCreationInput = document.getElementById('confirmUserCreationInput');
    const cancelAddUserConfirmationBtn = document.getElementById('cancelAddUserConfirmationBtn');
    const confirmAddUserCreationBtn = document.getElementById('confirmAddUserCreationBtn');

    if (addUserForm && confirmAddUserModal && confirmUserCreationInput && addUserForm.dataset.creationConfirmBound !== 'true') {
        addUserForm.dataset.creationConfirmBound = 'true';
        const closeAddUserConfirmation = () => {
            confirmAddUserModal.classList.remove('open');
            confirmUserCreationInput.value = '0';
            document.getElementById('addFullName')?.focus();
        };

        addUserForm.addEventListener('submit', (event) => {
            if (confirmUserCreationInput.value === '1') return;
            event.preventDefault();

            if (confirmAddUserDetails) {
                confirmAddUserDetails.replaceChildren();
                [
                    ['Full Name', document.getElementById('addFullName')?.value.trim() || ''],
                    ['Username', document.getElementById('addUsername')?.value.trim() || ''],
                    ['Role', document.getElementById('addRoleId')?.selectedOptions[0]?.textContent.trim() || ''],
                    ['Status', document.getElementById('addStatus')?.value || ''],
                    ['Temporary Password', 'Set (not displayed)'],
                ].forEach(([label, value]) => {
                    const item = document.createElement('div');
                    item.className = 'general-settings-change';
                    const heading = document.createElement('strong');
                    heading.textContent = label;
                    const detail = document.createElement('div');
                    detail.textContent = value;
                    item.append(heading, detail);
                    confirmAddUserDetails.appendChild(item);
                });
            }

            confirmAddUserModal.classList.add('open');
            confirmAddUserCreationBtn?.focus();
        });

        cancelAddUserConfirmationBtn?.addEventListener('click', closeAddUserConfirmation);
        document.getElementById('closeAddUserConfirmationBtn')?.addEventListener('click', closeAddUserConfirmation);
        confirmAddUserModal.addEventListener('click', (event) => {
            if (event.target === confirmAddUserModal) closeAddUserConfirmation();
        });
        confirmAddUserCreationBtn?.addEventListener('click', () => {
            confirmUserCreationInput.value = '1';
            confirmAddUserModal.classList.remove('open');
            addUserForm.requestSubmit();
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && confirmAddUserModal.classList.contains('open')) {
                closeAddUserConfirmation();
            }
        });
    }

    const openModal = (modal) => {
        if (!modal) return;
        modal.classList.add('show');
        document.body.style.overflow = 'hidden';
    };

    const deleteModal = document.getElementById('deleteAccountModal');
    let resetPasswordPinGrant = '';
    let resetPasswordGrantTarget = '';
    let resetPasswordPinGeneration = 0;
    const revokeResetPasswordPinGrant = () => {
        if (!resetPasswordGrantTarget) return;
        const body = new URLSearchParams({
            _csrf: document.querySelector('#resetPasswordForm [name="_csrf"]')?.value || '',
            action: 'cancel_password_reset_pin',
            id: resetPasswordGrantTarget
        });
        if (resetPasswordPinGrant) body.set('grant', resetPasswordPinGrant);
        resetPasswordPinGrant = '';
        resetPasswordGrantTarget = '';
        const grantField = document.getElementById('resetPasswordPinGrant');
        if (grantField) grantField.value = '';
        fetch('settings.php', { method: 'POST', body, credentials: 'same-origin', cache: 'no-store' }).catch(() => {});
    };
    let deleteForm = null;
    const closeModal = (modal, preserveResetPasswordGrant = false) => {
        if (!modal) return;
        if (modal.id === 'resetPasswordPinModal' && !preserveResetPasswordGrant) resetPasswordPinGeneration++;
        if (!preserveResetPasswordGrant && (modal.id === 'resetPasswordPinModal' || modal.id === 'resetPasswordModal')) revokeResetPasswordPinGrant();
        if (modal === deleteModal) deleteForm = null;
        modal.classList.remove('show');
        if (modal.classList.contains('admin-pin-change')) modal.dispatchEvent(new Event('pin-close'));
        document.body.style.overflow = '';
    };

    // Close on backdrop or data-close-modal
    document.addEventListener('click', (e) => {
        if (e.target.matches('[data-close-modal]') || e.target.closest('[data-close-modal]')) {
            const openModalEl = e.target.closest('.modal');
            if (openModalEl) closeModal(openModalEl);
        }
        if (e.target.classList.contains('modal') && e.target.classList.contains('show')) {
            closeModal(e.target);
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            document.querySelectorAll('.modal.show').forEach(closeModal);
            if (overlay && overlay.classList.contains('open')) {
                document.getElementById('pin-cancel').click();
            }
        }
    });

    // Edit User Modal Trigger
    const editUserModal = document.getElementById('editUserModal');
    document.querySelectorAll('.js-edit-user').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.getElementById('editUserId').value = btn.dataset.id;
            document.getElementById('editFullName').value = btn.dataset.fullname;
            document.getElementById('editUsername').value = btn.dataset.username;
            const roleSelect = document.getElementById('editRoleId');
            const legacyRoleHint = document.getElementById('editLegacyStaffRole');
            const legacyRoleId = document.getElementById('editLegacyStaffRoleId');
            const isLegacyStaff = btn.dataset.roleName === 'Staff';
            roleSelect.disabled = isLegacyStaff;
            roleSelect.hidden = isLegacyStaff;
            roleSelect.dataset.initialRoleId = btn.dataset.roleId || '';
            if (isLegacyStaff) {
                roleSelect.removeAttribute('name');
                legacyRoleId.name = 'role_id';
                legacyRoleId.value = btn.dataset.roleId || '';
                legacyRoleId.dataset.initialRoleId = btn.dataset.roleId || '';
                legacyRoleId.disabled = false;
                legacyRoleHint.hidden = false;
            } else {
                roleSelect.name = 'role_id';
                roleSelect.value = btn.dataset.roleId;
                legacyRoleId.removeAttribute('name');
                legacyRoleId.disabled = true;
                legacyRoleHint.hidden = true;
            }
            document.getElementById('editStatus').value = btn.dataset.status;

            const statusSelect = document.getElementById('editStatus');
            statusSelect.disabled = true;

            openModal(editUserModal);
        });
    });

    const managerPinModal = document.getElementById('managerRolePinModal');
    const managerPinWidget = createSecurityPinWidget('managerRolePinDigits', 'managerRolePinInput', 'managerRolePinAuthorize');
    const managerPinError = document.getElementById('managerRolePinError');
    let managerPinPendingForm = null;
    let managerPinSubmitting = false;
    const closeManagerPinModal = () => {
        const returnFocus = managerPinPendingForm?.querySelector('[type="submit"]');
        managerPinModal?.classList.remove('open');
        managerPinModal?.setAttribute('aria-hidden', 'true');
        managerPinWidget.clear();
        if (managerPinError) { managerPinError.hidden = true; managerPinError.textContent = ''; }
        managerPinPendingForm = null;
        managerPinSubmitting = false;
        returnFocus?.focus();
    };
    document.querySelectorAll('.js-manager-pin-confirm').forEach(form => {
        form.addEventListener('submit', event => {
            if (event.defaultPrevented || form.dataset.managerPinVerified === 'true') return;
            const needsPin = form.id !== 'editUserForm'
                || String(form.elements.role_id?.value || '') !== String(form.elements.role_id?.dataset.initialRoleId || '');
            if (!needsPin) return;
            event.preventDefault();
            managerPinPendingForm = form;
            const description = managerPinModal?.querySelector('#managerRolePinDescription');
            if (description) description.textContent = `Enter your current 4-digit Security PIN to authorize ${form.dataset.actionDesc || 'this role or permission change'}.`;
            if (managerPinModal) {
                managerPinModal.classList.add('open');
                managerPinModal.setAttribute('aria-hidden', 'false');
                managerPinWidget.clear();
                managerPinWidget.focus();
            }
        });
    });
    document.getElementById('managerRolePinCancel')?.addEventListener('click', closeManagerPinModal);
    document.getElementById('managerRolePinAuthorize')?.addEventListener('click', () => {
        const form = managerPinPendingForm;
        if (!form || managerPinSubmitting) return;
        const pin = managerPinWidget.value;
        if (!/^[0-9]{4}$/.test(pin)) {
            if (managerPinError) {
                managerPinError.textContent = 'Enter your 4-digit Security PIN.';
                managerPinError.hidden = false;
            }
            managerPinWidget.focus();
            return;
        }
        const hiddenPin = form.querySelector('[name="manager_security_pin"]');
        if (!hiddenPin) return;
        hiddenPin.value = pin;
        managerPinWidget.clear();
        form.dataset.managerPinVerified = 'true';
        managerPinSubmitting = true;
        managerPinModal?.classList.remove('open');
        managerPinModal?.setAttribute('aria-hidden', 'true');
        if (form.id === 'rolePermissionEditor') {
            const saveButton = document.getElementById('roleAccessSave');
            if (saveButton) { saveButton.disabled = true; saveButton.textContent = 'Saving…'; }
        }
        form.requestSubmit();
    });
    managerPinModal?.addEventListener('click', event => {
        if (event.target === managerPinModal) closeManagerPinModal();
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && managerPinModal?.classList.contains('open')) {
            event.preventDefault();
            closeManagerPinModal();
        }
    });

    // Reset Password Modal Trigger
    const resetPasswordModal = document.getElementById('resetPasswordModal');
    const resetPasswordForm = document.getElementById('resetPasswordForm');
    const resetPasswordPinModal = document.getElementById('resetPasswordPinModal');
    const resetPasswordPinError = document.getElementById('resetPasswordPinError');
    const resetPasswordPinVerifyButton = document.getElementById('verifyResetPasswordPin');
    const resetPasswordPinWidget = createSecurityPinWidget('resetPasswordPinDigits', 'resetPasswordSecurityPin', 'verifyResetPasswordPin');
    resetPasswordPinModal?.addEventListener('pin-close', () => resetPasswordPinWidget.clear());
    const resetTemporaryPassword = document.getElementById('resetTemporaryPassword');
    const resetTemporaryPasswordConfirm = document.getElementById('resetTemporaryPasswordConfirm');
    const setResetPasswordEntryEnabled = (enabled) => {
        [resetTemporaryPassword, resetTemporaryPasswordConfirm].forEach(input => {
            if (input) input.disabled = !enabled;
        });
        const submitButton = document.getElementById('submitResetPassword');
        if (submitButton) submitButton.disabled = !enabled;
    };
    setResetPasswordEntryEnabled(false);
    const syncResetPasswordConfirmation = () => {
        if (!resetTemporaryPasswordConfirm) return;
        resetTemporaryPasswordConfirm.setCustomValidity(
            resetTemporaryPasswordConfirm.value !== '' && resetTemporaryPassword?.value !== resetTemporaryPasswordConfirm.value
                ? 'Temporary password and confirmation do not match.'
                : ''
        );
    };
    resetTemporaryPassword?.addEventListener('input', syncResetPasswordConfirmation);
    resetTemporaryPasswordConfirm?.addEventListener('input', syncResetPasswordConfirmation);
    resetPasswordForm?.addEventListener('submit', event => {
        syncResetPasswordConfirmation();
        if (!resetPasswordForm.checkValidity()) {
            event.preventDefault();
            resetPasswordForm.reportValidity();
        }
    });
    document.querySelectorAll('.js-reset-pass').forEach((btn) => {
        btn.addEventListener('click', () => {
            const uid = btn.dataset.id;
            setResetPasswordEntryEnabled(false);
            resetPasswordPinGeneration++;
            revokeResetPasswordPinGrant();
            resetPasswordGrantTarget = String(uid || '');
            document.getElementById('resetUserId').value = uid;
            document.getElementById('resetPinTargetId').value = uid;
            resetPasswordPinWidget.clear();
            if (resetPasswordPinError) { resetPasswordPinError.textContent = ''; resetPasswordPinError.hidden = true; }
            if (resetTemporaryPassword) resetTemporaryPassword.value = '';
            if (resetTemporaryPasswordConfirm) {
                resetTemporaryPasswordConfirm.value = '';
                resetTemporaryPasswordConfirm.setCustomValidity('');
            }
            resetPasswordForm?.querySelectorAll('.password-field-wrapper').forEach(wrapper => {
                const input = wrapper.querySelector('input');
                const button = wrapper.querySelector('.password-toggle-btn');
                if (input) input.type = 'password';
                if (button) {
                    button.setAttribute('aria-label', 'Show password');
                    button.setAttribute('title', 'Show password');
                    const eyeShow = button.querySelector('.eye-show');
                    const eyeHide = button.querySelector('.eye-hide');
                    if (eyeShow && eyeHide) { eyeShow.style.display = 'block'; eyeHide.style.display = 'none'; }
                }
            });
            <?php if ($requiresAccountPin): ?>
            openModal(resetPasswordPinModal);
            resetPasswordPinWidget.focus();
            <?php else: ?>
            setResetPasswordEntryEnabled(true);
            openModal(resetPasswordModal);
            resetTemporaryPassword?.focus();
            <?php endif; ?>
        });
    });

    resetPasswordPinVerifyButton?.addEventListener('click', async () => {
        const targetId = document.getElementById('resetPinTargetId')?.value || '';
        const pin = resetPasswordPinWidget.value;
        if (!/^[0-9]{4}$/.test(pin)) {
            if (resetPasswordPinError) { resetPasswordPinError.textContent = 'Enter your 4-digit Security PIN.'; resetPasswordPinError.hidden = false; }
            resetPasswordPinWidget.focus();
            return;
        }
        resetPasswordPinVerifyButton.disabled = true;
        resetPasswordPinVerifyButton.textContent = 'Verifying…';
        const requestGeneration = resetPasswordPinGeneration;
        if (resetPasswordPinError) resetPasswordPinError.hidden = true;
        try {
            const body = new URLSearchParams({
                _csrf: resetPasswordForm?.elements.namedItem('_csrf')?.value || '',
                action: 'verify_password_reset_pin',
                id: targetId,
                security_pin: pin
            });
            const response = await fetch('settings.php', {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: { 'Accept': 'application/json' }, body
            });
            const result = await response.json();
            if (!response.ok || !result.grant) throw new Error(result.error || 'Security PIN verification failed.');
            if (requestGeneration !== resetPasswordPinGeneration || !resetPasswordPinModal?.classList.contains('show')) {
                const cancelBody = new URLSearchParams({
                    _csrf: resetPasswordForm?.elements.namedItem('_csrf')?.value || '',
                    action: 'cancel_password_reset_pin', id: targetId, grant: result.grant
                });
                fetch('settings.php', { method: 'POST', body: cancelBody, credentials: 'same-origin', cache: 'no-store' }).catch(() => {});
                return;
            }
            resetPasswordPinGrant = result.grant;
            resetPasswordGrantTarget = targetId;
            const grantField = document.getElementById('resetPasswordPinGrant');
            if (grantField) grantField.value = result.grant;
            setResetPasswordEntryEnabled(true);
            closeModal(resetPasswordPinModal, true);
            openModal(resetPasswordModal);
            resetTemporaryPassword?.focus();
        } catch (error) {
            if (resetPasswordPinError) {
                resetPasswordPinError.textContent = error.message || 'Unable to verify the Security PIN.';
                resetPasswordPinError.hidden = false;
            }
            resetPasswordPinWidget.focus();
        } finally {
            resetPasswordPinWidget.clear();
            resetPasswordPinVerifyButton.textContent = 'Confirm';
        }
    });

    document.querySelectorAll('.js-delete-account').forEach(form => {
        form.addEventListener('submit', event => {
            if (form.elements.confirm_delete.value === form.elements.id.value) return;
            event.preventDefault();
            deleteForm = form;
            document.getElementById('deleteAccountMessage').textContent =
                `Are you sure you want to delete user account '${form.dataset.username}'? This cannot be undone.`;
            openModal(deleteModal);
            deleteModal.querySelector('[data-close-modal]').focus();
        });
    });
    document.getElementById('confirmDeleteAccount').addEventListener('click', () => {
        const form = deleteForm;
        if (!form) return;
        closeModal(deleteModal);
        form.elements.confirm_delete.value = form.elements.id.value;
        form.requestSubmit();
        form.elements.confirm_delete.value = '';
    });

    // Intercept all protected forms for Admin PIN confirmation
    document.querySelectorAll('.js-pin-protected-form').forEach((form) => {
        form.addEventListener('submit', (e) => {
            if (e.defaultPrevented) return;
            if (!pinExists) {
                e.preventDefault();
                pendingForm = null;
                if (pinDesc) pinDesc.textContent = 'An Admin PIN is required before making account changes. Please set your Admin PIN first.';
                overlay.classList.add('open');
                overlay.setAttribute('aria-hidden', 'false');
                return;
            }

            e.preventDefault();
            pendingForm = form;
            const desc = form.dataset.actionDesc ? `Confirm ${form.dataset.actionDesc} with Admin PIN.` : 'Please enter your Admin PIN to authorize this action.';
            if (pinDesc) pinDesc.textContent = desc;

            resetAdminPinEntry();
            overlay.classList.add('open');
            overlay.setAttribute('aria-hidden', 'false');
            if (pinDigitInputs.length > 0) setTimeout(focusAdminPinEntry, 50);
        });
    });

    const changePinButton = document.getElementById('changeAdminPin');
    if (changePinButton) {
        const changeModal = document.getElementById('adminPin-change');
        const success = document.getElementById('adminPin-success');
        const form = changeModal?.querySelector('form');
        const submit = form?.querySelector('[type=submit]');
        const notice = form?.querySelector('[role=alert]');
        let grant = '';
        let generation = 0;
        const send = data => fetch('settings.php', {
            method: 'POST', body: data, credentials: 'same-origin', cache: 'no-store',
            headers: { 'Accept': 'application/json' }
        }).then(async response => {
            const result = await response.json();
            if (!response.ok && !result.error) throw new Error('The PIN request could not be completed.');
            return result;
        });
        const showError = message => {
            if (!notice) return;
            const note = document.createElement('span');
            note.className = 'validation-note';
            note.textContent = message;
            notice.replaceChildren(note);
            notice.hidden = false;
        };
        changePinButton.addEventListener('click', () => {
            if (!changeModal) return;
            openModal(changeModal);
            notice.hidden = true;
            changeModal.querySelector('[name="current_pin"]')?.focus();
        });
        changeModal?.addEventListener('pin-close', () => {
            generation++;
            form?.reset();
            form?.querySelectorAll('.pin-digit').forEach(input => { input.value = ''; });
            if (notice) { notice.hidden = true; notice.replaceChildren(); }
            if (submit) { submit.disabled = false; submit.textContent = 'Save PIN'; }
            if (grant && form) {
                const data = new FormData();
                data.set('_csrf', form.elements._csrf.value);
                data.set('action', 'cancel_admin_pin_change');
                data.set('grant', grant);
                grant = '';
                send(data).catch(() => {});
            }
            changePinButton.focus();
        });
        form?.addEventListener('submit', async event => {
            event.preventDefault();
            if (!submit || submit.disabled) return;
            if (!form.checkValidity()) {
                form.reportValidity();
                return;
            }
            const digitRows = Array.from(form.querySelectorAll('.pin-digit-row'));
            const readPinRow = row => Array.from(row?.querySelectorAll('.pin-digit') || [])
                .map(input => input.value).join('');
            const currentPin = readPinRow(digitRows[0]);
            const newPin = readPinRow(digitRows[1]);
            const confirmPin = readPinRow(digitRows[2]);
            if (pinExists && !/^[0-9]{4}$/.test(currentPin)) {
                showError('Enter exactly 4 digits for the current Admin Security PIN.');
                const currentDigitBoxes = Array.from(digitRows[0]?.querySelectorAll('.pin-digit') || []);
                currentDigitBoxes[Math.min(currentPin.length, Math.max(0, currentDigitBoxes.length - 1))]?.focus();
                return;
            }
            if (!/^[0-9]{4}$/.test(newPin)) {
                showError('Enter a new Security PIN containing exactly four digits.');
                digitRows[1]?.querySelector('.pin-digit')?.focus();
                return;
            }
            if (newPin !== confirmPin) {
                showError('The new Security PIN and confirmation do not match.');
                digitRows[2]?.querySelector('.pin-digit')?.focus();
                return;
            }

            const request = generation;
            submit.disabled = true;
            submit.textContent = 'Saving…';
            if (notice) { notice.hidden = true; notice.replaceChildren(); }
            try {
                const verifyData = new FormData(form);
                verifyData.set('action', 'verify_admin_pin_change');
                verifyData.set('current_pin', currentPin);
                const verification = await send(verifyData);
                if (request !== generation) return;
                if (verification.error || !verification.grant) {
                    showError(verification.error || 'Current PIN verification could not be completed.');
                    digitRows[0]?.querySelector('.pin-digit')?.focus();
                    return;
                }

                grant = verification.grant;
                const saveData = new FormData(form);
                saveData.set('action', 'set_pin');
                saveData.set('grant', grant);
                saveData.delete('current_pin');
                saveData.set('pin', newPin);
                saveData.set('pin_confirm', confirmPin);
                const saved = await send(saveData);
                if (request !== generation) return;
                if (saved.error || !saved.ok) {
                    showError(saved.error || 'The new Security PIN could not be saved. Please try again.');
                    return;
                }

                grant = '';
                closeModal(changeModal);
                openModal(success);
            } catch (error) {
                if (request === generation) showError(error.message || 'Could not confirm the request. Reload Settings and try again.');
            } finally {
                if (request === generation && submit) {
                    submit.disabled = false;
                    submit.textContent = 'Save PIN';
                }
            }
        });
        success.addEventListener('pin-close', () => {
            if (!pinExists) location.assign('settings.php?tab=security');
            else changePinButton.focus();
        });
    }

    const cancelBtn = document.getElementById('pin-cancel');
    if (cancelBtn) {
        cancelBtn.addEventListener('click', () => {
            pendingForm = null;
            resetAdminPinEntry();
            overlay.classList.remove('open');
            overlay.setAttribute('aria-hidden', 'true');
        });
    }

    const verifyBtn = document.getElementById('pin-verify');
        if (verifyBtn && pinInput) {
        verifyBtn.addEventListener('click', () => {
            if (!pendingForm || !/^[0-9]{4}$/.test(pinInput.value)) {
                focusAdminPinEntry();
                return;
            }
            let hidden = pendingForm.querySelector('[name="admin_pin"]');
            if (!hidden) {
                hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = 'admin_pin';
                pendingForm.appendChild(hidden);
            }
            hidden.value = pinInput.value;
            overlay.classList.remove('open');
            overlay.setAttribute('aria-hidden', 'true');
            const form = pendingForm;
            pendingForm = null;
            if (form.matches('.js-delete-account')) form.elements.confirm_delete.value = form.elements.id.value;
            form.submit();
            hidden.value = '';
            resetAdminPinEntry();
            if (form.matches('.js-delete-account')) form.elements.confirm_delete.value = '';
        });

    }

    // Toggle password / PIN visibility for all password fields in settings
    document.querySelectorAll('.password-toggle-btn').forEach((btn) => {
        // The Add New User modal uses a separate delegated handler so its
        // controls remain clickable even when this larger initializer exits early.
        if (btn.closest('#addUserModal')) return;
        btn.addEventListener('click', () => {
            const wrapper = btn.closest('.password-field-wrapper');
            if (!wrapper) return;
            const input = wrapper.querySelector('input');
            if (!input) return;

            const isPass = input.getAttribute('type') === 'password';
            input.setAttribute('type', isPass ? 'text' : 'password');

            const isPin = (input.id && input.id.includes('pin')) || (input.name && input.name.includes('pin'));
            const term = isPin ? 'Security PIN' : 'password';
            const label = isPass ? `Hide ${term}` : `Show ${term}`;
            btn.setAttribute('aria-label', label);
            btn.setAttribute('title', label);
            const toggleText = btn.querySelector('.password-toggle-label');
            if (toggleText) toggleText.textContent = isPass ? 'Hide' : 'Show';

            const eyeShow = btn.querySelector('.eye-show');
            const eyeHide = btn.querySelector('.eye-hide');
            if (eyeShow && eyeHide) {
                eyeShow.style.display = isPass ? 'none' : 'block';
                eyeHide.style.display = isPass ? 'block' : 'none';
            }
        });
    });

    // Pop-up modal handler for errors (e.g. invalid Admin PIN)
    const errorOverlay = document.getElementById('settingsErrorOverlay');
    const errorCloseBtn = document.getElementById('settingsErrorCloseBtn');
    if (errorOverlay && errorCloseBtn) {
        const dismissError = () => {
            errorOverlay.classList.remove('open');
            errorOverlay.style.display = 'none';
            <?php if ($reopenAddUserAfterError): ?>
            openModal(addUserModal);
            addUserForm?.querySelector('#addFullName')?.focus();
            <?php endif; ?>

        };

        errorCloseBtn.addEventListener('click', dismissError);
        errorOverlay.addEventListener('click', (e) => {
            if (e.target === errorOverlay) dismissError();
        });
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && errorOverlay.classList.contains('open')) {
                dismissError();
            }
        });
    }

    // Backup Modals Handlers
    document.querySelectorAll('form').forEach((form) => {
        if (form.querySelector('input[name="action"][value="create_backup"]')) {
            form.addEventListener('submit', () => {
                if (form.dataset.backupSubmitting === 'true') return;
                form.dataset.backupSubmitting = 'true';
                const submit = form.querySelector('button[type="submit"]');
                if (submit) {
                    submit.disabled = true;
                    submit.setAttribute('aria-busy', 'true');
                    submit.textContent = form.querySelector('input[name="download_now"]')
                        ? 'Preparing download…' : 'Creating backup…';
                }
            });
        }
    });

    const openConfigureBackupBtn = document.getElementById('openConfigureBackupBtn');
    const configureBackupModal = document.getElementById('configureBackupModal');
    if (openConfigureBackupBtn && configureBackupModal) {
        openConfigureBackupBtn.addEventListener('click', () => {
            openModal(configureBackupModal);
        });
    }

    const openRestoreBackupBtn = document.getElementById('openRestoreBackupBtn');
    const restoreBackupModal = document.getElementById('restoreBackupModal');
    if (openRestoreBackupBtn && restoreBackupModal) {
        openRestoreBackupBtn.addEventListener('click', () => {
            openModal(restoreBackupModal);
        });
    }

    const restoreBackupForm = document.getElementById('restoreBackupForm');
    if (restoreBackupForm) {
        const restoreSubmitButton = document.getElementById('confirmRestoreSubmitBtn');
        const restoreConfirmCheckbox = document.getElementById('confirmRestoreCheck');
        const restorePasswordInput = document.getElementById('adminRestorePassword');
        const restorePinInput = document.getElementById('managerRestorePin');
        const restoreBackupRadios = Array.from(restoreBackupForm.querySelectorAll('input[name="existing_backup_id"]'));

        const syncRestoreBackupState = () => {
            const selectedBackup = restoreBackupRadios.some((radio) => radio.checked && radio.value !== '');
            const authorized = Boolean(restoreConfirmCheckbox?.checked);
            const hasPassword = Boolean(restorePasswordInput?.value.trim());
            const pinReady = !restorePinInput || (!restorePinInput.disabled && /^\d{4}$/.test(restorePinInput.value));
            const pinBlocked = restoreSubmitButton?.dataset.pinBlocked === 'true';

            restoreBackupRadios.forEach((radio) => {
                radio.closest('.restore-backup-option')?.classList.toggle('is-selected', radio.checked);
            });

            if (restoreSubmitButton && restoreBackupForm.dataset.submitting !== 'true') {
                restoreSubmitButton.disabled = pinBlocked || !selectedBackup || !authorized || !hasPassword || !pinReady;
            }
        };

        restoreBackupForm.addEventListener('input', syncRestoreBackupState);
        restoreBackupForm.addEventListener('change', syncRestoreBackupState);
        syncRestoreBackupState();

        restoreBackupForm.addEventListener('submit', function (e) {
            if (restoreBackupForm.dataset.systemConfirmApproved === 'true') {
                delete restoreBackupForm.dataset.systemConfirmApproved;
                restoreBackupForm.dataset.submitting = 'true';
                if (restoreSubmitButton) {
                    restoreSubmitButton.disabled = true;
                    restoreSubmitButton.setAttribute('aria-busy', 'true');
                    restoreSubmitButton.textContent = 'Restoring database…';
                }
                return;
            }
            e.preventDefault();
            syncRestoreBackupState();
            if (!restoreBackupForm.reportValidity() || restoreSubmitButton?.disabled) return;
            window.KatungganMessage.confirm('CONFIRM DATABASE RESTORATION:\n\nAre you sure you want to restore the database?\n\nThis will replace all current accounting records, inventory transactions, and sales data with the contents of the selected backup archive.\n\nA safety pre-restore backup snapshot will be created automatically before proceeding.').then((confirmed) => {
                if (!confirmed) return;
                restoreBackupForm.dataset.systemConfirmApproved = 'true';
                restoreBackupForm.requestSubmit();
            });
        });
    }

    // View Backup Details
    const backupDetailsModal = document.getElementById('backupDetailsModal');
    const detailsDownloadBtn = document.getElementById('detailsDownloadBtn');
    document.querySelectorAll('.js-view-backup-details').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.getElementById('detailsFileName').textContent = btn.dataset.filename || '—';
            document.getElementById('detailsType').textContent = btn.dataset.type || '—';
            document.getElementById('detailsSize').textContent = btn.dataset.size || '—';
            document.getElementById('detailsDate').textContent = btn.dataset.date || '—';
            document.getElementById('detailsStatus').textContent = btn.dataset.status || '—';
            document.getElementById('detailsTables').textContent = btn.dataset.tables ? btn.dataset.tables + ' tables' : '—';
            document.getElementById('detailsRecords').textContent = btn.dataset.records ? Number(btn.dataset.records).toLocaleString() + ' rows' : '—';

            if (detailsDownloadBtn) {
                if (btn.dataset.download) {
                    detailsDownloadBtn.href = btn.dataset.download;
                    detailsDownloadBtn.style.display = 'inline-flex';
                } else {
                    detailsDownloadBtn.style.display = 'none';
                }
            }

            const errBox = document.getElementById('detailsErrorBox');
            const errText = document.getElementById('detailsErrorText');
            if (btn.dataset.error && btn.dataset.error.trim().length > 0) {
                errText.textContent = btn.dataset.error;
                errBox.style.display = 'block';
            } else {
                errBox.style.display = 'none';
                errText.textContent = '';
            }

            openModal(backupDetailsModal);
        });
    });

    overlay.addEventListener('click', (e) => {
        if (e.target === overlay && cancelBtn) cancelBtn.click();
    });
})();
</script>
<script>
(() => {
    const section = document.getElementById('section-roles');
    const form = document.getElementById('rolePermissionEditor');
    const statesNode = document.getElementById('roleAccessStates');
    const roleButtons = Array.from(section?.querySelectorAll('.role-access-pill') || []);
    const editButton = document.getElementById('roleAccessEdit');
    const resetButton = document.getElementById('roleAccessReset');
    const cancelButton = document.getElementById('roleAccessCancel');
    const saveButton = document.getElementById('roleAccessSave');
    const unsavedNotice = document.getElementById('roleAccessUnsaved');
    const grantInput = form?.querySelector('[name="role_edit_grant"]');
    const pinModal = document.getElementById('rolePermissionPinModal');
    const pinWidget = window.KCRPinWidgetFactory?.('rolePermissionPinDigits', 'rolePermissionPinInput', 'rolePermissionPinVerify');
    const pinError = document.getElementById('rolePermissionPinError');
    const renameForm = document.getElementById('roleAccessRenameForm');
    const renameInput = document.getElementById('departmentRoleName');
    if (!section || !form || !statesNode || section.dataset.roleAccessBound === 'true') return;
    section.dataset.roleAccessBound = 'true';

    let savedStates = {};
    try { savedStates = JSON.parse(statesNode.textContent || '{}'); } catch (_) { savedStates = {}; }
    let currentRoleId = String(form.elements.role_id.value || roleButtons.find(button => button.getAttribute('aria-selected') === 'true')?.dataset.roleId || '');
    const permissionInputs = Array.from(form.querySelectorAll('[data-role-permission]'));
    const roleNameById = Object.fromEntries(roleButtons.map(button => [button.dataset.roleId, button.dataset.roleName || '']));
    const roleCanRename = id => roleButtons.find(button => button.dataset.roleId === String(id))?.dataset.roleRenamable === 'true';
    const roleNameInput = () => renameForm?.querySelector('[name="role_name"]');

    const setRoleChecks = state => {
        for (const input of permissionInputs) {
            input.checked = (state?.[input.dataset.module] || []).includes(input.dataset.permission);
        }
    };
    const collectState = () => {
        const state = {};
        for (const input of permissionInputs) {
            if (!input.checked) continue;
            (state[input.dataset.module] ||= []).push(input.dataset.permission);
        }
        for (const values of Object.values(state)) values.sort();
        return state;
    };
    const normalizedState = state => {
        const normalized = {};
        for (const input of permissionInputs) {
            const module = String(input.dataset.module || '');
            const permission = String(input.dataset.permission || '');
            const values = state?.[module];
            if (!module || !permission || !Array.isArray(values) || !values.includes(permission)) continue;
            (normalized[module] ||= []).push(permission);
        }
        for (const values of Object.values(normalized)) values.sort();
        return JSON.stringify(Object.fromEntries(
            Object.keys(normalized).sort().map(module => [module, normalized[module]])
        ));
    };
    const hasPermissionChanges = () => normalizedState(collectState()) !== normalizedState(savedStates[currentRoleId]);
    const updateUnsaved = () => {
        const permissionsChanged = hasPermissionChanges();
        const nameChanged = !!roleCanRename(currentRoleId) && !!roleNameInput() && roleNameInput().value.trim() !== (roleNameById[currentRoleId] || '').trim();
        if (unsavedNotice) unsavedNotice.hidden = !(permissionsChanged || nameChanged);
        return permissionsChanged || nameChanged;
    };
    const setEditorMode = (editing, preserveGrant = false) => {
        const allowed = editing && form.dataset.roleEditable === 'true';
        form.dataset.editing = allowed ? 'true' : 'false';
        permissionInputs.forEach(input => {
            input.disabled = !allowed || input.dataset.permissionLocked === 'true';
        });
        if (editButton) editButton.hidden = allowed || form.dataset.roleEditable !== 'true';
        if (resetButton) resetButton.hidden = !allowed;
        if (cancelButton) cancelButton.hidden = !allowed;
        if (saveButton) {
            saveButton.hidden = !allowed;
            saveButton.disabled = false;
            saveButton.textContent = 'Save Access';
        }
        if (!allowed && !preserveGrant && grantInput) grantInput.value = '';
    };
    const closePinModal = () => {
        pinModal?.classList.remove('open');
        pinModal?.setAttribute('aria-hidden', 'true');
        pinWidget?.clear();
        if (pinError) { pinError.hidden = true; pinError.textContent = ''; }
        editButton?.focus();
    };
    const showRole = id => {
        const button = roleButtons.find(item => item.dataset.roleId === String(id));
        if (!button) return;
        currentRoleId = String(id);
        roleButtons.forEach(item => {
            const selected = item === button;
            item.setAttribute('aria-selected', selected ? 'true' : 'false');
            item.tabIndex = selected ? 0 : -1;
        });
        form.elements.role_id.value = currentRoleId;
        form.dataset.roleEditable = button.dataset.roleEditable || 'false';
        form.dataset.actionDesc = `updating permissions for role ${button.dataset.roleName || ''}`;
        form.hidden = button.dataset.roleEditable !== 'true';
        const restricted = section.querySelector('[data-role-restricted]');
        if (restricted) restricted.hidden = button.dataset.roleEditable === 'true';
        setEditorMode(false);
        if (renameForm) {
            renameForm.hidden = !roleCanRename(currentRoleId);
            renameForm.elements.role_id.value = currentRoleId;
            renameForm.dataset.actionDesc = `renaming role ${button.dataset.roleName || ''}`;
            if (roleNameInput()) roleNameInput().value = button.dataset.roleName || '';
        }
        setRoleChecks(savedStates[currentRoleId] || {});
        updateUnsaved();
    };

    editButton?.addEventListener('click', () => {
        if (form.dataset.roleEditable !== 'true') return;
        if (pinError) { pinError.hidden = true; pinError.textContent = ''; }
        pinWidget?.clear();
        pinModal?.classList.add('open');
        pinModal?.setAttribute('aria-hidden', 'false');
        pinWidget?.focus();
    });
    document.getElementById('rolePermissionPinCancel')?.addEventListener('click', closePinModal);
    pinModal?.addEventListener('click', event => { if (event.target === pinModal) closePinModal(); });
    document.getElementById('rolePermissionPinVerify')?.addEventListener('click', async () => {
        const pin = pinWidget?.value || '';
        const validPinLength = /^[0-9]{4}$/.test(pin);
        if (!validPinLength) {
            if (pinError) { pinError.textContent = 'Enter your registered 4-digit Security PIN.'; pinError.hidden = false; }
            pinWidget?.focus();
            return;
        }
        const verifyButton = document.getElementById('rolePermissionPinVerify');
        if (!verifyButton || verifyButton.disabled) return;
        verifyButton.disabled = true;
        verifyButton.textContent = 'Verifying…';
        pinWidget?.clear();
        try {
            const body = new URLSearchParams({
                _csrf: form.elements.namedItem('_csrf')?.value || '',
                action: 'verify_role_permissions_pin',
                role_id: currentRoleId,
                security_pin: pin
            });
            const response = await fetch(window.location.href, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'Accept': 'application/json' },
                body
            });
            const result = await response.json();
            if (!response.ok || !result.grant) throw new Error(result.error || 'Security PIN verification failed.');
            if (grantInput) grantInput.value = result.grant;
            closePinModal();
            setEditorMode(true, true);
        } catch (error) {
            if (pinError) { pinError.textContent = error.message || 'Unable to verify your Security PIN.'; pinError.hidden = false; }
            pinWidget?.focus();
        } finally {
            pinWidget?.clear();
            verifyButton.disabled = true;
            verifyButton.textContent = 'Verify and Continue';
        }
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && pinModal?.classList.contains('open')) { event.preventDefault(); closePinModal(); }
    });

    let roleDecisionOpen = false;
    roleButtons.forEach(button => {
        button.tabIndex = button.getAttribute('aria-selected') === 'true' ? 0 : -1;
        button.addEventListener('click', () => {
            const nextId = String(button.dataset.roleId || '');
            if (!nextId || nextId === currentRoleId) return;
            if (!updateUnsaved()) {
                showRole(nextId);
                return;
            }
            if (roleDecisionOpen || !window.KatungganMessage?.choose) return;
            roleDecisionOpen = true;
            window.KatungganMessage.choose({
                title: 'Unsaved Role Changes',
                message: 'Save your current role changes before switching, discard them, or stay on this role.',
                actions: [
                    { label: 'Save Changes', value: 'save', primary: true },
                    { label: 'Discard Changes', value: 'discard', danger: true },
                    { label: 'Cancel', value: 'cancel' }
                ]
            }).then(async choice => {
                roleDecisionOpen = false;
                if (choice === 'discard') {
                    showRole(nextId);
                    return;
                }
                if (choice !== 'save') return;
                const permissionsChanged = hasPermissionChanges();
                const editedName = roleNameInput()?.value.trim() || '';
                const nameChanged = !!roleCanRename(currentRoleId) && editedName !== (roleNameById[currentRoleId] || '').trim();
                if (nameChanged && !permissionsChanged && renameForm) {
                    const renameTarget = renameForm.elements.namedItem('switch_to_role_id');
                    if (renameTarget) renameTarget.value = nextId;
                    renameForm.requestSubmit();
                    return;
                }
                const switchTarget = form.elements.namedItem('switch_to_role_id');
                if (switchTarget) switchTarget.value = nextId;
                let roleNameField = form.querySelector('[name="role_name"]');
                if (roleNameField) roleNameField.remove();
                if (nameChanged) {
                    roleNameField = document.createElement('input');
                    roleNameField.type = 'hidden';
                    roleNameField.name = 'role_name';
                    roleNameField.value = editedName;
                    form.appendChild(roleNameField);
                }
                if (permissionsChanged && form.dataset.editing !== 'true') {
                    if (window.KatungganMessage?.alert) await window.KatungganMessage.alert({ title: 'Edit Permissions First', message: 'Click Edit Permissions and verify your personal Security PIN before saving permission changes.' });
                    return;
                }
                form.requestSubmit();
            });
        });
        button.addEventListener('keydown', event => {
            const index = roleButtons.indexOf(button);
            let nextIndex = null;
            if (event.key === 'ArrowRight' || event.key === 'ArrowDown') nextIndex = (index + 1) % roleButtons.length;
            if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') nextIndex = (index - 1 + roleButtons.length) % roleButtons.length;
            if (event.key === 'Home') nextIndex = 0;
            if (event.key === 'End') nextIndex = roleButtons.length - 1;
            if (nextIndex !== null) {
                event.preventDefault();
                roleButtons[nextIndex].click();
                roleButtons[nextIndex].focus();
            }
        });
    });

    permissionInputs.forEach(input => input.addEventListener('change', () => {
        if (['add', 'edit', 'delete', 'export'].includes(input.dataset.permission) && input.checked) {
            const viewInput = permissionInputs.find(item => item.dataset.module === input.dataset.module && item.dataset.permission === 'view');
            if (viewInput) viewInput.checked = true;
        } else if (input.dataset.permission === 'view' && !input.checked) {
            for (const dependent of permissionInputs) {
                if (dependent.dataset.module === input.dataset.module && ['add', 'edit', 'delete', 'export'].includes(dependent.dataset.permission)) {
                    dependent.checked = false;
                }
            }
        }
        updateUnsaved();
    }));
    if (roleNameInput()) roleNameInput().addEventListener('input', updateUnsaved);

    resetButton?.addEventListener('click', () => {
        setRoleChecks(savedStates[currentRoleId] || {});
        if (roleNameInput()) roleNameInput().value = roleNameById[currentRoleId] || '';
        updateUnsaved();
    });
    cancelButton?.addEventListener('click', () => {
        setRoleChecks(savedStates[currentRoleId] || {});
        setEditorMode(false);
        updateUnsaved();
    });
    form.addEventListener('submit', event => {
        if (form.dataset.editing !== 'true' || !grantInput?.value) { event.preventDefault(); return; }
        if (form.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }
        form.dataset.submitting = 'true';
        if (saveButton) {
            saveButton.disabled = true;
            saveButton.textContent = 'Saving...';
        }
    });

    renameForm?.addEventListener('submit', event => {
        if (renameForm.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }
        renameForm.dataset.submitting = 'true';
        const submitButton = renameForm.querySelector('button[type="submit"]');
        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = 'Saving…';
        }
    });

    const saveQuitButtons = {
        sqBackupQuit: 'backup_quit',
        sqBackupOnly: 'backup_only',
        sqQuitNoBackup: 'quit_no_backup'
    };
    document.addEventListener('click', event => {
        if (!(event.target instanceof Element)) return;
        const clicked = event.target.closest('#sqBackupQuit, #sqBackupOnly, #sqQuitNoBackup');
        if (!clicked || !saveQuitButtons[clicked.id] || !updateUnsaved()) return;

        const permissionsChanged = hasPermissionChanges();
        const editedName = roleNameInput()?.value.trim() || '';
        const nameChanged = !!roleCanRename(currentRoleId) && editedName !== (roleNameById[currentRoleId] || '').trim();
        if (permissionsChanged && form.dataset.editing !== 'true') {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.KatungganMessage?.alert?.({
                title: 'Edit Permissions First',
                message: 'Click Edit Permissions and verify your personal Security PIN before saving changes and quitting.'
            });
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        const targetForm = permissionsChanged ? form : renameForm;
        if (!targetForm) return;
        let quitIntent = targetForm.querySelector('[name="save_quit_after_save"]');
        if (!quitIntent) {
            quitIntent = document.createElement('input');
            quitIntent.type = 'hidden';
            quitIntent.name = 'save_quit_after_save';
            targetForm.appendChild(quitIntent);
        }
        quitIntent.value = saveQuitButtons[clicked.id];

        if (permissionsChanged && nameChanged) {
            let roleNameField = form.querySelector('[name="role_name"]');
            if (!roleNameField) {
                roleNameField = document.createElement('input');
                roleNameField.type = 'hidden';
                roleNameField.name = 'role_name';
                form.appendChild(roleNameField);
            }
            roleNameField.value = editedName;
        }

        if (permissionsChanged) {
            if (saveButton) {
                saveButton.disabled = true;
                saveButton.textContent = 'Saving before exit…';
            }
        } else {
            const submitButton = renameForm?.querySelector('button[type="submit"]');
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.textContent = 'Saving before exit…';
            }
        }
        targetForm.requestSubmit();
    }, true);

    const autoQuit = new URL(window.location.href).searchParams.get('role_save_quit');
    const autoQuitButton = {
        backup_quit: 'sqBackupQuit',
        backup_only: 'sqBackupOnly',
        quit_no_backup: 'sqQuitNoBackup'
    }[autoQuit];
    if (autoQuitButton) {
        const url = new URL(window.location.href);
        url.searchParams.delete('role_save_quit');
        history.replaceState(history.state, '', url.pathname + url.search + url.hash);
        window.setTimeout(() => document.getElementById(autoQuitButton)?.click(), 0);
    }
    setRoleChecks(JSON.parse(document.getElementById('roleAccessDisplayState')?.textContent || '{}'));
    setEditorMode(form.dataset.editingOnLoad === 'true', form.dataset.editingOnLoad === 'true');
    updateUnsaved();
})();
</script>
<script src="js/settings-tabs.js?v=<?= filemtime(__DIR__ . '/js/settings-tabs.js') ?>" defer></script>
<script src="js/general-settings.js?v=<?= filemtime(__DIR__ . '/js/general-settings.js') ?>" defer></script>
<script>
(() => {
    document.addEventListener('click', event => {
        if (!(event.target instanceof Element)) return;
        const toggle = event.target.closest('#managerPinChangeModal .password-toggle-btn');
        if (!toggle) return;
        const input = toggle.closest('.password-field-wrapper')?.querySelector('input');
        if (!input) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        const reveal = input.type === 'password';
        input.type = reveal ? 'text' : 'password';
        const label = reveal ? 'Hide PIN' : 'Show PIN';
        toggle.setAttribute('aria-label', label);
        toggle.setAttribute('title', label);
        const eye = toggle.querySelector('.eye-show');
        const hiddenEye = toggle.querySelector('.eye-hide');
        if (eye) eye.style.display = reveal ? 'none' : 'block';
        if (hiddenEye) hiddenEye.style.display = reveal ? 'block' : 'none';
    }, true);

    // Keep these primary launchers independent from the larger Settings initializer.
    document.addEventListener('click', event => {
        if (!(event.target instanceof Element)) return;
        const trigger = event.target.closest('#changeManagerPin');
        if (!trigger || trigger.disabled) return;
        const modalId = 'managerPinChangeModal';
        const modal = document.getElementById(modalId);
        if (!modal) return;
        event.preventDefault();
        modal.classList.add('show');
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        window.requestAnimationFrame(() => modal.querySelector('input[type="password"]')?.focus());
    }, true);

    document.addEventListener('click', event => {
        if (!(event.target instanceof Element)) return;
        const passwordToggle = event.target.closest('#addUserModal .password-toggle-btn');
        if (passwordToggle) {
            const wrapper = passwordToggle.closest('.password-field-wrapper');
            const input = wrapper?.querySelector('input');
            if (!input) return;
            event.preventDefault();
            const isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            const label = isPassword ? 'Hide password' : 'Show password';
            passwordToggle.setAttribute('aria-label', label);
            passwordToggle.setAttribute('title', label);
            passwordToggle.querySelectorAll('.eye-show').forEach(icon => { icon.style.display = isPassword ? 'none' : 'block'; });
            passwordToggle.querySelectorAll('.eye-hide').forEach(icon => { icon.style.display = isPassword ? 'block' : 'none'; });
            return;
        }
        const trigger = event.target.closest('#openAddUserBtn, #changeManagerPin');
        if (!trigger || trigger.disabled) return;

        const modalId = trigger.id === 'openAddUserBtn' ? 'addUserModal' : 'managerPinChangeModal';
        const modal = document.getElementById(modalId);
        if (!modal) return;

        event.preventDefault();
        modal.classList.add('show');
        document.body.style.overflow = 'hidden';
        const focusTarget = modalId === 'managerPinChangeModal'
            ? (modal.querySelector('[name="current_pin"]') || modal.querySelector('[name="new_pin"]'))
            : modal.querySelector('#addFullName');
        window.requestAnimationFrame(() => focusTarget?.focus());
    });

    // Keep the required account-creation confirmation independent from the
    // larger Settings initializer so the backend confirmation flag is always set.
    const addUserForm = document.getElementById('addUserForm');
    const addUserConfirmModal = document.getElementById('confirmAddUserModal');
    const addUserConfirmDetails = document.getElementById('confirmAddUserDetails');
    const addUserConfirmFlag = document.getElementById('confirmUserCreationInput');
    const addUserConfirmButton = document.getElementById('confirmAddUserCreationBtn');
    const addUserBackButton = document.getElementById('cancelAddUserConfirmationBtn');
    const personalPinForm = document.querySelector('#managerPinChangeModal form');
    personalPinForm?.addEventListener('submit', event => {
        if (personalPinForm.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }
        personalPinForm.dataset.submitting = 'true';
        const saveButton = personalPinForm.querySelector('button[type="submit"]');
        if (saveButton) {
            saveButton.disabled = true;
            saveButton.textContent = 'Saving…';
        }
    });
    if (addUserForm && addUserConfirmModal && addUserConfirmFlag && addUserForm.dataset.creationConfirmBound !== 'true') {
        addUserForm.dataset.creationConfirmBound = 'true';
        const closeConfirmation = () => {
            addUserConfirmModal.classList.remove('open');
            addUserConfirmFlag.value = '0';
            document.getElementById('addFullName')?.focus();
        };
        addUserForm.addEventListener('submit', event => {
            if (addUserConfirmFlag.value === '1') return;
            event.preventDefault();
            addUserConfirmDetails?.replaceChildren();
            [
                ['Full Name', document.getElementById('addFullName')?.value.trim() || ''],
                ['Username', document.getElementById('addUsername')?.value.trim() || ''],
                ['Role', document.getElementById('addRoleId')?.selectedOptions[0]?.textContent.trim() || ''],
                ['Status', document.getElementById('addStatus')?.value || ''],
                ['Temporary Password', 'Set (not displayed)'],
            ].forEach(([label, value]) => {
                const item = document.createElement('div');
                item.className = 'general-settings-change';
                const heading = document.createElement('strong');
                heading.textContent = label;
                const detail = document.createElement('div');
                detail.textContent = value;
                item.append(heading, detail);
                addUserConfirmDetails?.appendChild(item);
            });
            addUserConfirmModal.classList.add('open');
            addUserConfirmButton?.focus();
        });
        addUserBackButton?.addEventListener('click', closeConfirmation);
        document.getElementById('closeAddUserConfirmationBtn')?.addEventListener('click', closeConfirmation);
        addUserConfirmModal.addEventListener('click', event => {
            if (event.target === addUserConfirmModal) closeConfirmation();
        });
        addUserConfirmButton?.addEventListener('click', () => {
            addUserConfirmFlag.value = '1';
            addUserConfirmModal.classList.remove('open');
            addUserForm.requestSubmit();
        });
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && addUserConfirmModal.classList.contains('open')) closeConfirmation();
        });
    }
})();
</script>
</body>
</html>
