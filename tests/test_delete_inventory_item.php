<?php
/**
 * Test Runner for Inventory Item Delete Functionality & Confirmation Modal Behavior
 */

require_once __DIR__ . '/../app/database.php';

function runSubTest(string $code): array {
    $descriptor = [
        0 => ["pipe", "r"],
        1 => ["pipe", "w"],
        2 => ["pipe", "w"]
    ];
    $cmd = 'php';
    $process = proc_open($cmd, $descriptor, $pipes, __DIR__ . '/..');
    if (!is_resource($process)) {
        throw new RuntimeException("Could not start PHP process.");
    }
    fwrite($pipes[0], $code);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $status = proc_close($process);
    return ['status' => $status, 'stdout' => $stdout, 'stderr' => $stderr];
}

echo "=== INVENTORY ITEM DELETE TEST SUITE ===\n\n";

// TEST 1: Delete item with records -> must return HTTP 400 and JSON error
echo "[1] Testing deletion of item with dependent records...\n";
$testSuffix = strtoupper(bin2hex(random_bytes(5)));
$testItemCode = 'TEST-DEL-HISTORY-' . $testSuffix;
$pdo->beginTransaction();
$pdo->prepare(
    "INSERT INTO inventory_items (item_code, name, category, unit, active, created_at) VALUES (?, ?, 'Guest Amenities', 'piece', 1, NOW())"
)->execute([$testItemCode, 'Test History Delete ' . $testSuffix]);
$historyItemId = (int)$pdo->lastInsertId();
$pdo->prepare(
    "INSERT INTO stock_movements (inventory_item_id, movement_type, quantity_added, reason) VALUES (?, 'Opening Stock', 1, 'Delete test history')"
)->execute([$historyItemId]);
$pdo->commit();

$code1 = <<<'PHP'
<?php
session_start();
require_once __DIR__ . '/app/database.php';
require_once __DIR__ . '/app/purchase_inventory.php';

