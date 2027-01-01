<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Admin Account Server-Side CLI Recovery Tool
 *
 * This tool is designed strictly for authorized server administrators to safely
 * recover Admin accounts without manual SQL queries or insecure web endpoints.
 *
 * Usage:
 *   Interactive Mode:
 *     php app/cli_admin_recovery.php
 *
 *   CLI Flag Mode:
 *     php app/cli_admin_recovery.php --list
 *     KATUNGGAN_ADMIN_PIN=<pin> php app/cli_admin_recovery.php --create --user <username> --password <new_password> --name <full_name>
 *     php app/cli_admin_recovery.php --it-super-admin --user <username> --password <new_password> --must-change
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Access Denied: This recovery script can only be run via the server command line (CLI).\n");
}

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/security_policy.php';
require_once __DIR__ . '/purchase_inventory.php';

echo "====================================================\n";
echo "  Katunggan Accounting - Admin CLI Recovery Tool    \n";
echo "====================================================\n\n";

/**
 * Helper to fetch all Admin accounts
 */
function cli_get_admin_users(PDO $pdo): array
{
    $stmt = $pdo->prepare("
        SELECT u.id, u.username, u.full_name, u.status, u.failed_login_attempts, u.locked_until, u.must_change_password, r.name AS role_name
        FROM app_users u
        JOIN app_roles r ON r.id = u.role_id
        WHERE r.name = 'Admin'
        ORDER BY u.id ASC
    ");
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Helper to print table of Admin accounts
 */
function cli_print_admin_table(array $admins): void
{
    if (empty($admins)) {
        echo "No accounts with role 'Admin' found in database.\n\n";
        return;
    }

    echo sprintf("%-4s | %-16s | %-24s | %-10s | %-12s | %-18s | %-12s\n", "ID", "Username", "Full Name", "Status", "Failed Tries", "Lockout Status", "Must Change");
    echo str_repeat("-", 108) . "\n";
    foreach ($admins as $u) {
        $lockedUntil = $u['locked_until'] ?? null;
        $lockStatus = 'None';
        if ($lockedUntil !== null && trim((string)$lockedUntil) !== '') {
            $ts = strtotime((string)$lockedUntil);
            if ($ts !== false && $ts > time()) {
                $rem = (int)max(1, (int)ceil(($ts - time()) / 60));
                $lockStatus = "Locked ({$rem}m)";
            }
        }
        echo sprintf(
            "%-4d | %-16s | %-24s | %-10s | %-12d | %-18s | %-12s\n",
            (int)$u['id'],
            substr((string)$u['username'], 0, 16),
            substr((string)$u['full_name'], 0, 24),
            (string)$u['status'],
            (int)($u['failed_login_attempts'] ?? 0),
            $lockStatus,
            !empty($u['must_change_password']) ? 'Yes' : 'No'
        );
    }
    echo "\n";
}

/**
 * Helper to reset admin password and unlock account
 */
function cli_execute_recovery(PDO $pdo, string $username, string $newPassword, bool $mustChange): bool
{
    if (strlen($newPassword) < 8) {
        echo "[ERROR] Password must be at least 8 characters in length.\n";
        return false;
    }

    $stmt = $pdo->prepare("
        SELECT u.id, u.username, u.full_name, u.status, r.name AS role_name
        FROM app_users u
        JOIN app_roles r ON r.id = u.role_id
        WHERE u.username = ? AND r.name = 'Admin'
        LIMIT 1
    ");
    $stmt->execute([$username]);
    $admin = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$admin) {
        echo "[ERROR] Admin account with username '{$username}' was not found.\n";
        return false;
    }

    $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $mustChangeInt = $mustChange ? 1 : 0;

    $update = $pdo->prepare("
        UPDATE app_users
        SET password_hash = ?,
            password_changed_at = NOW(),
            failed_login_attempts = 0,
            locked_until = NULL,
            status = 'Active',
            must_change_password = ?
        WHERE id = ?
    ");
    $update->execute([$newHash, $mustChangeInt, (int)$admin['id']]);

    // Audit log
    pi_audit($pdo, "Admin Password Recovered via CLI", 'app_users', (int)$admin['id'], [
        'username' => $admin['username'],
        'status_set' => 'Active',
        'must_change_password' => $mustChangeInt,
        'recovered_via' => 'CLI Server Tool'
    ], 'CLI System Administrator');

    echo "[SUCCESS] Admin account '{$username}' successfully recovered!\n";
    echo "  - Password updated and re-hashed.\n";
    echo "  - Account status set to: Active\n";
    echo "  - Failed login attempts reset to: 0\n";
    echo "  - Temporary lockout cleared (locked_until = NULL).\n";
    echo "  - Must change password on login: " . ($mustChange ? 'Yes' : 'No') . "\n";
    echo "  - All existing active sessions for this account are now invalidated.\n\n";

    return true;
}

/** Recover only the explicitly designated IT Super Admin through server CLI. */
function cli_execute_it_super_admin_recovery(PDO $pdo, string $username, string $newPassword): bool
{
    if (strlen($newPassword) < 8) {
        echo "[ERROR] Password must be at least 8 characters in length.\n";
        return false;
    }

    $stmt = $pdo->prepare("\n        SELECT u.id, u.username\n        FROM app_users u\n        JOIN app_roles r ON r.id = u.role_id\n        JOIN app_protected_accounts p ON p.user_id = u.id AND p.account_type = 'it_super_admin'\n        WHERE u.username = ? AND r.name = 'IT Super Admin'\n        LIMIT 1\n    ");
    $stmt->execute([$username]);
    $itAdmin = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$itAdmin) {
        echo "[ERROR] The designated IT Super Admin account was not found. No account was changed.\n";
        return false;
    }

    $update = $pdo->prepare("\n        UPDATE app_users\n        SET password_hash = ?, password_changed_at = NOW(),\n            failed_login_attempts = 0, locked_until = NULL, must_change_password = 1\n        WHERE id = ?\n    ");
    $update->execute([password_hash($newPassword, PASSWORD_DEFAULT), (int)$itAdmin['id']]);
    pi_audit($pdo, 'IT Super Admin Password Recovered via CLI', 'app_users', (int)$itAdmin['id'], [
        'username' => $itAdmin['username'],
        'must_change_password' => true,
        'recovered_via' => 'CLI Server Tool',
    ], 'CLI System Administrator');

    echo "[SUCCESS] Designated IT Super Admin password recovered.\n";
    echo "  - Failed login attempts and temporary lockout cleared.\n";
    echo "  - Password change is required at next login.\n";
    echo "  - Account status and protected designation were not changed.\n\n";
    return true;
}

/**
 * Helper to create a new Admin account via CLI
 */
function cli_create_admin(PDO $pdo, string $username, string $fullName, string $password, string $pin): bool
{
    if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 160) {
        echo "[ERROR] Administrator full name must be between 2 and 160 characters.\n";
        return false;
    }
    if (!preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $username)) {
        echo "[ERROR] Username must be between 3 and 50 characters (alphanumeric, underscores, dots, hyphens).\n";
        return false;
    }
    if (strlen($password) < 8) {
        echo "[ERROR] Password must be at least 8 characters long.\n";
        return false;
    }
    if (!auth_security_pin_is_valid($pin)) {
        echo "[ERROR] Admin Security PIN must contain exactly 4 digits.\n";
        return false;
    }

    $check = $pdo->prepare("SELECT id FROM app_users WHERE username = ? LIMIT 1");
    $check->execute([$username]);
    if ($check->fetchColumn()) {
        echo "[ERROR] Username '{$username}' is already in use by an existing account.\n";
        return false;
    }

    try {
        $pdo->beginTransaction();

        $roleStmt = $pdo->prepare("SELECT id FROM app_roles WHERE name = 'Admin' LIMIT 1");
        $roleStmt->execute();
        $roleId = $roleStmt->fetchColumn();

        if (!$roleId) {
            $insertRole = $pdo->prepare("INSERT INTO app_roles (name, is_system) VALUES ('Admin', 1)");
            $insertRole->execute();
            $roleId = (int)$pdo->lastInsertId();
        } else {
            $roleId = (int)$roleId;
        }

        $existingAdminCount = $pdo->prepare("SELECT COUNT(*) FROM app_users WHERE role_id = ?");
        $existingAdminCount->execute([$roleId]);
        $hasBusinessAdminDesignation = (bool)$pdo->query(
            "SELECT 1 FROM app_protected_accounts WHERE account_type = 'business_admin' LIMIT 1"
        )->fetchColumn();

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $pinHash = password_hash($pin, PASSWORD_DEFAULT);

        $insertUser = $pdo->prepare(
            "INSERT INTO app_users (full_name, username, password_hash, password_changed_at, role_id, status, failed_login_attempts, created_at)
             VALUES (?, ?, ?, NOW(), ?, 'Active', 0, NOW())"
        );
        $insertUser->execute([$fullName, $username, $passwordHash, $roleId]);
        $newUserId = (int)$pdo->lastInsertId();

        // Only the first Admin created in an empty account set becomes the
        // protected business administrator. Never reassign that designation.
        if ((int)$existingAdminCount->fetchColumn() === 0 && !$hasBusinessAdminDesignation) {
            $pdo->prepare("INSERT INTO app_protected_accounts (user_id, account_type) VALUES (?, 'business_admin')")
                ->execute([$newUserId]);
        }

        $savePin = $pdo->prepare(
            "INSERT INTO app_security_settings (setting_key, setting_value)
             VALUES ('admin_pin_hash', ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        $savePin->execute([$pinHash]);

        // Audit log
        pi_audit($pdo, "Admin Account Created via CLI", 'app_users', $newUserId, [
            'username' => $username,
            'full_name' => $fullName,
            'role' => 'Admin'
        ], 'CLI System Administrator');

        $pdo->commit();

        echo "[SUCCESS] Administrator account '{$username}' created successfully!\n";
        echo "  - User ID: {$newUserId}\n";
        echo "  - Full Name: {$fullName}\n";
        echo "  - Role: Admin\n";
        echo "  - Status: Active\n";
        echo "  - Admin Security PIN: Configured\n\n";
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo "[ERROR] Failed to create admin account: " . $e->getMessage() . "\n";
        return false;
    }
}

/**
 * Helper to authorize one-time web setup
 */
function cli_enable_web_setup(PDO $pdo): void
{
    // Check if an active admin already exists
    $adminCount = (int)$pdo->query(
        "SELECT COUNT(*) FROM app_users u
         JOIN app_roles r ON r.id = u.role_id
         WHERE r.name = 'Admin' AND u.status = 'Active'"
    )->fetchColumn();

    if ($adminCount > 0) {
        echo "[WARNING] An active Administrator account already exists in the system.\n";
        echo "Web setup is permanently locked to prevent unauthorized modifications.\n\n";
        return;
    }

    $authFile = dirname(__DIR__) . '/storage/SETUP_AUTHORIZED';
    $token = bin2hex(random_bytes(16));
    if (file_put_contents($authFile, $token) !== false) {
        echo "[SUCCESS] One-time web setup has been authorized on the server!\n";
        echo "  - Server Bootstrap Token: {$token}\n";
        echo "  - Visit: /public/setup.php?token={$token}\n";
        echo "  - Notice: Authorization file will be destroyed automatically upon completion.\n\n";
    } else {
        echo "[ERROR] Could not write to storage/SETUP_AUTHORIZED. Check file permissions.\n\n";
    }
}

// Parse command line arguments
$options = getopt('', ['list', 'user:', 'password:', 'must-change', 'create', 'name:', 'pin:', 'enable-web-setup', 'it-super-admin']);

if (isset($options['list'])) {
    $admins = cli_get_admin_users($pdo);
    cli_print_admin_table($admins);
    exit(0);
}

if (isset($options['enable-web-setup'])) {
    cli_enable_web_setup($pdo);
    exit(0);
}

if (isset($options['create'])) {
    $user = (string)($options['user'] ?? '');
    $pass = (string)($options['password'] ?? '');
    $name = (string)($options['name'] ?? 'System Administrator');
    $pin = isset($options['pin'])
        ? (string)$options['pin']
        : (string)(getenv('KATUNGGAN_ADMIN_PIN') ?: '');

    if ($user === '' || $pass === '' || $pin === '') {
        echo "[ERROR] --create requires --user, --password, and a 4-digit PIN via KATUNGGAN_ADMIN_PIN or --pin. No default PIN is used.\n";
        exit(1);
    }
    $ok = cli_create_admin($pdo, $user, $name, $pass, $pin);
    exit($ok ? 0 : 1);
}

if (isset($options['it-super-admin'])) {
    $user = (string)($options['user'] ?? '');
    $pass = (string)($options['password'] ?? '');
    if ($user === '' || $pass === '') {
        echo "[ERROR] --it-super-admin requires --user and --password. No account was changed.\n";
        exit(1);
    }
    exit(cli_execute_it_super_admin_recovery($pdo, $user, $pass) ? 0 : 1);
}

if (!empty($options['user']) && !empty($options['password'])) {
    $user = (string)$options['user'];
    $pass = (string)$options['password'];
    $mustChange = isset($options['must-change']);

    $ok = cli_execute_recovery($pdo, $user, $pass, $mustChange);
    exit($ok ? 0 : 1);
}

// Interactive Mode
while (true) {
    echo "Select an option:\n";
    echo "  1) List Admin Accounts\n";
    echo "  2) Reset Admin Password / Unlock Account\n";
    echo "  3) Create New Admin Account\n";
    echo "  4) Generate One-Time Web Setup Token\n";
    echo "  5) Exit\n";
    echo "Choice (1-5): ";

    $choice = trim((string)fgets(STDIN));
    echo "\n";

    if ($choice === '1') {
        $admins = cli_get_admin_users($pdo);
        cli_print_admin_table($admins);
    } elseif ($choice === '2') {
        echo "Enter Admin Username: ";
        $username = trim((string)fgets(STDIN));
        if ($username === '') {
            echo "[ERROR] Username cannot be empty.\n\n";
            continue;
        }

        echo "Enter New Password (min 8 chars): ";
        $password = trim((string)fgets(STDIN));
        if (strlen($password) < 8) {
            echo "[ERROR] Password must contain at least 8 characters.\n\n";
            continue;
        }

        echo "Require password change upon first login? (y/n) [y]: ";
        $ans = strtolower(trim((string)fgets(STDIN)));
        $mustChange = ($ans === '' || $ans === 'y' || $ans === 'yes');

        echo "\nExecuting recovery for '{$username}'...\n";
        cli_execute_recovery($pdo, $username, $password, $mustChange);
    } elseif ($choice === '3') {
        echo "Enter Admin Full Name [System Administrator]: ";
        $fullName = trim((string)fgets(STDIN));
        if ($fullName === '') {
            $fullName = 'System Administrator';
        }

        echo "Enter Admin Username: ";
        $username = trim((string)fgets(STDIN));
        if ($username === '') {
            echo "[ERROR] Username cannot be empty.\n\n";
            continue;
        }

        echo "Enter Password (min 8 chars): ";
        $password = trim((string)fgets(STDIN));
        if (strlen($password) < 8) {
            echo "[ERROR] Password must contain at least 8 characters.\n\n";
            continue;
        }

        echo "Enter Admin Security PIN (exactly 4 digits; no default): ";
        $pin = rtrim((string)fgets(STDIN), "\r\n");
        if (!auth_security_pin_is_valid($pin)) {
            echo "[ERROR] Admin Security PIN must contain exactly 4 digits.\n\n";
            continue;
        }

        echo "\nCreating Administrator '{$username}'...\n";
        cli_create_admin($pdo, $username, $fullName, $password, $pin);
    } elseif ($choice === '4') {
        cli_enable_web_setup($pdo);
    } elseif ($choice === '5' || $choice === 'q' || $choice === 'exit') {
        echo "Exiting CLI Recovery Tool. Goodbye.\n";
        exit(0);
    } else {
        echo "[ERROR] Invalid choice. Please enter 1, 2, 3, 4, or 5.\n\n";
    }
}
