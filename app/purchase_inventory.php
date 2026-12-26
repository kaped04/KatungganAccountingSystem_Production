<?php
/**
 * Katunggan Cove Resort Management & Accounting System
 * Shared Utilities & Business Logic for Purchase & Payables and Inventory Modules
 */

if (php_sapi_name() !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/permissions.php';

/**
 * Escape HTML output safely
 */
function pi_h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Format currency in Philippine Peso format
 */
function pi_money($value): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    return '₱' . number_format((float) $value, 2);
}

/**
 * Distinguish a blank/unpriced cost from an explicitly entered 0.00
 * Section 8: Display 'Not yet priced' or '—' for unknown amounts.
 */
function pi_cost_display($cost, bool $showCurrency = true): string
{
    if ($cost === null || $cost === '') {
        return 'Not yet priced';
    }
    return $showCurrency ? pi_money($cost) : number_format((float)$cost, 2);
}

/**
 * Standard Hotel & Restaurant Units of Measure (Section 4)
 */
function pi_standard_units(): array
{
    return [
        'kg'     => 'Kilogram (kg)',
        'g'      => 'Gram (g)',
        'L'      => 'Liter (L)',
        'mL'     => 'Milliliter (mL)',
        'piece'  => 'Piece / Pieces (pc)',
        'pack'   => 'Pack',
        'bottle' => 'Bottle',
        'can'    => 'Can',
        'other'  => 'Other'
    ];
}

/**
 * Format unit display label
 */
function pi_format_unit_label(string $unit): string
{
    $standards = pi_standard_units();
    return $standards[$unit] ?? $unit;
}

/**
 * Normalize unit input (handles 'other' custom unit)
 */
function pi_normalize_unit(string $unit, ?string $customUnit = null): string
{
    $unit = trim($unit);
    if (strtolower($unit) === 'other') {
        $custom = trim($customUnit ?? '');
        if ($custom === '') {
            throw new RuntimeException("Custom unit of measure is required when 'Other' is selected.");
        }
        return mb_strtolower($custom);
    }

    $standards = pi_standard_units();
    if (isset($standards[$unit])) {
        return $unit;
    }

    foreach ($standards as $key => $label) {
        if (strcasecmp($unit, $key) === 0) {
            return $key;
        }
    }

    return mb_strtolower($unit);
}

/**
 * Check inventory item uniqueness & detect potential duplicates (Section 3.1)
 */
