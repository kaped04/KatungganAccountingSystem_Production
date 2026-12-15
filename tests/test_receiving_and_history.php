<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Test Suite: Purchase Receiving Total Cost & Simplified Item Details History
 */

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

echo "====================================================================\n";
echo "  TEST SUITE: PURCHASE RECEIVING TOTAL COST & ITEM HISTORY MODAL    \n";
echo "====================================================================\n\n";

$passCount = 0;
$failCount = 0;

function assertCheck(bool $condition, string $testName, string $details): void
{
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo " [PASS] {$testName}: {$details}\n";
    } else {
        $failCount++;
        echo " [FAIL] {$testName}: {$details}\n";
    }
}

try {
    // 1. Setup Test Item
    $pdo->exec("DELETE FROM inventory_items WHERE item_code = 'TEST_ITEM_BOTTLE'");
    $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, last_purchased_cost)
        VALUES ('TEST_ITEM_BOTTLE', 'Test Bottled Water', 'Beverages', 'bottle', 20.000, 1, 0.00)
    ")->execute();
    $itemId = (int)$pdo->lastInsertId();

    // 2. Setup Test PO
    $poNumber = 'PO-TEST-' . substr(md5(uniqid()), 0, 8);
    $pdo->prepare("
        INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by)
        VALUES (?, 'Test Beverage Supplier', CURDATE(), 'Pending', 'Test Admin')
    ")->execute([$poNumber]);
    $poId = (int)$pdo->lastInsertId();

    $pdo->prepare("
        INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, unit_cost, line_total, quantity_received)
        VALUES (?, ?, 50.000, NULL, NULL, 0.000)
    ")->execute([$poId, $itemId]);
    $poiId = (int)$pdo->lastInsertId();

    echo "Created Test Item ID {$itemId} and PO #{$poNumber} (ID {$poId})\n\n";

    // 3. Simulate Receiving with Total Cost = 750.00 for Quantity Received = 50 bottles
    $receivedQty = 50.0;
    $enteredTotalCost = 750.00;

    // Internal calculation check
    $internallyCalculatedUnitCost = round($enteredTotalCost / $receivedQty, 2);
    assertCheck(
        abs($internallyCalculatedUnitCost - 15.00) < 0.001,
        'Unit Cost Calculation',
        "Total Cost (₱{$enteredTotalCost}) ÷ Received Qty ({$receivedQty}) = ₱{$internallyCalculatedUnitCost} per unit"
    );

    // Execute receiving logic as in purchases.php
    $receiptRef = pi_generate_receipt_reference($pdo);
    $receiptKey = 'test_key_' . uniqid();
    $receiver = 'Staff 2 [Staff]';

    $pdo->prepare("
        INSERT INTO stock_receipts (receipt_reference, purchase_order_id, receipt_date, received_by, remarks, approval_status, receipt_key)
        VALUES (?, ?, NOW(), ?, 'Test delivery received', 'Received', ?)
    ")->execute([$receiptRef, $poId, $receiver, $receiptKey]);
    $receiptId = (int)$pdo->lastInsertId();

    // Insert stock_receipt_items with calculated unit cost
    $pdo->prepare("
        INSERT INTO stock_receipt_items (
            receipt_id, purchase_order_item_id, inventory_item_id, quantity_received,
            quantity_delivered, quantity_accepted, unit_cost, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
    ")->execute([
        $receiptId, $poiId, $itemId, $receivedQty,
        $receivedQty, $receivedQty, $internallyCalculatedUnitCost
    ]);

    // Update PO item
    $pdo->prepare("
        UPDATE purchase_order_items
        SET quantity_received = quantity_received + ?,
            unit_cost = ?,
            line_total = ?
        WHERE id = ?
    ")->execute([$receivedQty, $internallyCalculatedUnitCost, $enteredTotalCost, $poiId]);

    // Update inventory item last purchased cost and supplier
    $pdo->prepare("
        UPDATE inventory_items
        SET last_purchased_date = CURDATE(),
            last_purchased_supplier = 'Test Beverage Supplier',
            last_purchased_cost = ?
        WHERE id = ?
    ")->execute([$internallyCalculatedUnitCost, $itemId]);

    // Record stock movement
    pi_record_stock_movement(
        $pdo,
        $itemId,
        'purchase_received',
        $receivedQty,
        0.000,
        "PO Delivery Received ({$poNumber})",
        $receiptRef,
        $poId,
        $receiptId,
        $receiver,
        'Dock receipt test'
    );

    // Update PO status
    pi_update_po_status($pdo, $poId);

    // 4. Verify Database Records
    $sriRow = $pdo->query("SELECT quantity_received, unit_cost FROM stock_receipt_items WHERE receipt_id = {$receiptId}")->fetch(PDO::FETCH_ASSOC);
    assertCheck(
        (float)$sriRow['quantity_received'] === 50.0 && (float)$sriRow['unit_cost'] === 15.00,
        'Stock Receipt Items Record',
        "Stores unit_cost = ₱15.00 (not the raw total ₱750) and quantity = 50"
    );

    $poiRow = $pdo->query("SELECT quantity_received, unit_cost, line_total FROM purchase_order_items WHERE id = {$poiId}")->fetch(PDO::FETCH_ASSOC);
    assertCheck(
        (float)$poiRow['unit_cost'] === 15.00 && (float)$poiRow['line_total'] === 750.00,
        'PO Items Record',
        "Updates unit_cost = ₱15.00 and line_total = ₱750.00"
    );

    $itemRow = $pdo->query("SELECT last_purchased_cost FROM inventory_items WHERE id = {$itemId}")->fetch(PDO::FETCH_ASSOC);
    assertCheck(
        (float)$itemRow['last_purchased_cost'] === 15.00,
        'Inventory Item Cost',
        "Inventory item last_purchased_cost is ₱15.00 for accurate stock valuation"
    );

    $currentStock = pi_get_current_stock($pdo, $itemId);
    assertCheck(
        $currentStock === 50.0,
        'Current Stock Balance',
        "Derived stock is exactly 50 units"
    );

    // 5. Test Inventory History API endpoint query (inventory.php?api=get_history)
    $purchasesStmt = $pdo->prepare("
        SELECT 
            sr.receipt_date,
            COALESCE(NULLIF(po.supplier_name, ''), 'Store / Market') AS supplier_name,
            po.po_number,
            sri.quantity_received,
            sri.unit_cost,
            CASE WHEN sri.unit_cost IS NOT NULL THEN (sri.quantity_received * sri.unit_cost) ELSE NULL END AS line_total,
            CASE WHEN sri.unit_cost IS NOT NULL THEN (sri.quantity_received * sri.unit_cost) ELSE NULL END AS total_cost,
            sr.received_by
        FROM stock_receipt_items sri
        JOIN stock_receipts sr ON sr.id = sri.receipt_id
        JOIN purchase_orders po ON po.id = sr.purchase_order_id
        WHERE sri.inventory_item_id = ?
        ORDER BY sr.receipt_date DESC, sr.id DESC
    ");
    $purchasesStmt->execute([$itemId]);
    $historyPurchases = $purchasesStmt->fetchAll(PDO::FETCH_ASSOC);

    assertCheck(
        count($historyPurchases) === 1 && (float)$historyPurchases[0]['total_cost'] === 750.00,
        'Purchase Price History Query',
        "Returns total_cost = ₱750.00 for the received quantity of 50"
    );

    // 6. Test Stock Movements Query
    $movStmt = $pdo->prepare("
        SELECT 
            sm.movement_date,
            sm.movement_type,
            sm.quantity_added,
            sm.quantity_removed,
            sm.previous_balance,
            sm.resulting_balance,
            sm.created_by
        FROM stock_movements sm
        WHERE sm.inventory_item_id = ?
        ORDER BY sm.movement_date DESC, sm.id DESC
    ");
    $movStmt->execute([$itemId]);
    $historyMovements = $movStmt->fetchAll(PDO::FETCH_ASSOC);

    assertCheck(
        count($historyMovements) === 1 && (float)$historyMovements[0]['quantity_added'] === 50.0 && (float)$historyMovements[0]['resulting_balance'] === 50.0,
        'Stock Movement Query',
        "Returns movement with quantity_added = 50.0 and resulting_balance = 50.0"
    );

    // 7. Verify UI Source Code Consistency
    $invJs = file_get_contents(__DIR__ . '/../public/js/inventory.js');
    $purJs = file_get_contents(__DIR__ . '/../public/js/purchases.js');
    $purPhp = file_get_contents(__DIR__ . '/../public/purchases.php');

    // UI Check 1: Receive Items modal header renamed to "Total Cost"
    assertCheck(
        strpos($purPhp, 'Total Cost (₱)</th>') !== false,
        'Receive Modal Header',
        "Table header is 'Total Cost (₱)' in purchases.php"
    );

    // UI Check 2: Total Cost placeholder in receiving modal
    assertCheck(
        strpos($purJs, 'placeholder="₱ Total Cost"') !== false,
        'Receive Input Placeholder',
        "Input placeholder is '₱ Total Cost' in purchases.js"
    );

    // UI Check 3: Purchase Price History columns updated
    assertCheck(
        strpos($invJs, '<th>Date Received</th><th>Supplier / Vendor</th><th class="numeric">Qty Received</th><th class="numeric">Total Cost</th><th>Received By</th>') !== false,
        'Purchase Price History Table Header',
        "Columns updated to: Date Received, Supplier / Vendor, Qty Received, Total Cost, Received By (Line Total removed)"
    );

    // UI Check 4: Stock Movement Logs columns updated
    assertCheck(
        strpos($invJs, '<th>Date &amp; Time</th><th>Movement Type</th><th class="numeric">Quantity</th><th class="numeric">Resulting Balance</th><th>Recorded By</th>') !== false,
        'Stock Movement Logs Table Header',
        "Columns updated to: Date & Time, Movement Type, Quantity, Resulting Balance, Recorded By (Department / Purpose removed)"
    );

    // UI Check 5: Stock Movement Logs formatQty has no unit parameter in history tables
    assertCheck(
        strpos($invJs, 'formatQty(p.quantity_received)') !== false
        && strpos($invJs, 'formatQty(m.resulting_balance)') !== false,
        'Units Omitted from History Tables',
        "formatQty called without item unit in history rows (numbers only)"
    );

    // UI Check 6: Units preserved in main item hero card
    assertCheck(
        strpos($invJs, 'formatQty(item.current_stock, item.unit)') !== false
        && strpos($invJs, 'formatQty(item.reorder_level, item.unit)') !== false,
        'Units Preserved in Hero Card',
        "formatQty retains item.unit in main item information metrics"
    );

    // 8. Clean up test data
    $pdo->prepare("DELETE FROM stock_movements WHERE inventory_item_id = ?")->execute([$itemId]);
    $pdo->prepare("DELETE FROM stock_receipt_items WHERE receipt_id = ?")->execute([$receiptId]);
    $pdo->prepare("DELETE FROM stock_receipts WHERE id = ?")->execute([$receiptId]);
    $pdo->prepare("DELETE FROM purchase_order_items WHERE purchase_order_id = ?")->execute([$poId]);
    $pdo->prepare("DELETE FROM purchase_orders WHERE id = ?")->execute([$poId]);
    $pdo->prepare("DELETE FROM inventory_items WHERE id = ?")->execute([$itemId]);

} catch (Throwable $e) {
    echo "\n[ERROR] " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    $failCount++;
}

echo "\n====================================================================\n";
echo "TEST RESULTS: Total Passed: {$passCount} | Total Failed: {$failCount}\n";
echo "====================================================================\n";
exit($failCount === 0 ? 0 : 1);
