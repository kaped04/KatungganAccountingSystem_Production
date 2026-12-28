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
$isItSuperAdmin = auth_is_it_super_admin($pdo, $authUser);
$isManager = auth_user_is_manager($authUser);
$canViewUserAccounts = auth_user_can($pdo, 'User Accounts', 'view');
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
            if (strlen($newPass) < 8) {
                throw new RuntimeException('New password must contain at least 8 characters.');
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
        <link rel="stylesheet" href="css/collections.css">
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
    <script src="js/settings-tabs.js?v=20261224_05" defer></script>
    </body>
    </html>
    <?php
    exit;
}

$modules = ['Dashboard','Collections & Revenue','Daily Sales / Shift Summary','Guest Deposits','Purchase & Payables','Inventory','Expenses','General Ledger','Chart of Accounts','Financial Reports','Audit Log','Reports','Payroll','User Accounts','Settings','Database Backup & Restore'];
$permissions = ['view','add','edit','delete','export'];
$accessLevels = [
    'none' => [],
    'view' => ['view'],
    'add' => ['view','add'],
    'edit' => ['view','add','edit'],
    'export' => ['view','export'],
    'full' => ['view','add','edit','delete','export'],
];
$additionalPermissionChoices = [
    'Daily Sales / Shift Summary' => ['submit' => 'Submit', 'check' => 'Check', 'return' => 'Return for correction'],
    'Inventory' => ['stock_in' => 'Record stock in', 'stock_out' => 'Record stock out', 'adjust_stock' => 'Adjust stock', 'manage_catalog' => 'Manage inventory catalog'],
    'Purchase & Payables' => ['receive_delivery' => 'Receive delivery', 'approve_excess_delivery' => 'Approve excess delivery'],
    'Expenses' => ['void' => 'Void expense'],
    'General Ledger' => ['post' => 'Post journal', 'reverse' => 'Reverse journal'],
    'Chart of Accounts' => ['manage_accounts' => 'Manage accounts'],
    'Audit Log' => ['view_audit_log' => 'View audit log'],
    'User Accounts' => ['manage_users' => 'Manage user accounts', 'manage_permissions' => 'Manage permissions', 'reset_password' => 'Reset passwords', 'deactivate' => 'Deactivate users'],
    'Settings' => ['save_and_quit' => 'Save & Quit'],
];
$messages = [];
$error = '';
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
    ?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= app_page_title($pdo, 'Settings setup required') ?></title><link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>"><link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>"><link rel="stylesheet" href="css/collections.css"><link rel="stylesheet" href="css/profile.css"></head><body><div class="page-layout"><?php require __DIR__.'/../app/sidebar.php'; ?><main class="main-content"><?php require __DIR__.'/../app/header.php'; ?><div class="settings-wrap"><header class="page-header"><div><h1 class="page-title">Settings &amp; User Accounts</h1><p class="page-description">The Settings database tables have not been installed yet.</p></div></header><div class="notice notice-error" role="alert">Verify <code>katunggan_accounting_production</code> is initialized, then reload this page.</div><?php require __DIR__.'/../app/account_section.php'; ?></div></main></div></body></html><?php exit;
}

