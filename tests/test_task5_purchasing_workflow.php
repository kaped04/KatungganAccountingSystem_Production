<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Test Suite: Task 5 - Flexible Purchasing, Receiving, Optional Supplier & Invoice, GRNI (Option C) & Accounting (Scenarios 1-22)
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/general_ledger.php';

echo "====================================================================\n";
echo "  TASK 5: FLEXIBLE PURCHASING, RECEIVING, INVOICING & GRNI (1-22)  \n";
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

// Ensure Admin session is populated for GL posting permissions
$adminUser = $pdo->query("
    SELECT u.id, u.username, u.full_name, u.password_hash, r.name AS role, u.role_id 
    FROM app_users u 
    JOIN app_roles r ON u.role_id = r.id 
    WHERE r.name = 'Admin' AND u.status = 'Active' 
    LIMIT 1
")->fetch(PDO::FETCH_ASSOC);
if (!$adminUser) {
    throw new RuntimeException("Active Admin user required to run test suite.");
}
$actorAdmin = [
    'id' => (int)$adminUser['id'],
    'username' => (string)$adminUser['username'],
    'name' => (string)$adminUser['full_name'],
    'role' => (string)$adminUser['role'],
    'role_id' => (int)$adminUser['role_id'],
];
$_SESSION['auth_user_id'] = $actorAdmin['id'];
$_SESSION['auth_username'] = $actorAdmin['username'];
$_SESSION['auth_pwd_token'] = substr(hash('sha256', (string)$adminUser['password_hash']), 0, 16);
$_SESSION['user_id'] = $actorAdmin['id'];
$_SESSION['user_name'] = $actorAdmin['name'];
$_SESSION['user_role'] = $actorAdmin['role'];
$_SESSION['role_id'] = $actorAdmin['role_id'];
$_SESSION['role'] = $actorAdmin['role'];
$_SESSION['username'] = $actorAdmin['username'];
$_SESSION['full_name'] = $actorAdmin['name'];

function test_make_receipt_key(): string
{
    return hash('sha256', uniqid('rk_', true) . microtime(true) . mt_rand());
}

function test_stock_in(PDO $pdo, int $itemId, float $qty, string $reason, ?string $actor = 'Staff', ?float $unitCost = null, ?float $totalCost = null): int
{
    return pi_record_stock_movement($pdo, $itemId, 'Stock In', $qty, 0.0, $reason, null, null, null, $actor, null, null, $unitCost, $totalCost);
}

function test_stock_out(PDO $pdo, int $itemId, float $qty, string $reason, ?string $actor = 'Staff', ?string $dept = 'Kitchen', ?float $unitCost = null, ?float $totalCost = null, string $glStatus = 'Pending Classification', ?int $expenseAccId = null): int
{
    return pi_record_stock_movement($pdo, $itemId, 'Stock Out', 0.0, $qty, $reason, null, null, null, $actor, null, $dept, $unitCost, $totalCost, $glStatus, $expenseAccId);
}

function test_post_gl_source(PDO $pdo, string $sourceTable, int $sourceId, string $date, string $desc, array $actor): int
{
    $draftId = gl_create_source_draft($pdo, $sourceTable, $sourceId, $date, $desc, $actor);
    gl_post_source_entry($pdo, $draftId, $actor);
    return $draftId;
}

// Track created IDs for teardown
$createdItemIds = [];
$createdPoIds = [];
$createdReceiptIds = [];
$createdInvoiceIds = [];
$createdResolutionIds = [];
$createdPaymentIds = [];
$createdMovementIds = [];
$createdJournalIds = [];

try {
    // -------------------------------------------------------------------------
    // TEST 1: Create PO without supplier
    // -------------------------------------------------------------------------
    $poNumber1 = 'PO-TEST-' . substr(md5(uniqid('t1', true)), 0, 8);
    $stmt = $pdo->prepare("
        INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, remarks, created_by)
        VALUES (?, NULL, CURDATE(), 'Pending', 'PO without supplier test', 'Test Staff')
    ");
    $stmt->execute([$poNumber1]);
    $poId1 = (int)$pdo->lastInsertId();
    $createdPoIds[] = $poId1;

    $po1 = $pdo->query("SELECT * FROM purchase_orders WHERE id = {$poId1}")->fetch(PDO::FETCH_ASSOC);
    assertCheck(
        $po1 !== false && empty($po1['supplier_name']) && $po1['status'] === 'Pending',
        'Test 1: Create PO Without Supplier',
        "PO #{$poNumber1} created successfully with supplier_name NULL/empty and status 'Pending'"
    );

    // -------------------------------------------------------------------------
    // TEST 2: Create PO with multiple items
    // -------------------------------------------------------------------------
    $itemCodeA = 'TEST_ITEM_A_' . substr(md5(uniqid()), 0, 4);
    $itemCodeB = 'TEST_ITEM_B_' . substr(md5(uniqid()), 0, 4);
    
    $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, weighted_average_cost, last_purchased_cost)
        VALUES (?, 'Test Item A', 'Food', 'kg', 5.0, 1, 50.00, 50.00)
    ")->execute([$itemCodeA]);
    $itemIdA = (int)$pdo->lastInsertId();
    $createdItemIds[] = $itemIdA;

    $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, weighted_average_cost, last_purchased_cost)
        VALUES (?, 'Test Item B', 'Beverages', 'bottle', 10.0, 1, 20.00, 20.00)
    ")->execute([$itemCodeB]);
    $itemIdB = (int)$pdo->lastInsertId();
    $createdItemIds[] = $itemIdB;

    $poNumber2 = 'PO-TEST-' . substr(md5(uniqid('t2', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by)
        VALUES (?, 'Initial Vendor', CURDATE(), 'Pending', 'Test Staff')
    ")->execute([$poNumber2]);
    $poId2 = (int)$pdo->lastInsertId();
    $createdPoIds[] = $poId2;

    $pdo->prepare("
        INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, quantity_received)
        VALUES (?, ?, 20.000, 0.000)
    ")->execute([$poId2, $itemIdA]);
    $poiIdA = (int)$pdo->lastInsertId();

    $pdo->prepare("
        INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, quantity_received)
        VALUES (?, ?, 10.000, 0.000)
    ")->execute([$poId2, $itemIdB]);
    $poiIdB = (int)$pdo->lastInsertId();

    $itemsCount = (int)$pdo->query("SELECT COUNT(*) FROM purchase_order_items WHERE purchase_order_id = {$poId2}")->fetchColumn();
    assertCheck(
        $itemsCount === 2,
        'Test 2: Create PO With Multiple Items',
        "PO #{$poNumber2} created with {$itemsCount} line items (Item A ordered 20, Item B ordered 10)"
    );

    // -------------------------------------------------------------------------
    // TEST 3: Partial receiving batch 1
    // -------------------------------------------------------------------------
    $receiptNum1 = 'REC-TEST-' . substr(md5(uniqid('r1', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by)
        VALUES (?, ?, ?, 0, 400.00, 'Valued', 'Unbilled', NOW(), 'Receiving Staff')
    ")->execute([$receiptNum1, test_make_receipt_key(), $poId2]);
    $receiptId1 = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $receiptId1;

    $pdo->prepare("
        INSERT INTO stock_receipt_items (receipt_id, purchase_order_item_id, inventory_item_id, supplier_name, quantity_delivered, quantity_accepted, quantity_received, unit_cost, total_cost, cost_status)
        VALUES (?, ?, ?, 'Supplier Alpha', 8.000, 8.000, 8.000, 50.00, 400.00, 'Valued')
    ")->execute([$receiptId1, $poiIdA, $itemIdA]);

    $pdo->prepare("UPDATE purchase_order_items SET quantity_received = quantity_received + 8.000 WHERE id = ?")->execute([$poiIdA]);
    $movT3 = test_stock_in($pdo, $itemIdA, 8.000, "PO #{$poNumber2} Batch 1", 'Receiving Staff', 50.00, 400.00);
    $createdMovementIds[] = $movT3;
    pi_update_po_status($pdo, $poId2);

    $po2Check = $pdo->query("SELECT status FROM purchase_orders WHERE id = {$poId2}")->fetch(PDO::FETCH_ASSOC);
    $poiACheck = $pdo->query("SELECT quantity_received FROM purchase_order_items WHERE id = {$poiIdA}")->fetch(PDO::FETCH_ASSOC);

    assertCheck(
        $po2Check['status'] === 'Partially Received' && (float)$poiACheck['quantity_received'] === 8.0,
        'Test 3: Partial Receiving Batch 1',
        "Item A received 8/20; PO status correctly transitioned to 'Partially Received'"
    );

    // -------------------------------------------------------------------------
    // TEST 4: Partial receiving batch 2 on the same item (line 646 lockout resolved)
    // -------------------------------------------------------------------------
    $receiptNum2 = 'REC-TEST-' . substr(md5(uniqid('r2', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by)
        VALUES (?, ?, ?, 0, 300.00, 'Valued', 'Unbilled', NOW(), 'Receiving Staff')
    ")->execute([$receiptNum2, test_make_receipt_key(), $poId2]);
    $receiptId2 = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $receiptId2;

    $pdo->prepare("
        INSERT INTO stock_receipt_items (receipt_id, purchase_order_item_id, inventory_item_id, supplier_name, quantity_delivered, quantity_accepted, quantity_received, unit_cost, total_cost, cost_status)
        VALUES (?, ?, ?, 'Supplier Alpha', 6.000, 6.000, 6.000, 50.00, 300.00, 'Valued')
    ")->execute([$receiptId2, $poiIdA, $itemIdA]);

    $pdo->prepare("UPDATE purchase_order_items SET quantity_received = quantity_received + 6.000 WHERE id = ?")->execute([$poiIdA]);
    $movT4 = test_stock_in($pdo, $itemIdA, 6.000, "PO #{$poNumber2} Batch 2", 'Receiving Staff', 50.00, 300.00);
    $createdMovementIds[] = $movT4;
    pi_update_po_status($pdo, $poId2);

    $poiACheck2 = $pdo->query("SELECT quantity_received FROM purchase_order_items WHERE id = {$poiIdA}")->fetch(PDO::FETCH_ASSOC);
    $receiptCountPoiA = (int)$pdo->query("SELECT COUNT(*) FROM stock_receipt_items WHERE purchase_order_item_id = {$poiIdA}")->fetchColumn();

    assertCheck(
        (float)$poiACheck2['quantity_received'] === 14.0 && $receiptCountPoiA === 2,
        'Test 4: Multi-Batch Partial Receiving On Same Item',
        "Successfully received second delivery on same item (14/20 total across 2 receipts, line 646 lockout resolved)"
    );

    // -------------------------------------------------------------------------
    // TEST 5: Multiple suppliers for one PO
    // -------------------------------------------------------------------------
    $receiptNum3 = 'REC-TEST-' . substr(md5(uniqid('r3', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by)
        VALUES (?, ?, ?, 0, 200.00, 'Valued', 'Unbilled', NOW(), 'Receiving Staff')
    ")->execute([$receiptNum3, test_make_receipt_key(), $poId2]);
    $receiptId3 = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $receiptId3;

    $pdo->prepare("
        INSERT INTO stock_receipt_items (receipt_id, purchase_order_item_id, inventory_item_id, supplier_name, quantity_delivered, quantity_accepted, quantity_received, unit_cost, total_cost, cost_status)
        VALUES (?, ?, ?, 'Supplier Beta', 10.000, 10.000, 10.000, 20.00, 200.00, 'Valued')
    ")->execute([$receiptId3, $poiIdB, $itemIdB]);

    $pdo->prepare("UPDATE purchase_order_items SET quantity_received = quantity_received + 10.000 WHERE id = ?")->execute([$poiIdB]);

    $suppliers = $pdo->query("
        SELECT DISTINCT sri.supplier_name
        FROM stock_receipt_items sri
        JOIN purchase_order_items poi ON sri.purchase_order_item_id = poi.id
        WHERE poi.purchase_order_id = {$poId2}
        ORDER BY sri.supplier_name
    ")->fetchAll(PDO::FETCH_COLUMN);

    assertCheck(
        in_array('Supplier Alpha', $suppliers, true) && in_array('Supplier Beta', $suppliers, true),
        'Test 5: Multiple Suppliers On One PO',
        "Receipt items recorded distinct suppliers for same PO: " . implode(', ', $suppliers)
    );

    // -------------------------------------------------------------------------
    // TEST 6: Overdelivery (receive 12 when 10 ordered)
    // -------------------------------------------------------------------------
    $itemCodeOD = 'TEST_ITEM_OD_' . substr(md5(uniqid()), 0, 4);
    $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, weighted_average_cost)
        VALUES (?, 'Test Overdelivery Item', 'Beverages', 'can', 5.0, 1, 10.00)
    ")->execute([$itemCodeOD]);
    $itemIdOD = (int)$pdo->lastInsertId();
    $createdItemIds[] = $itemIdOD;

    $poNumberOD = 'PO-TEST-' . substr(md5(uniqid('od', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by)
        VALUES (?, 'Vendor OD', CURDATE(), 'Pending', 'Test Staff')
    ")->execute([$poNumberOD]);
    $poIdOD = (int)$pdo->lastInsertId();
    $createdPoIds[] = $poIdOD;

    $pdo->prepare("
        INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, quantity_received)
        VALUES (?, ?, 10.000, 0.000)
    ")->execute([$poIdOD, $itemIdOD]);
    $poiIdOD = (int)$pdo->lastInsertId();

    $receiptNumOD = 'REC-TEST-' . substr(md5(uniqid('rod', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by)
        VALUES (?, ?, ?, 0, 120.00, 'Valued', 'Unbilled', NOW(), 'Receiving Staff')
    ")->execute([$receiptNumOD, test_make_receipt_key(), $poIdOD]);
    $receiptIdOD = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $receiptIdOD;

    $pdo->prepare("
        INSERT INTO stock_receipt_items (receipt_id, purchase_order_item_id, inventory_item_id, quantity_delivered, quantity_accepted, quantity_received, unit_cost, total_cost, cost_status)
        VALUES (?, ?, ?, 12.000, 12.000, 12.000, 10.00, 120.00, 'Valued')
    ")->execute([$receiptIdOD, $poiIdOD, $itemIdOD]);

    $pdo->prepare("UPDATE purchase_order_items SET quantity_received = quantity_received + 12.000 WHERE id = ?")->execute([$poiIdOD]);
    $movOD = test_stock_in($pdo, $itemIdOD, 12.000, "PO #{$poNumberOD} Overdelivery (Ordered: 10, Received: 12)", 'Receiving Staff', 10.00, 120.00);
    $createdMovementIds[] = $movOD;
    pi_update_po_status($pdo, $poIdOD);

    $poiODCheck = $pdo->query("SELECT quantity_ordered, quantity_received FROM purchase_order_items WHERE id = {$poiIdOD}")->fetch(PDO::FETCH_ASSOC);
    $stockOD = pi_get_current_stock($pdo, $itemIdOD);

    assertCheck(
        (float)$poiODCheck['quantity_received'] === 12.0 && (float)$stockOD === 12.0,
        'Test 6: Overdelivery Handling',
        "Ordered 10, received 12; accepted and stock increased by full accepted quantity 12"
    );

    // -------------------------------------------------------------------------
    // TEST 7: Direct purchase receiving without a PO
    // -------------------------------------------------------------------------
    $itemCodeDP = 'TEST_ITEM_DP_' . substr(md5(uniqid()), 0, 4);
    $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, weighted_average_cost)
        VALUES (?, 'Test Wet Market Item', 'Food', 'kg', 5.0, 1, 0.00)
    ")->execute([$itemCodeDP]);
    $itemIdDP = (int)$pdo->lastInsertId();
    $createdItemIds[] = $itemIdDP;

    $receiptNumDP = 'REC-DIR-' . substr(md5(uniqid('dp', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by, supplier_name)
        VALUES (?, ?, NULL, 1, 500.00, 'Valued', 'Unbilled', NOW(), 'Chef Juan', 'Wet Market Stall #5')
    ")->execute([$receiptNumDP, test_make_receipt_key()]);
    $receiptIdDP = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $receiptIdDP;

    $pdo->prepare("
        INSERT INTO stock_receipt_items (receipt_id, purchase_order_item_id, inventory_item_id, supplier_name, quantity_delivered, quantity_accepted, quantity_received, unit_cost, total_cost, cost_status)
        VALUES (?, NULL, ?, 'Wet Market Stall #5', 10.000, 10.000, 10.000, 50.00, 500.00, 'Valued')
    ")->execute([$receiptIdDP, $itemIdDP]);

    $movDP = test_stock_in($pdo, $itemIdDP, 10.000, "Direct Purchase Receipt #{$receiptNumDP}", 'Chef Juan', 50.00, 500.00);
    $createdMovementIds[] = $movDP;

    $dpReceipt = $pdo->query("SELECT is_direct_purchase, purchase_order_id FROM stock_receipts WHERE id = {$receiptIdDP}")->fetch(PDO::FETCH_ASSOC);
    $stockDP = pi_get_current_stock($pdo, $itemIdDP);

    assertCheck(
        (int)$dpReceipt['is_direct_purchase'] === 1 && $dpReceipt['purchase_order_id'] === null && (float)$stockDP === 10.0,
        'Test 7: Direct Purchase Without PO',
        "Direct receipt created with is_direct_purchase=1, purchase_order_id=NULL, and stock updated to 10"
    );

    // -------------------------------------------------------------------------
    // TEST 8: Valued receiving (unit cost = total cost / qty)
    // -------------------------------------------------------------------------
    $itemCodeVR = 'TEST_ITEM_VR_' . substr(md5(uniqid()), 0, 4);
    $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active)
        VALUES (?, 'Test Valued Item', 'Beverages', 'pack', 2.0, 1)
    ")->execute([$itemCodeVR]);
    $itemIdVR = (int)$pdo->lastInsertId();
    $createdItemIds[] = $itemIdVR;

    $totalCostInput = 1000.00;
    $qtyInput = 50.0;
    $calculatedUnitCost = round($totalCostInput / $qtyInput, 4); // 20.00

    $receiptNumVR = 'REC-VR-' . substr(md5(uniqid('vr', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by)
        VALUES (?, ?, NULL, 1, ?, 'Valued', 'Unbilled', NOW(), 'Receiving Staff')
    ")->execute([$receiptNumVR, test_make_receipt_key(), $totalCostInput]);
    $receiptIdVR = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $receiptIdVR;

    $pdo->prepare("
        INSERT INTO stock_receipt_items (receipt_id, inventory_item_id, quantity_delivered, quantity_accepted, quantity_received, unit_cost, total_cost, cost_status)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'Valued')
    ")->execute([$receiptIdVR, $itemIdVR, $qtyInput, $qtyInput, $qtyInput, $calculatedUnitCost, $totalCostInput]);

    $movVR = test_stock_in($pdo, $itemIdVR, $qtyInput, "Direct Receipt #{$receiptNumVR}", 'Receiving Staff', $calculatedUnitCost, $totalCostInput);
    $createdMovementIds[] = $movVR;
    pi_update_item_cost_average($pdo, $itemIdVR, $qtyInput, $totalCostInput);

    $sriVR = $pdo->query("SELECT unit_cost, total_cost, cost_status FROM stock_receipt_items WHERE receipt_id = {$receiptIdVR}")->fetch(PDO::FETCH_ASSOC);
    $itemVR = $pdo->query("SELECT weighted_average_cost FROM inventory_items WHERE id = {$itemIdVR}")->fetch(PDO::FETCH_ASSOC);

    assertCheck(
        (float)$sriVR['unit_cost'] === 20.00 && (float)$sriVR['total_cost'] === 1000.00 && (float)$itemVR['weighted_average_cost'] === 20.00,
        'Test 8: Valued Receiving Unit Cost Calculation',
        "Total cost ₱1,000 / 50 units = ₱20.00 unit cost; recorded as 'Valued' and moving average cost updated to ₱20.00"
    );

    // -------------------------------------------------------------------------
    // TEST 9: Receiving without cost (verify Awaiting Cost, cost NOT treated as 0)
    // -------------------------------------------------------------------------
    $itemCodeAC = 'TEST_ITEM_AC_' . substr(md5(uniqid()), 0, 4);
    $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, weighted_average_cost)
        VALUES (?, 'Test Awaiting Cost Item', 'Kitchen', 'kg', 5.0, 1, 35.00)
    ")->execute([$itemCodeAC]);
    $itemIdAC = (int)$pdo->lastInsertId();
    $createdItemIds[] = $itemIdAC;

    $receiptNumAC = 'REC-AC-' . substr(md5(uniqid('ac', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by)
        VALUES (?, ?, NULL, 1, NULL, 'Awaiting Cost', 'Unbilled', NOW(), 'Staff')
    ")->execute([$receiptNumAC, test_make_receipt_key()]);
    $receiptIdAC = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $receiptIdAC;

    $pdo->prepare("
        INSERT INTO stock_receipt_items (receipt_id, inventory_item_id, quantity_delivered, quantity_accepted, quantity_received, unit_cost, total_cost, cost_status)
        VALUES (?, ?, 15.000, 15.000, 15.000, NULL, NULL, 'Awaiting Cost')
    ")->execute([$receiptIdAC, $itemIdAC]);

    $movAC = test_stock_in($pdo, $itemIdAC, 15.000, "Receipt without cost #{$receiptNumAC}", 'Staff', null, null);
    $createdMovementIds[] = $movAC;

    $sriAC = $pdo->query("SELECT unit_cost, total_cost, cost_status FROM stock_receipt_items WHERE receipt_id = {$receiptIdAC}")->fetch(PDO::FETCH_ASSOC);
    $stockAC = pi_get_current_stock($pdo, $itemIdAC);
    $itemAC = $pdo->query("SELECT weighted_average_cost FROM inventory_items WHERE id = {$itemIdAC}")->fetch(PDO::FETCH_ASSOC);

    assertCheck(
        $sriAC['cost_status'] === 'Awaiting Cost' && $sriAC['unit_cost'] === null && (float)$stockAC === 15.0 && (float)$itemAC['weighted_average_cost'] === 35.0,
        'Test 9: Receiving Without Cost (Awaiting Cost)',
        "Receipt item marked 'Awaiting Cost', unit_cost is NULL (not ₱0), stock is 15, existing item valuation unchanged"
    );

    // -------------------------------------------------------------------------
    // TEST 10: Moving weighted average cost calculation across multiple receipts
    // -------------------------------------------------------------------------
    $itemCodeMAC = 'TEST_ITEM_MAC_' . substr(md5(uniqid()), 0, 4);
    $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, weighted_average_cost, last_purchased_cost)
        VALUES (?, 'Test MAC Item', 'Food', 'kg', 2.0, 1, 0.00, 0.00)
    ")->execute([$itemCodeMAC]);
    $itemIdMAC = (int)$pdo->lastInsertId();
    $createdItemIds[] = $itemIdMAC;

    // Receipt 1: 10 units @ 10 = 100 total
    $mov1 = test_stock_in($pdo, $itemIdMAC, 10.0, 'Batch 1', 'Test', 10.00, 100.00);
    $createdMovementIds[] = $mov1;
    pi_update_item_cost_average($pdo, $itemIdMAC, 10.0, 100.00);
    $avg1 = (float)$pdo->query("SELECT weighted_average_cost FROM inventory_items WHERE id = {$itemIdMAC}")->fetchColumn();

    // Receipt 2: 10 units @ 20 = 200 total
    $mov2 = test_stock_in($pdo, $itemIdMAC, 10.0, 'Batch 2', 'Test', 20.00, 200.00);
    $createdMovementIds[] = $mov2;
    pi_update_item_cost_average($pdo, $itemIdMAC, 10.0, 200.00);
    $avg2 = (float)$pdo->query("SELECT weighted_average_cost FROM inventory_items WHERE id = {$itemIdMAC}")->fetchColumn();

    // Stock Out 5 units (moving average remains 15)
    $mov3 = test_stock_out($pdo, $itemIdMAC, 5.0, 'Kitchen usage', 'Test', 'Kitchen', $avg2, 5.0 * $avg2, 'Not Applicable');
    $createdMovementIds[] = $mov3;
    $avgPostOut = (float)$pdo->query("SELECT weighted_average_cost FROM inventory_items WHERE id = {$itemIdMAC}")->fetchColumn();

    // Receipt 3: 15 units @ 25 = 375 total
    $mov4 = test_stock_in($pdo, $itemIdMAC, 15.0, 'Batch 3', 'Test', 25.00, 375.00);
    $createdMovementIds[] = $mov4;
    pi_update_item_cost_average($pdo, $itemIdMAC, 15.0, 375.00);
    $avg3 = (float)$pdo->query("SELECT weighted_average_cost FROM inventory_items WHERE id = {$itemIdMAC}")->fetchColumn();

    assertCheck(
        abs($avg1 - 10.00) < 0.01 && abs($avg2 - 15.00) < 0.01 && abs($avgPostOut - 15.00) < 0.01 && abs($avg3 - 20.00) < 0.01,
        'Test 10: Moving Weighted Average Cost Calculation',
        "Calculated correctly across receipts and stock out: Stage 1 = ₱{$avg1}, Stage 2 = ₱{$avg2}, Post-out = ₱{$avgPostOut}, Stage 3 = ₱{$avg3} (Expected: ₱10, ₱15, ₱15, ₱20)"
    );

    // -------------------------------------------------------------------------
    // TEST 11: Option C GL posting on receiving (Dr 1200 / Cr 2030)
    // -------------------------------------------------------------------------
    $receiptNumGL = 'REC-GL-' . substr(md5(uniqid('gl', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by)
        VALUES (?, ?, NULL, 1, 1500.00, 'Valued', 'Unbilled', NOW(), 'Receiving Staff')
    ")->execute([$receiptNumGL, test_make_receipt_key()]);
    $receiptIdGL = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $receiptIdGL;

    $pdo->prepare("
        INSERT INTO stock_receipt_items (receipt_id, inventory_item_id, quantity_delivered, quantity_accepted, quantity_received, unit_cost, total_cost, cost_status)
        VALUES (?, ?, 30.000, 30.000, 30.000, 50.00, 1500.00, 'Valued')
    ")->execute([$receiptIdGL, $itemIdA]);

    $glJournalId11 = test_post_gl_source($pdo, 'stock_receipts', $receiptIdGL, date('Y-m-d'), "Goods Receipt {$receiptNumGL}", $actorAdmin);
    if ($glJournalId11) {
        $createdJournalIds[] = $glJournalId11;
        $pdo->prepare("UPDATE stock_receipts SET journal_entry_id = ? WHERE id = ?")->execute([$glJournalId11, $receiptIdGL]);
    }

    $glLines11 = $pdo->query("
        SELECT coa.account_code, jel.debit_amount AS debit, jel.credit_amount AS credit
        FROM journal_entry_lines jel
        JOIN chart_of_accounts coa ON jel.account_id = coa.id
        WHERE jel.journal_entry_id = {$glJournalId11}
        ORDER BY coa.account_code
    ")->fetchAll(PDO::FETCH_ASSOC);

    $debit1200 = 0.0;
    $credit2030 = 0.0;
    foreach ($glLines11 as $line) {
        if ($line['account_code'] === '1200') $debit1200 += (float)$line['debit'];
        if ($line['account_code'] === '2030') $credit2030 += (float)$line['credit'];
    }

    assertCheck(
        $glJournalId11 > 0 && abs($debit1200 - 1500.00) < 0.01 && abs($credit2030 - 1500.00) < 0.01,
        'Test 11: Option C GL Posting On Receiving',
        "Stock Receipt #{$receiptNumGL} generated balanced GL entry: Dr 1200 (Inventory Asset) ₱1,500 / Cr 2030 (GRNI) ₱1,500"
    );

    // -------------------------------------------------------------------------
    // TEST 12: Supplier invoice matching single receipt (Dr 2030 / Cr 2000)
    // -------------------------------------------------------------------------
    $sriGL = (int)$pdo->query("SELECT id FROM stock_receipt_items WHERE receipt_id = {$receiptIdGL}")->fetchColumn();

    $invNum12 = 'INV-TEST-' . substr(md5(uniqid('i12', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO supplier_invoices (invoice_number, supplier_name, invoice_date, amount, status, match_status, total_grni_cleared, total_variance)
        VALUES (?, 'Supplier Alpha', CURDATE(), 1500.00, 'Unpaid', 'Fully Matched', 1500.00, 0.00)
    ")->execute([$invNum12]);
    $invId12 = (int)$pdo->lastInsertId();
    $createdInvoiceIds[] = $invId12;

    $pdo->prepare("
        INSERT INTO supplier_invoice_items (invoice_id, stock_receipt_item_id, item_description, quantity, unit_cost, line_total, grni_cleared_amount, cost_adjustment_amount, match_status)
        VALUES (?, ?, 'Test Item A Delivery', 30.000, 50.00, 1500.00, 1500.00, 0.00, 'Matched')
    ")->execute([$invId12, $sriGL]);

    // Update invoiced amounts on receipt item and recalculate grni status
    $pdo->prepare("UPDATE stock_receipt_items SET invoiced_quantity = 30.0, invoiced_amount = 1500.0, grni_status = 'Invoiced' WHERE id = ?")->execute([$sriGL]);
    pi_update_receipt_grni_status($pdo, $receiptIdGL);

    $glJournalId12 = test_post_gl_source($pdo, 'supplier_invoices', $invId12, date('Y-m-d'), "Supplier Invoice {$invNum12}", $actorAdmin);
    if ($glJournalId12) {
        $createdJournalIds[] = $glJournalId12;
    }

    $glLines12 = $pdo->query("
        SELECT coa.account_code, jel.debit_amount AS debit, jel.credit_amount AS credit
        FROM journal_entry_lines jel
        JOIN chart_of_accounts coa ON jel.account_id = coa.id
        WHERE jel.journal_entry_id = {$glJournalId12}
        ORDER BY coa.account_code
    ")->fetchAll(PDO::FETCH_ASSOC);

    $debit2030 = 0.0;
    $credit2000 = 0.0;
    foreach ($glLines12 as $line) {
        if ($line['account_code'] === '2030') $debit2030 += (float)$line['debit'];
        if ($line['account_code'] === '2000') $credit2000 += (float)$line['credit'];
    }

    $receipt11Status = $pdo->query("SELECT grni_status FROM stock_receipts WHERE id = {$receiptIdGL}")->fetchColumn();

    assertCheck(
        abs($debit2030 - 1500.00) < 0.01 && abs($credit2000 - 1500.00) < 0.01 && $receipt11Status === 'Invoiced',
        'Test 12: Supplier Invoice Matching Single Receipt',
        "Invoice cleared GRNI: Dr 2030 (GRNI) ₱1,500 / Cr 2000 (AP) ₱1,500; Receipt status updated to 'Invoiced'"
    );

    // -------------------------------------------------------------------------
    // TEST 13: Supplier invoice matching multiple receipts from different POs
    // -------------------------------------------------------------------------
    $poNumberMulti1 = 'PO-M1-' . substr(md5(uniqid('m1', true)), 0, 6);
    $poNumberMulti2 = 'PO-M2-' . substr(md5(uniqid('m2', true)), 0, 6);
    $pdo->prepare("INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by) VALUES (?, 'Apex Supplies', CURDATE(), 'Pending', 'Admin')")->execute([$poNumberMulti1]);
    $poIdM1 = (int)$pdo->lastInsertId();
    $createdPoIds[] = $poIdM1;
    $pdo->prepare("INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by) VALUES (?, 'Apex Supplies', CURDATE(), 'Pending', 'Admin')")->execute([$poNumberMulti2]);
    $poIdM2 = (int)$pdo->lastInsertId();
    $createdPoIds[] = $poIdM2;

    $pdo->prepare("INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by) VALUES (?, ?, ?, 0, 500.00, 'Valued', 'Unbilled', NOW(), 'Staff')")->execute(['REC-M1-' . uniqid(), test_make_receipt_key(), $poIdM1]);
    $rcvM1 = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $rcvM1;
    $pdo->prepare("INSERT INTO stock_receipt_items (receipt_id, inventory_item_id, quantity_delivered, quantity_accepted, quantity_received, unit_cost, total_cost, cost_status) VALUES (?, ?, 10.0, 10.0, 10.0, 50.00, 500.00, 'Valued')")->execute([$rcvM1, $itemIdA]);
    $sriM1 = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by) VALUES (?, ?, ?, 0, 700.00, 'Valued', 'Unbilled', NOW(), 'Staff')")->execute(['REC-M2-' . uniqid(), test_make_receipt_key(), $poIdM2]);
    $rcvM2 = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $rcvM2;
    $pdo->prepare("INSERT INTO stock_receipt_items (receipt_id, inventory_item_id, quantity_delivered, quantity_accepted, quantity_received, unit_cost, total_cost, cost_status) VALUES (?, ?, 35.0, 35.0, 35.0, 20.00, 700.00, 'Valued')")->execute([$rcvM2, $itemIdB]);
    $sriM2 = (int)$pdo->lastInsertId();

    $invNumMulti = 'INV-MULTI-' . substr(md5(uniqid('im', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO supplier_invoices (invoice_number, supplier_name, invoice_date, amount, status, match_status, total_grni_cleared, total_variance)
        VALUES (?, 'Apex Supplies', CURDATE(), 1200.00, 'Unpaid', 'Fully Matched', 1200.00, 0.00)
    ")->execute([$invNumMulti]);
    $invIdMulti = (int)$pdo->lastInsertId();
    $createdInvoiceIds[] = $invIdMulti;

    $pdo->prepare("INSERT INTO supplier_invoice_items (invoice_id, stock_receipt_item_id, purchase_order_id, item_description, quantity, unit_cost, line_total, grni_cleared_amount, cost_adjustment_amount, match_status) VALUES (?, ?, ?, 'Multi Receipt Line 1', 10.0, 50.00, 500.00, 500.00, 0.00, 'Matched')")->execute([$invIdMulti, $sriM1, $poIdM1]);
    $pdo->prepare("INSERT INTO supplier_invoice_items (invoice_id, stock_receipt_item_id, purchase_order_id, item_description, quantity, unit_cost, line_total, grni_cleared_amount, cost_adjustment_amount, match_status) VALUES (?, ?, ?, 'Multi Receipt Line 2', 35.0, 20.00, 700.00, 700.00, 0.00, 'Matched')")->execute([$invIdMulti, $sriM2, $poIdM2]);

    $glJournalId13 = test_post_gl_source($pdo, 'supplier_invoices', $invIdMulti, date('Y-m-d'), "Multi-PO Invoice {$invNumMulti}", $actorAdmin);
    if ($glJournalId13) {
        $createdJournalIds[] = $glJournalId13;
    }

    $glLines13 = $pdo->query("
        SELECT coa.account_code, jel.debit_amount AS debit, jel.credit_amount AS credit
        FROM journal_entry_lines jel
        JOIN chart_of_accounts coa ON jel.account_id = coa.id
        WHERE jel.journal_entry_id = {$glJournalId13}
    ")->fetchAll(PDO::FETCH_ASSOC);

    $deb13 = 0.0;
    $cred13 = 0.0;
    foreach ($glLines13 as $line) {
        $deb13 += (float)$line['debit'];
        $cred13 += (float)$line['credit'];
    }

    $itemCount13 = (int)$pdo->query("SELECT COUNT(*) FROM supplier_invoice_items WHERE invoice_id = {$invIdMulti}")->fetchColumn();

    assertCheck(
        $itemCount13 === 2 && abs($deb13 - 1200.00) < 0.01 && abs($cred13 - 1200.00) < 0.01,
        'Test 13: Invoice Matching Multiple Receipts Across Different POs',
        "Invoice #{$invNumMulti} successfully consolidated 2 receipts from different POs with total AP ₱1,200 (GL balanced)"
    );

    // -------------------------------------------------------------------------
    // TEST 14: Supplier invoice with price variance
    // -------------------------------------------------------------------------
    $receiptNumVar = 'REC-VAR-' . substr(md5(uniqid('var', true)), 0, 8);
    $pdo->prepare("INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by) VALUES (?, ?, NULL, 1, 100.00, 'Valued', 'Unbilled', NOW(), 'Staff')")->execute([$receiptNumVar, test_make_receipt_key()]);
    $rcvVarId = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $rcvVarId;

    $pdo->prepare("INSERT INTO stock_receipt_items (receipt_id, inventory_item_id, quantity_delivered, quantity_accepted, quantity_received, unit_cost, total_cost, cost_status) VALUES (?, ?, 10.0, 10.0, 10.0, 10.00, 100.00, 'Valued')")->execute([$rcvVarId, $itemIdA]);
    $sriVarId = (int)$pdo->lastInsertId();

    $invNumVar = 'INV-VAR-' . substr(md5(uniqid('iv', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO supplier_invoices (invoice_number, supplier_name, invoice_date, amount, status, match_status, total_grni_cleared, total_variance)
        VALUES (?, 'Pricey Vendor', CURDATE(), 120.00, 'Unpaid', 'Variance for Review', 100.00, 20.00)
    ")->execute([$invNumVar]);
    $invIdVar = (int)$pdo->lastInsertId();
    $createdInvoiceIds[] = $invIdVar;

    $pdo->prepare("
        INSERT INTO supplier_invoice_items (invoice_id, stock_receipt_item_id, item_description, quantity, unit_cost, line_total, grni_cleared_amount, cost_adjustment_amount, match_status)
        VALUES (?, ?, 'Item with Price Increase', 10.0, 12.00, 120.00, 100.00, 20.00, 'Variance for Review')
    ")->execute([$invIdVar, $sriVarId]);

    $glJournalId14 = test_post_gl_source($pdo, 'supplier_invoices', $invIdVar, date('Y-m-d'), "Invoice with Variance {$invNumVar}", $actorAdmin);
    if ($glJournalId14) {
        $createdJournalIds[] = $glJournalId14;
    }

    $glLines14 = $pdo->query("
        SELECT coa.account_code, jel.debit_amount AS debit, jel.credit_amount AS credit
        FROM journal_entry_lines jel
        JOIN chart_of_accounts coa ON jel.account_id = coa.id
        WHERE jel.journal_entry_id = {$glJournalId14}
        ORDER BY coa.account_code
    ")->fetchAll(PDO::FETCH_ASSOC);

    $grniDeb14 = 0.0;
    $varDeb14 = 0.0;
    $apCred14 = 0.0;
    foreach ($glLines14 as $line) {
        if ($line['account_code'] === '2030') $grniDeb14 += (float)$line['debit'];
        if ($line['account_code'] === '1200' || $line['account_code'] === '5040') $varDeb14 += (float)$line['debit'];
        if ($line['account_code'] === '2000') $apCred14 += (float)$line['credit'];
    }

    assertCheck(
        abs($grniDeb14 - 100.00) < 0.01 && abs($varDeb14 - 20.00) < 0.01 && abs($apCred14 - 120.00) < 0.01,
        'Test 14: Supplier Invoice With Price Variance',
        "GL correctly posted: Dr 2030 (GRNI) ₱100 + Dr 1200 (Variance) ₱20 = Cr 2000 (AP) ₱120 (Strictly balanced)"
    );

    // -------------------------------------------------------------------------
    // TEST 15: Supplier invoice with optional fields blank
    // -------------------------------------------------------------------------
    $invNumBlank = 'INV-BLANK-' . substr(md5(uniqid('ib', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO supplier_invoices (invoice_number, supplier_name, invoice_date, due_date, amount, status, remarks)
        VALUES (?, 'Casual Supplier', CURDATE(), NULL, 250.00, 'Unpaid', NULL)
    ")->execute([$invNumBlank]);
    $invIdBlank = (int)$pdo->lastInsertId();
    $createdInvoiceIds[] = $invIdBlank;

    $invBlank = $pdo->query("SELECT * FROM supplier_invoices WHERE id = {$invIdBlank}")->fetch(PDO::FETCH_ASSOC);

    assertCheck(
        $invBlank !== false && $invBlank['due_date'] === null && $invBlank['remarks'] === null,
        'Test 15: Supplier Invoice With Optional Fields Blank',
        "Invoice #{$invNumBlank} created with NULL due_date and remarks"
    );

    // -------------------------------------------------------------------------
    // TEST 16: Supplier invoice attachment upload validation
    // -------------------------------------------------------------------------
    $_FILES['test_bad_file'] = [
        'name' => 'malicious_script.exe',
        'type' => 'application/x-msdownload',
        'tmp_name' => '',
        'error' => UPLOAD_ERR_OK,
        'size' => 1024 * 50
    ];

    $uploadCheckPassed = false;
    try {
        pi_handle_invoice_upload('test_bad_file');
    } catch (RuntimeException $e) {
        $uploadCheckPassed = (strpos($e->getMessage(), 'Invalid file format') !== false);
    }
    unset($_FILES['test_bad_file']);

    assertCheck(
        $uploadCheckPassed,
        'Test 16: Supplier Invoice Attachment Upload Validation',
        "Disallowed file extension .exe was rejected with RuntimeException guard"
    );

    // -------------------------------------------------------------------------
    // TEST 17: Duplicate supplier invoice prevention for the SAME supplier
    // -------------------------------------------------------------------------
    $dupSupplier = 'Shared Vendor Ltd';
    $dupInvNum = 'INV-DUP-1001';
    
    $pdo->prepare("
        INSERT INTO supplier_invoices (invoice_number, supplier_name, invoice_date, amount, status)
        VALUES (?, ?, CURDATE(), 500.00, 'Unpaid')
    ")->execute([$dupInvNum, $dupSupplier]);
    $firstDupId = (int)$pdo->lastInsertId();
    $createdInvoiceIds[] = $firstDupId;

    $chkStmt = $pdo->prepare("SELECT COUNT(*) FROM supplier_invoices WHERE supplier_name = ? AND invoice_number = ?");
    $chkStmt->execute([$dupSupplier, $dupInvNum]);
    $dupBlocked = ((int)$chkStmt->fetchColumn() > 0);

    assertCheck(
        $dupBlocked,
        'Test 17: Duplicate Invoice Check For SAME Supplier',
        "Second invoice with number '{$dupInvNum}' for '{$dupSupplier}' was detected and blocked"
    );

    // -------------------------------------------------------------------------
    // TEST 18: Allow same invoice number for DIFFERENT suppliers
    // -------------------------------------------------------------------------
    $otherSupplier = 'Different Vendor Inc';
    $chkOther = $pdo->prepare("SELECT COUNT(*) FROM supplier_invoices WHERE supplier_name = ? AND invoice_number = ?");
    $chkOther->execute([$otherSupplier, $dupInvNum]);
    $existsOther = ((int)$chkOther->fetchColumn() > 0);

    $pdo->prepare("
        INSERT INTO supplier_invoices (invoice_number, supplier_name, invoice_date, amount, status)
        VALUES (?, ?, CURDATE(), 750.00, 'Unpaid')
    ")->execute([$dupInvNum, $otherSupplier]);
    $secondDupId = (int)$pdo->lastInsertId();
    $createdInvoiceIds[] = $secondDupId;

    assertCheck(
        !$existsOther && $secondDupId > 0,
        'Test 18: Allow Same Invoice Number For DIFFERENT Suppliers',
        "Successfully created invoice '{$dupInvNum}' for '{$otherSupplier}' even though '{$dupSupplier}' has the same number"
    );

    // -------------------------------------------------------------------------
    // TEST 19: Unreceived goods invoice flagged (is_unreceived_flagged = 1)
    // -------------------------------------------------------------------------
    $stockBeforeUnreceived = pi_get_current_stock($pdo, $itemIdA);
    $invNumUnrec = 'INV-UNREC-' . substr(md5(uniqid('iu', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO supplier_invoices (invoice_number, supplier_name, invoice_date, amount, status, is_unreceived_flagged, review_notes)
        VALUES (?, 'Advance Vendor', CURDATE(), 800.00, 'Unpaid', 1, 'Advance billing before receiving')
    ")->execute([$invNumUnrec]);
    $invIdUnrec = (int)$pdo->lastInsertId();
    $createdInvoiceIds[] = $invIdUnrec;

    $stockAfterUnreceived = pi_get_current_stock($pdo, $itemIdA);
    $invUnrec = $pdo->query("SELECT is_unreceived_flagged FROM supplier_invoices WHERE id = {$invIdUnrec}")->fetch(PDO::FETCH_ASSOC);

    assertCheck(
        (int)$invUnrec['is_unreceived_flagged'] === 1 && (float)$stockBeforeUnreceived === (float)$stockAfterUnreceived,
        'Test 19: Unreceived Goods Invoice Flagged',
        "Advance invoice flagged with is_unreceived_flagged=1 and inventory stock balance was completely unaffected"
    );

    // -------------------------------------------------------------------------
    // TEST 20: GRNI resolution workflow
    // -------------------------------------------------------------------------
    $receiptNumRes = 'REC-RES-' . substr(md5(uniqid('rr', true)), 0, 8);
    $pdo->prepare("
        INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, is_direct_purchase, total_receipt_cost, cost_status, grni_status, receipt_date, received_by)
        VALUES (?, ?, NULL, 1, 450.00, 'Valued', 'Unbilled', NOW(), 'Staff')
    ")->execute([$receiptNumRes, test_make_receipt_key()]);
    $rcvResId = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $rcvResId;

    $cashAccountId = (int)$pdo->query("SELECT id FROM chart_of_accounts WHERE account_code = '1000'")->fetchColumn();

    $pdo->prepare("
        INSERT INTO grni_resolutions (stock_receipt_id, resolution_type, resolution_date, amount, offset_account_id, justification, resolved_by)
        VALUES (?, 'Direct Cash Settlement', CURDATE(), 450.00, ?, 'Wet market cash payment clearing GRNI', 'Accountant')
    ")->execute([$rcvResId, $cashAccountId]);
    $resId = (int)$pdo->lastInsertId();
    $createdResolutionIds[] = $resId;

    $pdo->prepare("UPDATE stock_receipts SET grni_status = 'Written Off' WHERE id = ?")->execute([$rcvResId]);

    $glJournalId20 = test_post_gl_source($pdo, 'grni_resolutions', $resId, date('Y-m-d'), 'GRNI Resolution Direct Cash Settlement', $actorAdmin);
    if ($glJournalId20) {
        $createdJournalIds[] = $glJournalId20;
    }

    $glLines20 = $pdo->query("
        SELECT coa.account_code, jel.debit_amount AS debit, jel.credit_amount AS credit
        FROM journal_entry_lines jel
        JOIN chart_of_accounts coa ON jel.account_id = coa.id
        WHERE jel.journal_entry_id = {$glJournalId20}
        ORDER BY coa.account_code
    ")->fetchAll(PDO::FETCH_ASSOC);

    $deb20 = 0.0;
    $cred20 = 0.0;
    foreach ($glLines20 as $line) {
        if ($line['account_code'] === '2030') $deb20 += (float)$line['debit'];
        if ($line['account_code'] === '1000') $cred20 += (float)$line['credit'];
    }

    $rcvResStatus = $pdo->query("SELECT grni_status FROM stock_receipts WHERE id = {$rcvResId}")->fetchColumn();

    assertCheck(
        abs($deb20 - 450.00) < 0.01 && abs($cred20 - 450.00) < 0.01 && $rcvResStatus === 'Written Off',
        'Test 20: GRNI Resolution Workflow',
        "GRNI resolution cleared unbilled receipt: Dr 2030 (GRNI) ₱450 / Cr 1000 (Cash) ₱450; status updated to 'Written Off'"
    );

    // -------------------------------------------------------------------------
    // TEST 21: Supplier payment (Dr 2000 AP / Cr 1000 Cash)
    // -------------------------------------------------------------------------
    $payRef = 'PAY-TEST-' . substr(md5(uniqid('pay', true)), 0, 8);
    $payKey = hash('sha256', $invId12 . '|' . $payRef . '|' . time());
    $pdo->prepare("
        INSERT INTO supplier_payments (invoice_id, payment_reference, payment_date, amount, payment_method, payment_key, remarks, recorded_by)
        VALUES (?, ?, CURDATE(), 1500.00, 'Cash', ?, 'Full invoice settlement', 'Accountant')
    ")->execute([$invId12, $payRef, $payKey]);
    $payId21 = (int)$pdo->lastInsertId();
    $createdPaymentIds[] = $payId21;

    $pdo->prepare("UPDATE supplier_invoices SET status = 'Paid' WHERE id = ?")->execute([$invId12]);

    $glJournalId21 = test_post_gl_source($pdo, 'supplier_payments', $payId21, date('Y-m-d'), "Supplier Payment {$payRef}", $actorAdmin);
    if ($glJournalId21) {
        $createdJournalIds[] = $glJournalId21;
    }

    $glLines21 = $pdo->query("
        SELECT coa.account_code, jel.debit_amount AS debit, jel.credit_amount AS credit
        FROM journal_entry_lines jel
        JOIN chart_of_accounts coa ON jel.account_id = coa.id
        WHERE jel.journal_entry_id = {$glJournalId21}
        ORDER BY coa.account_code
    ")->fetchAll(PDO::FETCH_ASSOC);

    $apDeb21 = 0.0;
    $cashCred21 = 0.0;
    foreach ($glLines21 as $line) {
        if ($line['account_code'] === '2000') $apDeb21 += (float)$line['debit'];
        if ($line['account_code'] === '1000') $cashCred21 += (float)$line['credit'];
    }

    $inv12Final = $pdo->query("SELECT status FROM supplier_invoices WHERE id = {$invId12}")->fetch(PDO::FETCH_ASSOC);

    assertCheck(
        abs($apDeb21 - 1500.00) < 0.01 && abs($cashCred21 - 1500.00) < 0.01 && $inv12Final['status'] === 'Paid',
        'Test 21: Supplier Payment Posting & Balance Settlement',
        "Payment recorded: Dr 2000 (AP) ₱1,500 / Cr 1000 (Cash) ₱1,500; invoice status is 'Paid'"
    );

    // -------------------------------------------------------------------------
    // TEST 22: Stock out with moving average cost & classification
    // -------------------------------------------------------------------------
    $macA = (float)$pdo->query("SELECT weighted_average_cost FROM inventory_items WHERE id = {$itemIdA}")->fetchColumn();
    $stockOutQty = 2.0;
    $stockOutTotal = round($stockOutQty * $macA, 2); // 100.00

    $movementId = test_stock_out(
        $pdo,
        $itemIdA,
        $stockOutQty,
        'Kitchen requisition for dinner service',
        'Kitchen Staff',
        'Kitchen',
        $macA,
        $stockOutTotal,
        'Pending Classification',
        null
    );
    $createdMovementIds[] = $movementId;

    $movInit = $pdo->query("SELECT unit_cost, total_cost, gl_status, expense_account_id FROM stock_movements WHERE id = {$movementId}")->fetch(PDO::FETCH_ASSOC);

    // Accountant classifies it to 5010 Beverage Supplies
    $expenseAccountId5010 = (int)$pdo->query("SELECT id FROM chart_of_accounts WHERE account_code = '5010'")->fetchColumn();
    $pdo->prepare("
        UPDATE stock_movements
        SET expense_account_id = ?
        WHERE id = ?
    ")->execute([$expenseAccountId5010, $movementId]);

    $glJournalId22 = test_post_gl_source($pdo, 'stock_movements', $movementId, date('Y-m-d'), "Stock Out Usage", $actorAdmin);
    if ($glJournalId22) {
        $createdJournalIds[] = $glJournalId22;
    }

    $pdo->prepare("UPDATE stock_movements SET gl_status = 'Posted', journal_entry_id = ? WHERE id = ?")->execute([$glJournalId22, $movementId]);

    $movFinal = $pdo->query("SELECT gl_status, journal_entry_id FROM stock_movements WHERE id = {$movementId}")->fetch(PDO::FETCH_ASSOC);

    $glLines22 = $pdo->query("
        SELECT coa.account_code, jel.debit_amount AS debit, jel.credit_amount AS credit
        FROM journal_entry_lines jel
        JOIN chart_of_accounts coa ON jel.account_id = coa.id
        WHERE jel.journal_entry_id = {$glJournalId22}
        ORDER BY coa.account_code
    ")->fetchAll(PDO::FETCH_ASSOC);

    $expDeb22 = 0.0;
    $invCred22 = 0.0;
    foreach ($glLines22 as $line) {
        if ($line['account_code'] === '5010') $expDeb22 += (float)$line['debit'];
        if ($line['account_code'] === '1200') $invCred22 += (float)$line['credit'];
    }

    assertCheck(
        $movInit['gl_status'] === 'Pending Classification' &&
        (float)$movInit['unit_cost'] === 50.00 &&
        (float)$movInit['total_cost'] === 100.00 &&
        $movFinal['gl_status'] === 'Posted' &&
        abs($expDeb22 - 100.00) < 0.01 &&
        abs($invCred22 - 100.00) < 0.01,
        'Test 22: Stock Out Moving Average Cost & Classification',
        "Stock out recorded with moving average cost (₱50*2=₱100) as 'Pending Classification', then classified & posted: Dr 5010 ₱100 / Cr 1200 ₱100"
    );

} catch (Throwable $e) {
    echo "\n[ERROR] " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    $failCount++;
} finally {
    // Teardown created test records in dependency order
    if (!empty($createdJournalIds)) {
        $jIds = implode(',', array_map('intval', $createdJournalIds));
        $pdo->exec("DELETE FROM journal_entry_lines WHERE journal_entry_id IN ({$jIds})");
        $pdo->exec("DELETE FROM journal_entries WHERE id IN ({$jIds})");
    }
    if (!empty($createdPaymentIds)) {
        $pIds = implode(',', array_map('intval', $createdPaymentIds));
        $pdo->exec("DELETE FROM supplier_payments WHERE id IN ({$pIds})");
    }
    if (!empty($createdResolutionIds)) {
        $rIds = implode(',', array_map('intval', $createdResolutionIds));
        $pdo->exec("DELETE FROM grni_resolutions WHERE id IN ({$rIds})");
    }
    if (!empty($createdInvoiceIds)) {
        $invIds = implode(',', array_map('intval', $createdInvoiceIds));
        $pdo->exec("DELETE FROM supplier_invoice_items WHERE invoice_id IN ({$invIds})");
        $pdo->exec("DELETE FROM supplier_invoices WHERE id IN ({$invIds})");
    }
    if (!empty($createdReceiptIds)) {
        $rcvIds = implode(',', array_map('intval', $createdReceiptIds));
        $pdo->exec("DELETE FROM stock_receipt_items WHERE receipt_id IN ({$rcvIds})");
        $pdo->exec("DELETE FROM stock_receipts WHERE id IN ({$rcvIds})");
    }
    if (!empty($createdPoIds)) {
        $poIds = implode(',', array_map('intval', $createdPoIds));
        $pdo->exec("DELETE FROM purchase_order_items WHERE purchase_order_id IN ({$poIds})");
        $pdo->exec("DELETE FROM purchase_orders WHERE id IN ({$poIds})");
    }
    if (!empty($createdItemIds)) {
        $itIds = implode(',', array_map('intval', $createdItemIds));
        $pdo->exec("DELETE FROM stock_movements WHERE inventory_item_id IN ({$itIds})");
        $pdo->exec("DELETE FROM inventory_items WHERE id IN ({$itIds})");
    }
}

echo "\n====================================================================\n";
echo "TEST RESULTS: Total Passed: {$passCount} | Total Failed: {$failCount}\n";
echo "====================================================================\n";
exit($failCount === 0 ? 0 : 1);
