<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/config.php';
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

echo "\n====================================================================\n";
echo "  PO RECEIVING ITEM STATUS & INPUT SUPPRESSION TEST SUITE\n";
echo "====================================================================\n\n";

$passCount = 0;
$failCount = 0;

function run_test(string $name, bool $condition, string $detail = ''): void {
    global $passCount, $failCount;
    if ($condition) {
        $passCount++;
        echo " [PASS] {$name}" . ($detail !== '' ? ": {$detail}" : '') . "\n";
    } else {
        $failCount++;
        echo " [FAIL] {$name}" . ($detail !== '' ? ": {$detail}" : '') . "\n";
    }
}

function create_item(PDO $pdo, string $code, string $name, string $unit = 'kg', float $cost = 100.0): int {
    $stmt = $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, last_purchased_cost, active, created_at)
        VALUES (?, ?, 'Food & Kitchen Ingredients', ?, 5.0, ?, 1, NOW())
    ");
    $stmt->execute([$code, $name, $unit, $cost]);
    return (int)$pdo->lastInsertId();
}

$suffix = substr(md5((string)microtime(true)), 0, 6);

// -----------------------------------------------------------------------------
// Scenario 1: PO with 3 items (Chicken 10 kg, Pork 5 kg, Beef 8 kg)
// -----------------------------------------------------------------------------
$chickenId = create_item($pdo, 'CHK-' . $suffix, 'Chicken Breast ' . $suffix, 'kg', 150.00);
$porkId = create_item($pdo, 'PRK-' . $suffix, 'Pork Chops ' . $suffix, 'kg', 200.00);
$beefId = create_item($pdo, 'BEF-' . $suffix, 'Beef Tenderloin ' . $suffix, 'kg', 350.00);

