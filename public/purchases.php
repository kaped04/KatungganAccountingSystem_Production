<?php
/**
 * Katunggan Cove Resort Management & Accounting System
 * Module: Purchase Orders & Payables
 */

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/notifications.php';
require_once __DIR__ . '/../app/general_ledger.php';
require_once __DIR__ . '/../app/pagination.php';

$authUser = auth_require_login($pdo);
auth_require_permission($pdo, 'Purchase & Payables', 'view');
$currentUser = pi_current_user();
$canViewPurchaseFinancials = auth_user_can($pdo, 'Financial Reports', 'view');
$canViewPurchaseItemCosts = $canViewPurchaseFinancials || strtolower(trim((string)($authUser['role'] ?? ''))) === 'staff';
// Creating purchase orders requires add permission; receiving and cancelling follow page access.
$canCreatePo = auth_user_can($pdo, 'Purchase & Payables', 'add');
$canRecordSupplierPayments = $canViewPurchaseFinancials && $canCreatePo;
$canReceiveDelivery = auth_user_can($pdo, 'Purchase & Payables', 'receive_delivery');
$canApproveExcess = auth_user_can($pdo, 'Purchase & Payables', 'approve_excess_delivery');
$canClosePo = auth_user_can($pdo, 'Purchase & Payables', 'delete');
$canCancelPo = auth_user_can($pdo, 'Purchase & Payables', 'edit');
$successMessage = '';
$errorMessage = '';

// Check flash messages
$flash = pi_get_flash();
if ($flash) {
    if ($flash['type'] === 'success') {
        $successMessage = $flash['message'];
    } else {
        $errorMessage = $flash['message'];
    }
}

