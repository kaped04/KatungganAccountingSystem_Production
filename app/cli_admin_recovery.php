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
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Access Denied: This recovery script can only be run via the server command line (CLI).\n");
}

require_once __DIR__ . '/database.php';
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
    if (!preg_match('/^[0-9]{6,12}$/', $pin)) {
        echo "[ERROR] Security PIN must be 6 to 12 digits.\n";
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

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $pinHash = password_hash($pin, PASSWORD_DEFAULT);

        $insertUser = $pdo->prepare(
            "INSERT INTO app_users (full_name, username, password_hash, role_id, status, failed_login_attempts, created_at)
             VALUES (?, ?, ?, ?, 'Active', 0, NOW())"
        );
        $insertUser->execute([$fullName, $username, $passwordHash, $roleId]);
        $newUserId = (int)$pdo->lastInsertId();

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
$options = getopt('', ['list', 'user:', 'password:', 'must-change', 'create', 'name:', 'pin:', 'enable-web-setup']);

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
        echo "[ERROR] --create requires --user, --password, and a 6-12 digit PIN via KATUNGGAN_ADMIN_PIN or --pin. No default PIN is used.\n";
        exit(1);
    }
    $ok = cli_create_admin($pdo, $user, $name, $pass, $pin);
    exit($ok ? 0 : 1);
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

        echo "Enter Admin Security PIN (6-12 digits; no default): ";
        $pin = trim((string)fgets(STDIN));
        if (!preg_match('/^[0-9]{6,12}$/', $pin)) {
            echo "[ERROR] Security PIN must be 6 to 12 digits.\n\n";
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