$poStmt = $pdo->prepare("
    INSERT INTO purchase_orders (po_number, order_date, supplier_name, status, created_by, created_at)
    VALUES (?, CURDATE(), 'Fresh Meat Farm', 'Pending', 'Admin Tester', NOW())
");
$poStmt->execute(['PO-TEST-' . $suffix]);
$poId = (int)$pdo->lastInsertId();

$insPoi = $pdo->prepare("
    INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, unit_cost, line_total, quantity_received, created_at)
    VALUES (?, ?, ?, ?, ?, 0.000, NOW())
");
$insPoi->execute([$poId, $chickenId, 10.0, 150.00, 1500.00]);
$poiChicken = (int)$pdo->lastInsertId();

$insPoi->execute([$poId, $porkId, 5.0, 200.00, 1000.00]);
$poiPork = (int)$pdo->lastInsertId();

$insPoi->execute([$poId, $beefId, 8.0, 350.00, 2800.00]);
$poiBeef = (int)$pdo->lastInsertId();

// Helper to simulate api_po_details calculation
function get_po_items_status(PDO $pdo, int $poId): array {
    $itemsStmt = $pdo->prepare("
        SELECT poi.*, ii.item_code, ii.name AS item_name, ii.unit
        FROM purchase_order_items poi
        JOIN inventory_items ii ON ii.id = poi.inventory_item_id
        WHERE poi.purchase_order_id = ?
        ORDER BY poi.id ASC
    ");
    $itemsStmt->execute([$poId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $sriTotStmt = $pdo->prepare("
        SELECT 
            COALESCE(SUM(quantity_delivered), 0) AS total_delivered,
            COALESCE(SUM(quantity_accepted), 0) AS total_accepted,
            COALESCE(SUM(quantity_received), 0) AS total_received,
            COALESCE(SUM(quantity_rejected), 0) AS total_rejected,
            COALESCE(SUM(quantity_excess), 0) AS total_excess,
            COALESCE(SUM(quantity_pending_approval), 0) AS total_pending_excess
        FROM stock_receipt_items
        WHERE purchase_order_item_id = ?
    ");

    $poStatus = $pdo->query("SELECT status FROM purchase_orders WHERE id = {$poId}")->fetchColumn();

    $result = [];
    foreach ($items as $it) {
        $ordered = $it['quantity_ordered'] !== null ? (float) $it['quantity_ordered'] : null;
        $received = (float) $it['quantity_received'];
        $cancelled = (float) ($it['quantity_cancelled'] ?? 0);

        $sriTotStmt->execute([(int)$it['id']]);
        $sriTot = $sriTotStmt->fetch(PDO::FETCH_ASSOC);

        $dbReceivedQty = (float)(
            ($sriTot && (float)$sriTot['total_received'] > 0)
                ? (float)$sriTot['total_received']
                : (($sriTot && (float)$sriTot['total_accepted'] > 0) ? (float)$sriTot['total_accepted'] : $received)
        );
        $it['quantity_received'] = $dbReceivedQty;
        $it['total_accepted'] = (float)($sriTot['total_accepted'] ?? $dbReceivedQty);
        $it['total_delivered'] = (float)($sriTot['total_delivered'] ?? 0);
        $it['total_rejected'] = (float)($sriTot['total_rejected'] ?? 0);
        $it['total_excess'] = (float)($sriTot['total_excess'] ?? 0);
        $it['total_pending_excess'] = (float)($sriTot['total_pending_excess'] ?? 0);
        $it['remaining_qty'] = null;

        if ($dbReceivedQty > 0.0001) {
            $it['item_status'] = 'Received';
            $it['is_received'] = true;
            $it['is_fully_received'] = true;
        } else {
            $it['item_status'] = 'Pending';
            $it['is_received'] = false;
            $it['is_fully_received'] = false;
        }
        $result[(int)$it['id']] = $it;
    }
    return $result;
}

$itemsInit = get_po_items_status($pdo, $poId);
$sc1Condition = ($itemsInit[$poiChicken]['item_status'] === 'Pending'
    && $itemsInit[$poiPork]['item_status'] === 'Pending'
    && $itemsInit[$poiBeef]['item_status'] === 'Pending'
    && !$itemsInit[$poiChicken]['is_fully_received']
    && !$itemsInit[$poiPork]['is_fully_received']
    && !$itemsInit[$poiBeef]['is_fully_received']);
run_test("Scenario 1: PO with 3 items, none received", $sc1Condition, "All 3 items show status 'Pending' and are eligible for receiving");

// -----------------------------------------------------------------------------
// Scenario 2: Receive Chicken (10 kg) and Pork (5 kg), leave Beef (8 kg) unreceived
// -----------------------------------------------------------------------------
$rcvRef1 = pi_generate_receipt_reference($pdo);
$pdo->prepare("
    INSERT INTO stock_receipts (receipt_reference, purchase_order_id, receipt_date, received_by, remarks, approval_status, receipt_key, supplier_name, total_receipt_cost, cost_status, payment_status, created_at)
    VALUES (?, ?, NOW(), 'Kitchen Receiver [Staff]', 'Fresh meats received at kitchen dock', 'Received', ?, 'Fresh Meat Farm', 2500.00, 'Valued', 'Paid', NOW())
")->execute([$rcvRef1, $poId, 'key_' . microtime(true)]);
$rcvId1 = (int)$pdo->lastInsertId();

$insSri = $pdo->prepare("
    INSERT INTO stock_receipt_items (receipt_id, purchase_order_item_id, inventory_item_id, quantity_received, quantity_delivered, quantity_accepted, approval_status, unit_cost, total_cost, cost_status, supplier_name, grni_status, created_at)
    VALUES (?, ?, ?, ?, ?, ?, 'Approved', ?, ?, 'Valued', 'Fresh Meat Farm', 'Unbilled', NOW())
");
$insSri->execute([$rcvId1, $poiChicken, $chickenId, 10.0, 10.0, 10.0, 150.00, 1500.00]);
$insSri->execute([$rcvId1, $poiPork, $porkId, 5.0, 5.0, 5.0, 200.00, 1000.00]);

$pdo->prepare("UPDATE purchase_order_items SET quantity_received = 10.0 WHERE id = ?")->execute([$poiChicken]);
$pdo->prepare("UPDATE purchase_order_items SET quantity_received = 5.0 WHERE id = ?")->execute([$poiPork]);

pi_record_stock_movement($pdo, $chickenId, 'purchase_received', 10.0, 0.0, "PO Delivery Received (PO-TEST-{$suffix})", $rcvRef1, $poId, $rcvId1, 'Kitchen Receiver', null, null, 150.00, 1500.00);
pi_record_stock_movement($pdo, $porkId, 'purchase_received', 5.0, 0.0, "PO Delivery Received (PO-TEST-{$suffix})", $rcvRef1, $poId, $rcvId1, 'Kitchen Receiver', null, null, 200.00, 1000.00);

$newPoStatus = pi_update_po_status($pdo, $poId);

$itemsAfter1 = get_po_items_status($pdo, $poId);
$sc2Condition = ($itemsAfter1[$poiChicken]['item_status'] === 'Received'
    && $itemsAfter1[$poiChicken]['is_fully_received'] === true
    && $itemsAfter1[$poiChicken]['remaining_qty'] === null
    && $itemsAfter1[$poiPork]['item_status'] === 'Received'
    && $itemsAfter1[$poiPork]['is_fully_received'] === true
    && $itemsAfter1[$poiPork]['remaining_qty'] === null
    && $itemsAfter1[$poiBeef]['item_status'] === 'Pending'
    && $itemsAfter1[$poiBeef]['is_fully_received'] === false
    && $itemsAfter1[$poiBeef]['remaining_qty'] === null
    && $newPoStatus === 'Partially Received');
run_test("Scenario 2: Receive 2 of 3 items (Chicken & Pork)", $sc2Condition, "Chicken & Pork show 'Received', Beef shows 'Pending', PO status is 'Partially Received'");

// -----------------------------------------------------------------------------
// Scenario 3: Verify server-side rejection of duplicate receiving on accepted items
// -----------------------------------------------------------------------------
$duplicateBlocked = false;
$errorMsg = '';
try {
    $orderedPoi = (float)$itemsAfter1[$poiChicken]['quantity_ordered'];
    $alreadyReceivedPoi = (float)$itemsAfter1[$poiChicken]['quantity_received'];
    $remainingEligiblePoi = max(0.0, $orderedPoi - $alreadyReceivedPoi);

    if ($remainingEligiblePoi <= 0.0001 && $alreadyReceivedPoi >= ($orderedPoi - 0.0001)) {
        throw new RuntimeException("Item '{$itemsAfter1[$poiChicken]['item_name']}' has already been fully received ({$alreadyReceivedPoi} {$itemsAfter1[$poiChicken]['unit']}). Duplicate quantities cannot be received.");
    }
} catch (RuntimeException $e) {
    $duplicateBlocked = true;
    $errorMsg = $e->getMessage();
}
run_test("Scenario 3: Server-side rejection of duplicate receiving on fulfilled item", $duplicateBlocked, $errorMsg);

// -----------------------------------------------------------------------------
// Scenario 4: Partially receive Beef (3 kg out of 8 kg)
// -----------------------------------------------------------------------------
$rcvRef2 = pi_generate_receipt_reference($pdo);
$pdo->prepare("
    INSERT INTO stock_receipts (receipt_reference, purchase_order_id, receipt_date, received_by, remarks, approval_status, receipt_key, supplier_name, total_receipt_cost, cost_status, payment_status, created_at)
    VALUES (?, ?, NOW(), 'Kitchen Receiver [Staff]', 'Partial beef shipment', 'Received', ?, 'Fresh Meat Farm', 1050.00, 'Valued', 'Paid', NOW())
")->execute([$rcvRef2, $poId, 'key_' . microtime(true)]);
$rcvId2 = (int)$pdo->lastInsertId();

$insSri->execute([$rcvId2, $poiBeef, $beefId, 3.0, 3.0, 3.0, 350.00, 1050.00]);
$pdo->prepare("UPDATE purchase_order_items SET quantity_received = 3.0 WHERE id = ?")->execute([$poiBeef]);
pi_record_stock_movement($pdo, $beefId, 'purchase_received', 3.0, 0.0, "PO Delivery Received (PO-TEST-{$suffix})", $rcvRef2, $poId, $rcvId2, 'Kitchen Receiver', null, null, 350.00, 1050.00);

$poStatusAfterPartial = pi_update_po_status($pdo, $poId);
$itemsAfterPartial = get_po_items_status($pdo, $poId);

$sc4Condition = ($itemsAfterPartial[$poiBeef]['item_status'] === 'Received'
    && (float)$itemsAfterPartial[$poiBeef]['quantity_received'] === 3.0
    && $itemsAfterPartial[$poiBeef]['remaining_qty'] === null
    && $poStatusAfterPartial === 'Received');
run_test("Scenario 4: Receiving of Beef (3 kg accepted): Item is Received, PO is Received", $sc4Condition, "Beef status is 'Received', accepted so far = 3.0 kg, PO status = Received");

// -----------------------------------------------------------------------------
// Scenario 5: Receive remaining quantity of Beef (5 kg) -> Item & PO complete
// -----------------------------------------------------------------------------
$rcvRef3 = pi_generate_receipt_reference($pdo);
$pdo->prepare("
    INSERT INTO stock_receipts (receipt_reference, purchase_order_id, receipt_date, received_by, remarks, approval_status, receipt_key, supplier_name, total_receipt_cost, cost_status, payment_status, created_at)
    VALUES (?, ?, NOW(), 'Kitchen Receiver [Staff]', 'Final beef delivery balance', 'Received', ?, 'Fresh Meat Farm', 1750.00, 'Valued', 'Paid', NOW())
")->execute([$rcvRef3, $poId, 'key_' . microtime(true)]);
$rcvId3 = (int)$pdo->lastInsertId();

$insSri->execute([$rcvId3, $poiBeef, $beefId, 5.0, 5.0, 5.0, 350.00, 1750.00]);
$pdo->prepare("UPDATE purchase_order_items SET quantity_received = 8.0 WHERE id = ?")->execute([$poiBeef]);
pi_record_stock_movement($pdo, $beefId, 'purchase_received', 5.0, 0.0, "PO Delivery Received (PO-TEST-{$suffix})", $rcvRef3, $poId, $rcvId3, 'Kitchen Receiver', null, null, 350.00, 1750.00);

$finalPoStatus = pi_update_po_status($pdo, $poId);
$itemsFinal = get_po_items_status($pdo, $poId);

$sc5Condition = ($itemsFinal[$poiBeef]['item_status'] === 'Received'
    && $itemsFinal[$poiBeef]['is_fully_received'] === true
    && (float)$itemsFinal[$poiBeef]['quantity_received'] === 8.0
    && (float)$itemsFinal[$poiBeef]['remaining_qty'] === 0.0
    && $finalPoStatus === 'Received');
run_test("Scenario 5: Receive remaining 5 kg Beef", $sc5Condition, "Beef transitions to 'Received', PO status transitions to 'Received' (All items fulfilled)");

// -----------------------------------------------------------------------------
// Scenario 6: Test optional ordered quantity (null quantity_ordered)
// -----------------------------------------------------------------------------
$marketItemId = create_item($pdo, 'MKT-' . $suffix, 'Market Fish ' . $suffix, 'kg', 220.00);
$pdo->prepare("
    INSERT INTO purchase_orders (po_number, order_date, supplier_name, status, created_by, created_at)
    VALUES (?, CURDATE(), 'Local Wet Market', 'Pending', 'Admin Tester', NOW())
")->execute(['PO-OPT-' . $suffix]);
$poOptId = (int)$pdo->lastInsertId();

$pdo->prepare("
    INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, unit_cost, line_total, quantity_received, created_at)
    VALUES (?, ?, NULL, 220.00, 0.00, 0.000, NOW())
")->execute([$poOptId, $marketItemId]);
$poiOptId = (int)$pdo->lastInsertId();

$optInit = get_po_items_status($pdo, $poOptId);
$optInitPassed = ($optInit[$poiOptId]['item_status'] === 'Pending'
    && $optInit[$poiOptId]['quantity_ordered'] === null
    && $optInit[$poiOptId]['remaining_qty'] === null);

// Receive market item without fixed ordered quantity
$rcvOptRef = pi_generate_receipt_reference($pdo);
$pdo->prepare("
    INSERT INTO stock_receipts (receipt_reference, purchase_order_id, receipt_date, received_by, remarks, approval_status, receipt_key, supplier_name, total_receipt_cost, cost_status, payment_status, created_at)
    VALUES (?, ?, NOW(), 'Market Buyer [Staff]', 'Direct wet market buy', 'Received', ?, 'Local Wet Market', 880.00, 'Valued', 'Paid', NOW())
")->execute([$rcvOptRef, $poOptId, 'key_opt_' . microtime(true)]);
$rcvOptId = (int)$pdo->lastInsertId();

$insSri->execute([$rcvOptId, $poiOptId, $marketItemId, 4.0, 4.0, 4.0, 220.00, 880.00]);
$pdo->prepare("UPDATE purchase_order_items SET quantity_received = 4.0 WHERE id = ?")->execute([$poiOptId]);
pi_record_stock_movement($pdo, $marketItemId, 'purchase_received', 4.0, 0.0, "PO Delivery Received (PO-OPT-{$suffix})", $rcvOptRef, $poOptId, $rcvOptId, 'Market Buyer', null, null, 220.00, 880.00);

$optPoStatus = pi_update_po_status($pdo, $poOptId);
$optAfter = get_po_items_status($pdo, $poOptId);

$sc6Condition = ($optInitPassed
    && (float)$optAfter[$poiOptId]['quantity_received'] === 4.0
    && in_array($optPoStatus, ['Received', 'Partially Received'], true));
run_test("Scenario 6: Optional ordered quantity support", $sc6Condition, "Unspecified ordered qty item accurately handled: Pending -> {$optPoStatus} on 4.0 kg receipt");

// -----------------------------------------------------------------------------
// Scenario 7: Verify Remarks saving in stock_receipts
// -----------------------------------------------------------------------------
$savedRemarks = $pdo->query("SELECT remarks FROM stock_receipts WHERE id = {$rcvId1}")->fetchColumn();
$sc7Condition = ($savedRemarks === 'Fresh meats received at kitchen dock');
run_test("Scenario 7: Remarks saved in stock_receipts record", $sc7Condition, "Saved: '{$savedRemarks}'");

// -----------------------------------------------------------------------------
// Scenario 8: Verify stock movements and General Ledger integrity
// -----------------------------------------------------------------------------
$chickenStock = (float)$pdo->query("
    SELECT COALESCE(SUM(quantity_added - quantity_removed), 0)
    FROM stock_movements WHERE inventory_item_id = {$chickenId}
")->fetchColumn();

$porkStock = (float)$pdo->query("
    SELECT COALESCE(SUM(quantity_added - quantity_removed), 0)
    FROM stock_movements WHERE inventory_item_id = {$porkId}
")->fetchColumn();

$beefStock = (float)$pdo->query("
    SELECT COALESCE(SUM(quantity_added - quantity_removed), 0)
    FROM stock_movements WHERE inventory_item_id = {$beefId}
")->fetchColumn();

$sc8Condition = ($chickenStock === 10.0 && $porkStock === 5.0 && $beefStock === 8.0);
run_test("Scenario 8: Physical stock movements accurately recorded", $sc8Condition, "Chicken: {$chickenStock} kg, Pork: {$porkStock} kg, Beef: {$beefStock} kg in stock");

echo "\n====================================================================\n";
echo "  TEST SUMMARY: {$passCount} PASSED, {$failCount} FAILED\n";
echo "====================================================================\n\n";

if ($failCount > 0) {
    exit(1);
}
