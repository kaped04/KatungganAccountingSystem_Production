<?php
/**
 * Katunggan Accounting Management System
 * Department User Account Seeder
 *
 * Creates initial staff accounts. Safe to run multiple times (uses INSERT IGNORE).
 * Administrator accounts require a first-login password change; regular department
 * accounts can log in with the default temporary password and change it in Settings.
 *
 * Usage:
 *   CLI: php database/seed_department_users.php
 *   Browser: Navigate to this file (requires app/database.php)
 */

declare(strict_types=1);

$isCli = (php_sapi_name() === 'cli');
if (!$isCli) {
    header('Content-Type: text/plain; charset=UTF-8');
}

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';

function seedOutput(string $msg, bool $isCli): void {
    echo $msg . ($isCli ? "\n" : "\n");
}

seedOutput("=== Katunggan Department User Account Seeder ===\n", $isCli);

// Step 1: Verify roles exist
$rolesStmt = $pdo->query("SELECT id, name FROM app_roles ORDER BY id");
$rolesMap = [];
foreach ($rolesStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $rolesMap[$r['name']] = (int)$r['id'];
}

$requiredRoles = ['Admin', 'Receptionist', 'Inventory Staff', 'Pantry Staff'];
foreach ($requiredRoles as $roleName) {
    if (!isset($rolesMap[$roleName])) {
        seedOutput("ERROR: Role '{$roleName}' not found. Run migration 027_department_roles_and_users.sql first.", $isCli);
        exit(1);
    }
    seedOutput("  Role found: {$roleName} (ID: {$rolesMap[$roleName]})", $isCli);
}

// Step 2: Define user accounts
$tempPassword = auth_default_temporary_password();
$accounts = [
    ['full_name' => 'Liza',  'username' => 'liza',  'role' => 'Admin', 'must_change_password' => 1],
    ['full_name' => 'Tin',   'username' => 'tin',    'role' => 'Admin', 'must_change_password' => 1],
    ['full_name' => 'Anne',  'username' => 'anne',   'role' => 'Receptionist', 'must_change_password' => 0],
    ['full_name' => 'Kim',   'username' => 'kim',    'role' => 'Inventory Staff', 'must_change_password' => 0],
    ['full_name' => 'Jaryl', 'username' => 'jaryl',  'role' => 'Pantry Staff', 'must_change_password' => 0],
];

// Step 3: Create accounts
$insertStmt = $pdo->prepare(
    "INSERT IGNORE INTO app_users (full_name, username, password_hash, role_id, status, must_change_password, failed_login_attempts)
     VALUES (?, ?, ?, ?, 'Active', ?, 0)"
);

seedOutput("\nCreating user accounts...\n", $isCli);

$created = 0;
$skipped = 0;

foreach ($accounts as $acct) {
    $roleId = $rolesMap[$acct['role']];
    $hash = password_hash($tempPassword, PASSWORD_DEFAULT);

    $insertStmt->execute([
        $acct['full_name'],
        $acct['username'],
        $hash,
        $roleId,
        (int)$acct['must_change_password'],
    ]);

    if ($insertStmt->rowCount() > 0) {
        seedOutput("  CREATED: {$acct['full_name']} (username: {$acct['username']}, role: {$acct['role']})", $isCli);
        $created++;
    } else {
        seedOutput("  SKIPPED: {$acct['username']} (already exists)", $isCli);
        $skipped++;
    }
}

seedOutput("\n--- Summary ---", $isCli);
seedOutput("Created: {$created} account(s)", $isCli);
seedOutput("Skipped: {$skipped} account(s) (already existed)", $isCli);

if ($created > 0) {
    seedOutput("\nIMPORTANT: All new accounts have the temporary password: {$tempPassword}", $isCli);
    seedOutput("Each user will be required to change their password on first login.", $isCli);
}

seedOutput("\nDone.", $isCli);
