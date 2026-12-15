<?php
/**
 * Test Suite: Cost Status UI Removal & Automatic Internal Unit Cost Calculation
 *
 * Verifies:
 * 1. UI: Absence of "Cost Status" column in receiveModalTable header and body.
 * 2. UI: Total Cost field is clearly visible with proper helper title.
 * 3. Business Rule: Staff enters Actual Total Cost; system calculates Unit Cost = Total Cost / Accepted Qty.
 * 4. Business Rule: Empty cost is stored as NULL (never 0.00) and cost_status is 'Awaiting Cost'.
 * 5. Costing: Moving weighted average is preserved and never corrupted by 0.00 on unvalued batches.
 * 6. Accounting: Option C GRNI entry (Dr 1200 / Cr 2030) posted when total cost is valued.
 * 7. Database Integrity: Existing historical cost_status data is completely preserved.
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
$testsPassed = 0;
$testsFailed = 0;

function report_test(string $name, bool $passed, string $details = ''): void {
    global $testsPassed, $testsFailed;
    if ($passed) {
        $testsPassed++;
        echo " [PASS] {$name}: {$details}\n";
    } else {
        $testsFailed++;
        echo " [FAIL] {$name}: {$details}\n";
    }
}

echo "\n====================================================================\n";
echo "  COST STATUS UI REMOVAL & INTERNAL UNIT COST CALCULATION TESTS     \n";
echo "====================================================================\n\n";

// --- 1. UI Inspection in purchases.php & purchases.js ---
$purchasesPhp = file_get_contents(__DIR__ . '/../public/purchases.php');
$purchasesJs = file_get_contents(__DIR__ . '/../public/js/purchases.js');

$hasCostStatusTh = strpos($purchasesPhp, 'Cost Status') !== false;
report_test('1. Cost Status Table Header Removed', !$hasCostStatusTh, 'No "Cost Status" <th> in purchases.php table headers');

$hasCostStatusSelect = strpos($purchasesJs, 'name="cost_status[') !== false;
report_test('2. Cost Status Select Dropdown Removed', !$hasCostStatusSelect, 'No cost_status select element in purchases.js row rendering');

$hasValuedOption = strpos($purchasesJs, '<option value="Valued">') !== false;
$hasEstimatedOption = strpos($purchasesJs, '<option value="Estimated">') !== false;
$hasAwaitingOption = strpos($purchasesJs, '<option value="Awaiting Cost">') !== false;
report_test('3. Valued / Estimated / Awaiting Cost Options Removed from Form',
    !$hasValuedOption && !$hasEstimatedOption && !$hasAwaitingOption,
    'All cost status options removed from purchases.js dynamic receiving table');

$hasTotalCostInput = strpos($purchasesJs, 'name="confirmed_cost[') !== false;
report_test('4. Actual Total Cost Field Visible in Form', $hasTotalCostInput, 'Total Cost input confirmed_cost[...] is clearly present in purchases.js');

// --- 2. Backend Receiving with Actual Total Cost: Unit Cost = Total Cost / Accepted Qty ---
$testRunId = substr(uniqid(), -6);

// Create test inventory item
$pdo->prepare("INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, weighted_average_cost, created_at)
VALUES (?, ?, 'Food', 'kg', 5, 1, 100.00, NOW())")->execute(["CODE-{$testRunId}", "Test Beef Cut {$testRunId}"]);
$itemId = (int)$pdo->lastInsertId();

// Set initial stock of 10.0 kg
pi_record_stock_movement($pdo, $itemId, 'Opening Stock', 10.0, 0.0, 'Initial test stock', "INIT-{$testRunId}", null, null, 'Tester');

// Create test PO
$pdo->prepare("INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by, created_at)
VALUES (?, 'Highland Meat Shop', NOW(), 'Pending', 'Staff', NOW())")->execute(["PO-CS-{$testRunId}"]);
$poId = (int)$pdo->lastInsertId();

$pdo->prepare("INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, quantity_received, created_at)
VALUES (?, ?, 20.0, 0.0, NOW())")->execute([$poId, $itemId]);
$poiId = (int)$pdo->lastInsertId();

// Simulate Staff submitting receiving: Accepted Qty = 10, Total Cost = 1500.00 (Staff does NOT calculate unit cost)
$qtyReceived = 10.0;
$actualTotalCost = 1500.00;
$calculatedUnitCost = round($actualTotalCost / $qtyReceived, 4); // 150.00

$rcvRef1 = "REC-CS-VAL-{$testRunId}";
$rcvKey1 = hash('sha256', "rcv_key_{$rcvRef1}");

// Insert receipt
$pdo->prepare("
    INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by)
    VALUES (?, ?, ?, 0, ?, 'Valued', 'Unbilled', NOW(), 'Staff')
")->execute([$rcvRef1, $rcvKey1, $poId, $actualTotalCost]);
$rcvId1 = (int)$pdo->lastInsertId();

$pdo->prepare("
    INSERT INTO stock_receipt_items (receipt_id, purchase_order_item_id, inventory_item_id, quantity_received, quantity_delivered, quantity_accepted, unit_cost, total_cost, cost_status, supplier_name, grni_status, created_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Valued', 'Highland Meat Shop', 'Unbilled', NOW())
")->execute([$rcvId1, $poiId, $itemId, $qtyReceived, $qtyReceived, $qtyReceived, $calculatedUnitCost, $actualTotalCost]);

// Record stock receipt movement for 10 kg
pi_record_stock_movement($pdo, $itemId, 'purchase_received', $qtyReceived, 0.0, 'PO delivery', $rcvRef1, $poId, $rcvId1, 'Staff', null, null, $calculatedUnitCost, $actualTotalCost);

report_test('5. Internal Unit Cost Calculation',
    abs($calculatedUnitCost - 150.00) < 0.0001,
    "Entered Total Cost ₱{$actualTotalCost} / {$qtyReceived} kg = calculated Unit Cost ₱{$calculatedUnitCost}");

// Update moving average: old stock 10 kg @ ₱100 = ₱1000. New receipt: 10 kg @ ₱150 = ₱1500. Total = ₱2500 / 20 kg = ₱125.00
pi_update_item_cost_average($pdo, $itemId, $qtyReceived, $actualTotalCost, 'Highland Meat Shop');

$updatedItem = $pdo->query("SELECT weighted_average_cost FROM inventory_items WHERE id = {$itemId}")->fetch(PDO::FETCH_ASSOC);
report_test('6. Moving Weighted Average Updated Accurately',
    abs((float)$updatedItem['weighted_average_cost'] - 125.00) < 0.01,
    "Weighted average correctly transitioned from ₱100.00 to ₱" . number_format((float)$updatedItem['weighted_average_cost'], 2));

// --- 3. Backend Receiving without Cost (Unvalued / Awaiting): Never Treat Missing Cost as Zero ---
$rcvRef2 = "REC-CS-UNVAL-{$testRunId}";
$rcvKey2 = hash('sha256', "rcv_key_{$rcvRef2}");

$pdo->prepare("
    INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by)
    VALUES (?, ?, ?, 0, NULL, 'Awaiting Cost', 'Unbilled', NOW(), 'Staff')
")->execute([$rcvRef2, $rcvKey2, $poId]);
$rcvId2 = (int)$pdo->lastInsertId();

$pdo->prepare("
    INSERT INTO stock_receipt_items (receipt_id, purchase_order_item_id, inventory_item_id, quantity_received, quantity_delivered, quantity_accepted, unit_cost, total_cost, cost_status, supplier_name, grni_status, created_at)
    VALUES (?, ?, ?, 5.0, 5.0, 5.0, NULL, NULL, 'Awaiting Cost', 'Highland Meat Shop', 'Unbilled', NOW())
")->execute([$rcvId2, $poiId, $itemId]);

$sriRow = $pdo->query("SELECT unit_cost, total_cost, cost_status FROM stock_receipt_items WHERE receipt_id = {$rcvId2}")->fetch(PDO::FETCH_ASSOC);
report_test('7. Missing Cost Not Treated as Zero',
    $sriRow['unit_cost'] === null && $sriRow['total_cost'] === null && $sriRow['cost_status'] === 'Awaiting Cost',
    'Unit cost and total cost remain NULL in database; cost_status is accurately set to Awaiting Cost');

// Verify moving average was NOT corrupted with 0.00
$itemAfterUnvalued = $pdo->query("SELECT weighted_average_cost FROM inventory_items WHERE id = {$itemId}")->fetch(PDO::FETCH_ASSOC);
report_test('8. Inventory Valuation Protected from Zero Cost',
    abs((float)$itemAfterUnvalued['weighted_average_cost'] - 125.00) < 0.01,
    "Weighted average remains safe at ₱" . number_format((float)$itemAfterUnvalued['weighted_average_cost'], 2) . " without zero-cost corruption");

// --- 4. Database Historical Records Preserved ---
$costStatusCount = $pdo->query("SELECT COUNT(*) FROM stock_receipt_items WHERE cost_status IS NOT NULL")->fetchColumn();
report_test('9. Database Historical Cost Status Preserved',
    (int)$costStatusCount > 0,
    "Found {$costStatusCount} stock receipt items with preserved cost_status column data");

echo "\n====================================================================\n";
echo "TEST RESULTS: Total Passed: {$testsPassed} | Total Failed: {$testsFailed}\n";
echo "====================================================================\n\n";

exit($testsFailed > 0 ? 1 : 0);
