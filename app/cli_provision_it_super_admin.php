<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This provisioning command is CLI-only.\n");
}

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/purchase_inventory.php';

$databaseName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if ($databaseName !== 'katunggan_accounting_production') {
    fwrite(STDERR, "Refusing to provision an IT account outside katunggan_accounting_production.\n");
    exit(1);
}

foreach (['app_protected_accounts', 'app_security_settings', 'app_users', 'app_roles'] as $requiredTable) {
    $tableCheck = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_name = ?
    ");
    $tableCheck->execute([$requiredTable]);
    if ((int)$tableCheck->fetchColumn() !== 1) {
        fwrite(STDERR, "Required security table is missing: {$requiredTable}. Apply the security migration first.\n");
        exit(1);
    }
}

$readProvisionValue = static function (string $environmentKey, string $prompt): string {
    $value = trim((string)(getenv($environmentKey) ?: ''));
    if ($value === '' && defined('STDIN') && function_exists('stream_isatty') && stream_isatty(STDIN)) {
        fwrite(STDOUT, $prompt);
        $value = trim((string)fgets(STDIN));
    }
    return $value;
};

$username = $readProvisionValue('KATUNGGAN_IT_USERNAME', 'IT Super Admin username: ');
$fullName = $readProvisionValue('KATUNGGAN_IT_FULL_NAME', 'IT Super Admin full name: ');
if (!preg_match('/\A[a-zA-Z0-9_.-]{3,50}\z/', $username)) {
    fwrite(STDERR, "Provide a username of 3 to 50 letters, digits, underscores, dots, or hyphens using KATUNGGAN_IT_USERNAME or the interactive prompt.\n");
    exit(1);
}
if (mb_strlen($fullName) < 2 || mb_strlen($fullName) > 160) {
    fwrite(STDERR, "Provide the IT Super Admin full name using KATUNGGAN_IT_FULL_NAME or the interactive prompt (2 to 160 characters).\n");
    exit(1);
}
$roleId = (int)$pdo->query("SELECT id FROM app_roles WHERE name = 'IT Super Admin' LIMIT 1")->fetchColumn();
if ($roleId <= 0) {
    fwrite(STDERR, "The IT Super Admin role is missing. Apply the security migration first.\n");
    exit(1);
}

$existingUser = $pdo->prepare('SELECT id FROM app_users WHERE username = ? LIMIT 1');
$existingUser->execute([$username]);
if ($existingUser->fetchColumn()) {
    fwrite(STDERR, "The requested IT account already exists; no account was changed.\n");
    exit(1);
}

$existingDesignation = $pdo->query("
    SELECT user_id FROM app_protected_accounts
    WHERE account_type = 'it_super_admin'
    LIMIT 1
")->fetchColumn();
if ($existingDesignation) {
    fwrite(STDERR, "An IT Super Admin is already designated; no account was changed.\n");
    exit(1);
}

$temporaryPassword = bin2hex(random_bytes(18));
$passwordHash = password_hash($temporaryPassword, PASSWORD_DEFAULT);
$credentialFile = trim((string)(getenv('KATUNGGAN_IT_CREDENTIAL_FILE') ?: ''));
$credentialFileCreated = false;

if ($credentialFile === '') {
    fwrite(STDERR, "Set KATUNGGAN_IT_CREDENTIAL_FILE to a new restricted file path outside the project before provisioning. No account was changed.\n");
    exit(1);
}

if ($credentialFile !== '') {
    $isAbsolutePath = PHP_OS_FAMILY === 'Windows'
        ? preg_match('/\A[A-Za-z]:[\\\\\/]/', $credentialFile) === 1
        : str_starts_with($credentialFile, '/');
    $credentialDirectory = realpath(dirname($credentialFile));
    $projectRoot = realpath(dirname(__DIR__));
    $projectPrefix = $projectRoot !== false
        ? rtrim($projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
        : '';
    if (
        !$isAbsolutePath
        || $credentialDirectory === false
        || !is_writable($credentialDirectory)
        || ($projectPrefix !== '' && strncasecmp($credentialDirectory . DIRECTORY_SEPARATOR, $projectPrefix, strlen($projectPrefix)) === 0)
        || file_exists($credentialFile)
    ) {
        fwrite(STDERR, "Credential output must be a new absolute file outside the project in a writable restricted directory.\n");
        exit(1);
    }

    $credentialHandle = fopen($credentialFile, 'xb');
    if ($credentialHandle === false) {
        fwrite(STDERR, "Unable to create the requested credential file; no account was changed.\n");
        exit(1);
    }
    $credentialContents = "IT Super Admin: {$fullName}\nUsername: {$username}\nTemporary password: {$temporaryPassword}\nChange this password at first login.\n";
    if (fwrite($credentialHandle, $credentialContents) !== strlen($credentialContents) || !fflush($credentialHandle)) {
        fclose($credentialHandle);
        @unlink($credentialFile);
        fwrite(STDERR, "Unable to write the requested credential file; no account was changed.\n");
        exit(1);
    }
    fclose($credentialHandle);
    @chmod($credentialFile, 0600);
    $credentialFileCreated = true;
}

try {
    $pdo->beginTransaction();
    $insertUser = $pdo->prepare("
        INSERT INTO app_users
            (full_name, username, password_hash, password_changed_at, role_id, status, must_change_password, failed_login_attempts)
        VALUES (?, ?, ?, NOW(), ?, 'Active', 1, 0)
    ");
    $insertUser->execute([$fullName, $username, $passwordHash, $roleId]);
    $userId = (int)$pdo->lastInsertId();

    $pdo->prepare("
        INSERT INTO app_protected_accounts (user_id, account_type)
        VALUES (?, 'it_super_admin')
    ")->execute([$userId]);

    pi_audit($pdo, 'IT Super Admin Provisioned via CLI', 'app_users', $userId, [
        'username' => $username,
        'full_name' => $fullName,
        'role' => 'IT Super Admin',
        'must_change_password' => true,
        'provisioned_via' => 'CLI',
    ], 'CLI System Administrator');
    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($credentialFileCreated && is_file($credentialFile)) {
        @unlink($credentialFile);
    }
    fwrite(STDERR, "IT account provisioning failed: {$error->getMessage()}\n");
    exit(1);
}

echo "IT Super Admin provisioned in katunggan_accounting_production.\n";
echo "Name: {$fullName}\n";
echo "Username: {$username}\n";
if ($credentialFileCreated) {
    echo "Temporary password saved to the restricted local credential file.\n";
}
echo "Change this password at first login. The IT account is active and protected.\n";
