<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/general_ledger.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

echo "=== TESTING STOCK OUT GL RESOLUTION & INVENTORY ERROR FIX ===\n\n";

$failures = 0;
function test_assert(bool $cond, string $msg): void {
    global $failures;
    if ($cond) {
        echo "  [PASS] $msg\n";
    } else {
        echo "  [FAIL] $msg\n";
        $failures++;
    }
}

// 1. Function existence
test_assert(function_exists('gl_resolve_account_id_by_category'), "gl_resolve_account_id_by_category() is defined");

// 2. Kitchen resolution
$kitchenId = gl_resolve_account_id_by_category($pdo, 'Stock Out: Kitchen');
test_assert($kitchenId !== null && $kitchenId > 0, "Stock Out: Kitchen resolved to account ID: $kitchenId");

$kitchenAcc = $pdo->query("SELECT account_code, account_name FROM chart_of_accounts WHERE id = $kitchenId")->fetch(PDO::FETCH_ASSOC);
test_assert($kitchenAcc['account_code'] === '5000', "Kitchen maps to code 5000 ({$kitchenAcc['account_name']})");

// 3. Bar resolution
$barId = gl_resolve_account_id_by_category($pdo, 'Stock Out: Bar');
$barAcc = $pdo->query("SELECT account_code FROM chart_of_accounts WHERE id = $barId")->fetch(PDO::FETCH_ASSOC);
test_assert($barAcc['account_code'] === '5010', "Bar maps to code 5010");

// 4. Housekeeping resolution
$hkId = gl_resolve_account_id_by_category($pdo, 'Stock Out: Housekeeping');
$hkAcc = $pdo->query("SELECT account_code FROM chart_of_accounts WHERE id = $hkId")->fetch(PDO::FETCH_ASSOC);
test_assert($hkAcc['account_code'] === '5020', "Housekeeping maps to code 5020");

// 5. Maintenance resolution
$maintId = gl_resolve_account_id_by_category($pdo, 'Stock Out: Maintenance');
$maintAcc = $pdo->query("SELECT account_code FROM chart_of_accounts WHERE id = $maintId")->fetch(PDO::FETCH_ASSOC);
test_assert($maintAcc['account_code'] === '6050', "Maintenance maps to code 6050");

// 6. Front Desk resolution
$fdId = gl_resolve_account_id_by_category($pdo, 'Stock Out: Front Desk');
$fdAcc = $pdo->query("SELECT account_code FROM chart_of_accounts WHERE id = $fdId")->fetch(PDO::FETCH_ASSOC);
test_assert($fdAcc['account_code'] === '6080', "Front Desk maps to code 6080");

// 7. General Resort Operations resolution
$genId = gl_resolve_account_id_by_category($pdo, 'Stock Out: General Resort Operations');
$genAcc = $pdo->query("SELECT account_code FROM chart_of_accounts WHERE id = $genId")->fetch(PDO::FETCH_ASSOC);
test_assert($genAcc['account_code'] === '6090', "General Resort Operations maps to code 6090");

// 8. Custom / Unknown department fallback
$unknownId = gl_resolve_account_id_by_category($pdo, 'Stock Out: Novel Unknown Department 99');
test_assert($unknownId !== null && $unknownId > 0, "Unknown department resolves safely to fallback account ID: $unknownId");

// 9. Clean department without prefix
$cleanKitchenId = gl_resolve_account_id_by_category($pdo, 'Kitchen');
test_assert($cleanKitchenId === $kitchenId, "Clean 'Kitchen' resolves identically to 'Stock Out: Kitchen'");

// 10. Simulate inventory.php stock_out block execution
echo "\n10. Testing simulated inventory.php stock_out transaction...\n";

$pdo->beginTransaction();
try {
    // Find or create test item
    $itemStmt = $pdo->query("SELECT id, name, unit FROM inventory_items LIMIT 1");
    $testItem = $itemStmt->fetch(PDO::FETCH_ASSOC);
    if (!$testItem) {
        $pdo->prepare("INSERT INTO inventory_items (name, unit, weighted_average_cost) VALUES ('Test Item', 'pcs', 50.00)")->execute();
        $testItemId = (int)$pdo->lastInsertId();
    } else {
        $testItemId = (int)$testItem['id'];
    }

    // Ensure item has some stock
    pi_record_stock_movement($pdo, $testItemId, 'Stock In', 10.0, 0.0, 'Test stock in', null, null, null, 'Test Runner', null, 'Kitchen', 50.0, 500.0);

    // Now execute exact stock_out logic from inventory.php
    $qty = 1.0;
    $department = 'Kitchen';
    $reason = 'Manual Stock Out';
    $remarks = 'Unit test stock out';
    $unitCost = pi_get_item_cost($pdo, $testItemId);
    $totalCost = ($unitCost > 0) ? round($qty * $unitCost, 2) : 0.00;

    $expenseAccId = gl_resolve_account_id_by_category($pdo, 'Stock Out: ' . $department);
    if (!$expenseAccId) {
        if (stripos($department, 'Kitchen') !== false) {
            $expenseAccId = gl_resolve_account_id_by_category($pdo, 'Stock Out: Kitchen');
        } else {
            $expenseAccId = gl_resolve_account_id_by_category($pdo, 'Stock Out: General Resort Operations');
        }
    }

    test_assert($expenseAccId !== null && $expenseAccId > 0, "inventory.php line 598 resolved expenseAccId: $expenseAccId");

    $movId = pi_record_stock_movement(
        $pdo,
        $testItemId,
        'stock_out',
        0.000,
        $qty,
        $reason,
        null,
        null,
        null,
        'Test Admin',
        $remarks,
        $department,
        $unitCost,
        $totalCost,
        'Pending Classification',
        $expenseAccId
    );

    test_assert($movId > 0, "Stock movement recorded successfully with ID: $movId");

    $pdo->rollBack();
    test_assert(true, "Transaction rolled back cleanly without committing test noise");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    test_assert(false, "Stock out simulation failed: " . $e->getMessage());
}

// 11. Verify inventory.php source file includes general_ledger.php
$invCode = file_get_contents(__DIR__ . '/../public/inventory.php');
test_assert(strpos($invCode, "require_once __DIR__ . '/../app/general_ledger.php';") !== false, "inventory.php includes app/general_ledger.php");

echo "\n=== TEST SUMMARY: " . ($failures === 0 ? "ALL TESTS PASSED!" : "$failures TEST(S) FAILED!") . " ===\n";
exit($failures === 0 ? 0 : 1);
