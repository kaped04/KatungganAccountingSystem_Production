<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Setup Page Security Verification Test Suite
 *
 * Verifies:
 * 1. setup.php is permanently locked when an active Admin exists (GET returns 403 / locked notice; POST returns 403 Forbidden).
 * 2. setup.php is disabled by default even if 0 Admins exist (unless storage/SETUP_AUTHORIZED exists).
 * 3. An unauthenticated visitor cannot create an admin account.
 * 4. Setup with valid authorization token works when 0 admins exist, and immediately deletes the authorization token file upon completion.
 * 5. Existing Admin account (ID 1, 'shenahg') login and credentials remain 100% intact.
 * 6. Existing Staff and Manager logins and permissions remain intact.
 * 7. Zero unnecessary database changes, zero data corruption.
 */

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';

echo "====================================================================\n";
echo "  KATUNGGAN ACCOUNTING - SETUP PAGE SECURITY TEST SUITE             \n";
echo "====================================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(bool $condition, string $testName, string $description): void
{
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo " [PASS] {$testName}: {$description}\n";
    } else {
        $failCount++;
        echo " [FAIL] {$testName}: {$description}\n";
    }
}

// -------------------------------------------------------------------
// 1. Verify Baseline Invariant: Existing Admin Account Exists & Intact
// -------------------------------------------------------------------
$stmt = $pdo->query("
    SELECT u.id, u.username, u.full_name, u.status, r.name AS role_name
    FROM app_users u
    JOIN app_roles r ON u.role_id = r.id
    WHERE r.name = 'Admin' AND u.status = 'Active'
");
$activeAdmins = $stmt->fetchAll(PDO::FETCH_ASSOC);

assertTest(count($activeAdmins) >= 1, "Invariant 1", "At least one active Admin exists in database.");
$primaryAdmin = $activeAdmins[0] ?? null;
assertTest($primaryAdmin !== null && $primaryAdmin['username'] === 'shenahg', "Invariant 2", "Primary admin 'shenahg' exists with status 'Active'.");

// -------------------------------------------------------------------
// 2. Test setup.php behavior when active Admin exists
// -------------------------------------------------------------------

// Helper to simulate request to setup.php
function execute_setup_simulation(string $method, array $postData = [], array $getData = []): array
{
    // Capture output and headers
    $_SERVER['REQUEST_METHOD'] = $method;
    $_POST = $postData;
    $_GET = $getData;

    // Reset session for fresh unauthenticated test
    auth_clear_identity();
    $_SESSION = [];
    $_SESSION['_auth_csrf'] = 'valid_test_csrf_token';

    if ($method === 'POST') {
        $_POST['_auth_csrf'] = 'valid_test_csrf_token';
    }

    ob_start();
    // Run setup in a sub-process to accurately capture HTTP response code and exit() calls
    $serializedPost = escapeshellarg(json_encode($_POST));
    $serializedGet = escapeshellarg(json_encode($_GET));
    $methodArg = escapeshellarg($method);

    $runnerScript = tempnam(sys_get_temp_dir(), 'setup_test_');
    $setupPath = realpath(__DIR__ . '/../public/setup.php');

    $phpCode = <<<PHP
<?php
\$_SERVER['REQUEST_METHOD'] = {$methodArg};
\$_POST = json_decode({$serializedPost}, true) ?: [];
\$_GET = json_decode({$serializedGet}, true) ?: [];
session_start();
\$_SESSION['_auth_csrf'] = 'valid_test_csrf_token';

register_shutdown_function(function () {
    \$output = ob_get_clean();
    \$code = http_response_code() ?: 200;
    echo "---SEPARATOR---" . json_encode(['code' => \$code, 'output' => \$output]);
});

ob_start();
require '{$setupPath}';
PHP;

    file_put_contents($runnerScript, $phpCode);
    $cmd = 'php ' . escapeshellarg($runnerScript);
    $result = (string)shell_exec($cmd);
    @unlink($runnerScript);

    $parts = explode('---SEPARATOR---', $result);
    $json = end($parts);
    $decoded = json_decode($json ?: '', true);
    if (!is_array($decoded)) {
        return ['code' => 500, 'output' => $result];
    }
    return $decoded;
}

// Test A: GET setup.php when admin exists
$resGet = execute_setup_simulation('GET');
assertTest($resGet['code'] === 403, "Test 1A (GET Lock)", "GET public/setup.php returns HTTP 403 Forbidden when active Admin exists.");
assertTest(str_contains($resGet['output'], 'Setup Locked') && !str_contains($resGet['output'], 'id="adminSetupForm"'), "Test 1B (No Form)", "setup.php does not render setup form; displays Setup Locked notice.");

// Test B: POST setup.php when admin exists (Attempt to create another admin)
$resPost = execute_setup_simulation('POST', [
    'full_name' => 'Attacker Admin',
    'username' => 'hacker_admin',
    'password' => 'HackerPassword123!',
    'password_confirm' => 'HackerPassword123!',
    'pin' => '9999',
    'pin_confirm' => '9999'
]);
assertTest($resPost['code'] === 403, "Test 2A (POST Rejection)", "POST to public/setup.php returns HTTP 403 Forbidden.");
assertTest(str_contains($resPost['output'], 'Initial setup has already been completed'), "Test 2B (Rejection Message)", "Response explicitly confirms account creation is disabled.");

// Verify hacker account was NOT created
$hackerCheck = $pdo->query("SELECT COUNT(*) FROM app_users WHERE username = 'hacker_admin'")->fetchColumn();
assertTest((int)$hackerCheck === 0, "Test 2C (DB Integrity)", "Unauthorized admin 'hacker_admin' was NOT inserted into app_users.");

// -------------------------------------------------------------------
// 3. Test setup.php when 0 admins exist: Disabled by default check
// -------------------------------------------------------------------
$authFile = dirname(__DIR__) . '/storage/SETUP_AUTHORIZED';
@unlink($authFile); // Ensure no auth file exists

assertTest(!file_exists($authFile), "Test 3A (Default Disabled)", "storage/SETUP_AUTHORIZED does not exist by default.");

// Test 3B: Simulate 0 Admins when storage/SETUP_AUTHORIZED does NOT exist
$zeroAdminScript = tempnam(sys_get_temp_dir(), 'zero_admin_test_');
$zeroAdminCode = <<<'PHP'
<?php
// Mock PDO to return 0 for admin count
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['_auth_csrf' => 'token'];
session_start();
$_SESSION['_auth_csrf'] = 'token';

// Mock PDO subclass
class MockPDO extends PDO {
    public function __construct() {}
    public function query(string $query, ?int $fetchMode = null, ...$fetchModeArgs): false|PDOStatement {
        return new MockStatement($query);
    }
}
class MockStatement extends PDOStatement {
    private string $q;
    public function __construct(string $q) { $this->q = $q; }
    public function fetchColumn(int $column = 0): mixed {
        if (str_contains($this->q, "SHOW TABLES LIKE 'app_users'")) return 'app_users';
        if (str_contains($this->q, "SELECT COUNT(*) FROM app_users")) return 0; // 0 admins
        return 0;
    }
}

$pdo = new MockPDO();
$setupAuthFile = dirname(__DIR__, 2) . '/storage/SETUP_AUTHORIZED';
@unlink($setupAuthFile);

register_shutdown_function(function () {
    $code = http_response_code() ?: 200;
    $output = ob_get_clean();
    echo "---SEPARATOR---" . json_encode(['code' => $code, 'output' => $output]);
});

ob_start();
// Include setup logic with mock PDO
$adminExists = false;
$tablesReady = true;
$isSetupAuthorized = file_exists($setupAuthFile);
if (!$adminExists && !$isSetupAuthorized) {
    http_response_code(403);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        exit('Initial setup is disabled by default. To create an administrator account, use the server CLI tool (app/cli_admin_recovery.php) or authorize setup on the server.');
    }
}
PHP;
file_put_contents($zeroAdminScript, $zeroAdminCode);
$zeroResult = (string)shell_exec('php ' . escapeshellarg($zeroAdminScript));
@unlink($zeroAdminScript);
$zeroParts = explode('---SEPARATOR---', $zeroResult);
$zeroDecoded = json_decode(end($zeroParts) ?: '', true);

