<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/general_ledger.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

echo "=== TESTING STOCK OUT GL EXEMPTION & INVENTORY ERROR FIX ===\n\n";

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

    // Record a stock-out movement without assigning it a journal entry.
    $qty = 1.0;
    $department = 'Kitchen';
    $reason = 'Manual Stock Out';
    $remarks = 'Unit test stock out';
    $unitCost = pi_get_item_cost($pdo, $testItemId);
    $totalCost = ($unitCost > 0) ? round($qty * $unitCost, 2) : 0.00;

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
        'Exempt'
    );

    test_assert($movId > 0, "Stock movement recorded successfully with ID: $movId");
    $movementStmt = $pdo->prepare("SELECT gl_status, journal_entry_id FROM stock_movements WHERE id = ?");
    $movementStmt->execute([$movId]);
    $movement = $movementStmt->fetch(PDO::FETCH_ASSOC);
    $journalCountStmt = $pdo->prepare("SELECT COUNT(*) FROM journal_entries WHERE source_table = 'stock_movements' AND source_id = ?");
    $journalCountStmt->execute([$movId]);
    test_assert(
        $movement['gl_status'] === 'Exempt'
        && $movement['journal_entry_id'] === null
        && (int)$journalCountStmt->fetchColumn() === 0,
        "Stock-out movement is saved without a journal entry"
    );
    $autoPostResult = gl_auto_post_stock_movement($pdo, $movId, [
        'id' => 1,
        'username' => 'testadmin',
        'name' => 'Test Admin',
        'role' => 'Admin',
        'role_id' => 1,
    ]);
    test_assert($autoPostResult === null, "Legacy automatic stock-out posting is disabled");

    $draftBlocked = false;
    try {
        gl_create_source_draft($pdo, 'stock_movements', $movId, date('Y-m-d'), 'Test stock out', [
            'id' => 1,
            'username' => 'testadmin',
            'name' => 'Test Admin',
            'role' => 'Admin',
            'role_id' => 1,
        ]);
    } catch (RuntimeException $e) {
        $draftBlocked = true;
    }
    test_assert($draftBlocked, "Stock-out movements cannot create Journal Entry drafts");

    $journalCountStmt->execute([$movId]);
    test_assert((int)$journalCountStmt->fetchColumn() === 0, "No journal entry is created by legacy stock-out posting helpers");

    $pdo->rollBack();
    test_assert(true, "Transaction rolled back cleanly without committing test noise");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    test_assert(false, "Stock out simulation failed: " . $e->getMessage());
}

// 11. Verify the manual stock-out action does not invoke General Ledger posting.
$invCode = file_get_contents(__DIR__ . '/../public/inventory.php');
$stockOutStart = strpos($invCode, "if (\$action === 'stock_out')");
$stockOutEnd = strpos($invCode, "if (\$action === 'classify_stock_out')", $stockOutStart);
$stockOutCode = ($stockOutStart !== false && $stockOutEnd !== false)
    ? substr($invCode, $stockOutStart, $stockOutEnd - $stockOutStart)
    : '';
test_assert(
    $stockOutCode !== ''
    && strpos($stockOutCode, "'Exempt'") !== false
    && strpos($stockOutCode, 'gl_auto_post_stock_movement') === false
    && strpos($stockOutCode, 'gl_create_source_draft') === false,
    "inventory.php stock-out path records an exempt movement without creating a journal entry"
);

$ledgerCode = file_get_contents(__DIR__ . '/../public/general_ledger.php');
test_assert(
    strpos($ledgerCode, "stock_out.movement_type IN ('Stock Out', 'stock_out')") !== false
    && strpos($ledgerCode, "stock_out_entry.source_table = 'stock_movements'") !== false,
    "Journal Entries page and export omit stock-out entries and their reversals"
);

$dashboardCode = file_get_contents(__DIR__ . '/../public/index.php');
$stockMovementTypes = [
    "'Opening Stock'", "'Stock In'", "'Purchase Receipt'", "'purchase_received'",
    "'Positive Adjustment'", "'Correction: Stock In'", "'Stock Out'", "'stock_out'",
    "'Negative Adjustment'", "'Correction: Stock Out'", "'Reversal'"
];
$dashboardUsesInventoryMovementTypes = true;
foreach ($stockMovementTypes as $movementType) {
    if (strpos($dashboardCode, $movementType) === false) {
        $dashboardUsesInventoryMovementTypes = false;
        break;
    }
}
test_assert($dashboardUsesInventoryMovementTypes, "Dashboard low-stock calculation includes the inventory movement types");

echo "\n=== TEST SUMMARY: " . ($failures === 0 ? "ALL TESTS PASSED!" : "$failures TEST(S) FAILED!") . " ===\n";
exit($failures === 0 ? 0 : 1);