$pinRow = $pdo->query("SELECT setting_value FROM app_security_settings WHERE setting_key='admin_pin_hash'")->fetchColumn();
$adminPinMustChange = (string)$pdo->query("SELECT setting_value FROM app_security_settings WHERE setting_key='admin_pin_must_change'")->fetchColumn() === '1';
$generalSettings = app_general_settings($pdo);
$generalFormValues = $generalSettings;
$pinExists = is_string($pinRow) && $pinRow !== '';
$managerPinState = $isManager ? user_security_pin_state($pdo, (int)$authUser['id']) : null;
$verifyPin = static function () use ($pinExists, $pinRow): void {
    if (!$pinExists) {
        throw new RuntimeException('Admin Security PIN has not been set yet. Please set an Admin PIN in the section below first.');
    }
    $enteredPin = (string)($_POST['admin_pin'] ?? '');
    if (!preg_match('/\A[0-9]{8}\z/', $enteredPin) || !password_verify($enteredPin, (string)$pinRow)) {
        throw new RuntimeException('Admin PIN verification failed. Incorrect PIN entered.');
    }
};
$verifyAdminMutation = static function () use ($isBusinessAdmin, $verifyPin, $adminPinMustChange): void {
    if ($isBusinessAdmin) {
        if ($adminPinMustChange) {
            throw new RuntimeException('Your Admin Security PIN was recovered and must be changed before you can authorize account changes.');
        }
        $verifyPin();
    }
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    pi_verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $requiredPermission = [
        'set_pin' => ['Settings', 'edit'],
        'recover_admin_pin' => ['Settings', 'manage_security_pin_recovery'],
        'save_permissions' => ['User Accounts', 'manage_permissions'],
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

    if ($action === 'change_manager_pin') {
        if (!$isManager) {
            http_response_code(403);
            exit('Only a Manager may change their own Security PIN.');
        }
    } elseif ($action === 'recover_manager_pin') {
        if (!$isItSuperAdmin) {
            http_response_code(403);
            exit('Only the designated IT Super Admin may recover Tin’s Security PIN.');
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

    if (!in_array($action, ['change_manager_pin', 'recover_manager_pin', 'recover_admin_pin', 'create_backup', 'restore_backup'], true)) {
        auth_require_permission($pdo, $requiredPermission[0], $requiredPermission[1]);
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
            $updatedSettings = app_update_general_settings($pdo, $_POST);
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
        } elseif ($action === 'change_manager_pin') {
            user_security_change_own_pin(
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
            $temporaryAdminPin = (string)random_int(10000000, 99999999);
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
        } elseif ($action === 'set_pin') {
            if (!$isBusinessAdmin) {
                throw new RuntimeException('Only the Business Administrator may change the shared business PIN.');
            }
            if ($pinExists) {
                $currentPin = (string)($_POST['current_pin'] ?? $_POST['admin_pin'] ?? '');
                if (!preg_match('/\A[0-9]{8}\z/', $currentPin) || !password_verify($currentPin, (string)$pinRow)) {
                    throw new RuntimeException('Current Admin PIN verification failed. Incorrect PIN entered.');
                }
            }
            $pin = (string)($_POST['pin'] ?? '');
            if (!preg_match('/\A[0-9]{8}\z/', $pin) || $pin !== (string)($_POST['pin_confirm'] ?? '')) {
                throw new RuntimeException('Enter matching Admin PINs containing exactly 8 numeric digits.');
            }
            if ($pinExists && password_verify($pin, (string)$pinRow)) {
                throw new RuntimeException('The new Admin PIN cannot be the same as your current Admin PIN.');
            }
            $stmt = $pdo->prepare("INSERT INTO app_security_settings (setting_key,setting_value) VALUES ('admin_pin_hash',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
            $stmt->execute([password_hash($pin, PASSWORD_DEFAULT)]);
            $pdo->prepare("DELETE FROM app_security_settings WHERE setting_key='admin_pin_must_change'")->execute();
            $messages[] = $pinExists ? 'Admin Security PIN updated successfully.' : 'Admin Security PIN saved successfully.';
            $pinRow = password_hash($pin, PASSWORD_DEFAULT);
            $pinExists = true;
            $adminPinMustChange = false;
        } elseif ($action === 'save_permissions') {
            $verifyAdminMutation();
            $roleId = (int)($_POST['role_id'] ?? 0);
            $roleQ = $pdo->prepare('SELECT name FROM app_roles WHERE id=?'); $roleQ->execute([$roleId]); $roleName = $roleQ->fetchColumn();
            if (!$roleName) throw new RuntimeException('Choose a valid role.');
            if ($roleName === 'IT Super Admin' || ($roleName === 'Admin' && !$isBusinessAdmin && !$isItSuperAdmin)) {
                throw new RuntimeException('Protected system role permissions cannot be edited here.');
            }
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM app_role_permissions WHERE role_id=?')->execute([$roleId]);
            $insert = $pdo->prepare('INSERT INTO app_role_permissions (role_id,module_name,permission_name) VALUES (?,?,?)');
            foreach ((array)($_POST['access'] ?? []) as $module => $level) {
                if (!in_array($module, $modules, true) || !is_string($level) || !isset($accessLevels[$level])) continue;
                foreach ($accessLevels[$level] as $permission) {
                    if ($module === 'User Accounts' && $permission === 'delete' && ($isManager || $roleName === 'Manager')) continue;
                    if ($isManager && !auth_user_has_permission($pdo, $authUser, $module, $permission)) {
                        throw new RuntimeException('Managers cannot grant permissions they do not have themselves.');
                    }
                    $insert->execute([$roleId,$module,$permission]);
                }
            }
            foreach ((array)($_POST['extra_permissions'] ?? []) as $module => $submitted) {
                if (!isset($additionalPermissionChoices[$module]) || !is_array($submitted)) continue;
                foreach (array_keys($additionalPermissionChoices[$module]) as $permission) {
                    if (in_array($permission, $submitted, true)) {
                        if ($isManager && ($permission === 'deactivate' || !auth_user_has_permission($pdo, $authUser, $module, $permission))) {
                            throw new RuntimeException('Managers cannot grant permissions they do not have themselves.');
                        }
                        $insert->execute([$roleId, $module, $permission]);
                    }
                }
            }
            if ($roleName === 'Manager') {
                $pdo->prepare("DELETE FROM app_role_permissions WHERE role_id = ? AND module_name = 'User Accounts' AND permission_name IN ('delete', 'deactivate')")->execute([$roleId]);
            }
            $grantCountQuery = $pdo->prepare('SELECT COUNT(*) FROM app_role_permissions WHERE role_id = ?');
            $grantCountQuery->execute([$roleId]);
            pi_audit($pdo, 'Role Permissions Updated', 'app_role_permissions', $roleId, [
                'role' => $roleName,
                'grant_count' => (int)$grantCountQuery->fetchColumn(),
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');
            $pdo->commit();
            $messages[] = 'Role permissions updated.';
        } elseif ($action === 'save_user_permissions') {
            $verifyAdminMutation();
            $targetId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
            $mode = (string)($_POST['permission_mode'] ?? '');
            if (!$targetId || $targetId < 1 || !in_array($mode, ['inherit', 'custom'], true)) {
                throw new RuntimeException('Choose a valid user and permission mode.');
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

            $requested = [];
            if ($mode === 'custom') {
                foreach ((array)($_POST['user_permissions'] ?? []) as $module => $submitted) {
                    if (!in_array($module, $modules, true) || !is_array($submitted)) {
                        continue;
                    }
                    $knownPermissions = array_merge($permissions, array_keys($additionalPermissionChoices[$module] ?? []));
                    foreach ($submitted as $permission) {
                        if (!is_string($permission) || !in_array($permission, $knownPermissions, true)) {
                            throw new RuntimeException('An unsupported permission was submitted.');
                        }
                        if ($isManager && !auth_user_has_permission($pdo, $authUser, $module, $permission)) {
                            throw new RuntimeException('Managers cannot grant permissions they do not have themselves.');
                        }
                        if (
                            $module === 'User Accounts'
                            && in_array($permission, ['delete', 'deactivate'], true)
                            && ($isManager || $target['role_name'] === 'Manager')
                        ) {
                            throw new RuntimeException('Manager accounts cannot receive user deactivation or deletion permissions.');
                        }
                        $requested[$module][$permission] = true;
                    }
                }
            } elseif ($isManager) {
                $roleGrants = $pdo->prepare('SELECT module_name, permission_name FROM app_role_permissions WHERE role_id = ?');
                $roleGrants->execute([(int)$target['role_id']]);
                foreach ($roleGrants->fetchAll(PDO::FETCH_ASSOC) as $grant) {
                    if (!auth_user_has_permission($pdo, $authUser, (string)$grant['module_name'], (string)$grant['permission_name'])) {
                        throw new RuntimeException('Managers cannot assign a role that grants permissions they do not have themselves.');
                    }
                }
            }

            $pdo->beginTransaction();
            $pdo->prepare("
                INSERT INTO app_user_permission_modes (user_id, mode, updated_by, updated_at)
                VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE mode = VALUES(mode), updated_by = VALUES(updated_by), updated_at = NOW()
            ")->execute([$targetId, $mode, (int)$authUser['id']]);
            $pdo->prepare('DELETE FROM app_user_permissions WHERE user_id = ?')->execute([$targetId]);
            $insertGrant = $pdo->prepare('INSERT INTO app_user_permissions (user_id, module_name, permission_name) VALUES (?, ?, ?)');
            foreach ($requested as $module => $grants) {
                foreach (array_keys($grants) as $permission) {
                    $insertGrant->execute([$targetId, $module, $permission]);
                }
            }
            pi_audit($pdo, 'User Permissions Updated', 'app_user_permissions', $targetId, [
                'permission_mode' => $mode,
                'grant_count' => array_sum(array_map('count', $requested)),
                'role' => $target['role_name'],
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');
            $pdo->commit();
            $messages[] = 'User-specific permission settings updated.';
        } elseif ($action === 'rename_role') {
            $verifyAdminMutation();
            $roleId = filter_var($_POST['role_id'] ?? null, FILTER_VALIDATE_INT);
            $newRoleName = trim((string)($_POST['role_name'] ?? ''));
            if (!$roleId || $roleId < 1) {
                throw new RuntimeException('Choose a valid role.');
            }

            $roleQuery = $pdo->prepare('SELECT name FROM app_roles WHERE id=? LIMIT 1');
            $roleQuery->execute([$roleId]);
            $oldRoleName = $roleQuery->fetchColumn();
            if (!is_string($oldRoleName) || $oldRoleName === '') {
                throw new RuntimeException('Choose a valid role.');
            }
            if (in_array($oldRoleName, ['Admin', 'Manager', 'Staff', 'Accounting', 'IT Super Admin', 'Receptionist', 'Encoder', 'Pantry'], true)) {
                throw new RuntimeException('Core system roles cannot be renamed.');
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
            $messages[] = "Role '{$oldRoleName}' renamed to '{$newRoleName}'. Historical transaction attribution is unchanged.";
        } elseif ($action === 'save_user') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id === 0 && (string)($_POST['confirm_user_creation'] ?? '') !== '1') {
                throw new RuntimeException('Review and confirm the new user account details before creating the account.');
            }
            $verifyAdminMutation();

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
            if ($isManager && $roleName === 'Admin') {
                throw new RuntimeException('Managers cannot assign the protected Admin role.');
            }

            $existing = null;
            if ($id) {
                $q = $pdo->prepare('SELECT u.id,u.full_name AS name,u.username,u.role_id,u.status,r.name,p.account_type FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id WHERE u.id=?');
                $q->execute([$id]);
                $existing = $q->fetch(PDO::FETCH_ASSOC);
                if (!$existing) throw new RuntimeException('User account not found.');
                if (isset($_POST['status']) && (string)$_POST['status'] !== (string)$existing['status']) {
                    throw new RuntimeException('Account status must be changed using the separately authorized activate/deactivate action.');
                }
                $status = (string)$existing['status'];
            }

            if (!empty($existing['account_type'])) {
                throw new RuntimeException('Protected administrator accounts cannot be changed through standard user editing.');
            }
            if ($existing && $isManager && ($existing['name'] === 'Admin' || $id === (int)$authUser['id'])) {
                throw new RuntimeException('Managers cannot edit protected Admin accounts or their own account here.');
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
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE app_users SET full_name=?,username=?,role_id=? WHERE id=?')->execute([$name,$username,$roleId,$id]);
                if (
                    $existing['name'] !== $name
                    || (string)$existing['username'] !== $username
                    || (int)$existing['role_id'] !== $roleId
                ) {
                    pi_audit($pdo, 'User Account Updated', 'app_users', $id, [
                        'old_full_name' => $existing['name'],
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
                if (strlen($password) < 8) {
                    throw new RuntimeException('New account temporary password must contain at least 8 characters.');
                }
                if ($password !== $passwordConfirm) {
                    throw new RuntimeException('Temporary password and confirm password do not match.');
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
            $verifyAdminMutation();

            $id = (int)($_POST['id'] ?? 0);
            $q = $pdo->prepare('SELECT u.id, u.username, u.status, r.name AS role_name, p.account_type FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id WHERE u.id=?');
            $q->execute([$id]);
            $target = $q->fetch(PDO::FETCH_ASSOC);
            if (!$target) throw new RuntimeException('User account not found.');

            if (!empty($target['account_type']) || $target['role_name'] === 'IT Super Admin') {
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
            $id = (int)($_POST['id'] ?? 0);
            $targetQ = $pdo->prepare('SELECT u.id, u.username, r.name AS role_name, p.account_type FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id WHERE u.id=?');
            $targetQ->execute([$id]);
            $targetUser = $targetQ->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser) {
                throw new RuntimeException('User account not found.');
            }
            $isAdminTarget = strcasecmp((string)$targetUser['role_name'], 'Admin') === 0
                || (string)($targetUser['account_type'] ?? '') === 'business_admin';
            if ($isManager && $isAdminTarget) {
                try {
                    pi_audit($pdo, 'Unauthorized Manager Admin Password Reset Attempt', 'app_users', $id, [
                        'target_username' => $targetUser['username'],
                        'target_role' => $targetUser['role_name'],
                        'reset_by' => $authUser['username'],
                        'reason' => 'Managers cannot reset Admin account passwords.',
                    ], $authUser['name'] . ' [' . $authUser['role'] . ']');
                } catch (Throwable $auditError) {
                    error_log('Unable to audit a blocked Manager Admin password reset: ' . $auditError->getMessage());
                }
                throw new RuntimeException('Managers cannot reset or change the Admin account password.');
            }
            if ($isManager) {
                user_security_verify_pin(
                    $pdo,
                    $authUser,
                    (string)($_POST['security_pin'] ?? ''),
                    'Manager Password Reset PIN Verification'
                );
            } else {
                $verifyAdminMutation();
            }
            if ($isManager && $id === (int)$authUser['id']) {
                throw new RuntimeException('Use the secure personal password-change workflow to update your own password.');
            }
            if ($targetUser['role_name'] === 'IT Super Admin') {
                throw new RuntimeException('The designated IT Super Admin cannot be reset from User Accounts.');
            }

            $password = auth_default_temporary_password();
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare('UPDATE app_users SET password_hash=?, password_changed_at=NOW(), must_change_password=1, failed_login_attempts=0, locked_until=NULL WHERE id=?')->execute([$newHash, $id]);

            // If Admin resets own password from here, update session token and flag
            if ($id === (int)$authUser['id']) {
                $_SESSION['auth_pwd_token'] = substr(hash('sha256', $newHash), 0, 16);
                $_SESSION['must_change_password'] = true;
            }

            pi_audit($pdo, "Password Reset by Admin for {$targetUser['username']}", 'app_users', $id, [
                'target_username' => $targetUser['username'],
                'target_role' => $targetUser['role_name'],
                'reset_by' => $authUser['username'],
                'temporary_password_generated' => true
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');

            $messages[] = "Password for '{$targetUser['username']}' has been reset. One-time temporary password: {$password}. It must be changed at next login.";
        } elseif ($action === 'unlock_user') {
            $verifyAdminMutation();
            $id = (int)($_POST['id'] ?? 0);
            $targetQ = $pdo->prepare('SELECT u.id, u.username, r.name AS role_name, p.account_type FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id WHERE u.id=?');
            $targetQ->execute([$id]);
            $targetUser = $targetQ->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser) {
                throw new RuntimeException('User account not found.');
            }
            if (!empty($targetUser['account_type']) || $targetUser['role_name'] === 'IT Super Admin') {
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
            $verifyAdminMutation();
            $id = (int)($_POST['id'] ?? 0);
            $q = $pdo->prepare('SELECT u.username,r.name,p.account_type FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id WHERE u.id=?');
            $q->execute([$id]);
            $target = $q->fetch(PDO::FETCH_ASSOC);
            if (!$target) throw new RuntimeException('User account not found.');
            if (!empty($target['account_type']) || in_array($target['name'], ['Admin', 'IT Super Admin'], true)) {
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
            foreach (['system_name', 'business_name', 'business_address', 'business_contact', 'business_email', 'currency_code', 'date_format', 'time_zone', 'default_landing_page'] as $key) {
                if (array_key_exists($key, $_POST)) $generalFormValues[$key] = trim((string)$_POST[$key]);
            }
            $generalSettingsSaveError = $e instanceof PDOException
                ? 'The settings could not be saved. Please review the values and try again.'
                : $e->getMessage();
            $error = '';
        } else {
            $error = $e instanceof PDOException && (string)$e->getCode() === '23000' ? 'That username is already in use.' : $e->getMessage();
        }
    }
    $pinRow = $pdo->query("SELECT setting_value FROM app_security_settings WHERE setting_key='admin_pin_hash'")->fetchColumn();
    $pinExists = is_string($pinRow) && $pinRow !== '';
    $managerPinState = $isManager ? user_security_pin_state($pdo, (int)$authUser['id']) : null;
}

$roles = $pdo->query('SELECT id,name FROM app_roles ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$postedRoleId = $action === 'rename_role' ? (int)($_POST['role_id'] ?? 0) : 0;
$selectedRoleId = (int)($_GET['role'] ?? ($postedRoleId ?: ($roles[0]['id'] ?? 0)));
$roleStmt = $pdo->prepare('SELECT name FROM app_roles WHERE id=?'); $roleStmt->execute([$selectedRoleId]); $selectedRoleName = $roleStmt->fetchColumn() ?: '';
$savedPermissions = [];
if ($selectedRoleId) {
    $q = $pdo->prepare('SELECT module_name,permission_name FROM app_role_permissions WHERE role_id=?');
    $q->execute([$selectedRoleId]);
    foreach ($q as $row) $savedPermissions[$row['module_name']][$row['permission_name']] = true;
}
$users = $canViewUserAccounts
    ? $pdo->query("SELECT u.id,u.full_name,u.username,u.role_id,u.status,u.failed_login_attempts,u.locked_until,r.name AS role_name,p.account_type,pm.mode AS permission_mode FROM app_users u JOIN app_roles r ON r.id=u.role_id LEFT JOIN app_protected_accounts p ON p.user_id=u.id LEFT JOIN app_user_permission_modes pm ON pm.user_id=u.id ORDER BY u.id DESC")->fetchAll(PDO::FETCH_ASSOC)
    : [];
$userPermissionGrants = [];
$rolePermissionGrants = [];
$userPermissionGrantsForUi = [];
if ($canViewUserAccounts) {
    $userGrantQuery = $pdo->query('SELECT user_id, module_name, permission_name FROM app_user_permissions');
    foreach ($userGrantQuery->fetchAll(PDO::FETCH_ASSOC) as $grant) {
        $userPermissionGrants[(int)$grant['user_id']][(string)$grant['module_name']][] = (string)$grant['permission_name'];
    }
    $roleGrantQuery = $pdo->query('SELECT role_id, module_name, permission_name FROM app_role_permissions');
    foreach ($roleGrantQuery->fetchAll(PDO::FETCH_ASSOC) as $grant) {
        $rolePermissionGrants[(int)$grant['role_id']][(string)$grant['module_name']][] = (string)$grant['permission_name'];
    }
    foreach ($users as &$listedUser) {
        $listedId = (int)$listedUser['id'];
        if (!in_array($listedUser['permission_mode'], ['inherit', 'custom'], true)) {
            $listedUser['permission_mode'] = isset($userPermissionGrants[$listedId]) ? 'custom' : 'inherit';
        }
        $userPermissionGrantsForUi[$listedId] = $listedUser['permission_mode'] === 'custom'
            ? ($userPermissionGrants[$listedId] ?? [])
            : ($rolePermissionGrants[(int)$listedUser['role_id']] ?? []);
    }
    unset($listedUser);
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

function settings_access_level(array $saved, string $module): string {
    $values = array_values(array_intersect(array_keys($saved[$module] ?? []), ['view','add','edit','delete','export']));
    sort($values);
    $map = [
        '[]'=>'none', '["view"]'=>'view', '["add","view"]'=>'add',
        '["add","edit","view"]'=>'edit', '["export","view"]'=>'export',
        '["add","delete","edit","export","view"]'=>'full',
        '["add","edit","export","view"]'=>'full'
    ];
    $key = json_encode($values);
    return $map[$key] ?? 'none';
}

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
    $activeTab = $_GET['tab'];
} elseif (isset($_GET['role'])) {
    $activeTab = 'roles';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postTab = (string)($_POST['tab'] ?? '');
    if (in_array($postTab, ['general', 'profile', 'security', 'users', 'roles', 'backups', 'maintenance'], true)) {
        $activeTab = $postTab;
    } elseif ($action === 'save_general_settings') {
        $activeTab = 'general';
    } elseif ($action === 'set_pin') {
        $activeTab = 'security';
    } elseif (in_array($action, ['change_manager_pin', 'recover_manager_pin'], true)) {
        $activeTab = 'security';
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
    <link rel="stylesheet" href="css/collections.css">
    <link rel="stylesheet" href="css/profile.css?v=<?= filemtime(__DIR__ . '/css/profile.css') ?>">
    <style>
        .settings-section { background: #fff; border: 1px solid #eaedf3; border-radius: 14px; padding: 24px 28px; margin: 0 0 20px; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.03); }
        .settings-section h2, .settings-tab-title { margin: 0 0 6px; color: #1e293b; font-size: 21px; font-weight: 700; font-family: 'Poppins', 'Segoe UI', sans-serif; letter-spacing: -0.01em; }
        .settings-form { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
        .settings-form label { display: flex; flex-direction: column; gap: 6px; color: #64748b; font-size: 13px; font-weight: 500; }
        .settings-form input, .settings-form select { min-height: 38px; padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 8px; font: inherit; color: inherit; }
        #generalSettingsForm { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); align-items: start; gap: 20px; }
        .general-settings-group { min-width: 0; padding: 18px; border: 1px solid #e8edf4; border-radius: 10px; background: #fff; }
        .general-settings-group h3 { margin: 0 0 14px; color: #1e293b; font-size: 14px; font-weight: 700; font-family: 'Poppins', 'Segoe UI', sans-serif; }
        .general-settings-fields { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px 16px; }
        .general-settings-fields label { min-width: 0; }
        #generalSettingsForm > .general-settings-group:first-of-type { grid-column: 1 / -1; }
        #generalSettingsForm > .general-settings-group:first-of-type .general-settings-fields { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        #generalSettingsForm > #openGeneralSettingsConfirmationBtn,
        #generalSettingsForm > .general-settings-confirm-overlay { grid-column: 1 / -1; }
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
        .pin-verification-dialog .pin-digit-row { display: flex; justify-content: center; gap: clamp(3px, 1vw, 8px); margin: 14px auto 0; }
        .pin-verification-dialog .pin-digit { flex: 0 1 30px; width: clamp(18px, 5.5vw, 30px); min-width: 0; height: 44px; min-height: 44px; padding: 0; border: 1.5px solid #cbd5e1; border-radius: 8px; background: #fff; color: #0f172a; font-size: 20px; font-weight: 700; letter-spacing: 0; text-align: center; }
        .pin-verification-dialog .pin-digit:focus { outline: none; border-color: #08306B; box-shadow: 0 0 0 3px rgba(8, 48, 107, 0.15); }
        .pin-verification-dialog .pin-dialog-actions { justify-content: center; }
        .pin-dialog h2 { margin: 0 0 6px; color: #1e293b; font-size: 18px; font-weight: 700; font-family: 'Poppins', 'Segoe UI', sans-serif; }
        .pin-dialog p { color: #64748b; margin: 0 0 16px; font-size: 13px; line-height: 1.5; }
        .pin-dialog input { width: 100%; box-sizing: border-box; min-height: 42px; font-size: 18px; letter-spacing: 0.25em; text-align: center; font-weight: bold; padding: 8px; border: 1.5px solid #e2e8f0; border-radius: 8px; }
        .pin-dialog-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 20px; }
        .general-settings-confirm-overlay { position: fixed; inset: 0; z-index: 1400; display: none; align-items: center; justify-content: center; padding: 18px; background: rgba(15, 23, 42, .48); }
        .general-settings-confirm-overlay.open { display: flex; }
        .general-settings-confirm-dialog { width: min(100%, 540px); max-height: min(90vh, 720px); overflow-y: auto; padding: 24px; border: 1px solid #dbe3ef; border-radius: 14px; background: #fff; box-shadow: 0 24px 64px rgba(15, 23, 42, .24); }
        .general-settings-confirm-dialog h2 { margin: 0 0 6px; color: #08306B; font-size: 20px; }
        .general-settings-confirm-dialog > p { margin: 0 0 16px; color: #64748b; font-size: 13px; line-height: 1.5; }
        .general-settings-change-list { display: grid; gap: 10px; max-height: 240px; overflow-y: auto; margin: 0 0 18px; }
        .general-settings-change { padding: 10px 12px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc; font-size: 12.5px; }
        .general-settings-change strong { display: block; margin-bottom: 4px; color: #0f172a; }
        .general-settings-change-values { display: grid; gap: 3px; color: #475569; overflow-wrap: anywhere; }
        .general-settings-password-label { display: block; margin-bottom: 6px; color: #334155; font-size: 13px; font-weight: 600; }
        #generalSettingsCurrentPassword { width: 100%; min-height: 42px; box-sizing: border-box; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font: inherit; }
        #generalSettingsCurrentPassword:focus { outline: 2px solid rgba(8, 48, 107, .2); border-color: #08306B; }
        .general-settings-confirm-error { margin-top: 10px; padding: 9px 11px; border: 1px solid #fecaca; border-radius: 8px; background: #fef2f2; color: #991b1b; font-size: 12.5px; }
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
                        <a href="#section-security" class="settings-nav-link <?= $activeTab === 'security' ? 'active' : '' ?>" data-nav-target="section-security" <?= $activeTab === 'security' ? 'aria-current="page"' : '' ?>>
                            Security &amp; PIN
                        </a>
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
                                        ? ($isManager ? 'Security PIN Verification Failed' : 'Admin Security PIN Invalid')
                                        : 'Action Notice' ?>
                                </h2>
                                <p id="settingsErrorMessage" style="color: #475569; font-size: 14px; margin-bottom: 22px; line-height: 1.5;">
                                    <?= settings_h($error) ?>
                                </p>
                                <div class="pin-dialog-actions" style="justify-content: center;">
                                    <button type="button" class="btn btn-primary" id="settingsErrorCloseBtn" style="min-width: 150px;">
                                        <?= (stripos($error, 'Current Admin PIN') !== false || ($isManager && stripos($error, 'PIN') !== false))
                                            ? 'Try Again'
                                            : ((stripos($error, 'PIN') !== false) ? 'Change Admin PIN' : 'OK, Got It') ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Section 1: Account -->
                    <section class="settings-page-section" id="section-profile" <?= $activeTab !== 'profile' ? 'hidden' : '' ?>>
                        <?php require __DIR__ . '/../app/account_section.php'; ?>
                    </section>

                    <?php if (auth_user_can($pdo, 'Settings', 'view')): ?>
                    <section class="settings-page-section" id="section-general" <?= $activeTab !== 'general' ? 'hidden' : '' ?>>
                        <h2 class="settings-tab-title">General Settings</h2>
                        <p class="settings-small">These saved values are the shared source for application identity, business details, display formats, time zone, and the preferred landing page.</p>
                        <?php
                            $generalSettingsReady = count(array_intersect(app_general_setting_keys(), array_keys($generalSettings))) === count(app_general_setting_keys());
                            $generalValue = static fn(string $key): string => (string)($generalFormValues[$key] ?? '');
                            $generalOriginalValue = static fn(string $key): string => (string)($generalSettings[$key] ?? '');
                        ?>
                        <?php if (!$generalSettingsReady): ?>
                            <div class="settings-notice settings-error" role="alert">General Settings are not initialized in the database. Apply <code>database/migrations/20261231_general_application_settings.sql</code> to load the initial values.</div>
                        <?php endif; ?>
                        <div class="settings-section">
                            <?php if ($generalSettingsSaveError !== ''): ?>
                                <div class="settings-notice settings-error general-settings-save-error" role="alert"><?= settings_h($generalSettingsSaveError) ?></div>
                            <?php endif; ?>
                            <form method="post" id="generalSettingsForm" class="settings-form" style="align-items: stretch;" data-reopen-confirmation="<?= $generalSettingsSaveError !== '' ? '1' : '0' ?>">
                                <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                <input type="hidden" name="action" value="save_general_settings">
                                <input type="hidden" name="tab" value="general">
                                <input type="hidden" name="confirm_general_settings" id="confirmGeneralSettingsInput" value="0">
                                <div class="general-settings-group">
                                    <h3>Business Information</h3>
                                    <div class="general-settings-fields">
                                <label>System Name<input name="system_name" maxlength="120" required value="<?= settings_h($generalValue('system_name')) ?>" data-original="<?= settings_h($generalOriginalValue('system_name')) ?>" <?= !$canEditGeneralSettings ? 'disabled' : '' ?>></label>
                                <label>Business / Resort Name<input name="business_name" maxlength="150" required value="<?= settings_h($generalValue('business_name')) ?>" data-original="<?= settings_h($generalOriginalValue('business_name')) ?>" <?= !$canEditGeneralSettings ? 'disabled' : '' ?>></label>
                                <label>Business Address<input name="business_address" maxlength="200" value="<?= settings_h($generalValue('business_address')) ?>" data-original="<?= settings_h($generalOriginalValue('business_address')) ?>" <?= !$canEditGeneralSettings ? 'disabled' : '' ?>></label>
                                <label>Contact Number<input name="business_contact" maxlength="80" value="<?= settings_h($generalValue('business_contact')) ?>" data-original="<?= settings_h($generalOriginalValue('business_contact')) ?>" <?= !$canEditGeneralSettings ? 'disabled' : '' ?>></label>
                                <label>Email Address<input name="business_email" type="email" maxlength="150" value="<?= settings_h($generalValue('business_email')) ?>" data-original="<?= settings_h($generalOriginalValue('business_email')) ?>" <?= !$canEditGeneralSettings ? 'disabled' : '' ?>></label>
                                    </div>
                                </div>
                                <div class="general-settings-group">
                                    <h3>Regional Formats</h3>
                                    <div class="general-settings-fields">
                                <label>Currency
                                    <select name="currency_code" data-original="<?= settings_h($generalOriginalValue('currency_code')) ?>" <?= !$canEditGeneralSettings ? 'disabled' : '' ?>>
                                        <?php foreach (app_currency_symbols() as $code => $symbol): ?>
                                            <option value="<?= settings_h($code) ?>" <?= $generalValue('currency_code') === $code ? 'selected' : '' ?>><?= settings_h($code . ' (' . $symbol . ')') ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label>Date Format
                                    <select name="date_format" data-original="<?= settings_h($generalOriginalValue('date_format')) ?>" <?= !$canEditGeneralSettings ? 'disabled' : '' ?>>
                                        <?php foreach (['m-d-Y' => 'MM-DD-YYYY', 'd-m-Y' => 'DD-MM-YYYY', 'Y-m-d' => 'YYYY-MM-DD', 'm/d/Y' => 'MM/DD/YYYY', 'd/m/Y' => 'DD/MM/YYYY'] as $format => $label): ?>
                                            <option value="<?= settings_h($format) ?>" <?= $generalValue('date_format') === $format ? 'selected' : '' ?>><?= settings_h($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label>Time Zone
                                    <select name="time_zone" data-original="<?= settings_h($generalOriginalValue('time_zone')) ?>" <?= !$canEditGeneralSettings ? 'disabled' : '' ?>>
                                        <?php foreach (DateTimeZone::listIdentifiers() as $zone): ?>
                                            <option value="<?= settings_h($zone) ?>" <?= $generalValue('time_zone') === $zone ? 'selected' : '' ?>><?= settings_h($zone) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                    </div>
                                </div>
                                <div class="general-settings-group">
                                    <h3>Application Navigation</h3>
                                    <div class="general-settings-fields">
                                <label>Default Landing Page
                                    <select name="default_landing_page" data-original="<?= settings_h($generalOriginalValue('default_landing_page')) ?>" <?= !$canEditGeneralSettings ? 'disabled' : '' ?>>
                                        <?php foreach (app_landing_destinations() as $path => [$module, $permission]): ?>
                                            <option value="<?= settings_h($path) ?>" <?= $generalValue('default_landing_page') === $path ? 'selected' : '' ?>><?= settings_h($module) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                    </div>
                                </div>
                                <?php if ($canEditGeneralSettings): ?>
                                    <button class="btn btn-primary" type="submit" id="openGeneralSettingsConfirmationBtn">Save General Settings</button>
                                    <div class="general-settings-confirm-overlay" id="generalSettingsConfirmModal" role="dialog" aria-modal="true" aria-labelledby="generalSettingsConfirmTitle" hidden>
                                        <div class="general-settings-confirm-dialog">
                                            <h2 id="generalSettingsConfirmTitle">Confirm Changes</h2>
                                            <p>Review and authorize these system-wide configuration changes.</p>
                                            <div class="general-settings-change-list" id="generalSettingsChangeList"></div>
                                            <label class="general-settings-password-label" for="generalSettingsCurrentPassword">Current Password</label>
                                            <input type="password" name="current_password" id="generalSettingsCurrentPassword" autocomplete="current-password">
                                            <div class="general-settings-confirm-error" id="generalSettingsConfirmError" role="alert" <?= $generalSettingsSaveError === '' ? 'hidden' : '' ?>><?= settings_h($generalSettingsSaveError) ?></div>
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

                    <!-- Section 2: Security (Admin Security PIN) -->
                    <section class="settings-page-section" id="section-security" <?= $activeTab !== 'security' ? 'hidden' : '' ?>>
                        <h2 class="settings-tab-title">Security &amp; PIN</h2>

                        <!-- Card 1: Admin Security PIN -->
                        <?php if ($isBusinessAdmin): ?>
                        <div class="settings-section" id="admin-pin-section">
                            <h3 class="profile-card-title" style="margin-bottom: 6px;">Admin Security PIN</h3>
                            <p class="settings-small">
                                A secure 8-digit PIN is strictly required before any user accounts can be added, edited, deactivated, or deleted.
                            </p>

                            <?php if (!$pinExists): ?>
                                <div class="settings-notice settings-error" style="margin-bottom: 14px;">
                                    <strong>Action Required:</strong> No Admin Security PIN is currently set. Please create your Admin PIN below to enable user management operations.
                                </div>
                            <?php elseif ($adminPinMustChange): ?>
                                <div class="settings-notice settings-error" style="margin-bottom: 14px;">
                                    The Admin Security PIN was recovered. Enter the one-time PIN as the current PIN below and set a new personal PIN before continuing protected account actions.
                                </div>
                            <?php else: ?>
                                <div class="settings-notice" style="margin-bottom: 14px;">
                                    ✓ Admin Security PIN is active and protecting account modifications. If you forget it, contact the designated IT Super Admin for a one-time recovery PIN.
                                </div>
                            <?php endif; ?>

                            <form method="post" class="settings-form" id="setPinForm" data-require-pin="<?= $pinExists ? '1' : '0' ?>">
                                <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                <input type="hidden" name="action" value="set_pin">

                                <?php if ($pinExists): ?>
                                    <label style="min-width: 200px; flex: 1 1 200px;">
                                        Current 8-digit Admin PIN <span style="color: var(--danger);">*</span>
                                        <div class="password-field-wrapper">
                                            <input name="current_pin" id="currentPinInput" type="password" inputmode="numeric" minlength="8" maxlength="8" pattern="[0-9]{8}" required autocomplete="current-password" placeholder="Enter current 8-digit PIN">
                                            <button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN">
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
                                        <small style="display: block; margin-top: 5px; color: #64748b; font-size: 11.5px;">Your current 8-digit PIN is verified before the new PIN is saved.</small>
                                    </label>
                                <?php endif; ?>

                                <label style="min-width: 200px; flex: 1 1 200px;">
                                    <?= $pinExists ? 'New Admin PIN (8 digits)' : 'Set Admin PIN (8 digits)' ?> <span style="color: var(--danger);">*</span>
                                    <div class="password-field-wrapper">
                                        <input name="pin" id="setPinInput" type="password" inputmode="numeric" minlength="8" maxlength="8" pattern="[0-9]{8}" required autocomplete="new-password" placeholder="Enter 8-digit PIN">
                                        <button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN">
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
                                </label>
                                <label style="min-width: 200px; flex: 1 1 200px;">
                                    Confirm <?= $pinExists ? 'New ' : '' ?>PIN <span style="color: var(--danger);">*</span>
                                    <div class="password-field-wrapper">
                                        <input name="pin_confirm" id="setPinConfirmInput" type="password" inputmode="numeric" minlength="8" maxlength="8" pattern="[0-9]{8}" required autocomplete="new-password" placeholder="Confirm 8-digit PIN">
                                        <button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN">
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
                                </label>
                                <button class="btn btn-primary" type="submit"><?= $pinExists ? 'Update PIN' : 'Save Security PIN' ?></button>
                            </form>
                        </div>
                        <?php endif; ?>

                        <?php if ($isManager): ?>
                            <div class="settings-section" id="manager-pin-section">
                                <h3 class="profile-card-title" style="margin-bottom: 6px;">My Security PIN</h3>
                                <?php if ($managerPinState === null): ?>
                                    <div class="settings-notice settings-error" role="status">
                                        Your Security PIN has not been provisioned. Contact the IT Super Admin.
                                    </div>
                                <?php else: ?>
                                    <?php if (!empty($managerPinState['must_change'])): ?>
                                        <div class="settings-notice settings-error" role="status">
                                            Change your one-time Security PIN before using password resets.
                                        </div>
                                    <?php else: ?>
                                        <div class="settings-notice" role="status">Your personal Security PIN is active.</div>
                                    <?php endif; ?>
                                    <form method="post" class="settings-form" autocomplete="off">
                                        <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                        <input type="hidden" name="action" value="change_manager_pin">
                                        <label>
                                            Current PIN
                                            <input type="password" name="current_pin" inputmode="numeric" pattern="[0-9]{6,12}" minlength="6" maxlength="12" required autocomplete="off">
                                        </label>
                                        <label>
                                            New PIN
                                            <input type="password" name="new_pin" inputmode="numeric" pattern="[0-9]{6,12}" minlength="6" maxlength="12" required autocomplete="new-password">
                                        </label>
                                        <label>
                                            Confirm New PIN
                                            <input type="password" name="confirm_pin" inputmode="numeric" pattern="[0-9]{6,12}" minlength="6" maxlength="12" required autocomplete="new-password">
                                        </label>
                                        <button class="btn btn-primary" type="submit">Change My PIN</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($isItSuperAdmin): ?>
                            <div class="settings-section" id="admin-pin-recovery">
                                <h3 class="profile-card-title" style="margin-bottom: 6px;">Admin Security PIN Recovery</h3>
                                <p class="settings-small">Issue a random one-time PIN for the shared Admin Security PIN. The Business Administrator must change it before protected account actions can continue.</p>
                                <form method="post" onsubmit="return confirm('Invalidate the current shared Admin Security PIN and issue a one-time recovery PIN?');">
                                    <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                    <input type="hidden" name="action" value="recover_admin_pin">
                                    <button class="btn btn-secondary" type="submit">Issue One-Time Admin PIN</button>
                                </form>
                            </div>
                            <div class="settings-section" id="manager-pin-recovery">
                                <h3 class="profile-card-title" style="margin-bottom: 6px;">Manager Security PIN Recovery</h3>
                                <p class="settings-small">Provision or recover an active Manager’s PIN. The one-time PIN is shown only in this IT-only session and must be changed on first use.</p>
                                <form method="post" onsubmit="return confirm('Issue a new one-time PIN and invalidate the selected Manager’s current PIN?');">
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
                    </section>

                    <?php if ($canViewUserAccounts): ?>
                    <!-- Section 3: User Accounts -->
                    <section class="settings-page-section" id="section-users" <?= $activeTab !== 'users' ? 'hidden' : '' ?>>
                        <div class="settings-tab-header-row">
                            <div>
                                <h2 class="settings-tab-title">User Accounts</h2>
                                <p class="settings-small" style="margin: 0;">Authorized administrator, manager, and staff accounts with system access.</p>
                            </div>
                            <?php if (auth_user_can($pdo, 'User Accounts', 'add')): ?>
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
                            $isTargetProtected = !empty($u['account_type']) || $u['role_name'] === 'IT Super Admin';
                            $canResetTarget = $u['role_name'] !== 'IT Super Admin'
                                && auth_user_can($pdo, 'User Accounts', 'reset_password')
                                && (!$isManager || (!$isTargetAdmin
                                    && (string)($u['account_type'] ?? '') !== 'business_admin'
                                    && (int)$u['id'] !== (int)$authUser['id']));
                            $canManageTarget = auth_user_can($pdo, 'User Accounts', 'edit')
                                && !$isTargetProtected
                                && (!$isManager || ($u['role_name'] !== 'Admin' && (int)$u['id'] !== (int)$authUser['id']));
                            $canDeactivateTarget = auth_user_can($pdo, 'User Accounts', 'deactivate')
                                && !$isTargetProtected
                                && !($isTargetAdmin && $u['status'] === 'Active');
                            $canDeleteTarget = auth_user_can($pdo, 'User Accounts', 'delete')
                                && !$isTargetProtected
                                && !$isTargetAdmin;
                            $canEditPermissionsTarget = $canManagePermissions
                                && !$isTargetProtected
                                && (int)$u['id'] !== (int)$authUser['id'];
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
                                    <?php if ($canResetTarget || $canManageTarget || ($canManageTarget && $isLocked) || $canDeactivateTarget || $canDeleteTarget || $canEditPermissionsTarget): ?>
                                    <div class="user-action-dropdown">
                                        <button type="button" class="btn btn-secondary btn-sm user-action-trigger" aria-haspopup="true" aria-expanded="false">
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

                                            <?php if ($canEditPermissionsTarget): ?>
                                            <button type="button" class="user-action-item js-edit-user-permissions"
                                                    data-id="<?= (int)$u['id'] ?>"
                                                    data-mode="<?= settings_h($u['permission_mode']) ?>"
                                                    data-permissions="<?= settings_h(json_encode($userPermissionGrantsForUi[(int)$u['id']] ?? [], JSON_UNESCAPED_UNICODE)) ?>">
                                                <span>Permissions</span>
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
                                            <form method="post" class="<?= $isBusinessAdmin ? 'js-pin-protected-form' : '' ?>" data-action-desc="<?= $u['status'] === 'Active' ? 'deactivating account for ' . settings_h($u['username']) : 'activating account for ' . settings_h($u['username']) ?>" style="margin: 0;">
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
                                                <form method="post" class="<?= $isBusinessAdmin ? 'js-pin-protected-form' : '' ?>" data-action-desc="deleting user account '<?= settings_h($u['username']) ?>'" style="margin: 0;">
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
                    <h2 class="settings-tab-title">Roles &amp; Module Permissions</h2>
                    <p class="settings-small" style="margin: 0;">Configure fine-grained module access levels and specific operational capabilities.</p>
                </div>
                <form method="get" action="settings.php#section-roles" class="settings-inline" id="roleSelectForm">
                    <label style="font-size: 13px; font-weight: 500; color: #64748b;">
                        Select Role:
                        <select name="role" onchange="this.form.submit()" style="min-width: 140px; padding: 6px 12px; border: 1px solid #e2e8f0; border-radius: 8px;">
                            <?php foreach ($roles as $role): ?>
                                <option value="<?= $role['id'] ?>" <?= $selectedRoleId == (int)$role['id'] ? 'selected' : '' ?>>
                                    <?= settings_h($role['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </form>
            </div>
            <?php if ($selectedRoleName !== '' && !in_array($selectedRoleName, ['Admin', 'Manager', 'Staff', 'Accounting', 'IT Super Admin', 'Receptionist', 'Encoder', 'Pantry'], true)): ?>
                <form method="post" class="<?= $isBusinessAdmin ? 'js-pin-protected-form' : '' ?> settings-inline" data-action-desc="renaming role <?= settings_h($selectedRoleName) ?>" style="margin: 0 0 14px;">
                    <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                    <input type="hidden" name="action" value="rename_role">
                    <input type="hidden" name="tab" value="roles">
                    <input type="hidden" name="role_id" value="<?= $selectedRoleId ?>">
                    <label for="departmentRoleName" style="font-size: 13px; font-weight: 500; color: #64748b;">
                        Department role name:
                        <input type="text" name="role_name" id="departmentRoleName" value="<?= settings_h($selectedRoleName) ?>" maxlength="40" required style="min-width: 220px; padding: 6px 12px; border: 1px solid #e2e8f0; border-radius: 8px;">
                    </label>
                    <button class="btn btn-secondary" type="submit">Update Role Name</button>
                </form>
            <?php endif; ?>
            <div class="settings-section" id="roles-permissions-section">

                <?php if ($selectedRoleName === 'Admin'): ?>
                    <div class="settings-notice">
                        <strong>Business Administrator:</strong> Has comprehensive business access. IT maintenance, diagnostics, and backup controls remain exclusive to the IT Super Admin.
                    </div>
                <?php elseif ($selectedRoleName === 'IT Super Admin'): ?>
                    <div class="settings-notice">
                        <strong>IT Super Admin:</strong> Protected technical role. Its capabilities are fixed and cannot be edited in this matrix.
                    </div>
                <?php else: ?>
                    <form method="post" class="<?= $isBusinessAdmin ? 'js-pin-protected-form' : '' ?>" data-action-desc="updating permissions for role <?= settings_h($selectedRoleName) ?>">
                        <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                        <input type="hidden" name="action" value="save_permissions">
                        <input type="hidden" name="role_id" value="<?= $selectedRoleId ?>">

                        <div class="settings-table-wrap">
                            <table class="settings-table">
                                <thead>
                                    <tr>
                                        <th>Module</th>
                                        <th>Access Level &amp; Capabilities</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($modules as $module): ?>
                                    <tr>
                                        <td><strong><?= settings_h($module) ?></strong></td>
                                        <td>
                                            <select name="access[<?= settings_h($module) ?>]" style="min-width: 160px;">
                                                <?php foreach (['none'=>'No Access','view'=>'View Only','add'=>'View & Add','edit'=>'View & Edit','export'=>'View & Export','full'=>'Full Access'] as $value => $label): ?>
                                                    <option value="<?= $value ?>" <?= settings_access_level($savedPermissions, $module) === $value ? 'selected' : '' ?>>
                                                        <?= $label ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <?php if (isset($additionalPermissionChoices[$module])): ?>
                                                <div class="settings-extra-permissions">
                                                    <span>Additional operational permissions:</span>
                                                    <?php foreach ($additionalPermissionChoices[$module] as $permission => $label): ?>
                                                        <label>
                                                            <input type="checkbox" name="extra_permissions[<?= settings_h($module) ?>][]" value="<?= settings_h($permission) ?>"
                                                                <?= isset($savedPermissions[$module][$permission]) ? 'checked' : '' ?>
                                                                <?= ($isManager && $module === 'User Accounts' && $permission === 'deactivate') ? 'disabled' : '' ?>>
                                                            <?= settings_h($label) ?>
                                                        </label>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div style="margin-top: 16px; display: flex; justify-content: flex-end;">
                            <button class="btn btn-primary" type="submit">Save Permissions</button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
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
                            <form method="post" style="margin: 0;" onsubmit="return confirm('Verify registered legacy backups and update metadata only for files that pass integrity verification?');">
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
                <form method="post" class="settings-inline" onsubmit="return confirm('Change maintenance mode for all non-IT users?');">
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

        <form method="post" id="addUserForm" class="<?= $isBusinessAdmin ? 'js-pin-protected-form' : '' ?>" data-action-desc="creating a new user account">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="save_user">
            <input type="hidden" name="confirm_user_creation" id="confirmUserCreationInput" value="0">

            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-field full-width">
                        <label for="addFullName">Full Name <span style="color: var(--danger);">*</span></label>
                        <input type="text" name="full_name" id="addFullName" required maxlength="160" placeholder="e.g. Maria Santos">
                    </div>

                    <div class="form-field">
                        <label for="addUsername">Username <span style="color: var(--danger);">*</span></label>
                        <input type="text" name="username" id="addUsername" required minlength="3" maxlength="80" pattern="[A-Za-z0-9_.-]{3,80}" placeholder="e.g. msantos">
                    </div>

                    <div class="form-field">
                        <label for="addPassword">Temporary Password <span style="color: var(--danger);">*</span></label>
                        <div class="password-field-wrapper">
                            <input type="password" name="password" id="addPassword" required minlength="8" autocomplete="new-password" placeholder="At least 8 characters">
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
                            <input type="password" name="password_confirm" id="addPasswordConfirm" required minlength="8" autocomplete="new-password" placeholder="Confirm temporary password">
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
                        <label for="addRoleId">Role <span style="color: var(--danger);">*</span></label>
                        <select name="role_id" id="addRoleId" required>
                            <?php foreach ($roles as $role): ?>
                                <?php if ($role['name'] !== 'IT Super Admin' && (!$isManager || $role['name'] !== 'Admin')): ?>
                                    <option value="<?= $role['id'] ?>"><?= settings_h($role['name']) ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="addStatus">Status <span style="color: var(--danger);">*</span></label>
                        <select name="status" id="addStatus" required>
                            <option value="Active">Active</option>
                            <option value="Inactive">Inactive</option>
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
        <h2 id="confirmAddUserTitle">Confirm New User Account</h2>
        <p id="confirmAddUserDescription">Review these details before creating the account. The temporary password will not be shown.</p>
        <div class="general-settings-change-list" id="confirmAddUserDetails"></div>
        <div class="general-settings-confirm-actions">
            <button type="button" class="btn btn-secondary" id="cancelAddUserConfirmationBtn">Back to Details</button>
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

        <form method="post" id="editUserForm" class="<?= $isBusinessAdmin ? 'js-pin-protected-form' : '' ?>" data-action-desc="updating user account details">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="save_user">
            <input type="hidden" name="id" id="editUserId" value="">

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
                            <?php foreach ($roles as $role): ?>
                                <?php if ($role['name'] !== 'IT Super Admin' && (!$isManager || $role['name'] !== 'Admin')): ?>
                                    <option value="<?= $role['id'] ?>"><?= settings_h($role['name']) ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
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

<?php if ($canManagePermissions): ?>
<div class="modal" id="userPermissionsModal" role="dialog" aria-modal="true" aria-labelledby="userPermissionsTitle">
    <div class="modal-dialog" style="max-width: 900px;">
<div class="modal-header">
    <div>
        <h2 id="userPermissionsTitle">User Permission Overrides</h2>
        <p id="userPermissionsSubtitle">Choose whether this account inherits its role permissions or uses a custom allowlist.</p>
    </div>
    <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
</div>
<form method="post" id="userPermissionsForm" class="<?= $isBusinessAdmin ? 'js-pin-protected-form' : '' ?>" data-action-desc="updating a user permission override">
    <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
    <input type="hidden" name="action" value="save_user_permissions">
    <input type="hidden" name="tab" value="users">
    <input type="hidden" name="user_id" id="permissionUserId" value="">
    <div class="modal-body">
        <div class="form-field" style="max-width: 360px; margin-bottom: 16px;">
            <label for="permissionMode">Permission source</label>
            <select name="permission_mode" id="permissionMode">
                <option value="inherit">Inherit role permissions</option>
                <option value="custom">Custom user permissions</option>
            </select>
        </div>
        <div class="settings-notice" id="permissionModeHint">Inherited users receive the current permissions assigned to their role.</div>
        <div id="userPermissionControls" class="settings-table-wrap" style="max-height: 52vh; overflow: auto;">
            <?php foreach ($modules as $module): ?>
                <fieldset style="border: 1px solid #e2e8f0; border-radius: 8px; margin: 0 0 10px; padding: 10px 12px;">
                    <legend style="padding: 0 6px; font-weight: 700; color: #1e293b;"><?= settings_h($module) ?></legend>
                    <div class="settings-extra-permissions" style="margin: 0; border: 0; padding: 0; background: transparent;">
                        <?php foreach ($permissions as $permission): ?>
                            <label>
                                <input type="checkbox" name="user_permissions[<?= settings_h($module) ?>][]" value="<?= settings_h($permission) ?>">
                                <?= settings_h(ucfirst($permission)) ?>
                            </label>
                        <?php endforeach; ?>
                        <?php foreach ($additionalPermissionChoices[$module] ?? [] as $permission => $label): ?>
                            <label>
                                <input type="checkbox" name="user_permissions[<?= settings_h($module) ?>][]" value="<?= settings_h($permission) ?>"
                                    data-permission-locked="<?= ($isManager && $module === 'User Accounts' && in_array($permission, ['delete', 'deactivate'], true)) ? '1' : '0' ?>"
                                    <?= ($isManager && $module === 'User Accounts' && in_array($permission, ['delete', 'deactivate'], true)) ? 'disabled' : '' ?>>
                                <?= settings_h($label) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
        <button type="submit" class="btn btn-primary">Save User Permissions</button>
    </div>
</form>
    </div>
</div>
<?php endif; ?>

<!-- Modal: Reset Password -->
<div class="modal" id="resetPasswordModal" role="dialog" aria-modal="true" aria-labelledby="resetPasswordTitle">
    <div class="modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="resetPasswordTitle">Reset User Password</h2>
                <p id="resetPasswordSubtitle">Reset this account to a unique one-time temporary password.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <form method="post" id="resetPasswordForm" class="<?= $isBusinessAdmin ? 'js-pin-protected-form' : '' ?>" data-action-desc="resetting password">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="reset_password">
            <input type="hidden" name="id" id="resetUserId" value="">

            <div class="modal-body">
                <div class="form-field full-width" style="margin-bottom: 14px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 14px;">
                    <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #64748b;">Selected User Account</div>
                    <div id="resetUsernameDisplay" style="font-size: 15px; font-weight: 700; color: #0f172a; margin-top: 2px;">—</div>
                </div>

                <div class="form-field full-width" style="margin-top: 14px; background: #fff7ed; border: 1px solid #fed7aa; border-radius: 8px; padding: 12px 14px;">
                    <div style="font-size: 12px; font-weight: 700; color: #9a3412;">One-Time Temporary Password</div>
                    <div style="font-size: 13px; color: #7c2d12; margin-top: 4px;">A unique temporary password will be generated and displayed after the reset succeeds.</div>
                </div>

                <?php if ($isManager): ?>
                    <?php if ($managerPinState === null || !empty($managerPinState['must_change'])): ?>
                        <div class="settings-notice settings-error" role="status">Set your provisioned one-time PIN to a personal PIN before resetting passwords.</div>
                    <?php else: ?>
                        <div class="form-field full-width" style="margin-top: 14px;">
                            <label for="managerResetPin">Your Security PIN <span style="color: var(--danger);">*</span></label>
                            <input type="password" name="security_pin" id="managerResetPin" inputmode="numeric" pattern="[0-9]{6,12}" minlength="6" maxlength="12" required autocomplete="current-password">
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <p style="font-size: 12px; color: #64748b; margin-top: 12px; line-height: 1.45;">
                    The user will be required to change this temporary password upon next login. All active sessions for this account will be invalidated immediately.
                </p>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary" <?= $isManager && ($managerPinState === null || !empty($managerPinState['must_change'])) ? 'disabled' : '' ?>>Reset Password</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Confirm Admin PIN Update -->
<div class="modal" id="confirmPinUpdateModal" role="dialog" aria-modal="true" aria-labelledby="confirmPinUpdateTitle">
    <div class="modal-dialog" style="max-width: 480px;">
        <div class="modal-header">
            <div>
                <h2 id="confirmPinUpdateTitle">Confirm Admin PIN Update</h2>
                <p>Security Authorization Confirmation</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>
        <div class="modal-body">
            <p style="font-size: 14px; line-height: 1.55; color: var(--text, #1e293b); margin: 0 0 12px 0;">
                Are you sure you want to update the Admin Security PIN? This change will affect the security protection for account modifications.
            </p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal id="btnCancelPinUpdate">Cancel</button>
            <button type="button" class="btn btn-primary" id="btnConfirmPinUpdate">Confirm Update</button>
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
                Enter your 8-digit Admin PIN
                <div class="pin-digit-row" id="verificationPinDigits" role="group" aria-label="Admin PIN, exactly 8 digits">
                    <?php for ($pinDigit = 1; $pinDigit <= 8; $pinDigit++): ?>
                        <input class="pin-digit" type="password" inputmode="numeric" pattern="[0-9]" minlength="1" maxlength="1" autocomplete="one-time-code" aria-label="Admin PIN digit <?= $pinDigit ?> of 8">
                    <?php endfor; ?>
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
    <div class="modal-dialog" style="max-width: 580px;">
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
                <div class="settings-notice settings-error" style="border-left: 4px solid #dc2626; padding: 14px 18px; margin-bottom: 16px; line-height: 1.5;">
                    <strong style="display: block; font-size: 14px; margin-bottom: 4px;">CRITICAL SYSTEM WARNING:</strong>
                    Restoring a database backup replaces existing accounting, inventory, and sales records with the contents of the selected archive.
                    <br><br>
                    <strong>Automatic Protection:</strong> A pre-restore safety snapshot of the live database will be created automatically before restoration begins.
                </div>

                <div class="form-field full-width" id="existingBackupSelectWrap" style="margin-bottom: 14px;">
                    <label for="existingBackupSelect">Production Backups Created After IT Protection</label>
                    <select name="existing_backup_id" id="existingBackupSelect" required style="width: 100%; min-height: 38px;">
                        <?php if (empty($availableSuccessfulBackups)): ?>
                            <option value="">No verified backups found on server</option>
                        <?php else: ?>
                            <?php foreach ($availableSuccessfulBackups as $ab): ?>
                                <option value="<?= (int)$ab['id'] ?>">
                                    <?= pi_datetime($ab['created_at']) ?> &mdash; <?= settings_h($ab['file_name']) ?> [<?= settings_h($ab['database_name']) ?>] (<?= backup_format_size((int)$ab['file_size']) ?>)
                                </option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                </div>

                <div class="form-field full-width" style="margin-bottom: 14px;">
                    <label for="adminRestorePassword">Confirm Your Current Login Password <span style="color: var(--danger);">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" name="admin_password" id="adminRestorePassword" required autocomplete="current-password" placeholder="Enter your current login password">
                        <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                </div>

                <?php if ($isManager): ?>
                    <div class="form-field full-width" style="margin-bottom: 14px;">
                        <label for="managerRestorePin">Your Security PIN <span style="color: var(--danger);">*</span></label>
                        <input type="password" name="security_pin" id="managerRestorePin" inputmode="numeric" pattern="[0-9]{6,12}" minlength="6" maxlength="12" required autocomplete="current-password" <?= $managerPinState === null || !empty($managerPinState['must_change']) ? 'disabled' : '' ?>>
                        <?php if ($managerPinState === null || !empty($managerPinState['must_change'])): ?>
                            <small class="settings-notice settings-error">Set your provisioned one-time PIN to a personal PIN before restoring backups.</small>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div class="form-field full-width" style="margin-bottom: 8px;">
                    <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer; color: #dc2626; font-size: 13px; font-weight: 500;">
                        <input type="checkbox" name="confirm_restore" value="1" required id="confirmRestoreCheck" style="margin-top: 2px;">
                        <span>I understand that this action replaces current database records and authorize live restoration.</span>
                    </label>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-danger" id="confirmRestoreSubmitBtn" style="background: #dc2626; border-color: #b91c1c;" <?= $isManager && ($managerPinState === null || !empty($managerPinState['must_change'])) ? 'disabled' : '' ?>>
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

            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; font-size: 13px; margin-bottom: 16px;">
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
    };
    const focusAdminPinEntry = () => {
        const nextInput = pinDigitInputs.find((input) => !input.value) || pinDigitInputs[0];
        if (nextInput) nextInput.focus();
    };

    pinDigitInputs.forEach((input, index) => {
        input.addEventListener('focus', () => input.select());
        input.addEventListener('input', () => {
            const digit = input.value.replace(/\D/g, '').slice(-1);
            input.value = digit;
            syncAdminPinEntry();
            if (digit && pinDigitInputs[index + 1]) pinDigitInputs[index + 1].focus();
        });
        input.addEventListener('paste', (event) => {
            const pastedText = event.clipboardData?.getData('text') || '';
            if (!/^[0-9]{1,8}$/.test(pastedText)) return;
            const pastedDigits = pastedText;
            event.preventDefault();
            resetAdminPinEntry();
            pastedDigits.split('').forEach((digit, digitIndex) => {
                if (pinDigitInputs[digitIndex]) pinDigitInputs[digitIndex].value = digit;
            });
            syncAdminPinEntry();
            const nextInput = pinDigitInputs[Math.min(pastedDigits.length, pinDigitInputs.length - 1)];
            if (nextInput) nextInput.focus();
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

    if (addUserForm && confirmAddUserModal && confirmUserCreationInput) {
        const closeAddUserConfirmation = () => {
            confirmAddUserModal.classList.remove('open');
            addUserForm.querySelector('[type="submit"]')?.focus();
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

    const closeModal = (modal) => {
        if (!modal) return;
        modal.classList.remove('show');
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

    // Add User Modal Trigger
    const openAddUserBtn = document.getElementById('openAddUserBtn');
    const addUserModal = document.getElementById('addUserModal');
    if (openAddUserBtn && addUserModal) {
        openAddUserBtn.addEventListener('click', () => {
            openModal(addUserModal);
        });
    }

    // Edit User Modal Trigger
    const editUserModal = document.getElementById('editUserModal');
    document.querySelectorAll('.js-edit-user').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.getElementById('editUserId').value = btn.dataset.id;
            document.getElementById('editFullName').value = btn.dataset.fullname;
            document.getElementById('editUsername').value = btn.dataset.username;
            document.getElementById('editRoleId').value = btn.dataset.roleId;
            document.getElementById('editStatus').value = btn.dataset.status;

            const statusSelect = document.getElementById('editStatus');
            statusSelect.disabled = true;

            openModal(editUserModal);
        });
    });

    const userPermissionsModal = document.getElementById('userPermissionsModal');
    const permissionMode = document.getElementById('permissionMode');
    const permissionControls = document.getElementById('userPermissionControls');
    const permissionModeHint = document.getElementById('permissionModeHint');
    const updatePermissionMode = () => {
        const inherited = !permissionMode || permissionMode.value === 'inherit';
        if (permissionControls) {
            permissionControls.querySelectorAll('input[type="checkbox"]').forEach((input) => {
                input.disabled = inherited || input.dataset.permissionLocked === '1';
            });
        }
        if (permissionModeHint) {
            permissionModeHint.textContent = inherited
                ? 'Inherited users receive the current permissions assigned to their role.'
                : 'Custom permissions replace the role grants. Unchecked permissions will be denied.';
        }
    };
    if (permissionMode) permissionMode.addEventListener('change', updatePermissionMode);
    document.querySelectorAll('.js-edit-user-permissions').forEach((button) => {
        button.addEventListener('click', () => {
            const form = document.getElementById('userPermissionsForm');
            if (!form || !permissionMode || !permissionControls) return;
            document.getElementById('permissionUserId').value = button.dataset.id || '';
            permissionMode.value = button.dataset.mode === 'custom' ? 'custom' : 'inherit';
            const selected = JSON.parse(button.dataset.permissions || '{}');
            permissionControls.querySelectorAll('input[type="checkbox"]').forEach((input) => {
                const module = input.name.match(/^user_permissions\[([^\]]+)\]/);
                const grants = module ? selected[module[1]] || [] : [];
                input.checked = Array.isArray(grants) && grants.includes(input.value);
            });
            updatePermissionMode();
            openModal(userPermissionsModal);
        });
    });

    // Reset Password Modal Trigger
    const resetPasswordModal = document.getElementById('resetPasswordModal');
    document.querySelectorAll('.js-reset-pass').forEach((btn) => {
        btn.addEventListener('click', () => {
            const uid = btn.dataset.id;
            const uname = btn.dataset.username || '';
            document.getElementById('resetUserId').value = uid;
            const userDisplay = document.getElementById('resetUsernameDisplay');
            if (userDisplay) userDisplay.textContent = uname;
            document.getElementById('resetPasswordSubtitle').textContent = `Reset account '${uname}' to a unique one-time temporary password.`;
            openModal(resetPasswordModal);
        });
    });

    // Intercept all protected forms for Admin PIN confirmation
    document.querySelectorAll('.js-pin-protected-form').forEach((form) => {
        form.addEventListener('submit', (e) => {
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

    // Dedicated handler for Set/Update Admin PIN form with Confirmation Popup
    const setPinForm = document.getElementById('setPinForm');
    const confirmPinUpdateModal = document.getElementById('confirmPinUpdateModal');
    const btnConfirmPinUpdate = document.getElementById('btnConfirmPinUpdate');
    let isPinUpdateConfirmed = false;

    if (setPinForm) {
        setPinForm.addEventListener('submit', (e) => {
            if (isPinUpdateConfirmed) {
                // Already confirmed via the confirmation popup; let the form submit normally
                return;
            }

            e.preventDefault();

            const currentPinInput = document.getElementById('currentPinInput');
            const pinInput = document.getElementById('setPinInput');
            const confirmInput = document.getElementById('setPinConfirmInput');

            // 1. Check HTML5 pattern/required validation
            if (!setPinForm.checkValidity()) {
                setPinForm.reportValidity();
                return;
            }

            // 2. Validate current PIN presence if PIN already exists
            if (currentPinInput && !/^[0-9]{8}$/.test(currentPinInput.value)) {
                alert('Enter your current 8-digit Admin PIN.');
                currentPinInput.focus();
                return;
            }

            // 3. Validate new Admin PIN format (exactly 8 numeric digits)
            if (pinInput && !/^[0-9]{8}$/.test(pinInput.value)) {
                alert('Admin PIN must contain exactly 8 numeric digits.');
                pinInput.focus();
                return;
            }

            // 4. Validate that new PIN and confirm PIN match
            if (pinInput && confirmInput && pinInput.value !== confirmInput.value) {
                alert('The New PIN and Confirm PIN do not match.');
                confirmInput.focus();
                return;
            }

            // 5. Validate that new PIN is not identical to current PIN
            if (currentPinInput && pinInput && currentPinInput.value === pinInput.value) {
                alert('The new Admin PIN cannot be the same as your current Admin PIN.');
                pinInput.focus();
                return;
            }

            // All validations passed: open confirmation modal
            if (btnConfirmPinUpdate) {
                btnConfirmPinUpdate.disabled = false;
                btnConfirmPinUpdate.textContent = 'Confirm Update';
            }
            if (confirmPinUpdateModal) {
                openModal(confirmPinUpdateModal);
            } else {
                if (confirm('Are you sure you want to update the Admin Security PIN? This change will affect the security protection for account modifications.')) {
                    isPinUpdateConfirmed = true;
                    setPinForm.submit();
                }
            }
        });

        if (btnConfirmPinUpdate) {
            btnConfirmPinUpdate.addEventListener('click', () => {
                // Prevent duplicate submissions
                btnConfirmPinUpdate.disabled = true;
                btnConfirmPinUpdate.textContent = 'Updating PIN...';
                isPinUpdateConfirmed = true;
                setPinForm.submit();
            });
        }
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
            if (!pendingForm || !/^[0-9]{8}$/.test(pinInput.value)) {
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
            pendingForm.submit();
        });

        pinDigitInputs.forEach((input, index) => {
            input.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    verifyBtn.click();
                } else if (event.key === 'Backspace') {
                    event.preventDefault();
                    if (input.value) {
                        input.value = '';
                    } else if (pinDigitInputs[index - 1]) {
                        pinDigitInputs[index - 1].value = '';
                        pinDigitInputs[index - 1].focus();
                    }
                    syncAdminPinEntry();
                } else if (event.key === 'ArrowLeft' && pinDigitInputs[index - 1]) {
                    event.preventDefault();
                    pinDigitInputs[index - 1].focus();
                } else if (event.key === 'ArrowRight' && pinDigitInputs[index + 1]) {
                    event.preventDefault();
                    pinDigitInputs[index + 1].focus();
                } else if (/^[0-9]$/.test(event.key) && input.value) {
                    input.value = '';
                }
            });
        });
    }

    // Toggle password / PIN visibility for all password fields in settings
    document.querySelectorAll('.password-toggle-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            const wrapper = btn.closest('.password-field-wrapper');
            if (!wrapper) return;
            const input = wrapper.querySelector('input');
            if (!input) return;

            const isPass = input.getAttribute('type') === 'password';
            input.setAttribute('type', isPass ? 'text' : 'password');

            const isPin = (input.id && input.id.includes('pin')) || (input.name && input.name.includes('pin'));
            const term = isPin ? 'PIN' : 'password';
            const label = isPass ? `Hide ${term}` : `Show ${term}`;
            btn.setAttribute('aria-label', label);
            btn.setAttribute('title', label);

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

            <?php if ($error): ?>
                const errorMsg = <?= json_encode($error) ?>;
                if (errorMsg.includes('Current Admin PIN verification failed')) {
                    const currentPinEl = document.getElementById('currentPinInput');
                    if (currentPinEl) {
                        const pinSection = document.getElementById('admin-pin-section');
                        if (pinSection) pinSection.scrollIntoView({ behavior: 'smooth' });
                        setTimeout(() => { currentPinEl.focus(); currentPinEl.select(); }, 200);
                    }
                } else if (errorMsg.includes('Admin PIN verification failed')) {
                    // Re-open Admin PIN dialog so user can enter the correct PIN immediately
                    if (overlay) {
                        overlay.classList.add('open');
                        overlay.setAttribute('aria-hidden', 'false');
                        if (pinInput) {
                            resetAdminPinEntry();
                            setTimeout(focusAdminPinEntry, 80);
                        }
                    }
                } else if (errorMsg.includes('Enter matching Admin PINs') || errorMsg.includes('Enter matching PINs') || errorMsg.includes('Admin Security PIN') || errorMsg.includes('new Admin PIN')) {
                    const pinSection = document.getElementById('admin-pin-section');
                    if (pinSection) pinSection.scrollIntoView({ behavior: 'smooth' });
                    const setPinEl = document.getElementById('setPinInput');
                    if (setPinEl) setTimeout(() => { setPinEl.focus(); setPinEl.select(); }, 200);
                }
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
        restoreBackupForm.addEventListener('submit', function (e) {
            const confirmed = window.confirm('CONFIRM DATABASE RESTORATION:\n\nAre you sure you want to restore the database?\n\nThis will replace all current accounting records, inventory transactions, and sales data with the contents of the selected backup archive.\n\nA safety pre-restore backup snapshot will be created automatically before proceeding.');
            if (!confirmed) {
                e.preventDefault();
                return false;
            }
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
<script src="js/settings-tabs.js?v=20261224_05" defer></script>
<script src="js/general-settings.js?v=<?= filemtime(__DIR__ . '/js/general-settings.js') ?>" defer></script>
</body>
</html>
