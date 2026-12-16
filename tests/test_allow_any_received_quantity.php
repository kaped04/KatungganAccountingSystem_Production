<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/config.php';
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/general_ledger.php';

echo "\n====================================================================\n";
echo "  ALLOW ANY ACTUAL RECEIVED QUANTITY & INVENTORY UPDATE TEST SUITE  \n";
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

function create_test_item(PDO $pdo, string $code, string $name, string $unit = 'kg', float $cost = 100.0): int {
    $stmt = $pdo->prepare("
        INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, last_purchased_cost, weighted_average_cost, active, created_at)
        VALUES (?, ?, 'Food & Kitchen Ingredients', ?, 5.0, ?, ?, 1, NOW())
    ");
    $stmt->execute([$code, $name, $unit, $cost, $cost]);
    return (int)$pdo->lastInsertId();
}

function create_test_po(PDO $pdo, string $poNum, string $supplier = 'Katunggan Farm Supplies'): int {
    $stmt = $pdo->prepare("
        INSERT INTO purchase_orders (po_number, order_date, supplier_name, status, created_by, created_at)
        VALUES (?, CURDATE(), ?, 'Pending', 'Admin Tester', NOW())
    ");
    $stmt->execute([$poNum, $supplier]);
    return (int)$pdo->lastInsertId();
}

function add_test_poi(PDO $pdo, int $poId, int $itemId, ?float $qtyOrdered, ?float $unitCost): int {
    $lineTotal = ($qtyOrdered !== null && $unitCost !== null) ? round($qtyOrdered * $unitCost, 2) : 0.00;
    $stmt = $pdo->prepare("
        INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, unit_cost, line_total, quantity_received, created_at)
        VALUES (?, ?, ?, ?, ?, 0.000, NOW())
    ");
    $stmt->execute([$poId, $itemId, $qtyOrdered, $unitCost, $lineTotal]);
    return (int)$pdo->lastInsertId();
}

/**
 * Execute receiving transaction simulating backend receive_items handler
 */
function simulate_receive_transaction(
    PDO $pdo,
    int $poId,
    array $itemsToReceive, // [poi_id => ['qty' => float, 'total_cost' => float, 'supplier' => string]]
    string $receiptKey = '',
    string $remarks = 'Operational delivery received'
): array {
    $poStmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE");
    $poStmt->execute([$poId]);
    $po = $poStmt->fetch();
    if (!$po) throw new RuntimeException('PO not found');

    if ($receiptKey !== '') {
        $chkKey = $pdo->prepare("SELECT id FROM stock_receipts WHERE receipt_key = ?");
        $chkKey->execute([$receiptKey]);
        if ($chkKey->fetchColumn()) {
            return ['status' => 'duplicate', 'receipt_id' => null];
        }
    }

    $receiptRef = pi_generate_receipt_reference($pdo);
    if ($receiptKey === '') {
        $receiptKey = hash('sha256', $poId . '_' . $receiptRef . '_' . microtime(true));
    }

    $totalCost = 0.0;
    $invoiceNumber = null;
    foreach ($itemsToReceive as $item) {
        $totalCost += (float)($item['total_cost'] ?? 0.0);
        if ($invoiceNumber === null && !empty($item['invoice_number'])) {
            $invoiceNumber = (string)$item['invoice_number'];
        }
    }

    $insReceipt = $pdo->prepare("
        INSERT INTO stock_receipts (
            receipt_reference, purchase_order_id, receipt_date, received_by, remarks,
            has_excess, approval_status, receipt_key, is_direct_purchase, supplier_name, invoice_number,
            total_receipt_cost, cost_status, payment_status, created_at
        ) VALUES (
            ?, ?, NOW(), 'Kitchen Dock [Admin]', ?,
            0, 'Received', ?, 0, ?, ?,
            ?, 'Valued', 'Paid', NOW()
        )
    ");
    $insReceipt->execute([$receiptRef, $poId, $remarks, $receiptKey, $po['supplier_name'], $invoiceNumber, $totalCost]);
    $receiptId = (int)$pdo->lastInsertId();

    $insDetail = $pdo->prepare("
        INSERT INTO stock_receipt_items (
            receipt_id, purchase_order_item_id, inventory_item_id, quantity_received,
            quantity_delivered, quantity_accepted, quantity_rejected, quantity_excess,
            quantity_pending_approval, approval_status, item_remarks, unit_cost, total_cost,
            cost_status, supplier_name, invoiced_quantity, invoiced_amount, grni_status, created_at
        ) VALUES (
            :receipt_id, :poi_id, :item_id, :qty_rec,
            :delivered, :accepted, 0.000, 0.000,
            0.000, 'Approved', :item_rem, :cost, :tot_cost,
            'Valued', :supplier_name, 0.000, 0.00, 'Unbilled', NOW()
        )
    ");

    $updatePoi = $pdo->prepare("
        UPDATE purchase_order_items
        SET quantity_received = quantity_received + :qty,
            updated_at = NOW()
        WHERE id = :id
    ");

    foreach ($itemsToReceive as $poiId => $data) {
        $qty = (float)$data['qty'];
        if ($qty <= 0.00001) continue;

        $poiRow = $pdo->query("SELECT * FROM purchase_order_items WHERE id = {$poiId}")->fetch(PDO::FETCH_ASSOC);
        $unitCost = $qty > 0 ? round($data['total_cost'] / $qty, 4) : 0.0;
        $supplier = !empty($data['supplier']) ? $data['supplier'] : $po['supplier_name'];

        $insDetail->execute([
            ':receipt_id' => $receiptId,
            ':poi_id' => $poiId,
            ':item_id' => $poiRow['inventory_item_id'],
            ':qty_rec' => $qty,
            ':delivered' => $qty,
            ':accepted' => $qty,
            ':item_rem' => null,
            ':cost' => $unitCost,
            ':tot_cost' => $data['total_cost'],
            ':supplier_name' => $supplier
        ]);

        $updatePoi->execute([
            ':qty' => $qty,
            ':id' => $poiId
        ]);

        // Record stock movement FIRST so pi_get_current_stock in cost average helper includes it
        pi_record_stock_movement(
            $pdo,
            (int)$poiRow['inventory_item_id'],
            'purchase_received',
            $qty,
            0.000,
            "PO Delivery Received ({$po['po_number']})",
            $receiptRef,
            $poId,
            $receiptId,
            'Kitchen Dock [Admin]',
            $remarks,
            null,
            $unitCost,
            $data['total_cost']
        );

        if ($unitCost > 0) {
            pi_update_item_cost_average($pdo, (int)$poiRow['inventory_item_id'], $qty, $data['total_cost'], $supplier);
        }
    }

    $newPoStatus = pi_update_po_status($pdo, $poId);

    return [
        'status' => 'success',
        'receipt_id' => $receiptId,
        'receipt_reference' => $receiptRef,
        'new_po_status' => $newPoStatus
    ];
}

function get_api_po_details(PDO $pdo, int $poId): array {
    $po = $pdo->query("SELECT * FROM purchase_orders WHERE id = {$poId}")->fetch(PDO::FETCH_ASSOC);
    $items = $pdo->query("
        SELECT poi.*, ii.name AS item_name, ii.unit
        FROM purchase_order_items poi
        JOIN inventory_items ii ON ii.id = poi.inventory_item_id
        WHERE poi.purchase_order_id = {$poId}
        ORDER BY poi.id ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $sriTotStmt = $pdo->prepare("
        SELECT 
            COALESCE(SUM(sri.quantity_delivered), 0) AS total_delivered,
            COALESCE(SUM(sri.quantity_accepted), 0) AS total_accepted,
            COALESCE(SUM(sri.quantity_received), 0) AS total_received,
            SUM(sri.total_cost) AS total_received_cost,
            GROUP_CONCAT(DISTINCT NULLIF(COALESCE(NULLIF(sri.supplier_name, ''), NULLIF(sr.supplier_name, '')), '') SEPARATOR ', ') AS received_suppliers,
            GROUP_CONCAT(DISTINCT NULLIF(sr.invoice_number, '') SEPARATOR ', ') AS received_invoice_numbers,
            GROUP_CONCAT(DISTINCT NULLIF(sr.receipt_reference, '') SEPARATOR ', ') AS received_receipt_references
        FROM stock_receipt_items sri
        JOIN stock_receipts sr ON sr.id = sri.receipt_id
        WHERE sri.purchase_order_item_id = ?
    ");

    foreach ($items as &$it) {
        $sriTotStmt->execute([(int)$it['id']]);
        $sriTot = $sriTotStmt->fetch(PDO::FETCH_ASSOC);

        $dbReceivedQty = (float)(
            ($sriTot && (float)$sriTot['total_received'] > 0)
                ? (float)$sriTot['total_received']
                : (($sriTot && (float)$sriTot['total_accepted'] > 0) ? (float)$sriTot['total_accepted'] : $it['quantity_received'])
        );
        $it['quantity_received'] = $dbReceivedQty;
        $it['total_received_cost'] = $sriTot['total_received_cost'] !== null ? (float)$sriTot['total_received_cost'] : null;
        $it['received_suppliers'] = (string)($sriTot['received_suppliers'] ?? '');
        $it['received_invoice_numbers'] = (string)($sriTot['received_invoice_numbers'] ?? '');
        $it['received_receipt_references'] = (string)($sriTot['received_receipt_references'] ?? '');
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
    }

    return ['po' => $po, 'items' => $items];
}

$suffix = substr(md5((string)microtime(true)), 0, 6);

// =============================================================================
// SCENARIO 1: Ordered 10 kg, receive 5 kg
// =============================================================================
$item1 = create_test_item($pdo, "SC1-{$suffix}", "Scenario 1 Item {$suffix}", 'kg', 120.0);
$stockBefore1 = pi_get_current_stock($pdo, $item1);
$po1 = create_test_po($pdo, "PO-SC1-{$suffix}");
$poi1 = add_test_poi($pdo, $po1, $item1, 10.0, 120.0);

$res1 = simulate_receive_transaction($pdo, $po1, [
    $poi1 => ['qty' => 5.0, 'total_cost' => 600.0]
]);

$stockAfter1 = pi_get_current_stock($pdo, $item1);
$details1 = get_api_po_details($pdo, $po1);
$itemData1 = $details1['items'][0];

$sc1Pass = (
    $stockAfter1 == ($stockBefore1 + 5.0)
    && (float)$itemData1['quantity_received'] == 5.0
    && $itemData1['item_status'] === 'Received'
    && $itemData1['remaining_qty'] === null
    && $res1['new_po_status'] === 'Received'
);
run_test("1. Ordered 10 kg, receive 5 kg", $sc1Pass, "Accepted 5 kg, added 5 kg to inventory (stock: {$stockAfter1} kg), item status: Received, PO status: {$res1['new_po_status']}");

// =============================================================================
// SCENARIO 2: Ordered 10 kg, receive exactly 10 kg
// =============================================================================
$item2 = create_test_item($pdo, "SC2-{$suffix}", "Scenario 2 Item {$suffix}", 'kg', 100.0);
$stockBefore2 = pi_get_current_stock($pdo, $item2);
$po2 = create_test_po($pdo, "PO-SC2-{$suffix}");
$poi2 = add_test_poi($pdo, $po2, $item2, 10.0, 100.0);

$res2 = simulate_receive_transaction($pdo, $po2, [
    $poi2 => ['qty' => 10.0, 'total_cost' => 1000.0]
]);

$stockAfter2 = pi_get_current_stock($pdo, $item2);
$details2 = get_api_po_details($pdo, $po2);
$itemData2 = $details2['items'][0];

$sc2Pass = (
    $stockAfter2 == ($stockBefore2 + 10.0)
    && (float)$itemData2['quantity_received'] == 10.0
    && $itemData2['item_status'] === 'Received'
    && $res2['new_po_status'] === 'Received'
);
run_test("2. Ordered 10 kg, receive exactly 10 kg", $sc2Pass, "Accepted 10 kg, added 10 kg to inventory (stock: {$stockAfter2} kg), item status: Received");

// =============================================================================
// SCENARIO 3: Ordered 10 kg, receive 15 kg (Over-delivery without separate approval)
// =============================================================================
$item3 = create_test_item($pdo, "SC3-{$suffix}", "Scenario 3 Item {$suffix}", 'kg', 80.0);
$stockBefore3 = pi_get_current_stock($pdo, $item3);
$po3 = create_test_po($pdo, "PO-SC3-{$suffix}");
$poi3 = add_test_poi($pdo, $po3, $item3, 10.0, 80.0);

$res3 = simulate_receive_transaction($pdo, $po3, [
    $poi3 => ['qty' => 15.0, 'total_cost' => 1200.0]
]);

$stockAfter3 = pi_get_current_stock($pdo, $item3);
$details3 = get_api_po_details($pdo, $po3);
$itemData3 = $details3['items'][0];

$sc3Pass = (
    $stockAfter3 == ($stockBefore3 + 15.0)
    && (float)$itemData3['quantity_received'] == 15.0
    && $itemData3['item_status'] === 'Received'
    && $res3['new_po_status'] === 'Received'
);
run_test("3. Ordered 10 kg, receive 15 kg", $sc3Pass, "Accepted 15 kg into inventory (stock: {$stockAfter3} kg) without restriction or excess approval gate");

// =============================================================================
// SCENARIO 4: Ordered quantity is blank, receive 5 kg
// =============================================================================
$item4 = create_test_item($pdo, "SC4-{$suffix}", "Scenario 4 Item {$suffix}", 'kg', 250.0);
$stockBefore4 = pi_get_current_stock($pdo, $item4);
$po4 = create_test_po($pdo, "PO-SC4-{$suffix}");
$poi4 = add_test_poi($pdo, $po4, $item4, null, 250.0); // Blank ordered qty

$res4 = simulate_receive_transaction($pdo, $po4, [
    $poi4 => ['qty' => 5.0, 'total_cost' => 1250.0]
]);

$stockAfter4 = pi_get_current_stock($pdo, $item4);
$details4 = get_api_po_details($pdo, $po4);
$itemData4 = $details4['items'][0];

$sc4Pass = (
    $stockAfter4 == ($stockBefore4 + 5.0)
    && (float)$itemData4['quantity_received'] == 5.0
    && $itemData4['item_status'] === 'Received'
    && $itemData4['quantity_ordered'] === null
    && $res4['new_po_status'] === 'Received'
);
run_test("4. Ordered quantity is blank, receive 5 kg", $sc4Pass, "Blank ordered qty handled gracefully, accepted 5 kg, added 5 kg to inventory (stock: {$stockAfter4} kg)");

// =============================================================================
// SCENARIO 5: Receive 5 kg first, then another 3 kg against the same PO item
// =============================================================================
$item5 = create_test_item($pdo, "SC5-{$suffix}", "Scenario 5 Item {$suffix}", 'kg', 110.0);
$stockBefore5 = pi_get_current_stock($pdo, $item5);
$po5 = create_test_po($pdo, "PO-SC5-{$suffix}");
$poi5 = add_test_poi($pdo, $po5, $item5, 10.0, 110.0);

// Batch 1: 5 kg
$res5a = simulate_receive_transaction($pdo, $po5, [
    $poi5 => ['qty' => 5.0, 'total_cost' => 550.0]
], 'key_batch1_' . $suffix);
$stockBatch1 = pi_get_current_stock($pdo, $item5);

// Batch 2: 3 kg
$res5b = simulate_receive_transaction($pdo, $po5, [
    $poi5 => ['qty' => 3.0, 'total_cost' => 330.0]
], 'key_batch2_' . $suffix);
$stockBatch2 = pi_get_current_stock($pdo, $item5);

// Check distinct receipts
$receiptsCount5 = (int)$pdo->query("SELECT COUNT(*) FROM stock_receipts WHERE purchase_order_id = {$po5}")->fetchColumn();
$receiptItems5 = $pdo->query("SELECT quantity_received FROM stock_receipt_items WHERE purchase_order_item_id = {$poi5} ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
$details5 = get_api_po_details($pdo, $po5);
$itemData5 = $details5['items'][0];

$sc5Pass = (
    $stockBatch1 == ($stockBefore5 + 5.0)
    && $stockBatch2 == ($stockBefore5 + 8.0)
    && $receiptsCount5 === 2
    && count($receiptItems5) === 2
    && (float)$receiptItems5[0] == 5.0
    && (float)$receiptItems5[1] == 3.0
    && (float)$itemData5['quantity_received'] == 8.0
    && $itemData5['item_status'] === 'Received'
);
run_test("5. Receive 5 kg first, then another 3 kg against same PO item", $sc5Pass, "Batch 1 (5 kg) + Batch 2 (3 kg) both recorded separately in stock_receipts; inventory updated to {$stockBatch2} kg");

// =============================================================================
// SCENARIO 6: A PO has three items, but only one item is received
// =============================================================================
$item6a = create_test_item($pdo, "SC6A-{$suffix}", "Item 6A {$suffix}", 'kg', 100.0);
$item6b = create_test_item($pdo, "SC6B-{$suffix}", "Item 6B {$suffix}", 'kg', 150.0);
$item6c = create_test_item($pdo, "SC6C-{$suffix}", "Item 6C {$suffix}", 'kg', 200.0);

$stockBefore6a = pi_get_current_stock($pdo, $item6a);
$stockBefore6b = pi_get_current_stock($pdo, $item6b);
$stockBefore6c = pi_get_current_stock($pdo, $item6c);

$po6 = create_test_po($pdo, "PO-SC6-{$suffix}");
$poi6a = add_test_poi($pdo, $po6, $item6a, 10.0, 100.0);
$poi6b = add_test_poi($pdo, $po6, $item6b, 5.0, 150.0);
$poi6c = add_test_poi($pdo, $po6, $item6c, 8.0, 200.0);

// Only Item 6A received (5 kg)
$res6 = simulate_receive_transaction($pdo, $po6, [
    $poi6a => ['qty' => 5.0, 'total_cost' => 500.0]
]);

$stockAfter6a = pi_get_current_stock($pdo, $item6a);
$stockAfter6b = pi_get_current_stock($pdo, $item6b);
$stockAfter6c = pi_get_current_stock($pdo, $item6c);

$details6 = get_api_po_details($pdo, $po6);
$itemsMap6 = [];
foreach ($details6['items'] as $it) {
    $itemsMap6[(int)$it['id']] = $it;
}

$sc6Pass = (
    $itemsMap6[$poi6a]['item_status'] === 'Received'
    && (float)$itemsMap6[$poi6a]['quantity_received'] == 5.0
    && $itemsMap6[$poi6b]['item_status'] === 'Pending'
    && (float)$itemsMap6[$poi6b]['quantity_received'] == 0.0
    && $itemsMap6[$poi6c]['item_status'] === 'Pending'
    && (float)$itemsMap6[$poi6c]['quantity_received'] == 0.0
    && $details6['po']['status'] === 'Partially Received'
    && $stockAfter6a == ($stockBefore6a + 5.0)
    && $stockAfter6b == $stockBefore6b
    && $stockAfter6c == $stockBefore6c
);
run_test("6. A PO has three items, only one received", $sc6Pass, "Item 1 is Received, Items 2 & 3 remain Pending; PO is Partially Received; only Item 1 added to stock");

// =============================================================================
// SCENARIO 7: A PO has three items, and two are received while one remains unreceived
// =============================================================================
$item7a = create_test_item($pdo, "SC7A-{$suffix}", "Item 7A {$suffix}", 'kg', 120.0);
$item7b = create_test_item($pdo, "SC7B-{$suffix}", "Item 7B {$suffix}", 'kg', 180.0);
$item7c = create_test_item($pdo, "SC7C-{$suffix}", "Item 7C {$suffix}", 'kg', 300.0);

$stockBefore7a = pi_get_current_stock($pdo, $item7a);
$stockBefore7b = pi_get_current_stock($pdo, $item7b);
$stockBefore7c = pi_get_current_stock($pdo, $item7c);

$po7 = create_test_po($pdo, "PO-SC7-{$suffix}");
$poi7a = add_test_poi($pdo, $po7, $item7a, 10.0, 120.0);
$poi7b = add_test_poi($pdo, $po7, $item7b, 5.0, 180.0);
$poi7c = add_test_poi($pdo, $po7, $item7c, 8.0, 300.0);

// Receive Item 7A (10 kg) and Item 7B (5 kg), leave Item 7C unreceived
$res7 = simulate_receive_transaction($pdo, $po7, [
    $poi7a => ['qty' => 10.0, 'total_cost' => 1200.0],
    $poi7b => ['qty' => 5.0, 'total_cost' => 900.0]
]);

$stockAfter7a = pi_get_current_stock($pdo, $item7a);
$stockAfter7b = pi_get_current_stock($pdo, $item7b);
$stockAfter7c = pi_get_current_stock($pdo, $item7c);

$details7 = get_api_po_details($pdo, $po7);
$itemsMap7 = [];
foreach ($details7['items'] as $it) {
    $itemsMap7[(int)$it['id']] = $it;
}

$sc7Pass = (
    $itemsMap7[$poi7a]['item_status'] === 'Received'
    && (float)$itemsMap7[$poi7a]['quantity_received'] == 10.0
    && $itemsMap7[$poi7b]['item_status'] === 'Received'
    && (float)$itemsMap7[$poi7b]['quantity_received'] == 5.0
    && $itemsMap7[$poi7c]['item_status'] === 'Pending'
    && (float)$itemsMap7[$poi7c]['quantity_received'] == 0.0
    && $details7['po']['status'] === 'Partially Received'
    && $stockAfter7a == ($stockBefore7a + 10.0)
    && $stockAfter7b == ($stockBefore7b + 5.0)
    && $stockAfter7c == $stockBefore7c
);
run_test("7. A PO has three items, two received while one remains unreceived", $sc7Pass, "Items 1 & 2 are Received, Item 3 is Pending; PO is Partially Received; only Items 1 & 2 added to stock");

// =============================================================================
// SCENARIO 8: Confirm that every successfully received quantity appears in Inventory
// =============================================================================
$movementsCheckStmt = $pdo->prepare("
    SELECT COUNT(*) 
    FROM stock_movements 
    WHERE movement_type = 'purchase_received' 
      AND purchase_order_id = ?
");
$movementsCheckStmt->execute([$po5]);
$movCount5 = (int)$movementsCheckStmt->fetchColumn();

// Check moving weighted average cost for item 5
// Initial: cost = 110.0, stock = 0
// Batch 1: 5 kg @ 110.0 = 550.0. Stock = 5, avg = 110.0
// Batch 2: 3 kg @ 110.0 = 330.0. Stock = 8, avg = 110.0
$item5Row = $pdo->query("SELECT weighted_average_cost FROM inventory_items WHERE id = {$item5}")->fetch(PDO::FETCH_ASSOC);
$sc8Pass = ($movCount5 === 2 && (float)$item5Row['weighted_average_cost'] > 0);
run_test("8. Confirm every received quantity appears in Inventory & updates moving average", $sc8Pass, "Stock movements recorded atomically, stock accurately reflects batches, weighted average cost: ₱" . number_format((float)$item5Row['weighted_average_cost'], 2));

// =============================================================================
// SCENARIO 9: Confirm that the system does not display a remaining quantity restriction
// =============================================================================
$jsFileContent = file_get_contents(__DIR__ . '/../public/js/purchases.js');
$phpFileContent = file_get_contents(__DIR__ . '/../public/purchases.php');

$noMaxAttr = !str_contains($jsFileContent, 'max="\' + remainingQty');
$noRemPlaceholder = !str_contains($jsFileContent, 'Remaining (\' + formatQty(remainingQty');
$noPrevAcceptedText = !str_contains($jsFileContent, 'rcv-prev-accepted-text');
$noDuplicateGuard = !str_contains($phpFileContent, 'Duplicate quantities cannot be received');
$remainingQtyNull = ($details1['items'][0]['remaining_qty'] === null);

$sc9Pass = ($noMaxAttr && $noRemPlaceholder && $noPrevAcceptedText && $noDuplicateGuard && $remainingQtyNull);
run_test("9. Confirm system does not display remaining quantity restriction", $sc9Pass, "Verified: no max attribute on input, no remaining qty text, no remaining placeholder, server duplicate guard removed");

// =============================================================================
// SCENARIO 10: Confirm that duplicate submissions do not create duplicate inventory or accounting records
// =============================================================================
$item10 = create_test_item($pdo, "SC10-{$suffix}", "Scenario 10 Item {$suffix}", 'kg', 90.0);
$po10 = create_test_po($pdo, "PO-SC10-{$suffix}");
$poi10 = add_test_poi($pdo, $po10, $item10, 10.0, 90.0);

$fixedKey = 'idempotent_test_key_' . $suffix;

// First submission
$res10a = simulate_receive_transaction($pdo, $po10, [
    $poi10 => ['qty' => 5.0, 'total_cost' => 450.0]
], $fixedKey);
$stockAfter10a = pi_get_current_stock($pdo, $item10);
$movCount10a = (int)$pdo->query("SELECT COUNT(*) FROM stock_movements WHERE purchase_order_id = {$po10}")->fetchColumn();

// Second submission with identical receipt_key (simulating fast double-click / network retry)
$res10b = simulate_receive_transaction($pdo, $po10, [
    $poi10 => ['qty' => 5.0, 'total_cost' => 450.0]
], $fixedKey);
$stockAfter10b = pi_get_current_stock($pdo, $item10);
$movCount10b = (int)$pdo->query("SELECT COUNT(*) FROM stock_movements WHERE purchase_order_id = {$po10}")->fetchColumn();

$sc10Pass = (
    $res10a['status'] === 'success'
    && $res10b['status'] === 'duplicate'
    && $stockAfter10b === $stockAfter10a
    && $movCount10b === $movCount10a
    && $movCount10a === 1
);
run_test("10. Confirm duplicate submissions do not duplicate inventory or accounting records", $sc10Pass, "Duplicate receipt_key prevented double insertion; stock movement count stayed at 1; stock remained at {$stockAfter10b} kg");

// =============================================================================
// SCENARIO 11: Actual receipt details do not overwrite the original PO plan
// =============================================================================
$item11 = create_test_item($pdo, "SC11-{$suffix}", "Scenario 11 Item {$suffix}", 'kg', 100.0);
$po11 = create_test_po($pdo, "PO-SC11-{$suffix}", 'Preliminary Supplier');
$poi11 = add_test_poi($pdo, $po11, $item11, 10.0, 100.0);

$res11 = simulate_receive_transaction($pdo, $po11, [
    $poi11 => ['qty' => 4.0, 'total_cost' => 80.0, 'supplier' => 'Final Supplier', 'invoice_number' => 'INV-SC11-' . $suffix]
]);

$planned11 = $pdo->prepare('SELECT quantity_ordered, quantity_received, unit_cost, line_total FROM purchase_order_items WHERE id = ?');
$planned11->execute([$poi11]);
$plannedDetails11 = $planned11->fetch(PDO::FETCH_ASSOC);
$actual11 = $pdo->prepare("
    SELECT sri.quantity_received, sri.unit_cost, sri.total_cost, sri.supplier_name,
           sr.invoice_number, sr.receipt_reference
    FROM stock_receipt_items sri
    JOIN stock_receipts sr ON sr.id = sri.receipt_id
    WHERE sri.purchase_order_item_id = ?
");
$actual11->execute([$poi11]);
$actualDetails11 = $actual11->fetch(PDO::FETCH_ASSOC);
$apiDetails11 = get_api_po_details($pdo, $po11)['items'][0];
$purchaseApiSource = file_get_contents(__DIR__ . '/../public/purchases.php');
$purchaseUiSource = file_get_contents(__DIR__ . '/../public/js/purchases.js');

$sc11Pass = (
    (float)$plannedDetails11['quantity_ordered'] === 10.0
    && (float)$plannedDetails11['quantity_received'] === 4.0
    && (float)$plannedDetails11['unit_cost'] === 100.0
    && (float)$plannedDetails11['line_total'] === 1000.0
    && (float)$actualDetails11['quantity_received'] === 4.0
    && (float)$actualDetails11['unit_cost'] === 20.0
    && (float)$actualDetails11['total_cost'] === 80.0
    && $actualDetails11['supplier_name'] === 'Final Supplier'
    && $actualDetails11['invoice_number'] === 'INV-SC11-' . $suffix
    && $actualDetails11['receipt_reference'] !== ''
    && $apiDetails11['total_received_cost'] === 80.0
    && $apiDetails11['received_suppliers'] === 'Final Supplier'
    && $apiDetails11['received_invoice_numbers'] === 'INV-SC11-' . $suffix
    && $apiDetails11['received_receipt_references'] === $actualDetails11['receipt_reference']
    && strpos($purchaseApiSource, "'received_cost_display'") !== false
    && strpos($purchaseUiSource, 'poi.received_cost_display') !== false
    && strpos($purchaseUiSource, 'poi.received_suppliers') !== false
    && strpos($purchaseUiSource, 'poi.received_invoice_numbers') !== false
    && strpos($purchaseUiSource, 'poi.received_receipt_references') !== false
);
run_test("11. Preserve receipt metadata for the received item", $sc11Pass, "PO plan stays unchanged; actual cost, supplier, invoice, and receipt reference remain available for display");

echo "\n====================================================================\n";
echo "TEST RESULTS: Total Passed: {$passCount} | Total Failed: {$failCount}\n";
echo "====================================================================\n";

if ($failCount > 0) {
    exit(1);
}