function pi_check_item_duplicate(PDO $pdo, string $name, ?string $code = null, ?int $excludeId = null): array
{
    $trimmedName = trim($name);
    $params = [':name' => $trimmedName];
    $sql = "SELECT id, item_code, name, category, unit, reorder_level, active FROM inventory_items WHERE LOWER(TRIM(name)) = LOWER(:name)";
    if ($excludeId) {
        $sql .= " AND id != :exId";
        $params[':exId'] = $excludeId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $exact = $stmt->fetch(PDO::FETCH_ASSOC);

    // Similar names check (e.g., Sprite Bottle 1.5 L vs Sprite Can 330 mL)
    $similar = [];
    $words = array_filter(explode(' ', $trimmedName), fn($w) => strlen(trim($w)) >= 3);
    if (!empty($words)) {
        $firstWord = reset($words);
        $simSql = "SELECT id, item_code, name, category, unit FROM inventory_items WHERE active = 1 AND name LIKE :kw";
        $simParams = [':kw' => "%{$firstWord}%"];
        if ($excludeId) {
            $simSql .= " AND id != :exId";
            $simParams[':exId'] = $excludeId;
        }
        if ($exact) {
            $simSql .= " AND id != " . (int)$exact['id'];
        }
        $simSql .= " LIMIT 5";
        $simStmt = $pdo->prepare($simSql);
        $simStmt->execute($simParams);
        $similar = $simStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // Code match check
    $codeMatch = null;
    if (!empty($code)) {
        $cSql = "SELECT id, item_code, name, active FROM inventory_items WHERE LOWER(TRIM(item_code)) = LOWER(:c)";
        $cParams = [':c' => trim($code)];
        if ($excludeId) {
            $cSql .= " AND id != :exId";
            $cParams[':exId'] = $excludeId;
        }
        $cStmt = $pdo->prepare($cSql);
        $cStmt->execute($cParams);
        $codeMatch = $cStmt->fetch(PDO::FETCH_ASSOC);
    }

    return [
        'exact' => $exact,
        'similar' => $similar,
        'code_match' => $codeMatch
    ];
}

/**
 * Format quantity without trailing zeroes
 */
function pi_qty($value, string $unit = ''): string
{
    $val = (float) ($value ?? 0);
    $formatted = (floor($val) == $val) ? number_format($val, 0) : rtrim(rtrim(number_format($val, 3), '0'), '.');
    return $unit !== '' ? $formatted . ' ' . $unit : $formatted;
}

/**
 * Format business date
 */
function pi_date($date): string
{
    if (empty($date)) return '-';
    $ts = strtotime($date);
    return $ts ? date('m-d-Y', $ts) : pi_h($date);
}

/**
 * Format business datetime
 */
function pi_datetime($datetime): string
{
    if (empty($datetime)) return '-';
    $ts = strtotime($datetime);
    return $ts ? date('m-d-Y h:i A', $ts) : pi_h($datetime);
}

/**
 * CSRF Protection
 */
function pi_csrf_token(): string
{
    if (empty($_SESSION['pi_csrf_token'])) {
        $_SESSION['pi_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['pi_csrf_token'];
}

function pi_verify_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['_csrf'] ?? '';
        if (!hash_equals(pi_csrf_token(), (string) $token)) {
            http_response_code(403);
            exit('Security check failed: invalid CSRF token. Please reload the page and try again.');
        }
    }
}

/**
 * Flash messaging
 */
function pi_set_flash(string $type, string $message): void
{
    $_SESSION['pi_flash'] = [
        'type' => $type, // 'success', 'error', 'info'
        'message' => $message
    ];
}

function pi_get_flash(): ?array
{
    $flash = $_SESSION['pi_flash'] ?? null;
    unset($_SESSION['pi_flash']);
    return $flash;
}

/**
 * Current user helper
 * Returns session user if set, or default operator identity
 */
function pi_current_user(): array
{
    return [
        'id' => (int)($_SESSION['user_id'] ?? 0),
        'username' => (string)($_SESSION['auth_username'] ?? ''),
        'name' => (string)($_SESSION['user_name'] ?? ''),
        'role' => (string)($_SESSION['user_role'] ?? ''),
        'role_id' => (int)($_SESSION['role_id'] ?? 0),
    ];
}

/**
 * Check if the current user has permission for an action
 * ALL USERS HAVE COMPLETE ACCESS to create POs, add inventory, receive items,
 * record stock in/out, track store names per purchase order, and manage payables!
 */
function pi_can(string $action, string $module = 'Inventory'): bool
{
    global $pdo;
    return isset($pdo) && auth_user_can($pdo, $module, $action);
}

/**
 * Require permission or abort with message
 */
function pi_require_permission(string $action, string $module = 'Inventory'): void
{
    global $pdo;
    if (!isset($pdo)) {
        http_response_code(500);
        exit('Permission service is unavailable.');
    }
    auth_require_permission($pdo, $module, $action);
}

/**
 * Audit Log Helper
 */
function pi_audit(PDO $pdo, string $action, string $entity, ?int $recordId, ?array $details = null, ?string $actor = null): void
{
    try {
        if ($actor === null) {
            $user = pi_current_user();
            $actor = "{$user['name']} [{$user['role']}]";
        }

        $stmt = $pdo->prepare("
            INSERT INTO audit_log (user_id, actor, action, entity, record_id, details, created_at)
            VALUES (NULL, :actor, :action, :entity, :record_id, :details, NOW())
        ");

        $stmt->execute([
            ':actor' => substr($actor, 0, 100),
            ':action' => substr($action, 0, 80),
            ':entity' => substr($entity, 0, 80),
            ':record_id' => $recordId,
            ':details' => $details !== null ? json_encode($details, JSON_UNESCAPED_UNICODE) : null
        ]);
    } catch (Exception $e) {
        error_log('Audit log failure: ' . $e->getMessage());
    }
}

/**
 * Get current stock for an item derived purely from the audit stock ledger
 */
function pi_get_current_stock(PDO $pdo, int $itemId): float
{
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(
            CASE
                WHEN movement_type IN ('Opening Stock', 'Stock In', 'Purchase Receipt', 'purchase_received', 'Positive Adjustment', 'Correction: Stock In') THEN quantity_added
                WHEN movement_type IN ('Stock Out', 'stock_out', 'Negative Adjustment', 'Correction: Stock Out') THEN -quantity_removed
                WHEN movement_type = 'Reversal' THEN (quantity_added - quantity_removed)
                ELSE 0
            END
        ), 0.000) AS current_stock
        FROM stock_movements
        WHERE inventory_item_id = ?
    ");
    $stmt->execute([$itemId]);
    return (float) $stmt->fetchColumn();
}

/**
 * Record an atomic stock movement with resulting balance calculation
 * NOTE: Must be called inside an active PDO transaction with the item row locked or verified
 */
function pi_record_stock_movement(
    PDO $pdo,
    int $itemId,
    string $movementType,
    float $qtyAdded,
    float $qtyRemoved,
    string $reason,
    ?string $referenceNo = null,
    ?int $purchaseOrderId = null,
    ?int $receiptId = null,
    ?string $actor = null,
    ?string $remarks = null,
    ?string $department = null,
    ?float $unitCost = null,
    ?float $totalCost = null,
    string $glStatus = 'Not Applicable',
    ?int $expenseAccountId = null,
    ?int $journalEntryId = null
): int {
    if (!$pdo->inTransaction()) {
        throw new LogicException('Stock movements must be recorded inside a database transaction.');
    }

    $itemLock = $pdo->prepare('SELECT id FROM inventory_items WHERE id = ? FOR UPDATE');
    $itemLock->execute([$itemId]);
    if ($itemLock->fetchColumn() === false) {
        throw new RuntimeException('The inventory item no longer exists.');
    }
    if (
        !is_finite($qtyAdded)
        || !is_finite($qtyRemoved)
        || $qtyAdded < 0
        || $qtyRemoved < 0
    ) {
        throw new InvalidArgumentException('Stock movement quantities must be finite and non-negative.');
    }

    if ($actor === null) {
        $user = pi_current_user();
        $actor = "{$user['name']} [{$user['role']}]";
    }

    // 1. Calculate current balance before this movement
    $currentStock = pi_get_current_stock($pdo, $itemId);

    // 3. Resulting stock
    $resultingStock = $currentStock + $qtyAdded - $qtyRemoved;
    if ($resultingStock < -0.0001) {
        throw new RuntimeException("Insufficient stock. Requested to deduct " . pi_qty($qtyRemoved) . ", but only " . pi_qty($currentStock) . " is available in inventory.");
    }

    // 4. Resolve costs and glStatus if stock out
    if (in_array($movementType, ['Stock Out', 'stock_out'], true)) {
        if ($unitCost === null || $unitCost <= 0) {
            $unitCost = pi_get_item_cost($pdo, $itemId);
        }
        if ($totalCost === null || $totalCost <= 0) {
            $totalCost = round($qtyRemoved * $unitCost, 2);
        }
        $glStatus = 'Exempt';
        $expenseAccountId = null;
        $journalEntryId = null;
    }

    // 5. Insert into stock movements
    $stmt = $pdo->prepare("
        INSERT INTO stock_movements (
            inventory_item_id, movement_type, quantity_added, quantity_removed,
            previous_balance, resulting_balance, unit_cost, total_cost, gl_status, expense_account_id, journal_entry_id,
            movement_date, reason, department, reference_no,
            purchase_order_id, receipt_id, created_by, remarks, created_at
        ) VALUES (
            :item_id, :movement_type, :qty_added, :qty_removed,
            :prev_balance, :resulting_balance, :unit_cost, :total_cost, :gl_status, :expense_account_id, :journal_entry_id,
            NOW(), :reason, :dept, :reference_no,
            :po_id, :receipt_id, :created_by, :remarks, NOW()
        )
    ");

    $stmt->execute([
        ':item_id' => $itemId,
        ':movement_type' => $movementType,
        ':qty_added' => $qtyAdded,
        ':qty_removed' => $qtyRemoved,
        ':prev_balance' => $currentStock,
        ':resulting_balance' => $resultingStock,
        ':unit_cost' => $unitCost,
        ':total_cost' => $totalCost,
        ':gl_status' => $glStatus,
        ':expense_account_id' => $expenseAccountId,
        ':journal_entry_id' => $journalEntryId,
        ':reason' => substr($reason, 0, 255),
        ':dept' => $department !== null ? substr($department, 0, 100) : null,
        ':reference_no' => $referenceNo ? substr($referenceNo, 0, 100) : null,
        ':po_id' => $purchaseOrderId,
        ':receipt_id' => $receiptId,
        ':created_by' => substr($actor, 0, 100),
        ':remarks' => $remarks
    ]);

    $movementId = (int) $pdo->lastInsertId();

    // 6. Audit log
    pi_audit($pdo, 'Stock Movement: ' . $movementType, 'stock_movements', $movementId, [
        'inventory_item_id' => $itemId,
        'quantity_added' => $qtyAdded,
        'quantity_removed' => $qtyRemoved,
        'previous_balance' => $currentStock,
        'resulting_balance' => $resultingStock,
        'unit_cost' => $unitCost,
        'total_cost' => $totalCost,
        'reason' => $reason,
        'department' => $department,
        'reference_no' => $referenceNo
    ], $actor);

    return $movementId;
}

/**
 * Get accurate current unit cost (moving weighted average cost or last purchased cost)
 */
function pi_get_item_cost(PDO $pdo, int $itemId): float
{
    $stmt = $pdo->prepare("SELECT weighted_average_cost, last_purchased_cost FROM inventory_items WHERE id = ?");
    $stmt->execute([$itemId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return 0.00;
    $w = (float)($row['weighted_average_cost'] ?? 0);
    if ($w > 0.0001) return $w;
    return (float)($row['last_purchased_cost'] ?? 0);
}

/**
 * Update moving weighted average cost and last purchase record for an inventory item
 */
function pi_update_item_cost_average(PDO $pdo, int $itemId, float $addedQty, ?float $addedTotalCost, ?string $supplier = null): array
{
    $itStmt = $pdo->prepare("SELECT weighted_average_cost, last_purchased_cost, last_purchased_supplier FROM inventory_items WHERE id = ? FOR UPDATE");
    $itStmt->execute([$itemId]);
    $item = $itStmt->fetch(PDO::FETCH_ASSOC);
    if (!$item) return ['unit_cost' => 0.0, 'average_cost' => 0.0];

    $prevAvg = (float)($item['weighted_average_cost'] ?: ($item['last_purchased_cost'] ?: 0.0));
    $currentStock = max(0.0, pi_get_current_stock($pdo, $itemId)); // stock on hand
    // Since stock movement is recorded before this helper is called, current stock already includes addedQty
    $prevStock = max(0.0, $currentStock - $addedQty);

    $unitCost = null;
    $newAvg = $prevAvg;

    if ($addedTotalCost !== null && $addedQty > 0.0001) {
        $unitCost = round($addedTotalCost / $addedQty, 2);
        $totalQty = $prevStock + $addedQty;
        $totalVal = ($prevStock * $prevAvg) + $addedTotalCost;
        $newAvg = $totalQty > 0.0001 ? round($totalVal / $totalQty, 2) : $unitCost;
    } elseif ($addedQty > 0.0001 && $prevAvg > 0) {
        $unitCost = $prevAvg;
        $newAvg = $prevAvg;
    }

    $supplierToSave = $supplier !== null && trim($supplier) !== '' ? trim($supplier) : $item['last_purchased_supplier'];

    if ($unitCost !== null && $unitCost > 0) {
        $upd = $pdo->prepare("
            UPDATE inventory_items
            SET weighted_average_cost = ?,
                last_purchased_cost = ?,
                last_purchased_date = CURDATE(),
                last_purchased_supplier = ?,
                updated_at = NOW()
            WHERE id = ?
        ");
        $upd->execute([$newAvg, $unitCost, $supplierToSave, $itemId]);
    } else {
        $upd = $pdo->prepare("
            UPDATE inventory_items
            SET last_purchased_date = CURDATE(),
                last_purchased_supplier = COALESCE(?, last_purchased_supplier),
                updated_at = NOW()
            WHERE id = ?
        ");
        $upd->execute([$supplierToSave, $itemId]);
    }

    return ['unit_cost' => $unitCost ?: $prevAvg, 'average_cost' => $newAvg];
}

/**
 * Re-calculate and update stock_receipts grni_status based on invoiced quantities of its items
 */
function pi_update_receipt_grni_status(PDO $pdo, int $receiptId): string
{
    $stmt = $pdo->prepare("
        SELECT id, quantity_accepted, invoiced_quantity, grni_status
        FROM stock_receipt_items
        WHERE receipt_id = ?
    ");
    $stmt->execute([$receiptId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($items)) return 'Unbilled';

    $allInvoiced = true;
    $hasInvoiced = false;

    foreach ($items as $it) {
        $acc = (float)$it['quantity_accepted'];
        $inv = (float)$it['invoiced_quantity'];
        $st = $it['grni_status'];

        if ($st === 'Invoiced' || ($acc > 0 && $inv >= $acc - 0.0001)) {
            $hasInvoiced = true;
        } elseif ($inv > 0.0001 || $st === 'Partially Invoiced') {
            $hasInvoiced = true;
            $allInvoiced = false;
        } else {
            $allInvoiced = false;
        }
    }

    $receiptStatus = $allInvoiced ? 'Invoiced' : ($hasInvoiced ? 'Partially Invoiced' : 'Unbilled');
    $pdo->prepare("UPDATE stock_receipts SET grni_status = ? WHERE id = ?")->execute([$receiptStatus, $receiptId]);
    return $receiptStatus;
}

/**
 * Re-calculate and update supplier_invoices match_status based on line items
 */
function pi_update_invoice_matching_status(PDO $pdo, int $invoiceId): string
{
    $stmt = $pdo->prepare("
        SELECT match_status, cost_adjustment_amount
        FROM supplier_invoice_items
        WHERE invoice_id = ?
    ");
    $stmt->execute([$invoiceId]);
    $lines = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($lines)) return 'Fully Matched';

    $hasVariance = false;
    $hasUnreceived = false;

    foreach ($lines as $l) {
        if ($l['match_status'] === 'Unreceived for Review') {
            $hasUnreceived = true;
        }
        if ($l['match_status'] === 'Variance for Review' || abs((float)$l['cost_adjustment_amount']) > 0.009) {
            $hasVariance = true;
        }
    }

    $st = $hasUnreceived ? 'Unreceived for Review' : ($hasVariance ? 'Variance for Review' : 'Fully Matched');
    $pdo->prepare("UPDATE supplier_invoices SET match_status = ? WHERE id = ?")->execute([$st, $invoiceId]);
    return $st;
}

/**
 * Generate next unique PO number (format: PO-YYYY-XXXX)
 */
function pi_generate_po_number(PDO $pdo): string
{
    $year = date('Y');
    $prefix = "PO-{$year}-";

    $stmt = $pdo->prepare("
        SELECT po_number
        FROM purchase_orders
        WHERE po_number LIKE :prefix
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([':prefix' => "{$prefix}%"]);
    $last = $stmt->fetchColumn();

    if ($last) {
        $num = (int) substr($last, strlen($prefix));
        $next = $num + 1;
    } else {
        $next = 1;
    }

    $exists = $pdo->prepare('SELECT 1 FROM purchase_orders WHERE po_number = ? LIMIT 1');
    do {
        $candidate = sprintf("%s%04d", $prefix, $next++);
        $exists->execute([$candidate]);
    } while ($exists->fetchColumn());

    return $candidate;
}

/**
 * Generate next unique Receipt Reference (format: RCV-YYYY-XXXX)
 */
function pi_generate_receipt_reference(PDO $pdo): string
{
    $year = date('Y');
    $prefix = "RCV-{$year}-";

    $stmt = $pdo->prepare("
        SELECT receipt_reference
        FROM stock_receipts
        WHERE receipt_reference LIKE :prefix
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([':prefix' => "{$prefix}%"]);
    $last = $stmt->fetchColumn();

    if ($last) {
        $num = (int) substr($last, strlen($prefix));
        $next = $num + 1;
    } else {
        $next = 1;
    }

    return sprintf("%s%04d", $prefix, $next);
}

/**
 * Generate next unique Payment Reference (format: PMT-YYYY-XXXX)
 */
function pi_generate_payment_reference(PDO $pdo): string
{
    $year = date('Y');
    $prefix = "PMT-{$year}-";

    $stmt = $pdo->prepare("
        SELECT payment_reference
        FROM supplier_payments
        WHERE payment_reference LIKE :prefix
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([':prefix' => "{$prefix}%"]);
    $last = $stmt->fetchColumn();

    if ($last) {
        $num = (int) substr($last, strlen($prefix));
        $next = $num + 1;
    } else {
        $next = 1;
    }

    return sprintf("%s%04d", $prefix, $next);
}

/**
 * Generate next unique GRNI Resolution Reference (format: RES-YYYY-XXXX)
 */
function pi_generate_resolution_reference(PDO $pdo): string
{
    $year = date('Y');
    $prefix = "RES-{$year}-";

    $stmt = $pdo->prepare("
        SELECT resolution_reference
        FROM grni_resolutions
        WHERE resolution_reference LIKE :prefix
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([':prefix' => "{$prefix}%"]);
    $last = $stmt->fetchColumn();

    if ($last) {
        $num = (int) substr($last, strlen($prefix));
        $next = $num + 1;
    } else {
        $next = 1;
    }

    return sprintf("%s%04d", $prefix, $next);
}

function pi_is_pending_receivable(array $poi): bool
{
    $received = (float)($poi['quantity_received'] ?? 0);
    $cancelled = (float)($poi['quantity_cancelled'] ?? 0);
    if (!array_key_exists('quantity_ordered', $poi) || $poi['quantity_ordered'] === null) {
        return $received <= 0.0001 && $cancelled <= 0.0001;
    }

    return max(0.0, (float)$poi['quantity_ordered'] - $received - $cancelled) > 0.0001;
}

/**
 * Build the consolidated list of still-outstanding items from eligible pending
 * Purchase Orders. Strictly read-only: no writes, audits or stock changes.
 *
 * Rules:
 * - PO status must be Pending or Partially Received (not cancelled, closed,
 *   received, over-received, rejected or pending excess approval).
 * - Received quantity = GREATEST(saved PO item quantity_received, SUM of valid
 *   receipt lines from stock receipts that are not Rejected/Cancelled).
 * - Qty to buy = Qty ordered - received - item cancelled; only > 0 is printed.
 * - Lines without an ordered quantity are still printed, with qty_to_buy = null
 *   (blank cell); a blank quantity is never treated as zero or fully received.
 * - Same inventory item repeated within one PO is consolidated into one row.
 */
function pi_pending_purchase_items(PDO $pdo): array
{
    $sql = "
        SELECT
            po.id AS po_id,
            po.po_number,
            po.order_date,
            poi.id AS po_item_id,
            poi.inventory_item_id,
            ii.name AS item_name,
            poi.quantity_ordered,
            poi.quantity_received,
            poi.quantity_cancelled,
            CASE WHEN COALESCE(rcv.receipt_line_count, 0) > 0
                THEN GREATEST(COALESCE(rcv.received_qty, 0), COALESCE(rcv.accepted_qty, 0))
                ELSE COALESCE(poi.quantity_received, 0)
            END AS effective_received
        FROM purchase_orders po
        JOIN purchase_order_items poi ON poi.purchase_order_id = po.id
        JOIN inventory_items ii ON ii.id = poi.inventory_item_id
        LEFT JOIN (
            SELECT
                sri.purchase_order_item_id,
                SUM(CASE WHEN sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled') THEN COALESCE(sri.quantity_received, 0) ELSE 0 END) AS received_qty,
                SUM(CASE WHEN sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled') THEN COALESCE(sri.quantity_accepted, 0) ELSE 0 END) AS accepted_qty,
                COUNT(*) AS receipt_line_count
            FROM stock_receipt_items sri
            JOIN stock_receipts sr ON sr.id = sri.receipt_id
            WHERE 1=1
                AND sri.purchase_order_item_id IS NOT NULL
            GROUP BY sri.purchase_order_item_id
        ) rcv ON rcv.purchase_order_item_id = poi.id
        WHERE po.status NOT IN ('Cancelled', 'Closed', 'Completed', 'Rejected')
        ORDER BY po.order_date DESC, po.po_number ASC, po.id DESC, poi.id ASC
    ";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    // Consolidate per PO + inventory item: sum ordered, sum received, sum cancelled.
    $consolidated = [];
    foreach ($rows as $row) {
        $poId = (int)$row['po_id'];
        $itemKey = $poId . '|' . (int)$row['inventory_item_id'];
        if (!isset($consolidated[$itemKey])) {
            $consolidated[$itemKey] = [
                'po_id' => $poId,
                'po_number' => (string)$row['po_number'],
                'order_date' => (string)$row['order_date'],
                'item_name' => (string)$row['item_name'],
                'ordered' => 0.0,
                'received' => 0.0,
                'cancelled' => 0.0,
                'has_ordered' => false,
                'has_blank_ordered' => false,
                'item_id' => (int)$row['inventory_item_id'],
            ];
        }
        $item = &$consolidated[$itemKey];
        $orderedRaw = $row['quantity_ordered'];
        if ($orderedRaw === null || trim((string)$orderedRaw) === '') {
            $item['has_blank_ordered'] = true;
        } elseif ((float)$orderedRaw > 0) {
            $item['has_ordered'] = true;
            $item['ordered'] += (float)$orderedRaw;
        }
        $item['received'] += (float)($row['effective_received'] ?? 0);
        $item['cancelled'] += (float)($row['quantity_cancelled'] ?? 0);
        unset($item);
    }

    // Group by PO (preserving query order). Confirmed quantities print only when
    // remaining > 0; items without an ordered quantity print with a blank qty.
    $byPo = [];
    foreach ($consolidated as $item) {
        if ($item['has_ordered']) {
            $remaining = $item['ordered'] - $item['received'] - $item['cancelled'];
            if ($remaining <= 0.0001) continue;
            $qtyToBuy = round($remaining, 3);
        } elseif ($item['has_blank_ordered']) {
            $qtyToBuy = null;
        } else {
            continue;
        }
        $poId = $item['po_id'];
        if (!isset($byPo[$poId])) {
            $byPo[$poId] = [
                'po_id' => $poId,
                'po_number' => $item['po_number'],
                'order_date' => $item['order_date'],
                'items' => [],
            ];
        }
        $byPo[$poId]['items'][] = [
            'item_name' => $item['item_name'],
            'qty_to_buy' => $qtyToBuy,
        ];
    }

    // Order POs: newest date first, then PO number, one continuous list.
    $orders = array_values($byPo);
    usort($orders, static function (array $a, array $b): int {
        $dateCmp = strcmp($b['order_date'], $a['order_date']);
        if ($dateCmp !== 0) return $dateCmp;
        return strnatcasecmp($a['po_number'], $b['po_number']);
    });

    return $orders;
}

/**
 * Validate and securely store an uploaded invoice attachment.
 * Validate and normalize receipt groups against the locked PO item set.
 */
function pi_prepare_receipt_groups(PDO $pdo, array $submittedGroups, array $poiMap): array
{
    $groups = [];
    $assignedItems = [];

    foreach ($submittedGroups as $groupKey => $input) {
        $groupKey = (string)$groupKey;
        if (preg_match('/^[A-Za-z0-9_-]{1,40}$/', $groupKey) !== 1 || !is_array($input)) {
            throw new RuntimeException('Invalid receipt group. Reload the Receive Items form and try again.');
        }

        $itemsInput = $input['items'] ?? [];
        if (!is_array($itemsInput)) {
            throw new RuntimeException('Invalid item assignment in a receipt group.');
        }

        $group = [
            'group_key' => $groupKey,
            'supplier_name' => trim((string)($input['supplier_name'] ?? '')),
            'invoice_number' => trim((string)($input['invoice_number'] ?? '')),
            'invoice_date' => trim((string)($input['invoice_date'] ?? '')),
            'receipt_date' => trim((string)($input['receipt_date'] ?? '')),
            'remarks' => trim((string)($input['remarks'] ?? '')),
            'payment_choice' => trim((string)($input['payment_choice'] ?? '')),
            'amount_paid_raw' => trim((string)($input['amount_paid'] ?? '0')),
            'payment_method' => '',
            'payment_reference' => trim((string)($input['payment_reference'] ?? '')),
            'payment_account_id' => filter_var($input['payment_account_id'] ?? null, FILTER_VALIDATE_INT) ?: null,
            'items' => [],
            'total_cost' => 0.0,
        ];

        foreach ($itemsInput as $poiIdRaw => $itemInput) {
            $poiId = filter_var($poiIdRaw, FILTER_VALIDATE_INT);
            if (!$poiId || !isset($poiMap[$poiId]) || !is_array($itemInput)) {
                throw new RuntimeException('A receipt group contains an item that does not belong to this Purchase Order.');
            }
            if (isset($assignedItems[$poiId])) {
                throw new RuntimeException('A PO item cannot be assigned to more than one receipt group.');
            }
            $assignedItems[$poiId] = $groupKey;

            $quantityRaw = trim((string)($itemInput['quantity'] ?? ''));
            if ($quantityRaw === '') continue;
            if (preg_match('/^\d{1,11}(?:\.\d{1,3})?$/', $quantityRaw) !== 1 || !is_finite((float)$quantityRaw)) {
                throw new RuntimeException('Received quantities must be positive numbers with up to three decimal places.');
            }
            $quantity = (float)$quantityRaw;
            if ($quantity <= 0.00001) continue;

            $poi = $poiMap[$poiId];
            if (!pi_is_pending_receivable($poi)) {
                throw new RuntimeException("'{$poi['item_name']}' is no longer pending and eligible for receiving.");
            }
            if ($poi['quantity_ordered'] !== null) {
                $remainingQuantity = max(
                    0.0,
                    (float)$poi['quantity_ordered']
                        - (float)($poi['quantity_received'] ?? 0)
                        - (float)($poi['quantity_cancelled'] ?? 0)
                );
                if ($quantity > $remainingQuantity + 0.0001) {
                    throw new RuntimeException("Received quantity for '{$poi['item_name']}' cannot exceed its remaining ordered quantity of " . number_format($remainingQuantity, 3, '.', '') . '.');
                }
            }

            $costRaw = trim((string)($itemInput['total_cost'] ?? ''));
            if (preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $costRaw) !== 1 || !is_finite((float)$costRaw)) {
                throw new RuntimeException("Enter the actual total cost for '{$poi['item_name']}' with up to two decimal places.");
            }
            $totalCost = round((float)$costRaw, 2);

            $group['items'][] = [
                'poi_id' => $poiId,
                'inventory_item_id' => (int)$poi['inventory_item_id'],
                'item_name' => (string)$poi['item_name'],
                'unit' => (string)$poi['unit'],
                'quantity' => round($quantity, 3),
                'total_cost' => $totalCost,
                'unit_cost' => round($totalCost / $quantity, 4),
            ];
            $group['total_cost'] = round($group['total_cost'] + $totalCost, 2);
        }

        if ($group['items'] === []) continue;
        $paymentChoiceMethods = [
            'paid_cash' => 'Cash',
            'paid_security_bank' => 'Security Bank',
            'paid_maya' => 'Maya',
            'paid_other' => 'Other',
            'unpaid' => 'Unpaid',
        ];
        if (!isset($paymentChoiceMethods[$group['payment_choice']])) {
            throw new RuntimeException('Answer whether this purchase has already been paid for each receipt group.');
        }
        $group['payment_method'] = $paymentChoiceMethods[$group['payment_choice']];
        if ($group['payment_choice'] === 'unpaid') {
            $group['amount_paid_raw'] = '0';
            $group['payment_reference'] = '';
            $group['payment_account_id'] = null;
        }
        if (preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $group['amount_paid_raw']) !== 1 || !is_finite((float)$group['amount_paid_raw'])) {
            throw new RuntimeException('Amount Paid must be a non-negative amount with up to two decimal places.');
        }
        $group['amount_paid'] = round((float)$group['amount_paid_raw'], 2);
        if ($group['payment_choice'] !== 'unpaid' && $group['amount_paid'] <= 0.009) {
            throw new RuntimeException('Enter the amount already paid, or choose Unpaid.');
        }
        if ($group['amount_paid'] > $group['total_cost'] + 0.009) {
            throw new RuntimeException('Amount Paid cannot exceed the actual receipt group total.');
        }
        if (in_array($group['payment_choice'], ['paid_security_bank', 'paid_maya', 'paid_other'], true)
            && ($group['payment_reference'] === '' || mb_strlen($group['payment_reference']) > 100)) {
            throw new RuntimeException('Enter a payment reference or description of 100 characters or fewer.');
        }
        if ($group['payment_choice'] === 'paid_other') {
            if (!$group['payment_account_id']) throw new RuntimeException('Choose the actual payment account used for this other payment method.');
            $accountStmt = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE id=? AND account_type='Asset' AND is_active=1 AND (account_name LIKE '%Cash%' OR account_name LIKE '%Bank%' OR account_name LIKE '%Wallet%' OR account_name LIKE '%Clearing%') LIMIT 1");
            $accountStmt->execute([$group['payment_account_id']]);
            if ($accountStmt->fetchColumn() === false) throw new RuntimeException('Choose an active Asset account for the other payment method.');
        } else {
            $group['payment_account_id'] = null;
        }
        $group['payment_status'] = $group['total_cost'] > 0.009
            && $group['amount_paid'] >= $group['total_cost'] - 0.009
            ? 'Paid'
            : 'Unpaid';
        if ($group['supplier_name'] === '' || mb_strlen($group['supplier_name']) > 180) {
            throw new RuntimeException('Enter an actual supplier/store name (180 characters or fewer) for every receipt group with received items.');
        }
        if (mb_strlen($group['invoice_number']) > 100) {
            throw new RuntimeException('Invoice / Receipt Number must be 100 characters or fewer.');
        }
        if ($group['invoice_date'] !== '') {
            $invoiceDate = DateTime::createFromFormat('!Y-m-d', $group['invoice_date']);
            if (!$invoiceDate || $invoiceDate->format('Y-m-d') !== $group['invoice_date']) {
                throw new RuntimeException('Choose a valid Invoice Date.');
            }
        } else {
            $group['invoice_date'] = null;
        }

        $receiptDate = DateTime::createFromFormat('Y-m-d\TH:i', $group['receipt_date']);
        if (!$receiptDate || $receiptDate->format('Y-m-d\TH:i') !== $group['receipt_date']) {
            throw new RuntimeException('Choose a valid Receipt Date & Time for every receipt group with received items.');
        }
        $group['receipt_date'] = $receiptDate->format('Y-m-d H:i:s');
        $groups[] = $group;
    }

    if ($groups === []) {
        throw new RuntimeException('Assign at least one PO item to a receipt group and enter its received quantity.');
    }

    return $groups;
}

function pi_record_receipt_groups(
    PDO $pdo,
    int $poId,
    array $po,
    array $groups,
    string $transactionKey,
    array $currentUser,
    array $actorUser
): array {
    $receiptKeys = [];
    foreach ($groups as $group) {
        $receiptKeys[] = hash('sha256', $transactionKey . ':' . $group['group_key']);
    }

    $marks = implode(',', array_fill(0, count($receiptKeys), '?'));
    $duplicateCheck = $pdo->prepare("SELECT receipt_key FROM stock_receipts WHERE receipt_key IN ({$marks}) LIMIT 1");
    $duplicateCheck->execute($receiptKeys);
    if ($duplicateCheck->fetchColumn() !== false) return ['duplicate' => true, 'receipt_references' => [], 'po_status' => (string)$po['status']];

    $receiptInsert = $pdo->prepare("
        INSERT INTO stock_receipts (
            receipt_reference,purchase_order_id,receipt_date,received_by,remarks,
            has_excess,approval_status,receipt_key,is_direct_purchase,supplier_name,
            total_receipt_cost,cost_status,invoice_number,invoice_date,invoice_attachment,
            grni_status,payment_status,payment_method,payment_account_id,payment_reference,payment_receipt_attachment,
            amount_paid,created_at
        ) VALUES (?,?,?,?,?,0,'Received',?,0,?,?, 'Valued',?,?,?,'Unbilled',?,?,?, ?,NULL,?,NOW())
    ");
    $detailInsert = $pdo->prepare("
        INSERT INTO stock_receipt_items (
            receipt_id,purchase_order_item_id,inventory_item_id,quantity_received,
            quantity_delivered,quantity_accepted,quantity_rejected,quantity_excess,
            quantity_pending_approval,approval_status,item_remarks,unit_cost,total_cost,
            cost_status,supplier_name,invoiced_quantity,invoiced_amount,grni_status,created_at
        ) VALUES (?,?,?,?,?,?,0.000,0.000,0.000,'Approved',?,?,?,'Valued',?,0.000,0.00,'Unbilled',NOW())
    ");
    $updatePoi = $pdo->prepare("
        UPDATE purchase_order_items
        SET quantity_received=quantity_received + ?,updated_at=NOW()
        WHERE id=? AND purchase_order_id=?
    ");
    $actor = (string)$currentUser['name'] . ' [' . (string)$currentUser['role'] . ']';
    $references = [];
    $uploadedAttachments = [];

    try {
        foreach ($groups as $index => $group) {
            $receiptReference = pi_generate_receipt_reference($pdo);
            $invoiceAttachment = pi_handle_invoice_upload('invoice_files', (string)$group['group_key']);
            if ($invoiceAttachment !== null) {
                $uploadedAttachments[] = dirname(__DIR__) . DIRECTORY_SEPARATOR
                    . str_replace('/', DIRECTORY_SEPARATOR, $invoiceAttachment);
            }
            $receiptInsert->execute([
                $receiptReference,
                $poId,
                $group['receipt_date'],
                $actor,
                $group['remarks'] !== '' ? $group['remarks'] : 'Goods delivery received',
                $receiptKeys[$index],
                $group['supplier_name'],
                number_format((float)$group['total_cost'], 2, '.', ''),
                $group['invoice_number'] !== '' ? $group['invoice_number'] : null,
                $group['invoice_date'],
                $invoiceAttachment,
                $group['payment_status'],
                $group['payment_method'],
                $group['payment_account_id'],
                $group['payment_reference'] !== '' ? $group['payment_reference'] : null,
                number_format((float)$group['amount_paid'], 2, '.', ''),
            ]);
            $receiptId = (int)$pdo->lastInsertId();
            $references[] = $receiptReference;

            foreach ($group['items'] as $item) {
                $detailInsert->execute([
                    $receiptId,
                    $item['poi_id'],
                    $item['inventory_item_id'],
                    number_format((float)$item['quantity'], 3, '.', ''),
                    number_format((float)$item['quantity'], 3, '.', ''),
                    number_format((float)$item['quantity'], 3, '.', ''),
                    null,
                    number_format((float)$item['unit_cost'], 2, '.', ''),
                    number_format((float)$item['total_cost'], 2, '.', ''),
                    $group['supplier_name'],
                ]);

                $updatePoi->execute([$item['quantity'], $item['poi_id'], $poId]);
                if ($updatePoi->rowCount() !== 1) {
                    throw new RuntimeException("Unable to update received quantity for '{$item['item_name']}'.");
                }

                pi_record_stock_movement(
                    $pdo,
                    (int)$item['inventory_item_id'],
                    'purchase_received',
                    (float)$item['quantity'],
                    0.000,
                    "PO Delivery Received ({$po['po_number']})",
                    $receiptReference,
                    $poId,
                    $receiptId,
                    $actor,
                    $group['remarks'] !== '' ? $group['remarks'] : null,
                    null,
                    (float)$item['unit_cost'],
                    (float)$item['total_cost']
                );
                if ((float)$item['total_cost'] > 0) {
                    pi_update_item_cost_average(
                        $pdo,
                        (int)$item['inventory_item_id'],
                        (float)$item['quantity'],
                        (float)$item['total_cost'],
                        (string)$group['supplier_name']
                    );
                } else {
                    $pdo->prepare("
                        UPDATE inventory_items
                        SET last_purchased_date=CURDATE(),
                            last_purchased_supplier=COALESCE(?,last_purchased_supplier),
                            updated_at=NOW()
                        WHERE id=?
                    ")->execute([$group['supplier_name'], $item['inventory_item_id']]);
                }
            }

            if ((float)$group['total_cost'] > 0) {
                $receiptDate = substr((string)$group['receipt_date'], 0, 10);
                $journalEntryId = gl_create_source_draft(
                    $pdo,
                    'stock_receipts',
                    $receiptId,
                    $receiptDate,
                    "Goods Receipt {$receiptReference} · PO {$po['po_number']}",
                    $actorUser
                );
                gl_post_source_entry($pdo, $journalEntryId, $actorUser, false);
                $pdo->prepare('UPDATE stock_receipts SET journal_entry_id=? WHERE id=?')->execute([$journalEntryId, $receiptId]);
            }

            pi_audit($pdo, 'Goods Received', 'stock_receipts', $receiptId, [
                'po_number' => $po['po_number'],
                'receipt_reference' => $receiptReference,
                'supplier_name' => $group['supplier_name'],
                'invoice_number' => $group['invoice_number'],
                'items_count' => count($group['items']),
                'total_cost' => $group['total_cost'],
                'cost_status' => 'Valued',
            ]);
        }
        $poStatus = pi_update_po_status($pdo, $poId);
    } catch (Throwable $e) {
        foreach ($uploadedAttachments as $attachmentPath) {
            if (is_file($attachmentPath) && !unlink($attachmentPath)) {
                error_log('Unable to remove receipt attachment after failed receiving transaction: ' . $attachmentPath);
            }
        }
        throw $e;
    }

    return [
        'duplicate' => false,
        'receipt_references' => $references,
        'po_status' => $poStatus,
    ];
}

/**
 * Accepts: PDF, JPG, PNG, WEBP up to 5MB.
 * Returns relative path e.g. 'storage/invoices/...' or null if no file uploaded.
 */
function pi_handle_invoice_upload(string $fileInputName = 'invoice_file', string|int|null $fileIndex = null): ?string
{
    if (!isset($_FILES[$fileInputName]) || !is_array($_FILES[$fileInputName])) {
        return null;
    }
    $file = $_FILES[$fileInputName];
    if ($fileIndex !== null) {
        foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $key) {
            if (!isset($file[$key]) || !is_array($file[$key]) || !array_key_exists($fileIndex, $file[$key])) {
                return null;
            }
            $file[$key] = $file[$key][$fileIndex];
        }
    }
    if (isset($file['error']) && $file['error'] === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Failed to upload file. Upload error code: ' . $file['error']);
    }

    // Size check: max 5 MB
    if ($file['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('Uploaded invoice file cannot exceed 5 MB.');
    }

    // Extension check
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $allowedExts = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];
    if (!in_array($ext, $allowedExts, true)) {
        throw new RuntimeException('Invalid file format. Allowed formats: PDF, JPG, PNG, WEBP.');
    }

    // Content MIME check
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        $allowedMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($mime, $allowedMimes, true)) {
            throw new RuntimeException('Invalid file type detected.');
        }
    }

    $uploadDir = dirname(__DIR__) . '/storage/invoices';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $filename = 'inv_' . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $destination = $uploadDir . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new RuntimeException('Could not save uploaded invoice file.');
    }

    return 'storage/invoices/' . $filename;
}

function pi_resolve_invoice_attachment(string $relativePath): ?array
{
    if (preg_match('~\Astorage/invoices/([A-Za-z0-9._-]+)\z~', $relativePath, $matches) !== 1) {
        return null;
    }

    $filename = $matches[1];
    if ($filename === '.' || $filename === '..') {
        return null;
    }

    $directory = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'invoices');
    $path = $directory !== false
        ? realpath($directory . DIRECTORY_SEPARATOR . $filename)
        : false;
    if ($directory === false || $path === false || dirname($path) !== $directory || !is_file($path) || !is_readable($path)) {
        return null;
    }

    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $expectedMime = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ][$extension] ?? null;
    if ($expectedMime === null || !function_exists('finfo_open')) {
        return null;
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo === false) {
        return null;
    }
    $mime = finfo_file($finfo, $path);
    finfo_close($finfo);
    if ($mime !== $expectedMime) {
        return null;
    }

    return [
        'path' => $path,
        'mime' => $mime,
        'extension' => $extension,
        'size' => filesize($path),
    ];
}

/**
 * Generate next unique Guest Deposit Number (format: DEP-YYYY-XXXX)
 */
function gd_generate_deposit_number(PDO $pdo): string
{
    $year = date('Y');
    $prefix = "DEP-{$year}-";

    $stmt = $pdo->prepare("
        SELECT deposit_number
        FROM guest_deposits
        WHERE deposit_number LIKE :prefix
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([':prefix' => "{$prefix}%"]);
    $last = $stmt->fetchColumn();

    if ($last) {
        $num = (int) substr($last, strlen($prefix));
        $next = $num + 1;
    } else {
        $next = 1;
    }

    return sprintf("%s%04d", $prefix, $next);
}

/**
 * Re-calculate and update Purchase Order status based on received items
 * Rules:
 * - 'Pending': zero items have been received across all items
 * - 'Partially Received': at least one item has been received, but at least one other item remains pending
 * - 'Fully Received': all finite ordered quantities are received or cancelled
 * Closed, Cancelled, and Rejected orders are preserved.
 * Items with unspecified ordered quantities are complete after their first receipt or cancellation.
 */
function pi_update_po_status(PDO $pdo, int $poId): string
{
    // 1. Check current status
    $checkStmt = $pdo->prepare("SELECT status FROM purchase_orders WHERE id = ?");
    $checkStmt->execute([$poId]);
    $currentStatus = $checkStmt->fetchColumn();

    if (in_array($currentStatus, ['Cancelled', 'Closed', 'Completed', 'Rejected'], true)) {
        return $currentStatus;
    }

    // 2. Inspect all PO items for receiving fulfillment
    $stmt = $pdo->prepare("
        SELECT id, quantity_ordered, quantity_received, quantity_cancelled
        FROM purchase_order_items
        WHERE purchase_order_id = ?
    ");
    $stmt->execute([$poId]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($items)) {
        $newStatus = 'Pending';
        $update = $pdo->prepare("UPDATE purchase_orders SET status = ?, updated_at = NOW() WHERE id = ?");
        $update->execute([$newStatus, $poId]);
        return $newStatus;
    }

    $chkSri = $pdo->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled') THEN sri.quantity_received ELSE 0 END), 0) AS quantity_received,
            COALESCE(SUM(CASE WHEN sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled') THEN sri.quantity_accepted ELSE 0 END), 0) AS quantity_accepted,
            COUNT(sri.id) AS receipt_line_count
        FROM stock_receipt_items sri
        JOIN stock_receipts sr ON sr.id = sri.receipt_id
        WHERE sri.purchase_order_item_id = ?
    ");

    $allFulfilled = true;
    $hasReceived = false;

    foreach ($items as $it) {
        $chkSri->execute([(int)$it['id']]);
        $receiptTotals = $chkSri->fetch(PDO::FETCH_ASSOC) ?: [];
        $received = (int)($receiptTotals['receipt_line_count'] ?? 0) > 0
            ? max((float)($receiptTotals['quantity_received'] ?? 0), (float)($receiptTotals['quantity_accepted'] ?? 0))
            : (float)$it['quantity_received'];
        $hasReceived = $hasReceived || $received > 0.0001;

        $cancelled = (float) ($it['quantity_cancelled'] ?? 0);

        $ordered = $it['quantity_ordered'] !== null ? (float)$it['quantity_ordered'] : null;
        if ($ordered === null) {
            if ($received <= 0.0001 && $cancelled <= 0.0001) $allFulfilled = false;
            continue;
        }
        $remaining = max(0.0, $ordered - $received - $cancelled);
        if ($remaining > 0.0001) $allFulfilled = false;
    }

    if ($allFulfilled) {
        $newStatus = 'Fully Received';
    } elseif ($hasReceived) {
        $newStatus = 'Partially Received';
    } else {
        $newStatus = 'Pending';
    }

    $update = $pdo->prepare("UPDATE purchase_orders SET status = ?, updated_at = NOW() WHERE id = ?");
    $update->execute([$newStatus, $poId]);

    return $newStatus;
}

/** Total invoice settlement from receipt-group payments and recorded supplier payments. */
function pi_invoice_paid_total(PDO $pdo, int $invoiceId): float
{
    $stmt = $pdo->prepare("
        SELECT
            COALESCE((
                SELECT SUM(p.amount)
                FROM supplier_payments p
                WHERE p.invoice_id = i.id
            ), 0) +
            COALESCE((
                SELECT SUM(
                    CASE
                        WHEN receipt_totals.receipt_cost > 0 THEN
                            CASE
                                WHEN sr.payment_status = 'Paid' AND COALESCE(sr.amount_paid, 0) <= 0
                                    THEN receipt_totals.receipt_cost
                                ELSE LEAST(GREATEST(sr.amount_paid, 0), receipt_totals.receipt_cost)
                            END
                            * LEAST(GREATEST(sii.grni_cleared_amount, 0), receipt_totals.receipt_cost)
                            / receipt_totals.receipt_cost
                        ELSE 0
                    END
                )
                FROM supplier_invoice_items sii
                JOIN stock_receipt_items sri ON sri.id = sii.stock_receipt_item_id
                JOIN stock_receipts sr ON sr.id = sri.receipt_id
                LEFT JOIN (
                    SELECT receipt_id, SUM(COALESCE(total_cost, quantity_accepted * unit_cost, 0)) AS receipt_cost
                    FROM stock_receipt_items
                    GROUP BY receipt_id
                ) receipt_totals ON receipt_totals.receipt_id = sr.id
                WHERE sii.invoice_id = i.id
            ), 0) AS total_paid
        FROM supplier_invoices i
        WHERE i.id = ?
    ");
    $stmt->execute([$invoiceId]);
    return round((float)($stmt->fetchColumn() ?: 0), 2);
}

function pi_calculate_invoice_status(float $amount, float $paid): string
{
    if ($paid >= $amount - 0.009) {
        return 'Paid';
    }
    return $paid > 0.001 ? 'Partially Paid' : 'Unpaid';
}

function pi_update_invoice_status(PDO $pdo, int $invoiceId): string
{
    $stmt = $pdo->prepare('SELECT amount, status FROM supplier_invoices WHERE id = ?');
    $stmt->execute([$invoiceId]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$invoice) {
        return 'Unpaid';
    }

    if ((string)$invoice['status'] === 'Cancelled') {
        return 'Cancelled';
    }

    $amount = (float)$invoice['amount'];
    $paid = pi_invoice_paid_total($pdo, $invoiceId);
    $status = pi_calculate_invoice_status($amount, $paid);

    $update = $pdo->prepare("UPDATE supplier_invoices SET status = ?, updated_at = NOW() WHERE id = ?");
    $update->execute([$status, $invoiceId]);

    return $status;
}