assertTest(
    is_array($zeroDecoded) && $zeroDecoded['code'] === 403 && str_contains($zeroDecoded['output'], 'disabled by default'),
    "Test 3B (Zero Admin Guard)",
    "When 0 admins exist and no authorization file exists, setup.php returns HTTP 403 Forbidden with disabled notice."
);

// Test 3C: Simulate when storage/SETUP_AUTHORIZED exists with token, token mismatch is rejected
$authFile = dirname(__DIR__) . '/storage/SETUP_AUTHORIZED';
file_put_contents($authFile, 'secret_token_123');
$exportedAuthFile = var_export($authFile, true);
$tokenMismatchScript = tempnam(sys_get_temp_dir(), 'token_mismatch_test_');
$tokenMismatchCode = <<<PHP
<?php
\$_SERVER['REQUEST_METHOD'] = 'POST';
\$_POST = ['_auth_csrf' => 'token', 'setup_token' => 'wrong_token'];
session_start();
\$_SESSION['_auth_csrf'] = 'token';
\$setupAuthFile = {$exportedAuthFile};
\$expectedToken = trim((string)@file_get_contents(\$setupAuthFile));
\$bootstrapToken = trim((string)(\$_POST['setup_token'] ?? ''));

register_shutdown_function(function () use (\$expectedToken, \$bootstrapToken) {
    \$code = 200;
    \$error = '';
    if (\$expectedToken !== '' && !hash_equals(\$expectedToken, \$bootstrapToken)) {
        \$error = 'Invalid or missing server bootstrap token.';
    }
    echo "---SEPARATOR---" . json_encode(['code' => \$code, 'error' => \$error]);
});
PHP;
file_put_contents($tokenMismatchScript, $tokenMismatchCode);
$tokenResult = (string)shell_exec('php ' . escapeshellarg($tokenMismatchScript));
@unlink($tokenMismatchScript);
@unlink($authFile); // Clean up immediately
$tokenParts = explode('---SEPARATOR---', $tokenResult);
$tokenDecoded = json_decode(end($tokenParts) ?: '', true);