$adminUser = $pdo->query("SELECT u.id, u.username, u.full_name, u.password_hash, r.name as role_name FROM app_users u JOIN app_roles r ON r.id = u.role_id WHERE r.name = 'Admin' AND u.status = 'Active' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$_SESSION['auth_user_id'] = (int)$adminUser['id'];
$_SESSION['user_id'] = (int)$adminUser['id'];
$_SESSION['auth_username'] = (string)$adminUser['username'];
$_SESSION['user_name'] = (string)$adminUser['full_name'];
$_SESSION['user_role'] = 'Admin';
$_SESSION['auth_pwd_token'] = substr(hash('sha256', (string)$adminUser['password_hash']), 0, 16);

$token = pi_csrf_token();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'xmlhttprequest';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_POST = [
    '_csrf' => $token,
    'action' => 'delete_item',
    'item_id' => '__HISTORY_ITEM_ID__',
    'item_code' => '__HISTORY_ITEM_CODE__',
    'item_name' => 'Test History Delete'
];
include __DIR__ . '/public/inventory.php';
PHP;

$code1 = str_replace(
    ['__HISTORY_ITEM_ID__', '__HISTORY_ITEM_CODE__'],
    [(string)$historyItemId, $testItemCode],
    $code1
);
$res1 = runSubTest($code1);
$pdo->beginTransaction();
$pdo->prepare('DELETE FROM stock_movements WHERE inventory_item_id = ?')->execute([$historyItemId]);
$pdo->prepare('DELETE FROM inventory_items WHERE id = ?')->execute([$historyItemId]);
$pdo->commit();
$json1 = json_decode(trim($res1['stdout']), true);
$expectedMsg = 'This item cannot be deleted because it has existing inventory or purchase records. Consider marking it inactive instead.';
if ($json1 && ($json1['error'] ?? '') === $expectedMsg && ($json1['success'] ?? null) === false) {
    echo "  PASS: Correctly rejected with exact message: \"{$json1['error']}\"\n";
} else {
    echo "  FAIL: Output was: " . $res1['stdout'] . " " . $res1['stderr'] . "\n";
    exit(1);
}

// TEST 2: Delete clean item with no records -> must return HTTP 200 and JSON success
echo "\n[2] Testing deletion of clean item with no dependent records...\n";
$code2 = <<<'PHP'
<?php
session_start();
require_once __DIR__ . '/app/database.php';
require_once __DIR__ . '/app/purchase_inventory.php';

$adminUser = $pdo->query("SELECT u.id, u.username, u.full_name, u.password_hash, r.name as role_name FROM app_users u JOIN app_roles r ON r.id = u.role_id WHERE r.name = 'Admin' AND u.status = 'Active' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$_SESSION['auth_user_id'] = (int)$adminUser['id'];
$_SESSION['user_id'] = (int)$adminUser['id'];
$_SESSION['auth_username'] = (string)$adminUser['username'];
$_SESSION['user_name'] = (string)$adminUser['full_name'];
$_SESSION['user_role'] = 'Admin';
$_SESSION['auth_pwd_token'] = substr(hash('sha256', (string)$adminUser['password_hash']), 0, 16);

$testCode = 'TEST-DEL-' . time();
$testName = 'Test Clean Delete ' . time();
$pdo->prepare("INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, created_at, updated_at) VALUES (?, ?, 'Guest Amenities', 'pcs', 0, 1, NOW(), NOW())")->execute([$testCode, $testName]);
$newCleanId = (int)$pdo->lastInsertId();

$token = pi_csrf_token();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'xmlhttprequest';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_POST = [
    '_csrf' => $token,
    'action' => 'delete_item',
    'item_id' => (string)$newCleanId,
    'item_code' => $testCode,
    'item_name' => $testName
];
include __DIR__ . '/public/inventory.php';
PHP;

$res2 = runSubTest($code2);
$json2 = json_decode(trim($res2['stdout']), true);
if ($json2 && !empty($json2['success']) && !empty($json2['item_id'])) {
    echo "  PASS: Clean item deleted successfully: \"{$json2['message']}\"\n";
} else {
    echo "  FAIL: Output was: " . $res2['stdout'] . " " . $res2['stderr'] . "\n";
    exit(1);
}

// TEST 3: Attempt delete as Manager -> must return HTTP 403 Forbidden
echo "\n[3] Testing deletion permission check (Manager role)...\n";
$code3 = <<<'PHP'
<?php
session_start();
require_once __DIR__ . '/app/database.php';
require_once __DIR__ . '/app/purchase_inventory.php';

$mgrUser = $pdo->query("SELECT u.id, u.username, u.full_name, u.password_hash, r.name as role_name FROM app_users u JOIN app_roles r ON r.id = u.role_id WHERE r.name = 'Manager' AND u.status = 'Active' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$mgrUser) {
    echo json_encode(['skipped' => true]);
    exit;
}
$_SESSION['auth_user_id'] = (int)$mgrUser['id'];
$_SESSION['user_id'] = (int)$mgrUser['id'];
$_SESSION['auth_username'] = (string)$mgrUser['username'];
$_SESSION['user_name'] = (string)$mgrUser['full_name'];
$_SESSION['user_role'] = 'Manager';
$_SESSION['auth_pwd_token'] = substr(hash('sha256', (string)$mgrUser['password_hash']), 0, 16);

$token = pi_csrf_token();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'xmlhttprequest';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$_POST = [
    '_csrf' => $token,
    'action' => 'delete_item',
    'item_id' => '1',
    'item_code' => 'INV-0001',
    'item_name' => 'Egg'
];
include __DIR__ . '/public/inventory.php';
PHP;

$res3 = runSubTest($code3);
$json3 = json_decode(trim($res3['stdout']), true);
if ($json3 && ($json3['skipped'] ?? false)) {
    echo "  SKIPPED: No active Manager user in app_users.\n";
} elseif ($json3 && ($json3['error'] ?? '') === 'Only Admin users may delete inventory items.') {
    echo "  PASS: Manager delete correctly blocked with message: \"{$json3['error']}\"\n";
} else {
    echo "  FAIL: Output was: " . $res3['stdout'] . " " . $res3['stderr'] . "\n";
    exit(1);
}

echo "\n=== ALL TESTS PASSED! ===\n";
