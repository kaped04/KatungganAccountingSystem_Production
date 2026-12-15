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
    $sql = "SELECT id, item_code, name, category, unit, reorder_level FROM inventory_items WHERE active = 1 AND LOWER(TRIM(name)) = LOWER(:name)";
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
        $cSql = "SELECT id, item_code, name FROM inventory_items WHERE item_code = :c";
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
    if ($actor === null) {
        $user = pi_current_user();
        $actor = "{$user['name']} [{$user['role']}]";
    }

    // 1. Calculate current balance before this movement
    $currentStock = pi_get_current_stock($pdo, $itemId);

    // 2. Validate that stock out does not exceed current stock unless an authorized adjustment
    if (in_array($movementType, ['Stock Out', 'stock_out'], true) && $qtyRemoved > $currentStock) {
        throw new RuntimeException("Insufficient stock. Requested to deduct " . pi_qty($qtyRemoved) . ", but only " . pi_qty($currentStock) . " is available in inventory.");
    }

    // 3. Resulting stock
    $resultingStock = $currentStock + $qtyAdded - $qtyRemoved;

    // 4. Resolve costs and glStatus if stock out
    if (in_array($movementType, ['Stock Out', 'stock_out'], true)) {
        if ($unitCost === null || $unitCost <= 0) {
            $unitCost = pi_get_item_cost($pdo, $itemId);
        }
        if ($totalCost === null || $totalCost <= 0) {
            $totalCost = round($qtyRemoved * $unitCost, 2);
        }
        if ($glStatus === 'Not Applicable') {
            $glStatus = 'Pending Classification';
        }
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

/**
 * Validate and securely store an uploaded invoice attachment.
 * Accepts: PDF, JPG, PNG, WEBP up to 5MB.
 * Returns relative path e.g. 'storage/invoices/...' or null if no file uploaded.
 */
function pi_handle_invoice_upload(string $fileInputName = 'invoice_file'): ?string
{
    if (!isset($_FILES[$fileInputName]) || !is_array($_FILES[$fileInputName])) {
        return null;
    }
    $file = $_FILES[$fileInputName];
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
 * - 'Received': every PO item has been received (or cancelled)
 * Closed, Cancelled, and Rejected orders are preserved.
 * Ordered quantities are reference only and do not restrict receiving completion.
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
        SELECT COALESCE(SUM(sri.quantity_received), 0)
        FROM stock_receipt_items sri
        JOIN stock_receipts sr ON sr.id = sri.receipt_id
        WHERE sri.purchase_order_item_id = ?
          AND (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled'))
    ");

    $fulfilledItemsCount = 0;
    $partiallyReceivedItemsCount = 0;
    $totalItemsCount = count($items);

    foreach ($items as $it) {
        $received = (float) $it['quantity_received'];
        if ($received <= 0.0001) {
            $chkSri->execute([(int)$it['id']]);
            $received = (float) $chkSri->fetchColumn();
        }

        $cancelled = (float) ($it['quantity_cancelled'] ?? 0);

        $ordered = $it['quantity_ordered'] !== null ? (float)$it['quantity_ordered'] : null;
        $fulfilled = $ordered === null
            ? ($received > 0.0001 || $cancelled > 0.0001)
            : ($received + $cancelled >= $ordered - 0.0001);
        if ($fulfilled) {
            $fulfilledItemsCount++;
        } elseif ($received > 0.0001 || $cancelled > 0.0001) {
            $partiallyReceivedItemsCount++;
        }
    }

    if ($fulfilledItemsCount === $totalItemsCount) {
        $newStatus = 'Received';
    } elseif ($fulfilledItemsCount > 0 || $partiallyReceivedItemsCount > 0) {
        $newStatus = 'Partially Received';
    } else {
        $newStatus = 'Pending';
    }

    $update = $pdo->prepare("UPDATE purchase_orders SET status = ?, updated_at = NOW() WHERE id = ?");
    $update->execute([$newStatus, $poId]);

    return $newStatus;
}

/**
 * Re-calculate and update Supplier Invoice status based on valid payments
 */
function pi_update_invoice_status(PDO $pdo, int $invoiceId): string
{
    $stmt = $pdo->prepare("
        SELECT 
            i.amount,
            COALESCE(SUM(p.amount), 0) AS total_paid
        FROM supplier_invoices i
        LEFT JOIN supplier_payments p ON p.invoice_id = i.id
        WHERE i.id = ?
        GROUP BY i.id
    ");
    $stmt->execute([$invoiceId]);
    $inv = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$inv) {
        return 'Unpaid';
    }

    $amount = (float) $inv['amount'];
    $paid = (float) $inv['total_paid'];

    $status = 'Unpaid';
    if ($paid >= $amount - 0.009) {
        $status = 'Paid';
    } elseif ($paid > 0.001) {
        $status = 'Partially Paid';
    }

    $update = $pdo->prepare("UPDATE supplier_invoices SET status = ?, updated_at = NOW() WHERE id = ?");
    $update->execute([$status, $invoiceId]);

    return $status;
}