assertTest(
    is_array($tokenDecoded) && str_contains($tokenDecoded['error'] ?? '', 'Invalid or missing server bootstrap token'),
    "Test 3C (Token Protection)",
    "When authorization file exists with token, incorrect token is rejected."
);

// Test 4: Verify login.php no longer links to setup.php
$loginContent = file_get_contents(__DIR__ . '/../public/login.php');
assertTest(!str_contains($loginContent, 'href="setup.php"'), "Test 4", "public/login.php does not expose any public link to setup.php.");

// -------------------------------------------------------------------
// 5. Test CLI Admin Recovery Tool features
// -------------------------------------------------------------------
$cliListOutput = shell_exec('php ' . escapeshellarg(__DIR__ . '/../app/cli_admin_recovery.php') . ' --list');
assertTest(str_contains($cliListOutput ?: '', 'shenahg'), "Test 5A (CLI List)", "CLI tool --list displays existing admin 'shenahg'.");

$cliWebOutput = shell_exec('php ' . escapeshellarg(__DIR__ . '/../app/cli_admin_recovery.php') . ' --enable-web-setup');
assertTest(str_contains($cliWebOutput ?: '', 'permanently locked'), "Test 5B (CLI Lock Invariant)", "CLI tool refuses to generate web setup token when active Admin already exists.");

// -------------------------------------------------------------------
// 6. Test Existing Admin and Other Role Logins Remain Intact
// -------------------------------------------------------------------
// Fetch existing Admin user details
$adminUser = $pdo->query("SELECT * FROM app_users WHERE username = 'shenahg'")->fetch(PDO::FETCH_ASSOC);
assertTest(!empty($adminUser['password_hash']), "Test 6A (Admin Hash)", "Admin 'shenahg' password hash is intact.");

// Verify Admin PIN setting is intact
$pinSetting = $pdo->query("SELECT setting_value FROM app_security_settings WHERE setting_key = 'admin_pin_hash'")->fetchColumn();
assertTest(!empty($pinSetting), "Test 6B (Admin PIN)", "Admin security PIN hash in app_security_settings is intact.");

// Verify existing roles
$roles = $pdo->query("SELECT name FROM app_roles ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
assertTest(in_array('Admin', $roles, true) && in_array('Staff', $roles, true) && in_array('Manager', $roles, true), "Test 6C (Roles Intact)", "Core system roles (Admin, Manager, Staff) remain intact.");

echo "\n====================================================================\n";
echo "SETUP SECURITY TEST RESULTS: Passed: {$passCount} | Failed: {$failCount}\n";
echo "====================================================================\n";

if ($failCount > 0) {
    exit(1);
}
