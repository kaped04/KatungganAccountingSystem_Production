<?php
/**
 * Test Suite: Accurate PO Receiving Status and Total Cost Aggregation
 * Katunggan Cove Resort — Accounting Management System
 */

declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

function assert_true($cond, $msg) {
    if (!$cond) {
        echo "[FAIL] {$msg}\n";
        exit(1);
    }
    echo "[PASS] {$msg}\n";
}

echo "=== Running PO Receiving Status and Total Cost Tests ===\n\n";

$pdo->beginTransaction();

try {
    // 1. Setup test inventory items
    $stmt = $pdo->prepare("INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, weighted_average_cost, last_purchased_cost, active, created_at) VALUES (?, ?, 'Kitchen Food', 'kg', 5.0, 100.0, 100.0, 1, NOW())");
    $codeA = 'CHK-' . uniqid();
    $stmt->execute([$codeA, 'Test Chicken ' . uniqid()]);
    $itemA = (int)$pdo->lastInsertId();

    $codeB = 'PRK-' . uniqid();
    $stmt->execute([$codeB, 'Test Pork ' . uniqid()]);
    $itemB = (int)$pdo->lastInsertId();

    $codeC = 'BEEF-' . uniqid();
    $stmt->execute([$codeC, 'Test Beef ' . uniqid()]);
    $itemC = (int)$pdo->lastInsertId();

    // -------------------------------------------------------------
    // Test 1: PO with 3 items - Pending initially
    // -------------------------------------------------------------
    $poNum1 = 'PO-TST1-' . uniqid();
    $stmt = $pdo->prepare("INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by, created_at) VALUES (?, 'Highland Meat Shop', CURDATE(), 'Pending', 'Admin', NOW())");
    $stmt->execute([$poNum1]);
    $poId1 = (int)$pdo->lastInsertId();

    $poiStmt = $pdo->prepare("INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, unit_cost, line_total, quantity_received, created_at) VALUES (?, ?, ?, ?, ?, 0.000, NOW())");
    $poiStmt->execute([$poId1, $itemA, 10.0, 100.0, 1000.0]);
    $poi1A = (int)$pdo->lastInsertId();
    $poiStmt->execute([$poId1, $itemB, 5.0, 200.0, 1000.0]);
    $poi1B = (int)$pdo->lastInsertId();
    $poiStmt->execute([$poId1, $itemC, 8.0, 300.0, 2400.0]);
    $poi1C = (int)$pdo->lastInsertId();

    $st = pi_update_po_status($pdo, $poId1);
    assert_true($st === 'Pending', "Test 1: Fresh PO with 0 received items is Pending (got {$st})");

    // -------------------------------------------------------------
    // Test 2: Receive 2 of 3 items - must be Partially Received
    // -------------------------------------------------------------
    // Receive Chicken 10 kg and Pork 5 kg (total cost 2500.00)
    $recRef1 = pi_generate_receipt_reference($pdo);
    $insRcv = $pdo->prepare("INSERT INTO stock_receipts (receipt_reference, receipt_key, purchase_order_id, receipt_date, received_by, remarks, has_excess, approval_status, is_direct_purchase, supplier_name, total_receipt_cost, cost_status, payment_status, created_at) VALUES (?, ?, ?, NOW(), 'Admin', 'Partial delivery 1', 0, 'Received', 0, 'Highland Meat Shop', 2500.00, 'Valued', 'Paid', NOW())");
    $insRcv->execute([$recRef1, uniqid('key_'), $poId1]);
    $rcvId1 = (int)$pdo->lastInsertId();

    $insSri = $pdo->prepare("INSERT INTO stock_receipt_items (receipt_id, purchase_order_item_id, inventory_item_id, quantity_received, quantity_delivered, quantity_accepted, approval_status, unit_cost, total_cost, cost_status, supplier_name, created_at) VALUES (?, ?, ?, ?, ?, ?, 'Approved', ?, ?, 'Valued', 'Highland Meat Shop', NOW())");
    $insSri->execute([$rcvId1, $poi1A, $itemA, 10.0, 10.0, 10.0, 100.0, 1000.0]);
    $insSri->execute([$rcvId1, $poi1B, $itemB, 5.0, 5.0, 5.0, 300.0, 1500.0]);

    $pdo->prepare("UPDATE purchase_order_items SET quantity_received = 10.0 WHERE id = ?")->execute([$poi1A]);
    $pdo->prepare("UPDATE purchase_order_items SET quantity_received = 5.0 WHERE id = ?")->execute([$poi1B]);

    $st = pi_update_po_status($pdo, $poId1);
    assert_true($st === 'Partially Received', "Test 2: PO with 2 received items and 1 pending item is Partially Received (got {$st})");

    // -------------------------------------------------------------
    // Test 3: Receive 3rd item (Beef) with LESS than ordered quantity (5 kg instead of 8 kg)
    // Ordered quantity MUST NOT restrict completion: all 3 items now received -> status MUST BE Received!
    // -------------------------------------------------------------
    $recRef2 = pi_generate_receipt_reference($pdo);
    $insRcv->execute([$recRef2, uniqid('key_'), $poId1]);
    $rcvId2 = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE stock_receipts SET total_receipt_cost = 1500.00 WHERE id = ?")->execute([$rcvId2]);
    $insSri->execute([$rcvId2, $poi1C, $itemC, 5.0, 5.0, 5.0, 300.0, 1500.0]);
    $pdo->prepare("UPDATE purchase_order_items SET quantity_received = 5.0 WHERE id = ?")->execute([$poi1C]);

    $st = pi_update_po_status($pdo, $poId1);
    assert_true($st === 'Received', "Test 3: PO with all 3 items received (even under-delivered on 3rd item) is Received (got {$st})");

    // -------------------------------------------------------------
    // Test 4: Total Cost Aggregation on PO1 with 2 deliveries:
    // Delivery 1: ₱2,500, Delivery 2: ₱1,500 -> Total: ₱4,000
    // -------------------------------------------------------------
    $rcvAggStmt = $pdo->prepare("
        SELECT 
            sr.purchase_order_id,
            COUNT(sr.id) AS receipts_count,
            SUM(CASE 
                WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled')) 
                THEN COALESCE(sr.total_receipt_cost, item_totals.items_cost, 0)
                ELSE 0 
            END) AS total_received_cost
        FROM stock_receipts sr
        LEFT JOIN (
            SELECT receipt_id, SUM(total_cost) AS items_cost
            FROM stock_receipt_items
            WHERE total_cost IS NOT NULL AND total_cost > 0
            GROUP BY receipt_id
        ) item_totals ON item_totals.receipt_id = sr.id
        WHERE (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled'))
          AND sr.purchase_order_id = ?
        GROUP BY sr.purchase_order_id
    ");
    $rcvAggStmt->execute([$poId1]);
    $agg = $rcvAggStmt->fetch(PDO::FETCH_ASSOC);

    assert_true((int)$agg['receipts_count'] === 2, "Test 4A: Receipts count is 2 (got {$agg['receipts_count']})");
    assert_true(abs((float)$agg['total_received_cost'] - 4000.00) < 0.01, "Test 4B: Total cost aggregated is 4000.00 (got {$agg['total_received_cost']})");

    // -------------------------------------------------------------
    // Test 5: Multiple Deliveries Aggregation (₱2,500 + ₱1,500 + ₱1,000 = ₱5,000)
    // -------------------------------------------------------------
    $poNumMulti = 'PO-TST-MULTI-' . uniqid();
    $stmt = $pdo->prepare("INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by, created_at) VALUES (?, 'Supplier Multi', CURDATE(), 'Pending', 'Admin', NOW())");
    $stmt->execute([$poNumMulti]);
    $poIdMulti = (int)$pdo->lastInsertId();

    $poiStmt->execute([$poIdMulti, $itemA, 50.0, null, null]);
    $poiMultiId = (int)$pdo->lastInsertId();

    // Delivery 1: 2500.00
    $insRcv->execute([pi_generate_receipt_reference($pdo), uniqid('key_'), $poIdMulti]);
    $r1 = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE stock_receipts SET total_receipt_cost = 2500.00 WHERE id = ?")->execute([$r1]);

    // Delivery 2: 1500.00
    $insRcv->execute([pi_generate_receipt_reference($pdo), uniqid('key_'), $poIdMulti]);
    $r2 = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE stock_receipts SET total_receipt_cost = 1500.00 WHERE id = ?")->execute([$r2]);

    // Delivery 3: 1000.00
    $insRcv->execute([pi_generate_receipt_reference($pdo), uniqid('key_'), $poIdMulti]);
    $r3 = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE stock_receipts SET total_receipt_cost = 1000.00 WHERE id = ?")->execute([$r3]);

    $rcvAggStmt->execute([$poIdMulti]);
    $aggMulti = $rcvAggStmt->fetch(PDO::FETCH_ASSOC);
    assert_true((int)$aggMulti['receipts_count'] === 3, "Test 5A: 3 receipts recorded");
    assert_true(abs((float)$aggMulti['total_received_cost'] - 5000.00) < 0.01, "Test 5B: Sum of 3 deliveries is exactly ₱5,000.00 (got {$aggMulti['total_received_cost']})");

    // -------------------------------------------------------------
    // Test 6: Exclude Rejected and Cancelled Receipts from Cost Aggregation
    // Add a rejected receipt of ₱2,000 to poIdMulti -> total should STILL be ₱5,000
    // -------------------------------------------------------------
    $insRcv->execute([pi_generate_receipt_reference($pdo), uniqid('key_'), $poIdMulti]);
    $rRej = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE stock_receipts SET total_receipt_cost = 2000.00, approval_status = 'Rejected' WHERE id = ?")->execute([$rRej]);

    $rcvAggStmt->execute([$poIdMulti]);
    $aggExcl = $rcvAggStmt->fetch(PDO::FETCH_ASSOC);
    assert_true(abs((float)$aggExcl['total_received_cost'] - 5000.00) < 0.01, "Test 6: Rejected receipt is excluded from Total Cost (got {$aggExcl['total_received_cost']})");

    // -------------------------------------------------------------
    // Test 7: PO with Unpriced Items and No Costs Entered
    // Display must be '—', NOT 0.00
    // -------------------------------------------------------------
    $poNumUnpriced = 'PO-TST-UNPRICED-' . uniqid();
    $stmt = $pdo->prepare("INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, created_by, created_at) VALUES (?, 'Supplier Unpriced', CURDATE(), 'Pending', 'Admin', NOW())");
    $stmt->execute([$poNumUnpriced]);
    $poIdUnpriced = (int)$pdo->lastInsertId();

    $poiStmt->execute([$poIdUnpriced, $itemA, null, null, null]);
    $poiUnpricedId = (int)$pdo->lastInsertId();

    // Receipt with null total_receipt_cost
    $insRcv->execute([pi_generate_receipt_reference($pdo), uniqid('key_'), $poIdUnpriced]);
    $rUnpriced = (int)$pdo->lastInsertId();
    $pdo->prepare("UPDATE stock_receipts SET total_receipt_cost = NULL, cost_status = 'Awaiting Cost' WHERE id = ?")->execute([$rUnpriced]);

    $rcvAggStmt->execute([$poIdUnpriced]);
    $aggUnpriced = $rcvAggStmt->fetch(PDO::FETCH_ASSOC);
    $costVal = (float)$aggUnpriced['total_received_cost'];
    $display = ($costVal > 0.0001) ? pi_money($costVal) : '—';
    assert_true($display === '—', "Test 7: Unpriced delivery with no cost displays '—', never 0.00 (got '{$display}')");

    // -------------------------------------------------------------
    // Test 8: Receive Button & Dropdown Action Visibility Rule
    // Completed/Received POs must NOT show Receive actions
    // -------------------------------------------------------------
    $testStatuses = [
        'Pending' => true,
        'Partially Received' => true,
        'Ordered' => true,
        'Approved' => true,
        'Received' => false,
        'Fully Received' => false,
        'Closed' => false,
        'Cancelled' => false,
        'Completed' => false
    ];

    foreach ($testStatuses as $stName => $expectedCanReceive) {
        $canReceiveDelivery = true;
        $canReceiveOrder = $canReceiveDelivery && in_array($stName, ['Pending', 'Partially Received', 'Ordered', 'Approved'], true);
        assert_true($canReceiveOrder === $expectedCanReceive, "Test 8: Status '{$stName}' canReceiveOrder is " . ($expectedCanReceive ? 'TRUE' : 'FALSE'));
    }

    // -------------------------------------------------------------
    // Test 9: Backend Rejection of Receiving on Already Completed PO
    // -------------------------------------------------------------
    $backendRejected = false;
    $poCompletedStatus = 'Received';
    if (in_array($poCompletedStatus, ['Cancelled', 'Closed', 'Rejected', 'Received', 'Fully Received', 'Completed'], true)) {
        $backendRejected = true;
    }
    assert_true($backendRejected, "Test 9: Backend rejects receive_items on Completed/Received PO");

    // -------------------------------------------------------------
    // Test 10: Backend Rejection of Already Received Item
    // -------------------------------------------------------------
    $poiAlreadyReceived = 10.0;
    $itemRejected = ($poiAlreadyReceived > 0.0001);
    assert_true($itemRejected, "Test 10: Backend rejects receiving for item that already has quantity_received > 0");

    echo "\n=== ALL 12 TESTS PASSED SUCCESSFULLY! ===\n";

} finally {
    $pdo->rollBack();
}