/*
|--------------------------------------------------------------------------
| AJAX / JSON API HANDLER
|--------------------------------------------------------------------------
*/
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $api = trim($_GET['api']);

    try {
        // Quick add inventory item directly from PO modal (Section 6)
        if ($api === 'quick_add_item' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            pi_verify_csrf();
            auth_require_permission($pdo, 'Inventory', 'add');
            $name = trim($_POST['name'] ?? '');
            $category = trim($_POST['category'] ?? 'Food & Kitchen Ingredients');
            $unitRaw = trim($_POST['unit'] ?? 'piece');
            $customUnit = trim($_POST['custom_unit'] ?? '');
            $unit = pi_normalize_unit($unitRaw, $customUnit);
            $reorderRaw = trim((string)($_POST['reorder_level'] ?? '0'));
            $reorderLevel = is_numeric($reorderRaw) ? (float)$reorderRaw : -1;
            $remarks = trim($_POST['remarks'] ?? '');

            if ($name === '') {
                echo json_encode(['error' => 'Product name is required.']);
                exit;
            }
            if (mb_strlen($name, 'UTF-8') > 180) {
                echo json_encode(['error' => 'Product name cannot exceed 180 characters.']);
                exit;
            }
            if (!is_finite($reorderLevel) || $reorderLevel < 0) {
                echo json_encode(['error' => 'Minimum Stock Level must be a valid non-negative number.']);
                exit;
            }

            // Duplicate checks (Section 3.1)
            $pdo->beginTransaction();
            $dup = pi_check_item_duplicate($pdo, $name);
            if ($dup['exact']) {
                throw new RuntimeException("An item named '{$name}' already exists in inventory (Code: {$dup['exact']['item_code']}, Unit: {$dup['exact']['unit']}).");
            }

            // Generate SKU safely
            $nextNum = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM inventory_items')->fetchColumn();
            do {
                $sku = sprintf('INV-%04d', $nextNum++);
                $skuDuplicate = pi_check_item_duplicate($pdo, $name, $sku);
            } while ($skuDuplicate['code_match']);

            $ins = $pdo->prepare("
                INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, remarks, created_at)
                VALUES (?, ?, ?, ?, ?, 1, ?, NOW())
            ");
            $ins->execute([$sku, $name, $category, $unit, $reorderLevel, $remarks !== '' ? $remarks : null]);
            $newId = (int) $pdo->lastInsertId();

            pi_audit($pdo, 'Quick Add Item via PO', 'inventory_items', $newId, ['name' => $name, 'sku' => $sku]);
            $pdo->commit();

            echo json_encode([
                'success' => true,
                'item' => [
                    'id' => $newId,
                    'item_code' => $sku,
                    'name' => $name,
                    'category' => $category,
                    'unit' => $unit
                ]
            ]);
            exit;
        }

        // Pending purchase checklist data (read-only) for the Print Pending Items report.
        // Page-level permission check already requires Purchase & Payables 'view'.
        if ($api === 'pending_purchase_items' && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $reportFrom = trim((string)($_GET['from'] ?? ''));
            $reportTo = trim((string)($_GET['to'] ?? ''));
            $isValidReportDate = static function (string $value): bool {
                if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value)) return false;
                $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                return $date !== false && $date->format('Y-m-d') === $value;
            };
            if (!$isValidReportDate($reportFrom) || !$isValidReportDate($reportTo) || $reportFrom > $reportTo) {
                http_response_code(400);
                echo json_encode(['error' => 'Choose a valid date period. Date From must be on or before Date To.']);
                exit;
            }
            $orders = pi_pending_purchase_items($pdo);
            $orders = array_values(array_filter($orders, static function (array $order) use ($reportFrom, $reportTo): bool {
                $orderDate = substr((string)($order['order_date'] ?? ''), 0, 10);
                return $orderDate >= $reportFrom && $orderDate <= $reportTo;
            }));
            $rows = [];
            $lastDate = null;
            foreach ($orders as $order) {
                $dateTs = strtotime($order['order_date']);
                $dateLabel = $dateTs ? date('M. j, Y', $dateTs) : (string)$order['order_date'];
                $showDate = ($order['order_date'] !== $lastDate);
                $lastDate = $order['order_date'];
                foreach ($order['items'] as $index => $item) {
                    $rows[] = [
                        'date' => $showDate && $index === 0 ? $dateLabel : '',
                        'order_date' => $dateLabel,
                        'po_number' => $order['po_number'],
                        'item_name' => $item['item_name'],
                        'qty_to_buy' => $item['qty_to_buy'],
                    ];
                }
            }
            echo json_encode([
                'rows' => $rows,
                'total_items' => count($rows),
                'generated_at' => date('M. j, Y g:i A'),
                'period' => $reportFrom === $reportTo ? pi_date($reportFrom) : pi_date($reportFrom) . ' to ' . pi_date($reportTo),
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Get PO Details for Modal Inspection
        if ($api === 'get_po') {
            $id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) {
                echo json_encode(['error' => 'Invalid PO ID']);
                exit;
            }

            $poStmt = $pdo->prepare("
                SELECT po.*, COALESCE(NULLIF(po.supplier_name, ''), '—') AS display_supplier
                FROM purchase_orders po
                WHERE po.id = ?
            ");
            $poStmt->execute([$id]);
            $po = $poStmt->fetch(PDO::FETCH_ASSOC);

            if (!$po) {
                echo json_encode(['error' => 'Purchase order not found']);
                exit;
            }

            // Items
            $itemColumns = $canViewPurchaseFinancials
                ? 'poi.*'
                : ($canViewPurchaseItemCosts
                    ? 'poi.id, poi.purchase_order_id, poi.inventory_item_id, poi.quantity_ordered, poi.quantity_received, poi.quantity_cancelled, poi.unit_cost, poi.created_at, poi.updated_at'
                    : 'poi.id, poi.purchase_order_id, poi.inventory_item_id, poi.quantity_ordered, poi.quantity_received, poi.quantity_cancelled, poi.created_at, poi.updated_at');
            $itemsStmt = $pdo->prepare(" 
                SELECT {$itemColumns}, ii.item_code, ii.name AS item_name, ii.unit
                FROM purchase_order_items poi
                JOIN inventory_items ii ON ii.id = poi.inventory_item_id
                WHERE poi.purchase_order_id = ?
                ORDER BY poi.id ASC
            ");
            $itemsStmt->execute([$id]);
            $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

            $hasUnpriced = false;
            $pricedSubtotal = 0.0;
            $acceptedGoodsValue = 0.0;
            $receiptCostSelect = $canViewPurchaseItemCosts
                ? "SUM(CASE WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled')) THEN CASE WHEN sri.total_cost IS NOT NULL THEN sri.total_cost ELSE sri.unit_cost * sri.quantity_accepted END ELSE NULL END)"
                : 'NULL';

            $sriTotStmt = $pdo->prepare("
                SELECT 
                    COALESCE(SUM(CASE WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled')) AND (sri.approval_status IS NULL OR sri.approval_status <> 'Rejected') THEN sri.quantity_delivered ELSE 0 END), 0) AS total_delivered,
                    COALESCE(SUM(CASE WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled')) AND (sri.approval_status IS NULL OR sri.approval_status <> 'Rejected') THEN sri.quantity_accepted ELSE 0 END), 0) AS total_accepted,
                    COALESCE(SUM(CASE WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled')) AND (sri.approval_status IS NULL OR sri.approval_status <> 'Rejected') THEN sri.quantity_received ELSE 0 END), 0) AS total_received,
                    {$receiptCostSelect} AS total_received_cost,
                    GROUP_CONCAT(
                        DISTINCT CASE WHEN sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled')
                            THEN NULLIF(COALESCE(NULLIF(sri.supplier_name, ''), NULLIF(sr.supplier_name, '')), '') END
                        ORDER BY COALESCE(NULLIF(sri.supplier_name, ''), NULLIF(sr.supplier_name, ''))
                        SEPARATOR ', '
                    ) AS received_suppliers,
                    GROUP_CONCAT(DISTINCT CASE WHEN sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled') THEN NULLIF(sr.invoice_number, '') END ORDER BY sr.invoice_number SEPARATOR ', ') AS received_invoice_numbers,
                    GROUP_CONCAT(DISTINCT CASE WHEN sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled') THEN NULLIF(sr.receipt_reference, '') END ORDER BY sr.receipt_reference SEPARATOR ', ') AS received_receipt_references,
                    COALESCE(SUM(CASE WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled')) AND (sri.approval_status IS NULL OR sri.approval_status <> 'Rejected') THEN sri.quantity_rejected ELSE 0 END), 0) AS total_rejected,
                    COALESCE(SUM(CASE WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled')) AND (sri.approval_status IS NULL OR sri.approval_status <> 'Rejected') THEN sri.quantity_excess ELSE 0 END), 0) AS total_excess,
                    COALESCE(SUM(CASE WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled')) AND (sri.approval_status IS NULL OR sri.approval_status <> 'Rejected') THEN sri.quantity_pending_approval ELSE 0 END), 0) AS total_pending_excess
                FROM stock_receipt_items sri
                JOIN stock_receipts sr ON sr.id = sri.receipt_id
                WHERE sri.purchase_order_item_id = ?
            ");

            foreach ($items as &$it) {
                $ordered = $it['quantity_ordered'] !== null ? (float) $it['quantity_ordered'] : null;
                $cancelled = (float) ($it['quantity_cancelled'] ?? 0);

                // Fetch item receiving totals across receipts
                $sriTotStmt->execute([(int)$it['id']]);
                $sriTot = $sriTotStmt->fetch(PDO::FETCH_ASSOC);

                $dbReceivedQty = (float)($sriTot['total_accepted'] ?? 0);
                $it['quantity_received'] = $dbReceivedQty;
                $it['total_accepted'] = (float)($sriTot['total_accepted'] ?? $dbReceivedQty);
                $it['total_delivered'] = (float)($sriTot['total_delivered'] ?? 0);
                $it['total_received_cost'] = $sriTot['total_received_cost'] !== null
                    ? (float)$sriTot['total_received_cost']
                    : null;
                $it['received_unit_cost'] = $dbReceivedQty > 0.0001 && $it['total_received_cost'] !== null
                    ? round($it['total_received_cost'] / $dbReceivedQty, 2)
                    : null;
                $it['received_suppliers'] = (string)($sriTot['received_suppliers'] ?? '');
                $it['received_invoice_numbers'] = (string)($sriTot['received_invoice_numbers'] ?? '');
                $it['received_receipt_references'] = (string)($sriTot['received_receipt_references'] ?? '');
                $it['received_cost_display'] = !$canViewPurchaseItemCosts
                    ? 'Restricted'
                    : ($it['total_received_cost'] !== null ? pi_money($it['total_received_cost']) : '—');
                $it['total_rejected'] = (float)($sriTot['total_rejected'] ?? 0);
                $it['total_excess'] = (float)($sriTot['total_excess'] ?? 0);
                $it['total_pending_excess'] = (float)($sriTot['total_pending_excess'] ?? 0);
                $isFullyReceived = $dbReceivedQty > 0.0001
                    || ($ordered === null
                        ? $cancelled > 0.0001
                        : $cancelled >= $ordered - 0.0001);
                $it['remaining_qty'] = $ordered === null
                    ? null
                    : ($isFullyReceived ? 0.0 : max(0.0, $ordered - $cancelled));
                $it['is_fully_received'] = $isFullyReceived;
                $it['is_cancelled'] = $ordered !== null && $cancelled >= $ordered - 0.0001;
                if ($dbReceivedQty > 0) {
                    $it['item_status'] = $isFullyReceived ? 'Received' : 'Partially Received';
                    $it['is_received'] = true;
                } else {
                    $it['item_status'] = $it['is_cancelled'] ? 'Cancelled' : 'Pending';
                    $it['is_received'] = false;
                }
                $it['is_pending_receivable'] = pi_is_pending_receivable($it);

                if (!$canViewPurchaseItemCosts) {
                    $it['cost_display'] = 'Restricted';
                    $it['line_total_display'] = 'Restricted';
                    $it['po_cost_display'] = 'Restricted';
                    $it['po_line_total_display'] = 'Restricted';
                } elseif ($it['unit_cost'] === null) {
                    $hasUnpriced = true;
                    $it['po_cost_display'] = 'Not yet priced';
                    $it['po_line_total_display'] = '—';
                } else {
                    $costVal = (float)$it['unit_cost'];
                    if ($ordered !== null) {
                        $lineTotal = round($ordered * $costVal, 2);
                        $pricedSubtotal += $lineTotal;
                        $it['po_line_total_display'] = pi_money($lineTotal);
                    } else {
                        $hasUnpriced = true;
                        $it['po_line_total_display'] = '—';
                    }
                    $it['po_cost_display'] = pi_money($costVal);
                }

                if (!$canViewPurchaseItemCosts) {
                    $it['cost_display'] = 'Restricted';
                    $it['line_total_display'] = 'Restricted';
                } elseif ($dbReceivedQty > 0.0001) {
                    $it['cost_display'] = $it['received_unit_cost'] !== null
                        ? pi_money($it['received_unit_cost'])
                        : '—';
                    $it['line_total_display'] = $it['total_received_cost'] !== null
                        ? pi_money($it['total_received_cost'])
                        : '—';
                    $acceptedGoodsValue += (float)($it['total_received_cost'] ?? 0);
                } else {
                    $it['cost_display'] = '—';
                    $it['line_total_display'] = '—';
                }
                if (!$canViewPurchaseFinancials && $canViewPurchaseItemCosts) {
                    unset($it['unit_cost'], $it['received_unit_cost']);
                    $it['cost_display'] = 'Restricted';
                    $it['po_cost_display'] = 'Restricted';
                }
            }
            unset($it);
            if (!in_array((string)$po['status'], ['Cancelled', 'Closed', 'Completed', 'Rejected', 'Pending Excess Approval'], true) && $items !== []) {
                $po['status'] = pi_calculate_po_receiving_status($items);
            }
            $pendingItems = array_values(array_filter(
                $items,
                static fn(array $item): bool => !empty($item['is_pending_receivable'])
            ));

            // Receipts with detailed line breakdown
            $rcvStmt = $pdo->prepare("
                SELECT r.*, coa.account_name AS payment_account_name
                FROM stock_receipts r
                LEFT JOIN chart_of_accounts coa ON coa.id = r.payment_account_id
                WHERE r.purchase_order_id = ?
                ORDER BY r.id ASC
            ");
            $rcvStmt->execute([$id]);
            $receipts = $rcvStmt->fetchAll(PDO::FETCH_ASSOC);

            $sriStmt = $pdo->prepare("
                SELECT sri.*, ii.name AS item_name, ii.unit, poi.quantity_ordered
                FROM stock_receipt_items sri
                JOIN inventory_items ii ON ii.id = sri.inventory_item_id
                LEFT JOIN purchase_order_items poi ON poi.id = sri.purchase_order_item_id
                WHERE sri.receipt_id = ?
                ORDER BY sri.id ASC
            ");
            $supplierPaymentsStmt = $canViewPurchaseFinancials
                ? $pdo->prepare("
                    SELECT payment_reference, payment_date, amount, payment_method, remarks
                    FROM supplier_payments
                    WHERE receipt_id = ?
                    ORDER BY id ASC
                ")
                : null;

            $totalReceivedCost = 0.0;
            $hasValidReceivedCost = false;
            $validReceiptsCount = 0;

            foreach ($receipts as &$r) {
                $sriStmt->execute([(int)$r['id']]);
                $r['items'] = $sriStmt->fetchAll(PDO::FETCH_ASSOC);
                $receiptItemsCost = 0.0;
                $hasReceiptItemCost = false;

                foreach ($r['items'] as &$ri) {
                    $receivedQty = (float)($ri['quantity_received'] ?? 0);
                    $lineCost = null;
                    if ($ri['total_cost'] !== null) {
                        $lineCost = (float)$ri['total_cost'];
                        $receiptItemsCost += $lineCost;
                        $hasReceiptItemCost = true;
                    } elseif ($ri['unit_cost'] !== null && (float)$ri['quantity_accepted'] > 0) {
                        $lineCost = round((float)$ri['quantity_accepted'] * (float)$ri['unit_cost'], 2);
                        $receiptItemsCost += $lineCost;
                        $hasReceiptItemCost = true;
                    }
                    $ri['received_total_cost'] = $lineCost;
                    $ri['received_unit_cost'] = $receivedQty > 0.0001 && $lineCost !== null
                        ? round($lineCost / $receivedQty, 2)
                        : null;
                    if (!$canViewPurchaseItemCosts) {
                        unset($ri['unit_cost'], $ri['total_cost'], $ri['received_total_cost'], $ri['received_unit_cost']);
                    } elseif (!$canViewPurchaseFinancials) {
                        unset($ri['unit_cost'], $ri['total_cost'], $ri['received_unit_cost']);
                    }
                }
                unset($ri);

                if (!$canViewPurchaseItemCosts) {
                    $r['total_receipt_cost'] = null;
                }
                if (!$canViewPurchaseFinancials) {
                    $r['amount_paid'] = null;
                }
                $r['invoice_attachment_url'] = !empty($r['invoice_attachment'])
                    ? 'receipt_attachment.php?source=receipt&id=' . (int)$r['id']
                    : null;
                unset($r['invoice_attachment']);

                // Aggregate valid receipts cost across all non-rejected, non-cancelled deliveries
                $rAppStatus = $r['approval_status'] ?? 'Received';
                if (!in_array($rAppStatus, ['Rejected', 'Cancelled'], true)) {
                    $validReceiptsCount++;
                    $rcvCost = (float)($r['total_receipt_cost'] ?? 0);
                    if ($canViewPurchaseItemCosts && $r['total_receipt_cost'] === null && $hasReceiptItemCost) {
                        $rcvCost = $receiptItemsCost;
                        $r['total_receipt_cost'] = $rcvCost;
                    }
                    if ($r['total_receipt_cost'] !== null || $hasReceiptItemCost) {
                        $totalReceivedCost += $rcvCost;
                        $hasValidReceivedCost = true;
                    }
                }

                if ($supplierPaymentsStmt !== null) {
                    $supplierPaymentsStmt->execute([(int)$r['id']]);
                    $r['supplier_payments'] = $supplierPaymentsStmt->fetchAll(PDO::FETCH_ASSOC);
                    $supplierPaymentsTotal = array_sum(array_map(
                        static fn(array $payment): float => (float)$payment['amount'],
                        array_filter(
                            $r['supplier_payments'],
                            static fn(array $payment): bool => ($payment['remarks'] ?? '') !== 'Paid at receipt confirmation'
                        )
                    ));
                    $receiptPaid = (float)($r['amount_paid'] ?? 0);
                    if (($r['payment_status'] ?? null) === 'Paid' && $receiptPaid <= 0.009) {
                        $receiptPaid = (float)($r['total_receipt_cost'] ?? 0);
                    }
                    $r['total_paid'] = min(
                        (float)($r['total_receipt_cost'] ?? 0),
                        $receiptPaid + $supplierPaymentsTotal
                    );
                    $r['payable_remaining'] = in_array($r['payment_status'], ['Paid', 'Unpaid'], true)
                        && !in_array($rAppStatus, ['Rejected', 'Cancelled'], true)
                        ? max(0.0, (float)($r['total_receipt_cost'] ?? 0) - $r['total_paid'])
                        : null;
                    $r['supplier_payments_total'] = $supplierPaymentsTotal;
                } else {
                    $r['supplier_payments'] = [];
                    $r['total_paid'] = null;
                    $r['payable_remaining'] = null;
                    $r['supplier_payments_total'] = null;
                }
            }
            unset($r);

            if ($canViewPurchaseFinancials) {
                $po['has_unpriced'] = $hasUnpriced;
                $po['priced_subtotal'] = $pricedSubtotal;
                $po['accepted_goods_value'] = $acceptedGoodsValue;
                $po['total_received_cost'] = $totalReceivedCost;
                $po['valid_receipts_count'] = $validReceiptsCount;

                // When deliveries have been received, display actual total received cost; if no cost entered, display '—' (not 0.00)
                if ($validReceiptsCount > 0) {
                    $po['grand_total_display'] = $hasValidReceivedCost
                        ? pi_money($totalReceivedCost)
                        : '—';
                } else {
                    $po['grand_total_display'] = ($pricedSubtotal > 0)
                        ? ($hasUnpriced ? pi_money($pricedSubtotal) . ' (Incomplete)' : pi_money($pricedSubtotal))
                        : '—';
                }
            }

            echo json_encode([
                'po' => $po,
                'items' => $items,
                'pending_items' => $pendingItems,
                'receipts' => $receipts,
                'can_view_financials' => $canViewPurchaseFinancials,
                'can_view_item_costs' => $canViewPurchaseItemCosts,
                'can_receive_delivery' => $canReceiveDelivery,
                'can_record_supplier_payments' => $canRecordSupplierPayments,
                'can_approve_excess' => $canApproveExcess,
                'can_close_po' => $canClosePo,
                'can_cancel_po' => $canCancelPo,
                'current_user_name' => $currentUser['name'] . ' [' . $currentUser['role'] . ']',
                'csrf_token' => pi_csrf_token()
            ]);
            exit;
        }

        http_response_code(404);
        echo json_encode(['error' => 'Unsupported purchase API action.']);
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }
}

/*
|--------------------------------------------------------------------------
| POST ACTIONS HANDLER
|--------------------------------------------------------------------------
*/
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    pi_verify_csrf();
    $action = trim($_POST['action'] ?? '');
    $poNumberLockAcquired = false;

    $requiredPermission = [
        'receive_items' => ['Purchase & Payables', 'receive_delivery'],
        'approve_excess' => ['Purchase & Payables', 'approve_excess_delivery'],
        'reject_excess' => ['Purchase & Payables', 'approve_excess_delivery'],
        'close_po' => ['Purchase & Payables', 'delete'],
    ][$action] ?? null;
    if ($action === 'create_po') {
        auth_require_permission($pdo, 'Purchase & Payables', 'add');
    } elseif ($action === 'close_po') {
        if (!$canClosePo) {
            http_response_code(403);
            exit('You do not have permission to close purchase orders.');
        }
    } elseif ($action === 'cancel_po') {
        if (!$canCancelPo) {
            http_response_code(403);
            exit('You do not have permission to cancel purchase orders.');
        }
    } elseif ($requiredPermission !== null) {
        auth_require_permission($pdo, $requiredPermission[0], $requiredPermission[1]);
    } else {
        http_response_code(400);
        exit('Unsupported purchase action.');
    }

    try {
        // ==========================================
        // 1. CREATE PURCHASE ORDER (Section 7.1: Directly sets status to 'Pending')
        // ==========================================
        if ($action === 'create_po') {
            $orderDate = trim($_POST['order_date'] ?? date('Y-m-d'));
            $manualStoreName = trim($_POST['supplier_name'] ?? '');
            $notes = trim($_POST['notes'] ?? '');
            $poNumber = null;
            $itemRows = $_POST['items'] ?? [];

            // Store the entered supplier/store name on this PO only; do not create supplier records.
            $supplierName = $manualStoreName !== '' ? $manualStoreName : null;

            if (empty($orderDate) || !strtotime($orderDate)) {
                throw new RuntimeException('Please provide a valid order date.');
            }

            if (!is_array($itemRows) || empty($itemRows)) {
                throw new RuntimeException('Please add at least one line item to the purchase order.');
            }

            // Validate item rows (Section 8: unit cost is optional!)
            $validatedItems = [];
            $hasUnpriced = false;
            $pricedGrandTotal = 0.00;

            foreach ($itemRows as $row) {
                $itemId = isset($row['item_id']) ? (int) $row['item_id'] : 0;
                $qtyRaw = isset($row['quantity']) ? trim((string)$row['quantity']) : '';
                $costRaw = isset($row['unit_cost']) ? trim((string)$row['unit_cost']) : '';
                if (!$canViewPurchaseFinancials && $costRaw !== '') {
                    throw new RuntimeException('You do not have permission to view or enter purchase order costs.');
                }

                if ($itemId <= 0) continue;

                if ($qtyRaw === '') {
                    $qty = null;
                } else {
                if (!is_numeric($qtyRaw) || !is_finite((float)$qtyRaw) || (float)$qtyRaw <= 0) {
                        throw new RuntimeException('Quantity ordered must be greater than zero when specified.');
                    }
                    $qty = (float) $qtyRaw;
                }

                $itStmt = $pdo->prepare("SELECT id, name, unit FROM inventory_items WHERE id = ?");
                $itStmt->execute([$itemId]);
                $itemData = $itStmt->fetch();
                if (!$itemData) {
                    throw new RuntimeException("One or more selected inventory items are invalid.");
                }

                // If cost is empty or quantity is null, unit_cost and line_total are handled
                if ($costRaw === '') {
                    $hasUnpriced = true;
                    $unitCost = null;
                    $lineTotal = null;
                } else {
                    $unitCost = (float) $costRaw;
                    if ($unitCost < 0) {
                        throw new RuntimeException("Unit cost cannot be negative.");
                    }
                    if ($qty !== null) {
                        $lineTotal = round($qty * $unitCost, 2);
                        $pricedGrandTotal += $lineTotal;
                    } else {
                        $hasUnpriced = true;
                        $lineTotal = null;
                    }
                }

                $validatedItems[] = [
                    'item_id' => $itemId,
                    'quantity' => $qty,
                    'unit_cost' => $unitCost,
                    'line_total' => $lineTotal
                ];
            }

            if (empty($validatedItems)) {
                throw new RuntimeException('Please include at least one valid line item.');
            }

            // Serialize number allocation across concurrent sessions. The PO table also
            // has a unique key as a final database-level duplicate guard.
            $lockName = 'katunggan_purchase_order_number';
            $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
            $lockStmt->execute([$lockName]);
            if ((int) $lockStmt->fetchColumn() !== 1) {
                throw new RuntimeException('Could not reserve a unique Purchase Order number. Please try again.');
            }
            $poNumberLockAcquired = true;
            $poNumber = pi_generate_po_number($pdo);
            $pdo->beginTransaction();

            $insPo = $pdo->prepare("
                INSERT INTO purchase_orders (
                    po_number, supplier_name, order_date,
                    status, remarks, created_by, created_at
                ) VALUES (
                    :po_number, :supplier_name, :order_date,
                    'Pending', :remarks, :created_by, NOW()
                )
            ");

            $insPo->execute([
                ':po_number' => $poNumber,
                ':supplier_name' => $supplierName,
                ':order_date' => $orderDate,
                ':remarks' => $notes !== '' ? $notes : null,
                ':created_by' => $currentUser['name']
            ]);

            $poId = (int) $pdo->lastInsertId();

            $insItem = $pdo->prepare("
                INSERT INTO purchase_order_items (
                    purchase_order_id, inventory_item_id, quantity_ordered,
                    unit_cost, line_total, quantity_received, created_at
                ) VALUES (
                    :po_id, :item_id, :qty, :cost, :line_total, 0.000, NOW()
                )
            ");

            foreach ($validatedItems as $item) {
                $insItem->execute([
                    ':po_id' => $poId,
                    ':item_id' => $item['item_id'],
                    ':qty' => $item['quantity'],
                    ':cost' => $item['unit_cost'],
                    ':line_total' => $item['line_total']
                ]);
            }

            pi_audit($pdo, 'Create Purchase Order (Pending)', 'purchase_orders', $poId, [
                'po_number' => $poNumber,
                'supplier_name' => $supplierName,
                'has_unpriced' => $hasUnpriced,
                'priced_total' => $pricedGrandTotal
            ]);

            $pdo->commit();
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
            $poNumberLockAcquired = false;
            pi_set_flash('success', "Purchase Order {$poNumber} created successfully. It is now Pending and ready for receiving goods.");
            header('Location: purchases.php');
            exit;
        }

        // ==========================================
        // 2. GOODS RECEIVING (Receipt Groups, Partial Quantities, Option C GRNI)
        // ==========================================
        if ($action === 'receive_items') {
            $poId = filter_var($_POST['po_id'] ?? null, FILTER_VALIDATE_INT)
                ?: filter_input(INPUT_POST, 'po_id', FILTER_VALIDATE_INT);
            $transactionKey = trim((string)($_POST['receipt_key'] ?? ''));
            if (!$poId || $poId < 1) {
                throw new RuntimeException('A valid Purchase Order is required to receive goods.');
            }
            if ($transactionKey === '' || strlen($transactionKey) > 100) {
                throw new RuntimeException('The receiving form expired. Reload the Purchase Order and try again.');
            }

            $pdo->beginTransaction();
            $poStmt = $pdo->prepare('SELECT * FROM purchase_orders WHERE id=? FOR UPDATE');
            $poStmt->execute([$poId]);
            $po = $poStmt->fetch(PDO::FETCH_ASSOC);
            if (!$po) {
                throw new RuntimeException('Purchase Order not found. Goods cannot be received without a valid Purchase Order.');
            }
            if (in_array($po['status'], ['Cancelled', 'Closed', 'Rejected', 'Received', 'Fully Received', 'Completed'], true)) {
                throw new RuntimeException("Cannot receive items for order with status '{$po['status']}'. The order is finalized.");
            }

            $poiStmt = $pdo->prepare("
                SELECT poi.*,ii.name AS item_name,ii.unit
                FROM purchase_order_items poi
                JOIN inventory_items ii ON ii.id=poi.inventory_item_id
                WHERE poi.purchase_order_id=?
                FOR UPDATE
            ");
            $poiStmt->execute([$poId]);
            $poiMap = [];
            $receiptTotalsStmt = $pdo->prepare("
                SELECT
                    sri.purchase_order_item_id,
                    COALESCE(SUM(CASE
                        WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled'))
                            AND (sri.approval_status IS NULL OR sri.approval_status <> 'Rejected')
                        THEN COALESCE(sri.quantity_accepted, 0)
                        ELSE 0
                    END), 0) AS total_received
                FROM stock_receipt_items sri
                JOIN stock_receipts sr ON sr.id = sri.receipt_id
                WHERE sr.purchase_order_id = ?
                GROUP BY sri.purchase_order_item_id
            ");
            $receiptTotalsStmt->execute([$poId]);
            $receiptTotals = [];
            foreach ($receiptTotalsStmt->fetchAll(PDO::FETCH_ASSOC) as $receiptTotal) {
                $receiptTotals[(int)$receiptTotal['purchase_order_item_id']] = $receiptTotal;
            }
            foreach ($poiStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $itemId = (int)$item['id'];
                $item['quantity_received'] = (float)($receiptTotals[$itemId]['total_received'] ?? 0);
                $poiMap[$itemId] = $item;
            }
            if ($poiMap === []) {
                throw new RuntimeException('The selected Purchase Order has no items to receive.');
            }

            $submittedGroups = $_POST['receipt_groups'] ?? [];
            if (!is_array($submittedGroups)) {
                throw new RuntimeException('Invalid receipt-group submission. Review the form and try again.');
            }
            $groups = pi_prepare_receipt_groups($pdo, $submittedGroups, $poiMap);
            $actorUser = [
                'id' => (int)$currentUser['id'],
                'username' => (string)$currentUser['username'],
                'name' => (string)$currentUser['name'],
                'role' => (string)$currentUser['role'],
                'role_id' => (int)$currentUser['role_id'],
            ];
            $result = pi_record_receipt_groups(
                $pdo,
                (int)$poId,
                $po,
                $groups,
                $transactionKey,
                $currentUser,
                $actorUser
            );
            if ($result['duplicate']) {
                $pdo->rollBack();
                pi_set_flash('info', 'This goods receipt transaction was already recorded.');
                header('Location: purchases.php');
                exit;
            }

            $pdo->commit();
            $receiptCount = count($result['receipt_references']);
            $successMsg = "The received items were recorded in {$receiptCount} receipt group(s).";
            if (in_array($result['po_status'], ['Received', 'Fully Received'], true)) {
                $successMsg .= " All items on Purchase Order {$po['po_number']} are fulfilled.";
            } else {
                $successMsg .= " Purchase Order {$po['po_number']} remains open for its unreceived quantities.";
            }
            pi_set_flash('success', $successMsg);
            header('Location: purchases.php');
            exit;
        }

        if ($action === 'record_supplier_payment') {
            auth_require_permission($pdo, 'Purchase & Payables', 'add');
            if (!$canViewPurchaseFinancials) {
                http_response_code(403);
                exit('Access denied. Financial permission is required to record supplier payments.');
            }

            $receiptId = filter_var($_POST['receipt_id'] ?? null, FILTER_VALIDATE_INT)
                ?: filter_input(INPUT_POST, 'receipt_id', FILTER_VALIDATE_INT);
            $paymentKey = trim((string)($_POST['payment_key'] ?? ''));
            $paymentMethod = trim((string)($_POST['payment_method'] ?? ''));
            $amountRaw = trim((string)($_POST['amount'] ?? ''));
            $externalReference = trim((string)($_POST['external_reference'] ?? ''));
            if (!$receiptId || $receiptId < 1) {
                throw new RuntimeException('A valid receipt is required to record a supplier payment.');
            }
            if (preg_match('/^[A-Za-z0-9_-]{16,100}$/', $paymentKey) !== 1) {
                throw new RuntimeException('The payment form expired. Reload the Purchase Order and try again.');
            }
            if (!in_array($paymentMethod, ['Cash', 'Card', 'Online', 'Security Bank', 'Maya'], true)) {
                throw new RuntimeException('Choose Cash, Card, or Online as the supplier payment method.');
            }
            if (preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $amountRaw) !== 1 || !is_finite((float)$amountRaw) || (float)$amountRaw <= 0) {
                throw new RuntimeException('Enter a supplier payment amount greater than zero with up to two decimal places.');
            }
            if (in_array($paymentMethod, ['Security Bank', 'Maya'], true)
                && ($externalReference === '' || mb_strlen($externalReference) > 100)) {
                throw new RuntimeException('Enter the payment reference for the selected bank or Maya payment.');
            }
            if (mb_strlen($externalReference) > 100) {
                throw new RuntimeException('Payment reference cannot exceed 100 characters.');
            }

            $pdo->beginTransaction();
            $receiptStmt = $pdo->prepare("
                SELECT sr.*, po.po_number
                FROM stock_receipts sr
                JOIN purchase_orders po ON po.id = sr.purchase_order_id
                WHERE sr.id = ?
                FOR UPDATE
            ");
            $receiptStmt->execute([$receiptId]);
            $receipt = $receiptStmt->fetch(PDO::FETCH_ASSOC);
            if (!$receipt) {
                throw new RuntimeException('The selected Purchase Order receipt was not found.');
            }
            if (in_array($receipt['approval_status'], ['Rejected', 'Cancelled'], true)) {
                throw new RuntimeException('A rejected or cancelled receipt cannot be paid.');
            }
            if (!in_array($receipt['payment_status'], ['Paid', 'Unpaid'], true)) {
                throw new RuntimeException('This receipt has no Accounts Payable balance available for payment.');
            }

            $paymentKeyHash = hash('sha256', $paymentKey);
            $duplicateStmt = $pdo->prepare('SELECT receipt_id FROM supplier_payments WHERE payment_key = ? LIMIT 1 FOR UPDATE');
            $duplicateStmt->execute([$paymentKeyHash]);
            $existingReceiptId = $duplicateStmt->fetchColumn();
            if ($existingReceiptId !== false) {
                if ((int)$existingReceiptId !== (int)$receiptId) {
                    throw new RuntimeException('This payment submission key was already used for another receipt.');
                }
                $pdo->rollBack();
                pi_set_flash('info', 'This supplier payment was already recorded.');
                header('Location: purchases.php?view_po=' . (int)$receipt['purchase_order_id']);
                exit;
            }

            $receiptCostStmt = $pdo->prepare("
                SELECT COALESCE(SUM(
                    CASE
                        WHEN sri.total_cost IS NOT NULL AND sri.total_cost > 0 THEN sri.total_cost
                        WHEN sri.unit_cost IS NOT NULL THEN sri.quantity_accepted * sri.unit_cost
                        ELSE 0
                    END
                ), 0)
                FROM stock_receipt_items sri
                WHERE sri.receipt_id = ?
            ");
            $receiptCostStmt->execute([$receiptId]);
            $receiptCost = round((float)$receiptCostStmt->fetchColumn(), 2);
            if ($receiptCost <= 0.009) {
                throw new RuntimeException('This receipt has no valued inventory balance to pay.');
            }

            $postedReceiptEntry = $pdo->prepare("
                SELECT id
                FROM journal_entries
                WHERE source_table = 'stock_receipts' AND source_id = ? AND status = 'Posted'
                LIMIT 1
            ");
            $postedReceiptEntry->execute([$receiptId]);
            if ($postedReceiptEntry->fetchColumn() === false) {
                throw new RuntimeException('The receipt Accounts Payable entry must be posted before recording payment.');
            }

            $initialPaid = round((float)$receipt['amount_paid'], 2);
            if ($receipt['payment_status'] === 'Paid' && $initialPaid <= 0.009) {
                $initialPaid = $receiptCost;
            }
            $supplierPaymentsStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM supplier_payments WHERE receipt_id = ?');
            $supplierPaymentsStmt->execute([$receiptId]);
            $alreadyPaid = round((float)$supplierPaymentsStmt->fetchColumn(), 2);
            $balanceDue = max(0.0, round($receiptCost - min($receiptCost, $initialPaid) - $alreadyPaid, 2));
            $paymentAmount = round((float)$amountRaw, 2);
            if ($balanceDue <= 0.009) {
                throw new RuntimeException('This receipt has no remaining Accounts Payable balance.');
            }
            if ($paymentAmount > $balanceDue + 0.009) {
                throw new RuntimeException('The payment cannot exceed the remaining Accounts Payable balance of ' . pi_money($balanceDue) . '.');
            }

            $paymentReference = pi_generate_payment_reference($pdo);
            $paymentRemarks = $externalReference !== '' ? 'External payment reference: ' . $externalReference : null;
            $paymentDate = date('Y-m-d');
            $actor = $currentUser['name'] . ' [' . $currentUser['role'] . ']';
            $paymentInsert = $pdo->prepare("
                INSERT INTO supplier_payments (
                    invoice_id, receipt_id, payment_reference, payment_date, amount,
                    payment_method, payment_key, remarks, recorded_by
                ) VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $paymentInsert->execute([
                $receiptId,
                $paymentReference,
                $paymentDate,
                number_format($paymentAmount, 2, '.', ''),
                $paymentMethod,
                $paymentKeyHash,
                $paymentRemarks,
                substr($actor, 0, 100),
            ]);
            $paymentId = (int)$pdo->lastInsertId();
            $actorUser = [
                'id' => (int)$currentUser['id'],
                'username' => (string)$currentUser['username'],
                'name' => (string)$currentUser['name'],
                'role' => (string)$currentUser['role'],
                'role_id' => (int)$currentUser['role_id'],
            ];
            $journalEntryId = gl_create_source_draft(
                $pdo,
                'supplier_payments',
                $paymentId,
                $paymentDate,
                "Supplier Payment {$paymentReference} · Receipt {$receipt['receipt_reference']}",
                $actorUser
            );
            gl_post_source_entry($pdo, $journalEntryId, $actorUser, false);
            pi_audit($pdo, 'Record Supplier Payment', 'supplier_payments', $paymentId, [
                'receipt_reference' => $receipt['receipt_reference'],
                'payment_reference' => $paymentReference,
                'payment_method' => $paymentMethod,
                'amount' => $paymentAmount,
                'remaining_balance' => round($balanceDue - $paymentAmount, 2),
            ]);

            $pdo->commit();
            pi_set_flash('success', "Supplier payment {$paymentReference} was recorded and posted to the General Ledger.");
            header('Location: purchases.php?view_po=' . (int)$receipt['purchase_order_id']);
            exit;
        }



        // ==========================================
        // 2b. APPROVE PENDING EXCESS DELIVERY
        // ==========================================
        if ($action === 'approve_excess') {
            auth_require_permission($pdo, 'Purchase & Payables', 'approve_excess_delivery');

            $receiptId = filter_var($_POST['receipt_id'] ?? null, FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'receipt_id', FILTER_VALIDATE_INT);
            $approvalReason = trim($_POST['excess_approval_reason'] ?? 'Management approval for operational resort use');

            if (!$receiptId || $receiptId < 1) {
                throw new RuntimeException('Invalid receipt reference.');
            }

            $pdo->beginTransaction();

            $rcvStmt = $pdo->prepare("SELECT * FROM stock_receipts WHERE id = ? FOR UPDATE");
            $rcvStmt->execute([$receiptId]);
            $receipt = $rcvStmt->fetch(PDO::FETCH_ASSOC);

            if (!$receipt) throw new RuntimeException('Receipt not found.');

            $poId = (int)$receipt['purchase_order_id'];
            $poStmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE");
            $poStmt->execute([$poId]);
            $po = $poStmt->fetch(PDO::FETCH_ASSOC);

            $sriStmt = $pdo->prepare("
                SELECT sri.*, ii.name AS item_name
                FROM stock_receipt_items sri
                JOIN inventory_items ii ON ii.id = sri.inventory_item_id
                WHERE sri.receipt_id = ? AND sri.approval_status = 'Pending' AND sri.quantity_pending_approval > 0
                FOR UPDATE
            ");
            $sriStmt->execute([$receiptId]);
            $pendingItems = $sriStmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($pendingItems)) {
                $pdo->rollBack();
                pi_set_flash('info', 'There are no pending excess items to approve on this receipt.');
                header('Location: purchases.php');
                exit;
            }

            $approverIdentity = $currentUser['name'] . ' [' . $currentUser['role'] . ']';

            $updateSri = $pdo->prepare("
                UPDATE stock_receipt_items
                SET quantity_accepted = quantity_accepted + :unposted,
                    quantity_received = quantity_received + :unposted,
                    quantity_pending_approval = 0.000,
                    approval_status = 'Approved'
                WHERE id = :id
            ");

            $updatePoi = $pdo->prepare("
                UPDATE purchase_order_items
                SET quantity_received = quantity_received + :unposted,
                    updated_at = NOW()
                WHERE id = :poi_id
            ");

            foreach ($pendingItems as $pItem) {
                $unposted = (float)$pItem['quantity_pending_approval'];
                if ($unposted <= 0.0001) continue;

                $updateSri->execute([
                    ':unposted' => $unposted,
                    ':id' => $pItem['id']
                ]);

                $updatePoi->execute([
                    ':unposted' => $unposted,
                    ':poi_id' => $pItem['purchase_order_item_id']
                ]);

                // Increment stock strictly by the previously unposted excess
                pi_record_stock_movement(
                    $pdo,
                    (int)$pItem['inventory_item_id'],
                    'purchase_received',
                    $unposted,
                    0.000,
                    "PO Excess Approved ({$po['po_number']})",
                    $receipt['receipt_reference'],
                    $poId,
                    $receiptId,
                    $currentUser['name'],
                    $approvalReason
                );
            }

            // Update receipt header
            $updRcpt = $pdo->prepare("
                UPDATE stock_receipts
                SET approval_status = 'Excess Approved',
                    excess_approved_by = :app_by,
                    excess_approved_at = NOW(),
                    excess_approval_reason = :app_reason
                WHERE id = :id
            ");
            $updRcpt->execute([
                ':app_by' => $approverIdentity,
                ':app_reason' => $approvalReason,
                ':id' => $receiptId
            ]);

            $newPoStatus = pi_update_po_status($pdo, $poId);

            pi_audit($pdo, 'Approve Excess Delivery', 'stock_receipts', $receiptId, [
                'po_number' => $po['po_number'],
                'receipt_reference' => $receipt['receipt_reference'],
                'approved_by' => $approverIdentity,
                'approval_reason' => $approvalReason,
                'new_po_status' => $newPoStatus
            ]);

            $pdo->commit();
            pi_set_flash('success', "Excess delivery on receipt {$receipt['receipt_reference']} has been approved. Items added to inventory.");
            header('Location: purchases.php');
            exit;
        }

        // ==========================================
        // 2c. REJECT PENDING EXCESS DELIVERY
        // ==========================================
        if ($action === 'reject_excess') {
            auth_require_permission($pdo, 'Purchase & Payables', 'approve_excess_delivery');

            $receiptId = filter_var($_POST['receipt_id'] ?? null, FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'receipt_id', FILTER_VALIDATE_INT);
            $rejectionReason = trim($_POST['rejection_reason'] ?? 'Excess stock rejected by management; return to supplier');

            if (!$receiptId || $receiptId < 1) {
                throw new RuntimeException('Invalid receipt reference.');
            }

            $pdo->beginTransaction();

            $rcvStmt = $pdo->prepare("SELECT * FROM stock_receipts WHERE id = ? FOR UPDATE");
            $rcvStmt->execute([$receiptId]);
            $receipt = $rcvStmt->fetch(PDO::FETCH_ASSOC);

            if (!$receipt) throw new RuntimeException('Receipt not found.');

            $poId = (int)$receipt['purchase_order_id'];
            $poStmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE");
            $poStmt->execute([$poId]);
            $po = $poStmt->fetch(PDO::FETCH_ASSOC);

            $sriStmt = $pdo->prepare("
                SELECT sri.*
                FROM stock_receipt_items sri
                WHERE sri.receipt_id = ? AND sri.approval_status = 'Pending' AND sri.quantity_pending_approval > 0
                FOR UPDATE
            ");
            $sriStmt->execute([$receiptId]);
            $pendingItems = $sriStmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($pendingItems)) {
                $pdo->rollBack();
                pi_set_flash('info', 'There are no pending excess items to reject on this receipt.');
                header('Location: purchases.php');
                exit;
            }

            $approverIdentity = $currentUser['name'] . ' [' . $currentUser['role'] . ']';

            $updateSri = $pdo->prepare("
                UPDATE stock_receipt_items
                SET quantity_rejected = quantity_rejected + quantity_pending_approval,
                    quantity_pending_approval = 0.000,
                    approval_status = 'Rejected',
                    rejection_reason = :rej_reason
                WHERE id = :id
            ");

            foreach ($pendingItems as $pItem) {
                $updateSri->execute([
                    ':rej_reason' => $rejectionReason,
                    ':id' => $pItem['id']
                ]);
                // ZERO stock movements inserted or removed. Previously accepted stock stays untouched.
            }

            $updRcpt = $pdo->prepare("
                UPDATE stock_receipts
                SET approval_status = 'Excess Rejected',
                    excess_approved_by = :app_by,
                    excess_approved_at = NOW(),
                    excess_approval_reason = :app_reason
                WHERE id = :id
            ");
            $updRcpt->execute([
                ':app_by' => $approverIdentity,
                ':app_reason' => $rejectionReason,
                ':id' => $receiptId
            ]);

            $newPoStatus = pi_update_po_status($pdo, $poId);

            pi_audit($pdo, 'Reject Excess Delivery', 'stock_receipts', $receiptId, [
                'po_number' => $po['po_number'],
                'receipt_reference' => $receipt['receipt_reference'],
                'rejected_by' => $approverIdentity,
                'rejection_reason' => $rejectionReason,
                'new_po_status' => $newPoStatus
            ]);

            $pdo->commit();
            pi_set_flash('success', "Excess delivery on receipt {$receipt['receipt_reference']} was rejected. No additional inventory added.");
            header('Location: purchases.php');
            exit;
        }

        // ==========================================
        // 2d. SHORT-CLOSE PURCHASE ORDER (Unfulfilled balance cancellation)
        // ==========================================
        if ($action === 'close_po') {
            if (!$canClosePo) {
                http_response_code(403);
                exit('Access denied. You do not have permission to close purchase orders.');
            }

            $poId = filter_var($_POST['po_id'] ?? null, FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'po_id', FILTER_VALIDATE_INT);
            $closeReason = trim($_POST['close_reason'] ?? '');

            if (!$poId) throw new RuntimeException('Invalid purchase order.');
            if ($closeReason === '') {
                throw new RuntimeException('Please provide a reason for closing the outstanding order balance.');
            }

            $pdo->beginTransaction();

            $poStmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE");
            $poStmt->execute([$poId]);
            $po = $poStmt->fetch(PDO::FETCH_ASSOC);

            if (!$po) throw new RuntimeException('Purchase order not found.');
            if (in_array($po['status'], ['Cancelled', 'Closed', 'Fully Received', 'Over-Received'], true)) {
                throw new RuntimeException("Cannot close purchase order with status '{$po['status']}'.");
            }

            $poiStmt = $pdo->prepare("SELECT * FROM purchase_order_items WHERE purchase_order_id = ? FOR UPDATE");
            $poiStmt->execute([$poId]);
            $items = $poiStmt->fetchAll(PDO::FETCH_ASSOC);

            $acceptedTotalsStmt = $pdo->prepare("
                SELECT
                    sri.purchase_order_item_id,
                    COALESCE(SUM(CASE
                        WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled'))
                            AND (sri.approval_status IS NULL OR sri.approval_status <> 'Rejected')
                        THEN COALESCE(sri.quantity_accepted, 0)
                        ELSE 0
                    END), 0) AS quantity_received
                FROM stock_receipt_items sri
                JOIN stock_receipts sr ON sr.id = sri.receipt_id
                WHERE sr.purchase_order_id = ?
                GROUP BY sri.purchase_order_item_id
            ");
            $acceptedTotalsStmt->execute([$poId]);
            $acceptedTotals = [];
            foreach ($acceptedTotalsStmt->fetchAll(PDO::FETCH_ASSOC) as $acceptedTotal) {
                $acceptedTotals[(int)$acceptedTotal['purchase_order_item_id']] = (float)$acceptedTotal['quantity_received'];
            }

            $closerIdentity = $currentUser['name'] . ' [' . $currentUser['role'] . ']';

            $updPoi = $pdo->prepare("
                UPDATE purchase_order_items
                SET quantity_cancelled = :cancelled,
                    updated_at = NOW()
                WHERE id = :id
            ");

            foreach ($items as $it) {
                if ($it['quantity_ordered'] !== null) {
                    $cancelled = (float)($it['quantity_cancelled'] ?? 0);
                    $received = $acceptedTotals[(int)$it['id']] ?? 0.0;
                    $rem = max(0.0, (float)$it['quantity_ordered'] - $received - $cancelled);
                    $cancelled += $rem;
                } else {
                    $cancelled = 0.000;
                }
                $updPoi->execute([
                    ':cancelled' => $cancelled,
                    ':id' => $it['id']
                ]);
            }

            $updPo = $pdo->prepare("
                UPDATE purchase_orders
                SET status = 'Closed',
                    closed_by = :closed_by,
                    closed_at = NOW(),
                    close_reason = :close_reason,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $updPo->execute([
                ':closed_by' => $closerIdentity,
                ':close_reason' => $closeReason,
                ':id' => $poId
            ]);

            pi_audit($pdo, 'Short-Close Purchase Order', 'purchase_orders', $poId, [
                'po_number' => $po['po_number'],
                'closed_by' => $closerIdentity,
                'close_reason' => $closeReason
            ]);

            $pdo->commit();
            pi_set_flash('success', "Purchase Order {$po['po_number']} has been closed. Outstanding quantities cancelled.");
            header('Location: purchases.php');
            exit;
        }

        // ==========================================
        // 3. CANCEL PURCHASE ORDER (Section 7.1)
        // ==========================================
        if ($action === 'cancel_po') {
            $poId = filter_var($_POST['po_id'] ?? null, FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'po_id', FILTER_VALIDATE_INT);
            $reason = trim($_POST['cancel_reason'] ?? '');

            if (!$poId) throw new RuntimeException('Invalid PO.');

            $pdo->beginTransaction();
            $poStmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE");
            $poStmt->execute([$poId]);
            $po = $poStmt->fetch();
            if (!$po) throw new RuntimeException('PO not found.');

            // Verify no goods have been accepted on a valid receipt.
            $receivedStmt = $pdo->prepare("
                SELECT COALESCE(SUM(sri.quantity_accepted), 0)
                FROM stock_receipt_items sri
                JOIN stock_receipts sr ON sr.id = sri.receipt_id
                WHERE sr.purchase_order_id = ?
                    AND (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled'))
                    AND (sri.approval_status IS NULL OR sri.approval_status <> 'Rejected')
            ");
            $receivedStmt->execute([$poId]);
            $recCount = (float)$receivedStmt->fetchColumn();
            if ($recCount > 0.0001) {
                throw new RuntimeException("Cannot cancel Purchase Order {$po['po_number']} because goods have already been received. Please perform an authorized stock return or adjustment instead.");
            }

            $pdo->prepare("UPDATE purchase_orders SET status = 'Cancelled', remarks = CONCAT(COALESCE(remarks, ''), ' [Cancelled: ', ? , ']'), updated_at = NOW() WHERE id = ?")->execute([$reason ?: 'User cancelled order', $poId]);

            pi_audit($pdo, 'Cancel PO', 'purchase_orders', $poId, ['reason' => $reason]);
            $pdo->commit();

            pi_set_flash('success', "Purchase Order {$po['po_number']} has been cancelled.");
            header('Location: purchases.php');
            exit;
        }

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($poNumberLockAcquired) {
            try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(['katunggan_purchase_order_number']); } catch (Throwable $ignored) {}
        }
        $errorMessage = $e->getMessage();
    }
}

/*
|--------------------------------------------------------------------------
| QUERY PURCHASE ORDERS (Tabs: All, Pending, Cancelled)
|--------------------------------------------------------------------------
*/
$activeTab = trim($_GET['tab'] ?? 'all');
if (!in_array($activeTab, ['all', 'pending', 'cancelled'], true)) $activeTab = 'all';
$requestedViewPoId = filter_input(INPUT_GET, 'view_po', FILTER_VALIDATE_INT)
    ?: filter_var($_GET['view_po'] ?? null, FILTER_VALIDATE_INT);

$search = trim($_GET['search'] ?? '');

$receivedQuantityExpression = static function (string $itemAlias): string {
    return "(SELECT COALESCE(SUM(CASE
            WHEN (received_sr.approval_status IS NULL OR received_sr.approval_status NOT IN ('Rejected', 'Cancelled'))
                AND (received_sri.approval_status IS NULL OR received_sri.approval_status <> 'Rejected')
            THEN COALESCE(received_sri.quantity_accepted, 0)
            ELSE 0
        END), 0)
        FROM stock_receipt_items received_sri
        JOIN stock_receipts received_sr ON received_sr.id = received_sri.receipt_id
        WHERE received_sri.purchase_order_item_id = {$itemAlias}.id)";
};
$pendingItemCondition = static function (string $itemAlias) use ($receivedQuantityExpression): string {
    $received = $receivedQuantityExpression($itemAlias);
    return "(
        ({$itemAlias}.quantity_ordered IS NULL
            AND {$received} <= 0.0001
            AND COALESCE({$itemAlias}.quantity_cancelled, 0) <= 0.0001)
        OR
        ({$itemAlias}.quantity_ordered IS NOT NULL
            AND {$received} <= 0.0001
            AND COALESCE({$itemAlias}.quantity_cancelled, 0) < {$itemAlias}.quantity_ordered - 0.0001)
    )";
};
$receivableItemCondition = static function (string $itemAlias) use ($pendingItemCondition): string {
    return $pendingItemCondition($itemAlias);
};
$receivableOrderItemCondition = $receivableItemCondition('poi');
$pendingPendingItemCondition = $pendingItemCondition('pending_poi');
$receivedForPoi = $receivedQuantityExpression('received_poi');
$receivedForUnreceivedPoi = $receivedQuantityExpression('unreceived_poi');
$hasPendingItems = "EXISTS (
    SELECT 1
    FROM purchase_order_items pending_poi
    WHERE pending_poi.purchase_order_id = po.id
        AND " . $pendingPendingItemCondition . "
)";
$hasReceivedItems = "EXISTS (
    SELECT 1
    FROM purchase_order_items received_poi
    WHERE received_poi.purchase_order_id = po.id
        AND {$receivedForPoi} > 0.0001
)";
$fullyReceivedOrderCondition = "(
    EXISTS (
        SELECT 1 FROM purchase_order_items fulfilled_poi
        WHERE fulfilled_poi.purchase_order_id = po.id
    )
    AND NOT EXISTS (
        SELECT 1
        FROM purchase_order_items unreceived_poi
        WHERE unreceived_poi.purchase_order_id = po.id
            AND (
                (unreceived_poi.quantity_ordered IS NULL
                    AND {$receivedForUnreceivedPoi} <= 0.0001
                    AND COALESCE(unreceived_poi.quantity_cancelled, 0) <= 0.0001)
                OR
                (unreceived_poi.quantity_ordered IS NOT NULL
                    AND {$receivedForUnreceivedPoi} <= 0.0001
                    AND COALESCE(unreceived_poi.quantity_cancelled, 0) < unreceived_poi.quantity_ordered - 0.0001)
            )
    )
)";

$where = ['1=1'];
$params = [];

if ($activeTab === 'pending') {
    $where[] = "po.status NOT IN ('Cancelled', 'Closed', 'Completed', 'Rejected', 'Received', 'Fully Received')";
    $where[] = "({$hasPendingItems} OR po.status = 'Pending Excess Approval')";
} elseif ($activeTab === 'cancelled') {
    $where[] = "po.status IN ('Cancelled', 'Rejected')";
} elseif ($activeTab !== 'all') {
    $where[] = "po.status NOT IN ('Cancelled', 'Closed', 'Completed', 'Rejected', 'Received', 'Fully Received')";
    $where[] = "(NOT ({$fullyReceivedOrderCondition}) OR po.status = 'Pending Excess Approval')";
} else {
    $where[] = "po.status NOT IN ('Received', 'Fully Received')";
    $where[] = "(NOT ({$fullyReceivedOrderCondition}) OR po.status = 'Pending Excess Approval')";
}

if ($search !== '') {
    $searchPattern = "%{$search}%";
    $where[] = "(
        po.po_number LIKE :search_po_number
        OR po.supplier_name LIKE :search_po_supplier
        OR EXISTS (
            SELECT 1
            FROM purchase_order_items search_poi
            JOIN inventory_items search_ii ON search_ii.id = search_poi.inventory_item_id
            WHERE search_poi.purchase_order_id = po.id
                AND search_ii.name LIKE :search_item_name
        )
        OR EXISTS (
            SELECT 1
            FROM stock_receipts sr
            LEFT JOIN stock_receipt_items sri ON sri.receipt_id = sr.id
            WHERE sr.purchase_order_id = po.id
                AND (
                    sr.supplier_name LIKE :search_receipt_supplier
                    OR sri.supplier_name LIKE :search_receipt_item_supplier
                )
        )
    )";
    $params[':search_po_number'] = $searchPattern;
    $params[':search_po_supplier'] = $searchPattern;
    $params[':search_item_name'] = $searchPattern;
    $params[':search_receipt_supplier'] = $searchPattern;
    $params[':search_receipt_item_supplier'] = $searchPattern;
}

$whereSql = implode(' AND ', $where);
$receivedForOrderItem = $receivedQuantityExpression('poi');

$supplierJoins = "LEFT JOIN (
    SELECT
        sr.purchase_order_id,
        GROUP_CONCAT(
            DISTINCT NULLIF(COALESCE(NULLIF(sri.supplier_name, ''), NULLIF(sr.supplier_name, '')), '')
            ORDER BY COALESCE(NULLIF(sri.supplier_name, ''), NULLIF(sr.supplier_name, ''))
            SEPARATOR ', '
        ) AS actual_supplier_names
    FROM stock_receipts sr
    LEFT JOIN stock_receipt_items sri ON sri.receipt_id = sr.id
    WHERE sr.is_direct_purchase = 0
        AND (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled'))
    GROUP BY sr.purchase_order_id
) received_suppliers ON received_suppliers.purchase_order_id = po.id";

$poQuery = "
    SELECT 
        po.id,
        po.po_number,
        po.order_date,
        po.expected_delivery_date,
        COALESCE(NULLIF(po.supplier_name, ''), '—') AS display_supplier,
        received_suppliers.actual_supplier_names,
        CASE
            WHEN po.status IN ('Cancelled', 'Closed', 'Completed', 'Rejected', 'Pending Excess Approval', 'Over-Received') THEN po.status
            WHEN {$fullyReceivedOrderCondition} THEN 'Fully Received'
            WHEN {$hasReceivedItems} THEN 'Partially Received'
            ELSE 'Pending'
        END AS po_status,
        po.remarks,
        po.created_by,
        GROUP_CONCAT(DISTINCT ii.name ORDER BY ii.name SEPARATOR ', ') AS item_names,
        COUNT(DISTINCT CASE WHEN {$receivableOrderItemCondition} THEN poi.id END) AS receivable_item_count,
        COUNT(DISTINCT poi.inventory_item_id) AS unique_item_count,
        COALESCE(SUM({$receivedForOrderItem}), 0) AS total_received
    FROM purchase_orders po
    {$supplierJoins}
    LEFT JOIN purchase_order_items poi ON poi.purchase_order_id = po.id
    LEFT JOIN inventory_items ii ON ii.id = poi.inventory_item_id
    WHERE {$whereSql}
    GROUP BY po.id, received_suppliers.actual_supplier_names
    ORDER BY po.order_date DESC, po.id DESC
";

$stmt = $pdo->prepare($poQuery);
$stmt->execute($params);
$rawOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$purchaseOrders = [];
foreach ($rawOrders as $order) {
    $purchaseOrders[] = $order;
}

// Server-side pagination for Purchase Orders
$poPerPageChoice = (int)($_GET['per_page'] ?? 10);
$poPage = (int)($_GET['page'] ?? 1);
$poPagination = app_paginate(count($purchaseOrders), $poPage, $poPerPageChoice);
$pagedPurchaseOrders = array_slice($purchaseOrders, $poPagination['offset'], $poPagination['per_page']);
if ($requestedViewPoId && $requestedViewPoId > 0) {
    $requestedPo = null;
    foreach ($purchaseOrders as $order) {
        if ((int)$order['id'] === $requestedViewPoId) {
            $requestedPo = $order;
            break;
        }
    }
    $isRequestedPoOnPage = false;
    foreach ($pagedPurchaseOrders as $order) {
        if ((int)$order['id'] === $requestedViewPoId) {
            $isRequestedPoOnPage = true;
            break;
        }
    }
    if ($requestedPo !== null && !$isRequestedPoOnPage) {
        if (count($pagedPurchaseOrders) >= $poPagination['per_page'] && $pagedPurchaseOrders !== []) {
            array_pop($pagedPurchaseOrders);
        }
        $pagedPurchaseOrders[] = $requestedPo;
    }
}
$poTabQueryParams = $_GET;
unset($poTabQueryParams['page']);
unset($poTabQueryParams['payment_status']);
unset($poTabQueryParams['view_po']);
$poTabQueryParams['tab'] = $activeTab;
$poTabQueryParams['per_page'] = $poPagination['per_page'];

$tabCountStmt = $pdo->query("SELECT
    SUM(CASE WHEN po.status NOT IN ('Cancelled', 'Closed', 'Completed', 'Rejected', 'Received', 'Fully Received')
        AND ({$hasPendingItems} OR po.status = 'Pending Excess Approval') THEN 1 ELSE 0 END) AS pending_count,
    SUM(CASE WHEN po.status IN ('Cancelled', 'Rejected') THEN 1 ELSE 0 END) AS cancelled_count,
    SUM(CASE WHEN po.status NOT IN ('Received', 'Fully Received')
        AND (NOT ({$fullyReceivedOrderCondition}) OR po.status = 'Pending Excess Approval') THEN 1 ELSE 0 END) AS total_count
    FROM purchase_orders po");
$tabCountsRow = $tabCountStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$tabCounts = [
    'pending' => (int)($tabCountsRow['pending_count'] ?? 0),
    'cancelled' => (int)($tabCountsRow['cancelled_count'] ?? 0),
    'total' => (int)($tabCountsRow['total_count'] ?? 0),
];
// Active items for PO item selector
$inventoryItemColumns = $canViewPurchaseFinancials
    ? 'id, item_code, name, category, unit, reorder_level, last_purchased_cost'
    : 'id, item_code, name, category, unit, reorder_level';
$inventoryItems = $pdo->query("SELECT {$inventoryItemColumns} FROM inventory_items WHERE active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase &amp; Payables | Katunggan Cove Resort</title>
    <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>">
    <link rel="stylesheet" href="css/collections.css?v=20261223_01">
    <link rel="stylesheet" href="css/purchases.css?v=<?= filemtime(__DIR__ . '/css/purchases.css') ?>">
</head>
<body class="purchases-page">

<div class="page-layout">
    <?php require_once __DIR__ . '/../app/sidebar.php'; ?>

    <main class="main-content">
        <?php require __DIR__ . '/../app/header.php'; ?>
        <div class="print-header" style="display: none;">
            <div class="print-brand">
                <h2>KATUNGGAN COVE RESORT</h2>
                <h1>Purchase Orders Report</h1>
                <p>Procurement Orders and Fulfillment Status</p>
            </div>
            <div class="print-meta">
                <div>Date: <strong><?= date('m-d-Y') ?></strong></div>
                <div>System: <strong>Accounting Management System</strong></div>
            </div>
        </div>
        <header class="page-header">
            <div>
                <h1 class="page-title">Purchase Orders &amp; Supplier Payables</h1>
                <p class="page-description">Create purchase orders and receive physical deliveries with complete traceability.</p>
            </div>
            <div class="header-actions">
                <button type="button" class="report-export-toggle purchase-print-po-toggle" id="btnPrintPendingItems" data-open-modal="printPoModal" aria-label="Print Purchase Order" title="Print Purchase Order">
                    <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                        <path d="M6 9V3h12v6"></path>
                        <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path>
                        <path d="M6 14h12v7H6z"></path>
                        <path d="M18 12h.01"></path>
                    </svg>
                </button>
                <?php if ($canCreatePo): ?>
                    <button type="button" class="btn btn-primary" id="openNewPoModal" data-open-modal="createPoModal">+ New PO</button>
                <?php endif; ?>
            </div>
        </header>

        <div class="modal" id="printPoModal" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-header">
                    <div><h2>Print Purchase Order</h2><p>Choose the section and date period to include in the printout.</p></div>
                    <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
                </div>
                <div class="modal-body print-po-modal-body">
                    <div class="filter-field">
                        <label for="pendingReportSection">Purchase Order section</label>
                        <select id="pendingReportSection">
                            <option value="checklist">Pending Item Checklist</option>
                            <option value="overview">Purchase Order Overview</option>
                            <option value="items">Pending Item Details</option>
                        </select>
                    </div>
                    <div class="filter-field">
                        <label for="pendingReportMode">Date filter</label>
                        <select id="pendingReportMode">
                            <option value="date">Date</option><option value="range">Date Range</option><option value="week">Weekly</option><option value="month">Monthly</option>
                        </select>
                    </div>
                    <div class="filter-field" id="pendingReportDateField">
                        <label for="pendingReportDate">Date</label><input type="date" id="pendingReportDate">
                    </div>
                    <div class="report-date-range" id="pendingReportRangeFields" hidden>
                        <div class="filter-field"><label for="pendingReportFrom">Date From</label><input type="date" id="pendingReportFrom"></div>
                        <div class="filter-field"><label for="pendingReportTo">Date To</label><input type="date" id="pendingReportTo"></div>
                    </div>
                    <div class="filter-field" id="pendingReportWeekField" hidden>
                        <label for="pendingReportWeek">Week of</label><input type="date" id="pendingReportWeek">
                    </div>
                    <div class="filter-field" id="pendingReportMonthField" hidden>
                        <label for="pendingReportMonth">Month</label><input type="month" id="pendingReportMonth">
                    </div>
                    <div class="report-generation-error" id="pendingReportError" role="alert" hidden></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-close-modal>Close</button>
                    <button type="button" class="btn btn-primary" id="generatePendingItemsPrint">Print Selected Section</button>
                </div>
            </div>
        </div>

        <?php if ($successMessage !== ''): ?>
            <div class="purchase-toast purchase-toast-success" role="status" data-auto-dismiss>
                <span><?= pi_h($successMessage) ?></span>
                <button type="button" class="purchase-toast-close" aria-label="Dismiss notification">&times;</button>
            </div>
        <?php endif; ?>
        <?php if ($errorMessage !== ''): ?>
            <div class="purchase-toast purchase-toast-error" role="alert" data-auto-dismiss>
                <span><?= pi_h($errorMessage) ?></span>
                <button type="button" class="purchase-toast-close" aria-label="Dismiss notification">&times;</button>
            </div>
        <?php endif; ?>

        <!-- Purchase Order status filters -->
        <div class="filter-tabs-container">
            <div class="filter-tabs">
                <a href="purchases.php?<?= pi_h(http_build_query(array_merge($poTabQueryParams, ['tab' => 'all']))) ?>" class="filter-tab <?= $activeTab === 'all' ? 'active' : '' ?>">
                    All <span class="tab-badge"><?= $tabCounts['total'] ?></span>
                </a>
                <a href="purchases.php?<?= pi_h(http_build_query(array_merge($poTabQueryParams, ['tab' => 'pending']))) ?>" class="filter-tab <?= $activeTab === 'pending' ? 'active' : '' ?>">
                    Pending <span class="tab-badge"><?= $tabCounts['pending'] ?></span>
                </a>
                <a href="purchases.php?<?= pi_h(http_build_query(array_merge($poTabQueryParams, ['tab' => 'cancelled']))) ?>" class="filter-tab <?= $activeTab === 'cancelled' ? 'active' : '' ?>">
                    Cancelled <span class="tab-badge"><?= $tabCounts['cancelled'] ?></span>
                </a>
            </div>

            <!-- Purchase order search -->
            <form method="GET" action="purchases.php" class="tab-search-form" id="poSearchForm">
                <input type="hidden" name="tab" value="<?= pi_h($activeTab) ?>">
                <input type="hidden" name="per_page" value="<?= (int)$poPagination['per_page'] ?>">
                <input type="hidden" name="page" value="1">
                <div class="search-input">
                    <svg class="search-icon" aria-hidden="true" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                    <input type="search" name="search" value="<?= pi_h($search) ?>" placeholder="Search PO number, supplier, or item...">
                </div>
            </form>
        </div>

        <!-- Purchase Orders Table -->
        <section class="panel">
            <div class="table-wrap po-table-wrap">
                <table class="data-table" id="poTable">
                    <thead>
                        <tr>
                            <th class="col-po-no">PO Number</th>
                            <th class="col-date">Order Date</th>
                            <th class="col-supplier">Supplier</th>
                            <th class="col-product">Item</th>
                            <th class="col-items-count">Item Quantity</th>
                            <th class="col-status">Status</th>
                            <th class="col-submitted-by">Submitted By</th>
                            <th class="col-actions">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pagedPurchaseOrders)): ?>
                            <tr>
                                <td colspan="8" class="empty-state">
                                    <?php if ($search !== ''): ?>
                                        No purchase orders match &ldquo;<?= pi_h($search) ?>&rdquo; in the selected status tab.
                                    <?php else: ?>
                                        No purchase orders found matching this view.
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($pagedPurchaseOrders as $po): ?>
                                <?php
                                $status = $po['po_status'];
                                $itemNames = trim((string)($po['item_names'] ?? ''));
                                $receivableItemCount = (int)($po['receivable_item_count'] ?? 0);
                                $uniqueItemCount = (int)($po['unique_item_count'] ?? 0);
                                $actualSupplierNames = trim((string)($po['actual_supplier_names'] ?? ''));
                                $supplierDisplay = $actualSupplierNames !== '' ? $actualSupplierNames : $po['display_supplier'];
                                $badgeClass = 'status-draft';
                                if ($status === 'Pending') $badgeClass = 'status-pending-approval';
                                elseif ($status === 'Pending Excess Approval') $badgeClass = 'status-pending-approval';
                                elseif ($status === 'Partially Received') $badgeClass = 'status-partially-received';
                                elseif ($status === 'Received' || $status === 'Fully Received') $badgeClass = 'status-fully-received';
                                elseif ($status === 'Over-Received') $badgeClass = 'status-fully-received';
                                elseif ($status === 'Closed') $badgeClass = 'status-draft';
                                elseif ($status === 'Cancelled' || $status === 'Rejected') $badgeClass = 'status-rejected';

                                ?>
                                <tr class="po-clickable-row" data-po-id="<?= (int)$po['id'] ?>" tabindex="0" aria-label="View purchase order details for <?= pi_h($po['po_number']) ?>">
                                    <td class="col-po-no">
                                        <button type="button" class="link-btn view-po-btn" data-po-id="<?= (int) $po['id'] ?>">
                                            <strong><?= pi_h($po['po_number']) ?></strong>
                                        </button>
                                    </td>
                                    <td class="col-date"><?= pi_date($po['order_date']) ?></td>
                                    <td class="col-supplier">
                                        <div class="description-main"><?= pi_h($supplierDisplay) ?></div>
                                    </td>
                                    <td class="col-product">
                                        <div class="col-items" title="<?= pi_h($itemNames ?: '—') ?>"><?= pi_h($itemNames ?: '—') ?></div>
                                    </td>
                                    <td class="col-items-count" style="text-align: center;">
                                        <?= number_format($uniqueItemCount) ?>
                                    </td>
                                    <td class="col-status" style="text-align: center;">
                                        <span class="status-pill <?= $badgeClass ?>">
                                            <?= pi_h($status) ?>
                                        </span>
                                    </td>
                                    <td class="col-submitted-by"><?= pi_h((string)($po['created_by'] ?? '—')) ?></td>
                                    <td class="col-actions" style="text-align: right;">
                                        <div class="table-actions">
                                            <?php 
                                            // Receive action is strictly disabled/hidden on completed, received, closed or cancelled orders
                                            $canReceiveOrder = $canReceiveDelivery && in_array($status, ['Pending', 'Partially Received', 'Ordered', 'Approved'], true);
                                            ?>
                                            <!-- If order can receive items: Primary compact Receive button -->
                                            <?php if ($canReceiveOrder && $receivableItemCount > 0): ?>
                                                <button type="button" class="btn btn-primary btn-sm open-receive-modal-btn" data-po-id="<?= (int) $po['id'] ?>" data-po-number="<?= pi_h($po['po_number']) ?>" data-supplier="<?= pi_h($po['display_supplier']) ?>" data-date="<?= pi_date($po['order_date']) ?>" data-items="<?= $receivableItemCount ?>">
                                                    Receive
                                                </button>
                                            <?php endif; ?>

                                            <?php if ($canCancelPo && $status === 'Pending' && (float)$po['total_received'] <= 0.0001): ?>
                                                <button type="button" class="btn btn-danger btn-sm open-cancel-btn" data-po-id="<?= (int) $po['id'] ?>" data-po-number="<?= pi_h($po['po_number']) ?>" title="Cancel Purchase Order">
                                                    Cancel
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Standard Pagination Bar -->
            <?= app_render_pagination($poPagination, 'purchases.php', $poTabQueryParams, 'purchase orders') ?>
        </section>
    </main>
</div>

<!-- ========================================================================= -->
<!-- CREATE PURCHASE ORDER MODAL (+ New Purchase Order)                        -->
<!-- ========================================================================= -->
<div class="modal" id="createPoModal" aria-hidden="true">
    <div class="modal-dialog modal-wide">
        <form method="POST" action="purchases.php" id="createPoForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="create_po">

            <div class="modal-header">
                <div>
                    <h2>+ Create Purchase Order</h2>
                    <p>Issue an operational purchase request for resort supplies and inventory.</p>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <!-- Top Order Details Grid -->
                <div class="form-grid-2" style="margin-bottom: 14px;">
                    <div class="filter-field">
                        <label for="poNumberField">PO Number (Auto-generated)</label>
                        <input type="text" id="poNumberField" value="<?= pi_h(pi_generate_po_number($pdo)) ?>" readonly aria-readonly="true" aria-describedby="poNumberHelp" style="background: #f8fafc; font-weight: 600;">
                        <small class="form-help" id="poNumberHelp">Automatically generated. The saved PO number is assigned uniquely when you submit.</small>
                    </div>

                    <div class="filter-field">
                        <label for="poOrderDate">Date *</label>
                        <input type="date" id="poOrderDate" name="order_date" value="<?= date('Y-m-d') ?>" required>
                    </div>

                </div>

                <div class="filter-field" style="margin-bottom: 14px;">
                    <label for="poSupplierName">Store / Supplier Name</label>
                    <input type="text" id="poSupplierName" name="supplier_name" placeholder="Enter store or supplier name">
                </div>
                <!-- Line Items Table -->
                <div style="margin-bottom: 8px;">
                    <h3 style="font-size: 15px; margin: 0; color: var(--primary);">Order Line Items</h3>
                </div>

                <div class="table-wrap" style="max-height: 280px; overflow-y: auto;">
                    <table class="data-table" id="poItemsTable">
                        <thead>
                            <tr>
                                <th style="width: 55%;">Product Name *</th>
                                <th style="width: 20%;">Unit</th>
                                <th style="width: 20%;" class="numeric">Qty Ordered (Optional)</th>
                                <th style="width: 5%;"></th>
                            </tr>
                        </thead>
                        <tbody id="poItemsBody">
                            <!-- Rows added dynamically via JS -->
                        </tbody>
                    </table>
                </div>

                <div style="margin-top: 10px;">
                    <button type="button" class="btn btn-secondary btn-sm" id="addPoItemRowBtn">
                        + Add Line Item
                    </button>
                </div>

                <div class="filter-field" style="margin-top: 12px;">
                    <label for="poNotes">Notes</label>
                    <textarea id="poNotes" name="notes" rows="2" style="resize: none; overflow-y: hidden;"></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="submit" class="btn btn-primary" id="btnSubmitPo">
                    Create PO
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- MINI MODAL: CREATE INVENTORY ITEM DIRECTLY FROM PO (Section 6)            -->
<!-- ========================================================================= -->
<div class="modal" id="quickAddInventoryModal" aria-hidden="true">
    <div class="modal-dialog">
        <form id="quickAddItemForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <div class="modal-header">
                <div>
                    <h2>+ Add New Item to Inventory</h2>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <div class="filter-field" style="margin-bottom: 12px;">
                    <label for="quickProdName">Product Name &amp; Specification *</label>
                    <input type="text" id="quickProdName" required placeholder="e.g. Sprite Bottle 1.5 L, Tiger Prawns Grade A">
                    <small class="muted-text">Specify packaging size or variant if creating different sizes.</small>
                    <div id="quickDuplicateWarning" class="duplicate-warning-box" style="display: none; margin-top: 8px;"></div>
                </div>

                <div class="form-grid-2" style="margin-bottom: 12px;">
                    <div class="filter-field">
                        <label for="quickProdCategory">Category *</label>
                        <select id="quickProdCategory" required>
                            <option value="Food & Kitchen Ingredients">Food &amp; Kitchen Ingredients</option>
                            <option value="Beverage & Bar">Beverage &amp; Bar</option>
                            <option value="Room Supplies & Linens">Room Supplies &amp; Linens</option>
                            <option value="Guest Amenities">Guest Amenities</option>
                            <option value="Maintenance & Cleaning">Maintenance &amp; Cleaning</option>
                            <option value="Pool & Grounds">Pool &amp; Grounds</option>
                            <option value="other">Other</option>
                        </select>
                        <div id="quickCustomCategoryWrap" style="display: none; margin-top: 6px;">
                            <label for="quickCustomCategory">Custom Category *</label>
                            <input type="text" id="quickCustomCategory" maxlength="100">
                        </div>
                    </div>

                    <div class="filter-field">
                        <label for="quickProdUnit">Unit of Measure *</label>
                        <select id="quickProdUnit" class="unit-selector" required>
                            <?php foreach (pi_standard_units() as $uKey => $uLabel): ?>
                                <option value="<?= pi_h($uKey) ?>"><?= pi_h($uLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="custom-unit-wrap" id="quickCustomUnitWrap" style="display: none; margin-top: 6px;">
                            <label for="quickCustomUnit">Custom Unit *</label>
                            <input type="text" id="quickCustomUnit" placeholder="e.g. tray, bundle">
                        </div>
                    </div>
                </div>

                <div class="filter-field" style="margin-bottom: 12px;">
                    <label for="quickProdMinStock">Minimum Stock Level</label>
                    <input type="number" step="0.001" min="0" id="quickProdMinStock" value="0" placeholder="0">
                </div>

            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="button" class="btn btn-primary" id="btnSaveQuickItem">Save &amp; Select Item</button>
            </div>
        </form>
    </div>
</div>

<div class="modal" id="unsavedCloseConfirmModal" aria-hidden="true" style="z-index: 2100;">
    <div class="modal-dialog" style="max-width: 440px;">
        <div class="modal-header">
            <h2>Discard unsaved changes?</h2>
        </div>
        <div class="modal-body">
            <p>Are you sure you want to close? Any unsaved changes will be lost.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" id="stayOnModalBtn">Stay / Cancel</button>
            <button type="button" class="btn btn-danger" id="discardModalChangesBtn">Discard Changes</button>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- SECTION 9: RECEIPT-GROUP GOODS RECEIVING MODAL                            -->
<!-- ========================================================================= -->
<div class="modal" id="receiveItemsModal" aria-hidden="true">
    <div class="modal-dialog modal-wide">
        <form method="POST" action="purchases.php" id="receiveItemsForm" enctype="multipart/form-data">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="receive_items">
            <input type="hidden" name="po_id" id="rcvPoId" value="">
            <input type="hidden" name="receipt_key" id="rcvReceiptKey" value="">

            <div class="modal-header">
                <div>
                    <h2>Receive Items</h2>
                    <p>Group received items by the supplier and invoice they came from.</p>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <div class="notice notice-info rcv-header-banner">
                    <div class="rcv-header-grid">
                        <div class="rcv-header-item">
                            <span class="rcv-header-label">Purchase Order:</span>
                            <strong id="rcvPoNumberDisplay">-</strong>
                        </div>
                        <div class="rcv-header-item">
                            <span class="rcv-header-label">Receiving Transaction Date:</span>
                            <span id="rcvDateDisplay"><?= date('M j, Y g:i A') ?></span>
                        </div>
                        <div class="rcv-header-item rcv-header-receiver">
                            <span class="rcv-header-label">Receiver:</span>
                            <span><strong><?= pi_h($currentUser['name']) ?></strong></span>
                        </div>
                    </div>
                </div>

                <div id="rcvNoticeBanner" style="display: none;"></div>
                <div class="rcv-groups-heading">
                    <div>
                        <h3>Receipt Groups</h3>
                        <p>Each group represents one supplier receipt or invoice. Unselected items remain available for the next group or receiving transaction.</p>
                    </div>
                    <button type="button" class="btn btn-secondary" id="addReceiptGroupBtn">+ Add Another Supplier / Receipt</button>
                </div>
                <div id="receiptGroupsContainer" class="rcv-groups-container"></div>
                <div class="rcv-overall-total">Total <strong id="rcvOverallTotal">₱0.00</strong></div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary" id="confirmReceiptBtn" disabled>Confirm</button>
            </div>
        </form>
    </div>
</div>



<!-- ========================================================================= -->
<!-- CANCEL PO MODAL                                                           -->
<!-- ========================================================================= -->
<div class="modal" id="cancelPoModal" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="purchases.php" id="cancelPoForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="cancel_po">
            <input type="hidden" name="po_id" id="cancelPoId" value="">

            <div class="modal-header">
                <div>
                    <h2>Cancel Purchase Order</h2>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <p>Are you sure you want to cancel Purchase Order <strong id="cancelPoNumberDisplay">-</strong>?</p>
                <div class="filter-field">
                    <label for="cancelReasonInput">Reason for Cancellation</label>
                    <input type="text" id="cancelReasonInput" name="cancel_reason" placeholder="e.g. Supplier out of stock, duplicate order, event cancelled">
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Back</button>
                <button type="submit" class="btn btn-danger">Confirm Cancellation</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- SHORT-CLOSE PO MODAL                                                      -->
<!-- ========================================================================= -->
<div class="modal" id="closePoModal" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="purchases.php" id="closePoForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="close_po">
            <input type="hidden" name="po_id" id="closePoId" value="">

            <div class="modal-header">
                <div>
                    <h2>Short-Close Purchase Order</h2>
                    <p>Cancel outstanding unfulfilled quantities and close order.</p>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <p>Are you sure you want to close Purchase Order <strong id="closePoNumberDisplay">-</strong>?</p>
                <div class="notice notice-warning" style="margin: 12px 0;">
                    Remaining undelivered quantities will be cancelled. Previously accepted goods remain in inventory and accounts payable.
                </div>
                <div class="filter-field">
                    <label for="closeReasonInput">Reason for Short-Closing *</label>
                    <textarea id="closeReasonInput" name="close_reason" required rows="3" placeholder="e.g. Supplier out of stock / discontinued item; balance cancelled by mutual agreement." style="width: 100%; border: 1px solid var(--border); border-radius: 7px; padding: 8px; font: inherit;"></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Back</button>
                <button type="submit" class="btn btn-danger">Confirm Short-Close PO</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- PO DETAILS MODAL                                                          -->
<!-- ========================================================================= -->
<div class="modal" id="poDetailsModal" aria-hidden="true">
    <div class="modal-dialog modal-paper">
        <div class="modal-header">
            <div>
                <h2>Purchase Order Details</h2>
            </div>
            <div class="po-details-header-actions">
                <span class="status-pill status-draft" id="poDetailsHeaderStatus" hidden></span>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>
        </div>

        <div class="modal-body" id="poDetailsBody">
            <div class="empty-state">Loading purchase order details...</div>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-danger" id="poDetailsCancelBtn" hidden>Cancel Purchase Order</button>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- SUPPLIER PAYMENT MODAL                                                    -->
<!-- ========================================================================= -->
<div class="modal" id="supplierPaymentModal" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="purchases.php" id="supplierPaymentForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="record_supplier_payment">
            <input type="hidden" name="receipt_id" id="supplierPaymentReceiptId" value="">
            <input type="hidden" name="payment_key" id="supplierPaymentKey" value="">

            <div class="modal-header">
                <div>
                    <h2>Record Supplier Payment</h2>
                    <p>Purchase Order receipt: <strong data-payment-receipt-reference>—</strong></p>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <div class="notice notice-info" style="margin-bottom: 14px;">
                    Remaining Accounts Payable: <strong id="supplierPaymentBalance">₱0.00</strong>
                </div>
                <div class="filter-field">
                    <label for="supplierPaymentMethod">Payment Method *</label>
                    <select name="payment_method" id="supplierPaymentMethod" required>
                        <option value="Cash" selected>Cash</option>
                        <option value="Card">Card</option>
                        <option value="Online">Online</option>
                    </select>
                </div>
                <div id="supplierPaymentDetails" hidden>
                    <div class="filter-field">
                        <label for="supplierPaymentAmount">Amount Paid (₱) *</label>
                        <input type="text" name="amount" id="supplierPaymentAmount" inputmode="decimal" pattern="\d{1,12}(?:\.\d{1,2})?" maxlength="15" placeholder="Enter amount paid" autocomplete="off" required>
                    </div>
                    <div class="filter-field" id="supplierPaymentReferenceField" hidden>
                        <label for="supplierPaymentExternalReference">Payment Reference *</label>
                        <input type="text" name="external_reference" id="supplierPaymentExternalReference" maxlength="100">
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Record Payment</button>
            </div>
        </form>
    </div>
</div>

<!-- Template for Dynamic PO Item Line Row in JavaScript -->
<template id="poRowTemplate">
    <tr class="po-item-row" data-row-index="__INDEX__">
        <td>
            <div class="po-item-picker">
                <div class="po-item-search-controls">
                    <input type="text" class="po-item-search" placeholder="Type product name" autocomplete="off" aria-label="Search catalog items">
                    <button type="button" class="po-item-clear-btn" aria-label="Clear selected product" hidden>&times;</button>
                </div>
                <div class="po-item-search-results" hidden></div>
            <select name="items[__INDEX__][item_id]" class="item-select" hidden>
                <option value="">— Select Catalog Item —</option>
                <?php foreach ($inventoryItems as $it): ?>
                    <option value="<?= (int) $it['id'] ?>" data-unit="<?= pi_h($it['unit']) ?>" data-sku="<?= pi_h($it['item_code']) ?>" data-cost="<?= pi_h($it['last_purchased_cost'] ?? '') ?>"><?= pi_h($it['name']) ?></option>
                <?php endforeach; ?>
            </select>
            </div>
        </td>
        <td>
            <input type="text" class="item-unit" readonly disabled style="background: #f8fafc; text-align: center;" value="-">
        </td>
        <td class="numeric">
            <input type="number" step="0.001" min="0" name="items[__INDEX__][quantity]" class="item-qty" placeholder="Optional" style="text-align: right;">
        </td>
        <td style="text-align: center;">
            <button type="button" class="btn-remove-row" title="Remove Item Line" style="background: none; border: none; color: #dc2626; cursor: pointer; font-size: 16px;">&times;</button>
        </td>
    </tr>
</template>



<script src="js/plain_report_print.js?v=20261227_standard01"></script>
<script src="js/purchases.js?v=<?= filemtime(__DIR__ . '/js/purchases.js') ?>" defer></script>
</body>
</html>
