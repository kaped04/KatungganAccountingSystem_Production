<?php
/**
 * Katunggan Cove Resort Management & Accounting System
 * Module: Inventory Management
 */

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/inventory_catalog.php';
require_once __DIR__ . '/../app/inventory_import.php';

$authUser = auth_require_login($pdo);
auth_require_permission($pdo, 'Inventory', 'view');
$currentUser = pi_current_user();
$canManageInventoryCatalog = auth_user_can($pdo, 'Inventory', 'manage_catalog');
$canAddInventory = auth_user_can($pdo, 'Inventory', 'add');
$canEditInventory = auth_user_can($pdo, 'Inventory', 'edit');
$canEdit = $canEditInventory;
$canDeleteInventory = auth_user_can($pdo, 'Inventory', 'delete');
$canStockIn = auth_user_can($pdo, 'Inventory', 'stock_in');
$canStockOut = auth_user_can($pdo, 'Inventory', 'stock_out');
$inventoryExpenseCategories = $pdo->query("SELECT DISTINCT c.account_name
    FROM accounting_category_mappings m JOIN chart_of_accounts c ON c.id=m.account_id
    WHERE m.module_name='Expenses' AND m.is_active=1 AND c.is_active=1
      AND c.account_type='Expense' AND c.report_group=m.account_role AND m.account_role IN ('COS','OPEX')
    ORDER BY m.account_role,c.account_name")->fetchAll(PDO::FETCH_COLUMN);
$inventoryCategoryRows = $pdo->query('SELECT category_name,expense_category,is_active FROM inventory_categories ORDER BY is_active DESC,category_name')->fetchAll(PDO::FETCH_ASSOC);
$activeInventoryCategories = array_values(array_map(
    static fn(array $row): string => (string)$row['category_name'],
    array_filter($inventoryCategoryRows, static fn(array $row): bool => (int)$row['is_active'] === 1 && strcasecmp((string)$row['category_name'], 'Hardwares') !== 0)
));
$successMessage = '';
$errorMessage = '';
$deleteModalError = '';
$editFormOld = [];
$reopenEditModal = false;
$deleteFormOld = [];
$reopenDeleteModal = false;
$reopenImportModal = false;
$pendingImportPreview = null;
$pendingImportPreviewRows = [];
$pendingImportToken = '';
$pendingImportFileName = '';
$reopenImportPreviewModal = false;

// Flash message check
$flash = pi_get_flash();
if ($flash) {
    if ($flash['type'] === 'success') {
        $successMessage = $flash['message'];
    } else {
        $errorMessage = $flash['message'];
    }
}

$pendingImportRecord = $_SESSION['inventory_pending_import'] ?? null;
$requestedImportToken = is_string($_GET['import_preview'] ?? null)
    ? trim((string)$_GET['import_preview'])
    : '';
if (
    !is_array($pendingImportRecord)
    || !is_string($pendingImportRecord['token'] ?? null)
    || !is_array($pendingImportRecord['items'] ?? null)
    || !is_int($pendingImportRecord['created_at'] ?? null)
    || $pendingImportRecord['created_at'] < time() - 1800
) {
    unset($_SESSION['inventory_pending_import']);
    $pendingImportRecord = null;
}
if ($requestedImportToken !== '') {
    if (
        is_array($pendingImportRecord)
        && hash_equals((string)$pendingImportRecord['token'], $requestedImportToken)
    ) {
        $pendingImportPreview = $pendingImportRecord['items'];
        $pendingImportPreviewRows = is_array($pendingImportRecord['rows'] ?? null)
            ? $pendingImportRecord['rows']
            : array_map(static function ($item): array {
                return is_array($item)
                    ? $item + ['file_row' => null, 'status' => 'Ready', 'reason' => '']
                    : ['file_row' => null, 'status' => 'Rejected', 'reason' => 'Invalid preview row'];
            }, $pendingImportRecord['items']);
        $pendingImportToken = (string)$pendingImportRecord['token'];
        $pendingImportFileName = (string)($pendingImportRecord['file_name'] ?? '');
        $reopenImportPreviewModal = true;
    } else {
        $errorMessage = 'This import preview expired or is no longer available. Please choose the file again.';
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
        // 1. Get Item Details for Edit Modal
        if ($api === 'get_item') {
            $itemId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
            if (!$itemId) {
                echo json_encode(['error' => 'Invalid Item ID']);
                exit;
            }

            $stmt = $pdo->prepare("SELECT * FROM inventory_items WHERE id = ?");
            $stmt->execute([$itemId]);
            $item = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$item) {
                echo json_encode(['error' => 'Item not found']);
                exit;
            }

            // Check if item has historical movements/receipts
            $movCount = (int)$pdo->query("SELECT COUNT(*) FROM stock_movements WHERE inventory_item_id = {$itemId}")->fetchColumn();
            $item['movement_count'] = $movCount;

            echo json_encode(['item' => $item]);
            exit;
        }

        // 2. Real-time Duplicate & Variant Check (Section 3.1)
        if ($api === 'check_duplicate') {
            $name = trim($_GET['name'] ?? '');
            $code = trim($_GET['code'] ?? '');
            $excludeId = filter_input(INPUT_GET, 'exclude_id', FILTER_VALIDATE_INT);

            $result = pi_check_item_duplicate($pdo, $name, $code ?: null, $excludeId ?: null);
            echo json_encode($result);
            exit;
        }

        // 3. Get Item Purchase and Movement History
        if ($api === 'get_item_history') {
            $itemId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
            if (!$itemId) {
                echo json_encode(['error' => 'Invalid Item ID']);
                exit;
            }

            $itStmt = $pdo->prepare("SELECT * FROM inventory_items WHERE id = ?");
            $itStmt->execute([$itemId]);
            $item = $itStmt->fetch(PDO::FETCH_ASSOC);

            if (!$item) {
                echo json_encode(['error' => 'Item not found']);
                exit;
            }

            $item['current_stock'] = pi_get_current_stock($pdo, $itemId);

            // Purchase Price History (Section 9: unpriced costs handled gracefully as null)
            $purchasesStmt = $pdo->prepare("
                SELECT 
                    sr.receipt_date,
                    sr.id AS receipt_id,
                    sr.receipt_reference,
                    MAX(COALESCE(NULLIF(sri.supplier_name, ''), NULLIF(sr.supplier_name, ''), NULLIF(po.supplier_name, ''), '')) AS supplier_name,
                    MAX(po.po_number) AS po_number,
                    SUM(sri.quantity_accepted) AS quantity_received,
                    CASE
                        WHEN SUM(CASE WHEN sri.total_cost IS NOT NULL OR sri.unit_cost IS NOT NULL THEN sri.quantity_accepted ELSE 0 END) > 0
                        THEN SUM(CASE
                            WHEN sri.total_cost IS NOT NULL THEN sri.total_cost
                            WHEN sri.unit_cost IS NOT NULL THEN sri.quantity_accepted * sri.unit_cost
                            ELSE 0
                        END) / SUM(CASE WHEN sri.total_cost IS NOT NULL OR sri.unit_cost IS NOT NULL THEN sri.quantity_accepted ELSE 0 END)
                        ELSE NULL
                    END AS unit_cost,
                    CASE
                        WHEN SUM(CASE WHEN sri.total_cost IS NOT NULL OR sri.unit_cost IS NOT NULL THEN 1 ELSE 0 END) > 0
                        THEN SUM(CASE
                            WHEN sri.total_cost IS NOT NULL THEN sri.total_cost
                            WHEN sri.unit_cost IS NOT NULL THEN sri.quantity_accepted * sri.unit_cost
                            ELSE 0
                        END)
                        ELSE NULL
                    END AS total_cost,
                    MAX(sr.received_by) AS received_by
                FROM stock_receipt_items sri
                JOIN stock_receipts sr ON sr.id = sri.receipt_id
                JOIN purchase_orders po ON po.id = sr.purchase_order_id
                WHERE sri.inventory_item_id = ?
                    AND COALESCE(sri.quantity_accepted, 0) > 0
                    AND (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled'))
                    AND (sri.approval_status IS NULL OR sri.approval_status <> 'Rejected')
                GROUP BY sr.id, sr.receipt_date, sr.receipt_reference
                ORDER BY sr.receipt_date DESC, sr.id DESC
            ");
            $purchasesStmt->execute([$itemId]);
            $purchases = $purchasesStmt->fetchAll(PDO::FETCH_ASSOC);

            // Movement Logs (Previous Qty -> New Qty)
            $movStmt = $pdo->prepare("
                SELECT 
                    sm.id,
                    sm.movement_date,
                    sm.movement_type,
                    sm.quantity_added,
                    sm.quantity_removed,
                    sm.previous_balance,
                    sm.resulting_balance,
                    sm.unit_cost,
                    sm.total_cost,
                    sm.department,
                    sm.reason,
                    sm.reference_no,
                    sm.created_by,
                    sm.remarks,
                    sm.receipt_id,
                    COALESCE(
                        (SELECT MAX(NULLIF(sri.supplier_name, ''))
                         FROM stock_receipt_items sri
                         WHERE sri.receipt_id = sm.receipt_id
                           AND sri.inventory_item_id = sm.inventory_item_id),
                        (SELECT NULLIF(sr.supplier_name, '')
                         FROM stock_receipts sr
                         WHERE sr.id = sm.receipt_id),
                        (SELECT NULLIF(po.supplier_name, '')
                         FROM stock_receipts sr
                         JOIN purchase_orders po ON po.id = sr.purchase_order_id
                         WHERE sr.id = sm.receipt_id),
                        ''
                    ) AS supplier_name
                FROM stock_movements sm
                WHERE sm.inventory_item_id = ?
                ORDER BY sm.movement_date DESC, sm.id DESC
            ");
            $movStmt->execute([$itemId]);
            $movements = $movStmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'item' => $item,
                'purchases' => $purchases,
                'movements' => $movements
            ]);
            exit;
        }

        // All-item movement report; only reads the existing movement and accepted receipt records.
        if ($api === 'get_transaction_report') {
            $fromDate = trim((string)($_GET['from'] ?? ''));
            $toDate = trim((string)($_GET['to'] ?? ''));
            $isValidReportDate = static function (string $value): bool {
                if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $value)) return false;
                $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                return $parsed !== false && $parsed->format('Y-m-d') === $value;
            };
            if (($fromDate !== '' && !$isValidReportDate($fromDate)) || ($toDate !== '' && !$isValidReportDate($toDate))) {
                http_response_code(400);
                echo json_encode(['error' => 'Choose valid transaction dates.']);
                exit;
            }
            if ($fromDate !== '' && $toDate !== '' && $toDate < $fromDate) {
                http_response_code(400);
                echo json_encode(['error' => 'The end date must be on or after the start date.']);
                exit;
            }
            if ($fromDate === '' || $toDate === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Choose both dates for the report period.']);
                exit;
            }

            $movementDateFilters = [];
            $receiptDateFilters = [];
            $movementParams = [];
            $receiptParams = [];
            if ($fromDate !== '') {
                $movementDateFilters[] = 'sm.movement_date >= ?';
                $receiptDateFilters[] = 'sr.receipt_date >= ?';
                $movementParams[] = $fromDate . ' 00:00:00';
                $receiptParams[] = $fromDate . ' 00:00:00';
            }
            if ($toDate !== '') {
                $movementDateFilters[] = 'sm.movement_date < DATE_ADD(?, INTERVAL 1 DAY)';
                $receiptDateFilters[] = 'sr.receipt_date < DATE_ADD(?, INTERVAL 1 DAY)';
                $movementParams[] = $toDate;
                $receiptParams[] = $toDate;
            }
            $movementWhere = $movementDateFilters ? ' AND ' . implode(' AND ', $movementDateFilters) : '';
            $receiptWhere = $receiptDateFilters ? ' AND ' . implode(' AND ', $receiptDateFilters) : '';
            $transactionSql = "
                SELECT sm.id, ii.id AS inventory_item_id, ii.name AS item_name, ii.unit,
                       sm.movement_date, sm.movement_type, sm.quantity_added, sm.quantity_removed,
                       COALESCE(NULLIF(sm.created_by, ''), NULLIF(sr.received_by, '')) AS processed_by
                FROM stock_movements sm
                JOIN inventory_items ii ON ii.id = sm.inventory_item_id
                LEFT JOIN stock_receipts sr ON sr.id = sm.receipt_id
                WHERE 1 = 1 {$movementWhere}
                UNION ALL
                SELECT sri.id, ii.id AS inventory_item_id, ii.name AS item_name, ii.unit,
                       sr.receipt_date AS movement_date, 'purchase_received' AS movement_type,
                       SUM(sri.quantity_accepted) AS quantity_added, 0.000 AS quantity_removed,
                       sr.received_by AS processed_by
                FROM stock_receipt_items sri
                JOIN stock_receipts sr ON sr.id = sri.receipt_id
                JOIN inventory_items ii ON ii.id = sri.inventory_item_id
                WHERE COALESCE(sri.quantity_accepted, 0) > 0
                  AND (sr.approval_status IS NULL OR sr.approval_status NOT IN ('Rejected', 'Cancelled'))
                  AND (sri.approval_status IS NULL OR sri.approval_status <> 'Rejected')
                  AND NOT EXISTS (
                      SELECT 1 FROM stock_movements existing_movement
                      WHERE existing_movement.receipt_id = sri.receipt_id
                        AND existing_movement.inventory_item_id = sri.inventory_item_id
                  )
                  {$receiptWhere}
                GROUP BY sr.id, sri.inventory_item_id, sri.id, sr.receipt_date,
                         ii.id, ii.name, ii.unit, sr.received_by
                ORDER BY movement_date DESC, id DESC, item_name ASC
            ";
            $transactionStatement = $pdo->prepare($transactionSql);
            $transactionStatement->execute(array_merge($movementParams, $receiptParams));
            echo json_encode(['rows' => $transactionStatement->fetchAll(PDO::FETCH_ASSOC)]);
            exit;
        }

        // 4. Inventory Report / Stock Sheet
        if ($api === 'get_report') {
            $category = trim($_GET['category'] ?? '');
            $status = trim($_GET['status'] ?? '');

            $query = "
                SELECT 
                    ii.id,
                    ii.item_code,
                    ii.name,
                    ii.category,
                    ii.unit,
                    ii.reorder_level,
                    ii.last_purchased_date,
                    ii.last_purchased_supplier,
                    ii.last_purchased_cost,
                    COALESCE(SUM(
                        CASE 
                            WHEN sm.movement_type IN ('Opening Stock', 'Stock In', 'Purchase Receipt', 'purchase_received', 'Positive Adjustment', 'Correction: Stock In') THEN sm.quantity_added
                            WHEN sm.movement_type IN ('Stock Out', 'stock_out', 'Negative Adjustment', 'Correction: Stock Out') THEN -sm.quantity_removed
                            WHEN sm.movement_type = 'Reversal' THEN (sm.quantity_added - sm.quantity_removed)
                            ELSE 0
                        END
                    ), 0.000) AS current_stock
                FROM inventory_items ii
                LEFT JOIN stock_movements sm ON sm.inventory_item_id = ii.id
                WHERE ii.active = 1
            ";

            $p = [];
            if ($category !== '') {
                $query .= " AND ii.category = :cat";
                $p[':cat'] = $category;
            }

            $query .= " GROUP BY ii.id ORDER BY ii.name ASC";
            $stmt = $pdo->prepare($query);
            $stmt->execute($p);
            $allRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $filtered = [];
            foreach ($allRows as $r) {
                $stock = (float) $r['current_stock'];
                $minStock = (float) $r['reorder_level'];

                $st = 'In Stock';
                if ($stock <= 0.0001) $st = 'Out of Stock';
                elseif ($stock <= $minStock) $st = 'Low Stock';

                $r['stock_status'] = $st;

                if ($status !== '' && $st !== $status) continue;
                $filtered[] = $r;
            }

            echo json_encode(['rows' => $filtered]);
            exit;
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
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

    pi_verify_csrf();
    $action = trim($_POST['action'] ?? '');

    $requiredPermission = [
        'add_item' => 'add',
        'preview_import_items' => 'add',
        'confirm_import_items' => 'add',
        'cancel_import_items' => 'view',
        'edit_item' => 'edit',
        'stock_out' => 'stock_out',
        'classify_stock_out' => 'edit',
    ][$action] ?? null;
    $isInventoryCategoryAction = in_array($action, ['save_inventory_category'], true);

    if (in_array($action, ['delete_item', 'bulk_delete_items'], true) && !$canDeleteInventory) {
        if ($isAjax) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'You do not have permission to delete inventory items.']);
            exit;
        }
        http_response_code(403);
        exit('You do not have permission to delete inventory items.');
    }
    if ($requiredPermission === null && !$isInventoryCategoryAction && !in_array($action, ['delete_item', 'bulk_delete_items'], true)) {
        if ($isAjax) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Unsupported inventory action.']);
            exit;
        }
        http_response_code(400);
        exit('Unsupported inventory action.');
    }
    if (!in_array($action, ['delete_item', 'bulk_delete_items'], true)) {
        auth_require_permission($pdo, 'Inventory', $isInventoryCategoryAction ? 'manage_catalog' : $requiredPermission);
    }

    try {
        if ($action === 'save_inventory_category') {
            if (!$canManageInventoryCatalog) throw new RuntimeException('Inventory catalog permission is required to assign category expense mappings.');
            $categoryName = trim((string)($_POST['category_name'] ?? ''));
            $expenseCategory = trim((string)($_POST['expense_category'] ?? ''));
            if ($categoryName === '' || mb_strlen($categoryName, 'UTF-8') > 100) {
                throw new RuntimeException('Enter an inventory category name of 1 to 100 characters.');
            }
            if (strcasecmp($categoryName, 'Hardwares') === 0) {
                throw new RuntimeException('Hardwares is retired and cannot be used for new inventory categories.');
            }
            if (!in_array($expenseCategory, array_map('strval', $inventoryExpenseCategories), true)) {
                throw new RuntimeException('Choose an active Cost of Services or Operating Expenses category.');
            }
            $pdo->beginTransaction();
            $beforeStmt = $pdo->prepare('SELECT expense_category,is_active FROM inventory_categories WHERE category_name=? FOR UPDATE');
            $beforeStmt->execute([$categoryName]);
            $before = $beforeStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $saveCategory = $pdo->prepare('INSERT INTO inventory_categories(category_name,expense_category,is_active) VALUES(?,?,1)
                ON DUPLICATE KEY UPDATE expense_category=VALUES(expense_category),is_active=1');
            $saveCategory->execute([$categoryName, $expenseCategory]);
            if (function_exists('pi_audit')) pi_audit($pdo, $before ? 'Update Inventory Category Expense Mapping' : 'Add Inventory Category', 'inventory_categories', null, [
                'category_name' => $categoryName,
                'before' => $before,
                'after' => ['expense_category' => $expenseCategory, 'is_active' => 1],
            ]);
            $pdo->commit();
            pi_set_flash('success', 'Inventory category mapping saved. New Goods Receipts will use ' . $expenseCategory . '.');
            header('Location: inventory.php');
            exit;
        }

        // ==========================================
        // 0. IMPORT INVENTORY ITEMS FROM CSV / XLSX
        // ==========================================
        if ($action === 'preview_import_items') {
            if (!isset($_FILES['inventory_file']) || !is_array($_FILES['inventory_file'])) {
                throw new RuntimeException('Choose a CSV or .xlsx inventory file to import.');
            }
            $upload = $_FILES['inventory_file'];
            if ((int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new RuntimeException('The inventory file upload failed. Please choose the file again.');
            }
            if ((int)($upload['size'] ?? 0) <= 0 || (int)$upload['size'] > 10000000) {
                throw new RuntimeException('The inventory file must be smaller than 10 MB.');
            }
            $extension = strtolower(pathinfo((string)($upload['name'] ?? ''), PATHINFO_EXTENSION));
            $rows = pi_inventory_import_rows((string)$upload['tmp_name'], $extension);
            if (count($rows) < 2) {
                throw new RuntimeException('The inventory file must include a header row and at least one product.');
            }

            $normalizeHeader = static function ($header): string {
                $header = preg_replace('/^\xEF\xBB\xBF/', '', trim((string)$header));
                return strtolower((string)preg_replace('/[^a-z0-9]/i', '', $header));
            };
            $headerAliases = [
                'name' => ['productname', 'itemname', 'name'],
                'item_code' => ['itemcode', 'sku', 'code'],
                'category' => ['category'],
                'unit' => ['unit', 'unitofmeasure'],
                'initial_quantity' => ['initialquantity', 'openingquantity', 'openingstock', 'quantity'],
                'reorder_level' => ['minimumstocklevel', 'minimumstock', 'reorderlevel'],
            ];
            $headerIndexes = [];
            foreach ($rows[0] as $index => $header) {
                $normalized = $normalizeHeader($header);
                foreach ($headerAliases as $field => $aliases) {
                    if (in_array($normalized, $aliases, true) && !array_key_exists($field, $headerIndexes)) {
                        $headerIndexes[$field] = (int)$index;
                    }
                }
            }
            if (!array_key_exists('name', $headerIndexes)) {
                throw new RuntimeException('The file must include a Product Name column.');
            }

            $validCategories = $activeInventoryCategories;
            $newCodeNumber = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM inventory_items")->fetchColumn();
            $previewItems = [];
            $previewRows = [];
            $rejectedRows = [];
            $seenNames = [];
            $seenCodes = [];
            $nameCheck = $pdo->prepare('SELECT 1 FROM inventory_items WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1');
            $codeCheck = $pdo->prepare('SELECT 1 FROM inventory_items WHERE LOWER(TRIM(item_code)) = LOWER(?) LIMIT 1');
            foreach (array_slice($rows, 1) as $rowIndex => $row) {
                $values = [];
                foreach ($headerIndexes as $field => $columnIndex) {
                    $values[$field] = trim((string)($row[$columnIndex] ?? ''));
                }
                if (!$values || count(array_filter($values, static fn($value): bool => $value !== '')) === 0) {
                    continue;
                }

                $fileRowNumber = $rowIndex + 2;
                $name = trim($values['name'] ?? '');
                $code = trim($values['item_code'] ?? '');
                $category = trim($values['category'] ?? 'Food & Kitchen Ingredients');
                $unitRaw = trim($values['unit'] ?? 'kg');
                $initialQtyRaw = trim($values['initial_quantity'] ?? '0');
                $reorderLevelRaw = trim($values['reorder_level'] ?? '0');
                $row = [
                    'file_row' => $fileRowNumber,
                    'item_code' => $code,
                    'name' => $name,
                    'category' => $category,
                    'unit' => $unitRaw,
                    'initial_quantity' => $initialQtyRaw,
                    'reorder_level' => $reorderLevelRaw,
                ];
                try {
                    if ($name === '') {
                        throw new RuntimeException('Product Name is required.');
                    }
                    if (mb_strlen($name, 'UTF-8') > 180) {
                        throw new RuntimeException('Product Name exceeds 180 characters.');
                    }
                    if ($category === '') {
                        $category = 'Food & Kitchen Ingredients';
                    }
                    if (!in_array($category, $validCategories, true)) {
                        throw new RuntimeException("Unknown category '{$category}'.");
                    }
                    if (mb_strlen($code, 'UTF-8') > 60 || mb_strlen($category, 'UTF-8') > 100) {
                        throw new RuntimeException('Item Code or Category is too long.');
                    }
                    if (strcasecmp($unitRaw, 'other') === 0) {
                        throw new RuntimeException("Enter the actual unit (for example, bundle) instead of 'Other'.");
                    }
                    $unit = pi_normalize_unit($unitRaw !== '' ? $unitRaw : 'kg');
                    if (mb_strlen($unit, 'UTF-8') > 40) {
                        throw new RuntimeException('Unit exceeds 40 characters.');
                    }

                    $initialQty = is_numeric($initialQtyRaw) ? (float)$initialQtyRaw : -1;
                    $reorderLevel = is_numeric($reorderLevelRaw) ? (float)$reorderLevelRaw : -1;
                    foreach (['Initial Quantity' => $initialQty, 'Minimum Stock Level' => $reorderLevel] as $label => $quantity) {
                        if (!is_finite($quantity) || $quantity < 0 || $quantity > 99999999999.999 || abs($quantity - round($quantity, 3)) > 0.000001) {
                            throw new RuntimeException("{$label} must be a non-negative number with up to 3 decimal places.");
                        }
                    }
                    if ($initialQty > 0.0001 && !$canStockIn) {
                        throw new RuntimeException('Stock-in permission is required for an opening quantity.');
                    }

                    $nameKey = mb_strtolower(trim($name), 'UTF-8');
                    $duplicateReasons = [];
                    if (isset($seenNames[$nameKey])) {
                        $duplicateReasons[] = 'Duplicate item name within this file.';
                    } else {
                        $nameCheck->execute([$name]);
                        if ($nameCheck->fetchColumn() !== false) {
                            $duplicateReasons[] = 'An item with this exact name already exists, including inactive items.';
                        }
                    }
                    if ($code === '') {
                        do {
                            $code = sprintf('INV-%04d', $newCodeNumber++);
                            $codeKey = mb_strtolower(trim($code), 'UTF-8');
                            $codeCheck->execute([$code]);
                        } while (isset($seenCodes[$codeKey]) || $codeCheck->fetchColumn() !== false);
                    } else {
                        $codeKey = mb_strtolower(trim($code), 'UTF-8');
                        if (isset($seenCodes[$codeKey])) {
                            $duplicateReasons[] = 'Duplicate item code/SKU within this file.';
                        } else {
                            $codeCheck->execute([$code]);
                            if ($codeCheck->fetchColumn() !== false) {
                                $duplicateReasons[] = 'This item code/SKU already exists.';
                            }
                        }
                    }
                    if ($duplicateReasons) {
                        throw new RuntimeException(implode(' ', $duplicateReasons));
                    }

                    $row['item_code'] = $code;
                    $row['name'] = $name;
                    $row['category'] = $category;
                    $row['unit'] = $unit;
                    $row['initial_quantity'] = $initialQty;
                    $row['reorder_level'] = $reorderLevel;
                    $row['status'] = 'Ready';
                    $row['reason'] = '';
                    $previewItems[] = $row;
                    $previewRows[] = $row;
                    $seenNames[$nameKey] = true;
                    $seenCodes[$codeKey] = true;
                    continue;
                } catch (RuntimeException | InvalidArgumentException $rowError) {
                    $row['status'] = 'Rejected';
                    $row['reason'] = $rowError->getMessage();
                    $previewRows[] = $row;
                    $rejectedRows[] = $row;
                    continue;
                }
            }

            if (!$previewRows) {
                throw new RuntimeException('The inventory file contains no product rows to import.');
            }
            $pendingImportToken = bin2hex(random_bytes(32));
            $_SESSION['inventory_pending_import'] = [
                'token' => $pendingImportToken,
                'created_at' => time(),
                'file_name' => basename((string)($upload['name'] ?? 'inventory file')),
                'items' => $previewItems,
                'rows' => $previewRows,
                'rejected' => $rejectedRows,
            ];
            header('Location: inventory.php?import_preview=' . rawurlencode($pendingImportToken));
            exit;
        }

        if ($action === 'cancel_import_items') {
            $postedToken = is_string($_POST['import_token'] ?? null) ? (string)$_POST['import_token'] : '';
            $pendingRecord = $_SESSION['inventory_pending_import'] ?? null;
            if (
                !is_array($pendingRecord)
                || !is_string($pendingRecord['token'] ?? null)
                || !hash_equals((string)$pendingRecord['token'], $postedToken)
                || !is_int($pendingRecord['created_at'] ?? null)
                || $pendingRecord['created_at'] < time() - 1800
            ) {
                throw new RuntimeException('This import preview expired or is no longer available. No items were added.');
            }
            unset($_SESSION['inventory_pending_import']);
            pi_set_flash('success', 'Import cancelled. No inventory items were added.');
            header('Location: inventory.php');
            exit;
        }

        if ($action === 'confirm_import_items') {
            $postedToken = is_string($_POST['import_token'] ?? null) ? (string)$_POST['import_token'] : '';
            $pendingRecord = $_SESSION['inventory_pending_import'] ?? null;
            if (
                !is_array($pendingRecord)
                || !is_string($pendingRecord['token'] ?? null)
                || !hash_equals((string)$pendingRecord['token'], $postedToken)
                || !is_array($pendingRecord['items'] ?? null)
                || !is_int($pendingRecord['created_at'] ?? null)
                || $pendingRecord['created_at'] < time() - 1800
            ) {
                throw new RuntimeException('This import preview expired or is no longer available. Please choose the file again.');
            }
            $itemsToImport = $pendingRecord['items'];
            if (count($itemsToImport) > 5000) {
                throw new RuntimeException('The import preview is invalid. Please choose the file again.');
            }
            if (!$itemsToImport) {
                throw new RuntimeException('There are no valid rows to import. Review the rejected rows and cancel this preview.');
            }

            $pdo->beginTransaction();
            $insertItem = $pdo->prepare("
                INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, remarks, created_at)
                VALUES (:code, :name, :category, :unit, :reorder_level, 1, :remarks, NOW())
            ");
            $nameCheck = $pdo->prepare('SELECT 1 FROM inventory_items WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1');
            $codeCheck = $pdo->prepare('SELECT 1 FROM inventory_items WHERE LOWER(TRIM(item_code)) = LOWER(?) LIMIT 1');
            $seenNames = [];
            $seenCodes = [];
            $importConflicts = [];
            $importCount = 0;
            foreach ($itemsToImport as $item) {
                if (!is_array($item)) {
                    throw new RuntimeException('The import preview is invalid. Please choose the file again.');
                }
                $name = trim((string)($item['name'] ?? ''));
                $code = trim((string)($item['item_code'] ?? ''));
                $category = trim((string)($item['category'] ?? ''));
                $unit = trim((string)($item['unit'] ?? ''));
                $initialQty = filter_var($item['initial_quantity'] ?? null, FILTER_VALIDATE_FLOAT);
                $reorderLevel = filter_var($item['reorder_level'] ?? null, FILTER_VALIDATE_FLOAT);
                if (
                    $name === '' || $code === '' || $category === '' || $unit === ''
                    || $initialQty === false || $reorderLevel === false
                    || !is_finite((float)$initialQty) || !is_finite((float)$reorderLevel)
                    || (float)$initialQty < 0 || (float)$reorderLevel < 0
                ) {
                    throw new RuntimeException('The import preview contains invalid item details. No items were added.');
                }
                if ((float)$initialQty > 0.0001 && !$canStockIn) {
                    throw new RuntimeException('Stock-in permission is required for items with opening quantities. No items were added.');
                }
                $nameKey = mb_strtolower(trim($name), 'UTF-8');
                $codeKey = mb_strtolower(trim($code), 'UTF-8');
                $fileRow = (int)($item['file_row'] ?? 0);
                if (isset($seenNames[$nameKey]) || isset($seenCodes[$codeKey])) {
                    $importConflicts[] = [
                        'row' => $fileRow,
                        'reason' => 'Duplicate name or item code/SKU within the preview.',
                    ];
                    continue;
                }
                $nameCheck->execute([$name]);
                $nameExists = $nameCheck->fetchColumn() !== false;
                $codeCheck->execute([$code]);
                $codeExists = $codeCheck->fetchColumn() !== false;
                if ($nameExists || $codeExists) {
                    $reasons = [];
                    if ($nameExists) $reasons[] = 'Exact item name already exists';
                    if ($codeExists) $reasons[] = 'Item code/SKU already exists';
                    $importConflicts[] = ['row' => $fileRow, 'reason' => implode(' and ', $reasons)];
                    continue;
                }
                $seenNames[$nameKey] = true;
                $seenCodes[$codeKey] = true;

                $insertItem->execute([
                    ':code' => $code,
                    ':name' => $name,
                    ':category' => $category,
                    ':unit' => $unit,
                    ':reorder_level' => (float)$reorderLevel,
                    ':remarks' => null,
                ]);
                $newItemId = (int)$pdo->lastInsertId();
                if ((float)$initialQty > 0.0001) {
                    pi_record_stock_movement(
                        $pdo,
                        $newItemId,
                        'Opening Stock',
                        (float)$initialQty,
                        0.000,
                        'Bulk Inventory Import Opening Balance',
                        $code,
                        null,
                        null,
                        $currentUser['name'],
                        'Initial catalog import'
                    );
                }
                pi_audit($pdo, 'Add Inventory Item (Bulk Import)', 'inventory_items', $newItemId, [
                    'name' => $name,
                    'code' => $code,
                    'initial_qty' => (float)$initialQty,
                    'file_row' => $fileRow,
                ]);
                $importCount++;
            }
            if ($importCount === 0) {
                throw new RuntimeException('No rows were imported because all previously valid rows now conflict with existing inventory items.');
            }
            $pdo->commit();
            unset($_SESSION['inventory_pending_import']);
            $previewRejected = is_array($pendingRecord['rejected'] ?? null) ? $pendingRecord['rejected'] : [];
            $skippedCount = count($previewRejected) + count($importConflicts);
            $successMessage = "{$importCount} inventory item" . ($importCount === 1 ? '' : 's') . ' imported successfully.';
            if ($skippedCount > 0) {
                $successMessage .= " {$skippedCount} row" . ($skippedCount === 1 ? ' was' : 's were') . ' skipped because of validation or duplicate conflicts.';
            }
            if ($importConflicts) {
                $conflictSummary = array_map(
                    static fn(array $conflict): string => 'row ' . $conflict['row'] . ': ' . $conflict['reason'],
                    $importConflicts
                );
                $successMessage .= ' ' . implode('; ', $conflictSummary) . '.';
            }
            pi_set_flash('success', $successMessage);
            header('Location: inventory.php');
            exit;
        }

        // ==========================================
        // 0. BULK DELETE / DEACTIVATE SELECTED ITEMS
        // ==========================================
        if ($action === 'bulk_delete_items') {
            $rawIds = $_POST['item_ids'] ?? [];
            if ((!is_array($rawIds) || !$rawIds) && isset($_POST['item_id'])) {
                $rawIds = [$_POST['item_id']];
            }
            if (!is_array($rawIds) || !$rawIds) {
                throw new RuntimeException('Select at least one inventory item.');
            }
            if (count($rawIds) > 500) {
                throw new RuntimeException('Select no more than 500 inventory items at a time.');
            }
            $itemIds = [];
            foreach ($rawIds as $rawId) {
                if (!is_scalar($rawId)) {
                    throw new RuntimeException('One or more selected inventory items are invalid.');
                }
                $validId = filter_var((string)$rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($validId === false) {
                    throw new RuntimeException('One or more selected inventory items are invalid.');
                }
                $itemIds[] = (int)$validId;
            }

            $pdo->beginTransaction();
            $removalResult = pi_delete_or_deactivate_inventory_items($pdo, $itemIds);
            foreach ($removalResult['deleted'] as $item) {
                pi_audit($pdo, 'Delete Inventory Item', 'inventory_items', (int)$item['id'], [
                    'item_code' => $item['item_code'],
                    'name' => $item['name'],
                    'bulk_action' => true,
                ]);
            }
            foreach ($removalResult['deactivated'] as $item) {
                pi_audit($pdo, 'Deactivate Inventory Item', 'inventory_items', (int)$item['id'], [
                    'item_code' => $item['item_code'],
                    'name' => $item['name'],
                    'reason' => 'Historical records preserved during bulk removal',
                ]);
            }
            $pdo->commit();

            $deletedCount = count($removalResult['deleted']);
            $deactivatedCount = count($removalResult['deactivated']);
            $successMsg = "{$deletedCount} item" . ($deletedCount === 1 ? '' : 's') . ' permanently deleted; '
                . "{$deactivatedCount} item" . ($deactivatedCount === 1 ? '' : 's') . ' with history deactivated.';
            pi_set_flash('success', $successMsg);
            if ($isAjax) {
                echo json_encode([
                    'success' => true,
                    'message' => $successMsg,
                    'deleted_count' => $deletedCount,
                    'deactivated_count' => $deactivatedCount,
                ]);
                exit;
            }
            header('Location: inventory.php');
            exit;
        }

        // ==========================================
        // 1. ADD NEW INVENTORY ITEM
        // ==========================================
        if ($action === 'add_item') {
            $name = trim($_POST['name'] ?? '');
            $code = trim($_POST['item_code'] ?? '');
            $category = trim($_POST['category'] ?? 'Food & Kitchen Ingredients');
            $unitRaw = trim($_POST['unit'] ?? 'kg');
            $customUnit = trim($_POST['custom_unit'] ?? '');
            $unit = pi_normalize_unit($unitRaw, $customUnit);
            $initialQtyRaw = trim((string)($_POST['initial_quantity'] ?? '0'));
            $reorderLevelRaw = trim((string)($_POST['reorder_level'] ?? '0'));
            $initialQty = is_numeric($initialQtyRaw) ? (float)$initialQtyRaw : -1;
            $reorderLevel = is_numeric($reorderLevelRaw) ? (float)$reorderLevelRaw : -1;
            $remarks = trim($_POST['remarks'] ?? '');

            if ($name === '') {
                throw new RuntimeException('Product Name is required.');
            }
            if (mb_strlen($name, 'UTF-8') > 180) {
                throw new RuntimeException('Product Name cannot exceed 180 characters.');
            }

            if (!is_finite($reorderLevel) || $reorderLevel < 0) {
                throw new RuntimeException('Minimum Stock Level must be a valid non-negative number.');
            }

            if (!is_finite($initialQty) || $initialQty < 0) {
                throw new RuntimeException('Initial Quantity must be a valid non-negative number.');
            }
            if ($initialQty > 0.0001 && !$canStockIn) {
                throw new RuntimeException('You need stock-in permission to set an opening stock quantity.');
            }

            if ($code === '') {
                $nextNum = (int) $pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM inventory_items")->fetchColumn();
                $code = sprintf("INV-%04d", $nextNum);
            }

            $pdo->beginTransaction();
            $categoryCheck = $pdo->prepare('SELECT 1 FROM inventory_categories WHERE category_name=? AND is_active=1 FOR UPDATE');
            $categoryCheck->execute([$category]);
            if (!$categoryCheck->fetchColumn()) throw new RuntimeException('Choose an active Inventory Category. Hardwares and other retired categories cannot be assigned to new items.');
            $dup = pi_check_item_duplicate($pdo, $name, $code ?: null);
            if ($dup['code_match']) {
                throw new RuntimeException("Item Code '{$code}' already exists. Please choose a unique SKU/Code.");
            }
            if ($dup['exact']) {
                throw new RuntimeException("An item with the exact name '{$name}' already exists in inventory (Code: {$dup['exact']['item_code']}, Unit: {$dup['exact']['unit']}). Names remain reserved while an item is inactive.");
            }

            $ins = $pdo->prepare("
                INSERT INTO inventory_items (item_code, name, category, unit, reorder_level, active, remarks, created_at)
                VALUES (:code, :name, :cat, :unit, :reorder, 1, :remarks, NOW())
            ");
            $ins->execute([
                ':code' => $code,
                ':name' => $name,
                ':cat' => $category,
                ':unit' => $unit,
                ':reorder' => $reorderLevel,
                ':remarks' => $remarks !== '' ? $remarks : null
            ]);
            $newItemId = (int) $pdo->lastInsertId();

            // Record initial opening stock as an auditable movement
            if ($initialQty > 0.0001) {
                pi_record_stock_movement(
                    $pdo,
                    $newItemId,
                    'Opening Stock',
                    $initialQty,
                    0.000,
                    'Beginning Balance Initialization',
                    $code,
                    null,
                    null,
                    $currentUser['name'],
                    'Initial catalog entry'
                );
            }

            pi_audit($pdo, 'Add Inventory Item', 'inventory_items', $newItemId, ['name' => $name, 'code' => $code, 'initial_qty' => $initialQty]);

            $pdo->commit();
            pi_set_flash('success', "Item '{$name}' registered successfully in inventory catalog.");
            header('Location: inventory.php');
            exit;
        }

        // ==========================================
        // 2. EDIT INVENTORY ITEM
        // ==========================================
        if ($action === 'edit_item') {
            $itemId = filter_input(INPUT_POST, 'item_id', FILTER_VALIDATE_INT);
            if (!$itemId || $itemId < 1) {
                throw new RuntimeException('Invalid item ID.');
            }

            $pdo->beginTransaction();
            $curStmt = $pdo->prepare('SELECT item_code, name, category, unit, reorder_level, active, remarks FROM inventory_items WHERE id = ? FOR UPDATE');
            $curStmt->execute([$itemId]);
            $curr = $curStmt->fetch(PDO::FETCH_ASSOC);
            if (!$curr) {
                throw new RuntimeException('Item not found.');
            }

            $nameInput = $_POST['name'] ?? null;
            $categoryInput = $_POST['category'] ?? null;
            $unitInput = $_POST['unit'] ?? null;
            $customUnitInput = $_POST['custom_unit'] ?? null;
            $activeInput = $_POST['active'] ?? null;
            if (!$canManageInventoryCatalog && array_key_exists('name', $_POST) && (!is_string($nameInput) || trim($nameInput) !== (string)$curr['name'])) {
                throw new RuntimeException('You do not have permission to change an item name.');
            }
            if (!$canManageInventoryCatalog) {
                if (
                    (array_key_exists('category', $_POST) && (!is_string($categoryInput) || trim($categoryInput) !== (string)$curr['category']))
                    || (
                        (array_key_exists('unit', $_POST) || array_key_exists('custom_unit', $_POST))
                        && pi_normalize_unit(
                            is_string($unitInput) ? trim($unitInput) : '',
                            is_string($customUnitInput) ? trim($customUnitInput) : ''
                        ) !== (string)$curr['unit']
                    )
                    || (array_key_exists('active', $_POST) && (!is_string($activeInput) || $activeInput !== (string)$curr['active']))
                ) {
                    throw new RuntimeException('You do not have permission to change an item category, unit, or catalog status.');
                }
            }

            $name = $canManageInventoryCatalog && is_string($nameInput) ? trim($nameInput) : (string)$curr['name'];
            $category = $canManageInventoryCatalog && is_string($categoryInput) ? trim($categoryInput) : (string)$curr['category'];
            if ($canManageInventoryCatalog && $category !== (string)$curr['category']) {
                $categoryCheck = $pdo->prepare('SELECT 1 FROM inventory_categories WHERE category_name=? AND is_active=1 FOR UPDATE');
                $categoryCheck->execute([$category]);
                if (!$categoryCheck->fetchColumn()) throw new RuntimeException('Choose an active Inventory Category. Retired categories cannot be newly assigned.');
            }
            $unitRaw = is_string($unitInput) ? trim($unitInput) : '';
            $customUnit = is_string($customUnitInput) ? trim($customUnitInput) : '';
            $unit = $canManageInventoryCatalog ? pi_normalize_unit($unitRaw, $customUnit) : (string)$curr['unit'];
            $reorderInput = $_POST['reorder_level'] ?? '';
            $reorderRaw = is_string($reorderInput) ? trim($reorderInput) : '';
            $reorderLevel = (float)$reorderRaw;
            $activeRaw = is_string($activeInput) ? $activeInput : '';
            $active = $canManageInventoryCatalog ? (int)$activeRaw : (int)$curr['active'];
            $remarksInput = $_POST['remarks'] ?? '';
            $remarks = is_string($remarksInput) ? trim($remarksInput) : '';

            if ($name === '') {
                throw new RuntimeException('Product Name is required.');
            }
            if (mb_strlen($name, 'UTF-8') > 180) {
                throw new RuntimeException('Product Name cannot exceed 180 characters.');
            }
            if ($category === '') {
                throw new RuntimeException('Category is required.');
            }
            if ($reorderRaw === '' || !is_numeric($reorderRaw) || !is_finite($reorderLevel) || $reorderLevel < 0) {
                throw new RuntimeException('Minimum Stock Level must be a valid non-negative number.');
            }
            if ($canManageInventoryCatalog && !in_array($activeRaw, ['0', '1'], true)) {
                throw new RuntimeException('Please choose a valid catalog status.');
            }

            if ($canManageInventoryCatalog) {
                $dup = pi_check_item_duplicate($pdo, $name, null, $itemId);
                if ($dup['exact']) {
                    throw new RuntimeException("Another item with the name '{$name}' already exists in inventory (Code: {$dup['exact']['item_code']}). Names remain reserved while an item is inactive.");
                }
            }
            if ($canManageInventoryCatalog) {
                if ($curr['unit'] !== $unit && pi_inventory_item_has_history($pdo, $itemId)) {
                    throw new RuntimeException('The unit of measure cannot be changed after this item has stock or transaction history. Use a controlled inventory conversion instead.');
                }
            }

            if ($canManageInventoryCatalog) {
                $upd = $pdo->prepare("
                    UPDATE inventory_items
                    SET name = :name, category = :cat, unit = :unit, reorder_level = :reorder, active = :active, remarks = :remarks, updated_at = NOW()
                    WHERE id = :id
                ");
                $upd->execute([
                    ':name' => $name,
                    ':cat' => $category,
                    ':unit' => $unit,
                    ':reorder' => $reorderLevel,
                    ':active' => $active,
                    ':remarks' => $remarks !== '' ? $remarks : null,
                    ':id' => $itemId
                ]);
            } else {
                $upd = $pdo->prepare("
                    UPDATE inventory_items
                    SET reorder_level = :reorder, remarks = :remarks, updated_at = NOW()
                    WHERE id = :id
                ");
                $upd->execute([
                    ':reorder' => $reorderLevel,
                    ':remarks' => $remarks !== '' ? $remarks : null,
                    ':id' => $itemId
                ]);
            }

            if ($curr['unit'] !== $unit) {
                pi_audit($pdo, 'Unit of Measure Changed', 'inventory_items', $itemId, [
                    'old_unit' => $curr['unit'],
                    'new_unit' => $unit
                ]);
            }

            pi_audit($pdo, 'Edit Inventory Item', 'inventory_items', $itemId, [
                'before' => [
                    'name' => $curr['name'],
                    'category' => $curr['category'],
                    'unit' => $curr['unit'],
                    'reorder_level' => (float)$curr['reorder_level'],
                    'active' => (int)$curr['active'],
                    'remarks' => $curr['remarks'],
                ],
                'after' => [
                    'name' => $name,
                    'category' => $category,
                    'unit' => $unit,
                    'active' => $active,
                    'reorder_level' => $reorderLevel,
                    'remarks' => $remarks !== '' ? $remarks : null,
                ],
            ]);

            $pdo->commit();
            pi_set_flash('success', "Item '{$name}' updated successfully.");
            header('Location: inventory.php');
            exit;
        }

        // ==========================================
        // DELETE INVENTORY ITEM (AUTHORIZED INVENTORY ROLES)
        // ==========================================
        if ($action === 'delete_item') {
            $rawItemId = $_POST['item_id'] ?? null;
            $itemId = filter_var($rawItemId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($itemId === false || $itemId === null) {
                throw new RuntimeException('Invalid inventory item ID. Please select an item and try again.');
            }

            $pdo->beginTransaction();
            $itemStmt = $pdo->prepare('SELECT id, item_code, name FROM inventory_items WHERE id = ? FOR UPDATE');
            $itemStmt->execute([$itemId]);
            $item = $itemStmt->fetch(PDO::FETCH_ASSOC);
            if (!$item) {
                throw new RuntimeException('This inventory item no longer exists. Refresh the list and try again.');
            }

            if (pi_inventory_item_has_history($pdo, (int)$itemId)) {
                throw new RuntimeException('This item cannot be deleted because it has existing stock, issue, correction, receipt, or purchase history. Mark it inactive instead.');
            }

            $deleteStmt = $pdo->prepare('DELETE FROM inventory_items WHERE id = ?');
            $deleteStmt->execute([$itemId]);
            if ($deleteStmt->rowCount() !== 1) {
                throw new RuntimeException('The inventory item was not deleted. Please refresh the list and try again.');
            }

            pi_audit($pdo, 'Delete Inventory Item', 'inventory_items', (int)$itemId, [
                'item_code' => $item['item_code'],
                'name' => $item['name'],
            ]);
            $pdo->commit();
            $successMsg = "Inventory item '{$item['name']}' was permanently deleted.";
            pi_set_flash('success', $successMsg);
            if ($isAjax) {
                echo json_encode([
                    'success' => true,
                    'message' => $successMsg,
                    'item_id' => $itemId,
                ]);
                exit;
            }
            header('Location: inventory.php');
            exit;
        }

        // ==========================================
        // 3. MANUAL STOCK OUT (Inventory movement only)
        // ==========================================
        if ($action === 'stock_out') {
            $itemId = filter_input(INPUT_POST, 'item_id', FILTER_VALIDATE_INT);
            $qtyRaw = trim((string)($_POST['quantity'] ?? ''));
            $qty = is_numeric($qtyRaw) ? (float)$qtyRaw : -1;
            $reason = 'Manual Stock Out';
            $department = trim($_POST['department'] ?? 'Kitchen');
            if ($department === 'Others') {
                $customDept = trim($_POST['custom_department'] ?? '');
                $department = $customDept !== '' ? 'Others: ' . $customDept : 'Others';
            }
            $remarks = trim($_POST['remarks'] ?? '');

            if (!$itemId || $itemId < 1) {
                throw new RuntimeException('Please select an inventory item.');
            }

            if (!is_finite($qty) || $qty <= 0) {
                throw new RuntimeException('Quantity to Deduct must be greater than zero.');
            }

            $pdo->beginTransaction();

            $itStmt = $pdo->prepare("SELECT name, unit FROM inventory_items WHERE id = ? FOR UPDATE");
            $itStmt->execute([$itemId]);
            $item = $itStmt->fetch();
            if (!$item) throw new RuntimeException('Item not found.');

            $available = pi_get_current_stock($pdo, $itemId);
            if ($qty > $available) {
                throw new RuntimeException("Cannot deduct " . pi_qty($qty, $item['unit']) . ". Only " . pi_qty($available, $item['unit']) . " is available in current on-hand stock.");
            }

            // Valuation: Moving weighted average unit cost
            $unitCost = pi_get_item_cost($pdo, $itemId);
            $totalCost = ($unitCost > 0) ? round($qty * $unitCost, 2) : 0.00;

            pi_record_stock_movement(
                $pdo,
                $itemId,
                'stock_out',
                0.000,
                $qty,
                $reason,
                null,
                null,
                null,
                $currentUser['name'] . ' [' . $currentUser['role'] . ']',
                $remarks !== '' ? $remarks : null,
                $department,
                $unitCost,
                $totalCost,
                'Exempt'
            );

            $pdo->commit();

            $qtyFormatted = pi_qty($qty, $item['unit']);

            $msg = "Stock Out Successfully Recorded\n"
                 . "• Item: {$item['name']}\n"
                 . "• Quantity Deducted: {$qtyFormatted}\n"
                 . "• Department: {$department}";

            pi_set_flash('success', $msg);
            header('Location: inventory.php');
            exit;
        }

        // ==========================================
        // 5. CLASSIFY STOCK OUT (Legacy compatibility stub)
        // ==========================================
        if ($action === 'classify_stock_out') {
            pi_set_flash('info', 'Stock-out transactions are recorded in Inventory only and are not posted to Journal Entries.');
            header('Location: inventory.php');
            exit;
        }

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $isFkError = ($action === 'delete_item' && $e instanceof PDOException && (string)$e->getCode() === '23000');
        $errorMessage = $isFkError
            ? 'This item cannot be deleted because it has existing inventory or purchase records. Consider marking it inactive instead.'
            : $e->getMessage();

        if (in_array($action, ['delete_item', 'bulk_delete_items'], true)) {
            $deleteModalError = $errorMessage;
            if ($isAjax) {
                http_response_code(400);
                echo json_encode([
                    'success' => false,
                    'error' => $deleteModalError,
                ]);
                exit;
            }
            $postedIds = $_POST['item_ids'] ?? (isset($_POST['item_id']) ? [$_POST['item_id']] : []);
            if (is_array($postedIds)) {
                foreach ($postedIds as $postedId) {
                    $validId = is_scalar($postedId) ? filter_var((string)$postedId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
                    if ($validId !== false) {
                        $deleteFormOld['item_ids'][] = (string)$validId;
                    }
                }
            }
            if (count($deleteFormOld['item_ids'] ?? []) === 1) {
                $deleteFormOld['item_id'] = $deleteFormOld['item_ids'][0];
                $failedItemStmt = $pdo->prepare('SELECT item_code, name FROM inventory_items WHERE id = ?');
                $failedItemStmt->execute([(int)$deleteFormOld['item_id']]);
                $failedItem = $failedItemStmt->fetch(PDO::FETCH_ASSOC);
                if ($failedItem) {
                    $deleteFormOld['item_code'] = (string)($failedItem['item_code'] ?? '');
                    $deleteFormOld['item_name'] = (string)$failedItem['name'];
                }
            }
            $reopenDeleteModal = true;
        } elseif ($action === 'preview_import_items') {
            $reopenImportModal = true;
        } elseif ($action === 'confirm_import_items' && $pendingImportPreview !== null) {
            $reopenImportPreviewModal = true;
        } elseif ($action === 'edit_item') {
            foreach (['item_id', 'name', 'item_code', 'category', 'unit', 'custom_unit', 'reorder_level', 'active', 'remarks'] as $field) {
                if (isset($_POST[$field]) && is_scalar($_POST[$field])) {
                    $editFormOld[$field] = (string)$_POST[$field];
                }
            }
            $reopenEditModal = true;
        }
    }
}

/*
|--------------------------------------------------------------------------
| QUERY INVENTORY CATALOG WITH PAGINATION (Section 3)
|--------------------------------------------------------------------------
*/
$search = trim($_GET['search'] ?? '');
$filterCategory = trim($_GET['category'] ?? '');
$filterStatus = trim($_GET['status'] ?? 'All');
$filterActive = trim($_GET['active_filter'] ?? '1'); // '1' = Active, '0' = Inactive, 'All' = All

$categoriesList = $activeInventoryCategories;

$query = "
    SELECT 
        ii.id,
        ii.item_code,
        ii.name,
        ii.category,
        ii.unit,
        ii.reorder_level,
        ii.created_at,
        ii.active,
        ii.last_purchased_date,
        ii.last_purchased_supplier,
        ii.last_purchased_cost,
        COALESCE(SUM(
            CASE 
                WHEN sm.movement_type IN ('Opening Stock', 'Stock In', 'Purchase Receipt', 'purchase_received', 'Positive Adjustment', 'Correction: Stock In') THEN sm.quantity_added
                WHEN sm.movement_type IN ('Stock Out', 'stock_out', 'Negative Adjustment', 'Correction: Stock Out') THEN -sm.quantity_removed
                WHEN sm.movement_type = 'Reversal' THEN (sm.quantity_added - sm.quantity_removed)
                ELSE 0
            END
        ), 0.000) AS current_stock
    FROM inventory_items ii
    LEFT JOIN stock_movements sm ON sm.inventory_item_id = ii.id
    WHERE 1=1
";

$params = [];

if ($filterActive !== 'All' && $filterActive !== '') {
    $query .= " AND ii.active = :act";
    $params[':act'] = (int)$filterActive;
}

if ($search !== '') {
    $query .= " AND (LOWER(ii.name) LIKE LOWER(:name_search) OR LOWER(ii.item_code) LIKE LOWER(:code_search))";
    $params[':name_search'] = "%{$search}%";
    $params[':code_search'] = "%{$search}%";
}

if ($filterCategory !== '' && $filterCategory !== 'All') {
    $query .= " AND ii.category = :cat";
    $params[':cat'] = $filterCategory;
}

$sort = $_GET['sort'] ?? 'recent_activity';
switch ($sort) {
    case 'name_asc':
        $orderBy = "ii.name ASC, ii.id ASC";
        break;
    case 'name_desc':
        $orderBy = "ii.name DESC, ii.id DESC";
        break;
    case 'newest':
        $orderBy = "ii.created_at DESC, ii.id DESC";
        break;
    case 'oldest':
        $orderBy = "ii.created_at ASC, ii.id ASC";
        break;
    case 'recent_activity':
    default:
        $sort = 'recent_activity';
        $orderBy = "COALESCE(MAX(sm.created_at), ii.created_at) DESC, ii.id DESC";
        break;
}
$query .= " GROUP BY ii.id ORDER BY {$orderBy}";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$allCatalog = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (($_GET['export'] ?? '') === 'excel') {
    $exportStmt = $pdo->query("
        SELECT ii.item_code, ii.name, ii.category, ii.unit, ii.reorder_level, ii.active,
            COALESCE(SUM(
                CASE
                    WHEN sm.movement_type IN ('Opening Stock', 'Stock In', 'Purchase Receipt', 'purchase_received', 'Positive Adjustment', 'Correction: Stock In') THEN sm.quantity_added
                    WHEN sm.movement_type IN ('Stock Out', 'stock_out', 'Negative Adjustment', 'Correction: Stock Out') THEN -sm.quantity_removed
                    WHEN sm.movement_type = 'Reversal' THEN (sm.quantity_added - sm.quantity_removed)
                    ELSE 0
                END
            ), 0.000) AS current_stock
        FROM inventory_items ii
        LEFT JOIN stock_movements sm ON sm.inventory_item_id = ii.id
        GROUP BY ii.id
        ORDER BY ii.name ASC
    ");
    $exportRows = $exportStmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="inventory_items_' . date('Y-m-d') . '.csv"');
    echo "\xEF\xBB\xBF";
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Item Code', 'Product Name', 'Category', 'Unit', 'Current Stock', 'Minimum Stock Level', 'Stock Status', 'Catalog Status']);
    foreach ($exportRows as $row) {
        $stock = (float)$row['current_stock'];
        $minimum = (float)$row['reorder_level'];
        $status = $stock <= 0.0001 ? 'Out of Stock' : ($stock <= $minimum ? 'Low Stock' : 'In Stock');
        fputcsv($output, [
            $row['item_code'], $row['name'], $row['category'], $row['unit'],
            number_format($stock, 3, '.', ''), number_format($minimum, 3, '.', ''),
            $status, (int)$row['active'] === 1 ? 'Active' : 'Inactive'
        ]);
    }
    fclose($output);
    exit;
}

// Inventory summary metrics always represent the full active catalog.
$inventoryMetrics = pi_inventory_metrics($pdo);
$totalTrackedSKUs = $inventoryMetrics['total_tracked'];
$metricLowStock = $inventoryMetrics['low_stock'];
$metricOutOfStock = $inventoryMetrics['out_of_stock'];

// Apply stock-status filtering only to the displayed catalog.
$displayCatalog = [];

foreach ($allCatalog as $item) {
    $stock = (float) $item['current_stock'];
    $reorder = (float) $item['reorder_level'];

    if ($stock <= 0.0001) {
        $status = 'Out of Stock';
    } elseif ($stock <= $reorder) {
        $status = 'Low Stock';
    } else {
        $status = 'In Stock';
    }

    $item['stock_status'] = $status;

    if ($filterStatus !== 'All' && $filterStatus !== '' && $status !== $filterStatus) {
        continue;
    }

    $displayCatalog[] = $item;
}

// Pagination setup, applied after search, category, and stock-status filters.
$totalFilteredCount = count($displayCatalog);
$perPageChoice = strtolower(trim((string)($_GET['per_page'] ?? '25')));
if (!in_array($perPageChoice, ['10', '25', '50', '100', 'all'], true)) {
    $perPageChoice = '25';
}
$perPage = $perPageChoice === 'all' ? max(1, $totalFilteredCount) : (int)$perPageChoice;
$page = max(1, (int)($_GET['page'] ?? 1));
$totalPages = max(1, (int)ceil($totalFilteredCount / $perPage));
if ($page > $totalPages) $page = $totalPages;
$offset = ($page - 1) * $perPage;
$displayStart = $totalFilteredCount > 0 ? $offset + 1 : 0;
$displayEnd = min($offset + $perPage, $totalFilteredCount);

$pageCatalog = array_slice($displayCatalog, $offset, $perPage);
$inventorySelectionScope = hash('sha256', json_encode([
    (int)$currentUser['id'],
    $search,
    $filterCategory,
    $filterStatus,
    $filterActive,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$filteredSelectionItems = array_map(
    static fn(array $item): array => [
        'id' => (int)$item['id'],
        'name' => (string)$item['name'],
        'code' => (string)$item['item_code'],
    ],
    $displayCatalog
);

// Helper for pagination links
function getPaginationUrl(int $targetPage): string {
    $q = $_GET;
    $q['page'] = $targetPage;
    return 'inventory.php?' . http_build_query($q);
}
$editOldUnitRaw = trim((string)($editFormOld['unit'] ?? ''));
$editStandardUnits = pi_standard_units();
$editOldUnitChoice = ($editOldUnitRaw !== '' && $editOldUnitRaw !== 'other' && array_key_exists($editOldUnitRaw, $editStandardUnits))
    ? $editOldUnitRaw
    : ($reopenEditModal ? 'other' : 'kg');
$editOldCustomUnit = $editOldUnitChoice === 'other'
    ? (string)($editFormOld['custom_unit'] ?? ($editOldUnitRaw === 'other' ? '' : $editOldUnitRaw))
    : '';

$expenseAccounts = [];
if ($canEditInventory && auth_user_can($pdo, 'Chart of Accounts', 'view')) {
    $expenseAccounts = $pdo->query("
        SELECT id, account_code, account_name, account_type 
        FROM chart_of_accounts 
        WHERE is_active = 1 AND account_type IN ('EXPENSE', 'COST_OF_SALES')
        ORDER BY account_code ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= app_page_title($pdo, 'Inventory Management') ?></title>
    <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">
    <link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>">
    <link rel="stylesheet" href="css/collections.css?v=<?= filemtime(__DIR__ . '/css/collections.css') ?>">
    <link rel="stylesheet" href="css/purchases.css?v=<?= filemtime(__DIR__ . '/css/purchases.css') ?>">
    <link rel="stylesheet" href="css/inventory.css?v=<?= filemtime(__DIR__ . '/css/inventory.css') ?>">
</head>
<body class="inventory-page">

<div class="page-layout">
    <?php require_once __DIR__ . '/../app/sidebar.php'; ?>

    <main class="main-content">
        <?php require __DIR__ . '/../app/header.php'; ?>
        <div class="print-header" style="display: none;">
            <div class="print-brand">
                <h2><?= htmlspecialchars(mb_strtoupper(app_general_setting($pdo, 'business_name'), 'UTF-8'), ENT_QUOTES, 'UTF-8') ?></h2>
                <?php if (($businessContactLine = app_business_contact_line($pdo)) !== ''): ?><p><?= $businessContactLine ?></p><?php endif; ?>
                <h1>Inventory Stock Sheet &amp; Count Report</h1>
                <p>Stock-On-Hand, Par Levels, Last Purchased Cost &amp; Reorder Status</p>
            </div>
            <div class="print-meta">
                <div>System: <strong><?= htmlspecialchars(app_general_setting($pdo, 'system_name'), ENT_QUOTES, 'UTF-8') ?></strong></div>
            </div>
        </div>
        <header class="page-header">
            <div>
                <h1 class="page-title">Inventory Management</h1>
                <p class="page-description">Food ingredients, beverages, housekeeping supplies, and operational amenities with stock audit tracking.</p>
            </div>
            <div class="header-actions">
                <?php if ($canAddInventory): ?>
                    <button type="button" class="btn btn-primary" id="openAddItemModal">+ Add Item</button>
                <?php endif; ?>
                <?php if ($canAddInventory): ?>
                    <button type="button" class="btn btn-secondary" data-open-modal="importInventoryModal">Import Items</button>
                <?php endif; ?>
                <button type="button" class="btn btn-secondary" data-open-modal="inventoryReportsModal">
                    Reports
                </button>
            </div>
        </header>

        <?php if ($successMessage !== ''): ?>
            <div class="purchase-toast purchase-toast-success" role="status" data-auto-dismiss>
                <span><?= nl2br(pi_h($successMessage)) ?></span>
                <button type="button" class="purchase-toast-close" aria-label="Dismiss notification">&times;</button>
            </div>
        <?php endif; ?>
        <?php if ($errorMessage !== '' && !$reopenDeleteModal && !$reopenImportPreviewModal): ?>
            <div class="purchase-toast purchase-toast-error" role="alert" data-auto-dismiss>
                <span class="validation-note"><?= pi_h($errorMessage) ?></span>
                <button type="button" class="purchase-toast-close" aria-label="Dismiss notification">&times;</button>
            </div>
        <?php endif; ?>

        <!-- Summary Metrics -->
        <div class="summary-grid">
            <div class="summary-card">
                <div class="summary-label">Total Items</div>
                <div class="summary-value"><?= number_format($totalTrackedSKUs) ?></div>
            </div>
            <div class="summary-card">
                <div class="summary-label">Low Stock Alert</div>
                <div class="summary-value"><?= number_format($metricLowStock) ?></div>
            </div>
            <div class="summary-card">
                <div class="summary-label">Out of Stock</div>
                <div class="summary-value"><?= number_format($metricOutOfStock) ?></div>
            </div>
        </div>

        <!-- Search & Filter Controls -->
        <section class="panel">
            <form method="GET" action="inventory.php" class="filters">
                <input type="hidden" name="per_page" value="<?= pi_h($perPageChoice) ?>">
                <input type="hidden" name="active_filter" value="<?= pi_h($filterActive) ?>">
                <input type="hidden" name="page" value="1">
                <div class="filter-field search-field">
                    <label for="invSearch">Search Item Name or Code</label>
                    <div class="search-input">
                        <svg class="search-icon" aria-hidden="true" viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                        <input type="text" id="invSearch" name="search" value="<?= pi_h($search) ?>" placeholder="e.g. Sprite Bottle, Prawns, or INV-0001..." autocomplete="off">
                    </div>
                </div>

                <div class="filter-field">
                    <label for="invCategory">Category</label>
                    <select id="invCategory" name="category" onchange="this.form.requestSubmit()">
                        <option value="All">All Categories</option>
                        <?php foreach ($categoriesList as $cat): ?>
                            <option value="<?= pi_h($cat) ?>" <?= $filterCategory === $cat ? 'selected' : '' ?>>
                                <?= pi_h($cat) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-field">
                    <label for="invStatus">Stock Status</label>
                    <select id="invStatus" name="status" onchange="this.form.requestSubmit()">
                        <option value="All" <?= $filterStatus === 'All' ? 'selected' : '' ?>>All Status</option>
                        <option value="In Stock" <?= $filterStatus === 'In Stock' ? 'selected' : '' ?>>In Stock</option>
                        <option value="Low Stock" <?= $filterStatus === 'Low Stock' ? 'selected' : '' ?>>Low Stock</option>
                        <option value="Out of Stock" <?= $filterStatus === 'Out of Stock' ? 'selected' : '' ?>>Out of Stock</option>
                    </select>
                </div>

                <div class="filter-field">
                    <label for="invSort">Sort By</label>
                    <select id="invSort" name="sort" onchange="this.form.requestSubmit()">
                        <option value="recent_activity" <?= ($sort === 'recent_activity') ? 'selected' : '' ?>>Recent Stock Activity</option>
                        <option value="name_asc" <?= ($sort === 'name_asc') ? 'selected' : '' ?>>Name: A &mdash; Z ↑</option>
                        <option value="name_desc" <?= ($sort === 'name_desc') ? 'selected' : '' ?>>Name: Z &mdash; A ↓</option>
                        <option value="newest" <?= ($sort === 'newest') ? 'selected' : '' ?>>Date Added: Newest to Oldest ↓</option>
                        <option value="oldest" <?= ($sort === 'oldest') ? 'selected' : '' ?>>Date Added: Oldest to Newest ↑</option>
                    </select>
                </div>

                <div class="inventory-filter-actions">
                    <?php if ($canEditInventory || $canDeleteInventory): ?>
                        <button type="button" class="btn btn-primary inventory-icon-action" id="btnStartInventoryEdit" title="Edit Item" aria-label="Edit Item">Edit</button>
                    <?php endif; ?>
                    <a href="inventory.php?export=excel" class="btn btn-secondary inventory-download-btn" title="Download" aria-label="Download">
                        <svg aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5M12 15V3"/></svg>
                    </a>
                </div>
            </form>

            <!-- Catalog Table -->
            <?php if ($canEditInventory || $canDeleteInventory): ?>
                <div class="inventory-table-toolbar" id="inventoryTableToolbar" hidden>
                    <span class="inventory-selection-feedback" id="inventorySelectionFeedback" role="status" aria-live="polite"></span>
                    <?php if ($canDeleteInventory): ?><button type="button" class="btn btn-danger" id="btnDeleteSelectedItem" disabled <?= ($reopenEditModal || $reopenDeleteModal) ? '' : 'hidden' ?>>Delete Selected</button><?php endif; ?>
                    <button type="button" class="btn btn-secondary" id="btnCancelSelectedItems" <?= ($reopenEditModal || $reopenDeleteModal) ? '' : 'hidden' ?>>Cancel</button>
                </div>
            <?php endif; ?>
            <div class="table-wrap inventory-table-wrap">
                <table class="data-table inventory-catalog-table <?= ($canEditInventory || $canDeleteInventory) ? 'inventory-has-selection' : '' ?>" id="inventoryTable"
                    data-selection-storage-key="inventory-selection-<?= (int)$currentUser['id'] ?>-<?= $inventorySelectionScope ?>"
                    data-filtered-items="<?= pi_h(json_encode($filteredSelectionItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>"
                    data-selection-mode="<?= ($reopenEditModal || $reopenDeleteModal) ? 'true' : 'false' ?>">
                    <thead>
                        <tr>
                            <?php if ($canEditInventory || $canDeleteInventory): ?><th class="inventory-select-column action-column" scope="col"><input type="checkbox" id="selectVisibleInventoryItems" aria-label="Select all matching inventory items across all pages"></th><?php endif; ?>
                            <th class="col-item-name">Item Name</th>
                            <th class="col-category">Category</th>
                            <th class="numeric col-stock">Current Stock</th>
                            <th class="col-stock-status">Status</th>
                            <th class="action-column col-actions" scope="col">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($pageCatalog)): ?>
                            <tr>
                                <td colspan="<?= ($canEditInventory || $canDeleteInventory) ? 6 : 5 ?>" class="empty-state">
                                    No matching items found.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($pageCatalog as $it): ?>
                                <?php
                                $stockPill = 'status-in-stock';
                                if ($it['stock_status'] === 'Low Stock') $stockPill = 'status-low-stock';
                                elseif ($it['stock_status'] === 'Out of Stock') $stockPill = 'status-out-of-stock';
                                ?>
                                <tr class="inventory-item-row <?= (int)$it['active'] === 0 ? 'row-inactive' : ($it['stock_status'] === 'Low Stock' ? 'row-low-stock' : '') ?>" data-item-id="<?= (int)$it['id'] ?>" data-item-code="<?= pi_h($it['item_code']) ?>" data-item-name="<?= pi_h($it['name']) ?>">
                                    <?php if ($canEditInventory || $canDeleteInventory): ?>
                                        <td class="inventory-select-column action-column"><input type="checkbox" class="inventory-row-select" value="<?= (int)$it['id'] ?>" aria-label="Select <?= pi_h($it['name']) ?>" <?= (($reopenEditModal && ($editFormOld['item_id'] ?? '') === (string)$it['id']) || ($reopenDeleteModal && (in_array((string)$it['id'], $deleteFormOld['item_ids'] ?? [], true) || ($deleteFormOld['item_id'] ?? '') === (string)$it['id']))) ? 'checked' : '' ?>></td>
                                    <?php endif; ?>
                                    <td class="col-item-name">
                                        <button type="button" class="link-btn open-history-btn item-name-link" data-item-id="<?= (int) $it['id'] ?>">
                                            <?= pi_h($it['name']) ?>
                                        </button>
                                    </td>
                                    <td class="col-category"><span class="category-tag"><?= pi_h($it['category']) ?></span></td>
                                    <td class="numeric col-stock"><?= pi_qty($it['current_stock'], $it['unit']) ?></td>
                                    <td class="col-stock-status"><span class="stock-status-badge <?= $stockPill ?>">
                                        <?= pi_h($it['stock_status']) ?>
                                    </span></td>
                                    <td class="table-actions action-column col-actions">
                                        <div class="inventory-row-actions">
                                            <button type="button" aria-label="More actions" aria-haspopup="menu" aria-expanded="false" class="h-8 w-8 flex items-center justify-center rounded-md text-slate-500 hover:bg-slate-100 hover:text-slate-900 transition inventory-action-trigger">
                                                <svg aria-hidden="true" class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24"><circle cx="12" cy="5" r="1.75"/><circle cx="12" cy="12" r="1.75"/><circle cx="12" cy="19" r="1.75"/></svg>
                                            </button>
                                            <div class="hidden absolute right-0 mt-1.5 w-36 bg-white border border-slate-200 rounded-lg shadow-lg py-1 z-30 inventory-row-action-menu" role="menu" aria-label="Inventory item actions">
                                                <?php if ($canDeleteInventory): ?>
                                                    <button type="button" role="menuitem" data-inventory-menu-action="delete" data-item-id="<?= (int)$it['id'] ?>" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium transition text-red-600 hover:bg-red-50">Delete</button>
                                                <?php endif; ?>
                                                <?php if ($canStockOut): ?>
                                                    <button type="button" role="menuitem" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium transition text-amber-700 hover:bg-amber-50 open-shift-modal-btn quick-out-btn" data-item-id="<?= (int)$it['id'] ?>" data-item-name="<?= pi_h($it['name']) ?>" data-unit="<?= pi_h($it['unit']) ?>" data-stock="<?= (float)$it['current_stock'] ?>" aria-label="Stock Out for <?= pi_h($it['name']) ?>" <?= (float)$it['current_stock'] <= 0.0001 ? 'disabled aria-disabled="true" title="No stock available to issue"' : '' ?>>Stock Out</button>
                                                <?php endif; ?>
                                                <button type="button" role="menuitem" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium transition text-slate-700 hover:bg-slate-50 open-shift-modal-btn view-history-btn" data-item-id="<?= (int)$it['id'] ?>" aria-label="View transaction history for <?= pi_h($it['name']) ?>" title="View transaction history">View</button>
                                                <?php if ($canEditInventory): ?>
                                                    <button type="button" role="menuitem" data-inventory-menu-action="edit" data-item-id="<?= (int)$it['id'] ?>" class="w-full flex items-center gap-2 px-3 py-2 text-xs font-medium transition text-slate-700 hover:bg-slate-50">Edit</button>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                    <?php if (!empty($pageCatalog)): ?>
                    <tfoot>
                        <tr class="excel-total-row">
                            <td colspan="<?= ($canEditInventory || $canDeleteInventory) ? 3 : 2 ?>"><strong>TOTAL ITEMS ON PAGE (<?= count($pageCatalog) ?> items)</strong></td>
                            <td class="numeric"></td>
                            <td></td>
                            <td class="action-column"></td>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            </div>

            <!-- Pagination Bar -->
            <div class="pagination-bar">
                <div class="pagination-info">
                    <strong><?= number_format($totalFilteredCount) ?></strong> items
                </div>

                <?php if ($totalPages > 1): ?>
                    <nav class="pagination-controls" aria-label="Inventory pages">
                        <?php if ($page > 1): ?>
                            <a href="<?= getPaginationUrl($page - 1) ?>" class="btn btn-secondary btn-sm">&lsaquo; Previous</a>
                        <?php else: ?>
                            <span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true">&lsaquo; Previous</span>
                        <?php endif; ?>

                        <?php
                        $visibleStart = max(1, min($page - 2, $totalPages - 4));
                        $visibleEnd = min($totalPages, $visibleStart + 4);
                        if ($visibleStart > 1):
                        ?>
                            <a href="<?= getPaginationUrl(1) ?>" class="btn btn-secondary btn-sm">1</a>
                            <?php if ($visibleStart > 2): ?><span class="pagination-ellipsis" aria-hidden="true">&hellip;</span><?php endif; ?>
                        <?php endif; ?>

                        <?php for ($p = $visibleStart; $p <= $visibleEnd; $p++): ?>
                            <?php if ($p === $page): ?>
                                <span class="btn btn-primary btn-sm" aria-current="page"><?= $p ?></span>
                            <?php else: ?>
                                <a href="<?= getPaginationUrl($p) ?>" class="btn btn-secondary btn-sm"><?= $p ?></a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php if ($visibleEnd < $totalPages): ?>
                            <?php if ($visibleEnd < $totalPages - 1): ?><span class="pagination-ellipsis" aria-hidden="true">&hellip;</span><?php endif; ?>
                            <a href="<?= getPaginationUrl($totalPages) ?>" class="btn btn-secondary btn-sm"><?= $totalPages ?></a>
                        <?php endif; ?>

                        <?php if ($page < $totalPages): ?>
                            <a href="<?= getPaginationUrl($page + 1) ?>" class="btn btn-secondary btn-sm">Next &rsaquo;</a>
                        <?php else: ?>
                            <span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true">Next &rsaquo;</span>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>

                <form method="GET" action="inventory.php" class="pagination-size-form">
                    <input type="hidden" name="search" value="<?= pi_h($search) ?>">
                    <input type="hidden" name="category" value="<?= pi_h($filterCategory) ?>">
                    <input type="hidden" name="status" value="<?= pi_h($filterStatus) ?>">
                    <input type="hidden" name="active_filter" value="<?= pi_h($filterActive) ?>">
                    <input type="hidden" name="sort" value="<?= pi_h($sort) ?>">
                    <input type="hidden" name="page" value="1">
                    <label for="inventoryPerPage">Items per page</label>
                    <select id="inventoryPerPage" name="per_page" onchange="this.form.submit()">
                        <option value="10" <?= $perPageChoice === '10' ? 'selected' : '' ?>>10 items</option>
                        <option value="25" <?= $perPageChoice === '25' ? 'selected' : '' ?>>25 items</option>
                        <option value="50" <?= $perPageChoice === '50' ? 'selected' : '' ?>>50 items</option>
                        <option value="100" <?= $perPageChoice === '100' ? 'selected' : '' ?>>100 items</option>
                        <option value="all" <?= $perPageChoice === 'all' ? 'selected' : '' ?>>All items</option>
                    </select>
                </form>
            </div>
        </section>
    </main>
</div>

    <!-- ========================================================================= -->
    <!-- INITIAL INVENTORY IMPORT                                                   -->
    <!-- ========================================================================= -->
    <div class="modal" id="importInventoryModal" aria-hidden="true" data-reopen="<?= $reopenImportModal ? 'true' : 'false' ?>">
        <div class="modal-dialog">
            <form method="POST" action="inventory.php" enctype="multipart/form-data" id="importInventoryForm">
                <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
                <input type="hidden" name="action" value="preview_import_items">
                <div class="modal-header">
                    <div>
                        <h2>Import Initial Inventory</h2>
                        <p>Upload an Excel .xlsx or CSV .csv file to add inventory items in bulk.</p>
                    </div>
                    <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
                </div>
                <div class="modal-body">
                    <div class="filter-field">
                        <label for="inventoryImportFile">Inventory File *</label>
                        <input type="file" id="inventoryImportFile" name="inventory_file" accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                    </div>
                    <div class="notice notice-info" style="margin-top:14px;">
                        <strong>Required column:</strong> Product Name<br>
                        <strong>Optional columns:</strong> Item Code, Category, Unit, Initial Quantity, Minimum Stock Level
                    </div>
                    <details style="margin-top:12px;">
                        <summary style="cursor:pointer;font-weight:600;">Exact Excel column and row example</summary>
                        <p style="margin:8px 0;color:#64748b;font-size:13px;">Put these six headers in row 1, in this order. Each value goes in its own Excel cell. The sample rows show the supplied products; Item Code, Initial Quantity, and Minimum Stock Level are left blank.</p>
                        <pre style="margin:0;padding:10px;overflow-x:auto;border:1px solid #d1d5db;background:#f8fafc;font:12px/1.45 Consolas,monospace;white-space:pre;">Product Name&#9;Item Code&#9;Category&#9;Unit&#9;Initial Quantity&#9;Minimum Stock Level
Bath Towel&#9;&#9;Room Supplies &amp; Linens&#9;Piece&#9;&#9;
Hand Towel&#9;&#9;Room Supplies &amp; Linens&#9;Piece&#9;&#9;
Soap&#9;&#9;Guest Amenities&#9;Piece&#9;&#9;
Shampoo&#9;&#9;Guest Amenities&#9;Bottle&#9;&#9;
Toothbrush&#9;&#9;Guest Amenities&#9;Piece&#9;&#9;
Tissue&#9;&#9;Guest Amenities&#9;Roll&#9;&#9;
Toothpaste&#9;&#9;Guest Amenities&#9;Piece&#9;&#9;
Mug&#9;&#9;Souvenir&#9;Piece&#9;&#9;
Shirt&#9;&#9;Souvenir&#9;Piece&#9;&#9;
Notebook&#9;&#9;Souvenir&#9;Piece&#9;&#9;
Cap&#9;&#9;Souvenir&#9;Piece&#9;&#9;
Swimming Goggles&#9;&#9;Pool &amp; Grounds&#9;Piece&#9;&#9;
Chlorine&#9;&#9;Maintenance &amp; Cleaning&#9;Kilogram&#9;&#9;</pre>
                    </details>
                    <p style="margin:12px 0 0;color:#64748b;font-size:13px;">
                        The first worksheet is read for .xlsx files. Categories must match an existing inventory category (for example, Souvenir must already exist).
                        Positive Initial Quantity values require stock-in permission.
                    </p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                    <button type="submit" class="btn btn-primary">Review Import</button>
                </div>
            </form>
        </div>
    </div>

    <?php if ($pendingImportPreview !== null): ?>
        <div class="modal" id="importPreviewModal" aria-hidden="true" data-reopen="<?= $reopenImportPreviewModal ? 'true' : 'false' ?>">
            <div class="modal-dialog">
                <div class="modal-header">
                    <div>
                        <h2>Review Inventory Import</h2>
                        <p>
                            <?= pi_h($pendingImportFileName) ?> &middot;
                            <?= count($pendingImportPreview) ?> row<?= count($pendingImportPreview) === 1 ? '' : 's' ?> ready
                            <?php $rejectedPreviewCount = count(array_filter($pendingImportPreviewRows, static fn($row): bool => is_array($row) && ($row['status'] ?? '') === 'Rejected')); ?>
                            <?php if ($rejectedPreviewCount > 0): ?> &middot; <?= $rejectedPreviewCount ?> rejected<?php endif; ?>
                        </p>
                    </div>
                    <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
                </div>
                <div class="modal-body">
                    <?php if ($errorMessage !== '' && $reopenImportPreviewModal): ?>
                        <div class="notice notice-error import-preview-error" role="alert"><span class="validation-note"><?= pi_h($errorMessage) ?></span></div>
                    <?php endif; ?>
                    <div class="notice notice-info import-preview-notice">
                        Nothing has been added yet. Confirm to add valid rows, or cancel to discard this preview. Duplicate names are compared without case or surrounding spaces, regardless of category.
                    </div>
                    <div class="import-preview-table-wrap">
                        <table class="data-table import-preview-table">
                            <thead>
                                <tr>
                                    <th>File Row</th>
                                    <th>Item Code</th>
                                    <th>Product Name</th>
                                    <th>Category</th>
                                    <th>Unit</th>
                                    <th>Initial Quantity</th>
                                    <th>Minimum Stock</th>
                                    <th>Import Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pendingImportPreviewRows as $previewItem): ?>
                                    <?php $previewReady = ($previewItem['status'] ?? '') === 'Ready'; ?>
                                    <tr class="<?= $previewReady ? '' : 'import-preview-row-rejected' ?>">
                                        <td><?= pi_h((string)($previewItem['file_row'] ?? '—')) ?></td>
                                        <td><?= pi_h((string)($previewItem['item_code'] ?? '')) ?></td>
                                        <td><?= pi_h((string)($previewItem['name'] ?? '')) ?></td>
                                        <td><?= pi_h((string)($previewItem['category'] ?? '')) ?></td>
                                        <td><?= pi_h((string)($previewItem['unit'] ?? '')) ?></td>
                                        <td><?= $previewReady ? pi_h(number_format((float)($previewItem['initial_quantity'] ?? 0), 3, '.', '')) : pi_h((string)($previewItem['initial_quantity'] ?? '')) ?></td>
                                        <td><?= $previewReady ? pi_h(number_format((float)($previewItem['reorder_level'] ?? 0), 3, '.', '')) : pi_h((string)($previewItem['reorder_level'] ?? '')) ?></td>
                                        <td>
                                            <strong><?= $previewReady ? 'Ready' : 'Rejected' ?></strong>
                                            <?php if (!$previewReady): ?><div><?= pi_h((string)($previewItem['reason'] ?? 'This row cannot be imported.')) ?></div><?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer">
                    <form method="POST" action="inventory.php?import_preview=<?= rawurlencode($pendingImportToken) ?>">
                        <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
                        <input type="hidden" name="action" value="cancel_import_items">
                        <input type="hidden" name="import_token" value="<?= pi_h($pendingImportToken) ?>">
                        <button type="submit" class="btn btn-secondary">Cancel</button>
                    </form>
                    <form method="POST" action="inventory.php?import_preview=<?= rawurlencode($pendingImportToken) ?>">
                        <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
                        <input type="hidden" name="action" value="confirm_import_items">
                        <input type="hidden" name="import_token" value="<?= pi_h($pendingImportToken) ?>">
                        <button type="submit" class="btn btn-primary" <?= !$pendingImportPreview ? 'disabled' : '' ?>>Confirm Import (<?= count($pendingImportPreview) ?>)</button>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

<!-- ========================================================================= -->
<!-- SECTION 3 & 4: ADD NEW INVENTORY ITEM MODAL (+ Add Item)                  -->
<!-- ========================================================================= -->
<?php if ($canManageInventoryCatalog): ?>
<div class="modal" id="inventoryCategoryModal" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="inventory.php" id="inventoryCategoryForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="save_inventory_category">
            <div class="modal-header">
                <div><h2>Add / Edit Inventory Category</h2><p>Assign the expense category used by Goods Receipt posting.</p></div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
                <div class="filter-field" style="margin-bottom:12px;">
                    <label for="inventoryCategoryName">Inventory Category *</label>
                    <input type="text" id="inventoryCategoryName" name="category_name" list="inventoryCategoryNames" maxlength="100" required autocomplete="off">
                    <datalist id="inventoryCategoryNames">
                        <?php foreach ($inventoryCategoryRows as $categoryRow): if (strcasecmp((string)$categoryRow['category_name'], 'Hardwares') === 0) continue; ?>
                            <option value="<?= pi_h($categoryRow['category_name']) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                    <small class="muted-text">Hardwares is retired. Existing historical items remain preserved.</small>
                </div>
                <div class="filter-field">
                    <label for="inventoryExpenseCategory">Expense Category *</label>
                    <select id="inventoryExpenseCategory" name="expense_category" required>
                        <option value="">Choose a P&amp;L expense category</option>
                        <?php foreach ($inventoryExpenseCategories as $expenseCategoryOption): ?>
                            <option value="<?= pi_h($expenseCategoryOption) ?>"><?= pi_h($expenseCategoryOption) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="muted-text">Options are loaded from active Cost of Services and Operating Expenses account mappings.</small>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-secondary" data-close-modal>Cancel</button><button type="submit" class="btn btn-primary">Save Category</button></div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="modal" id="addItemModal" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="inventory.php" id="addItemForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="add_item">

            <div class="modal-header">
                <div>
                    <h2>+ Add Item to Catalog</h2>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <div class="filter-field" style="margin-bottom: 12px; position: relative;">
                    <label for="newProdName">Product Name &amp; Specification *</label>
                    <input type="text" id="newProdName" name="name" placeholder="e.g. Sprite Bottle 1.5 L, Pork standard cut, Fresh Tiger Prawns Grade A" required autocomplete="off">
                    <div id="addDuplicateWarning" class="catalog-match-list" role="listbox" style="display: none;"></div>
                </div>

                <div class="filter-field" style="margin-bottom: 12px;">
                    <label for="newProdCategory">Category *</label>
                    <select id="newProdCategory" name="category" required>
                        <?php foreach ($categoriesList as $cat): ?>
                            <option value="<?= pi_h($cat) ?>"><?= pi_h($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-grid-3" style="margin-bottom: 12px;">
                    <div class="filter-field">
                        <label for="newProdUnit">Unit of Measure *</label>
                        <select id="newProdUnit" name="unit" class="unit-selector" required>
                            <?php foreach (pi_standard_units() as $uKey => $uLabel): ?>
                                <option value="<?= pi_h($uKey) ?>"><?= pi_h($uLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="custom-unit-wrap" id="newCustomUnitWrap" style="display: none; margin-top: 6px;">
                            <label for="newCustomUnit">Custom Unit *</label>
                            <input type="text" id="newCustomUnit" name="custom_unit" placeholder="e.g. tray, bundle, gallon">
                        </div>
                    </div>
                    <div class="filter-field">
                        <label for="newProdInitQty">Initial Opening Stock</label>
                        <?php if ($canStockIn): ?>
                        <input type="number" step="0.001" min="0" id="newProdInitQty" name="initial_quantity" value="0">
                        <?php else: ?>
                        <input type="hidden" name="initial_quantity" value="0">
                        <p class="form-help">Opening stock can be entered by users with stock-in permission.</p>
                        <?php endif; ?>
                    </div>
                    <div class="filter-field">
                        <label for="newProdMinStock">Minimum Stock Level</label>
                        <input type="number" step="0.001" min="0" id="newProdMinStock" name="reorder_level" value="0">
                    </div>
                </div>

                <div class="filter-field" style="margin-bottom: 12px;">
                    <label for="newProdRemarks">Remarks / Notes</label>
                    <input type="text" id="newProdRemarks" name="remarks" placeholder="Optional supplier notes, storage requirements, or vendor brand">
                </div>

            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Save Item</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- EDIT INVENTORY ITEM MODAL                                                 -->
<!-- ========================================================================= -->
<?php if ($canEditInventory): ?>
<div class="modal" id="editItemModal" aria-hidden="true" data-reopen="<?= $reopenEditModal ? 'true' : 'false' ?>">
    <div class="modal-dialog">
        <form method="POST" action="inventory.php" id="editItemForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="edit_item">
            <input type="hidden" name="item_id" id="editItemId" value="<?= pi_h($editFormOld['item_id'] ?? '') ?>">

            <div class="modal-header">
                <div>
                    <h2>Edit Inventory Item</h2>
                    <p><?= $canManageInventoryCatalog ? 'Update inventory category, unit, minimum stock level, or catalog status.' : 'You may update the minimum stock level and remarks. Catalog fields require inventory catalog permission.' ?></p>
                </div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <div id="editUnitWarning" class="notice notice-warning" style="display: none; margin-bottom: 12px;">
                    <strong>Unit protection:</strong> An item's unit cannot be changed after stock or transaction history exists. Use a controlled inventory conversion instead.
                </div>

                <div class="filter-field" style="margin-bottom: 12px;">
                    <label for="editProdName">Product Name *</label>
                    <input type="text" id="editProdName" name="name" value="<?= pi_h($editFormOld['name'] ?? '') ?>" required <?= !$canManageInventoryCatalog ? 'readonly' : '' ?>>
                </div>

                <div class="form-grid-2" style="margin-bottom: 12px;">
                    <div class="filter-field">
                        <label for="editProdSku">Item Code / SKU</label>
                        <input type="text" id="editProdSku" name="item_code" value="<?= pi_h($editFormOld['item_code'] ?? '') ?>" readonly style="background: #f8fafc; color: #64748b;">
                    </div>
                    <div class="filter-field">
                        <label for="editProdCategory">Category *</label>
                        <select id="editProdCategory" name="category" required <?= !$canManageInventoryCatalog ? 'disabled' : '' ?>>
                            <option value="" disabled <?= empty($editFormOld['category']) ? 'selected' : '' ?>>Choose a category</option>
                            <?php foreach ($categoriesList as $cat): ?>
                                <option value="<?= pi_h($cat) ?>" <?= ($editFormOld['category'] ?? '') === $cat ? 'selected' : '' ?>><?= pi_h($cat) ?></option>
                            <?php endforeach; ?>
                            <?php if (!empty($editFormOld['category']) && !in_array($editFormOld['category'], $categoriesList, true)): ?>
                                <option value="<?= pi_h($editFormOld['category']) ?>" selected><?= pi_h($editFormOld['category']) ?></option>
                            <?php endif; ?>
                        </select>
                    </div>
                </div>

                <div class="form-grid-3" style="margin-bottom: 12px;">
                    <div class="filter-field">
                        <label for="editProdUnit">Unit of Measure *</label>
                        <select id="editProdUnit" name="unit" class="unit-selector" required <?= !$canManageInventoryCatalog ? 'disabled' : '' ?>>
                            <?php foreach (pi_standard_units() as $uKey => $uLabel): ?>
                                <option value="<?= pi_h($uKey) ?>" <?= $editOldUnitChoice === $uKey ? 'selected' : '' ?>><?= pi_h($uLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="custom-unit-wrap" id="editCustomUnitWrap" style="display: none; margin-top: 6px;">
                            <label for="editCustomUnit">Custom Unit *</label>
                            <input type="text" id="editCustomUnit" name="custom_unit" value="<?= pi_h($editOldCustomUnit) ?>" placeholder="e.g. tray, bundle" <?= !$canManageInventoryCatalog ? 'disabled' : '' ?>>
                        </div>
                    </div>
                    <div class="filter-field">
                        <label for="editProdMinStock">Minimum Stock Level</label>
                        <input type="number" step="0.001" min="0" id="editProdMinStock" name="reorder_level" value="<?= pi_h($editFormOld['reorder_level'] ?? '') ?>">
                    </div>
                    <div class="filter-field">
                        <label for="editProdActive">Catalog Status</label>
                        <select id="editProdActive" name="active" <?= !$canManageInventoryCatalog ? 'disabled' : '' ?>>
                            <option value="1" <?= ($editFormOld['active'] ?? '1') === '1' ? 'selected' : '' ?>>Active</option>
                            <option value="0" <?= ($editFormOld['active'] ?? '') === '0' ? 'selected' : '' ?>>Inactive / Deactivated</option>
                        </select>
                    </div>
                </div>

                <div class="filter-field" style="margin-bottom: 12px;">
                    <label for="editProdRemarks">Remarks / Notes</label>
                    <input type="text" id="editProdRemarks" name="remarks" value="<?= pi_h($editFormOld['remarks'] ?? '') ?>" placeholder="Optional notes">
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary" id="btnSubmitEditItem">Update Item</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($canDeleteInventory): ?>
<div class="modal" id="deleteItemModal" aria-hidden="true" data-reopen="<?= $reopenDeleteModal ? 'true' : 'false' ?>">
    <div class="modal-dialog">
        <form method="POST" action="inventory.php" id="deleteItemForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="bulk_delete_items">
            <input type="hidden" name="item_id" id="deleteItemId" value="<?= pi_h($deleteFormOld['item_id'] ?? '') ?>">
            <input type="hidden" name="item_code" id="deleteItemCode" value="<?= pi_h($deleteFormOld['item_code'] ?? '') ?>">
            <input type="hidden" name="item_name" id="deleteItemName" value="<?= pi_h($deleteFormOld['item_name'] ?? '') ?>">
            <div id="deleteItemIds">
                <?php foreach (($deleteFormOld['item_ids'] ?? []) as $selectedId): ?>
                    <input type="hidden" name="item_ids[]" value="<?= pi_h($selectedId) ?>">
                <?php endforeach; ?>
            </div>
            <div class="modal-header">
                <div><h2>Delete Selected Inventory Items?</h2></div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
                <p class="delete-item-warning">Items without inventory history will be permanently deleted. Items with existing stock, purchase, receipt, issue, or correction records will be deactivated instead to preserve their transaction history.</p>
                <div class="delete-item-summary">
                    <div class="delete-item-summary-count">
                        <span>Selected items</span>
                        <?php $deleteItemCount = count($deleteFormOld['item_ids'] ?? []); ?>
                        <strong id="deleteItemCountDisplay"><?= $deleteItemCount ?> <?= $deleteItemCount === 1 ? 'item' : 'items' ?> selected</strong>
                    </div>
                    <div class="delete-item-summary-items">
                        <span>Item names</span>
                        <ul id="deleteItemNameDisplay" class="delete-item-list" aria-label="Selected inventory item names">
                            <?php if (!empty($deleteFormOld['item_name'])): ?>
                                <li><?= pi_h($deleteFormOld['item_name']) ?></li>
                            <?php endif; ?>
                        </ul>
                    </div>
                </div>
                <div id="deleteItemModalError" class="notice notice-error delete-modal-notice" role="alert" style="<?= ($reopenDeleteModal && !empty($deleteModalError)) ? 'display: block;' : 'display: none;' ?> margin-top: 14px; margin-bottom: 0;">
                    <span class="validation-note"><?= pi_h($deleteModalError ?? '') ?></span>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-danger" id="btnConfirmDeleteItem">Delete Selected</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- ========================================================================= -->
<!-- MANUAL STOCK OUT MODAL                                                    -->
<!-- ========================================================================= -->
<div class="modal" id="stockOutModal" aria-hidden="true">
    <div class="modal-dialog stock-movement-dialog">
        <form method="POST" action="inventory.php" id="stockOutForm">
            <input type="hidden" name="_csrf" value="<?= pi_csrf_token() ?>">
            <input type="hidden" name="action" value="stock_out">
            <input type="hidden" name="item_id" id="outItemId" value="">

            <div class="modal-header">
                <div><h2 class="stock-modal-title">Manual Stock Out</h2></div>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>

            <div class="modal-body">
                <div class="stock-item-summary-card">
                    <div class="stock-item-info">
                        <div class="stock-item-kicker">Target Item</div>
                        <div class="stock-item-name" id="outItemDisplayName">—</div>
                    </div>
                    <div class="stock-item-balance">
                        <div class="stock-item-kicker">Current Stock</div>
                        <div style="margin-top: 3px;">
                            <span class="stock-balance-pill" id="outItemCurrentStock">—</span>
                        </div>
                    </div>
                </div>

                <!-- Insufficient Stock Red Warning Box -->
                <div class="stock-warning-alert" id="outStockWarning" style="display: none;" role="alert">
                    <div class="stock-warning-content">
                        <strong class="stock-warning-title">Insufficient Stock Warning</strong>
                        <p class="validation-note stock-warning-msg" id="outStockWarningMsg">Quantity exceeds available on-hand stock. Negative stock balance is not allowed.</p>
                    </div>
                </div>

                <div class="stock-movement-row">
                    <div class="filter-field">
                        <label for="outQty">Quantity to Deduct *</label>
                        <input type="number" step="0.001" min="0.001" id="outQty" name="quantity" placeholder="0.00" required>
                    </div>
                </div>

                <div class="filter-field" style="margin-top: 10px;">
                    <label for="outRemarks">Remarks / Purpose (Optional)</label>
                    <input type="text" id="outRemarks" name="remarks" placeholder="e.g. Daily breakfast buffet prep, guest room replenishment">
                </div>
            </div>

            <div class="modal-footer">
                <button type="submit" class="btn btn-primary" id="outSubmitBtn">
                    Confirm Stock Out
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================================================= -->
<!-- INVENTORY ITEM DETAILS & HISTORY MODAL                                   -->
<!-- ========================================================================= -->
<div class="modal" id="itemHistoryModal" aria-hidden="true">
    <div class="modal-dialog item-history-dialog">
        <div class="stock-modal-header">
            <div class="stock-modal-brand">
                <div>
                    <h2 class="stock-modal-title">Inventory Item Details &amp; History</h2>
                    <p class="stock-modal-subtitle">Stock movements and processing history in chronological order.</p>
                </div>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>

        <div class="modal-body" id="itemHistoryBody">
            <div class="ih-loading-skeleton">
                <div class="ih-spinner"></div>
                <div style="font-size: 14px; font-weight: 600; color: #475569;">Loading historical logs...</div>
            </div>
        </div>

        <div class="modal-footer inventory-history-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Close</button>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- INVENTORY REPORTS & STOCK SHEET MODAL                                     -->
<!-- ========================================================================= -->
<div class="modal" id="inventoryReportsModal" aria-hidden="true">
    <div class="modal-dialog modal-wide">
        <div class="modal-header">
            <div>
                <h2>Inventory Reports</h2>
                <p>Generate stock count sheets or review and print transactions across all inventory items.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>

        <div class="modal-body">
            <div class="inventory-report-mode-switch" role="tablist" aria-label="Inventory report type">
                <button type="button" id="btnStockReportMode" class="is-active" role="tab" aria-selected="true" aria-controls="inventoryStockReportPanel">Stock Count Sheet</button>
                <button type="button" id="btnInventoryTransactionMode" role="tab" aria-selected="false" aria-controls="inventoryTransactionReportPanel">Inventory Transactions</button>
            </div>
            <section id="inventoryStockReportPanel" class="inventory-report-mode-panel" role="tabpanel" aria-labelledby="btnStockReportMode">
            <div class="report-filters inventory-report-actions">
                <div class="filter-field">
                    <label for="repCat">Category</label>
                    <select id="repCat">
                        <option value="">All Categories</option>
                        <?php foreach ($categoriesList as $cat): ?>
                            <option value="<?= pi_h($cat) ?>"><?= pi_h($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-field">
                    <label for="repStat">Status</label>
                    <select id="repStat">
                        <option value="">All Status</option>
                        <option value="In Stock">In Stock</option>
                        <option value="Low Stock">Low Stock</option>
                        <option value="Out of Stock">Out of Stock</option>
                    </select>
                </div>
                <button type="button" class="btn btn-primary" id="btnGenInvReport">Generate</button>
                <div class="report-export-menu-wrap inventory-report-export-wrap">
                    <button type="button" class="report-export-toggle" id="btnInvReportExportMenu" aria-label="Download inventory report" aria-haspopup="menu" aria-controls="invReportExportMenu" aria-expanded="false" disabled>
                        <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false">
                            <path d="M12 3v11m0 0 4-4m-4 4-4-4M5 17v3h14v-3" />
                        </svg>
                    </button>
                    <div class="report-export-menu" id="invReportExportMenu" role="menu" aria-label="Inventory report export options" hidden>
                        <button type="button" id="btnInvReportPdf" role="menuitem" disabled>Download PDF</button>
                        <button type="button" id="btnInvReportExcel" role="menuitem" disabled>Excel (.xlsx)</button>
                    </div>
                </div>
            </div>

            <div class="table-wrap">
                <table class="data-table" id="invReportTable">
                    <thead>
                        <tr>
                            <th>SKU</th>
                            <th>Product Name</th>
                            <th>Category</th>
                            <th>Unit</th>
                            <th class="numeric">On-Hand Stock</th>
                            <th class="numeric">Minimum Stock Level</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody id="invReportBody">
                        <tr><td colspan="7" class="empty-state">Click Generate to load stock report.</td></tr>
                    </tbody>
                </table>
            </div>
            </section>

            <section id="inventoryTransactionReportPanel" class="inventory-report-mode-panel" role="tabpanel" aria-labelledby="btnInventoryTransactionMode" hidden>
                <div class="report-filters inventory-transaction-actions">
                    <div class="filter-field">
                        <label for="invTransactionMode">Date filter</label>
                        <select id="invTransactionMode">
                            <option value="date">Date</option><option value="range">Date Range</option><option value="week">Weekly</option><option value="month">Monthly</option>
                        </select>
                    </div>
                    <div class="filter-field" id="invTransactionDateField">
                        <label for="invTransactionDate">Date</label>
                        <input type="date" id="invTransactionDate">
                    </div>
                    <div class="filter-field" id="invTransactionWeekField" hidden>
                        <label for="invTransactionWeek">Week of</label>
                        <input type="date" id="invTransactionWeek">
                    </div>
                    <div class="report-date-range" id="invTransactionRangeFields" hidden>
                        <div class="filter-field"><label for="invTransactionFrom">Date From</label><input type="date" id="invTransactionFrom"></div>
                        <div class="filter-field"><label for="invTransactionTo">Date To</label><input type="date" id="invTransactionTo"></div>
                    </div>
                    <div class="filter-field" id="invTransactionMonthField" hidden><label for="invTransactionMonth">Month</label><input type="month" id="invTransactionMonth"></div>
                    <button type="button" class="btn btn-primary" id="btnGenInvTransactions">Generate Report</button>
                    <div class="report-export-menu-wrap inventory-report-export-wrap">
                        <button type="button" class="report-export-toggle" id="btnInvTransactionExportMenu" aria-label="Download inventory transactions" aria-haspopup="menu" aria-controls="invTransactionExportMenu" aria-expanded="false" disabled>
                            <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><path d="M12 3v11m0 0 4-4m-4 4-4-4M5 17v3h14v-3" /></svg>
                        </button>
                        <div class="report-export-menu" id="invTransactionExportMenu" role="menu" aria-label="Inventory transaction export options" hidden>
                            <button type="button" id="btnInvTransactionPdf" role="menuitem" disabled>Download PDF</button>
                            <button type="button" id="btnInvTransactionExcel" role="menuitem" disabled>Excel (.xlsx)</button>
                        </div>
                    </div>
                </div>
                <div class="report-summary inventory-transaction-summary">
                    <div><div class="muted-text">Report Period</div><strong id="invTransactionPeriod">Select a period</strong></div>
                    <div><div class="muted-text">Transactions</div><strong id="invTransactionCount">0</strong></div>
                </div>
                <div class="table-wrap inventory-transaction-table-wrap">
                    <table class="data-table" id="inventoryTransactionsTable">
                        <thead>
                            <tr>
                                <th>Date &amp; Time</th>
                                <th>Item Name</th>
                                <th>Movement</th>
                                <th class="numeric">Quantity</th>
                                <th>Processed By</th>
                            </tr>
                        </thead>
                        <tbody id="inventoryTransactionsBody">
                            <tr><td colspan="5" class="empty-state">Click Generate Transactions to load movements for all items.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

    </div>
</div>

<script>window.inventoryCategoryExpenseMappings = <?= json_encode(array_column($inventoryCategoryRows, 'expense_category', 'category_name'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="js/plain_report_print.js?v=20261227_inventory_pdf_01"></script>
<script src="js/report_export_menu.js?v=<?= filemtime(__DIR__ . '/js/report_export_menu.js') ?>" defer></script>
<script src="js/inventory.js?v=<?= filemtime(__DIR__ . '/js/inventory.js') ?>" defer></script>
</body>
</html>
