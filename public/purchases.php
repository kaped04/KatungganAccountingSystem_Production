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
$isAdmin = strcasecmp((string)$authUser['role'], 'Admin') === 0;
$isStaff = strcasecmp((string)$authUser['role'], 'Staff') === 0;
$canViewPurchaseFinancials = !$isStaff && auth_user_can($pdo, 'Financial Reports', 'view');
// Purchase order requests require explicit add permission; receipt and payable actions are Administrator-only.
$canCreatePo = auth_user_can($pdo, 'Purchase & Payables', 'add');
$canReceiveDelivery = $isAdmin && auth_user_can($pdo, 'Purchase & Payables', 'receive_delivery');
$canApproveExcess = $isAdmin && auth_user_can($pdo, 'Purchase & Payables', 'approve_excess_delivery');
$canClosePo = $isAdmin && auth_user_can($pdo, 'Purchase & Payables', 'delete');
$canCancelPo = $isAdmin && auth_user_can($pdo, 'Purchase & Payables', 'delete');
$canCreateInvoice = $isAdmin && auth_user_can($pdo, 'Purchase & Payables', 'add');
$canRecordPayment = $isAdmin && auth_user_can($pdo, 'Purchase & Payables', 'record_payment');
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
            if (!is_finite($reorderLevel) || $reorderLevel < 0) {
                echo json_encode(['error' => 'Minimum Stock Level must be a valid non-negative number.']);
                exit;
            }

            // Duplicate checks (Section 3.1)
            $dup = pi_check_item_duplicate($pdo, $name);
            if ($dup['exact']) {
                echo json_encode(['error' => "An item named '{$name}' already exists in inventory (Code: {$dup['exact']['item_code']}, Unit: {$dup['exact']['unit']}). For different sizes or grades, please specify the variant (e.g. '{$name} 1.5 L')."]);
                exit;
            }

            // Generate SKU safely
            $nextNum = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM inventory_items")->fetchColumn();
            $sku = sprintf("INV-%04d", $nextNum);

            $ins = $pdo->prepare("
                INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, remarks, created_at)
                VALUES (?, ?, ?, ?, ?, 1, ?, NOW())
            ");
            $ins->execute([$sku, $name, $category, $unit, $reorderLevel, $remarks !== '' ? $remarks : null]);
            $newId = (int) $pdo->lastInsertId();

            pi_audit($pdo, 'Quick Add Item via PO', 'inventory_items', $newId, ['name' => $name, 'sku' => $sku]);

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
                : 'poi.id, poi.purchase_order_id, poi.inventory_item_id, poi.quantity_ordered, poi.quantity_received, poi.quantity_cancelled, poi.created_at, poi.updated_at';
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
            $receiptCostSelect = $canViewPurchaseFinancials ? 'SUM(sri.total_cost)' : 'NULL';

            $sriTotStmt = $pdo->prepare("
                SELECT 
                    COALESCE(SUM(sri.quantity_delivered), 0) AS total_delivered,
                    COALESCE(SUM(sri.quantity_accepted), 0) AS total_accepted,
                    COALESCE(SUM(sri.quantity_received), 0) AS total_received,
                    {$receiptCostSelect} AS total_received_cost,
                    GROUP_CONCAT(
                        DISTINCT NULLIF(COALESCE(NULLIF(sri.supplier_name, ''), NULLIF(sr.supplier_name, '')), '')
                        ORDER BY COALESCE(NULLIF(sri.supplier_name, ''), NULLIF(sr.supplier_name, ''))
                        SEPARATOR ', '
                    ) AS received_suppliers,
                    GROUP_CONCAT(DISTINCT NULLIF(sr.invoice_number, '') ORDER BY sr.invoice_number SEPARATOR ', ') AS received_invoice_numbers,
                    GROUP_CONCAT(DISTINCT NULLIF(sr.receipt_reference, '') ORDER BY sr.receipt_reference SEPARATOR ', ') AS received_receipt_references,
                    COALESCE(SUM(sri.quantity_rejected), 0) AS total_rejected,
                    COALESCE(SUM(sri.quantity_excess), 0) AS total_excess,
                    COALESCE(SUM(sri.quantity_pending_approval), 0) AS total_pending_excess
                FROM stock_receipt_items sri
                JOIN stock_receipts sr ON sr.id = sri.receipt_id
                WHERE sri.purchase_order_item_id = ?
            ");

            foreach ($items as &$it) {
                $ordered = $it['quantity_ordered'] !== null ? (float) $it['quantity_ordered'] : null;
                $received = (float) $it['quantity_received'];
                $cancelled = (float) ($it['quantity_cancelled'] ?? 0);

                // Fetch item receiving totals across receipts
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
                $it['total_received_cost'] = $sriTot['total_received_cost'] !== null
                    ? (float)$sriTot['total_received_cost']
                    : null;
                $it['received_suppliers'] = (string)($sriTot['received_suppliers'] ?? '');
                $it['received_invoice_numbers'] = (string)($sriTot['received_invoice_numbers'] ?? '');
                $it['received_receipt_references'] = (string)($sriTot['received_receipt_references'] ?? '');
                $it['received_cost_display'] = !$canViewPurchaseFinancials
                    ? 'Restricted'
                    : ($it['total_received_cost'] !== null ? pi_money($it['total_received_cost']) : '—');
                $it['total_rejected'] = (float)($sriTot['total_rejected'] ?? 0);
                $it['total_excess'] = (float)($sriTot['total_excess'] ?? 0);
                $it['total_pending_excess'] = (float)($sriTot['total_pending_excess'] ?? 0);
                $it['remaining_qty'] = null;

                $isFullyReceived = $dbReceivedQty > 0.0001
                    || ($ordered === null
                        ? $cancelled > 0.0001
                        : $cancelled >= $ordered - 0.0001);
                $it['remaining_qty'] = $isFullyReceived || $ordered === null
                    ? null
                    : max(0.0, $ordered - $cancelled - $dbReceivedQty);
                $it['is_fully_received'] = $isFullyReceived;
                if ($isFullyReceived) {
                    $it['item_status'] = 'Received';
                    $it['is_received'] = true;
                } else {
                    $it['item_status'] = 'Pending';
                    $it['is_received'] = false;
                }

                if (!$canViewPurchaseFinancials) {
                    $it['cost_display'] = 'Restricted';
                    $it['line_total_display'] = 'Restricted';
                } elseif ($it['unit_cost'] === null) {
                    $hasUnpriced = true;
                    $it['cost_display'] = 'Not yet priced';
                    $it['line_total_display'] = '—';
                } else {
                    $costVal = (float)$it['unit_cost'];
                    if ($ordered !== null) {
                        $lineTotal = round($ordered * $costVal, 2);
                        $pricedSubtotal += $lineTotal;
                        $it['line_total_display'] = pi_money($lineTotal);
                    } else {
                        $hasUnpriced = true;
                        $it['line_total_display'] = '—';
                    }
                    $acceptedGoodsValue += round($it['total_accepted'] * $costVal, 2);
                    $it['cost_display'] = pi_money($costVal);
                }
            }
            unset($it);

            // Receipts with detailed line breakdown
            $rcvStmt = $pdo->prepare(" 
                SELECT r.*
                FROM stock_receipts r
                WHERE r.purchase_order_id = ?
                ORDER BY r.receipt_date DESC, r.id DESC
            ");
            $rcvStmt->execute([$id]);
            $receipts = $rcvStmt->fetchAll(PDO::FETCH_ASSOC);

            $sriStmt = $pdo->prepare("
                SELECT sri.*, ii.name AS item_name, ii.unit
                FROM stock_receipt_items sri
                JOIN inventory_items ii ON ii.id = sri.inventory_item_id
                WHERE sri.receipt_id = ?
                ORDER BY sri.id ASC
            ");

            $totalReceivedCost = 0.0;
            $hasValidReceivedCost = false;
            $validReceiptsCount = 0;

            foreach ($receipts as &$r) {
                $sriStmt->execute([(int)$r['id']]);
                $r['items'] = $sriStmt->fetchAll(PDO::FETCH_ASSOC);

                $summaryParts = [];
                $receiptItemsCost = 0.0;
                $hasReceiptItemCost = false;

                foreach ($r['items'] as $ri) {
                    $unitStr = $ri['unit'] ?: 'unit';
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
                    $costPart = ($canViewPurchaseFinancials && $lineCost !== null)
                        ? ' (Total: ' . pi_money($lineCost) . ')'
                        : '';
                    $summaryParts[] = pi_h($ri['item_name']) . ': ' . pi_qty($ri['quantity_delivered']) . ' ' . $unitStr . ' (Accepted: ' . pi_qty($ri['quantity_accepted']) . ($ri['quantity_rejected'] > 0 ? ', Rejected: ' . pi_qty($ri['quantity_rejected']) : '') . ($ri['quantity_pending_approval'] > 0 ? ', Pending: ' . pi_qty($ri['quantity_pending_approval']) : '') . ')' . $costPart;
                }
                $r['items_received_summary'] = implode('<br>', $summaryParts);

                // Aggregate valid receipts cost across all non-rejected, non-cancelled deliveries
                $rAppStatus = $r['approval_status'] ?? 'Received';
                if (!in_array($rAppStatus, ['Rejected', 'Cancelled'], true)) {
                    $validReceiptsCount++;
                    $rcvCost = (float)($r['total_receipt_cost'] ?? 0);
                    if ($r['total_receipt_cost'] === null && $hasReceiptItemCost) {
                        $rcvCost = $receiptItemsCost;
                        $r['total_receipt_cost'] = $rcvCost;
                    }
                    if ($r['total_receipt_cost'] !== null || $hasReceiptItemCost) {
                        $totalReceivedCost += $rcvCost;
                        $hasValidReceivedCost = true;
                    }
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

            // Linked Supplier Invoices (Multi-invoice support + line items)
            $invoices = [];
            $invoice = null;
            $payments = [];
            if ($canViewPurchaseFinancials) {
                // Find invoices directly referencing this PO or linked via invoice line items
                $invStmt = $pdo->prepare(" 
                    SELECT DISTINCT inv.*, COALESCE(pay_agg.total_paid, 0) AS total_paid
                    FROM supplier_invoices inv
                    LEFT JOIN supplier_invoice_items sii ON sii.invoice_id = inv.id
                    LEFT JOIN (SELECT invoice_id, SUM(amount) AS total_paid FROM supplier_payments GROUP BY invoice_id) pay_agg ON pay_agg.invoice_id = inv.id
                    WHERE inv.purchase_order_id = ? OR sii.purchase_order_id = ?
                    ORDER BY inv.invoice_date DESC, inv.id DESC
                ");
                $invStmt->execute([$id, $id]);
                $invoices = $invStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($invoices as &$invItem) {
                    $invItem['outstanding_balance'] = max(0.0, (float)$invItem['amount'] - (float)$invItem['total_paid']);
                    $pStmt = $pdo->prepare("SELECT * FROM supplier_payments WHERE invoice_id = ? ORDER BY payment_date DESC, id DESC");
                    $pStmt->execute([$invItem['id']]);
                    $invItem['payments'] = $pStmt->fetchAll(PDO::FETCH_ASSOC);
                }
                unset($invItem);

                if (!empty($invoices)) {
                    $invoice = $invoices[0];
                    $payments = $invoice['payments'] ?? [];
                }
            }

            echo json_encode([
                'po' => $po,
                'items' => $items,
                'receipts' => $receipts,
                'invoices' => $invoices,
                'invoice' => $invoice,
                'payments' => $payments,
                'can_view_financials' => $canViewPurchaseFinancials,
                'can_receive_delivery' => $canReceiveDelivery,
                'can_approve_excess' => $canApproveExcess,
                'can_close_po' => $canClosePo,
                'can_cancel_po' => $canCancelPo,
                'can_record_payment' => $canRecordPayment,
                'current_user_name' => $currentUser['name'] . ' [' . $currentUser['role'] . ']',
                'csrf_token' => pi_csrf_token()
            ]);
            exit;
        }

        // Unbilled / Partially Billed Receipts API (Section 6 & 10)
        if ($api === 'get_unbilled_receipts') {
            if (!$canViewPurchaseFinancials) {
                http_response_code(403);
                echo json_encode(['error' => 'You do not have permission to view purchase financial data.']);
                exit;
            }

            $supplier = trim($_GET['supplier'] ?? '');
            $poId = filter_input(INPUT_GET, 'po_id', FILTER_VALIDATE_INT);

            $q = "
                SELECT 
                    sri.id AS receipt_item_id,
                    sri.receipt_id,
                    sri.purchase_order_item_id,
                    sri.inventory_item_id,
                    ii.name AS item_name,
                    ii.unit,
                    sri.quantity_accepted,
                    sri.invoiced_quantity,
                    (sri.quantity_accepted - sri.invoiced_quantity) AS unbilled_quantity,
                    sri.unit_cost,
                    sri.total_cost,
                    sri.cost_status,
                    sri.grni_status,
                    sr.receipt_reference,
                    sr.receipt_date,
                    sr.is_direct_purchase,
                    sr.payment_status,
                    sr.payment_method,
                    COALESCE(sri.supplier_name, sr.supplier_name, po.supplier_name, 'Store / Supplier') AS supplier_name,
                    po.id AS purchase_order_id,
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
            $p = [];
            if ($poId && $poId > 0) {
                $q .= " AND sr.purchase_order_id = :poid";
                $p[':poid'] = $poId;
            }
            if ($supplier !== '') {
                $q .= " AND (sri.supplier_name LIKE :sup OR sr.supplier_name LIKE :sup OR po.supplier_name LIKE :sup)";
                $p[':sup'] = "%{$supplier}%";
            }
            $q .= " ORDER BY sr.receipt_date DESC, sri.id DESC";

            $stmt = $pdo->prepare($q);
            $stmt->execute($p);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as &$r) {
                $unitCost = (float)($r['unit_cost'] ?? 0);
                $unbilledQty = (float)$r['unbilled_quantity'];
                $r['estimated_unbilled_cost'] = round($unitCost * $unbilledQty, 2);
                $r['unit_cost_formatted'] = $unitCost > 0 ? pi_money($unitCost) : '—';
                $r['unbilled_cost_formatted'] = $unitCost > 0 ? pi_money($r['estimated_unbilled_cost']) : '—';
            }
            unset($r);

            echo json_encode(['receipt_items' => $rows]);
            exit;
        }

        // Report Data Generation
        if ($api === 'get_purchase_report') {
            if (!$canViewPurchaseFinancials) {
                http_response_code(403);
                echo json_encode(['error' => 'You do not have permission to view purchase financial reports.']);
                exit;
            }
            $repType = trim($_GET['report_type'] ?? 'orders');
            $dateFrom = trim($_GET['date_from'] ?? '');
            $dateTo = trim($_GET['date_to'] ?? '');
            $status = trim($_GET['status'] ?? '');

            if ($repType === 'orders') {
                $q = "
                    SELECT 
                        po.po_number,
                        po.order_date,
                        COALESCE(NULLIF(po.supplier_name, ''), '—') AS display_supplier,
                        po.status,
                        COUNT(poi.id) AS item_count,
                        SUM(CASE WHEN poi.unit_cost IS NOT NULL THEN (poi.quantity_ordered * poi.unit_cost) ELSE 0 END) AS priced_subtotal,
                        SUM(CASE WHEN poi.unit_cost IS NULL THEN 1 ELSE 0 END) AS unpriced_count
                    FROM purchase_orders po
                    LEFT JOIN purchase_order_items poi ON poi.purchase_order_id = po.id
                    WHERE 1=1
                ";
                $p = [];
                if ($dateFrom !== '') { $q .= " AND po.order_date >= :df"; $p[':df'] = $dateFrom; }
                if ($dateTo !== '') { $q .= " AND po.order_date <= :dt"; $p[':dt'] = $dateTo; }
                if ($status !== '' && $status !== 'All') { $q .= " AND po.status = :st"; $p[':st'] = $status; }
                $q .= " GROUP BY po.id ORDER BY po.order_date DESC, po.id DESC";

                $stmt = $pdo->prepare($q);
                $stmt->execute($p);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($rows as &$r) {
                    $unpriced = (int)$r['unpriced_count'] > 0;
                    $r['total_formatted'] = $unpriced 
                        ? ($r['priced_subtotal'] > 0 ? pi_money($r['priced_subtotal']) . ' (Incomplete)' : 'Not yet priced') 
                        : pi_money($r['priced_subtotal']);
                }
                echo json_encode(['rows' => $rows]);
                exit;
            }

            if ($repType === 'payables') {
                $q = "
                    SELECT 
                        inv.invoice_number,
                        inv.invoice_date,
                        inv.due_date,
                        COALESCE(NULLIF(inv.supplier_name, ''), NULLIF(po.supplier_name, ''), '—') AS display_supplier,
                        po.po_number,
                        inv.amount,
                        COALESCE(SUM(pay.amount), 0) AS total_paid,
                        (inv.amount - COALESCE(SUM(pay.amount), 0)) AS outstanding_balance,
                        inv.status
                    FROM supplier_invoices inv
                    LEFT JOIN purchase_orders po ON po.id = inv.purchase_order_id
                    LEFT JOIN supplier_payments pay ON pay.invoice_id = inv.id
                    WHERE 1=1
                ";
                $p = [];
                if ($dateFrom !== '') { $q .= " AND inv.invoice_date >= :df"; $p[':df'] = $dateFrom; }
                if ($dateTo !== '') { $q .= " AND inv.invoice_date <= :dt"; $p[':dt'] = $dateTo; }
                if ($status !== '' && $status !== 'All') { $q .= " AND inv.status = :st"; $p[':st'] = $status; }
                $q .= " GROUP BY inv.id ORDER BY inv.invoice_date DESC, inv.id DESC";

                $stmt = $pdo->prepare($q);
                $stmt->execute($p);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($rows as &$r) {
                    $r['amount_formatted'] = pi_money($r['amount']);
                    $r['paid_formatted'] = pi_money($r['total_paid']);
                    $r['balance_formatted'] = pi_money($r['outstanding_balance']);
                }
                echo json_encode(['rows' => $rows]);
                exit;
            }
        }
    } catch (Exception $e) {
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
        'cancel_po' => ['Purchase & Payables', 'delete'],
        'create_invoice' => ['Purchase & Payables', 'add'],
        'record_payment' => ['Purchase & Payables', 'record_payment'],
        'resolve_grni' => ['Purchase & Payables', 'add'],
    ][$action] ?? null;
    $administratorOnlyActions = [
        'receive_items',
        'approve_excess',
        'reject_excess',
        'close_po',
        'cancel_po',
        'create_invoice',
        'record_payment',
        'resolve_grni',
    ];
    if (in_array($action, $administratorOnlyActions, true) && !$isAdmin) {
        http_response_code(403);
        exit('Only an Administrator may receive goods, change purchase commitments, or manage supplier payables.');
    } elseif ($action === 'create_po') {
        auth_require_permission($pdo, 'Purchase & Payables', 'add');
    } elseif ($isStaff && in_array($action, ['create_invoice', 'record_payment', 'approve_excess', 'reject_excess', 'close_po', 'resolve_grni'], true)) {
        http_response_code(403);
        exit('You do not have permission to manage supplier payables, resolve GRNI, approve excess quantities, or close purchase orders.');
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
                if (!$isAdmin && $costRaw !== '') {
                    throw new RuntimeException('Only an Administrator may enter or change purchase order costs.');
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
        // 2. GOODS RECEIVING (Flexible Quantities, Per-Item Suppliers, Partial Receiving, Option C GRNI)
        // ==========================================
        if ($action === 'receive_items') {
            $poId = filter_var($_POST['po_id'] ?? null, FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'po_id', FILTER_VALIDATE_INT);
            $receiptDate = trim($_POST['receipt_date'] ?? date('Y-m-d H:i:s'));
            $receiptNotes = trim($_POST['remarks'] ?? '');
            $receiptKey = trim($_POST['receipt_key'] ?? '');
            if ($receiptKey === '') $receiptKey = hash('sha256', $poId . '_' . microtime(true) . random_bytes(8));
            $acceptedInputs = $_POST['accepted_qty'] ?? $_POST['delivered_qty'] ?? $_POST['receive_qty'] ?? [];
            $confirmedCosts = $_POST['confirmed_cost'] ?? $_POST['total_cost'] ?? [];
            $costStatusInputs = $_POST['cost_status'] ?? [];
            $itemSuppliers = $_POST['item_suppliers'] ?? [];
            $itemInvoiceNumbers = $_POST['item_invoice_numbers'] ?? [];
            $itemRemarks = $_POST['item_remarks'] ?? [];

            // Payment determination (Paid upon receiving by default)
            $paymentStatusInput = trim($_POST['payment_status'] ?? 'Paid');
            $paymentStatus = in_array($paymentStatusInput, ['Paid', 'Unpaid'], true) ? $paymentStatusInput : 'Paid';
            $paymentMethod = null;
            $paymentReference = null;
            $paymentReceiptAttachment = null;
            $amountPaid = 0.0;

            if ($paymentStatus === 'Paid') {
                $paymentMethodInput = trim($_POST['payment_method'] ?? 'Cash');
                $allowedMethods = ['Cash', 'Bank Transfer', 'Online', 'Card', 'Check', 'Other'];
                $paymentMethod = in_array($paymentMethodInput, $allowedMethods, true) ? $paymentMethodInput : 'Cash';
                $paymentReference = trim($_POST['payment_reference'] ?? '');
                if ($paymentReference === '') {
                    $paymentReference = pi_generate_payment_reference($pdo);
                }
                $paymentReceiptAttachment = pi_handle_invoice_upload('payment_receipt_file');
            }

            // Optional invoice at receiving
            $invoiceNumber = trim($_POST['invoice_number'] ?? '');
            $invoiceDate = trim($_POST['invoice_date'] ?? date('Y-m-d'));
            $invoiceAttachment = pi_handle_invoice_upload('invoice_file');

            if (!$poId || $poId < 1) {
                throw new RuntimeException('A valid Purchase Order is strictly required to receive goods.');
            }

            $pdo->beginTransaction();

            // Idempotency check: prevent duplicate submissions
            if ($receiptKey !== '') {
                $chkKey = $pdo->prepare("SELECT id FROM stock_receipts WHERE receipt_key = ?");
                $chkKey->execute([$receiptKey]);
                if ($chkKey->fetchColumn()) {
                    $pdo->rollBack();
                    pi_set_flash('info', 'This goods receipt was already recorded.');
                    header('Location: purchases.php');
                    exit;
                }
            }

            // Pessimistic row locking on Purchase Order
            $poStmt = $pdo->prepare("SELECT * FROM purchase_orders WHERE id = ? FOR UPDATE");
            $poStmt->execute([$poId]);
            $po = $poStmt->fetch();

            if (!$po) {
                throw new RuntimeException('Purchase Order not found. Goods cannot be received without a valid Purchase Order.');
            }
            if (in_array($po['status'], ['Cancelled', 'Closed', 'Rejected', 'Received', 'Fully Received', 'Completed'], true)) {
                throw new RuntimeException("Cannot receive items for order with status '{$po['status']}'. All items have already been received or the order is finalized.");
            }

            // Pessimistic row locking on Purchase Order Items
            $poiStmt = $pdo->prepare("
                SELECT poi.*, ii.name AS item_name, ii.unit
                FROM purchase_order_items poi
                JOIN inventory_items ii ON ii.id = poi.inventory_item_id
                WHERE poi.purchase_order_id = ?
                FOR UPDATE
            ");
            $poiStmt->execute([$poId]);
            $existingPoi = $poiStmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($existingPoi)) {
                throw new RuntimeException('The selected Purchase Order has no items to receive.');
            }

            $poiMap = [];
            foreach ($existingPoi as $it) {
                $poiMap[(int) $it['id']] = $it;
            }

            $totalQtyAccepted = 0.0;
            $itemsToProcess = [];
            $totalReceiptCost = 0.0;
            $hasAwaitingCost = false;
            $hasValuedCost = false;

            foreach ($acceptedInputs as $poiId => $val) {
                $poiId = (int) $poiId;
                $rawAccepted = trim((string)($val ?? ''));
                if ($rawAccepted === '') continue;

                if (!isset($poiMap[$poiId])) {
                    if (is_numeric($rawAccepted) && (float)$rawAccepted > 0) {
                        throw new RuntimeException("Received item #{$poiId} does not belong to Purchase Order {$po['po_number']}.");
                    }
                    continue;
                }

                if (!is_numeric($rawAccepted) || !is_finite((float)$rawAccepted)) {
                    throw new RuntimeException('Received quantities must be valid numbers.');
                }

                $qty = (float) $rawAccepted;

                if ($qty < 0) {
                    throw new RuntimeException('Received quantities cannot be negative.');
                }

                if ($qty <= 0.00001) {
                    continue;
                }

                $poi = $poiMap[$poiId];

                // BACKEND PROTECTION: Reject receiving submissions for an item already marked Received
                $alreadyReceived = (float)($poi['quantity_received'] ?? 0);
                if ($alreadyReceived <= 0.0001) {
                    $chkSri = $pdo->prepare("SELECT COALESCE(SUM(quantity_received), 0) FROM stock_receipt_items WHERE purchase_order_item_id = ?");
                    $chkSri->execute([$poiId]);
                    $alreadyReceived = (float)$chkSri->fetchColumn();
                }

                // Determine line-level store/supplier
                $lineSupplier = trim($itemSuppliers[$poiId] ?? '');
                if ($lineSupplier === '') {
                    $lineSupplier = trim($_POST['supplier_name'] ?? '');
                }
                if ($lineSupplier === '') {
                    throw new RuntimeException("Please enter the actual supplier for '{$poi['item_name']}' (or use the default actual supplier field).");
                }

                // Cost determination
                $costRaw = isset($confirmedCosts[$poiId]) ? trim((string)$confirmedCosts[$poiId]) : '';
                $itemCostSt = trim($costStatusInputs[$poiId] ?? '');
                $lineTotalCost = null;
                $lineUnitCost = null;

                if ($costRaw !== '' && (!is_numeric($costRaw) || !is_finite((float)$costRaw))) {
                    throw new RuntimeException("Total cost must be a valid number for item '{$poi['item_name']}'.");
                }
                if ($costRaw !== '' && is_numeric($costRaw)) {
                    $lineTotalCost = (float)$costRaw;
                    if ($lineTotalCost < 0) {
                        throw new RuntimeException("Total cost cannot be negative for item '{$poi['item_name']}'.");
                    }
                    $lineUnitCost = $qty > 0 ? round($lineTotalCost / $qty, 4) : 0.0;
                    if ($itemCostSt !== 'Estimated') {
                        $itemCostSt = 'Valued';
                    }
                    $totalReceiptCost += $lineTotalCost;
                    $hasValuedCost = true;
                } else {
                    $itemCostSt = ($itemCostSt === 'Estimated') ? 'Estimated' : 'Awaiting Cost';
                    $hasAwaitingCost = true;
                }

                $lineRemarks = trim($itemRemarks[$poiId] ?? '');

                $itemsToProcess[] = [
                    'poi_id' => $poiId,
                    'inventory_item_id' => (int) $poi['inventory_item_id'],
                    'qty' => $qty,
                    'line_remarks' => $lineRemarks !== '' ? $lineRemarks : null,
                    'total_cost' => $lineTotalCost,
                    'unit_cost' => $lineUnitCost,
                    'cost_status' => $itemCostSt,
                    'supplier_name' => $lineSupplier,
                    'invoice_number' => trim($itemInvoiceNumbers[$poiId] ?? '') ?: $invoiceNumber,
                    'item_name' => $poi['item_name'],
                    'unit' => $poi['unit']
                ];

                $totalQtyAccepted += $qty;
            }

            if (empty($itemsToProcess) || $totalQtyAccepted <= 0) {
                throw new RuntimeException('Please enter an actual received quantity greater than 0 for at least one item belonging to this Purchase Order.');
            }

            if ($paymentStatus === 'Paid') {
            if (!$hasValuedCost) {
                    throw new RuntimeException('Please enter the actual total purchase cost for received items when marking purchase as paid.');
                }
                $amountPaid = $totalReceiptCost;
            } else {
                $amountPaid = 0.0;
                $paymentMethod = null;
                $paymentReference = null;
                $paymentReceiptAttachment = null;
            }

            $receiverIdentity = $currentUser['name'] . ' [' . $currentUser['role'] . ']';
            $insReceipt = $pdo->prepare("
                INSERT INTO stock_receipts (
                    receipt_reference, purchase_order_id, receipt_date, received_by, remarks,
                    has_excess, approval_status, receipt_key, is_direct_purchase, supplier_name,
                    total_receipt_cost, cost_status, invoice_number, invoice_date, invoice_attachment,
                    grni_status, payment_status, payment_method, payment_reference, payment_receipt_attachment,
                    amount_paid, created_at
                ) VALUES (
                    :ref, :po_id, :rdate, :by, :rem,
                    0, 'Received', :key, 0, :sup_name,
                    :tot_cost, :cstatus, :inv_num, :inv_date, :inv_att,
                    'Unbilled', :p_status, :p_method, :p_ref, :p_rec_att,
                    :amt_paid, NOW()
                )
            ");
            $receiptReferences = [];
            $firstReceipt = true;
            $actorUser = [
                'id' => (int)$currentUser['id'],
                'username' => (string)$currentUser['username'],
                'name' => (string)$currentUser['name'],
                'role' => (string)$currentUser['role'],
                'role_id' => (int)$currentUser['role_id'],
            ];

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
                    :cost_status, :supplier_name, 0.000, 0.00, 'Unbilled', NOW()
                )
            ");

            $updatePoi = $pdo->prepare("
                UPDATE purchase_order_items
                SET quantity_received = quantity_received + :qty,
                    updated_at = NOW()
                WHERE id = :id
            ");

            foreach ($itemsToProcess as $proc) {
                $receiptRef = pi_generate_receipt_reference($pdo);
                $groupReceiptKey = $firstReceipt ? $receiptKey : hash('sha256', $receiptKey . ':' . $proc['poi_id'] . ':' . $receiptRef);
                $firstReceipt = false;
                $itemHasCost = $proc['total_cost'] !== null;
                $itemReceiptCostStatus = $itemHasCost ? 'Valued' : ($proc['cost_status'] === 'Estimated' ? 'Estimated' : 'Awaiting Cost');
                $itemInvoiceNumber = $proc['invoice_number'];
                $itemPaidAmount = $paymentStatus === 'Paid' && $itemHasCost ? (float)$proc['total_cost'] : 0.0;

                $insReceipt->execute([
                    ':ref' => $receiptRef,
                    ':po_id' => $poId,
                    ':rdate' => !empty($receiptDate) ? $receiptDate : date('Y-m-d H:i:s'),
                    ':by' => $receiverIdentity,
                    ':rem' => $receiptNotes !== '' ? $receiptNotes : 'Goods delivery received',
                    ':key' => $groupReceiptKey,
                    ':sup_name' => $proc['supplier_name'],
                    ':tot_cost' => $itemHasCost ? $proc['total_cost'] : null,
                    ':cstatus' => $itemReceiptCostStatus,
                    ':inv_num' => $itemInvoiceNumber !== '' ? $itemInvoiceNumber : null,
                    ':inv_date' => (!empty($invoiceDate) && $itemInvoiceNumber !== '') ? $invoiceDate : null,
                    ':inv_att' => $invoiceAttachment,
                    ':p_status' => $paymentStatus,
                    ':p_method' => $paymentMethod,
                    ':p_ref' => $paymentReference,
                    ':p_rec_att' => $paymentReceiptAttachment,
                    ':amt_paid' => $itemPaidAmount
                ]);
                $receiptId = (int)$pdo->lastInsertId();
                $receiptReferences[] = $receiptRef;

                $insDetail->execute([
                    ':receipt_id' => $receiptId,
                    ':poi_id' => $proc['poi_id'],
                    ':item_id' => $proc['inventory_item_id'],
                    ':qty_rec' => $proc['qty'],
                    ':delivered' => $proc['qty'],
                    ':accepted' => $proc['qty'],
                    ':item_rem' => $proc['line_remarks'],
                    ':cost' => $proc['unit_cost'],
                    ':tot_cost' => $proc['total_cost'],
                    ':cost_status' => $proc['cost_status'],
                    ':supplier_name' => $proc['supplier_name']
                ]);

                // Update purchase order item quantity received (strictly actual received quantity)
                $updatePoi->execute([
                    ':qty' => $proc['qty'],
                    ':id' => $proc['poi_id']
                ]);

                // Increment Inventory Stock strictly by actual received quantity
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
                    $currentUser['name'] . ' [' . $currentUser['role'] . ']',
                    $proc['line_remarks'] ?: ($receiptNotes !== '' ? $receiptNotes : null),
                    null,
                    $proc['unit_cost'],
                    $proc['total_cost']
                );

                // Update moving average cost in inventory_items
                if ($proc['unit_cost'] !== null && $proc['unit_cost'] > 0) {
                    pi_update_item_cost_average($pdo, $proc['inventory_item_id'], $proc['qty'], $proc['total_cost'], $proc['supplier_name']);
                } else {
                    $pdo->prepare("
                        UPDATE inventory_items
                        SET last_purchased_date = CURDATE(),
                            last_purchased_supplier = COALESCE(:sup, last_purchased_supplier),
                            updated_at = NOW()
                        WHERE id = :id
                    ")->execute([
                        ':sup' => $proc['supplier_name'],
                        ':id' => $proc['inventory_item_id']
                    ]);
                }

                if ($itemHasCost && (float)$proc['total_cost'] > 0) {
                    $entryDate = !empty($receiptDate) ? substr($receiptDate, 0, 10) : date('Y-m-d');
                    $jeDraftId = gl_create_source_draft($pdo, 'stock_receipts', $receiptId, $entryDate, "Goods Receipt {$receiptRef} · PO {$po['po_number']}", $actorUser);
                    gl_try_auto_post_source($pdo, $jeDraftId, $actorUser);
                    $pdo->prepare("UPDATE stock_receipts SET journal_entry_id = ? WHERE id = ?")->execute([$jeDraftId, $receiptId]);
                }

                pi_audit($pdo, 'Goods Received', 'stock_receipts', $receiptId, [
                    'po_number' => $po['po_number'],
                    'receipt_reference' => $receiptRef,
                    'supplier_name' => $proc['supplier_name'],
                    'invoice_number' => $itemInvoiceNumber,
                    'items_count' => 1,
                    'total_cost' => $proc['total_cost'],
                    'cost_status' => $itemReceiptCostStatus
                ]);
            }

            // Update PO Status independently: 'Received' if all PO items fulfilled, otherwise 'Partially Received' or 'Pending'
            $newPoStatus = pi_update_po_status($pdo, $poId);

            $pdo->commit();

            if ($newPoStatus === 'Received') {
                $successMsg = "The received items have been recorded in " . count($receiptReferences) . " supplier-specific receipt(s), and all items on Purchase Order {$po['po_number']} are now fulfilled.";
            } else {
                $successMsg = "The received items have been recorded in " . count($receiptReferences) . " supplier-specific receipt(s). Purchase Order {$po['po_number']} remains partially received for remaining items.";
            }

            pi_set_flash('success', $successMsg);
            header('Location: purchases.php');
            exit;
        }



        // ==========================================
        // 2b. APPROVE PENDING EXCESS DELIVERY
        // ==========================================
        if ($action === 'approve_excess') {
            auth_require_permission($pdo, 'Purchase & Payables', 'approve_excess_delivery');
            if ($isStaff) {
                http_response_code(403);
                exit('Access denied. Staff members are not permitted to approve excess deliveries.');
            }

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
            if ($isStaff) {
                http_response_code(403);
                exit('Access denied. Staff members are not permitted to reject excess deliveries.');
            }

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
            if ($isStaff || !$canClosePo) {
                http_response_code(403);
                exit('Access denied. Staff members are not permitted to close purchase orders.');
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

            $closerIdentity = $currentUser['name'] . ' [' . $currentUser['role'] . ']';

            $updPoi = $pdo->prepare("
                UPDATE purchase_order_items
                SET quantity_cancelled = :cancelled,
                    updated_at = NOW()
                WHERE id = :id
            ");

            foreach ($items as $it) {
                if ($it['quantity_ordered'] !== null) {
                    $rem = max(0.0, (float)$it['quantity_ordered'] - (float)$it['quantity_received']);
                } else {
                    $rem = 0.000;
                }
                $updPoi->execute([
                    ':cancelled' => $rem,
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

            // Verify no goods have been received
            $recCount = (float)$pdo->query("SELECT COALESCE(SUM(quantity_received), 0) FROM purchase_order_items WHERE purchase_order_id = {$poId}")->fetchColumn();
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

        // ==========================================
        // 5. CREATE SUPPLIER INVOICE (Option C: Multi-PO, Line Item Matching, Variances & GRNI)
        // ==========================================
        if ($action === 'create_invoice') {
            $poId = filter_var($_POST['purchase_order_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
            $invoiceNumber = trim($_POST['invoice_number'] ?? '');
            $invoiceDate = trim($_POST['invoice_date'] ?? date('Y-m-d'));
            $dueDate = trim($_POST['due_date'] ?? '');
            $amount = (float) ($_POST['amount'] ?? 0);
            $supplierName = trim($_POST['supplier_name'] ?? '');
            $remarks = trim($_POST['remarks'] ?? '');
            $isUnreceived = !empty($_POST['is_unreceived_flagged']) ? 1 : 0;
            $matchedItemInputs = $_POST['matched_items'] ?? []; // array of stock_receipt_item_id => ['billed_qty' => ..., 'billed_cost' => ...]
            $invoiceAttachment = pi_handle_invoice_upload('invoice_file');

            if ($invoiceNumber === '') {
                throw new RuntimeException('Supplier Invoice / Sales Invoice # is required.');
            }

            if ($amount <= 0) {
                throw new RuntimeException('Invoiced amount must be greater than zero.');
            }

            if ($isUnreceived && (!$poId || $poId < 1)) {
                throw new RuntimeException("An advance supplier invoice must be linked to a valid Purchase Order.");
            }

            // Strict Rule: A cancelled or rejected PO must NEVER be invoiced
            if ($poId) {
                $poChkStmt = $pdo->prepare("SELECT status FROM purchase_orders WHERE id = ?");
                $poChkStmt->execute([$poId]);
                $poStatusVal = (string)($poChkStmt->fetchColumn() ?: '');
                if ($poStatusVal === '') {
                    throw new RuntimeException("Invalid purchase order reference.");
                }
                if (in_array($poStatusVal, ['Cancelled', 'Rejected'], true)) {
                    throw new RuntimeException("Cannot record an invoice for a cancelled or rejected purchase order.");
                }
            }

            $pdo->beginTransaction();

            // Duplicate check scoped to supplier
            $chkInv = $pdo->prepare("
                SELECT id FROM supplier_invoices 
                WHERE invoice_number = ? AND (
                    (:sup IS NOT NULL AND supplier_name = :sup) 
                    OR (:sup IS NULL AND (supplier_name IS NULL OR supplier_name = ''))
                )
            ");
            $chkInv->execute([$invoiceNumber, ':sup' => $supplierName !== '' ? $supplierName : null]);
            if ($chkInv->fetch()) {
                throw new RuntimeException("An invoice with reference '{$invoiceNumber}' already exists for supplier '" . ($supplierName ?: 'No Supplier') . "'.");
            }

            // Process matching items across receipts / POs
            $totalGrniCleared = 0.0;
            $processedLines = [];
            $allFullyBilled = true;

            if (!$isUnreceived && !empty($matchedItemInputs) && is_array($matchedItemInputs)) {
                foreach ($matchedItemInputs as $sriId => $mInput) {
                    $sriId = (int)$sriId;
                    if ($sriId <= 0) continue;

                    $sriStmt = $pdo->prepare("
                        SELECT sri.*, sr.purchase_order_id, sr.receipt_reference, ii.name AS item_name
                        FROM stock_receipt_items sri
                        JOIN stock_receipts sr ON sr.id = sri.receipt_id
                        JOIN inventory_items ii ON ii.id = sri.inventory_item_id
                        WHERE sri.id = ?
                        FOR UPDATE
                    ");
                    $sriStmt->execute([$sriId]);
                    $sri = $sriStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$sri) continue;
                    if (empty($sri['purchase_order_id'])) {
                        throw new RuntimeException("Cannot invoice receipt item #{$sriId} because it does not originate from a valid Purchase Order.");
                    }
                    $chkPo = $pdo->prepare("SELECT status FROM purchase_orders WHERE id = ?");
                    $chkPo->execute([$sri['purchase_order_id']]);
                    $chkPoStatus = (string)($chkPo->fetchColumn() ?: '');
                    if (in_array($chkPoStatus, ['Cancelled', 'Rejected'], true)) {
                        throw new RuntimeException("Cannot invoice items belonging to a cancelled or rejected purchase order.");
                    }

                    $acceptedQty = (float)$sri['quantity_accepted'];
                    $alreadyInvoicedQty = (float)$sri['invoiced_quantity'];
                    $unbilledQty = max(0.0, $acceptedQty - $alreadyInvoicedQty);
                    if ($unbilledQty <= 0.0001) continue;

                    $billedQtyRaw = isset($mInput['billed_qty']) ? trim((string)$mInput['billed_qty']) : '';
                    if ($billedQtyRaw !== '' && (!is_numeric($billedQtyRaw) || !is_finite((float)$billedQtyRaw) || (float)$billedQtyRaw < 0)) {
                        throw new RuntimeException('Billed quantities must be valid non-negative numbers.');
                    }
                    $reqQty = $billedQtyRaw !== '' ? (float)$billedQtyRaw : $unbilledQty;
                    $billedQty = min($unbilledQty, max(0.0, $reqQty));
                    if ($billedQty <= 0.0001) continue;

                    $totalCost = (float)$sri['total_cost'];
                    $clearedGrni = ($acceptedQty > 0) ? round(($billedQty / $acceptedQty) * $totalCost, 2) : 0.00;
                    
                    $lineBilledCost = isset($mInput['billed_cost']) && is_numeric($mInput['billed_cost']) ? (float)$mInput['billed_cost'] : $clearedGrni;
                    $lineVariance = round($lineBilledCost - $clearedGrni, 2);

                    $totalGrniCleared += $clearedGrni;

                    // Update receipt item
                    $newInvoicedQty = $alreadyInvoicedQty + $billedQty;
                    $newInvoicedAmt = (float)$sri['invoiced_amount'] + $lineBilledCost;
                    $newGrniStatus = ($newInvoicedQty >= $acceptedQty - 0.0001) ? 'Invoiced' : 'Partially Invoiced';

                    $pdo->prepare("
                        UPDATE stock_receipt_items
                        SET invoiced_quantity = ?, invoiced_amount = ?, grni_status = ?
                        WHERE id = ?
                    ")->execute([$newInvoicedQty, $newInvoicedAmt, $newGrniStatus, $sriId]);

                    pi_update_receipt_grni_status($pdo, (int)$sri['receipt_id']);

                    if ($newGrniStatus !== 'Invoiced') {
                        $allFullyBilled = false;
                    }

                    $processedLines[] = [
                        'stock_receipt_item_id' => $sriId,
                        'purchase_order_id' => $sri['purchase_order_id'],
                        'purchase_order_item_id' => $sri['purchase_order_item_id'],
                        'inventory_item_id' => $sri['inventory_item_id'],
                        'item_description' => $sri['item_name'],
                        'quantity' => $billedQty,
                        'unit_cost' => $billedQty > 0 ? round($lineBilledCost / $billedQty, 2) : 0.0,
                        'line_total' => $lineBilledCost,
                        'grni_cleared_amount' => $clearedGrni,
                        'cost_adjustment_amount' => $lineVariance,
                        'match_status' => (abs($lineVariance) > 0.009) ? 'Variance for Review' : 'Matched'
                    ];

                    if (!$poId && $sri['purchase_order_id']) {
                        $poId = (int)$sri['purchase_order_id'];
                    }
                    if ($supplierName === '' && !empty($sri['supplier_name'])) {
                        $supplierName = $sri['supplier_name'];
                    }
                }
            }

            // Fallback for single-PO full match if no explicit line items submitted but po_id provided
            if (!$isUnreceived && empty($processedLines) && $poId && $poId > 0) {
                // Fetch unbilled receipt items for this PO
                $poiReceiptsStmt = $pdo->prepare("
                    SELECT sri.*, sr.purchase_order_id, ii.name AS item_name
                    FROM stock_receipt_items sri
                    JOIN stock_receipts sr ON sr.id = sri.receipt_id
                    JOIN inventory_items ii ON ii.id = sri.inventory_item_id
                    WHERE sr.purchase_order_id = ? AND sri.grni_status IN ('Unbilled', 'Partially Invoiced')
                    FOR UPDATE
                ");
                $poiReceiptsStmt->execute([$poId]);
                $unbilledItems = $poiReceiptsStmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($unbilledItems as $sri) {
                    $acceptedQty = (float)$sri['quantity_accepted'];
                    $alreadyInvoicedQty = (float)$sri['invoiced_quantity'];
                    $unbilledQty = max(0.0, $acceptedQty - $alreadyInvoicedQty);
                    if ($unbilledQty <= 0.0001) continue;

                    $billedQty = $unbilledQty;
                    $totalCost = (float)$sri['total_cost'];
                    $clearedGrni = ($acceptedQty > 0) ? round(($billedQty / $acceptedQty) * $totalCost, 2) : 0.00;
                    $lineBilledCost = $clearedGrni;
                    $lineVariance = 0.00;

                    $totalGrniCleared += $clearedGrni;

                    $newInvoicedQty = $alreadyInvoicedQty + $billedQty;
                    $newInvoicedAmt = (float)$sri['invoiced_amount'] + $lineBilledCost;

                    $pdo->prepare("
                        UPDATE stock_receipt_items
                        SET invoiced_quantity = ?, invoiced_amount = ?, grni_status = 'Invoiced'
                        WHERE id = ?
                    ")->execute([$newInvoicedQty, $newInvoicedAmt, $sri['id']]);

                    pi_update_receipt_grni_status($pdo, (int)$sri['receipt_id']);

                    $processedLines[] = [
                        'stock_receipt_item_id' => (int)$sri['id'],
                        'purchase_order_id' => $sri['purchase_order_id'],
                        'purchase_order_item_id' => $sri['purchase_order_item_id'],
                        'inventory_item_id' => $sri['inventory_item_id'],
                        'item_description' => $sri['item_name'],
                        'quantity' => $billedQty,
                        'unit_cost' => $billedQty > 0 ? round($lineBilledCost / $billedQty, 2) : 0.0,
                        'line_total' => $lineBilledCost,
                        'grni_cleared_amount' => $clearedGrni,
                        'cost_adjustment_amount' => $lineVariance,
                        'match_status' => 'Matched'
                    ];
                }
            }

            $totalVariance = round($amount - $totalGrniCleared, 2);

            // Match status determination
            if ($isUnreceived) {
                $matchStatus = 'Unreceived for Review';
            } elseif (empty($processedLines)) {
                $matchStatus = 'Awaiting Match';
            } elseif (abs($totalVariance) > 0.01) {
                $matchStatus = 'Variance for Review';
            } else {
                $matchStatus = 'Fully Matched';
            }

            if ($supplierName === '' && $poId) {
                $poSup = $pdo->prepare("SELECT supplier_name FROM purchase_orders WHERE id = ?");
                $poSup->execute([$poId]);
                $supplierName = (string)$poSup->fetchColumn();
            }

            $ins = $pdo->prepare("
                INSERT INTO supplier_invoices (
                    supplier_name, purchase_order_id, invoice_number, invoice_date, due_date,
                    amount, status, remarks, invoice_attachment, match_status, total_grni_cleared,
                    total_variance, is_unreceived_flagged, review_notes, created_at
                ) VALUES (
                    :sup_name, :po_id, :inv_num, :inv_date, :due_date,
                    :amount, 'Unpaid', :remarks, :attachment, :match_status, :grni_cleared,
                    :variance, :unreceived, :review_notes, NOW()
                )
            ");
            $ins->execute([
                ':sup_name' => $supplierName !== '' ? $supplierName : null,
                ':po_id' => $poId ?: null,
                ':inv_num' => $invoiceNumber,
                ':inv_date' => $invoiceDate,
                ':due_date' => !empty($dueDate) ? $dueDate : null,
                ':amount' => $amount,
                ':remarks' => $remarks !== '' ? $remarks : null,
                ':attachment' => $invoiceAttachment,
                ':match_status' => $matchStatus,
                ':grni_cleared' => $totalGrniCleared,
                ':variance' => $totalVariance,
                ':unreceived' => $isUnreceived,
                ':review_notes' => $isUnreceived ? 'Flagged: Invoiced goods not yet verified in receiving' : null
            ]);
            $invId = (int) $pdo->lastInsertId();

            // Insert line items into supplier_invoice_items
            $insLine = $pdo->prepare("
                INSERT INTO supplier_invoice_items (
                    invoice_id, stock_receipt_item_id, purchase_order_id, purchase_order_item_id,
                    inventory_item_id, item_description, quantity, unit_cost, line_total,
                    grni_cleared_amount, cost_adjustment_amount, match_status, created_at
                ) VALUES (
                    :inv_id, :sri_id, :po_id, :poi_id,
                    :item_id, :desc, :qty, :cost, :line_total,
                    :grni_cleared, :cost_adj, :m_status, NOW()
                )
            ");
            foreach ($processedLines as $pl) {
                $insLine->execute([
                    ':inv_id' => $invId,
                    ':sri_id' => $pl['stock_receipt_item_id'],
                    ':po_id' => $pl['purchase_order_id'],
                    ':poi_id' => $pl['purchase_order_item_id'],
                    ':item_id' => $pl['inventory_item_id'],
                    ':desc' => $pl['item_description'],
                    ':qty' => $pl['quantity'],
                    ':cost' => $pl['unit_cost'],
                    ':line_total' => $pl['line_total'],
                    ':grni_cleared' => $pl['grni_cleared_amount'],
                    ':cost_adj' => $pl['cost_adjustment_amount'],
                    ':m_status' => $pl['match_status']
                ]);
            }

            pi_audit($pdo, 'Record Supplier Invoice', 'supplier_invoices', $invId, [
                'invoice_number' => $invoiceNumber,
                'amount' => $amount,
                'po_id' => $poId,
                'total_grni_cleared' => $totalGrniCleared,
                'total_variance' => $totalVariance,
                'match_status' => $matchStatus
            ]);

            // General Ledger Integration: Option C GRNI Clearing (Dr GRNI 2030, Dr/Cr Variance, Cr AP 2000)
            $actorUser = [
                'id' => (int)$currentUser['id'],
                'username' => (string)$currentUser['username'],
                'name' => (string)$currentUser['name'],
                'role' => (string)$currentUser['role'],
                'role_id' => (int)$currentUser['role_id'],
            ];
            $jeDraftId = gl_create_source_draft($pdo, 'supplier_invoices', $invId, $invoiceDate, "Supplier Invoice {$invoiceNumber} · " . ($supplierName ?: 'Supplier'), $actorUser);
            $postingIssue = gl_try_auto_post_source($pdo, $jeDraftId, $actorUser);

            $pdo->commit();

            $msg = "Supplier Invoice {$invoiceNumber} for " . pi_money($amount) . " recorded.";
            if ($postingIssue) {
                $msg .= " (General Ledger draft #{$jeDraftId} created for review: {$postingIssue})";
            } else {
                $msg .= " Posted to General Ledger (Dr GRNI 2030 / Cr Accounts Payable 2000).";
            }

            pi_set_flash('success', $msg);
            header('Location: purchases.php');
            exit;
        }

        // ==========================================
        // 6. RECORD SUPPLIER PAYMENT (Section 10)
        // ==========================================
        if ($action === 'record_payment') {
            $invoiceId = filter_var($_POST['invoice_id'] ?? null, FILTER_VALIDATE_INT) ?: filter_input(INPUT_POST, 'invoice_id', FILTER_VALIDATE_INT);
            $payRef = trim($_POST['payment_reference'] ?? '');
            $payDate = trim($_POST['payment_date'] ?? date('Y-m-d'));
            $amount = (float) ($_POST['amount'] ?? 0);
            $method = trim($_POST['payment_method'] ?? 'Check');
            $remarks = trim($_POST['remarks'] ?? '');

            if (!$invoiceId || $invoiceId < 1) {
                throw new RuntimeException('Invalid invoice ID.');
            }

            if ($amount <= 0) {
                throw new RuntimeException('Payment amount must be greater than zero.');
            }

            if ($payRef === '') {
                $payRef = pi_generate_payment_reference($pdo);
            }

            $pdo->beginTransaction();

            $invStmt = $pdo->prepare("
                SELECT inv.*, COALESCE(SUM(p.amount), 0) AS total_paid
                FROM supplier_invoices inv
                LEFT JOIN supplier_payments p ON p.invoice_id = inv.id
                WHERE inv.id = ?
                GROUP BY inv.id
                FOR UPDATE
            ");
            $invStmt->execute([$invoiceId]);
            $inv = $invStmt->fetch();
            if (!$inv) throw new RuntimeException('Invoice not found.');

            $outstanding = max(0.0, (float) $inv['amount'] - (float) $inv['total_paid']);
            if ($amount > ($outstanding + 0.009)) {
                throw new RuntimeException("Payment amount of " . pi_money($amount) . " exceeds outstanding balance of " . pi_money($outstanding) . ".");
            }

            $payKey = hash('sha256', $invoiceId . '_' . $payRef . '_' . microtime(true));

            $ins = $pdo->prepare("
                INSERT INTO supplier_payments (invoice_id, payment_reference, payment_date, amount, payment_method, payment_key, remarks, recorded_by, created_at)
                VALUES (:inv_id, :ref, :pdate, :amount, :method, :pkey, :rem, :rec_by, NOW())
            ");
            $ins->execute([
                ':inv_id' => $invoiceId,
                ':ref' => $payRef,
                ':pdate' => $payDate,
                ':amount' => $amount,
                ':method' => in_array($method, ['Cash','Card','Bank Transfer','Online','Check','Other'], true) ? $method : 'Other',
                ':pkey' => $payKey,
                ':rem' => $remarks !== '' ? $remarks : null,
                ':rec_by' => $currentUser['name']
            ]);
            $payId = (int) $pdo->lastInsertId();

            // Update Invoice Status
            $newInvStatus = pi_update_invoice_status($pdo, $invoiceId);

            pi_audit($pdo, 'Disburse Supplier Payment', 'supplier_payments', $payId, [
                'invoice_id' => $invoiceId,
                'amount' => $amount,
                'payment_ref' => $payRef,
                'new_status' => $newInvStatus
            ]);

            $pdo->commit();

            // General Ledger Integration: Debit Accounts Payable (2000), Credit Cash/Bank Asset (1000-1030)
            $actorUser = [
                'id' => (int)$currentUser['id'],
                'username' => (string)$currentUser['username'],
                'name' => (string)$currentUser['name'],
                'role' => (string)$currentUser['role'],
                'role_id' => (int)$currentUser['role_id'],
            ];
            $jeDraftId = gl_create_source_draft($pdo, 'supplier_payments', $payId, $payDate, "Supplier Payment · Ref {$payRef} · Invoice #{$invoiceId}", $actorUser);
            $postingIssue = gl_try_auto_post_source($pdo, $jeDraftId, $actorUser);

            $msg = "Payment of " . pi_money($amount) . " recorded. Invoice status is now '{$newInvStatus}'.";
            if ($postingIssue) {
                $msg .= " (General Ledger draft #{$jeDraftId} created for review: {$postingIssue})";
            } else {
                $msg .= " Posted to General Ledger (Dr Accounts Payable 2000 / Cr {$method}).";
            }

            pi_set_flash('success', $msg);
            header('Location: purchases.php');
            exit;
        }

        // ==========================================
        // 7. RESOLVE GRNI (Unbilled Receipts Clearing)
        // ==========================================
        if ($action === 'resolve_grni') {
            $receiptId = filter_var($_POST['receipt_id'] ?? null, FILTER_VALIDATE_INT);
            $receiptItemId = filter_var($_POST['receipt_item_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
            $resolutionDate = trim($_POST['resolution_date'] ?? date('Y-m-d'));
            $resType = trim($_POST['resolution_type'] ?? 'Direct Cash Payment');
            $amountCleared = (float)($_POST['amount_cleared'] ?? 0);
            $offsetAccountId = filter_var($_POST['offset_account_id'] ?? null, FILTER_VALIDATE_INT);
            $reason = trim($_POST['reason'] ?? '');

            if (!$receiptId || $receiptId < 1) throw new RuntimeException('Invalid stock receipt reference.');
            if ($amountCleared <= 0) throw new RuntimeException('Resolution amount must be greater than zero.');
            if (!$offsetAccountId || $offsetAccountId < 1) throw new RuntimeException('Please select an offset account.');
            if ($reason === '') throw new RuntimeException('Please provide a reason or explanation for this GRNI resolution.');

            $pdo->beginTransaction();

            $rcvStmt = $pdo->prepare("SELECT * FROM stock_receipts WHERE id = ? FOR UPDATE");
            $rcvStmt->execute([$receiptId]);
            $receipt = $rcvStmt->fetch(PDO::FETCH_ASSOC);
            if (!$receipt) throw new RuntimeException('Stock receipt not found.');

            $resRef = pi_generate_resolution_reference($pdo);
            $resolverIdentity = $currentUser['name'] . ' [' . $currentUser['role'] . ']';

            // Map resolution type to table ENUM ('Direct Cash Settlement', 'Write-Off', 'Supplier Credit Adjustment', 'Other')
            $mappedType = 'Other';
            if (stripos($resType, 'cash') !== false) {
                $mappedType = 'Direct Cash Settlement';
            } elseif (stripos($resType, 'write') !== false || stripos($resType, 'expense') !== false) {
                $mappedType = 'Write-Off';
            } elseif (stripos($resType, 'credit') !== false) {
                $mappedType = 'Supplier Credit Adjustment';
            }

            // Insert into grni_resolutions
            $insRes = $pdo->prepare("
                INSERT INTO grni_resolutions (
                    stock_receipt_id, stock_receipt_item_id,
                    resolution_reference, resolution_date, resolution_type, amount, offset_account_id,
                    justification, resolved_by, created_at
                ) VALUES (
                    :rcpt_id, :sri_id, :resolution_reference,
                    :rdate, :rtype, :amt, :acc_id,
                    :justification, :by, NOW()
                )
            ");
            $insRes->execute([
                ':rcpt_id' => $receiptId,
                ':sri_id' => $receiptItemId,
                ':resolution_reference' => $resRef,
                ':rdate' => $resolutionDate,
                ':rtype' => $mappedType,
                ':amt' => $amountCleared,
                ':acc_id' => $offsetAccountId,
                ':justification' => $reason,
                ':by' => $resolverIdentity
            ]);
            $resId = (int)$pdo->lastInsertId();

            // Update receipt item(s) status to Written Off
            if ($receiptItemId) {
                $pdo->prepare("UPDATE stock_receipt_items SET grni_status = 'Written Off' WHERE id = ?")->execute([$receiptItemId]);
            } else {
                $pdo->prepare("UPDATE stock_receipt_items SET grni_status = 'Written Off' WHERE receipt_id = ? AND grni_status IN ('Unbilled', 'Partially Invoiced')")->execute([$receiptId]);
            }
            $pdo->prepare("UPDATE stock_receipts SET grni_status = 'Written Off' WHERE id = ?")->execute([$receiptId]);

            // Post GL entry: Dr 2030 (GRNI) / Cr offset account
            $actorUser = [
                'id' => (int)$currentUser['id'],
                'username' => (string)$currentUser['username'],
                'name' => (string)$currentUser['name'],
                'role' => (string)$currentUser['role'],
                'role_id' => (int)$currentUser['role_id'],
            ];
            $jeDraftId = gl_create_source_draft($pdo, 'grni_resolutions', $resId, $resolutionDate, "GRNI Resolution {$resRef} · {$resType}", $actorUser);
            $postingIssue = gl_try_auto_post_source($pdo, $jeDraftId, $actorUser);
            $pdo->prepare("UPDATE grni_resolutions SET journal_entry_id = ? WHERE id = ?")->execute([$jeDraftId, $resId]);

            pi_audit($pdo, 'Resolve GRNI', 'grni_resolutions', $resId, [
                'resolution_reference' => $resRef,
                'receipt_reference' => $receipt['receipt_reference'],
                'amount_cleared' => $amountCleared,
                'resolution_type' => $resType
            ]);

            $pdo->commit();
            pi_set_flash('success', "GRNI resolution {$resRef} recorded for " . pi_money($amountCleared) . ". Liability cleared.");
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
| QUERY PURCHASE ORDERS (Tabs: Open, Approved, Pending, Cancelled)
|--------------------------------------------------------------------------
*/
$activeTab = trim($_GET['tab'] ?? 'all');
if (!in_array($activeTab, ['all', 'approved', 'pending', 'cancelled'], true)) $activeTab = 'all';

$search = trim($_GET['search'] ?? '');
$filterPaymentStatus = trim($_GET['payment_status'] ?? '');
if (!$canViewPurchaseFinancials) {
    $filterPaymentStatus = '';
}

$pendingItemCondition = static function (string $itemAlias): string {
    return "COALESCE({$itemAlias}.quantity_received, 0) <= 0.0001
        AND NOT EXISTS (
            SELECT 1
            FROM stock_receipt_items received_sri
            JOIN stock_receipts received_sr ON received_sr.id = received_sri.receipt_id
            WHERE received_sri.purchase_order_item_id = {$itemAlias}.id
                AND received_sri.quantity_received > 0.0001
                AND (received_sr.approval_status IS NULL OR received_sr.approval_status NOT IN ('Rejected', 'Cancelled'))
        )
        AND (
            ({$itemAlias}.quantity_ordered IS NULL AND COALESCE({$itemAlias}.quantity_cancelled, 0) <= 0.0001)
            OR ({$itemAlias}.quantity_ordered IS NOT NULL
                AND COALESCE({$itemAlias}.quantity_cancelled, 0) < {$itemAlias}.quantity_ordered - 0.0001)
        )";
};
$pendingOrderItemCondition = $pendingItemCondition('poi');
$pendingPendingItemCondition = $pendingItemCondition('pending_poi');
$hasPendingItems = "EXISTS (
    SELECT 1
    FROM purchase_order_items pending_poi
    WHERE pending_poi.purchase_order_id = po.id
        AND " . $pendingPendingItemCondition . "
)";

$where = ['1=1'];
$params = [];

if ($activeTab === 'approved') {
    $where[] = "po.status = 'Approved'";
    $where[] = $hasPendingItems;
} elseif ($activeTab === 'pending') {
    $where[] = "po.status IN ('Pending', 'Partially Received', 'Pending Excess Approval', 'Ordered')";
    $where[] = "({$hasPendingItems} OR po.status = 'Pending Excess Approval')";
} elseif ($activeTab === 'cancelled') {
    $where[] = "po.status IN ('Cancelled', 'Rejected')";
} else {
    $where[] = "po.status IN ('Pending', 'Partially Received', 'Pending Excess Approval', 'Ordered', 'Approved')";
    $where[] = "({$hasPendingItems} OR po.status = 'Pending Excess Approval')";
}

if ($search !== '') {
    $searchPattern = "%{$search}%";
    $where[] = "(
        po.po_number LIKE :search_po_number
        OR po.supplier_name LIKE :search_po_supplier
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
    $params[':search_receipt_supplier'] = $searchPattern;
    $params[':search_receipt_item_supplier'] = $searchPattern;
}

$whereSql = implode(' AND ', $where);

$financialSelect = $canViewPurchaseFinancials
    ? "SUM(CASE WHEN poi.unit_cost IS NOT NULL THEN poi.quantity_ordered * poi.unit_cost ELSE 0 END) AS priced_subtotal,
        SUM(CASE WHEN poi.unit_cost IS NOT NULL THEN poi.quantity_received * poi.unit_cost ELSE 0 END) AS accepted_goods_value,
        SUM(CASE WHEN poi.unit_cost IS NULL THEN 1 ELSE 0 END) AS unpriced_count,
        COALESCE(MAX(rcv_agg.total_received_cost), 0) AS total_received_cost,
        COALESCE(MAX(rcv_agg.receipts_count), 0) AS receipts_count,
        COALESCE(MAX(rcv_agg.priced_receipts_count), 0) AS priced_receipts_count,
        inv.id AS invoice_id, inv.invoice_number, inv.amount AS invoice_amount,
        inv.status AS invoice_status, COALESCE(pay_agg.total_paid, 0) AS total_paid"
    : "0 AS priced_subtotal, 0 AS accepted_goods_value, COUNT(poi.id) AS unpriced_count,
        0 AS total_received_cost, 0 AS receipts_count, 0 AS priced_receipts_count,
        NULL AS invoice_id, NULL AS invoice_number, 0 AS invoice_amount,
        NULL AS invoice_status, 0 AS total_paid";
$financialJoins = $canViewPurchaseFinancials
    ? "LEFT JOIN supplier_invoices inv ON inv.purchase_order_id = po.id
       LEFT JOIN (SELECT invoice_id, SUM(amount) AS total_paid FROM supplier_payments GROUP BY invoice_id) pay_agg ON pay_agg.invoice_id = inv.id
       LEFT JOIN (
           SELECT 
               sr.purchase_order_id,
               COUNT(sr.id) AS receipts_count,
               SUM(CASE 
                   WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled')) 
                   THEN COALESCE(sr.total_receipt_cost, item_totals.items_cost, 0)
                   ELSE 0 
               END) AS total_received_cost,
               SUM(CASE 
                   WHEN (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled')) 
                        AND (sr.total_receipt_cost IS NOT NULL OR item_totals.items_cost IS NOT NULL)
                   THEN 1
                   ELSE 0
               END) AS priced_receipts_count
           FROM stock_receipts sr
           LEFT JOIN (
               SELECT receipt_id, SUM(total_cost) AS items_cost
               FROM stock_receipt_items
               WHERE total_cost IS NOT NULL AND total_cost > 0
               GROUP BY receipt_id
           ) item_totals ON item_totals.receipt_id = sr.id
           WHERE (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled'))
           GROUP BY sr.purchase_order_id
       ) rcv_agg ON rcv_agg.purchase_order_id = po.id"
    : '';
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
$poGroupBy = $canViewPurchaseFinancials
    ? 'po.id, inv.id, received_suppliers.actual_supplier_names'
    : 'po.id, received_suppliers.actual_supplier_names';

$poQuery = "
    SELECT 
        po.id,
        po.po_number,
        po.order_date,
        po.expected_delivery_date,
        COALESCE(NULLIF(po.supplier_name, ''), '—') AS display_supplier,
        received_suppliers.actual_supplier_names,
        po.status AS po_status,
        po.remarks,
        po.created_by,
        GROUP_CONCAT(
            DISTINCT CASE WHEN {$pendingOrderItemCondition} THEN ii.name END
            ORDER BY ii.name SEPARATOR ', '
        ) AS pending_item_names,
        COUNT(DISTINCT CASE WHEN {$pendingOrderItemCondition} THEN poi.id END) AS pending_item_count,
        COUNT(poi.id) AS item_count,
        {$financialSelect},
        COALESCE(SUM(poi.quantity_received), 0) AS total_received,
        COALESCE(SUM(poi.quantity_ordered), 0) AS total_ordered
    FROM purchase_orders po
    {$supplierJoins}
    LEFT JOIN purchase_order_items poi ON poi.purchase_order_id = po.id
    LEFT JOIN inventory_items ii ON ii.id = poi.inventory_item_id
    {$financialJoins}
    WHERE {$whereSql}
    GROUP BY {$poGroupBy}
    ORDER BY po.order_date DESC, po.id DESC
";

$stmt = $pdo->prepare($poQuery);
$stmt->execute($params);
$rawOrders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$purchaseOrders = [];
$metricTotalSpend = 0.00;
$metricOutstandingPayables = 0.00;

foreach ($rawOrders as $order) {
    $computedPaymentStatus = $canViewPurchaseFinancials ? 'Uninvoiced' : '';
    if ($order['invoice_id']) {
        $invAmount = (float) $order['invoice_amount'];
        $paid = (float) $order['total_paid'];
        if ($paid >= $invAmount - 0.009) {
            $computedPaymentStatus = 'Paid';
        } elseif ($paid > 0.001) {
            $computedPaymentStatus = 'Partially Paid';
        } else {
            $computedPaymentStatus = 'Unpaid';
        }
    }
    $order['computed_payment_status'] = $computedPaymentStatus;

    if ($filterPaymentStatus !== '' && $computedPaymentStatus !== $filterPaymentStatus) {
        continue;
    }

    $isFullyPriced = ((int)$order['unpriced_count'] === 0 && (int)$order['item_count'] > 0);
    $order['is_fully_priced'] = $isFullyPriced;

    $purchaseOrders[] = $order;
    $poSpend = 0.0;
    if ((int)($order['receipts_count'] ?? 0) > 0 && (float)($order['total_received_cost'] ?? 0) > 0) {
        $poSpend = (float)$order['total_received_cost'];
    } else {
        $poSpend = (float)$order['priced_subtotal'];
    }
    $metricTotalSpend += $poSpend;
    if ($order['invoice_id']) {
        $metricOutstandingPayables += max(0.0, (float) $order['invoice_amount'] - (float) $order['total_paid']);
    }
}

// Server-side pagination for Purchase Orders
$poPerPageChoice = (int)($_GET['per_page'] ?? 25);
$poPage = (int)($_GET['page'] ?? 1);
$poPagination = app_paginate(count($purchaseOrders), $poPage, $poPerPageChoice);
$pagedPurchaseOrders = array_slice($purchaseOrders, $poPagination['offset'], $poPagination['per_page']);
$poTabQueryParams = $_GET;
unset($poTabQueryParams['page']);
$poTabQueryParams['per_page'] = $poPagination['per_page'];

$tabCountStmt = $pdo->query("SELECT
    SUM(CASE WHEN po.status IN ('Pending', 'Partially Received', 'Pending Excess Approval', 'Ordered', 'Approved')
        AND ({$hasPendingItems} OR po.status = 'Pending Excess Approval') THEN 1 ELSE 0 END) AS open_count,
    SUM(CASE WHEN po.status = 'Approved' AND {$hasPendingItems} THEN 1 ELSE 0 END) AS approved_count,
    SUM(CASE WHEN po.status IN ('Pending', 'Partially Received', 'Pending Excess Approval', 'Ordered')
        AND ({$hasPendingItems} OR po.status = 'Pending Excess Approval') THEN 1 ELSE 0 END) AS pending_count,
    SUM(CASE WHEN po.status IN ('Cancelled', 'Rejected') THEN 1 ELSE 0 END) AS cancelled_count,
    COUNT(*) AS total_count
    FROM purchase_orders po");
$tabCountsRow = $tabCountStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$tabCounts = [
    'open' => (int)($tabCountsRow['open_count'] ?? 0),
    'approved' => (int)($tabCountsRow['approved_count'] ?? 0),
    'pending' => (int)($tabCountsRow['pending_count'] ?? 0),
    'cancelled' => (int)($tabCountsRow['cancelled_count'] ?? 0),
    'total' => (int)($tabCountsRow['total_count'] ?? 0),
];
$poSummary = $pdo->query("SELECT COALESCE(SUM(poi.quantity_ordered), 0) AS total_quantity,
    COALESCE(SUM(CASE WHEN poi.unit_cost IS NOT NULL THEN poi.quantity_ordered * poi.unit_cost ELSE 0 END), 0) AS total_amount
    FROM purchase_order_items poi")->fetch(PDO::FETCH_ASSOC) ?: ['total_quantity' => 0, 'total_amount' => 0];

// Unpaid/Partially paid supplier invoices for Record Payment modal
$unpaidInvoices = [];
if ($canRecordPayment) {
    $unpaidInvStmt = $pdo->query("
        SELECT inv.id, inv.invoice_number, inv.invoice_date, inv.amount,
               COALESCE(NULLIF(inv.supplier_name, ''), NULLIF(po.supplier_name, ''), '—') AS display_supplier,
               COALESCE(SUM(pay.amount), 0) AS total_paid,
               (inv.amount - COALESCE(SUM(pay.amount), 0)) AS outstanding_balance
        FROM supplier_invoices inv
        LEFT JOIN purchase_orders po ON po.id = inv.purchase_order_id
        LEFT JOIN supplier_payments pay ON pay.invoice_id = inv.id
        WHERE inv.status != 'Cancelled'
        GROUP BY inv.id
        HAVING outstanding_balance > 0.009
        ORDER BY inv.invoice_date DESC, inv.id DESC
    ");
    $unpaidInvoices = $unpaidInvStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Active items for PO item selector
$inventoryItemColumns = $canViewPurchaseFinancials
    ? 'id, item_code, name, category, unit, reorder_level, last_purchased_cost'
    : 'id, item_code, name, category, unit, reorder_level';
$inventoryItems = $pdo->query("SELECT {$inventoryItemColumns} FROM inventory_items WHERE active = 1 ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Offset accounts for GRNI resolution
$offsetAccounts = [];
if ($canViewPurchaseFinancials) {
    $offsetAccounts = $pdo->query("
        SELECT id, account_code, account_name, account_type 
        FROM chart_of_accounts 
        WHERE is_active = 1 AND (account_type IN ('ASSET', 'EXPENSE') OR account_code IN ('1000','1010','1020','1030','2000','5000','6090'))
        ORDER BY account_code ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

// Unbilled receipts for quick GRNI resolution selector
$unbilledReceipts = [];
if ($canViewPurchaseFinancials) {
    $unbilledReceipts = $pdo->query("
        SELECT sr.id, sr.receipt_reference, sr.receipt_date, sr.total_receipt_cost, sr.supplier_name,
               COALESCE(po.po_number, 'Historical Direct Receipt') AS po_ref,
               COALESCE(SUM(sri.total_cost), 0) - COALESCE(SUM(sri.invoiced_amount), 0) AS unbilled_balance
        FROM stock_receipts sr
        LEFT JOIN purchase_orders po ON po.id = sr.purchase_order_id
        JOIN stock_receipt_items sri ON sri.receipt_id = sr.id
        WHERE sr.grni_status IN ('Unbilled', 'Partially Invoiced')
        GROUP BY sr.id
        HAVING unbilled_balance > 0.009
        ORDER BY sr.receipt_date DESC, sr.id DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase &amp; Payables | Katunggan Cove Resort</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/sidebar.css">
    <link rel="stylesheet" href="css/collections.css?v=20261111_07">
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
                <h1>Purchase Orders &amp; Supplier Payables Report</h1>
                <p>Procurement Orders, Fulfillment Status &amp; Vendor Commitments</p>
            </div>
            <div class="print-meta">
                <div>Date: <strong><?= date('m-d-Y') ?></strong></div>
                <div>System: <strong>Accounting Management System</strong></div>
            </div>
        </div>
        <header class="page-header">
            <div>
                <h1 class="page-title">Purchase Orders &amp; Supplier Payables</h1>
                <p class="page-description">Create purchase orders, receive physical deliveries, and settle vendor payables with complete traceability.</p>
            </div>
            <div class="header-actions">
                <?php if ($canViewPurchaseFinancials): ?>
                    <div class="action-dropdown-wrap accounting-tools-wrap">
                        <button type="button" class="btn btn-secondary action-menu-trigger" id="btnAccountingTools" aria-expanded="false" title="Accounting Tools">
                            Accounting Tools <span class="dropdown-caret">&#9662;</span>
                        </button>
                        <div class="action-menu-dropdown accounting-tools-dropdown">
                            <button type="button" class="action-menu-item" data-open-modal="createInvoiceModal">
                                Record Supplier Invoice
                            </button>
                            <button type="button" class="action-menu-item" data-open-modal="recordPaymentModal">
                                Record Supplier Payment
                            </button>
                            <button type="button" class="action-menu-item" data-open-modal="resolveGrniModal">
                                Resolve GRNI
                            </button>
                            <div class="action-menu-divider"></div>
                            <button type="button" class="action-menu-item" data-open-modal="reportsModal">
                                Purchase Reports
                            </button>
                        </div>
                    </div>
                <?php endif; ?>
                <?php if ($canCreatePo): ?>
                    <button type="button" class="btn btn-primary" id="openNewPoModal" data-open-modal="createPoModal">+ New PO</button>
                <?php endif; ?>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <div class="notice notice-success" role="status"><?= pi_h($successMessage) ?></div>
        <?php endif; ?>
        <?php if ($errorMessage !== ''): ?>
            <div class="notice notice-error" role="alert"><?= pi_h($errorMessage) ?></div>
        <?php endif; ?>

        <!-- Summary Metric Cards -->
        <div class="summary-grid">
            <div class="summary-card">
                <div class="summary-label">Total Purchase Orders</div>
                <div class="summary-value"><?= number_format($tabCounts['total']) ?></div>
                <div class="summary-note">Total Quantity: <?= pi_h(pi_qty($poSummary['total_quantity'])) ?></div>
                <div class="summary-note">Total Amount: <?= $canViewPurchaseFinancials ? '₱' . number_format((float)$poSummary['total_amount'], 2) : '—' ?></div>
            </div>
            <div class="summary-card">
                <div class="summary-label">Open Orders</div>
                <div class="summary-value" style="color: #b45309;"><?= number_format($tabCounts['open']) ?></div>
                <div class="summary-note">Active orders awaiting delivery</div>
            </div>
        </div>

        <!-- Purchase Order status filters -->
        <div class="filter-tabs-container">
            <div class="filter-tabs">
                <a href="purchases.php?<?= pi_h(http_build_query(array_merge($poTabQueryParams, ['tab' => 'all']))) ?>" class="filter-tab <?= $activeTab === 'all' ? 'active' : '' ?>">
                    Open <span class="tab-badge"><?= $tabCounts['open'] ?></span>
                </a>
                <a href="purchases.php?<?= pi_h(http_build_query(array_merge($poTabQueryParams, ['tab' => 'approved']))) ?>" class="filter-tab <?= $activeTab === 'approved' ? 'active' : '' ?>">
                    Approved <span class="tab-badge"><?= $tabCounts['approved'] ?></span>
                </a>
                <a href="purchases.php?<?= pi_h(http_build_query(array_merge($poTabQueryParams, ['tab' => 'pending']))) ?>" class="filter-tab <?= $activeTab === 'pending' ? 'active' : '' ?>">
                    Pending <span class="tab-badge"><?= $tabCounts['pending'] ?></span>
                </a>
                <a href="purchases.php?<?= pi_h(http_build_query(array_merge($poTabQueryParams, ['tab' => 'cancelled']))) ?>" class="filter-tab <?= $activeTab === 'cancelled' ? 'active' : '' ?>">
                    Cancelled <span class="tab-badge"><?= $tabCounts['cancelled'] ?></span>
                </a>
            </div>

            <!-- Search box & Payment status filter -->
            <form method="GET" action="purchases.php" class="tab-search-form" id="poSearchForm">
                <input type="hidden" name="tab" value="<?= pi_h($activeTab) ?>">
                <input type="hidden" name="per_page" value="<?= (int)$poPagination['per_page'] ?>">
                <input type="hidden" name="page" value="1">
                <div class="search-input">
                    <svg class="search-icon" aria-hidden="true" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                    <input type="search" name="search" value="<?= pi_h($search) ?>" placeholder="Search PO # or Store / Supplier...">
                </div>

                <?php if ($canViewPurchaseFinancials): ?>
                <select name="payment_status" style="width: auto; min-height: 34px; padding: 4px 8px; font-size: 11px;">
                    <option value="">All Payments</option>
                    <option value="Uninvoiced" <?= $filterPaymentStatus === 'Uninvoiced' ? 'selected' : '' ?>>Uninvoiced</option>
                    <option value="Unpaid" <?= $filterPaymentStatus === 'Unpaid' ? 'selected' : '' ?>>Unpaid</option>
                    <option value="Partially Paid" <?= $filterPaymentStatus === 'Partially Paid' ? 'selected' : '' ?>>Partially Paid</option>
                    <option value="Paid" <?= $filterPaymentStatus === 'Paid' ? 'selected' : '' ?>>Paid</option>
                </select>
                <?php endif; ?>

                <button type="submit" class="btn btn-secondary btn-sm">Filter</button>
                <?php if ($search !== '' || $filterPaymentStatus !== ''): ?>
                    <a href="purchases.php?tab=<?= pi_h($activeTab) ?><?= $poPagination['per_page'] !== 25 ? '&per_page=' . $poPagination['per_page'] : '' ?>" class="btn btn-secondary btn-sm">Clear</a>
                <?php endif; ?>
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
                            <th class="col-supplier">Supplier / Store</th>
                            <th class="col-product">Pending Product / Item</th>
                            <th class="col-items-count" style="text-align: center;">Pending Items</th>
                            <?php if ($canViewPurchaseFinancials): ?><th class="numeric col-total" style="text-align: right;">Total (₱)</th><?php endif; ?>
                            <th class="col-status" style="text-align: center;">Status</th>
                            <?php if ($canViewPurchaseFinancials): ?><th class="col-payment" style="text-align: center;">Payment</th><?php endif; ?>
                            <th class="col-actions" style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pagedPurchaseOrders)): ?>
                            <tr>
                                <td colspan="<?= $canViewPurchaseFinancials ? 9 : 7 ?>" class="empty-state">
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
                                $pendingItemNames = trim((string)($po['pending_item_names'] ?? ''));
                                if ($pendingItemNames === '' && $status === 'Pending Excess Approval') {
                                    $pendingItemNames = 'Awaiting excess approval';
                                }
                                $pendingItemCount = (int)($po['pending_item_count'] ?? 0);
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

                                $payPill = 'status-other';
                                if ($po['computed_payment_status'] === 'Paid') $payPill = 'status-fully-received';
                                elseif ($po['computed_payment_status'] === 'Partially Paid') $payPill = 'status-pending-approval';
                                elseif ($po['computed_payment_status'] === 'Unpaid') $payPill = 'status-rejected';
                                ?>
                                <tr>
                                    <td class="col-po-no">
                                        <button type="button" class="link-btn view-po-btn" data-po-id="<?= (int) $po['id'] ?>">
                                            <strong><?= pi_h($po['po_number']) ?></strong>
                                        </button>
                                    </td>
                                    <td class="col-date"><?= pi_date($po['order_date']) ?></td>
                                    <td class="col-supplier">
                                        <div class="description-main"><?= pi_h($supplierDisplay) ?></div>
                                        <?php if ($actualSupplierNames !== '' && $po['display_supplier'] !== '—' && $actualSupplierNames !== $po['display_supplier']): ?>
                                            <div class="description-sub">PO supplier: <?= pi_h($po['display_supplier']) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($po['remarks'])): ?>
                                            <div class="description-sub"><?= pi_h($po['remarks']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="col-product">
                                        <div class="col-items" title="<?= pi_h($pendingItemNames ?: '—') ?>"><?= pi_h($pendingItemNames ?: '—') ?></div>
                                    </td>
                                    <td class="col-items-count" style="text-align: center;">
                                        <?php if ($pendingItemCount > 0): ?>
                                            <?= number_format($pendingItemCount) ?>
                                        <?php elseif ($status === 'Pending Excess Approval'): ?>
                                            <span title="Awaiting excess delivery review">Review</span>
                                        <?php else: ?>
                                            0
                                        <?php endif; ?>
                                    </td>
                                    <?php if ($canViewPurchaseFinancials): ?><td class="numeric col-total">
                                        <?php 
                                        $rcvCount = (int)($po['receipts_count'] ?? 0);
                                        $rcvCost = (float)($po['total_received_cost'] ?? 0);
                                        $pricedRcvCount = (int)($po['priced_receipts_count'] ?? 0);
                                        $subtotal = (float)($po['priced_subtotal'] ?? 0);
                                        ?>
                                        <?php if ($rcvCount > 0): ?>
                                            <?php if ($rcvCost > 0.0001 || $pricedRcvCount > 0): ?>
                                                <strong><?= pi_money($rcvCost) ?></strong>
                                            <?php else: ?>
                                                <span class="muted-text">—</span>
                                            <?php endif; ?>
                                        <?php elseif ($po['is_fully_priced'] && $subtotal > 0): ?>
                                            <strong><?= pi_money($subtotal) ?></strong>
                                        <?php elseif ($subtotal > 0): ?>
                                            <strong><?= pi_money($subtotal) ?></strong>
                                            <small class="description-sub" style="color: #b45309;">(Inc)</small>
                                        <?php else: ?>
                                            <span class="muted-text">—</span>
                                        <?php endif; ?>
                                    </td><?php endif; ?>
                                    <td class="col-status" style="text-align: center;">
                                        <span class="status-pill <?= $badgeClass ?>">
                                            <?= pi_h($status) ?>
                                        </span>
                                    </td>
                                    <?php if ($canViewPurchaseFinancials): ?><td class="col-payment" style="text-align: center;">
                                        <span class="status-pill <?= $payPill ?>">
                                            <?= pi_h($po['computed_payment_status']) ?>
                                        </span>
                                    </td><?php endif; ?>
                                    <td class="col-actions" style="text-align: right;">
                                        <div class="table-actions">
                                            <?php 
                                            // Receive action is strictly disabled/hidden on completed, received, closed or cancelled orders
                                            $canReceiveOrder = $canReceiveDelivery && in_array($status, ['Pending', 'Partially Received', 'Ordered', 'Approved'], true);
                                            ?>
                                            <!-- If order can receive items: Primary compact Receive button -->
                                            <?php if ($canReceiveOrder): ?>
                                                <button type="button" class="btn btn-primary btn-sm open-receive-modal-btn" data-po-id="<?= (int) $po['id'] ?>" data-po-number="<?= pi_h($po['po_number']) ?>" data-supplier="<?= pi_h($po['display_supplier']) ?>" data-date="<?= pi_date($po['order_date']) ?>" data-items="<?= $pendingItemCount ?>">
                                                    Receive
                                                </button>
                                            <?php endif; ?>

                                            <!-- Compact 3-dot contextual menu for secondary/contextual actions -->
                                            <div class="action-dropdown-wrap">
                                                <button type="button" class="btn-dots action-menu-trigger" aria-label="Order actions" title="More actions" aria-expanded="false">
                                                    &#8942;
                                                </button>
                                                <div class="action-menu-dropdown">
                                                    <button type="button" class="action-menu-item view-po-btn" data-po-id="<?= (int) $po['id'] ?>">
                                                        View Details
                                                    </button>
                                                    <?php if ($canReceiveOrder): ?>
                                                        <button type="button" class="action-menu-item open-receive-modal-btn" data-po-id="<?= (int) $po['id'] ?>" data-po-number="<?= pi_h($po['po_number']) ?>" data-supplier="<?= pi_h($po['display_supplier']) ?>" data-date="<?= pi_date($po['order_date']) ?>" data-items="<?= $pendingItemCount ?>">
                                                            Receive Items
                                                        </button>
                                                    <?php endif; ?>
                                                    <?php if ($canClosePo && in_array($status, ['Partially Received', 'Received', 'Approved', 'Ordered'], true)): ?>
                                                        <button type="button" class="action-menu-item open-close-btn" data-po-id="<?= (int) $po['id'] ?>" data-po-number="<?= pi_h($po['po_number']) ?>">
                                                            Close Order
                                                        </button>
                                                    <?php endif; ?>
                                                    <?php if ($canCancelPo && $status === 'Pending' && (float)$po['total_received'] <= 0.0001): ?>
                                                        <button type="button" class="action-menu-item danger-text open-cancel-btn" data-po-id="<?= (int) $po['id'] ?>" data-po-number="<?= pi_h($po['po_number']) ?>">
                                                            Cancel PO
                                                        </button>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Standard Pagination Bar -->
            <?= app_render_pagination($poPagination, 'purchases.php', $_GET, 'purchase orders') ?>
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
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary" id="btnSubmitPo">
                    Create Purchase Order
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
<!-- SECTION 9: STREAMLINED "RECEIVE ITEMS" MODAL                              -->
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
                    <p>Enter the accepted quantity, actual line costs, and store/supplier to add to inventory.</p>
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
                        <div class="rcv-header-item rcv-supplier-header-item">
                            <div>
                                <label class="rcv-header-label" for="rcvActualSupplier">Actual Supplier / Store Name:</label>
                                <input type="text" id="rcvActualSupplier" name="supplier_name" placeholder="Enter actual supplier" style="max-width: 220px;">
                            </div>
                            <div class="rcv-supplier-live-display" aria-live="polite">
                                Store / Supplier Name: <strong id="rcvActualSupplierDisplay">—</strong>
                            </div>
                        </div>
                        <div class="rcv-header-item">
                            <span class="rcv-header-label">Date:</span>
                            <span id="rcvDateDisplay">-</span>
                        </div>
                        <div class="rcv-header-item rcv-header-receiver">
                            <span class="rcv-header-label">Receiver:</span>
                            <span><strong><?= pi_h($currentUser['name']) ?> [<?= pi_h($currentUser['role']) ?>]</strong> (Session-locked)</span>
                        </div>
                    </div>
                </div>

                <div id="rcvNoticeBanner" style="display: none;"></div>
                <div class="table-wrap">
                    <table class="data-table" id="receiveModalTable">
                        <thead>
                            <tr>
                                <th style="width: 18%;">Item</th>
                                <th style="width: 10%; text-align: center;">Status</th>
                                <th style="width: 11%; text-align: center;">Qty Ordered</th>
                                <th style="width: 13%; text-align: center;">Received This Transaction</th>
                                <th style="width: 13%; text-align: center;">Total Cost (₱)</th>
                                <th style="width: 19%;">Actual Supplier (per item)</th>
                                <th style="width: 16%;">Invoice / Receipt # (per item)</th>
                            </tr>
                        </thead>
                        <tbody id="receiveModalTableBody">
                            <!-- Populated dynamically via JS -->
                        </tbody>
                    </table>
                </div>

                <!-- Reorganized Invoice / Receipt Details: Collapsible panel, open by default, optional -->
                <details class="rcv-invoice-panel" id="rcvInvoiceDetailsPanel" open>
                    <summary class="rcv-invoice-summary">
                        <span class="rcv-invoice-summary-title">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
                            Invoice / Receipt Details
                        </span>
                        <span class="rcv-optional-pill">Optional</span>
                    </summary>
                    <div class="rcv-invoice-content">
                        <div class="form-grid-2">
                            <div class="filter-field">
                                <label for="rcvInvNum">Default Invoice / Receipt # <small class="text-muted">(Optional; item values override)</small></label>
                                <input type="text" id="rcvInvNum" name="invoice_number" placeholder="e.g. SI-10293">
                            </div>
                            <div class="filter-field">
                                <label for="rcvInvDate">Invoice Date <small class="text-muted">(Optional)</small></label>
                                <input type="date" id="rcvInvDate" name="invoice_date" value="<?= date('Y-m-d') ?>">
                            </div>
                        </div>
                        <div class="filter-field" style="margin-top: 10px;">
                            <label for="rcvInvFile">Upload Receipt / Invoice Scan <small class="text-muted">(PDF, JPG, PNG, WEBP &bull; Max 5MB &bull; Optional)</small></label>
                            <input type="file" id="rcvInvFile" name="invoice_file" accept=".pdf,.jpg,.jpeg,.png,.webp">
                        </div>
                    </div>
                </details>

                <!-- Repositioned Remarks & Receipt Date below Invoice section -->
                <div class="form-grid-2" style="margin-top: 14px;">
                    <div class="filter-field">
                        <label for="rcvReceiptDate">Receipt Date &amp; Time</label>
                        <input type="datetime-local" id="rcvReceiptDate" name="receipt_date" value="<?= date('Y-m-d\TH:i') ?>">
                    </div>

                    <div class="filter-field">
                        <label for="rcvRemarks">Remarks <small class="text-muted">(Optional)</small></label>
                        <input type="text" id="rcvRemarks" name="remarks" placeholder="Optional receiving remarks...">
                    </div>
                </div>

            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary" id="confirmReceiptBtn">Confirm Goods Receipt</button>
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
                    <p>Mark order as cancelled. Permitted only if no goods have been received.</p>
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
<!-- SUPPLIER INVOICE MODAL (Option C Multi-PO Matching & Clearing)            -->
<!-- ========================================================================= -->
<div class="modal" id="createInvoiceModal" aria-hidden="true">
    <div class="modal-dialog modal-wide">
        <form method="POST" action="purchases.php" id="createInvoiceForm" enctype="multipart/form-data">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="create_invoice">
            <input type="hidden" name="purchase_order_id" id="invPoId" value="">

            <div class="modal-header">
                <div>
                    <h2>Record Supplier Invoice (Option C Payables)</h2>
                    <p>Match received delivery items across POs, clear GRNI liabilities, and recognize accounts payable.</p>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <div class="form-grid-2" style="margin-bottom: 12px;">
                    <div class="filter-field">
                        <label for="invSupplierName">Supplier / Store Name</label>
                        <input type="text" id="invSupplierName" name="supplier_name" placeholder="Supplier / Vendor name">
                    </div>

                    <div class="filter-field">
                        <label for="invNumField">Supplier Invoice / Sales Invoice # *</label>
                        <input type="text" id="invNumField" name="invoice_number" required placeholder="e.g. SI-2026-9901">
                    </div>
                </div>

                <div class="form-grid-2" style="margin-bottom: 12px;">
                    <div class="filter-field">
                        <label for="invDateField">Invoice Date *</label>
                        <input type="date" id="invDateField" name="invoice_date" value="<?= date('Y-m-d') ?>" required>
                    </div>

                    <div class="filter-field">
                        <label for="invDueDateField">Due Date</label>
                        <input type="date" id="invDueDateField" name="due_date">
                    </div>
                </div>

                <div class="form-grid-2" style="margin-bottom: 12px;">
                    <div class="filter-field">
                        <label for="invAmountField">Total Invoiced Amount (₱) *</label>
                        <input type="number" step="0.01" min="0.01" id="invAmountField" name="amount" required placeholder="0.00">
                    </div>

                    <div class="filter-field">
                        <label for="invFileField">Invoice Attachment (PDF, JPG, PNG, WEBP &bull; Max 5MB)</label>
                        <input type="file" id="invFileField" name="invoice_file" accept=".pdf,.jpg,.jpeg,.png,.webp">
                    </div>
                </div>

                <div style="margin-bottom: 14px; padding: 10px; background: #f8fafc; border: 1px solid var(--border); border-radius: 7px;">
                    <label style="display: flex; align-items: center; gap: 8px; font-weight: 600; cursor: pointer; margin: 0;">
                        <input type="checkbox" id="unreceivedFlagCheckbox" name="is_unreceived_flagged" value="1">
                        <span>Flag as "Unreceived Goods — Pending Verification"</span>
                    </label>
                    <div style="font-size: 12px; color: #64748b; margin-top: 4px;">
                        Check this if the supplier issued an invoice for goods that have not yet arrived or been verified at receiving. No inventory stock will be added until physical delivery is recorded.
                    </div>
                </div>

                <div id="matchingItemsSection">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <h3 style="font-size: 14px; margin: 0; color: var(--primary);">Match Unbilled Received Items (Multi-PO Selection)</h3>
                        <span style="font-size: 12px; color: #64748b;">Select delivery receipts covered by this invoice</span>
                    </div>

                    <div class="table-wrap" style="max-height: 220px; overflow-y: auto;">
                        <table class="data-table" id="unbilledMatchTable">
                            <thead>
                                <tr>
                                    <th style="width: 5%; text-align: center;">Match</th>
                                    <th style="width: 25%;">Item Name</th>
                                    <th style="width: 20%;">Receipt / PO Ref</th>
                                    <th style="width: 15%; text-align: center;">Unbilled Qty</th>
                                    <th style="width: 15%; text-align: right;">GRNI Value (₱)</th>
                                    <th style="width: 20%; text-align: right;">Billed Amount (₱)</th>
                                </tr>
                            </thead>
                            <tbody id="unbilledMatchBody">
                                <tr><td colspan="6" class="empty-state">Loading unbilled receipt items...</td></tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Matching Reconciliation Bar -->
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 10px; padding: 10px; background: #f1f5f9; border-radius: 6px; font-size: 13px;">
                        <div>Total GRNI Cleared: <strong id="summaryGrniCleared">₱0.00</strong></div>
                        <div>Total Invoiced: <strong id="summaryInvoiceAmount">₱0.00</strong></div>
                        <div>Price Variance: <strong id="summaryVariance" style="color: #0284c7;">₱0.00</strong></div>
                    </div>
                </div>

                <div class="filter-field" style="margin-top: 12px;">
                    <label for="invRemarksField">Remarks</label>
                    <input type="text" id="invRemarksField" name="remarks" placeholder="Optional notes">
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Save &amp; Post Invoice</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- RESOLVE GRNI MODAL (Section 8 Option C GRNI Resolution)                   -->
<!-- ========================================================================= -->
<div class="modal" id="resolveGrniModal" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="purchases.php" id="resolveGrniForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="resolve_grni">

            <div class="modal-header">
                <div>
                    <h2>Resolve Unbilled GRNI Receipt</h2>
                    <p>Clear unbilled receipts without an official invoice (e.g. wet market cash purchases or write-offs).</p>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <div class="filter-field" style="margin-bottom: 12px;">
                    <label for="grniReceiptSelect">Select Unbilled Stock Receipt *</label>
                    <select id="grniReceiptSelect" name="receipt_id" required>
                        <option value="">— Select Receipt to Resolve —</option>
                        <?php foreach ($unbilledReceipts as $ur): ?>
                            <option value="<?= (int)$ur['id'] ?>" data-balance="<?= (float)$ur['unbilled_balance'] ?>">
                                <?= pi_h($ur['receipt_reference']) ?> · <?= pi_h($ur['supplier_name'] ?: 'Market') ?> · Balance: <?= pi_money($ur['unbilled_balance']) ?> (<?= pi_date($ur['receipt_date']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-grid-2" style="margin-bottom: 12px;">
                    <div class="filter-field">
                        <label for="grniAmountCleared">Amount to Clear (₱) *</label>
                        <input type="number" step="0.01" min="0.01" id="grniAmountCleared" name="amount_cleared" required placeholder="0.00">
                    </div>

                    <div class="filter-field">
                        <label for="grniResolutionDate">Resolution Date *</label>
                        <input type="date" id="grniResolutionDate" name="resolution_date" value="<?= date('Y-m-d') ?>" required>
                    </div>
                </div>

                <div class="filter-field" style="margin-bottom: 12px;">
                    <label for="grniResType">Resolution Type *</label>
                    <select id="grniResType" name="resolution_type" required>
                        <option value="Direct Cash Payment">Direct Cash Payment (Paid from Petty Cash / Operating Cash)</option>
                        <option value="Operating Expense Write-Off">Operating Expense Write-Off</option>
                        <option value="Inventory Cost Adjustment">Inventory Cost Adjustment</option>
                        <option value="Supplier Credit / Discard">Supplier Credit / Discard</option>
                    </select>
                </div>

                <div class="filter-field" style="margin-bottom: 12px;">
                    <label for="grniOffsetAccount">Offset Account *</label>
                    <select id="grniOffsetAccount" name="offset_account_id" required>
                        <option value="">— Select Offset Account —</option>
                        <?php foreach ($offsetAccounts as $acc): ?>
                            <option value="<?= (int)$acc['id'] ?>" <?= $acc['account_code'] === '1000' ? 'selected' : '' ?>>
                                <?= pi_h($acc['account_code']) ?> &bull; <?= pi_h($acc['account_name']) ?> (<?= pi_h($acc['account_type']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-field">
                    <label for="grniReason">Reason / Explanation *</label>
                    <textarea id="grniReason" name="reason" rows="2" required placeholder="e.g. Wet market vegetable delivery paid directly with cash from front desk petty cash float."></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Confirm GRNI Resolution</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- RECORD PAYMENT MODAL (Section 10)                                         -->
<!-- ========================================================================= -->
<div class="modal" id="recordPaymentModal" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="purchases.php" id="recordPaymentForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="record_payment">
            <input type="hidden" name="invoice_id" id="payInvoiceId" value="">

            <div class="modal-header">
                <div>
                    <h2>Record Supplier Payment</h2>
                    <p>Settle vendor payables via Check, Cash, Bank Transfer, or Online.</p>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <div class="filter-field" id="payInvoiceSelectWrap" style="margin-bottom: 12px;">
                    <label for="payInvoiceSelect">Select Supplier Invoice to Settle *</label>
                    <select id="payInvoiceSelect" class="form-select" style="width: 100%;">
                        <option value="">-- Choose an outstanding invoice --</option>
                        <?php if (!empty($unpaidInvoices)): ?>
                            <?php foreach ($unpaidInvoices as $uInv): ?>
                                <option value="<?= (int)$uInv['id'] ?>"
                                        data-inv-number="<?= pi_h($uInv['invoice_number']) ?>"
                                        data-balance="<?= (float)$uInv['outstanding_balance'] ?>"
                                        data-supplier="<?= pi_h($uInv['display_supplier']) ?>"
                                        data-amount="<?= (float)$uInv['amount'] ?>">
                                    <?= pi_h($uInv['invoice_number']) ?> &bull; <?= pi_h($uInv['display_supplier']) ?> (Bal: <?= pi_money($uInv['outstanding_balance']) ?>)
                                </option>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <option value="" disabled>No outstanding unpaid invoices found</option>
                        <?php endif; ?>
                    </select>
                </div>

                <div class="notice notice-info" style="margin-bottom: 12px;">
                    <div>Invoice: <strong id="payInvoiceDisplay">-</strong></div>
                    <div>Outstanding Payable Balance: <strong id="payBalanceDisplay" style="color: #b91c1c;">₱0.00</strong></div>
                </div>

                <div class="form-grid-2" style="margin-bottom: 12px;">
                    <div class="filter-field">
                        <label for="payAmount">Payment Amount (₱) *</label>
                        <input type="number" step="0.01" min="0.01" id="payAmount" name="amount" required placeholder="0.00">
                    </div>

                    <div class="filter-field">
                        <label for="payMethod">Payment Method *</label>
                        <select id="payMethod" name="payment_method" required>
                            <option value="Check">Check</option>
                            <option value="Bank Transfer">Bank Transfer</option>
                            <option value="Cash">Cash</option>
                            <option value="Online">Online / e-Wallet</option>
                            <option value="Card">Card</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                </div>

                <div class="form-grid-2" style="margin-bottom: 12px;">
                    <div class="filter-field">
                        <label for="payRef">Payment Reference / OR # / Check #</label>
                        <input type="text" id="payRef" name="payment_reference" placeholder="Auto-generated if empty">
                    </div>

                    <div class="filter-field">
                        <label for="payDate">Payment Date *</label>
                        <input type="date" id="payDate" name="payment_date" value="<?= date('Y-m-d') ?>" required>
                    </div>
                </div>

                <div class="filter-field">
                    <label for="payRemarks">Remarks</label>
                    <input type="text" id="payRemarks" name="remarks" placeholder="Optional disbursement notes">
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Confirm Disbursement</button>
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
                <p><?= $canViewPurchaseFinancials ? 'Complete record of order items, receipts, and payables.' : 'Purchase order items and delivery receipt details.' ?></p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>

        <div class="modal-body" id="poDetailsBody">
            <div class="empty-state">Loading purchase order details...</div>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Close</button>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- SECTION 14: PURCHASE & PAYABLES REPORTS MODAL                             -->
<!-- ========================================================================= -->
<?php if ($canViewPurchaseFinancials): ?>
<div class="modal" id="reportsModal" aria-hidden="true">
    <div class="modal-dialog modal-wide">
        <div class="modal-header">
            <div>
                <h2>Procurement &amp; Payables Reports</h2>
                <p>Generate professional reports with print and CSV export.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>

        <div class="modal-body">
            <div class="report-filters">
                <div class="filter-field">
                    <label for="repType">Report Type</label>
                    <select id="repType">
                        <option value="orders">Purchase Orders Summary</option>
                        <option value="payables">Supplier Invoices &amp; Payables</option>
                    </select>
                </div>
                <div class="filter-field">
                    <label for="repDateFrom">From Date</label>
                    <input type="date" id="repDateFrom">
                </div>
                <div class="filter-field">
                    <label for="repDateTo">To Date</label>
                    <input type="date" id="repDateTo">
                </div>
                <div class="filter-field">
                    <label for="repStatus">Status</label>
                    <select id="repStatus">
                        <option value="All">All Statuses</option>
                        <option value="Pending">Pending</option>
                        <option value="Partially Received">Partially Received</option>
                        <option value="Received">Received</option>
                        <option value="Cancelled">Cancelled</option>
                    </select>
                </div>
                <button type="button" class="btn btn-primary" id="btnGenPurchaseReport">Generate</button>
                <button type="button" class="btn btn-secondary" id="btnExportPurchaseCsv">Export CSV</button>
                <button type="button" class="btn btn-secondary" id="btnPrintPurchaseReport">Print</button>
            </div>

            <div class="table-wrap">
                <table class="data-table" id="purchaseReportTable">
                    <thead id="purchaseReportHead">
                        <tr>
                            <th>PO #</th>
                            <th>Order Date</th>
                            <th>Supplier / Store</th>
                            <th>Status</th>
                            <th class="numeric">Items Count</th>
                            <th class="numeric">Total Amount (₱)</th>
                        </tr>
                    </thead>
                    <tbody id="purchaseReportBody">
                        <tr><td colspan="6" class="empty-state">Click Generate to run report.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Close</button>
        </div>
    </div>
</div>
<?php endif; ?>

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



<script src="js/plain_report_print.js?v=20261124_03"></script>
<script src="js/purchases.js?v=<?= filemtime(__DIR__ . '/js/purchases.js') ?>" defer></script>
</body>
</html>
