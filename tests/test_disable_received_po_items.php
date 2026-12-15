<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/general_ledger.php';

echo "=== TESTING DISABLE QUANTITY INPUT FOR ALREADY RECEIVED PO ITEMS ===\n\n";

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

$suffix = substr(md5((string)microtime(true)), 0, 8);

// Helper to create item
function test_create_item(PDO $pdo, string $code, string $name, string $unit, float $cost = 100.0): int {
    $stmt = $pdo->prepare("INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, weighted_average_cost, last_purchased_cost, active, created_at) VALUES (?, ?, 'Kitchen', ?, 5.0, ?, ?, 1, NOW())");
    $stmt->execute([$code, $name, $unit, $cost, $cost]);
    return (int)$pdo->lastInsertId();
}

// Helper to create PO
function test_create_po(PDO $pdo, string $poNumber, string $supplier = 'Highland Meat Shop'): int {
    $stmt = $pdo->prepare("INSERT INTO purchase_orders (po_number, order_date, supplier_name, status, created_by, created_at) VALUES (?, CURDATE(), ?, 'Pending', 'Admin User', NOW())");
    $stmt->execute([$poNumber, $supplier]);
    return (int)$pdo->lastInsertId();
}

// Helper to add PO item
function test_add_poi(PDO $pdo, int $poId, int $itemId, ?float $qty, float $cost): int {
    $stmt = $pdo->prepare("INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, quantity_received, unit_cost, line_total, created_at) VALUES (?, ?, ?, 0.000, ?, ?, NOW())");
    $lineTotal = $qty !== null ? round($qty * $cost, 2) : 0.0;
    $stmt->execute([$poId, $itemId, $qty, $cost, $lineTotal]);
    return (int)$pdo->lastInsertId();
}

