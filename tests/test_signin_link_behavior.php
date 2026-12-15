<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Test Suite: "Go to Sign In" Link Navigation & Session Cleanliness
 *
 * Verifies:
 * 1. Setup Locked page does NOT render the #errorModal or "Fix Input" dialog.
 * 2. Setup page clears any active session identity via auth_clear_identity().
 * 3. Following "Go to Sign In" to login.php renders the normal login form (HTTP 200).
 * 4. No account is automatically logged in upon navigating from setup.php to login.php.
 * 5. Setup security protections (HTTP 403 Forbidden on setup.php) remain intact.
 */

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';

echo "====================================================================\n";
echo "  KATUNGGAN ACCOUNTING - GO TO SIGN IN LINK VERIFICATION SUITE       \n";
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
// 1. Verify Setup Locked Page HTML Content
// -------------------------------------------------------------------
$setupPath = realpath(__DIR__ . '/../public/setup.php');

$runnerScript = tempnam(sys_get_temp_dir(), 'test_setup_html_');
$testCode = <<<PHP
<?php
\$_SERVER['REQUEST_METHOD'] = 'GET';
session_start();
// Simulate a pre-existing authenticated session (e.g. Admin was logged in)
\$_SESSION['auth_user_id'] = 1;
\$_SESSION['user_id'] = 1;
\$_SESSION['user_name'] = 'Shenah Gayonoche';
\$_SESSION['user_role'] = 'Admin';
\$_SESSION['role_id'] = 1;

ob_start();
require '{$setupPath}';
\$output = ob_get_clean();
\$code = http_response_code() ?: 200;
echo json_encode([
    'code' => \$code,
    'output' => \$output,
    'session_after_setup' => \$_SESSION
]);
PHP;
file_put_contents($runnerScript, $testCode);
$resJson = shell_exec('php ' . escapeshellarg($runnerScript));
@unlink($runnerScript);

$res = json_decode($resJson ?: '', true);

assertTest(is_array($res) && $res['code'] === 403, "Test 1A", "setup.php returns HTTP 403 Forbidden when Admin exists.");
assertTest(is_array($res) && str_contains($res['output'], 'Setup Locked'), "Test 1B", "setup.php renders Setup Locked heading.");
assertTest(is_array($res) && str_contains($res['output'], 'href="login.php"'), "Test 1C", "setup.php contains 'Go to Sign In' link pointing to login.php.");
assertTest(is_array($res) && !str_contains($res['output'], 'Fix Input'), "Test 1D", "setup.php does NOT render 'Fix Input' modal button when locked.");
assertTest(is_array($res) && !str_contains($res['output'], 'id="errorModal"'), "Test 1E", "setup.php does NOT render errorModal in the DOM when locked.");

// -------------------------------------------------------------------
// 2. Verify Session Identity is Cleared on Setup Page
// -------------------------------------------------------------------
$sessionAfter = $res['session_after_setup'] ?? [];
assertTest(
    empty($sessionAfter['auth_user_id']) && empty($sessionAfter['user_id']) && empty($sessionAfter['user_role']),
    "Test 2",
    "Visiting setup.php completely clears any pre-existing authenticated session identity."
);

// -------------------------------------------------------------------
// 3. Verify Navigation to login.php after setup.php opens normal login page
// -------------------------------------------------------------------
$loginPath = realpath(__DIR__ . '/../public/login.php');

$loginRunnerScript = tempnam(sys_get_temp_dir(), 'test_login_nav_');
$serializedSession = escapeshellarg(json_encode($sessionAfter));

$loginTestCode = <<<PHP
<?php
\$_SERVER['REQUEST_METHOD'] = 'GET';
session_start();
\$_SESSION = json_decode({$serializedSession}, true) ?: [];

ob_start();
require '{$loginPath}';
\$output = ob_get_clean();
\$code = http_response_code() ?: 200;
echo json_encode([
    'code' => \$code,
    'output' => \$output,
    'headers' => headers_list(),
    'session_after_login' => \$_SESSION
]);
PHP;
file_put_contents($loginRunnerScript, $loginTestCode);
$loginResJson = shell_exec('php ' . escapeshellarg($loginRunnerScript));
@unlink($loginRunnerScript);

$loginRes = json_decode($loginResJson ?: '', true);

assertTest(is_array($loginRes) && $loginRes['code'] === 200, "Test 3A", "login.php returns HTTP 200 OK after navigating from setup.php.");
assertTest(is_array($loginRes) && str_contains($loginRes['output'], 'Login to your account'), "Test 3B", "login.php displays normal 'Login to your account' page.");
assertTest(is_array($loginRes) && str_contains($loginRes['output'], 'id="username"'), "Test 3C", "login.php contains Username input field.");
assertTest(is_array($loginRes) && str_contains($loginRes['output'], 'id="password"'), "Test 3D", "login.php contains Password input field.");
assertTest(is_array($loginRes) && !str_contains($loginRes['output'], 'Fix Input'), "Test 3E", "login.php does NOT contain 'Fix Input'.");

// Verify no auto-redirect header was issued
$headers = $loginRes['headers'] ?? [];
$hasLocationHeader = false;
foreach ($headers as $h) {
    if (stripos($h, 'Location:') === 0) {
        $hasLocationHeader = true;
    }
}
assertTest(!$hasLocationHeader, "Test 4A", "login.php did NOT redirect to index.php or any other page.");

// Verify no user was logged in
$sessionAfterLogin = $loginRes['session_after_login'] ?? [];
assertTest(empty($sessionAfterLogin['auth_user_id']), "Test 4B", "Zero accounts automatically logged in.");

// -------------------------------------------------------------------
// 5. Verify CSS definitions for .auth-popup-overlay
// -------------------------------------------------------------------
$authCss = file_get_contents(__DIR__ . '/../public/css/auth.css');
assertTest(
    str_contains($authCss, '.auth-popup-overlay') && str_contains($authCss, 'display: none'),
    "Test 5A",
    "css/auth.css defines .auth-popup-overlay with display: none."
);
assertTest(
    str_contains($authCss, '.auth-popup-overlay.show') && str_contains($authCss, 'display: flex'),
    "Test 5B",
    "css/auth.css defines .auth-popup-overlay.show with display: flex."
);

echo "\n====================================================================\n";
echo "GO TO SIGN IN TEST RESULTS: Passed: {$passCount} | Failed: {$failCount}\n";
echo "====================================================================\n";

if ($failCount > 0) {
    exit(1);
}
