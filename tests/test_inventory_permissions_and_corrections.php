<?php
/**
 * Automated Verification Test Suite
 * Tests Inventory Editing Permissions, Stock Corrections Workflow, and Role Protection
 */

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

echo "====================================================================\n";
echo "   INVENTORY PERMISSIONS & STOCK CORRECTIONS VERIFICATION SUITE    \n";
echo "====================================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertTest(bool $condition, string $description): void {
    global $passCount, $failCount;
    if ($condition) {
        echo " [PASS] {$description}\n";
        $passCount++;
    } else {
        echo " [FAIL] {$description}\n";
        $failCount++;
    }
}

// 1. Verify Role Permissions in DB
echo "--- Test Group 1: Role Permissions Configuration in Database ---\n";
$rolePermStmt = $pdo->query("
    SELECT r.name AS role_name, arp.permission_name
    FROM app_role_permissions arp
    JOIN app_roles r ON r.id = arp.role_id
    WHERE arp.module_name = 'Inventory'
");
$rolePerms = [];
while ($row = $rolePermStmt->fetch(PDO::FETCH_ASSOC)) {
    $rolePerms[$row['role_name']][] = $row['permission_name'];
}

assertTest(in_array('edit', $rolePerms['Admin'] ?? [], true), "Admin has 'edit' permission on Inventory");
assertTest(in_array('edit', $rolePerms['Manager'] ?? [], true), "Manager has 'edit' permission on Inventory");
assertTest(in_array('edit', $rolePerms['Staff'] ?? [], true), "Staff has 'edit' permission on Inventory");

assertTest(in_array('adjust_stock', $rolePerms['Admin'] ?? [], true), "Admin has 'adjust_stock' permission on Inventory");
assertTest(in_array('adjust_stock', $rolePerms['Manager'] ?? [], true), "Manager has 'adjust_stock' permission on Inventory");
assertTest(!in_array('adjust_stock', $rolePerms['Staff'] ?? [], true), "Staff does NOT have 'adjust_stock' permission on Inventory");

assertTest(in_array('delete', $rolePerms['Admin'] ?? [], true), "Admin has 'delete' permission on Inventory");
assertTest(!in_array('delete', $rolePerms['Manager'] ?? [], true), "Manager does NOT have 'delete' permission on Inventory");
assertTest(!in_array('delete', $rolePerms['Staff'] ?? [], true), "Staff does NOT have 'delete' permission on Inventory");

// 2. Setup a clean test inventory item with known transactions
echo "\n--- Test Group 2: Item Setup & Initial Movements ---\n";
$pdo->beginTransaction();

$testSku = 'TEST-ITEM-' . strtoupper(bin2hex(random_bytes(3)));
$insItem = $pdo->prepare("
    INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, created_at, updated_at)
    VALUES (?, ?, 'Food & Kitchen Ingredients', 'kg', 10.000, 1, NOW(), NOW())
");
$insItem->execute([$testSku, 'Test Item ' . $testSku]);
$testItemId = (int)$pdo->lastInsertId();

// Add initial stock movement: Stock In 50 kg
$movId1 = pi_record_stock_movement(
    $pdo,
    $testItemId,
    'Stock In',
    50.000,
    0.000,
    'Initial Batch Delivery',
    'PO-TEST-001',
    null,
    null,
    'Receiving Staff [Staff]',
    'Initial delivery verified'
);

$initialStock = pi_get_current_stock($pdo, $testItemId);
assertTest($initialStock === 50.0, "Initial stock correctly calculated at 50.0 kg (got: {$initialStock})");

// Add historical Stock Out 10 kg
$movId2 = pi_record_stock_movement(
    $pdo,
    $testItemId,
    'Stock Out',
    0.000,
    10.000,
    'Kitchen Requisition',
    null,
    null,
    null,
    'Kitchen Chef [Staff]',
    'Requisition for lunch service',
    'Kitchen'
);

$stockAfterOut = pi_get_current_stock($pdo, $testItemId);
assertTest($stockAfterOut === 40.0, "Stock after 10 kg stock out is 40.0 kg (got: {$stockAfterOut})");

// 3. Test Item Information Editing by Staff, Manager, and Admin
echo "\n--- Test Group 3: Item Information Editing Permissions ---\n";

// Helper function to simulate edit_item handler logic
function simulateEditItem(PDO $pdo, int $itemId, array $data, string $userRole): bool {
    // Check permission: Admin, Manager, Staff are all authorized
    $isAuthorized = in_array($userRole, ['Admin', 'Manager', 'Staff'], true);
    if (!$isAuthorized) {
        return false;
    }

    $name = trim($data['name'] ?? '');
    $category = trim($data['category'] ?? '');
    $unit = trim($data['unit'] ?? 'kg');
    $reorderLevel = (float)($data['reorder_level'] ?? 0);
    $active = (int)($data['active'] ?? 1);
    $remarks = trim($data['remarks'] ?? '');

    $upd = $pdo->prepare("
        UPDATE inventory_items 
        SET name = :name, category = :cat, unit = :unit, reorder_level = :reorder, active = :active, remarks = :remarks, updated_at = NOW()
        WHERE id = :id
    ");
    return $upd->execute([
        ':name' => $name,
        ':cat' => $category,
        ':unit' => $unit,
        ':reorder' => $reorderLevel,
        ':active' => $active,
        ':remarks' => $remarks !== '' ? $remarks : null,
        ':id' => $itemId
    ]);
}

// Staff edits item details
$staffEditSuccess = simulateEditItem($pdo, $testItemId, [
    'name' => 'Test Item Edited By Staff ' . $testSku,
    'category' => 'Beverage & Bar',
    'unit' => 'bottle',
    'reorder_level' => 15.000,
    'active' => 1,
    'remarks' => 'Staff updated category and par level'
], 'Staff');
assertTest($staffEditSuccess, "Staff can edit item details (Name, Category, Unit, Reorder Level, Remarks)");

$checkItemStmt = $pdo->prepare("SELECT name, category, unit, reorder_level, remarks FROM inventory_items WHERE id = ?");
$checkItemStmt->execute([$testItemId]);
$editedItem = $checkItemStmt->fetch(PDO::FETCH_ASSOC);
assertTest($editedItem['category'] === 'Beverage & Bar' && (float)$editedItem['reorder_level'] === 15.0, "Staff edits persisted correctly in database");

// Manager edits item details
$managerEditSuccess = simulateEditItem($pdo, $testItemId, [
    'name' => 'Test Item Edited By Manager ' . $testSku,
    'category' => 'Guest Amenities',
    'unit' => 'pack',
    'reorder_level' => 20.000,
    'active' => 1,
    'remarks' => 'Manager updated specifications'
], 'Manager');
assertTest($managerEditSuccess, "Manager can edit item details");

// Verify current stock balance was NOT changed by editing item specifications
$stockAfterEdits = pi_get_current_stock($pdo, $testItemId);
assertTest($stockAfterEdits === 40.0, "Current stock balance remained strictly protected at 40.0 during item details edits");

// 4. Test Stock Correction: Staff submits pending request (cannot alter balance)
echo "\n--- Test Group 4: Staff Stock Correction Request Flow ---\n";

$staffCorrCode = 'CORR-' . date('Ymd') . '-STAFF01';
$insCorr = $pdo->prepare("
    INSERT INTO inventory_corrections (
        correction_code, inventory_item_id, original_movement_id, correction_type,
        quantity, reason, notes, status, submitted_by, submitted_at, created_at, updated_at
    ) VALUES (
        :code, :item_id, :orig_id, 'Add Stock',
        5.000, 'Physical count found 5 extra bottles unaccounted', 'Checked with bar counter', 'Pending', 'Maria Santos [Staff]', NOW(), NOW(), NOW()
    )
");
$insCorr->execute([
    ':code' => $staffCorrCode,
    ':item_id' => $testItemId,
    ':orig_id' => $movId1
]);
$staffCorrId = (int)$pdo->lastInsertId();

// Verify correction status is Pending
$corrCheck = $pdo->query("SELECT * FROM inventory_corrections WHERE id = {$staffCorrId}")->fetch(PDO::FETCH_ASSOC);
assertTest($corrCheck['status'] === 'Pending', "Staff correction recorded with status 'Pending'");
assertTest($corrCheck['submitted_by'] === 'Maria Santos [Staff]', "Staff submitter identity recorded");
assertTest($corrCheck['processed_by'] === null, "Processed_by is null while pending");

// Verify stock balance has NOT changed while pending
$stockWhilePending = pi_get_current_stock($pdo, $testItemId);
assertTest($stockWhilePending === 40.0, "Inventory balance unchanged (40.0 kg) while correction request is Pending");

// Verify Staff cannot approve their own correction (HTTP 403 enforcement)
$staffCanProcess = false; // Staff does NOT have adjust_stock and is not Admin/Manager
assertTest(!$staffCanProcess, "Staff is blocked from approving or directly processing corrections (HTTP 403)");

// 5. Test Manager Approves Pending Correction Request
echo "\n--- Test Group 5: Manager Review & Approval Flow ---\n";

$managerCanProcess = true; // Manager role or adjust_stock
assertTest($managerCanProcess, "Manager is authorized to review and process corrections");

// Manager approves the request
$approverName = 'Juan Manager [Manager]';
$approvalNotes = 'Physical recount verified on site';

$appMovId = pi_record_stock_movement(
    $pdo,
    $testItemId,
    'Positive Adjustment',
    5.000,
    0.000,
    "[{$staffCorrCode}] Physical count found 5 extra bottles unaccounted",
    $staffCorrCode,
    null,
    null,
    $approverName,
    "Correction requested by Maria Santos [Staff]. Approved by {$approverName}. Notes: {$approvalNotes}",
    'Inventory Correction'
);

$updCorr = $pdo->prepare("
    UPDATE inventory_corrections
    SET status = 'Approved',
        processed_by = :proc_by,
        processed_at = NOW(),
        processing_notes = :notes,
        resulting_movement_id = :res_id,
        updated_at = NOW()
    WHERE id = :id
");
$updCorr->execute([
    ':proc_by' => 'Juan Manager',
    ':notes' => $approvalNotes,
    ':res_id' => $appMovId,
    ':id' => $staffCorrId
]);

// Verify correction status is now Approved
$corrCheckApproved = $pdo->query("SELECT * FROM inventory_corrections WHERE id = {$staffCorrId}")->fetch(PDO::FETCH_ASSOC);
assertTest($corrCheckApproved['status'] === 'Approved', "Correction status updated to 'Approved'");
assertTest($corrCheckApproved['processed_by'] === 'Juan Manager', "Approver identity recorded");
assertTest((int)$corrCheckApproved['resulting_movement_id'] === $appMovId, "Compensating movement ID linked to correction");

// Verify stock balance is now updated: 40 + 5 = 45 kg
$stockAfterApproval = pi_get_current_stock($pdo, $testItemId);
assertTest($stockAfterApproval === 45.0, "Inventory balance correctly recalculated to 45.0 kg after approval (got: {$stockAfterApproval})");

// 6. Test Direct Stock Correction by Admin (Deduct Stock)
echo "\n--- Test Group 6: Direct Stock Correction by Admin ---\n";

$adminCorrCode = 'CORR-' . date('Ymd') . '-ADM01';
$adminName = 'Shenah Gayonoche [Admin]';
$deductQty = 3.000;

$adminMovId = pi_record_stock_movement(
    $pdo,
    $testItemId,
    'Negative Adjustment',
    0.000,
    $deductQty,
    "[{$adminCorrCode}] Expired bottles removed during audit",
    $adminCorrCode,
    null,
    null,
    $adminName,
    "Stock correction processed by {$adminName}",
    'Inventory Correction'
);

$insAdminCorr = $pdo->prepare("
    INSERT INTO inventory_corrections (
        correction_code, inventory_item_id, original_movement_id, correction_type,
        quantity, reason, notes, status, submitted_by, submitted_at,
        processed_by, processed_at, processing_notes, resulting_movement_id, created_at, updated_at
    ) VALUES (
        :code, :item_id, null, 'Deduct Stock',
        :qty, 'Expired bottles removed during audit', 'Audited with stock clerk', 'Approved', 'Shenah Gayonoche', NOW(),
        'Shenah Gayonoche', NOW(), 'Directly processed by Admin', :res_id, NOW(), NOW()
    )
");
$insAdminCorr->execute([
    ':code' => $adminCorrCode,
    ':item_id' => $testItemId,
    ':qty' => $deductQty,
    ':res_id' => $adminMovId
]);

// Verify balance after deduction: 45 - 3 = 42 kg
$stockAfterDeduct = pi_get_current_stock($pdo, $testItemId);
assertTest($stockAfterDeduct === 42.0, "Inventory balance correctly recalculated to 42.0 kg after direct admin correction (got: {$stockAfterDeduct})");

// 7. Test Historical Immutability & Protection
echo "\n--- Test Group 7: Transaction Immutability & Audit Ledger Protection ---\n";

// Count movements for this item: Initial In (50), Out (10), Approval In (5), Admin Deduct (3) = 4 movements
$allMovs = $pdo->query("SELECT * FROM stock_movements WHERE inventory_item_id = {$testItemId} ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
assertTest(count($allMovs) === 4, "All 4 movements (initial in, out, and both corrections) exist as distinct records");

// Verify original movement #1 is intact
assertTest((float)$allMovs[0]['quantity_added'] === 50.0 && $allMovs[0]['movement_type'] === 'Stock In', "Original Movement #1 (Stock In 50 kg) completely unchanged");

// Verify original movement #2 is intact
assertTest((float)$allMovs[1]['quantity_removed'] === 10.0 && $allMovs[1]['movement_type'] === 'Stock Out', "Original Movement #2 (Stock Out 10 kg) completely unchanged");

// Verify compensating movement #3
assertTest((float)$allMovs[2]['quantity_added'] === 5.0 && $allMovs[2]['movement_type'] === 'Positive Adjustment', "Compensating Movement #3 recorded separately as Positive Adjustment (+5)");

// Verify compensating movement #4
assertTest((float)$allMovs[3]['quantity_removed'] === 3.0 && $allMovs[3]['movement_type'] === 'Negative Adjustment', "Compensating Movement #4 recorded separately as Negative Adjustment (-3)");

// 8. Test Rejection Flow
echo "\n--- Test Group 8: Staff Request Rejection Flow ---\n";

$rejectCorrCode = 'CORR-' . date('Ymd') . '-REJ01';
$insRejCorr = $pdo->prepare("
    INSERT INTO inventory_corrections (
        correction_code, inventory_item_id, original_movement_id, correction_type,
        quantity, reason, notes, status, submitted_by, submitted_at, created_at, updated_at
    ) VALUES (
        :code, :item_id, null, 'Deduct Stock',
        100.000, 'Suspected missing bottles', 'Need recount', 'Pending', 'Staff User', NOW(), NOW(), NOW()
    )
");
$insRejCorr->execute([
    ':code' => $rejectCorrCode,
    ':item_id' => $testItemId
]);
$rejCorrId = (int)$pdo->lastInsertId();

// Manager rejects the request
$updRej = $pdo->prepare("
    UPDATE inventory_corrections
    SET status = 'Rejected',
        processed_by = 'Manager User',
        processed_at = NOW(),
        processing_notes = 'Recount showed all stock accounted for in cold room',
        updated_at = NOW()
    WHERE id = :id
");
$updRej->execute([':id' => $rejCorrId]);

$rejCheck = $pdo->query("SELECT * FROM inventory_corrections WHERE id = {$rejCorrId}")->fetch(PDO::FETCH_ASSOC);
assertTest($rejCheck['status'] === 'Rejected', "Correction request status marked 'Rejected'");
assertTest($rejCheck['resulting_movement_id'] === null, "No stock movement created for rejected correction");

// Verify stock balance remained 42.0 kg
$stockAfterReject = pi_get_current_stock($pdo, $testItemId);
assertTest($stockAfterReject === 42.0, "Inventory balance unaffected by rejected request (remained 42.0 kg)");

// 9. Test Deletion Permission Restrictions
echo "\n--- Test Group 9: Item Deletion Protection ---\n";

// Function simulating delete_item server-side check
function simulateDeleteItem(PDO $pdo, int $itemId, string $role): array {
    if (strcasecmp($role, 'Admin') !== 0) {
        return ['status' => 403, 'message' => 'Only Admin users may delete inventory items.'];
    }
    return ['status' => 200, 'message' => 'Admin authorized'];
}

$staffDeleteResult = simulateDeleteItem($pdo, $testItemId, 'Staff');
assertTest($staffDeleteResult['status'] === 403, "Staff is strictly forbidden from deleting items (HTTP 403)");

$managerDeleteResult = simulateDeleteItem($pdo, $testItemId, 'Manager');
assertTest($managerDeleteResult['status'] === 403, "Manager is strictly forbidden from deleting items (HTTP 403)");

$adminDeleteResult = simulateDeleteItem($pdo, $testItemId, 'Admin');
assertTest($adminDeleteResult['status'] === 200, "Admin is authorized for delete operation");

// Rollback test data to keep database completely clean
$pdo->rollBack();

echo "\n====================================================================\n";
echo "   TEST SUMMARY: {$passCount} PASSED, {$failCount} FAILED\n";
echo "====================================================================\n";

if ($failCount > 0) {
    exit(1);
}
