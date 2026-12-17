<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/profile_photos.php';
require_once __DIR__ . '/../app/backup.php';

$authUser = auth_require_login($pdo);
$currentUser = pi_current_user();
$isAdmin = strcasecmp((string)($authUser['role'] ?? ''), 'Admin') === 0;
$canManageSettings = $isAdmin
    && auth_user_can($pdo, 'Settings', 'view')
    && auth_user_can($pdo, 'User Accounts', 'view');

if (isset($_GET['download_backup_id'])) {
    if (!$isAdmin) {
        http_response_code(403);
        exit('Access denied. Administrator access is required.');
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
        if ($backup) {
            $filePath = backup_find_file((string)$backup['file_path'], (string)$backup['file_name']);
            if ($filePath && is_file($filePath)) {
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
    if (!$isAdmin) {
        http_response_code(403);
        exit('Access denied. Database Backup and Restore is accessible exclusively to the Administrator.');
    }
}
$profilePhotoError = '';
$profilePhotoNotice = (string)($_SESSION['profile_photo_notice'] ?? '');
unset($_SESSION['profile_photo_notice']);

$changePasswordError = '';
$changePasswordNotice = (string)($_SESSION['change_password_notice'] ?? '');
unset($_SESSION['change_password_notice']);

$csrf = pi_csrf_token();

function settings_h($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }

$action = (string)($_POST['action'] ?? '');
$isProfilePhotoAction = in_array($action, ['upload_profile_photo', 'remove_profile_photo'], true);
$isSelfAccountAction = $isProfilePhotoAction || ($action === 'change_personal_password');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $action === 'ajax_backup') {
    header('Content-Type: application/json; charset=UTF-8');
    $submittedCsrf = (string)($_POST['_csrf'] ?? '');
    if ($submittedCsrf === '' || !hash_equals(pi_csrf_token(), $submittedCsrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Security check failed. Please reload the page and try again.']);
        exit;
    }
    if (!$isAdmin || !auth_user_can($pdo, 'Settings', 'edit')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Administrator access is required to create a database backup.']);
        exit;
    }

    try {
        $result = backup_create_sql_dump($pdo, 'Manual', $authUser['name'] . ' [' . $authUser['role'] . ']', (int)$authUser['id']);
        if (!$result['success']) {
            throw new RuntimeException((string)($result['error'] ?? 'Unable to create the database backup.'));
        }
        $result['download_url'] = 'settings.php?download_backup_id=' . (int)$result['id'] . '&csrf=' . rawurlencode(pi_csrf_token());
        echo json_encode($result);
    } catch (Throwable $error) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $error->getMessage()]);
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $isSelfAccountAction) {
    pi_verify_csrf();
    $accountId = (int)$authUser['id'];

    if ($action === 'change_personal_password') {
        $curPass = (string)($_POST['current_password'] ?? '');
        $newPass = (string)($_POST['new_password'] ?? '');
        $cfmPass = (string)($_POST['confirm_password'] ?? '');

        try {
            if ($curPass === '' || $newPass === '' || $cfmPass === '') {
                throw new RuntimeException('All password fields are required.');
            }
            if (strlen($newPass) < 8) {
                throw new RuntimeException('New password must contain at least 8 characters.');
            }
            if ($newPass !== $cfmPass) {
                throw new RuntimeException('New password and confirmation password do not match.');
            }

            $uStmt = $pdo->prepare('SELECT id, username, password_hash FROM app_users WHERE id = ? LIMIT 1');
            $uStmt->execute([$accountId]);
            $userRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!$userRow) {
                throw new RuntimeException('Account not found. Please log in again.');
            }

            if (!password_verify($curPass, (string)$userRow['password_hash'])) {
                throw new RuntimeException('Current password is incorrect. Please try again.');
            }

            if (password_verify($newPass, (string)$userRow['password_hash'])) {
                throw new RuntimeException('New password cannot be the same as your current password.');
            }

            $newHash = password_hash($newPass, PASSWORD_DEFAULT);
            $updStmt = $pdo->prepare('UPDATE app_users SET password_hash = ?, must_change_password = 0, failed_login_attempts = 0, locked_until = NULL WHERE id = ?');
            $updStmt->execute([$newHash, $accountId]);

            // Keep current session valid with new hash token
            $_SESSION['auth_pwd_token'] = substr(hash('sha256', $newHash), 0, 16);
            $_SESSION['must_change_password'] = false;

            pi_audit($pdo, 'User Changed Personal Password', 'app_users', $accountId, [
                'username' => $userRow['username']
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');

            $_SESSION['change_password_notice'] = 'Your password has been changed successfully.';
            header('Location: settings.php#profile-password');
            exit;
        } catch (Throwable $error) {
            $changePasswordError = $error instanceof PDOException
                ? 'We could not update your password. Please try again.'
                : $error->getMessage();
        }
    } else {
        $oldPhoto = null;
        try {
            $photoQuery = $pdo->prepare('SELECT profile_photo_path FROM app_users WHERE id = ? LIMIT 1');
            $photoQuery->execute([$accountId]);
            $oldPhotoValue = $photoQuery->fetchColumn();
            if ($oldPhotoValue === false) {
                throw new RuntimeException('Your account could not be found. Please sign in again.');
            }
            $oldPhoto = is_string($oldPhotoValue) && $oldPhotoValue !== '' ? $oldPhotoValue : null;

            if ($action === 'upload_profile_photo') {
                $newPhoto = profile_photo_save_upload($_FILES['profile_photo'] ?? []);
                try {
                    $savePhoto = $pdo->prepare('UPDATE app_users SET profile_photo_path = ? WHERE id = ?');
                    $savePhoto->execute([$newPhoto, $accountId]);
                    if ($savePhoto->rowCount() !== 1) {
                        throw new RuntimeException('The profile photo could not be saved. Please try again.');
                    }
                } catch (Throwable $error) {
                    profile_photo_delete_file($newPhoto);
                    throw $error;
                }
                $_SESSION['user_profile_photo'] = $newPhoto;
                if ($oldPhoto !== $newPhoto) profile_photo_delete_file($oldPhoto);
                $_SESSION['profile_photo_notice'] = 'Your profile photo has been updated.';
            } else {
                $removePhoto = $pdo->prepare('UPDATE app_users SET profile_photo_path = NULL WHERE id = ?');
                $removePhoto->execute([$accountId]);
                $_SESSION['user_profile_photo'] = null;
                profile_photo_delete_file($oldPhoto);
                $_SESSION['profile_photo_notice'] = 'Your profile photo has been removed.';
            }

            header('Location: settings.php#profile-photo');
            exit;
        } catch (Throwable $error) {
            $profilePhotoError = $error instanceof PDOException
                ? 'We could not update your profile photo. Please try again.'
                : $error->getMessage();
        }
    }
}

if (
    ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && $action === 'reset_password'
    && !$isAdmin
) {
    http_response_code(403);
    exit('Administrator access is required to reset user passwords.');
}

if (!$canManageSettings) {
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>My Profile | Katunggan Accounting</title>
        <link rel="stylesheet" href="css/sidebar.css">
        <link rel="stylesheet" href="css/collections.css">
        <link rel="stylesheet" href="css/profile.css?v=20261110_04">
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
                                My Profile
                            </a>
                        </nav>
                    </aside>
                    <div class="settings-content-area">
                        <section class="settings-page-section" id="section-profile">
                            <?php require __DIR__ . '/../app/profile_photo_section.php'; ?>
                        </section>
                    </div>
                </div>
            </div>
        </main>
    </div>
    <script src="js/settings-tabs.js?v=20261110_04" defer></script>
    </body>
    </html>
    <?php
    exit;
}

$modules = ['Dashboard','Collections & Revenue','Daily Sales / Shift Summary','Purchase & Payables','Inventory','Expenses','General Ledger','Chart of Accounts','Financial Reports','Audit Log','Reports','Payroll','User Accounts','Settings'];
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
    'Inventory' => ['stock_in' => 'Record stock in', 'stock_out' => 'Record stock out', 'adjust_stock' => 'Adjust stock'],
    'Purchase & Payables' => ['receive_delivery' => 'Receive delivery', 'approve_excess_delivery' => 'Approve excess delivery', 'record_payment' => 'Record supplier payment'],
    'Expenses' => ['void' => 'Void expense'],
    'General Ledger' => ['post' => 'Post journal', 'reverse' => 'Reverse journal', 'manage_mappings' => 'Manage mappings'],
    'Chart of Accounts' => ['manage_accounts' => 'Manage accounts'],
    'Audit Log' => ['view_audit_log' => 'View audit log'],
];
$messages = [];
$error = '';
try {
    $schemaReady = (bool)$pdo->query("SHOW TABLES LIKE 'app_security_settings'")->fetchColumn()
        && (bool)$pdo->query("SHOW TABLES LIKE 'app_users'")->fetchColumn()
        && (bool)$pdo->query("SHOW TABLES LIKE 'app_roles'")->fetchColumn()
        && (bool)$pdo->query("SHOW TABLES LIKE 'app_role_permissions'")->fetchColumn();
} catch (Throwable $e) { $schemaReady = false; }

if (!$schemaReady) {
    http_response_code(503);
    ?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Settings setup required</title><link rel="stylesheet" href="css/sidebar.css"><link rel="stylesheet" href="css/collections.css"><link rel="stylesheet" href="css/profile.css"></head><body><div class="page-layout"><?php require __DIR__.'/../app/sidebar.php'; ?><main class="main-content"><?php require __DIR__.'/../app/header.php'; ?><div class="settings-wrap"><header class="page-header"><div><h1 class="page-title">Settings &amp; User Accounts</h1><p class="page-description">The Settings database tables have not been installed yet.</p></div></header><div class="notice notice-error" role="alert">Verify <code>katunggan_accounting_production</code> is initialized, then reload this page.</div><?php require __DIR__.'/../app/profile_photo_section.php'; ?></div></main></div></body></html><?php exit;
}

$pinRow = $pdo->query("SELECT setting_value FROM app_security_settings WHERE setting_key='admin_pin_hash'")->fetchColumn();
$pinExists = is_string($pinRow) && $pinRow !== '';
$verifyPin = static function () use ($pinExists, $pinRow): void {
    if (!$pinExists) {
        throw new RuntimeException('Admin Security PIN has not been set yet. Please set an Admin PIN in the section below first.');
    }
    $enteredPin = (string)($_POST['admin_pin'] ?? '');
    if ($enteredPin === '' || !password_verify($enteredPin, (string)$pinRow)) {
        throw new RuntimeException('Admin PIN verification failed. Incorrect PIN entered.');
    }
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$isProfilePhotoAction) {
    pi_verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $requiredPermission = [
        'set_pin' => ['Settings', 'edit'],
        'recover_admin_pin' => ['Settings', 'edit'],
        'save_permissions' => ['User Accounts', 'manage_permissions'],
        'rename_role' => ['User Accounts', 'manage_permissions'],
        'save_user' => ['User Accounts', 'manage_users'],
        'toggle_status' => ['User Accounts', 'manage_users'],
        'reset_password' => ['User Accounts', 'manage_users'],
        'unlock_user' => ['User Accounts', 'manage_users'],
        'delete_user' => ['User Accounts', 'manage_users'],
        'create_backup' => ['Settings', 'edit'],
        'update_backup_settings' => ['Settings', 'edit'],
        'restore_backup' => ['Settings', 'edit'],
    ][$action] ?? null;

    if ($requiredPermission === null) {
        http_response_code(400);
        exit('Unsupported settings action.');
    }
    if (in_array($action, ['create_backup', 'update_backup_settings', 'restore_backup'], true)) {
        if (!$isAdmin) {
            http_response_code(403);
            exit('Access denied. Database Backup and Restore is accessible exclusively to the Administrator.');
        }
    }
    if ($action === 'recover_admin_pin' && !$isAdmin) {
        http_response_code(403);
        exit('Access denied. Administrator access is required to reset the Admin Security PIN.');
    }
    auth_require_permission($pdo, $requiredPermission[0], $requiredPermission[1]);

    try {
        if ($action === 'recover_admin_pin') {
            $accountPassword = (string)($_POST['account_password'] ?? '');
            $newPin = (string)($_POST['new_pin'] ?? '');
            $confirmedPin = (string)($_POST['confirm_pin'] ?? '');

            if (!$pinExists) {
                throw new RuntimeException('No Admin Security PIN is currently set. Use the Set Admin PIN form instead.');
            }
            if ($accountPassword === '') {
                throw new RuntimeException('Enter your administrator account password to verify your identity.');
            }
            if (!preg_match('/^[0-9]{6,12}$/', $newPin) || $newPin !== $confirmedPin) {
                throw new RuntimeException('The new Admin PIN and confirmation must match and contain 6 to 12 digits.');
            }

            $userStmt = $pdo->prepare('SELECT password_hash, status, failed_login_attempts, locked_until FROM app_users WHERE id = ? LIMIT 1');
            $userStmt->execute([(int)$authUser['id']]);
            $userRow = $userStmt->fetch(PDO::FETCH_ASSOC);
            if (!$userRow || $userRow['status'] !== 'Active') {
                throw new RuntimeException('Administrator account verification failed. Please sign in again.');
            }
            if (auth_is_user_locked_out($userRow['locked_until'] ?? null)) {
                $remainingMinutes = auth_lockout_remaining_minutes($userRow['locked_until'] ?? null);
                throw new RuntimeException("Administrator account is temporarily locked. Try again in {$remainingMinutes} minute" . ($remainingMinutes === 1 ? '' : 's') . '.');
            }
            if (!empty($userRow['locked_until'])) {
                $pdo->prepare('UPDATE app_users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
                    ->execute([(int)$authUser['id']]);
                $userRow['failed_login_attempts'] = 0;
            }

            if (!password_verify($accountPassword, (string)$userRow['password_hash'])) {
                $failedAttempts = (int)($userRow['failed_login_attempts'] ?? 0) + 1;
                if ($failedAttempts >= 3) {
                    $pdo->prepare('UPDATE app_users SET failed_login_attempts = ?, locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE id = ?')
                        ->execute([$failedAttempts, (int)$authUser['id']]);
                    usleep(250000);
                    throw new RuntimeException('Administrator account is temporarily locked for 15 minutes after repeated incorrect password attempts.');
                }

                $pdo->prepare('UPDATE app_users SET failed_login_attempts = ? WHERE id = ?')
                    ->execute([$failedAttempts, (int)$authUser['id']]);
                usleep(250000);
                throw new RuntimeException('Administrator account password verification failed. Please try again.');
            }

            if ($pinExists && password_verify($newPin, (string)$pinRow)) {
                throw new RuntimeException('The new Admin PIN must be different from the current PIN.');
            }

            $newPinHash = password_hash($newPin, PASSWORD_DEFAULT);
            $pdo->prepare("INSERT INTO app_security_settings (setting_key, setting_value) VALUES ('admin_pin_hash', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                ->execute([$newPinHash]);
            $pdo->prepare('UPDATE app_users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?')
                ->execute([(int)$authUser['id']]);

            pi_audit($pdo, 'Admin Security PIN Reset', 'app_security_settings', null, [
                'method' => 'administrator_password_reauthentication',
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');

            $messages[] = 'Admin Security PIN reset successfully.';
            $pinRow = $newPinHash;
            $pinExists = true;
        } elseif ($action === 'set_pin') {
            if ($pinExists) {
                $currentPin = (string)($_POST['current_pin'] ?? $_POST['admin_pin'] ?? '');
                if ($currentPin === '' || !password_verify($currentPin, (string)$pinRow)) {
                    throw new RuntimeException('Current Admin PIN verification failed. Incorrect PIN entered.');
                }
            }
            $pin = (string)($_POST['pin'] ?? '');
            if (!preg_match('/^[0-9]{6,12}$/', $pin) || $pin !== (string)($_POST['pin_confirm'] ?? '')) {
                throw new RuntimeException('Enter matching PINs containing 6 to 12 numeric digits.');
            }
            if ($pinExists && password_verify($pin, (string)$pinRow)) {
                throw new RuntimeException('The new Admin PIN cannot be the same as your current Admin PIN.');
            }
            $stmt = $pdo->prepare("INSERT INTO app_security_settings (setting_key,setting_value) VALUES ('admin_pin_hash',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
            $stmt->execute([password_hash($pin, PASSWORD_DEFAULT)]);
            $messages[] = $pinExists ? 'Admin Security PIN updated successfully.' : 'Admin Security PIN saved successfully.';
            $pinRow = password_hash($pin, PASSWORD_DEFAULT);
            $pinExists = true;
        } elseif ($action === 'save_permissions') {
            $verifyPin();
            $roleId = (int)($_POST['role_id'] ?? 0);
            $roleQ = $pdo->prepare('SELECT name FROM app_roles WHERE id=?'); $roleQ->execute([$roleId]); $roleName = $roleQ->fetchColumn();
            if (!$roleName) throw new RuntimeException('Choose a valid role.');
            if ($roleName === 'Admin') throw new RuntimeException('Admin permissions are fixed to preserve full administrator access.');
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM app_role_permissions WHERE role_id=?')->execute([$roleId]);
            $insert = $pdo->prepare('INSERT INTO app_role_permissions (role_id,module_name,permission_name) VALUES (?,?,?)');
            foreach ((array)($_POST['access'] ?? []) as $module => $level) {
                if (!in_array($module, $modules, true) || !is_string($level) || !isset($accessLevels[$level])) continue;
                if ($module === 'User Accounts') continue;
                foreach ($accessLevels[$level] as $permission) $insert->execute([$roleId,$module,$permission]);
            }
            foreach ((array)($_POST['extra_permissions'] ?? []) as $module => $submitted) {
                if (!isset($additionalPermissionChoices[$module]) || !is_array($submitted)) continue;
                foreach (array_keys($additionalPermissionChoices[$module]) as $permission) {
                    if (in_array($permission, $submitted, true)) $insert->execute([$roleId, $module, $permission]);
                }
            }
            $pdo->commit();
            $messages[] = 'Role permissions updated.';
        } elseif ($action === 'rename_role') {
            $verifyPin();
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
            if (in_array($oldRoleName, ['Admin', 'Manager', 'Staff', 'Accounting'], true)) {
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
            // Require Admin PIN for modifying or creating ANY account
            $verifyPin();

            $id = (int)($_POST['id'] ?? 0);
            $name = trim((string)($_POST['full_name'] ?? ''));
            $username = trim((string)($_POST['username'] ?? ''));
            $roleId = (int)($_POST['role_id'] ?? 0);
            $status = (($_POST['status'] ?? 'Active') === 'Inactive') ? 'Inactive' : 'Active';

            if ($name === '' || !preg_match('/^[A-Za-z0-9_.-]{3,80}$/', $username)) {
                throw new RuntimeException('Enter a full name and valid username (3–80 letters, digits, dots, dashes, or underscores).');
            }
            $roleQ = $pdo->prepare('SELECT name FROM app_roles WHERE id=?'); $roleQ->execute([$roleId]); $roleName = $roleQ->fetchColumn();
            if (!$roleName) throw new RuntimeException('Choose a valid role.');

            $existing = null;
            if ($id) {
                $q = $pdo->prepare('SELECT u.id,u.role_id,u.status,r.name FROM app_users u JOIN app_roles r ON r.id=u.role_id WHERE u.id=?');
                $q->execute([$id]);
                $existing = $q->fetch(PDO::FETCH_ASSOC);
                if (!$existing) throw new RuntimeException('User account not found.');
            }

            if ($existing && $existing['name'] === 'Admin' && ($roleName !== 'Admin' || $status !== 'Active')) {
                throw new RuntimeException('An Admin account cannot be demoted or deactivated.');
            }

            if ($existing) {
                try {
                    $pdo->prepare('UPDATE app_users SET full_name=?,username=?,role_id=?,status=?,failed_login_attempts=0,locked_until=NULL WHERE id=?')->execute([$name,$username,$roleId,$status,$id]);
                } catch (Throwable) {
                    $pdo->prepare('UPDATE app_users SET full_name=?,username=?,role_id=?,status=? WHERE id=?')->execute([$name,$username,$roleId,$status,$id]);
                }
                if ($id === (int)$authUser['id']) $_SESSION['user_name'] = $name;
                $messages[] = "User account '{$username}' updated successfully.";
            } else {
                $password = (string)($_POST['password'] ?? '');
                $passwordConfirm = (string)($_POST['password_confirm'] ?? '');
                if (strlen($password) < 8) {
                    throw new RuntimeException('New account temporary password must contain at least 8 characters.');
                }
                if ($password !== $passwordConfirm) {
                    throw new RuntimeException('Temporary password and confirm password do not match.');
                }
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $pdo->prepare('INSERT INTO app_users(full_name,username,password_hash,role_id,status,must_change_password,failed_login_attempts) VALUES(?,?,?,?,?,1,0)')->execute([$name,$username,$newHash,$roleId,$status]);
                $newUserId = (int)$pdo->lastInsertId();

                pi_audit($pdo, "User Created: {$username}", 'app_users', $newUserId, [
                    'username' => $username,
                    'full_name' => $name,
                    'role' => $roleName,
                    'must_change_password' => 1
                ], $authUser['name'] . ' [' . $authUser['role'] . ']');

                $messages[] = "New user account '{$username}' created successfully. The user will be required to change their temporary password upon first login.";
            }
        } elseif ($action === 'toggle_status') {
            // Require Admin PIN to deactivate or activate any account
            $verifyPin();

            $id = (int)($_POST['id'] ?? 0);
            $q = $pdo->prepare('SELECT u.id, u.username, u.status, r.name AS role_name FROM app_users u JOIN app_roles r ON r.id=u.role_id WHERE u.id=?');
            $q->execute([$id]);
            $target = $q->fetch(PDO::FETCH_ASSOC);
            if (!$target) throw new RuntimeException('User account not found.');

            if ($target['role_name'] === 'Admin' && $target['status'] === 'Active') {
                throw new RuntimeException('An Admin account cannot be deactivated.');
            }

            $newStatus = ($target['status'] === 'Active') ? 'Inactive' : 'Active';
            try {
                $pdo->prepare("UPDATE app_users SET status=?, failed_login_attempts=0, locked_until=NULL WHERE id=?")->execute([$newStatus, $id]);
            } catch (Throwable) {
                $pdo->prepare("UPDATE app_users SET status=? WHERE id=?")->execute([$newStatus, $id]);
            }
            $messages[] = "User '{$target['username']}' status changed to {$newStatus}.";
        } elseif ($action === 'reset_password') {
            $verifyPin();
            $id = (int)($_POST['id'] ?? 0);
            $password = (string)($_POST['temporary_password'] ?? '');
            $passwordConfirm = (string)($_POST['temporary_password_confirm'] ?? '');
            if (strlen($password) < 8) {
                throw new RuntimeException('Temporary password must contain at least 8 characters.');
            }
            if ($password !== $passwordConfirm) {
                throw new RuntimeException('Temporary password and confirmation do not match.');
            }

            $targetQ = $pdo->prepare('SELECT u.id, u.username, r.name AS role_name FROM app_users u JOIN app_roles r ON r.id=u.role_id WHERE u.id=?');
            $targetQ->execute([$id]);
            $targetUser = $targetQ->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser) {
                throw new RuntimeException('User account not found.');
            }

            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare('UPDATE app_users SET password_hash=?, must_change_password=1, failed_login_attempts=0, locked_until=NULL WHERE id=?')->execute([$newHash, $id]);

            // If Admin resets own password from here, update session token and flag
            if ($id === (int)$authUser['id']) {
                $_SESSION['auth_pwd_token'] = substr(hash('sha256', $newHash), 0, 16);
                $_SESSION['must_change_password'] = true;
            }

            pi_audit($pdo, "Password Reset by Admin for {$targetUser['username']}", 'app_users', $id, [
                'target_username' => $targetUser['username'],
                'target_role' => $targetUser['role_name'],
                'reset_by' => $authUser['username'],
                'password_set_by_admin' => true,
                'must_change_password' => true,
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');

            $messages[] = "Temporary password for '{$targetUser['username']}' has been set. The user must change it upon next login.";
        } elseif ($action === 'unlock_user') {
            $verifyPin();
            $id = (int)($_POST['id'] ?? 0);
            $targetQ = $pdo->prepare('SELECT u.id, u.username, r.name AS role_name FROM app_users u JOIN app_roles r ON r.id=u.role_id WHERE u.id=?');
            $targetQ->execute([$id]);
            $targetUser = $targetQ->fetch(PDO::FETCH_ASSOC);
            if (!$targetUser) {
                throw new RuntimeException('User account not found.');
            }

            $pdo->prepare('UPDATE app_users SET failed_login_attempts=0, locked_until=NULL WHERE id=?')->execute([$id]);

            pi_audit($pdo, "User Account Unlocked by Admin: {$targetUser['username']}", 'app_users', $id, [
                'target_username' => $targetUser['username'],
                'target_role' => $targetUser['role_name'],
                'unlocked_by' => $authUser['username']
            ], $authUser['name'] . ' [' . $authUser['role'] . ']');

            $messages[] = "User account '{$targetUser['username']}' has been unlocked successfully. Failed login attempts reset to 0.";
        } elseif ($action === 'delete_user') {
            $verifyPin();
            $id = (int)($_POST['id'] ?? 0);
            $q = $pdo->prepare('SELECT r.name FROM app_users u JOIN app_roles r ON r.id=u.role_id WHERE u.id=?');
            $q->execute([$id]);
            if ($q->fetchColumn() === 'Admin') throw new RuntimeException('Admin accounts cannot be deleted.');
            $pdo->prepare('DELETE FROM app_users WHERE id=?')->execute([$id]);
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
                $msg .= " (Note: " . $result['secondary_warning'] . ")";
            }
            $messages[] = $msg;
        } elseif ($action === 'update_backup_settings') {
            $verifyPin();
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
        } elseif ($action === 'restore_backup') {
            $adminPassword = (string)($_POST['admin_password'] ?? '');
            if ($adminPassword === '') {
                throw new RuntimeException('Admin password is required to authorize live database restoration.');
            }
            if (empty($_POST['confirm_restore'])) {
                throw new RuntimeException('You must check the confirmation checkbox acknowledging that restoration replaces existing database records.');
            }

            $sourceType = (string)($_POST['restore_source'] ?? 'existing');
            $restoreFilePath = '';
            $tempFileToDelete = null;

            if ($sourceType === 'upload') {
                if (!isset($_FILES['restore_file']) || empty($_FILES['restore_file']['tmp_name'])) {
                    throw new RuntimeException('Please choose an SQL backup file to upload.');
                }
                $file = $_FILES['restore_file'];
                if ($file['error'] !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('File upload failed with error code ' . (int)$file['error']);
                }
                $origName = (string)$file['name'];
                if (strtolower(pathinfo($origName, PATHINFO_EXTENSION)) !== 'sql') {
                    throw new RuntimeException('Invalid file type. Only .sql database backup files are accepted.');
                }
                $tempTarget = backup_get_storage_dir() . DIRECTORY_SEPARATOR . 'temp_restore_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.sql';
                if (!move_uploaded_file($file['tmp_name'], $tempTarget)) {
                    throw new RuntimeException('Failed to process uploaded file.');
                }
                $restoreFilePath = $tempTarget;
                $tempFileToDelete = $tempTarget;
            } else {
                $backupId = filter_var($_POST['existing_backup_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$backupId) {
                    throw new RuntimeException('Please select an existing backup archive to restore.');
                }
                $stmt = $pdo->prepare("SELECT * FROM database_backups WHERE id = ? AND status = 'Successful' LIMIT 1");
                $stmt->execute([$backupId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    throw new RuntimeException('The selected backup archive record could not be found.');
                }
                $foundFile = backup_find_file((string)$row['file_path'], (string)$row['file_name']);
                if (!$foundFile || !is_file($foundFile)) {
                    throw new RuntimeException('The selected backup archive file could not be found on the server.');
                }
                $restoreFilePath = $foundFile;
            }

            try {
                $restoreResult = backup_restore_sql($pdo, $restoreFilePath, $adminPassword, $authUser);
                $messages[] = $restoreResult['message'];
            } finally {
                if ($tempFileToDelete && is_file($tempFileToDelete)) {
                    @unlink($tempFileToDelete);
                }
            }
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e instanceof PDOException && (string)$e->getCode() === '23000' ? 'That username is already in use.' : $e->getMessage();
    }
    $pinRow = $pdo->query("SELECT setting_value FROM app_security_settings WHERE setting_key='admin_pin_hash'")->fetchColumn();
    $pinExists = is_string($pinRow) && $pinRow !== '';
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
$users = $pdo->query('SELECT u.*, r.name AS role_name FROM app_users u JOIN app_roles r ON r.id=u.role_id ORDER BY u.id DESC')->fetchAll(PDO::FETCH_ASSOC);
$backupSettings = $isAdmin ? backup_get_settings($pdo) : [];
$backupHistory = $isAdmin ? $pdo->query("SELECT * FROM database_backups ORDER BY created_at DESC, id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) : [];
$lastSuccessfulBackup = $isAdmin ? $pdo->query("SELECT * FROM database_backups WHERE status = 'Successful' ORDER BY created_at DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) : null;
$lastAutoBackup = $isAdmin ? $pdo->query("SELECT * FROM database_backups WHERE backup_type = 'Automatic' ORDER BY created_at DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) : null;
$availableSuccessfulBackups = $isAdmin ? $pdo->query("SELECT id, file_name, file_size, created_at FROM database_backups WHERE status = 'Successful' ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC) : [];

function settings_access_level(array $saved, string $module): string {
    $values = array_values(array_intersect(array_keys($saved[$module] ?? []), ['view','add','edit','delete','export']));
    sort($values);
    $map = [
        '[]'=>'none', '["view"]'=>'view', '["add","view"]'=>'add',
        '["add","edit","view"]'=>'edit', '["export","view"]'=>'export',
        '["add","delete","edit","export","view"]'=>'full'
    ];
    $key = json_encode($values);
    return $map[$key] ?? 'none';
}

$activeTab = 'profile';
if (isset($_GET['tab']) && in_array($_GET['tab'], ['profile', 'security', 'users', 'roles', 'backups'], true)) {
    $activeTab = $_GET['tab'];
} elseif (isset($_GET['role'])) {
    $activeTab = 'roles';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postTab = (string)($_POST['tab'] ?? '');
    if (in_array($postTab, ['profile', 'security', 'users', 'roles', 'backups'], true)) {
        $activeTab = $postTab;
    } elseif ($action === 'set_pin') {
        $activeTab = 'security';
    } elseif (in_array($action, ['save_user', 'toggle_status', 'reset_password', 'delete_user'], true)) {
        $activeTab = 'users';
    } elseif ($action === 'save_permissions') {
        $activeTab = 'roles';
    } elseif ($action === 'rename_role') {
        $activeTab = 'roles';
    } elseif (in_array($action, ['create_backup', 'update_backup_settings', 'restore_backup'], true)) {
        $activeTab = 'backups';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Settings &amp; User Accounts | Katunggan Accounting</title>
    <link rel="stylesheet" href="css/sidebar.css">
    <link rel="stylesheet" href="css/collections.css">
    <link rel="stylesheet" href="css/profile.css?v=20261110_04">
    <style>
        .settings-section { background: #fff; border: 1px solid #eaedf3; border-radius: 14px; padding: 24px 28px; margin: 0 0 20px; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.03); }
        .settings-section h2, .settings-tab-title { margin: 0 0 6px; color: #1e293b; font-size: 21px; font-weight: 700; font-family: 'Poppins', 'Segoe UI', sans-serif; letter-spacing: -0.01em; }
        .settings-form { display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
        .settings-form label { display: flex; flex-direction: column; gap: 6px; color: #64748b; font-size: 13px; font-weight: 500; }
        .settings-form input, .settings-form select { min-height: 38px; padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 8px; font: inherit; color: inherit; }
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
        .pin-dialog h2 { margin: 0 0 6px; color: #1e293b; font-size: 18px; font-weight: 700; font-family: 'Poppins', 'Segoe UI', sans-serif; }
        .pin-dialog p { color: #64748b; margin: 0 0 16px; font-size: 13px; line-height: 1.5; }
        .pin-dialog input { width: 100%; box-sizing: border-box; min-height: 42px; font-size: 18px; letter-spacing: 0.25em; text-align: center; font-weight: bold; padding: 8px; border: 1.5px solid #e2e8f0; border-radius: 8px; }
        .pin-dialog-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 20px; }
        .settings-extra-permissions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 9px; padding: 9px 10px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; }
        .settings-extra-permissions > span { width: 100%; color: #64748b; font-size: 11px; font-weight: 600; }
        .settings-extra-permissions label { display: inline-flex; align-items: center; gap: 5px; color: #334155; font-size: 11px; font-weight: 400; cursor: pointer; }
        .settings-extra-permissions input { width: 14px; height: 14px; margin: 0; }
    </style>
</head>
<body class="settings-page">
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
                        <a href="#section-profile" class="settings-nav-link active" data-nav-target="section-profile">
                            My Profile
                        </a>
                        <a href="#section-security" class="settings-nav-link" data-nav-target="section-security">
                            Security &amp; PIN
                        </a>
                        <?php if ($canManageSettings): ?>
                            <a href="#section-users" class="settings-nav-link" data-nav-target="section-users">
                                User Accounts
                            </a>
                            <a href="#section-roles" class="settings-nav-link" data-nav-target="section-roles">
                                Roles &amp; Permissions
                            </a>
                        <?php endif; ?>
                        <?php if ($isAdmin): ?>
                            <a href="#section-backups" class="settings-nav-link" data-nav-target="section-backups">
                                Database Backup
                            </a>
                        <?php endif; ?>
                    </nav>
                </aside>

                <!-- Right Content Area -->
                <div class="settings-content-area">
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
                                    <?= (stripos($error, 'PIN') !== false) ? 'Admin Security PIN Invalid' : 'Action Notice' ?>
                                </h2>
                                <p id="settingsErrorMessage" style="color: #475569; font-size: 14px; margin-bottom: 22px; line-height: 1.5;">
                                    <?= settings_h($error) ?>
                                </p>
                                <div class="pin-dialog-actions" style="justify-content: center;">
                                    <button type="button" class="btn btn-primary" id="settingsErrorCloseBtn" style="min-width: 150px;">
                                        <?= (stripos($error, 'Current Admin PIN') !== false) ? 'Try Again' : ((stripos($error, 'PIN') !== false) ? 'Change Admin PIN' : 'OK, Got It') ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Section 1: My Profile -->
                    <section class="settings-page-section" id="section-profile">
                        <?php require __DIR__ . '/../app/profile_photo_section.php'; ?>
                    </section>

                    <!-- Section 2: Security (Admin Security PIN) -->
                    <section class="settings-page-section" id="section-security">
                        <h2 class="settings-tab-title">Security &amp; PIN</h2>

                        <!-- Card 1: Admin Security PIN -->
                        <div class="settings-section" id="admin-pin-section">
                            <h3 class="profile-card-title" style="margin-bottom: 6px;">Admin Security PIN</h3>
                            <p class="settings-small">
                                A secure 6 to 12-digit PIN is strictly required before any user accounts can be added, edited, deactivated, or deleted.
                            </p>

                            <?php if (!$pinExists): ?>
                                <div class="settings-notice settings-error" style="margin-bottom: 14px;">
                                    <strong>Action Required:</strong> No Admin Security PIN is currently set. Please create your Admin PIN below to enable user management operations.
                                </div>
                            <?php else: ?>
                                <div class="settings-notice" style="margin-bottom: 14px;">
                                    ✓ Admin Security PIN is active and protecting account modifications.
                                </div>
                            <?php endif; ?>

                            <form method="post" class="settings-form" id="setPinForm" data-require-pin="<?= $pinExists ? '1' : '0' ?>">
                                <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                <input type="hidden" name="action" value="set_pin">

                                <?php if ($pinExists): ?>
                                    <label style="min-width: 200px; flex: 1 1 200px;">
                                        Current Admin PIN <span style="color: var(--danger);">*</span>
                                        <div class="password-field-wrapper">
                                            <input name="current_pin" id="currentPinInput" type="password" inputmode="numeric" minlength="6" maxlength="12" pattern="[0-9]{6,12}" required autocomplete="current-password" placeholder="Enter current PIN">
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
                                <?php endif; ?>

                                <label style="min-width: 200px; flex: 1 1 200px;">
                                    <?= $pinExists ? 'New Admin PIN (6–12 digits)' : 'Set Admin PIN (6–12 digits)' ?> <span style="color: var(--danger);">*</span>
                                    <div class="password-field-wrapper">
                                        <input name="pin" id="setPinInput" type="password" inputmode="numeric" minlength="6" maxlength="12" pattern="[0-9]{6,12}" required autocomplete="new-password" placeholder="e.g. 123456">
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
                                        <input name="pin_confirm" id="setPinConfirmInput" type="password" inputmode="numeric" minlength="6" maxlength="12" pattern="[0-9]{6,12}" required autocomplete="new-password" placeholder="Confirm PIN">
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

                            <?php if ($pinExists && $isAdmin && auth_user_can($pdo, 'Settings', 'edit')): ?>
                                <button type="button" class="btn btn-secondary" id="openPinRecoveryBtn" style="margin-top: 12px;">
                                    Forgot PIN?
                                </button>
                                <div class="modal" id="pinRecoveryModal" role="dialog" aria-modal="true" aria-labelledby="pinRecoveryTitle" aria-hidden="true">
                                    <div class="modal-dialog" style="max-width: 520px;">
                                        <form method="post" id="pinRecoveryForm">
                                            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                                            <input type="hidden" name="action" value="recover_admin_pin">

                                            <div class="modal-header">
                                                <div>
                                                    <h2 id="pinRecoveryTitle">Reset Admin Security PIN</h2>
                                                    <p>Verify your administrator account password to set a new PIN.</p>
                                                </div>
                                                <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
                                            </div>

                                            <div class="modal-body">
                                                <label>
                                                    Administrator Account Password
                                                    <div class="password-field-wrapper">
                                                        <input type="password" name="account_password" required autocomplete="current-password" placeholder="Enter your account password">
                                                        <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password">
                                                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                                                        </button>
                                                    </div>
                                                </label>
                                                <label>
                                                    New Admin PIN (6–12 digits)
                                                    <div class="password-field-wrapper">
                                                        <input type="password" name="new_pin" inputmode="numeric" minlength="6" maxlength="12" pattern="[0-9]{6,12}" required autocomplete="new-password" placeholder="Enter new PIN">
                                                        <button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN">
                                                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                                                        </button>
                                                    </div>
                                                </label>
                                                <label>
                                                    Confirm New Admin PIN
                                                    <div class="password-field-wrapper">
                                                        <input type="password" name="confirm_pin" inputmode="numeric" minlength="6" maxlength="12" pattern="[0-9]{6,12}" required autocomplete="new-password" placeholder="Confirm new PIN">
                                                        <button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN">
                                                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                                                        </button>
                                                    </div>
                                                </label>
                                            </div>

                                            <div class="modal-footer">
                                                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                                                <button type="submit" class="btn btn-primary">Reset Admin PIN</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </section>

                    <!-- Section 3: User Accounts -->
                    <section class="settings-page-section" id="section-users">
                        <div class="settings-tab-header-row">
                            <div>
                                <h2 class="settings-tab-title">User Accounts</h2>
                                <p class="settings-small" style="margin: 0;">Authorized administrator, manager, and staff accounts with system access.</p>
                            </div>
                            <button type="button" class="btn btn-primary" id="openAddUserBtn">+ Add User Account</button>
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
                                <th style="text-align: right;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($users as $u):
                            $roleClass = 'role-' . strtolower((string)$u['role_name']);
                            $isTargetAdmin = ($u['role_name'] === 'Admin');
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
                                    <div class="user-action-dropdown">
                                        <button type="button" class="btn btn-secondary btn-sm user-action-trigger" aria-haspopup="true" aria-expanded="false">
                                            <span>Options</span>
                                            <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <polyline points="6 9 12 15 18 9"></polyline>
                                            </svg>
                                        </button>
                                        <div class="user-action-menu" hidden>
                                            <?php if ($isLocked): ?>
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

                                            <!-- Reset Password button -->
                                            <button type="button" class="user-action-item js-reset-pass"
                                                    data-id="<?= (int)$u['id'] ?>"
                                                    data-username="<?= settings_h($u['username']) ?>">
                                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                                                <span>Reset Password</span>
                                            </button>

                                            <div class="user-action-divider"></div>

                                            <!-- Deactivate / Activate button with PIN protection -->
                                            <form method="post" class="js-pin-protected-form" data-action-desc="<?= $u['status'] === 'Active' ? 'deactivating account for ' . settings_h($u['username']) : 'activating account for ' . settings_h($u['username']) ?>" style="margin: 0;">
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

                                            <!-- Delete User button (non-admin accounts only) -->
                                            <?php if (!$isTargetAdmin): ?>
                                                <form method="post" class="js-pin-protected-form" data-action-desc="deleting user account '<?= settings_h($u['username']) ?>'" style="margin: 0;">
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
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- Section 4: Roles & Permissions Matrix -->
        <section class="settings-page-section" id="section-roles">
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
            <?php if ($selectedRoleName !== '' && !in_array($selectedRoleName, ['Admin', 'Manager', 'Staff', 'Accounting'], true)): ?>
                <form method="post" class="js-pin-protected-form settings-inline" data-action-desc="renaming role <?= settings_h($selectedRoleName) ?>" style="margin: 0 0 14px;">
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
                        <strong>Administrator Role:</strong> Has comprehensive, unrestricted access across all modules, approvals, financial disbursements, and configurations.
                    </div>
                <?php else: ?>
                    <form method="post" class="js-pin-protected-form" data-action-desc="updating permissions for role <?= settings_h($selectedRoleName) ?>">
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
                                            <?php if ($module === 'User Accounts'): ?>
                                                <span class="settings-small">No Access. User account administration is strictly reserved for Admin.</span>
                                            <?php else: ?>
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
                                                                <input type="checkbox" name="extra_permissions[<?= settings_h($module) ?>][]" value="<?= settings_h($permission) ?>" <?= isset($savedPermissions[$module][$permission]) ? 'checked' : '' ?>>
                                                                <?= settings_h($label) ?>
                                                            </label>
                                                        <?php endforeach; ?>
                                                    </div>
                                                <?php endif; ?>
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

        <?php if ($isAdmin): ?>
        <!-- Section 5: Database Backup & Automatic Backup Section -->
        <section class="settings-page-section" id="section-backups">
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
                                <?= date('h:i:s A', strtotime($lastSuccessfulBackup['created_at'])) ?> (Asia/Manila)
                            </div>
                        <?php else: ?>
                            <div style="padding: 10px 0; color: var(--muted); font-size: 13px;">
                                No backups recorded yet.
                            </div>
                        <?php endif; ?>
                    </div>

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
                            <div><strong>Schedule:</strong> Every day at <?= date('h:i A', strtotime($backupSettings['schedule_time'] ?? '22:00')) ?> (Asia/Manila)</div>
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
                            <button type="button" class="btn btn-secondary btn-sm" id="openRestoreBackupBtn" style="flex: 1; justify-content: center; color: #dc2626; border-color: #fca5a5; min-height: 34px;">
                                Restore Database
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Backup History Table (Simplified Presentation) -->
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                    <h3 style="margin: 0; font-size: 15px; font-weight: 600; color: var(--primary);">Backup History</h3>
                    <span style="font-size: 12px; color: var(--muted);">Showing latest <?= count($backupHistory) ?> archives</span>
                </div>

                <div class="settings-table-wrap backup-table-wrap">
                    <table class="settings-table backup-history-table">
                        <thead>
                            <tr>
                                <th class="col-date">Date &amp; Time</th>
                                <th class="col-type">Backup Type</th>
                                <th class="col-size">File Size</th>
                                <th class="col-status">Status</th>
                                <th class="col-actions" style="text-align: right;">Actions</th>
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
                                $typeClass = match($b['backup_type']) {
                                    'Automatic' => 'role-accounting',
                                    'Pre-Restore' => 'role-admin',
                                    default => 'role-staff',
                                };
                                $diskPath = backup_find_file((string)$b['file_path'], (string)$b['file_name']);
                            ?>
                                <tr>
                                    <td class="col-date">
                                        <div style="font-weight: 600; color: #0f172a; line-height: 1.25;"><?= date('m-d-Y', $ts) ?></div>
                                        <div style="font-size: 11px; color: #64748b; line-height: 1.25;"><?= date('h:i:s A', $ts) ?></div>
                                    </td>
                                    <td class="col-type">
                                        <span class="role-badge <?= $typeClass ?>" style="font-size: 11px; padding: 2px 7px;"><?= settings_h($b['backup_type']) ?></span>
                                    </td>
                                    <td class="col-size"><?= $b['file_size'] > 0 ? backup_format_size((int)$b['file_size']) : '—' ?></td>
                                    <td class="col-status">
                                        <span class="status-pill <?= $b['status'] === 'Successful' ? 'status-posted' : 'status-cancelled' ?>" style="font-size: 11px; padding: 2px 8px; white-space: nowrap;">
                                            <?= $b['status'] === 'Successful' ? '● Successful' : '✕ Failed' ?>
                                        </span>
                                    </td>
                                    <td class="col-actions" style="text-align: right;">
                                        <div class="settings-row-actions" style="display: flex; gap: 6px; justify-content: flex-end; align-items: center; flex-wrap: nowrap;">
                                            <?php if ($b['status'] === 'Successful' && $diskPath && is_file($diskPath)): ?>
                                                <a href="settings.php?download_backup_id=<?= (int)$b['id'] ?>&csrf=<?= settings_h($csrf) ?>" class="btn btn-secondary btn-sm" style="min-height: 26px; padding: 3px 8px; font-size: 11.5px;" title="Download SQL backup file">
                                                    Download
                                                </a>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-secondary btn-sm js-view-backup-details" style="min-height: 26px; padding: 3px 8px; font-size: 11.5px;"
                                                    data-id="<?= (int)$b['id'] ?>"
                                                    data-filename="<?= settings_h($b['file_name']) ?>"
                                                    data-type="<?= settings_h($b['backup_type']) ?>"
                                                    data-date="<?= date('m-d-Y h:i:s A', $ts) ?>"
                                                    data-size="<?= backup_format_size((int)$b['file_size']) ?>"
                                                    data-status="<?= settings_h($b['status']) ?>"
                                                    data-tables="<?= (int)$b['tables_count'] ?>"
                                                    data-records="<?= (int)$b['records_count'] ?>"
                                                    data-error="<?= settings_h($b['error_details'] ?? '') ?>"
                                                    data-verified="<?= !empty($b['verified_at']) ? 'Verified' : 'Unverified' ?>"
                                                    data-download="<?= ($b['status'] === 'Successful' && $diskPath && is_file($diskPath)) ? 'settings.php?download_backup_id=' . (int)$b['id'] . '&csrf=' . settings_h($csrf) : '' ?>">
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
        </section>
        <?php endif; ?>
    </div>
</div>
</div>
    </main>
</div>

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

        <form method="post" id="addUserForm" class="js-pin-protected-form" data-action-desc="creating a new user account">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="save_user">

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
                                <option value="<?= $role['id'] ?>"><?= settings_h($role['name']) ?></option>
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

        <form method="post" id="editUserForm" class="js-pin-protected-form" data-action-desc="updating user account details">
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
                                <option value="<?= $role['id'] ?>"><?= settings_h($role['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field full-width">
                        <label for="editStatus">Status <span style="color: var(--danger);">*</span></label>
                        <select name="status" id="editStatus" required>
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

<!-- Modal: Reset Password -->
<div class="modal" id="resetPasswordModal" role="dialog" aria-modal="true" aria-labelledby="resetPasswordTitle">
    <div class="modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="resetPasswordTitle">Reset User Password</h2>
                <p id="resetPasswordSubtitle">Set a temporary password. The user must change it at next login.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <form method="post" id="resetPasswordForm" class="js-pin-protected-form" data-action-desc="resetting password">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="reset_password">
            <input type="hidden" name="id" id="resetUserId" value="">

            <div class="modal-body">
                <div class="form-field full-width" style="margin-bottom: 14px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 14px;">
                    <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: #64748b;">Selected User Account</div>
                    <div id="resetUsernameDisplay" style="font-size: 15px; font-weight: 700; color: #0f172a; margin-top: 2px;">—</div>
                </div>

                <div class="form-grid">
                    <div class="form-field">
                        <label for="resetTemporaryPassword">Temporary Password <span style="color: var(--danger);">*</span></label>
                        <div class="password-field-wrapper">
                            <input type="password" name="temporary_password" id="resetTemporaryPassword" required minlength="8" autocomplete="new-password" placeholder="At least 8 characters">
                            <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password">
                                <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                            </button>
                        </div>
                    </div>
                    <div class="form-field">
                        <label for="resetTemporaryPasswordConfirm">Confirm Temporary Password <span style="color: var(--danger);">*</span></label>
                        <div class="password-field-wrapper">
                            <input type="password" name="temporary_password_confirm" id="resetTemporaryPasswordConfirm" required minlength="8" autocomplete="new-password" placeholder="Confirm temporary password">
                            <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password">
                                <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                                <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8s4-8 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                            </button>
                        </div>
                    </div>
                </div>

                <p style="font-size: 12px; color: #64748b; margin-top: 12px; line-height: 1.45;">
                    The user will be required to change this temporary password upon next login. All active sessions for this account will be invalidated immediately.
                </p>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Reset Password</button>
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
    <div class="pin-dialog" role="dialog" aria-modal="true" aria-labelledby="pin-title">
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
            <label style="display: block; margin-bottom: 8px; font-weight: 500; font-size: 13px; color: var(--text);">
                Enter 6–12 Digit Admin PIN
                <div class="password-field-wrapper" style="margin-top: 6px;">
                    <input id="verification-pin" type="password" inputmode="numeric" autocomplete="current-password" maxlength="12" placeholder="••••••">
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
            <div class="pin-dialog-actions">
                <button type="button" class="btn btn-secondary" id="pin-cancel">Cancel</button>
                <button type="button" class="btn btn-primary" id="pin-verify">Confirm &amp; Authorize</button>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($isAdmin): ?>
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
                        <label for="scheduleTimeInput">Scheduled Backup Time (Asia/Manila) <span style="color: var(--danger);">*</span></label>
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

        <form method="post" id="restoreBackupForm" enctype="multipart/form-data">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="restore_backup">

            <div class="modal-body">
                <div class="settings-notice settings-error" style="border-left: 4px solid #dc2626; padding: 14px 18px; margin-bottom: 16px; line-height: 1.5;">
                    <strong style="display: block; font-size: 14px; margin-bottom: 4px;">CRITICAL SYSTEM WARNING:</strong>
                    Restoring a database backup replaces existing accounting, inventory, and sales records with the contents of the selected archive.
                    <br><br>
                    <strong>Automatic Protection:</strong> A pre-restore safety snapshot of the live database will be created automatically before restoration begins.
                </div>

                <div class="form-field full-width" style="margin-bottom: 14px;">
                    <label style="font-weight: 600; margin-bottom: 6px; display: block;">Select Backup Source</label>
                    <div style="display: flex; gap: 16px; align-items: center;">
                        <label style="display: inline-flex; align-items: center; gap: 6px; cursor: pointer; font-size: 13px;">
                            <input type="radio" name="restore_source" value="existing" checked id="restoreSourceExisting">
                            From server backup history
                        </label>
                        <label style="display: inline-flex; align-items: center; gap: 6px; cursor: pointer; font-size: 13px;">
                            <input type="radio" name="restore_source" value="upload" id="restoreSourceUpload">
                            Upload .sql backup file
                        </label>
                    </div>
                </div>

                <div class="form-field full-width" id="existingBackupSelectWrap" style="margin-bottom: 14px;">
                    <label for="existingBackupSelect">Available Server Backups</label>
                    <select name="existing_backup_id" id="existingBackupSelect" style="width: 100%; min-height: 38px;">
                        <?php if (empty($availableSuccessfulBackups)): ?>
                            <option value="">No verified backups found on server</option>
                        <?php else: ?>
                            <?php foreach ($availableSuccessfulBackups as $ab): ?>
                                <option value="<?= (int)$ab['id'] ?>">
                                    <?= pi_datetime($ab['created_at']) ?> &mdash; <?= settings_h($ab['file_name']) ?> (<?= backup_format_size((int)$ab['file_size']) ?>)
                                </option>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </select>
                </div>

                <div class="form-field full-width" id="uploadBackupWrap" style="margin-bottom: 14px; display: none;">
                    <label for="restoreFileInput">Choose .sql Database Backup File</label>
                    <input type="file" name="restore_file" id="restoreFileInput" accept=".sql" style="width: 100%; min-height: 38px;">
                    <small style="color: var(--muted); display: block; margin-top: 4px;">Maximum file size: 50MB. Must be a Katunggan Accounting SQL backup archive.</small>
                </div>

                <div class="form-field full-width" style="margin-bottom: 14px;">
                    <label for="adminRestorePassword">Confirm Administrator Password <span style="color: var(--danger);">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" name="admin_password" id="adminRestorePassword" required autocomplete="current-password" placeholder="Enter your Admin login password">
                        <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                </div>

                <div class="form-field full-width" style="margin-bottom: 8px;">
                    <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer; color: #dc2626; font-size: 13px; font-weight: 500;">
                        <input type="checkbox" name="confirm_restore" value="1" required id="confirmRestoreCheck" style="margin-top: 2px;">
                        <span>I understand that this action replaces current database records and authorize live restoration.</span>
                    </label>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-danger" id="confirmRestoreSubmitBtn" style="background: #dc2626; border-color: #b91c1c;">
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
    const pinDesc = document.getElementById('pin-desc');
    let pendingForm = null;

    const openModal = (modal) => {
        if (!modal) return;
        modal.classList.add('show');
        if (modal.id === 'pinRecoveryModal') modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    };

    const closeModal = (modal) => {
        if (!modal) return;
        modal.classList.remove('show');
        if (modal.id === 'pinRecoveryModal' || modal.id === 'resetPasswordModal') {
            if (modal.id === 'pinRecoveryModal') modal.setAttribute('aria-hidden', 'true');
            const sensitiveForm = modal.querySelector('form');
            if (sensitiveForm) sensitiveForm.reset();
        }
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

    const openPinRecoveryBtn = document.getElementById('openPinRecoveryBtn');
    const pinRecoveryModal = document.getElementById('pinRecoveryModal');
    const pinRecoveryPassword = pinRecoveryModal?.querySelector('[name="account_password"]');
    if (openPinRecoveryBtn && pinRecoveryModal) {
        openPinRecoveryBtn.addEventListener('click', () => {
            openModal(pinRecoveryModal);
            if (pinRecoveryPassword) setTimeout(() => pinRecoveryPassword.focus(), 50);
        });
    }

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

            // If target is Admin, cannot change status or role away from Admin
            const roleSelect = document.getElementById('editRoleId');
            const statusSelect = document.getElementById('editStatus');
            if (btn.dataset.roleName === 'Admin') {
                statusSelect.disabled = true;
            } else {
                statusSelect.disabled = false;
            }

            openModal(editUserModal);
        });
    });

    // Reset Password Modal Trigger
    const resetPasswordModal = document.getElementById('resetPasswordModal');
    const resetPasswordForm = document.getElementById('resetPasswordForm');
    document.querySelectorAll('.js-reset-pass').forEach((btn) => {
        btn.addEventListener('click', () => {
            const uid = btn.dataset.id;
            const uname = btn.dataset.username || '';
            if (resetPasswordForm) resetPasswordForm.reset();
            document.getElementById('resetUserId').value = uid;
            const userDisplay = document.getElementById('resetUsernameDisplay');
            if (userDisplay) userDisplay.textContent = uname;
            document.getElementById('resetPasswordSubtitle').textContent = `Set a temporary password for '${uname}'. The user must change it at next login.`;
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

            if (pinInput) pinInput.value = '';
            overlay.classList.add('open');
            overlay.setAttribute('aria-hidden', 'false');
            if (pinInput) setTimeout(() => pinInput.focus(), 50);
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
            if (currentPinInput && !currentPinInput.value.trim()) {
                alert('Please enter your Current Admin PIN.');
                currentPinInput.focus();
                return;
            }

            // 3. Validate new PIN format (6 to 12 numeric digits)
            if (pinInput && !/^[0-9]{6,12}$/.test(pinInput.value)) {
                alert('PIN must contain 6 to 12 numeric digits.');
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
            overlay.classList.remove('open');
            overlay.setAttribute('aria-hidden', 'true');
        });
    }

    const verifyBtn = document.getElementById('pin-verify');
    if (verifyBtn && pinInput) {
        verifyBtn.addEventListener('click', () => {
            if (!pendingForm || !pinInput.value) {
                if (pinInput) pinInput.focus();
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

        pinInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                verifyBtn.click();
            }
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
                const errorAction = <?= json_encode($action) ?>;
                if (errorAction === 'recover_admin_pin') {
                    const recoveryModal = document.getElementById('pinRecoveryModal');
                    const recoveryPassword = recoveryModal?.querySelector('[name="account_password"]');
                    if (recoveryModal) openModal(recoveryModal);
                    if (recoveryPassword) setTimeout(() => recoveryPassword.focus(), 80);
                } else if (errorMsg.includes('Current Admin PIN verification failed')) {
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
                            pinInput.value = '';
                            setTimeout(() => pinInput.focus(), 80);
                        }
                    }
                } else if (errorMsg.includes('Enter matching PINs') || errorMsg.includes('Admin Security PIN') || errorMsg.includes('new Admin PIN')) {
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

    const restoreSourceExisting = document.getElementById('restoreSourceExisting');
    const restoreSourceUpload = document.getElementById('restoreSourceUpload');
    const existingBackupSelectWrap = document.getElementById('existingBackupSelectWrap');
    const uploadBackupWrap = document.getElementById('uploadBackupWrap');
    const restoreFileInput = document.getElementById('restoreFileInput');
    const existingBackupSelect = document.getElementById('existingBackupSelect');

    if (restoreSourceExisting && restoreSourceUpload && existingBackupSelectWrap && uploadBackupWrap) {
        const toggleRestoreSource = () => {
            if (restoreSourceUpload.checked) {
                existingBackupSelectWrap.style.display = 'none';
                uploadBackupWrap.style.display = 'block';
                if (restoreFileInput) restoreFileInput.required = true;
                if (existingBackupSelect) existingBackupSelect.required = false;
            } else {
                existingBackupSelectWrap.style.display = 'block';
                uploadBackupWrap.style.display = 'none';
                if (restoreFileInput) {
                    restoreFileInput.required = false;
                    restoreFileInput.value = '';
                }
                if (existingBackupSelect) existingBackupSelect.required = true;
            }
        };
        restoreSourceExisting.addEventListener('change', toggleRestoreSource);
        restoreSourceUpload.addEventListener('change', toggleRestoreSource);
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
<script src="js/settings-tabs.js?v=20261110_04" defer></script>
</body>
</html>
