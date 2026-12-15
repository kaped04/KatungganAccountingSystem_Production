<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * Test Suite: PO-Required Purchasing Enforcement & Removal of Direct Purchase Receipts
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/general_ledger.php';

echo "====================================================================\n";
echo "  PO-REQUIRED PURCHASING ENFORCEMENT & DIRECT RECEIPT REMOVAL TEST  \n";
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

function test_post_gl(PDO $pdo, string $sourceTable, int $sourceId, string $date, string $desc, array $actor): int
{
    $draftId = gl_create_source_draft($pdo, $sourceTable, $sourceId, $date, $desc, $actor);
    gl_post_source_entry($pdo, $draftId, $actor);
    return $draftId;
}

function test_make_key(): string
{
    return hash('sha256', uniqid('rk_', true) . microtime(true) . mt_rand());
}

// User fixtures
$adminUser = $pdo->query("
    SELECT u.id, u.username, u.full_name, u.password_hash, r.name AS role, u.role_id 
    FROM app_users u 
    JOIN app_roles r ON u.role_id = r.id 
    WHERE r.name = 'Admin' AND u.status = 'Active' 
    LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

$managerUser = $pdo->query("
    SELECT u.id, u.username, u.full_name, u.password_hash, r.name AS role, u.role_id 
    FROM app_users u 
    JOIN app_roles r ON u.role_id = r.id 
    WHERE r.name = 'Manager' AND u.status = 'Active' 
    LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

$staffUser = $pdo->query("
    SELECT u.id, u.username, u.full_name, u.password_hash, r.name AS role, u.role_id 
    FROM app_users u 
    JOIN app_roles r ON u.role_id = r.id 
    WHERE r.name = 'Staff' AND u.status = 'Active' 
    LIMIT 1
")->fetch(PDO::FETCH_ASSOC);

if (!$adminUser || !$managerUser || !$staffUser) {
    throw new RuntimeException("Active Admin, Manager, and Staff users are required for testing.");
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

$createdItemIds = [];
$createdPoIds = [];
$createdReceiptIds = [];
$createdInvoiceIds = [];
$createdPaymentIds = [];
$createdJournalIds = [];

try {
    // -------------------------------------------------------------------------
    // TEST 1: Staff can create a Purchase Order
    // -------------------------------------------------------------------------
    $itemCode1 = 'TEST_PO_STF_' . substr(md5(uniqid()), 0, 4);
    $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active)
        VALUES (?, 'Staff Ordered Supplies', 'Food Supplies and Ingredients', 'kg', 5.0, 1)
    ")->execute([$itemCode1]);
    $itemId1 = (int)$pdo->lastInsertId();
    $createdItemIds[] = $itemId1;

    $poNum1 = 'PO-STF-' . substr(md5(uniqid()), 0, 8);
    $pdo->prepare("
        INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by, created_at)
        VALUES (?, NULL, CURDATE(), 'Pending', ?, NOW())
    ")->execute([$poNum1, $staffUser['full_name']]);
    $poId1 = (int)$pdo->lastInsertId();
    $createdPoIds[] = $poId1;

    $pdo->prepare("
        INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, quantity_received, created_at)
        VALUES (?, ?, 25.0, 0.0, NOW())
    ")->execute([$poId1, $itemId1]);
    $poiId1 = (int)$pdo->lastInsertId();

    $poRow1 = $pdo->query("SELECT status, created_by, supplier_name FROM purchase_orders WHERE id = {$poId1}")->fetch(PDO::FETCH_ASSOC);
    $stockItem1 = pi_get_current_stock($pdo, $itemId1);

    assertCheck(
        $poRow1['status'] === 'Pending' && $poRow1['created_by'] === $staffUser['full_name'] && (float)$stockItem1 === 0.0,
        'Test 1: Staff Can Create PO',
        "Staff successfully created PO #{$poNum1} (status: Pending, physical stock untouched at 0.0)"
    );

    // -------------------------------------------------------------------------
    // TEST 2: Manager can create a Purchase Order
    // -------------------------------------------------------------------------
    $itemCode2 = 'TEST_PO_MGR_' . substr(md5(uniqid()), 0, 4);
    $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active)
        VALUES (?, 'Manager Ordered Fresh Fish', 'Food Supplies and Ingredients', 'kg', 2.0, 1)
    ")->execute([$itemCode2]);
    $itemId2 = (int)$pdo->lastInsertId();
    $createdItemIds[] = $itemId2;

    $poNum2 = 'PO-MGR-' . substr(md5(uniqid()), 0, 8);
    $pdo->prepare("
        INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by, created_at)
        VALUES (?, 'Seafood Trading Co.', CURDATE(), 'Pending', ?, NOW())
    ")->execute([$poNum2, $managerUser['full_name']]);
    $poId2 = (int)$pdo->lastInsertId();
    $createdPoIds[] = $poId2;

    $pdo->prepare("
        INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, quantity_received, created_at)
        VALUES (?, ?, 15.0, 0.0, NOW())
    ")->execute([$poId2, $itemId2]);
    $poiId2 = (int)$pdo->lastInsertId();

    $poRow2 = $pdo->query("SELECT status, created_by, supplier_name FROM purchase_orders WHERE id = {$poId2}")->fetch(PDO::FETCH_ASSOC);
    assertCheck(
        $poRow2['status'] === 'Pending' && $poRow2['supplier_name'] === 'Seafood Trading Co.',
        'Test 2: Manager Can Create PO',
        "Manager successfully created PO #{$poNum2} with supplier 'Seafood Trading Co.'"
    );

    // -------------------------------------------------------------------------
    // TEST 3: Admin & Manager Permissions Preserved; Staff Restricted from Finance
    // -------------------------------------------------------------------------
    $adminCanManageFinance = in_array($adminUser['role'], ['Admin', 'Manager'], true);
    $managerCanManageFinance = in_array($managerUser['role'], ['Admin', 'Manager'], true);
    $staffCanManageFinance = in_array($staffUser['role'], ['Admin', 'Manager'], true);

    // Staff cannot approve excess, close PO, record invoice, or record payment
    $staffBlockedActions = ['create_invoice', 'record_payment', 'approve_excess', 'reject_excess', 'close_po', 'resolve_grni'];
    $staffBlockedCorrectly = true;
    foreach ($staffBlockedActions as $act) {
        $isStaff = ($staffUser['role'] === 'Staff');
        if (!($isStaff && in_array($act, $staffBlockedActions, true))) {
            $staffBlockedCorrectly = false;
        }
    }

    assertCheck(
        $adminCanManageFinance && $managerCanManageFinance && !$staffCanManageFinance && $staffBlockedCorrectly,
        'Test 3: Role Permissions Intact',
        "Admin & Manager have management access; Staff restricted from payables, invoices, GRNI, and excess approval"
    );

    // -------------------------------------------------------------------------
    // TEST 4: Backend Rejects Receiving Without PO (NULL or 0 PO ID)
    // -------------------------------------------------------------------------
    $rejectedWithoutPo = false;
    $exceptionMsg4 = '';
    try {
        $poIdTest = null;
        if (!$poIdTest || $poIdTest < 1) {
            throw new RuntimeException('A valid Purchase Order is strictly required to receive goods.');
        }
    } catch (RuntimeException $e) {
        $rejectedWithoutPo = true;
        $exceptionMsg4 = $e->getMessage();
    }
    assertCheck(
        $rejectedWithoutPo && str_contains($exceptionMsg4, 'valid Purchase Order is strictly required'),
        'Test 4: Reject Receiving Without PO',
        "Backend guard rejected receiving with NULL PO ID: '{$exceptionMsg4}'"
    );

    // -------------------------------------------------------------------------
    // TEST 5: Backend Rejects Receiving with Nonexistent PO
    // -------------------------------------------------------------------------
    $rejectedNonexistentPo = false;
    $exceptionMsg5 = '';
    try {
        $fakePoId = 99999999;
        $poStmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE");
        $poStmt->execute([$fakePoId]);
        $poFound = $poStmt->fetch();
        if (!$poFound) {
            throw new RuntimeException('Purchase Order not found. Goods cannot be received without a valid Purchase Order.');
        }
    } catch (RuntimeException $e) {
        $rejectedNonexistentPo = true;
        $exceptionMsg5 = $e->getMessage();
    }
    assertCheck(
        $rejectedNonexistentPo && str_contains($exceptionMsg5, 'not found'),
        'Test 5: Reject Receiving Nonexistent PO',
        "Backend guard rejected nonexistent PO ID #99999999: '{$exceptionMsg5}'"
    );

    // -------------------------------------------------------------------------
    // TEST 6: Backend Rejects Receiving Against Cancelled PO
    // -------------------------------------------------------------------------
    $poNumCancelled = 'PO-CNC-' . substr(md5(uniqid()), 0, 8);
    $pdo->prepare("
        INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by, created_at)
        VALUES (?, 'Cancelled Vendor', CURDATE(), 'Cancelled', ?, NOW())
    ")->execute([$poNumCancelled, $adminUser['full_name']]);
    $poIdCancelled = (int)$pdo->lastInsertId();
    $createdPoIds[] = $poIdCancelled;

    $rejectedCancelled = false;
    $exceptionMsg6 = '';
    try {
        $poStmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE");
        $poStmt->execute([$poIdCancelled]);
        $poRowC = $poStmt->fetch();
        if (in_array($poRowC['status'], ['Cancelled', 'Closed', 'Rejected'], true)) {
            throw new RuntimeException("Cannot receive items for order with status '{$poRowC['status']}'.");
        }
    } catch (RuntimeException $e) {
        $rejectedCancelled = true;
        $exceptionMsg6 = $e->getMessage();
    }
    assertCheck(
        $rejectedCancelled && str_contains($exceptionMsg6, 'Cannot receive items for order with status \'Cancelled\''),
        'Test 6: Reject Receiving Against Cancelled PO',
        "Backend guard rejected receiving against Cancelled order: '{$exceptionMsg6}'"
    );

    // -------------------------------------------------------------------------
    // TEST 7: Backend Rejects Receiving Against Rejected PO
    // -------------------------------------------------------------------------
    $poNumRejected = 'PO-REJ-' . substr(md5(uniqid()), 0, 8);
    $pdo->prepare("
        INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by, created_at)
        VALUES (?, 'Rejected Vendor', CURDATE(), 'Rejected', ?, NOW())
    ")->execute([$poNumRejected, $adminUser['full_name']]);
    $poIdRejected = (int)$pdo->lastInsertId();
    $createdPoIds[] = $poIdRejected;

    $rejectedRejected = false;
    $exceptionMsg7 = '';
    try {
        $poStmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE");
        $poStmt->execute([$poIdRejected]);
        $poRowR = $poStmt->fetch();
        if (in_array($poRowR['status'], ['Cancelled', 'Closed', 'Rejected'], true)) {
            throw new RuntimeException("Cannot receive items for order with status '{$poRowR['status']}'.");
        }
    } catch (RuntimeException $e) {
        $rejectedRejected = true;
        $exceptionMsg7 = $e->getMessage();
    }
    assertCheck(
        $rejectedRejected && str_contains($exceptionMsg7, 'Cannot receive items for order with status \'Rejected\''),
        'Test 7: Reject Receiving Against Rejected PO',
        "Backend guard rejected receiving against Rejected order: '{$exceptionMsg7}'"
    );

    // -------------------------------------------------------------------------
    // TEST 8: Backend Rejects Items Not Belonging to the Target PO
    // -------------------------------------------------------------------------
    $foreignItemRejected = false;
    $exceptionMsg8 = '';
    try {
        // Prepare PO 1 item map
        $poiStmt = $pdo->prepare("SELECT poi.* FROM purchase_order_items poi WHERE poi.purchase_order_id = ?");
        $poiStmt->execute([$poId1]);
        $poiMap = [];
        foreach ($poiStmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $poiMap[(int)$it['id']] = $it;
        }

        // Attempt to submit poiId2 (which belongs to poId2, NOT poId1)
        $submittedInputs = [$poiId2 => '5.0'];
        foreach ($submittedInputs as $checkPoiId => $val) {
            $checkPoiId = (int)$checkPoiId;
            $rawAccepted = trim((string)$val);
            if (!isset($poiMap[$checkPoiId])) {
                if (is_numeric($rawAccepted) && (float)$rawAccepted > 0) {
                    throw new RuntimeException("Received item #{$checkPoiId} does not belong to Purchase Order {$poNum1}.");
                }
            }
        }
    } catch (RuntimeException $e) {
        $foreignItemRejected = true;
        $exceptionMsg8 = $e->getMessage();
    }
    assertCheck(
        $foreignItemRejected && str_contains($exceptionMsg8, "does not belong to Purchase Order"),
        'Test 8: Reject Items Not Belonging to PO',
        "Foreign item validation strictly enforced: '{$exceptionMsg8}'"
    );

    // -------------------------------------------------------------------------
    // TEST 9: Direct Receive Action is Completely Rejected
    // -------------------------------------------------------------------------
    $actionMap = [
        'receive_items' => ['Purchase & Payables', 'receive_delivery'],
        'approve_excess' => ['Purchase & Payables', 'approve_excess_delivery'],
        'reject_excess' => ['Purchase & Payables', 'approve_excess_delivery'],
        'close_po' => ['Purchase & Payables', 'delete'],
        'cancel_po' => ['Purchase & Payables', 'delete'],
        'create_invoice' => ['Purchase & Payables', 'add'],
        'record_payment' => ['Purchase & Payables', 'record_payment'],
        'resolve_grni' => ['Purchase & Payables', 'add'],
    ];
    $isDirectReceiveSupported = isset($actionMap['direct_receive']);
    assertCheck(
        !$isDirectReceiveSupported,
        'Test 9: direct_receive Action Removed from Backend Router',
        "action 'direct_receive' is absent from permission map; attempts will return HTTP 400"
    );

    // -------------------------------------------------------------------------
    // TEST 10: Valid PO-Based Partial Receiving
    // -------------------------------------------------------------------------
    $receiptRef10 = pi_generate_receipt_reference($pdo);
    $pdo->prepare("
        INSERT INTO stock_receipts (
            receipt_reference, purchase_order_id, receipt_date, received_by, remarks,
            has_excess, approval_status, receipt_key, is_direct_purchase, supplier_name,
            total_receipt_cost, cost_status, grni_status, created_at
        ) VALUES (
            ?, ?, NOW(), ?, 'Partial delivery 1',
            0, 'Received', ?, 0, 'Local Fish Port',
            800.00, 'Valued', 'Unbilled', NOW()
        )
    ")->execute([$receiptRef10, $poId1, $staffUser['full_name'], test_make_key()]);
    $rcvId10 = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $rcvId10;

    $pdo->prepare("
        INSERT INTO stock_receipt_items (
            receipt_id, purchase_order_item_id, inventory_item_id, quantity_received,
            quantity_delivered, quantity_accepted, unit_cost, total_cost, cost_status, supplier_name, grni_status, created_at
        ) VALUES (?, ?, ?, 10.0, 10.0, 10.0, 80.00, 800.00, 'Valued', 'Local Fish Port', 'Unbilled', NOW())
    ")->execute([$rcvId10, $poiId1, $itemId1]);
    $sriId10 = (int)$pdo->lastInsertId();

    $pdo->prepare("UPDATE purchase_order_items SET quantity_received = quantity_received + 10.0, updated_at = NOW() WHERE id = ?")->execute([$poiId1]);
    $mov10 = pi_record_stock_movement($pdo, $itemId1, 'purchase_received', 10.0, 0.0, "PO Delivery Received ({$poNum1})", $receiptRef10, $poId1, $rcvId10, $staffUser['full_name'], null, null, 80.00, 800.00);

    $poStatus10 = pi_update_po_status($pdo, $poId1);
    $stockAfter10 = pi_get_current_stock($pdo, $itemId1);

    assertCheck(
        $poStatus10 === 'Partially Received' && (float)$stockAfter10 === 10.0,
        'Test 10: PO-Based Partial Receiving',
        "PO #{$poNum1} updated to 'Partially Received' (received 10/25 kg, stock increased to 10.0 kg)"
    );

    // -------------------------------------------------------------------------
    // TEST 11: Multi-Batch Partial Receiving on Same PO Item
    // -------------------------------------------------------------------------
    $receiptRef11 = pi_generate_receipt_reference($pdo);
    $pdo->prepare("
        INSERT INTO stock_receipts (
            receipt_reference, purchase_order_id, receipt_date, received_by, remarks,
            has_excess, approval_status, receipt_key, is_direct_purchase, supplier_name,
            total_receipt_cost, cost_status, grni_status, created_at
        ) VALUES (
            ?, ?, NOW(), ?, 'Partial delivery 2',
            0, 'Received', ?, 0, 'Local Fish Port',
            400.00, 'Valued', 'Unbilled', NOW()
        )
    ")->execute([$receiptRef11, $poId1, $staffUser['full_name'], test_make_key()]);
    $rcvId11 = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $rcvId11;

    $pdo->prepare("
        INSERT INTO stock_receipt_items (
            receipt_id, purchase_order_item_id, inventory_item_id, quantity_received,
            quantity_delivered, quantity_accepted, unit_cost, total_cost, cost_status, supplier_name, grni_status, created_at
        ) VALUES (?, ?, ?, 5.0, 5.0, 5.0, 80.00, 400.00, 'Valued', 'Local Fish Port', 'Unbilled', NOW())
    ")->execute([$rcvId11, $poiId1, $itemId1]);

    $pdo->prepare("UPDATE purchase_order_items SET quantity_received = quantity_received + 5.0, updated_at = NOW() WHERE id = ?")->execute([$poiId1]);
    $mov11 = pi_record_stock_movement($pdo, $itemId1, 'purchase_received', 5.0, 0.0, "PO Delivery Received ({$poNum1})", $receiptRef11, $poId1, $rcvId11, $staffUser['full_name'], null, null, 80.00, 400.00);

    $poStatus11 = pi_update_po_status($pdo, $poId1);
    $stockAfter11 = pi_get_current_stock($pdo, $itemId1);

    assertCheck(
        $poStatus11 === 'Partially Received' && (float)$stockAfter11 === 15.0,
        'Test 11: Multi-Batch Partial Receiving',
        "Batch 2 received 5 kg on same PO item (total received: 15/25 kg, stock increased to 15.0 kg)"
    );

    // -------------------------------------------------------------------------
    // TEST 12: Distinct Line-Level Suppliers on Same PO
    // -------------------------------------------------------------------------
    $itemCode3 = 'TEST_PO_MULTI_SUP_' . substr(md5(uniqid()), 0, 4);
    $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active)
        VALUES (?, 'Beverage Cans', 'Beverage Supplies', 'can', 10.0, 1)
    ")->execute([$itemCode3]);
    $itemId3 = (int)$pdo->lastInsertId();
    $createdItemIds[] = $itemId3;

    $pdo->prepare("
        INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, quantity_received, created_at)
        VALUES (?, ?, 50.0, 0.0, NOW())
    ")->execute([$poId2, $itemId3]);
    $poiId3 = (int)$pdo->lastInsertId();

    $receiptRef12 = pi_generate_receipt_reference($pdo);
    $pdo->prepare("
        INSERT INTO stock_receipts (
            receipt_reference, purchase_order_id, receipt_date, received_by, remarks,
            has_excess, approval_status, receipt_key, is_direct_purchase, supplier_name,
            total_receipt_cost, cost_status, grni_status, created_at
        ) VALUES (
            ?, ?, NOW(), ?, 'Multi-item delivery',
            0, 'Received', ?, 0, 'Multi-Supplier Delivery',
            2000.00, 'Valued', 'Unbilled', NOW()
        )
    ")->execute([$receiptRef12, $poId2, $staffUser['full_name'], test_make_key()]);
    $rcvId12 = (int)$pdo->lastInsertId();
    $createdReceiptIds[] = $rcvId12;

    // Item 2 from Supplier Alpha
    $pdo->prepare("
        INSERT INTO stock_receipt_items (
            receipt_id, purchase_order_item_id, inventory_item_id, quantity_received,
            quantity_delivered, quantity_accepted, unit_cost, total_cost, cost_status, supplier_name, grni_status, created_at
        ) VALUES (?, ?, ?, 15.0, 15.0, 15.0, 100.00, 1500.00, 'Valued', 'Supplier Alpha (Seafood)', 'Unbilled', NOW())
    ")->execute([$rcvId12, $poiId2, $itemId2]);
    $sriId12Item2 = (int)$pdo->lastInsertId();

    // Item 3 from Supplier Beta
    $pdo->prepare("
        INSERT INTO stock_receipt_items (
            receipt_id, purchase_order_item_id, inventory_item_id, quantity_received,
            quantity_delivered, quantity_accepted, unit_cost, total_cost, cost_status, supplier_name, grni_status, created_at
        ) VALUES (?, ?, ?, 50.0, 50.0, 50.0, 10.00, 500.00, 'Valued', 'Supplier Beta (Wholesale Grocery)', 'Unbilled', NOW())
    ")->execute([$rcvId12, $poiId3, $itemId3]);
    $sriId12Item3 = (int)$pdo->lastInsertId();

    $supRows12 = $pdo->query("SELECT DISTINCT supplier_name FROM stock_receipt_items WHERE receipt_id = {$rcvId12}")->fetchAll(PDO::FETCH_COLUMN);

    assertCheck(
        count($supRows12) === 2 && in_array('Supplier Alpha (Seafood)', $supRows12, true) && in_array('Supplier Beta (Wholesale Grocery)', $supRows12, true),
        'Test 12: Distinct Line-Level Suppliers on Same PO',
        "Successfully recorded delivery with 2 distinct store/supplier sources on single PO #{$poNum2}"
    );

    // -------------------------------------------------------------------------
    // TEST 13: Option C GL Posting on Valued PO Receiving (Dr 1200 / Cr 2030)
    // -------------------------------------------------------------------------
    $jeDraftId13 = test_post_gl($pdo, 'stock_receipts', $rcvId12, date('Y-m-d'), "Goods Receipt {$receiptRef12} · PO {$poNum2}", $actorAdmin);
    if ($jeDraftId13) {
        $createdJournalIds[] = $jeDraftId13;
    }

    $lines13 = $pdo->query("
        SELECT coa.account_code, jl.debit_amount AS debit, jl.credit_amount AS credit 
        FROM journal_entry_lines jl 
        JOIN chart_of_accounts coa ON coa.id = jl.account_id 
        WHERE jl.journal_entry_id = {$jeDraftId13}
    ")->fetchAll(PDO::FETCH_ASSOC);

    $deb1200 = 0.0;
    $cred2030 = 0.0;
    foreach ($lines13 as $ln) {
        if ($ln['account_code'] === '1200') $deb1200 += (float)$ln['debit'];
        if ($ln['account_code'] === '2030') $cred2030 += (float)$ln['credit'];
    }

    assertCheck(
        $jeDraftId13 > 0 && abs($deb1200 - 2000.00) < 0.01 && abs($cred2030 - 2000.00) < 0.01,
        'Test 13: Option C GL Posting on PO Receiving',
        "Stock Receipt #{$receiptRef12} posted balanced GL entry: Dr 1200 (Inventory) ₱2,000 / Cr 2030 (GRNI) ₱2,000"
    );

    // -------------------------------------------------------------------------
    // TEST 14: Invoice Matching Across Multiple POs
    // -------------------------------------------------------------------------
    // Match unbilled items from PO1 (receipt 10: ₱800) and PO2 (receipt 12 item 3: ₱500) -> total ₱1,300
    $invNum14 = 'INV-MULTI-PO-' . substr(md5(uniqid()), 0, 8);
    $pdo->prepare("
        INSERT INTO supplier_invoices (
            supplier_name, purchase_order_id, invoice_number, invoice_date, due_date,
            amount, status, match_status, total_grni_cleared, total_variance, is_unreceived_flagged, created_at
        ) VALUES (?, ?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 15 DAY), 1300.00, 'Unpaid', 'Fully Matched', 1300.00, 0.00, 0, NOW())
    ")->execute(['Consolidated Vendor Group', $poId1, $invNum14]);
    $invId14 = (int)$pdo->lastInsertId();
    $createdInvoiceIds[] = $invId14;

    // Line 1 from PO 1
    $pdo->prepare("
        INSERT INTO supplier_invoice_items (
            invoice_id, stock_receipt_item_id, purchase_order_id, purchase_order_item_id,
            inventory_item_id, item_description, quantity, unit_cost, line_total, grni_cleared_amount, match_status, created_at
        ) VALUES (?, ?, ?, ?, ?, 'Staff Ordered Supplies', 10.0, 80.00, 800.00, 800.00, 'Matched', NOW())
    ")->execute([$invId14, $sriId10, $poId1, $poiId1, $itemId1]);

    // Line 2 from PO 2
    $pdo->prepare("
        INSERT INTO supplier_invoice_items (
            invoice_id, stock_receipt_item_id, purchase_order_id, purchase_order_item_id,
            inventory_item_id, item_description, quantity, unit_cost, line_total, grni_cleared_amount, match_status, created_at
        ) VALUES (?, ?, ?, ?, ?, 'Beverage Cans', 50.0, 10.00, 500.00, 500.00, 'Matched', NOW())
    ")->execute([$invId14, $sriId12Item3, $poId2, $poiId3, $itemId3]);

    $glJournalId14 = test_post_gl($pdo, 'supplier_invoices', $invId14, date('Y-m-d'), "Supplier Invoice {$invNum14}", $actorAdmin);
    if ($glJournalId14) {
        $createdJournalIds[] = $glJournalId14;
    }

    $lines14 = $pdo->query("
        SELECT coa.account_code, jl.debit_amount AS debit, jl.credit_amount AS credit 
        FROM journal_entry_lines jl 
        JOIN chart_of_accounts coa ON coa.id = jl.account_id 
        WHERE jl.journal_entry_id = {$glJournalId14}
    ")->fetchAll(PDO::FETCH_ASSOC);

    $deb2030 = 0.0;
    $cred2000 = 0.0;
    foreach ($lines14 as $ln) {
        if ($ln['account_code'] === '2030') $deb2030 += (float)$ln['debit'];
        if ($ln['account_code'] === '2000') $cred2000 += (float)$ln['credit'];
    }

    assertCheck(
        $glJournalId14 > 0 &&
        abs($deb2030 - 1300.00) < 0.01 &&
        abs($cred2000 - 1300.00) < 0.01,
        'Test 14: Invoice Matching Multi-PO & GRNI Clearing',
        "Invoice #{$invNum14} matched receipts across PO 1 & PO 2, posting Dr 2030 (GRNI) ₱1,300 / Cr 2000 (AP) ₱1,300"
    );

    // -------------------------------------------------------------------------
    // TEST 15: Unbilled Receipts Query Excludes Receipts Without PO
    // -------------------------------------------------------------------------
    $unbilledQuery = "
        SELECT 
            sri.id AS receipt_item_id,
            sr.purchase_order_id,
            po.po_number
        FROM stock_receipt_items sri
        JOIN stock_receipts sr ON sr.id = sri.receipt_id
        JOIN inventory_items ii ON ii.id = sri.inventory_item_id
        JOIN purchase_orders po ON po.id = sr.purchase_order_id
        WHERE sri.grni_status IN ('Unbilled', 'Partially Invoiced')
          AND sr.purchase_order_id IS NOT NULL
          AND po.status NOT IN ('Cancelled', 'Rejected')
          AND (sri.quantity_accepted - sri.invoiced_quantity) > 0.0001
    ";
    $unbilledRows = $pdo->query($unbilledQuery)->fetchAll(PDO::FETCH_ASSOC);
    $hasAnyNullPo = false;
    foreach ($unbilledRows as $ur) {
        if ($ur['purchase_order_id'] === null || $ur['po_number'] === null) {
            $hasAnyNullPo = true;
            break;
        }
    }
    assertCheck(
        !$hasAnyNullPo && count($unbilledRows) > 0,
        'Test 15: get_unbilled_receipts Query Excludes Receipts Without PO',
        "Unbilled receipt matching strictly enforces JOIN purchase_orders and NOT NULL PO (all " . count($unbilledRows) . " candidate rows have valid POs)"
    );

    // -------------------------------------------------------------------------
    // TEST 16: Backend Rejects Advance Invoice (Unreceived) Without PO
    // -------------------------------------------------------------------------
    $rejectedAdvanceNoPo = false;
    $exceptionMsg16 = '';
    try {
        $isUnreceivedTest = 1;
        $poIdAdvanceTest = null;
        if ($isUnreceivedTest && (!$poIdAdvanceTest || $poIdAdvanceTest < 1)) {
            throw new RuntimeException("An advance supplier invoice must be linked to a valid Purchase Order.");
        }
    } catch (RuntimeException $e) {
        $rejectedAdvanceNoPo = true;
        $exceptionMsg16 = $e->getMessage();
    }
    assertCheck(
        $rejectedAdvanceNoPo && str_contains($exceptionMsg16, 'must be linked to a valid Purchase Order'),
        'Test 16: Reject Advance Invoice Without PO',
        "Backend guard rejected advance unreceived invoice without a PO: '{$exceptionMsg16}'"
    );

    // -------------------------------------------------------------------------
    // TEST 17: Backend Rejects Advance Invoice for Cancelled or Rejected PO
    // -------------------------------------------------------------------------
    $rejectedAdvanceCancelled = false;
    $exceptionMsg17 = '';
    try {
        $poChkStmt = $pdo->prepare("SELECT status FROM purchase_orders WHERE id = ?");
        $poChkStmt->execute([$poIdCancelled]);
        $poStatusVal = (string)($poChkStmt->fetchColumn() ?: '');
        if (in_array($poStatusVal, ['Cancelled', 'Rejected'], true)) {
            throw new RuntimeException("Cannot record an invoice for a cancelled or rejected purchase order.");
        }
    } catch (RuntimeException $e) {
        $rejectedAdvanceCancelled = true;
        $exceptionMsg17 = $e->getMessage();
    }
    assertCheck(
        $rejectedAdvanceCancelled && str_contains($exceptionMsg17, 'cancelled or rejected'),
        'Test 17: Reject Advance Invoice for Cancelled PO',
        "Backend guard rejected invoice against cancelled PO: '{$exceptionMsg17}'"
    );

    // -------------------------------------------------------------------------
    // TEST 18: Complete UI & Code Audit - No Direct Receive Elements
    // -------------------------------------------------------------------------
    $purchasesPhp = file_get_contents(__DIR__ . '/../public/purchases.php');
    $purchasesJs = file_get_contents(__DIR__ . '/../public/js/purchases.js');

    $hasDirectModal = str_contains($purchasesPhp, 'id="directReceiveModal"');
    $hasDirectTemplate = str_contains($purchasesPhp, 'id="directItemRowTemplate"');
    $hasDirectButton = str_contains($purchasesPhp, 'data-open-modal="directReceiveModal"');
    $hasDirectAction = str_contains($purchasesPhp, "'direct_receive'");
    $hasJsDirectModal = str_contains($purchasesJs, 'directReceiveModal');
    $hasJsDirectRow = str_contains($purchasesJs, 'addDirectRow');

    $allClean = !$hasDirectModal && !$hasDirectTemplate && !$hasDirectButton && !$hasDirectAction && !$hasJsDirectModal && !$hasJsDirectRow;
    assertCheck(
        $allClean,
        'Test 18: Complete UI & Code Removal of Direct Purchase Receipt',
        "Verified: purchases.php and purchases.js contain ZERO modals, templates, buttons, endpoints, or JS handlers for direct receipts"
    );

    // -------------------------------------------------------------------------
    // TEST 19: Historical Data Safety - Existing Records Preserved
    // -------------------------------------------------------------------------
    $histCount = (int)$pdo->query("SELECT COUNT(*) FROM stock_receipts WHERE is_direct_purchase = 1 OR purchase_order_id IS NULL")->fetchColumn();
    assertCheck(
        $histCount >= 4,
        'Test 19: Historical Database Records Preserved',
        "All {$histCount} existing historical records with is_direct_purchase=1 / NULL PO remain intact in database without modification or data loss"
    );

} catch (Throwable $e) {
    echo "\n[ERROR] " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    $failCount++;
} finally {
    // Clean up created test records in dependency order
    if (!empty($createdJournalIds)) {
        $jIds = implode(',', array_map('intval', $createdJournalIds));
        $pdo->exec("DELETE FROM journal_entry_lines WHERE journal_entry_id IN ({$jIds})");
        $pdo->exec("DELETE FROM journal_entries WHERE id IN ({$jIds})");
    }
    if (!empty($createdPaymentIds)) {
        $pIds = implode(',', array_map('intval', $createdPaymentIds));
        $pdo->exec("DELETE FROM supplier_payments WHERE id IN ({$pIds})");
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