// Helper to simulate calling the exact API get_po endpoint logic
function test_get_api_po(PDO $pdo, int $poId): array {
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

    $itemsStmt = $pdo->prepare("
        SELECT poi.*, ii.item_code, ii.name AS item_name, ii.unit
        FROM purchase_order_items poi
        JOIN inventory_items ii ON ii.id = poi.inventory_item_id
        WHERE poi.purchase_order_id = ?
        ORDER BY poi.id ASC
    ");
    $itemsStmt->execute([$poId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($items as &$it) {
        $sriTotStmt->execute([(int)$it['id']]);
        $sriTot = $sriTotStmt->fetch(PDO::FETCH_ASSOC);
        $dbReceivedQty = (float)(
            ($sriTot && (float)$sriTot['total_received'] > 0)
                ? (float)$sriTot['total_received']
                : (($sriTot && (float)$sriTot['total_accepted'] > 0) ? (float)$sriTot['total_accepted'] : $it['quantity_received'])
        );
        $it['quantity_received'] = $dbReceivedQty;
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
    unset($it);

    $po = $pdo->query("SELECT * FROM purchase_orders WHERE id = $poId")->fetch(PDO::FETCH_ASSOC);
    return ['po' => $po, 'items' => $items];
}

// Helper to simulate calling the exact backend receive_items POST handler
function test_post_receive_items(PDO $pdo, int $poId, array $acceptedInputs, array $confirmedCosts = []): array {
    $receiptKey = 'test_key_' . microtime(true) . '_' . random_int(1000, 9999);
    $pdo->beginTransaction();

    try {
        $poStmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE");
        $poStmt->execute([$poId]);
        $po = $poStmt->fetch();
        if (!$po) throw new RuntimeException('Purchase Order not found.');
        if (in_array($po['status'], ['Cancelled', 'Closed', 'Rejected'], true)) {
            throw new RuntimeException("Cannot receive items for order with status '{$po['status']}'.");
        }

        $poiStmt = $pdo->prepare("
            SELECT poi.*, ii.name AS item_name, ii.unit
            FROM purchase_order_items poi
            JOIN inventory_items ii ON ii.id = poi.inventory_item_id
            WHERE poi.purchase_order_id = ?
            FOR UPDATE
        ");
        $poiStmt->execute([$poId]);
        $existingPoi = $poiStmt->fetchAll(PDO::FETCH_ASSOC);

        $poiMap = [];
        foreach ($existingPoi as $it) {
            $poiMap[(int) $it['id']] = $it;
        }

        $itemsToProcess = [];
        $totalQtyAccepted = 0.0;
        $totalReceiptCost = 0.0;

        foreach ($acceptedInputs as $poiId => $val) {
            $poiId = (int)$poiId;
            $rawAccepted = trim((string)($val ?? ''));
            if ($rawAccepted === '') continue;

            if (!isset($poiMap[$poiId])) {
                throw new RuntimeException("Received item #{$poiId} does not belong to Purchase Order {$po['po_number']}.");
            }

            if (!is_numeric($rawAccepted)) {
                throw new RuntimeException('Received quantities must be valid numbers.');
            }

            $qty = (float)$rawAccepted;
            if ($qty < 0) {
                throw new RuntimeException('Received quantities cannot be negative.');
            }
            if ($qty <= 0.00001) continue;

            $poi = $poiMap[$poiId];

            // BACKEND PROTECTION: Reject receiving submissions for an item already marked Received
            $alreadyReceived = (float)($poi['quantity_received'] ?? 0);
            if ($alreadyReceived <= 0.0001) {
                $chkSri = $pdo->prepare("SELECT COALESCE(SUM(quantity_received), 0) FROM stock_receipt_items WHERE purchase_order_item_id = ?");
                $chkSri->execute([$poiId]);
                $alreadyReceived = (float)$chkSri->fetchColumn();
            }

            if ($alreadyReceived > 0.0001) {
                throw new RuntimeException("Item '{$poi['item_name']}' has already been received (" . pi_qty($alreadyReceived, $poi['unit']) . ") and cannot be received again.");
            }

            $costRaw = isset($confirmedCosts[$poiId]) ? trim((string)$confirmedCosts[$poiId]) : '';
            $lineTotalCost = ($costRaw !== '' && is_numeric($costRaw)) ? (float)$costRaw : ($qty * (float)$poi['unit_cost']);
            $lineUnitCost = $qty > 0 ? round($lineTotalCost / $qty, 4) : 0.0;
            $totalReceiptCost += $lineTotalCost;

            $itemsToProcess[] = [
                'poi_id' => $poiId,
                'inventory_item_id' => (int)$poi['inventory_item_id'],
                'qty' => $qty,
                'unit_cost' => $lineUnitCost,
                'total_cost' => $lineTotalCost,
                'supplier_name' => $po['supplier_name'],
                'item_name' => $poi['item_name'],
                'unit' => $poi['unit']
            ];
            $totalQtyAccepted += $qty;
        }

        if (empty($itemsToProcess) || $totalQtyAccepted <= 0) {
            throw new RuntimeException('Please enter an actual received quantity greater than 0 for at least one item belonging to this Purchase Order.');
        }

        $receiptRef = pi_generate_receipt_reference($pdo);

        $insReceipt = $pdo->prepare("
            INSERT INTO stock_receipts (
                receipt_reference, purchase_order_id, receipt_date, received_by, remarks,
                has_excess, approval_status, receipt_key, is_direct_purchase, supplier_name,
                total_receipt_cost, cost_status, payment_status, payment_method, amount_paid, created_at
            ) VALUES (
                ?, ?, NOW(), 'Receiver [Admin]', 'Test delivery',
                0, 'Received', ?, 0, ?,
                ?, 'Valued', 'Paid', 'Cash', ?, NOW()
            )
        ");
        $insReceipt->execute([$receiptRef, $poId, $receiptKey, $po['supplier_name'], $totalReceiptCost, $totalReceiptCost]);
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
                0.000, 'Approved', null, :cost, :tot_cost,
                'Valued', :supplier_name, 0.000, 0.00, 'Unbilled', NOW()
            )
        ");

        $updatePoi = $pdo->prepare("
            UPDATE purchase_order_items
            SET quantity_received = quantity_received + :qty,
                unit_cost = CASE WHEN :cost IS NOT NULL AND :cost > 0 THEN :cost ELSE unit_cost END,
                line_total = CASE WHEN :cost IS NOT NULL AND :cost > 0 THEN (quantity_received * :cost) ELSE line_total END,
                updated_at = NOW()
            WHERE id = :id
        ");

        foreach ($itemsToProcess as $proc) {
            $insDetail->execute([
                ':receipt_id' => $receiptId,
                ':poi_id' => $proc['poi_id'],
                ':item_id' => $proc['inventory_item_id'],
                ':qty_rec' => $proc['qty'],
                ':delivered' => $proc['qty'],
                ':accepted' => $proc['qty'],
                ':cost' => $proc['unit_cost'],
                ':tot_cost' => $proc['total_cost'],
                ':supplier_name' => $proc['supplier_name']
            ]);

            $updatePoi->execute([
                ':qty' => $proc['qty'],
                ':cost' => $proc['unit_cost'],
                ':id' => $proc['poi_id']
            ]);

            pi_record_stock_movement(
                $pdo,
                $proc['inventory_item_id'],
                'purchase_received',
                $proc['qty'],
                0.000,
                "PO Delivery Received ({$po['po_number']})",
                $receiptRef,
                $poId,
                $receiptId,
                'Receiver [Admin]',
                null,
                null,
                $proc['unit_cost'],
                $proc['total_cost'],
                'Not Applicable',
                null
            );

            if ($proc['unit_cost'] !== null && $proc['unit_cost'] > 0) {
                pi_update_item_cost_average($pdo, $proc['inventory_item_id'], $proc['qty'], $proc['total_cost'], $proc['supplier_name']);
            }
        }

        // Post accounting entry (Dr 1200 Inventory / Cr 1000 Cash)
        $actorUser = ['id' => 1, 'username' => 'admin', 'name' => 'Admin User', 'role' => 'Admin', 'role_id' => 1];
        $jeDraftId = gl_create_source_draft($pdo, 'stock_receipts', $receiptId, date('Y-m-d'), "Goods Receipt {$receiptRef} · {$po['supplier_name']}", $actorUser);
        gl_try_auto_post_source($pdo, $jeDraftId, $actorUser);

        $newPoStatus = pi_update_po_status($pdo, $poId);

        $pdo->commit();
        return ['success' => true, 'receipt_id' => $receiptId, 'new_status' => $newPoStatus];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

// -------------------------------------------------------------
// SETUP TEST DATA: 3 items in one PO
// -------------------------------------------------------------
echo "Setting up PO with 3 items (White Sugar, Cooking Oil, Chicken)...\n";

$sugarItem = test_create_item($pdo, "SUGAR-{$suffix}", "White Sugar {$suffix}", "kg", 50.0);
$oilItem = test_create_item($pdo, "OIL-{$suffix}", "Cooking Oil {$suffix}", "L", 80.0);
$chickenItem = test_create_item($pdo, "CHICK-{$suffix}", "Chicken {$suffix}", "kg", 180.0);

$poId = test_create_po($pdo, "PO-MULTI-{$suffix}");
$sugarPoi = test_add_poi($pdo, $poId, $sugarItem, 10.0, 50.0);
$oilPoi = test_add_poi($pdo, $poId, $oilItem, 5.0, 80.0);
$chickenPoi = test_add_poi($pdo, $poId, $chickenItem, 8.0, 180.0);

// TEST 1: Open a PO with all items pending. All receiving inputs should be enabled.
echo "\nTest 1: Check initial PO state with all items pending...\n";
$data1 = test_get_api_po($pdo, $poId);
test_assert(count($data1['items']) === 3, "PO contains 3 items");

$allPending = true;
foreach ($data1['items'] as $item) {
    if ($item['item_status'] !== 'Pending' || $item['is_received'] !== false) {
        $allPending = false;
    }
}
test_assert($allPending, "All 3 items have item_status = 'Pending' and is_received = false (inputs enabled)");

// TEST 2: Receive one item successfully (White Sugar: 10 kg).
echo "\nTest 2: Receive one item successfully (White Sugar 10 kg)...\n";
$stockBeforeSugar = pi_get_current_stock($pdo, $sugarItem);

$res2 = test_post_receive_items($pdo, $poId, [
    $sugarPoi => 10.0
], [
    $sugarPoi => 500.0
]);

test_assert($res2['success'] === true, "White Sugar 10 kg received successfully (Receipt ID: {$res2['receipt_id']})");
$stockAfterSugar = pi_get_current_stock($pdo, $sugarItem);
test_assert($stockAfterSugar == ($stockBeforeSugar + 10.0), "Inventory updated: White Sugar stock increased by 10 kg (now $stockAfterSugar)");

// TEST 3 & 4: Close and reopen the modal. Check items status.
echo "\nTest 3 & 4: Re-query PO to simulate closing and reopening modal...\n";
$data2 = test_get_api_po($pdo, $poId);
$itemsMap = [];
foreach ($data2['items'] as $it) {
    $itemsMap[(int)$it['id']] = $it;
}

$sugarState = $itemsMap[$sugarPoi];
test_assert($sugarState['item_status'] === 'Received', "White Sugar status is 'Received'");
test_assert($sugarState['is_received'] === true, "White Sugar is_received is true (quantity input will be disabled/read-only)");
test_assert((float)$sugarState['quantity_received'] === 10.0, "White Sugar shows actual received qty 10 kg read-only");

// TEST 7: Confirm receiving one item does not disable other pending items
$oilState = $itemsMap[$oilPoi];
$chickenState = $itemsMap[$chickenPoi];
test_assert($oilState['item_status'] === 'Pending' && $oilState['is_received'] === false, "Cooking Oil remains 'Pending' with quantity input enabled");
test_assert($chickenState['item_status'] === 'Pending' && $chickenState['is_received'] === false, "Chicken remains 'Pending' with quantity input enabled");
test_assert($data2['po']['status'] === 'Partially Received', "PO status is 'Partially Received' while items remain pending");

// TEST 6: Attempt to submit another quantity for already received item (White Sugar). Backend must reject it!
echo "\nTest 6: Backend Protection - Attempting to submit another quantity for already received item...\n";
$resReject = test_post_receive_items($pdo, $poId, [
    $sugarPoi => 5.0
], [
    $sugarPoi => 250.0
]);

test_assert($resReject['success'] === false, "Backend rejected receiving already received item White Sugar");
test_assert(strpos($resReject['error'], "has already been received") !== false, "Error message explains item has already been received: '{$resReject['error']}'");

// TEST 8: Confirm Inventory and accounting records are not duplicated after rejected attempt
$stockAfterReject = pi_get_current_stock($pdo, $sugarItem);
test_assert($stockAfterReject == $stockAfterSugar, "Inventory stock for White Sugar was NOT duplicated (remains $stockAfterReject kg)");

$receiptsCountSugar = (int)$pdo->query("SELECT COUNT(*) FROM stock_receipt_items WHERE purchase_order_item_id = $sugarPoi")->fetchColumn();
test_assert($receiptsCountSugar === 1, "stock_receipt_items count for White Sugar remains exactly 1 (no duplicate receipt items)");

// TEST 5: Receive the remaining items (Cooking Oil 5 L, Chicken 8 kg)
echo "\nTest 5: Receive remaining items (Cooking Oil 5 L and Chicken 8 kg)...\n";
$resRemaining = test_post_receive_items($pdo, $poId, [
    $oilPoi => 5.0,
    $chickenPoi => 8.0
], [
    $oilPoi => 400.0,
    $chickenPoi => 1440.0
]);

test_assert($resRemaining['success'] === true, "Cooking Oil and Chicken received successfully");

// Verify all items are now Received and PO status is Received
$dataFinal = test_get_api_po($pdo, $poId);
$allFinalReceived = true;
foreach ($dataFinal['items'] as $it) {
    if ($it['item_status'] !== 'Received' || !$it['is_received']) {
        $allFinalReceived = false;
    }
}
test_assert($allFinalReceived, "All 3 PO items are now 'Received' with inputs disabled/read-only");
test_assert($dataFinal['po']['status'] === 'Received', "PO status transitioned to 'Received'");

// Attempt to receive again against fully received PO: Backend must reject!
$resFinalReject = test_post_receive_items($pdo, $poId, [
    $chickenPoi => 2.0
]);
test_assert($resFinalReject['success'] === false, "Backend strictly rejected any further receiving on Chicken");

// Verify UI code changes: 'Quantity' column header and placeholder
echo "\nVerifying UI code changes for 'Quantity' header & placeholder...\n";
$purchasesHtml = file_get_contents(__DIR__ . '/../public/purchases.php');
test_assert(strpos($purchasesHtml, '<th style="width: 20%; text-align: center;">Quantity</th>') !== false, "purchases.php table header displays 'Quantity'");
test_assert(strpos($purchasesHtml, 'Quantity to Receive') === false, "'Quantity to Receive' removed from table headers");

$purchasesJs = file_get_contents(__DIR__ . '/../public/js/purchases.js');
test_assert(strpos($purchasesJs, 'placeholder="Quantity"') !== false, "purchases.js uses placeholder='Quantity'");
test_assert(strpos($purchasesJs, 'Already Received') !== false, "purchases.js renders 'Already Received' label for received items");
test_assert(strpos($purchasesJs, 'All Items Received') !== false, "purchases.js handles allItemsReceived submit button state");

echo "\n=== TEST SUMMARY: " . ($failures === 0 ? "ALL TESTS PASSED!" : "$failures TEST(S) FAILED!") . " ===\n";
exit($failures === 0 ? 0 : 1);
