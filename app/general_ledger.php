<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

/** Small shared helpers for the General Ledger pages and source workflows. */
function gl_h(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function gl_money(float|string|int $value): string
{
    return app_money($value);
}

function gl_tables_ready(PDO $pdo): bool
{
    try {
        foreach (['chart_of_accounts', 'journal_entries', 'journal_entry_lines', 'accounting_category_mappings'] as $table) {
            $statement = $pdo->prepare('SHOW TABLES LIKE ?');
            $statement->execute([$table]);
            if (!$statement->fetchColumn()) return false;
        }
        return true;
    } catch (Throwable) {
        return false;
    }
}

function gl_actor(array $user): string
{
    return mb_substr(trim((string)($user['name'] ?? 'User')) . ' [' . trim((string)($user['role'] ?? '')) . ']', 0, 100);
}

function gl_audit_mapping_change(PDO $pdo, ?array $user, string $action, int $mappingId, array $changes): void
{
    $stmt = $pdo->prepare("
        INSERT INTO audit_log (user_id, actor, action, entity, record_id, details, created_at)
        VALUES (:user_id, :actor, :action, 'accounting_category_mappings', :record_id, :details, NOW())
    ");
    $stmt->execute([
        ':user_id' => $user !== null ? (int)$user['id'] : null,
        ':actor' => $user !== null ? gl_actor($user) : 'System [Automatic Mapping]',
        ':action' => mb_substr($action, 0, 80),
        ':record_id' => $mappingId,
        ':details' => json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ]);
}

/** Create a unique, unposted queue entry only for a source record created now. */
function gl_create_source_draft(PDO $pdo, string $sourceTable, int $sourceId, string $date, string $description, array $user, ?string $customSourceKey = null): int
{
    $allowedSources = ['collections', 'expenses', 'supplier_invoices', 'guest_deposits', 'stock_receipts', 'stock_movements', 'grni_resolutions'];
    if (!in_array($sourceTable, $allowedSources, true) || $sourceId < 1) {
        throw new InvalidArgumentException('Invalid General Ledger source.');
    }
    if ($sourceTable === 'stock_movements') {
        throw new RuntimeException('Inventory stock movements are not posted to Journal Entries.');
    }

    $sourceKeyMap = [
        'collections' => 'collection:' . $sourceId,
        'expenses' => 'expense:' . $sourceId,
        'supplier_invoices' => 'supplier_invoice:' . $sourceId,
        'guest_deposits' => 'guest_deposit:' . $sourceId,
        'stock_receipts' => 'stock_receipt:' . $sourceId,
        'stock_movements' => 'stock_movement:' . $sourceId,
        'grni_resolutions' => 'grni_resolution:' . $sourceId,
    ];
    $sourceKey = $customSourceKey ?? ($sourceKeyMap[$sourceTable] ?? ($sourceTable . ':' . $sourceId));

    // Idempotency: If a journal draft or entry already exists for this source key, return it.
    $checkStmt = $pdo->prepare('SELECT id, status FROM journal_entries WHERE source_key = ? LIMIT 1');
    $checkStmt->execute([$sourceKey]);
    $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        return (int)$existing['id'];
    }

    $moduleMap = [
        'collections' => 'Collections',
        'expenses' => 'Expenses',
        'supplier_invoices' => 'Purchases',
        'guest_deposits' => 'Guest Deposits',
        'stock_receipts' => 'Purchases',
        'stock_movements' => 'Inventory',
        'grni_resolutions' => 'Purchases',
    ];
    $prefixMap = [
        'collections' => 'D-C-',
        'expenses' => 'D-E-',
        'supplier_invoices' => 'D-SI-',
        'guest_deposits' => 'D-GD-',
        'stock_receipts' => 'D-SR-',
        'stock_movements' => 'D-SM-',
        'grni_resolutions' => 'D-GR-',
    ];

    $sourceModule = $moduleMap[$sourceTable] ?? 'General Ledger';
    $prefix = $prefixMap[$sourceTable] ?? 'D-';

    $stmt = $pdo->prepare(
        "INSERT INTO journal_entries
            (entry_number, entry_date, description, source_module, source_table, source_id, source_key, status, created_by)
         VALUES (:entry_number, :entry_date, :description, :source_module, :source_table, :source_id, :source_key, 'Draft', :created_by)"
    );
    $stmt->execute([
        ':entry_number' => $prefix . $sourceId,
        ':entry_date' => $date,
        ':description' => mb_substr($description, 0, 500),
        ':source_module' => $sourceModule,
        ':source_table' => $sourceTable,
        ':source_id' => $sourceId,
        ':source_key' => $sourceKey,
        ':created_by' => gl_actor($user),
    ]);
    $id = (int)$pdo->lastInsertId();
    $number = sprintf('JE-%06d', $id);
    $pdo->prepare('UPDATE journal_entries SET entry_number=? WHERE id=?')->execute([$number, $id]);
    if (function_exists('pi_audit')) pi_audit($pdo, 'Create Journal Draft', 'journal_entries', $id, ['source_table' => $sourceTable, 'source_id' => $sourceId, 'source_key' => $sourceKey], gl_actor($user));
    return $id;
}

function gl_active_mapping(PDO $pdo, string $module, string $category, string $role, string $expectedType): array
{
    $stmt = $pdo->prepare(
        'SELECT m.account_id, c.account_code, c.account_name, c.account_type, c.report_group, c.is_active
         FROM accounting_category_mappings m
         JOIN chart_of_accounts c ON c.id=m.account_id
         WHERE m.module_name=? AND m.transaction_category=? AND m.account_role=? AND m.is_active=1
         LIMIT 1'
    );
    $stmt->execute([$module, $category, $role]);
    $mapping = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$mapping || !(int)$mapping['is_active']) {
        // Fallback to standard default accounts if no custom mapping is configured yet
        $defaultCodes = [
            'Collections Payment|Cash|ASSET' => '1000',
            'Collections Payment|Card|ASSET' => '1020',
            'Collections Payment|Online|ASSET' => '1030',
            'Collections|Guest Deposit|LIABILITY' => '2020',
            'Expenses Payment|Cash|ASSET' => '1000',
            'Expenses Payment|Bank Transfer|ASSET' => '1010',
            'Expenses Payment|Check|ASSET' => '1010',
            'Expenses Payment|GCash|ASSET' => '1030',
            'Expenses Payment|Credit Card|LIABILITY' => '2000',
            // Purchases & Payables (Option C GRNI)
            'Purchases|Supplier Invoice|LIABILITY' => '2000',
            'Purchases|Inventory Recognition|ASSET' => '1200',
            'Purchases|Goods Receipt GRNI|LIABILITY' => '2030',
            'Purchases|GRNI Clearing|LIABILITY' => '2030',
            'Purchases|Inventory Price Variance|ASSET' => '1200',
            'Purchases|Direct Purchase GRNI|LIABILITY' => '2030',
            'Purchases Payment|Cash|ASSET' => '1000',
            'Purchases Payment|Card|ASSET' => '1020',
            'Purchases Payment|Online|ASSET' => '1030',
            'Purchases Payment|GCash|ASSET' => '1030',
            'Purchases Payment|Bank Transfer|ASSET' => '1010',
            'Purchases Payment|Check|ASSET' => '1010',
            'Purchases Payment|Other|ASSET' => '1000',
            // Inventory Stock Out Departmental COS/OPEX Mappings
            'Inventory Stock Out|Kitchen|COS' => '5000',
            'Inventory Stock Out|Bar|COS' => '5010',
            'Inventory Stock Out|Housekeeping|COS' => '5020',
            'Inventory Stock Out|Cafe|COS' => '5030',
            'Inventory Stock Out|Souvenirs|COS' => '5040',
            'Inventory Stock Out|Souvenir|COS' => '5040',
            'Inventory Stock Out|Tour|COS' => '5050',
            'Inventory Stock Out|Transportation|COS' => '5050',
            'Inventory Stock Out|Pool|COS' => '5060',
            'Inventory Stock Out|Event|COS' => '5070',
            'Inventory Stock Out|Maintenance|OPEX' => '6050',
            'Inventory Stock Out|Front Desk|OPEX' => '6080',
            'Inventory Stock Out|Admin|OPEX' => '6080',
            'Inventory Stock Out|Office|OPEX' => '6080',
            'Inventory Stock Out|Others|OPEX' => '6090',
            'Inventory Stock Out|General Resort Operations|OPEX' => '6090',
            'Inventory Stock Out|Inventory Asset|ASSET' => '1200',
            'GRNI Resolution|Offset Account|ASSET' => '1000',
            // Guest Deposits
            'Guest Deposits|Advance Deposit|LIABILITY' => '2020',
            'Guest Deposits|Service Earned|REVENUE' => '4020',
            'Guest Deposits Payment|Cash|ASSET' => '1000',
            'Guest Deposits Payment|Card|ASSET' => '1020',
            'Guest Deposits Payment|Online|ASSET' => '1030',
            'Guest Deposits Payment|GCash|ASSET' => '1030',
            'Guest Deposits Payment|Check|ASSET' => '1010',
            'Guest Deposits Payment|Other|ASSET' => '1000',
        ];
        $defaultAccountNames = [
            'Collections Payment|Online|ASSET' => 'Cash in Bank – Maya',
            'Purchases Payment|Security Bank|ASSET' => 'Cash in Bank – Security Bank',
            'Purchases Payment|Maya|ASSET' => 'Cash in Bank – Maya',
            'Expenses Payment|Maya|ASSET' => 'Cash in Bank – Maya',
            'Expenses Payment|Check Voucher - Security Bank|ASSET' => 'Cash in Bank – Security Bank',
            'Expenses Payment|Check Voucher - Maya|ASSET' => 'Cash in Bank – Maya',
        ];
        $key = "{$module}|{$category}|{$role}";
        if (isset($defaultAccountNames[$key]) || isset($defaultCodes[$key])) {
            if (isset($defaultAccountNames[$key])) {
                $defStmt = $pdo->prepare('SELECT id AS account_id, account_code, account_name, account_type, report_group, is_active FROM chart_of_accounts WHERE account_name=? AND is_active=1 LIMIT 1');
                $defStmt->execute([$defaultAccountNames[$key]]);
            } else {
                $defStmt = $pdo->prepare('SELECT id AS account_id, account_code, account_name, account_type, report_group, is_active FROM chart_of_accounts WHERE account_code=? AND is_active=1 LIMIT 1');
                $defStmt->execute([$defaultCodes[$key]]);
            }
            $defAccount = $defStmt->fetch(PDO::FETCH_ASSOC);
            if ($defAccount && $defAccount['account_type'] === $expectedType) {
                $mappingUser = function_exists('auth_current_user') ? auth_current_user($pdo) : null;
                $canPersistDefault = $mappingUser !== null
                    && function_exists('auth_is_it_super_admin')
                    && auth_is_it_super_admin($pdo, $mappingUser);
                if ($canPersistDefault) {
                    $ownsMappingTransaction = !$pdo->inTransaction();
                    if ($ownsMappingTransaction) {
                        $pdo->beginTransaction();
                    }
                    try {
                        $priorMapStmt = $pdo->prepare(
                            'SELECT id, account_id, is_active, description FROM accounting_category_mappings
                             WHERE module_name=? AND transaction_category=? AND account_role=? LIMIT 1 FOR UPDATE'
                        );
                        $priorMapStmt->execute([$module, $category, $role]);
                        $priorMap = $priorMapStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                        try {
                            $insertMap = $pdo->prepare(
                                'INSERT INTO accounting_category_mappings (module_name, transaction_category, account_role, account_id, description, is_active)
                                 VALUES (?, ?, ?, ?, ?, 1)
                                 ON DUPLICATE KEY UPDATE account_id=VALUES(account_id), is_active=1'
                            );
                            $insertMap->execute([$module, $category, $role, (int)$defAccount['account_id'], 'Default ' . $defAccount['account_name']]);
                        } catch (Throwable $ignore) {}
                        $savedMapStmt = $pdo->prepare(
                            'SELECT id, account_id, is_active, description FROM accounting_category_mappings
                             WHERE module_name=? AND transaction_category=? AND account_role=? LIMIT 1'
                        );
                        $savedMapStmt->execute([$module, $category, $role]);
                        $savedMap = $savedMapStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                        if ($savedMap !== null) {
                            $before = $priorMap === null ? null : [
                                'account_id' => (int)$priorMap['account_id'],
                                'is_active' => (int)$priorMap['is_active'],
                                'description' => $priorMap['description'],
                            ];
                            $after = [
                                'account_id' => (int)$savedMap['account_id'],
                                'is_active' => (int)$savedMap['is_active'],
                                'description' => $savedMap['description'],
                            ];
                            if ($before !== $after) {
                                $action = $priorMap === null
                                    ? 'Create Default Accounting Mapping'
                                    : ((int)$priorMap['is_active'] !== 1
                                        ? 'Activate Default Accounting Mapping'
                                        : 'Update Default Accounting Mapping');
                                gl_audit_mapping_change($pdo, $mappingUser, $action, (int)$savedMap['id'], [
                                    'module' => $module,
                                    'category' => $category,
                                    'role' => $role,
                                    'source' => 'automatic_default',
                                    'before' => $before,
                                    'after' => $after,
                                ]);
                            }
                        }
                        if ($ownsMappingTransaction) {
                            $pdo->commit();
                        }
                    } catch (Throwable $e) {
                        if ($ownsMappingTransaction && $pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        throw $e;
                    }
                }
                return $defAccount;
            }
        }
        throw new RuntimeException("No active accounting mapping is configured for {$module} / {$category} ({$role}). Ask an Admin to review General Ledger mappings.");
    }
    if ($mapping['account_type'] !== $expectedType) {
        throw new RuntimeException("The configured account for {$module} / {$category} must be an active {$expectedType} account.");
    }
    return $mapping;
}

/** Resolve a receipt into mapped P&L expense allocations; missing classifications block posting. */
function gl_receipt_expense_allocations(PDO $pdo, int $receiptId): array
{
    $itemsStmt = $pdo->prepare("SELECT sri.inventory_item_id,sri.quantity_accepted,sri.unit_cost,sri.total_cost,
            ii.name AS item_name,ii.category AS inventory_category,ic.expense_category
        FROM stock_receipt_items sri
        JOIN inventory_items ii ON ii.id=sri.inventory_item_id
        LEFT JOIN inventory_categories ic ON ic.category_name=ii.category AND ic.is_active=1
        WHERE sri.receipt_id=? AND (sri.approval_status IS NULL OR sri.approval_status<>'Rejected')
        ORDER BY sri.id FOR UPDATE");
    $itemsStmt->execute([$receiptId]);
    $groups = [];
    foreach ($itemsStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $lineCost = round((float)($item['total_cost'] ?? 0), 2);
        if ($lineCost <= 0.0001 && $item['unit_cost'] !== null && (float)$item['unit_cost'] > 0) {
            $lineCost = round((float)$item['quantity_accepted'] * (float)$item['unit_cost'], 2);
        }
        if ($lineCost <= 0.0001) continue;
        $expenseCategory = trim((string)($item['expense_category'] ?? ''));
        if ($expenseCategory === '') {
            throw new RuntimeException('Assign an Expense Category to inventory category "' . (string)$item['inventory_category'] . '" before posting this Goods Receipt.');
        }
        $mappingStmt = $pdo->prepare("SELECT m.account_id,m.account_role,c.account_name
            FROM accounting_category_mappings m JOIN chart_of_accounts c ON c.id=m.account_id
            WHERE m.module_name='Expenses' AND c.account_name=? AND m.is_active=1
              AND m.account_role IN ('COS','OPEX') AND c.is_active=1 AND c.account_type='Expense'
              AND c.report_group=m.account_role LIMIT 1 FOR UPDATE");
        $mappingStmt->execute([$expenseCategory]);
        $mapping = $mappingStmt->fetch(PDO::FETCH_ASSOC);
        if (!$mapping) {
            throw new RuntimeException('The Expense Category "' . $expenseCategory . '" has no active P&L account mapping. Update its mapping before posting this Goods Receipt.');
        }
        $key = (string)$mapping['account_id'] . "\0" . $expenseCategory;
        if (!isset($groups[$key])) {
            $groups[$key] = [
                'category' => $expenseCategory,
                'role' => (string)$mapping['account_role'],
                'account_id' => (int)$mapping['account_id'],
                'account_name' => (string)$mapping['account_name'],
                'amount' => 0.0,
            ];
        }
        $groups[$key]['amount'] += $lineCost;
    }
    foreach ($groups as &$group) $group['amount'] = round((float)$group['amount'], 2);
    unset($group);
    return array_values($groups);
}

/** Resolve an explicitly configured mapping without falling back to account codes. */
function gl_required_mapping(PDO $pdo, string $module, string $category, string $role, string $expectedType): array
{
    $stmt = $pdo->prepare('SELECT m.account_id,c.account_code,c.account_name,c.account_type,c.report_group,c.is_active
        FROM accounting_category_mappings m JOIN chart_of_accounts c ON c.id=m.account_id
        WHERE m.module_name=? AND m.transaction_category=? AND m.account_role=? AND m.is_active=1
          AND c.is_active=1 AND c.account_type=? LIMIT 1 FOR UPDATE');
    $stmt->execute([$module,$category,$role,$expectedType]);
    $mapping = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$mapping) throw new RuntimeException('No active ' . $category . ' account mapping exists for ' . $module . '. Configure it in General Ledger before posting this Goods Receipt.');
    return $mapping;
}

/** Create idempotent Expenses allocation rows linked to a successfully posted receipt. */
function gl_sync_receipt_expense_records(PDO $pdo, int $receiptId, int $journalEntryId, array $user): void
{
    $receiptStmt = $pdo->prepare("SELECT sr.*,po.po_number FROM stock_receipts sr LEFT JOIN purchase_orders po ON po.id=sr.purchase_order_id WHERE sr.id=? FOR UPDATE");
    $receiptStmt->execute([$receiptId]);
    $receipt = $receiptStmt->fetch(PDO::FETCH_ASSOC);
    if (!$receipt) throw new RuntimeException('Goods Receipt not found while creating its Expenses records.');
    $journalStmt = $pdo->prepare("SELECT id FROM journal_entries WHERE id=? AND source_table='stock_receipts' AND source_id=? AND status='Posted' FOR UPDATE");
    $journalStmt->execute([$journalEntryId, $receiptId]);
    if (!$journalStmt->fetchColumn()) throw new RuntimeException('Post the Goods Receipt journal before creating its Expenses records.');

    $allocations = gl_receipt_expense_allocations($pdo, $receiptId);
    if (!$allocations) throw new RuntimeException('This Goods Receipt has no valued expense allocations.');
    $payeeStmt = $pdo->prepare("SELECT GROUP_CONCAT(DISTINCT NULLIF(TRIM(sri.supplier_name),'') ORDER BY NULLIF(TRIM(sri.supplier_name),'') SEPARATOR ' · ') FROM stock_receipt_items sri WHERE sri.receipt_id=?");
    $payeeStmt->execute([$receiptId]);
    $payee = trim((string)($payeeStmt->fetchColumn() ?: $receipt['supplier_name'] ?: ''));
    if ($payee === '' && !empty($receipt['purchase_order_id'])) {
        $supplierStmt = $pdo->prepare('SELECT supplier_name FROM purchase_orders WHERE id=?');
        $supplierStmt->execute([(int)$receipt['purchase_order_id']]);
        $payee = trim((string)($supplierStmt->fetchColumn() ?: ''));
    }
    $payee = $payee !== '' ? mb_substr($payee, 0, 1000) : 'Supplier not recorded';
    $date = !empty($receipt['receipt_date']) ? substr((string)$receipt['receipt_date'], 0, 10) : date('Y-m-d');
    $paymentMethod = trim((string)($receipt['payment_method'] ?? '')) ?: 'Unpaid';
    $reference = trim((string)($receipt['receipt_reference'] ?? ''));
    $paymentReference = trim((string)($receipt['payment_reference'] ?? ''));
    $description = 'Inventory purchase · PO ' . ((string)($receipt['po_number'] ?? '') ?: '—') . ' · Receipt ' . $reference;
    if ($paymentReference !== '') $description .= ' · Payment Ref ' . $paymentReference;
    $insert = $pdo->prepare("INSERT INTO expenses (
            submission_token,source_receipt_id,source_receipt_category,expense_date,classification,category,payee,amount,
            payment_method,reference_number,payment_reference_number,voucher_type,description,status,created_by
        ) VALUES (?,?,?,?,?,?,?,?,?,NULL,NULL,'Standard',?,'Recorded',?)
        ON DUPLICATE KEY UPDATE amount=VALUES(amount),expense_date=VALUES(expense_date),category=VALUES(category),payee=VALUES(payee),payment_method=VALUES(payment_method),description=VALUES(description)");
    foreach ($allocations as $allocation) {
        $category = (string)$allocation['category'];
        $submissionToken = hash('sha256', 'goods-receipt-expense:' . $receiptId . ':' . $category);
        $insert->execute([
            $submissionToken,$receiptId,$category,$date,'Inventory Purchases',$category,$payee,
            number_format((float)$allocation['amount'],2,'.',''),$paymentMethod,$description,gl_actor($user),
        ]);
    }
}

/**
 * Resolve Chart of Accounts ID by category/department name (e.g. for Stock Out, Expenses, or General Ledger mappings)
 *
 * @param PDO $pdo
 * @param string $category e.g. "Stock Out: Kitchen", "Kitchen", "Maintenance", etc.
 * @return int|null Account ID if resolved, or null
 */
if (!function_exists('gl_resolve_account_id_by_category')) {
    function gl_resolve_account_id_by_category(PDO $pdo, string $category): ?int
    {
        $category = trim($category);
        if ($category === '') {
            return null;
        }

        // 1. Direct search in accounting_category_mappings with exact category
        $stmt = $pdo->prepare(
            'SELECT account_id FROM accounting_category_mappings 
             WHERE transaction_category = ? AND is_active = 1 
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$category]);
        $accId = $stmt->fetchColumn();
        if ($accId) {
            return (int)$accId;
        }

        // 2. Clean category prefix (e.g. "Stock Out: Kitchen" -> "Kitchen")
        $cleanCategory = preg_replace('/^(Stock Out|Inventory|Expenses):\s*/i', '', $category);
        $cleanCategory = trim((string)$cleanCategory);

        // Check with clean category in mappings table
        if ($cleanCategory !== '' && $cleanCategory !== $category) {
            $stmt->execute([$cleanCategory]);
            $accId = $stmt->fetchColumn();
            if ($accId) {
                return (int)$accId;
            }
        }

        // 3. Try gl_active_mapping for Inventory Stock Out
        $role = in_array($cleanCategory, ['Maintenance', 'Front Desk', 'Others', 'General Resort Operations'], true) ? 'OPEX' : 'COS';
        try {
            $mapping = gl_active_mapping($pdo, 'Inventory Stock Out', $cleanCategory, $role, 'Expense');
            if (!empty($mapping['account_id'])) {
                return (int)$mapping['account_id'];
            }
        } catch (Throwable $e) {
            // Fall through to keyword and default matching
        }

        // 4. Keyword / Department matching for common resort departments
        $deptMap = [
            'kitchen' => '5000',
            'food' => '5000',
            'bar' => '5010',
            'beverage' => '5010',
            'housekeeping' => '5020',
            'room' => '5020',
            'cafe' => '5030',
            'café' => '5030',
            'souvenir' => '5040',
            'tour' => '5050',
            'transportation' => '5050',
            'pool' => '5060',
            'event' => '5070',
            'maintenance' => '6050',
            'repair' => '6050',
            'front desk' => '6080',
            'office' => '6080',
            'admin' => '6080',
            'general resort operations' => '6090',
            'others' => '6090',
        ];

        $lowerCat = strtolower($cleanCategory);
        foreach ($deptMap as $keyword => $code) {
            if (strpos($lowerCat, $keyword) !== false) {
                $stmtCode = $pdo->prepare('SELECT id FROM chart_of_accounts WHERE account_code = ? AND is_active = 1 LIMIT 1');
                $stmtCode->execute([$code]);
                $foundId = $stmtCode->fetchColumn();
                if ($foundId) {
                    return (int)$foundId;
                }
            }
        }

        // 5. Match by account_name in chart_of_accounts
        $stmtName = $pdo->prepare('SELECT id FROM chart_of_accounts WHERE account_name LIKE ? AND is_active = 1 LIMIT 1');
        $stmtName->execute(['%' . $cleanCategory . '%']);
        $foundId = $stmtName->fetchColumn();
        if ($foundId) {
            return (int)$foundId;
        }

        // 6. Default fallback to 5000 (Food Supplies / Kitchen) or first active expense account
        $stmtDef = $pdo->query("SELECT id FROM chart_of_accounts WHERE account_code = '5000' AND is_active = 1 LIMIT 1");
        $defId = $stmtDef ? $stmtDef->fetchColumn() : null;
        return $defId ? (int)$defId : null;
    }
}

// Existing posted receipts may predate verifier IDs. New postings require
// submission and a valid role-based verification event (see gl_source_lines).
function gl_reviewed_shift_sql(): string
{
    return "r.status IN ('Checked','Cash Received') AND NULLIF(TRIM(r.checked_by),'') IS NOT NULL
        AND ((r.verified_at IS NOT NULL AND r.verified_by_user_id IS NOT NULL AND EXISTS (
            SELECT 1
            FROM app_users report_owner
            JOIN app_roles report_owner_role ON report_owner_role.id=report_owner.role_id
            JOIN app_users report_verifier ON report_verifier.id=r.verified_by_user_id
            JOIN app_roles report_verifier_role ON report_verifier_role.id=report_verifier.role_id
            JOIN audit_log review_event ON review_event.entity='daily_sales_reports'
                AND review_event.record_id=r.id AND review_event.user_id=r.verified_by_user_id
            WHERE report_owner.id=r.created_by_user_id
              AND ((report_verifier.id=report_owner.id
                    AND report_owner_role.name IN ('Admin','Manager')
                    AND review_event.action='Self Verify Admin/Manager Shift Summary')
                OR (report_verifier.id<>report_owner.id
                    AND report_verifier_role.name IN ('Admin','Manager')
                    AND review_event.action IN ('Verify Staff Shift Summary','Finalize Manager Shift Summary')))
        )) OR (r.verified_by_user_id IS NULL AND r.cash_received_at IS NOT NULL AND r.cash_received_by IS NOT NULL))";
}

// Operational register: one receipt regardless of how many lines its journal contains.
function gl_posted_receipt_sql(): string
{
    return "c.status='Posted' AND " . gl_reviewed_shift_sql() . " AND EXISTS (
        SELECT 1 FROM journal_entries posted
        WHERE posted.source_table='collections' AND posted.source_id=c.id AND posted.status='Posted'
        AND NOT EXISTS (SELECT 1 FROM journal_entries rev WHERE rev.reversal_of_id=posted.id AND rev.status='Posted')
    )";
}

// Keep the original and reversal in their own accounting periods.
function gl_report_entry_sql(): string
{
    $reviewed = gl_reviewed_shift_sql();
    return "je.status='Posted' AND (
        COALESCE(je.source_table,'') NOT IN ('collections','expenses','guest_deposits')
        OR EXISTS (SELECT 1 FROM journal_entries reversal WHERE reversal.reversal_of_id=je.id AND reversal.status='Posted')
        OR (je.source_table='expenses' AND EXISTS (SELECT 1 FROM expenses e WHERE e.id=je.source_id AND e.status='Recorded'))
        OR (je.source_table='collections' AND EXISTS (
            SELECT 1 FROM collections c JOIN daily_sales_reports r ON r.id=c.daily_sales_report_id
            WHERE c.id=je.source_id AND c.status='Posted' AND {$reviewed}))
        OR (je.source_table='guest_deposits' AND EXISTS (
            SELECT 1 FROM guest_deposits gd JOIN collections c ON c.id=gd.collection_id
            JOIN daily_sales_reports r ON r.id=c.daily_sales_report_id
            WHERE gd.id=je.source_id AND " . gl_posted_receipt_sql() . "))
    )";
}

function gl_source_lines(PDO $pdo, array $entry): array
{
    if ($entry['source_table'] === 'collections') {
        $stmt = $pdo->prepare('SELECT * FROM collections WHERE id=? FOR UPDATE');
        $stmt->execute([(int)$entry['source_id']]);
        $source = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$source || $source['status'] !== 'Posted') throw new RuntimeException('Only a Posted collection can be journal-posted.');
        $review = $pdo->prepare("SELECT r.id FROM daily_sales_reports r
            WHERE r.id=? AND r.status='Checked' AND r.submitted_at IS NOT NULL
              AND r.verified_at >= r.submitted_at
              AND EXISTS (SELECT 1 FROM audit_log al WHERE al.entity='daily_sales_reports'
                AND al.record_id=r.id AND al.user_id=r.created_by_user_id
                AND al.action IN ('Submit Shift Report','Resubmit Shift Report for Manager Review','Submit Manager Shift for Finalization')
                AND al.created_at>=r.submitted_at)
              AND EXISTS (
                SELECT 1
                FROM app_users report_owner
                JOIN app_roles report_owner_role ON report_owner_role.id=report_owner.role_id
                JOIN app_users report_verifier ON report_verifier.id=r.verified_by_user_id
                JOIN app_roles report_verifier_role ON report_verifier_role.id=report_verifier.role_id
                JOIN audit_log verification_event ON verification_event.entity='daily_sales_reports'
                  AND verification_event.record_id=r.id AND verification_event.user_id=r.verified_by_user_id
                  AND verification_event.created_at>=r.verified_at
                WHERE report_owner.id=r.created_by_user_id
                  AND ((report_verifier.id=report_owner.id
                        AND report_owner_role.name IN ('Admin','Manager')
                        AND verification_event.action='Self Verify Admin/Manager Shift Summary')
                    OR (report_verifier.id<>report_owner.id
                        AND report_verifier_role.name IN ('Admin','Manager')
                        AND verification_event.action IN ('Verify Staff Shift Summary','Finalize Manager Shift Summary')))
              )
            FOR UPDATE");
        $review->execute([$source['daily_sales_report_id']]);
        if (!$review->fetchColumn()) throw new RuntimeException('The shift requires submission and verification by an authorized Admin or Manager.');
        $amount = round((float)$source['amount'], 2);
        if ($amount <= 0) throw new RuntimeException('The collection total must be greater than zero.');

        $payments = [
            'Cash' => round((float)$source['cash_amount'], 2),
            'Card' => round((float)$source['card_amount'], 2),
            'Online' => round((float)$source['online_amount'], 2),
        ];
        if (min($payments) < 0) throw new RuntimeException('Negative collection payments cannot be posted.');
        $paymentTotal = round(array_sum($payments), 2);
        // Support the legacy single-method representation without changing the source row.
        if ($paymentTotal === 0.0) {
            $legacyMethod = trim((string)$source['payment_method']);
            if (isset($payments[$legacyMethod])) {
                $payments[$legacyMethod] = $amount;
                $paymentTotal = $amount;
            }
        }
        if (number_format($paymentTotal, 2, '.', '') !== number_format($amount, 2, '.', '')) {
            throw new RuntimeException('The payment breakdown does not reconcile with the collection total. Correct it before posting.');
        }

        $lines = [];
        foreach ($payments as $method => $paymentAmount) {
            if ($paymentAmount <= 0) continue;
            $cash = gl_active_mapping($pdo, 'Collections Payment', $method, 'ASSET', 'Asset');
            $lines[] = [
                'account_id' => (int)$cash['account_id'],
                'description' => 'Collection ' . $method . ' · ' . (string)$source['control_number'],
                'debit' => $paymentAmount,
                'credit' => 0.0,
            ];
        }

        $specialRemarks = [
            'Pool Towel' => ['Pool F&B', 'Pool Towel recorded under Pool F&B.'],
            'Corkage' => ['Beverage', 'Corkage recorded under Beverage.'],
            'Rental Pool Bar' => ['Pool F&B', 'Rental Pool Bar recorded under Pool F&B.'],
            'Pool + Lunch Package' => ['Entrance', 'Pool + Lunch Package recorded under Entrance.'],
        ];

        // Retrieve multiple revenue category items if present
        $itemsStmt = $pdo->prepare('SELECT * FROM collection_revenue_items WHERE collection_id = ? ORDER BY id ASC');
        $itemsStmt->execute([(int)$source['id']]);
        $revenueItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($revenueItems)) {
            $creditTotal = 0.0;
            foreach ($revenueItems as $revItem) {
                $itemAmount = round((float)$revItem['amount'], 2);
                if ($itemAmount < 0) throw new RuntimeException('Negative collection items cannot be posted.');
                if ($itemAmount == 0) continue;
                $creditTotal += $itemAmount;

                $itemCat = trim((string)$revItem['category']);
                $itemControlNumber = trim((string)($revItem['control_number'] ?? ''));
                if ($itemControlNumber === '') $itemControlNumber = (string)$source['control_number'];
                $itemRemark = '';
                if (isset($specialRemarks[$itemCat])) {
                    [$itemCat, $itemRemark] = $specialRemarks[$itemCat];
                }
                $itemOther = trim((string)($revItem['other_description'] ?? ''));
                if (strcasecmp($itemCat, 'Others') === 0 && $itemOther === '') {
                    throw new RuntimeException('Other Revenue needs a descriptive title before it can be posted.');
                }

                $isGuestDeposit = ($itemCat === 'Guest Deposit') || ($itemCat === 'Room' && (($source['room_transaction_type'] ?? '') === 'Guest Deposit'));
                if ($isGuestDeposit) {
                    $depositAccount = gl_active_mapping($pdo, 'Collections', 'Guest Deposit', 'LIABILITY', 'Liability');
                    $creditAccountId = (int)$depositAccount['account_id'];
                    $creditDesc = 'Guest Deposit Liability · ' . $itemControlNumber;
                } else {
                    $revenue = gl_active_mapping($pdo, 'Collections', $itemCat, 'REVENUE', 'Revenue');
                    $creditAccountId = (int)$revenue['account_id'];
                    $details = $itemRemark !== '' ? $itemRemark : ($itemCat === 'Others' ? 'Other Revenue: ' . $itemOther : $itemCat . ' Revenue');
                    $creditDesc = mb_substr($details . ' · ' . $itemControlNumber, 0, 255);
                }

                $lines[] = [
                    'account_id' => $creditAccountId,
                    'description' => $creditDesc,
                    'debit' => 0.0,
                    'credit' => $itemAmount,
                ];
            }
            if (number_format($creditTotal, 2, '.', '') !== number_format($amount, 2, '.', '')) {
                throw new RuntimeException('The revenue item breakdown does not reconcile with the receipt total. Correct it before posting.');
            }
        } else {
            $category = trim((string)$source['revenue_category']);
            $remark = '';
            if (isset($specialRemarks[$category])) {
                [$category, $remark] = $specialRemarks[$category];
            }
            $other = trim((string)($source['other_revenue_description'] ?? ''));
            if (strcasecmp($category, 'Others') === 0 && $other === '') {
                throw new RuntimeException('Other Revenue needs a descriptive title before it can be posted.');
            }

            $isGuestDeposit = ($category === 'Guest Deposit') || ($category === 'Room' && (($source['room_transaction_type'] ?? '') === 'Guest Deposit'));

            if ($isGuestDeposit) {
                $depositAccount = gl_active_mapping($pdo, 'Collections', 'Guest Deposit', 'LIABILITY', 'Liability');
                $creditAccountId = (int)$depositAccount['account_id'];
                $creditDescription = 'Guest Deposit Liability · ' . (string)$source['control_number'];
            } else {
                $revenue = gl_active_mapping($pdo, 'Collections', $category, 'REVENUE', 'Revenue');
                $creditAccountId = (int)$revenue['account_id'];
                $details = $remark !== '' ? $remark : ($category === 'Others' ? 'Other Revenue: ' . $other : $category . ' Revenue');
                $creditDescription = mb_substr($details . ' · ' . (string)$source['control_number'], 0, 255);
            }

            $lines[] = [
                'account_id' => $creditAccountId,
                'description' => $creditDescription,
                'debit' => 0.0,
                'credit' => $amount,
            ];
        }

        $headerDesc = 'Collection ' . $source['control_number'];
        if (!empty($revenueItems)) {
            $catNames = array_unique(array_filter(array_column($revenueItems, 'category')));
            if (count($catNames) === 1) {
                $headerDesc .= ' · ' . reset($catNames);
            } else {
                $headerDesc .= ' · Multiple (' . count($catNames) . ')';
            }
        } elseif (!empty($source['revenue_category'])) {
            $headerDesc .= ' · ' . $source['revenue_category'];
        }

        return ['date' => $source['transaction_date'], 'description' => $headerDesc, 'lines' => $lines];
    }

    if ($entry['source_table'] === 'expenses') {
        $stmt = $pdo->prepare('SELECT * FROM expenses WHERE id=? FOR UPDATE');
        $stmt->execute([(int)$entry['source_id']]);
        $source = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$source || $source['status'] !== 'Recorded') throw new RuntimeException('Only a Recorded expense can be journal-posted.');
        $amount = round((float)$source['amount'], 2);
        if ($amount <= 0) throw new RuntimeException('The expense amount must be greater than zero.');
        $expenseCategory = trim((string)$source['category']);
        try {
            $expense = gl_active_mapping($pdo, 'Expenses', $expenseCategory, (string)$source['classification'], 'Expense');
        } catch (RuntimeException $mappingError) {
            // Only free-text categories use the established miscellaneous mapping.
            if (!str_starts_with($expenseCategory, 'Others: ') || $mappingError instanceof PDOException) throw $mappingError;
            $fallbackCategory = (string)$source['classification'] === 'COS'
                ? 'Miscellaneous Direct Service Cost'
                : 'Miscellaneous Operating Expense';
            $expense = gl_active_mapping($pdo, 'Expenses', $fallbackCategory, (string)$source['classification'], 'Expense');
        }
        if ($expense['report_group'] !== $source['classification']) {
            throw new RuntimeException('The selected expense mapping does not match its COS/OPEX classification.');
        }
        $paymentRole = $source['payment_method'] === 'Credit Card' ? 'LIABILITY' : 'ASSET';
        $paymentType = $paymentRole === 'LIABILITY' ? 'Liability' : 'Asset';
        $paymentCategory = (string)$source['payment_method'];
        if (($source['voucher_type'] ?? 'Standard') === 'Check Voucher') {
            $bankName = trim((string)($source['bank_name'] ?? ''));
            if ($bankName === '') {
                throw new RuntimeException('The check voucher has no bank selected. Complete the bank details before posting.');
            }
            $paymentCategory = 'Check Voucher - ' . $bankName;
        }
        $payment = gl_active_mapping($pdo, 'Expenses Payment', $paymentCategory, $paymentRole, $paymentType);
        if (($source['voucher_type'] ?? 'Standard') === 'Check Voucher' && $payment['report_group'] !== 'Balance Sheet') {
            throw new RuntimeException('The check voucher bank mapping must use a Balance Sheet account.');
        }
        $effectivePaymentReference = trim((string)($source['payment_reference_number'] ?? '')) ?: trim((string)($source['reference_number'] ?? ''));
        $paymentDescription = match ($source['voucher_type'] ?? 'Standard') {
            'Cash Voucher' => 'Paid by Cash Voucher · Ref ' . (string)$source['reference_number'],
            'Check Voucher' => (string)$source['bank_name'] === 'Maya'
                ? 'Paid electronically via Maya · Transaction Ref ' . (string)$source['payment_reference_number'] . ' · Voucher Ref ' . (string)$source['reference_number']
                : 'Paid by Check Voucher (' . (string)$source['bank_name'] . ') · Check ' . (string)$source['check_number'] . ' · Ref ' . (string)$source['reference_number'],
            default => 'Paid by ' . $source['payment_method'] . ($effectivePaymentReference !== '' ? ' · Ref ' . $effectivePaymentReference : ''),
        };
        $lines = [
            ['account_id' => (int)$expense['account_id'], 'description' => mb_substr((string)$source['description'], 0, 255), 'debit' => $amount, 'credit' => 0.0],
            ['account_id' => (int)$payment['account_id'], 'description' => mb_substr($paymentDescription, 0, 255), 'debit' => 0.0, 'credit' => $amount],
        ];
        $entryLabel = ($source['voucher_type'] ?? 'Standard') === 'Standard'
            ? 'Expense '
            : (string)$source['voucher_type'] . ' ';
        $entryDescription = $entryLabel . $source['category'];
        if (($source['voucher_type'] ?? 'Standard') === 'Check Voucher') {
            $entryDescription .= (string)$source['bank_name'] === 'Maya'
                ? ' · Maya Transaction Ref ' . (string)$source['payment_reference_number']
                : ' · ' . (string)$source['bank_name'] . ' · Check ' . (string)$source['check_number'];
        }
        $entryDescription .= ' · ' . ((string)($source['reference_number'] ?? '') ?: ($effectivePaymentReference ?: ('#' . $source['id'])));
        return ['date' => $source['expense_date'], 'description' => $entryDescription, 'lines' => $lines];
    }

    if ($entry['source_table'] === 'stock_receipts') {
        $stmt = $pdo->prepare('SELECT sr.*,po.po_number FROM stock_receipts sr LEFT JOIN purchase_orders po ON po.id=sr.purchase_order_id WHERE sr.id=? FOR UPDATE');
        $stmt->execute([(int)$entry['source_id']]);
        $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$receipt) throw new RuntimeException('Stock receipt not found.');

        $allocations = gl_receipt_expense_allocations($pdo, (int)$entry['source_id']);
        $totalValuedCost = round(array_sum(array_column($allocations, 'amount')), 2);
        if ($totalValuedCost <= 0) {
            throw new RuntimeException('Goods receipt has no valued items to post to General Ledger.');
        }
        $receiptHeaderTotal = round((float)($receipt['total_receipt_cost'] ?? 0), 2);
        if ($receiptHeaderTotal > 0 && abs($receiptHeaderTotal - $totalValuedCost) > 0.009) {
            throw new RuntimeException('The Goods Receipt total does not reconcile to its mapped item expense allocations. Review received quantities and item costs before posting.');
        }
        $supplierStmt = $pdo->prepare("SELECT GROUP_CONCAT(DISTINCT NULLIF(TRIM(sri.supplier_name),'') ORDER BY NULLIF(TRIM(sri.supplier_name),'') SEPARATOR ' · ') FROM stock_receipt_items sri WHERE sri.receipt_id=?");
        $supplierStmt->execute([(int)$entry['source_id']]);
        $supDesc = trim((string)($supplierStmt->fetchColumn() ?: $receipt['supplier_name'] ?? ''));
        if ($supDesc === '' && !empty($receipt['purchase_order_id'])) {
            $poSupplier = $pdo->prepare('SELECT supplier_name FROM purchase_orders WHERE id=?');
            $poSupplier->execute([(int)$receipt['purchase_order_id']]);
            $supDesc = trim((string)($poSupplier->fetchColumn() ?: ''));
        }
        $supplierSuffix = $supDesc !== '' ? ' · ' . $supDesc : '';
        $poReference = trim((string)($receipt['po_number'] ?? ''));
        $poSuffix = $poReference !== '' ? ' · PO ' . $poReference : '';
        $paymentStatus = trim((string)($receipt['payment_status'] ?? ''));
        $lines = [];
        foreach ($allocations as $allocation) {
            $lines[] = [
                'account_id' => (int)$allocation['account_id'],
                'description' => 'Goods Receipt expense · ' . $allocation['category'] . ' · ' . $receipt['receipt_reference'] . $poSuffix . $supplierSuffix,
                'debit' => (float)$allocation['amount'],
                'credit' => 0.0,
            ];
        }

        if ($paymentStatus === 'Paid' || $paymentStatus === 'Unpaid') {
            $amountPaid = round((float)($receipt['amount_paid'] ?? 0), 2);
            if ($paymentStatus === 'Paid' && $amountPaid <= 0.009) $amountPaid = $totalValuedCost;
            $amountPaid = min($totalValuedCost, max(0.0, $amountPaid));
            $remainingPayable = round($totalValuedCost - $amountPaid, 2);
            if ($amountPaid > 0.009) {
                $method = trim((string)($receipt['payment_method'] ?? 'Cash')) ?: 'Cash';
                if ($method === 'Other') {
                    $accountStmt = $pdo->prepare("SELECT id AS account_id,account_code,account_name,account_type,report_group,is_active FROM chart_of_accounts WHERE id=? AND account_type='Asset' AND is_active=1 AND (account_name LIKE '%Cash%' OR account_name LIKE '%Bank%' OR account_name LIKE '%Wallet%' OR account_name LIKE '%Clearing%') LIMIT 1");
                    $accountStmt->execute([(int)($receipt['payment_account_id'] ?? 0)]);
                    $paymentMapping = $accountStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$paymentMapping) throw new RuntimeException('The selected other-payment account is no longer an active cash or bank Asset account.');
                } else {
                    $paymentMapping = gl_required_mapping($pdo, 'Purchases Payment', $method, 'ASSET', 'Asset');
                }
                $refDesc = !empty($receipt['payment_reference']) ? ' · Ref ' . $receipt['payment_reference'] : '';
                $lines[] = [
                    'account_id' => (int)$paymentMapping['account_id'],
                    'description' => 'Paid via ' . $method . ' · ' . $receipt['receipt_reference'] . $poSuffix . $refDesc . $supplierSuffix,
                    'debit' => 0.0,
                    'credit' => $amountPaid,
                ];
            }
            if ($remainingPayable > 0.009) {
                $ap = gl_required_mapping($pdo, 'Purchases', 'Supplier Invoice', 'LIABILITY', 'Liability');
                $lines[] = [
                    'account_id' => (int)$ap['account_id'],
                    'description' => 'Accounts Payable · ' . $receipt['receipt_reference'] . $poSuffix . $supplierSuffix,
                    'debit' => 0.0,
                    'credit' => $remainingPayable,
                ];
            }
        } else {
            $grni = gl_required_mapping($pdo, 'Purchases', 'Goods Receipt GRNI', 'LIABILITY', 'Liability');
            $lines[] = [
                'account_id' => (int)$grni['account_id'],
                'description' => 'Goods Receipt liability · ' . $receipt['receipt_reference'] . $poSuffix . $supplierSuffix,
                'debit' => 0.0,
                'credit' => $totalValuedCost,
            ];
        }

        $receiptDate = !empty($receipt['receipt_date']) ? substr($receipt['receipt_date'], 0, 10) : date('Y-m-d');
        $methodLabel = trim((string)($receipt['payment_method'] ?? '')) ?: ($paymentStatus === 'Unpaid' ? 'Unpaid' : 'Recorded payment');
        $paymentRef = trim((string)($receipt['payment_reference'] ?? ''));
        $description = 'Goods Receipt ' . $receipt['receipt_reference'] . $poSuffix . $supplierSuffix . ' · ' . $methodLabel;
        if ($paymentRef !== '') $description .= ' · Ref ' . $paymentRef;
        return ['date' => $receiptDate, 'description' => $description, 'lines' => $lines];
    }

    if ($entry['source_table'] === 'supplier_invoices') {
        $stmt = $pdo->prepare('SELECT * FROM supplier_invoices WHERE id=? FOR UPDATE');
        $stmt->execute([(int)$entry['source_id']]);
        $source = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$source) throw new RuntimeException('Supplier invoice not found.');
        $invoiceAmount = round((float)$source['amount'], 2);
        if ($invoiceAmount <= 0) throw new RuntimeException('The invoice amount must be greater than zero.');

        // Fetch invoice items
        $siiStmt = $pdo->prepare('
            SELECT sii.*, sr.payment_status AS receipt_payment_status
            FROM supplier_invoice_items sii
            LEFT JOIN stock_receipt_items sri ON sri.id = sii.stock_receipt_item_id
            LEFT JOIN stock_receipts sr ON sr.id = sri.receipt_id
            WHERE sii.invoice_id = ?
            ORDER BY sii.id
        ');
        $siiStmt->execute([(int)$entry['source_id']]);
        $invoiceLines = $siiStmt->fetchAll(PDO::FETCH_ASSOC);

        $ap = gl_active_mapping($pdo, 'Purchases', 'Supplier Invoice', 'LIABILITY', 'Liability');
        $supplierDesc = trim((string)($source['supplier_name'] ?? 'Supplier'));
        $lines = [];

        if (!empty($invoiceLines)) {
            $grni = gl_active_mapping($pdo, 'Purchases', 'GRNI Clearing', 'LIABILITY', 'Liability');
            $inventory = gl_active_mapping($pdo, 'Purchases', 'Inventory Recognition', 'ASSET', 'Asset');
            $varianceMapping = gl_active_mapping($pdo, 'Purchases', 'Inventory Price Variance', 'ASSET', 'Asset');
            $apLines = [];
            $totalLineAmount = 0.0;

            foreach ($invoiceLines as $invLine) {
                $grniAmt = round((float)$invLine['grni_cleared_amount'], 2);
                $lineTotal = round((float)$invLine['line_total'], 2);
                $totalLineAmount += $lineTotal;

                if (!empty($invLine['stock_receipt_item_id'])) {
                    if (($invLine['receipt_payment_status'] ?? null) === null) {
                        if ($grniAmt > 0.009) {
                            $lines[] = [
                                'account_id' => (int)$grni['account_id'],
                                'description' => 'GRNI Cleared · Inv ' . $source['invoice_number'] . ($supplierDesc !== '' ? ' · ' . $supplierDesc : ''),
                                'debit' => $grniAmt,
                                'credit' => 0.0,
                            ];
                        }
                        $adjustment = round($lineTotal - $grniAmt, 2);
                        if (abs($adjustment) > 0.009) {
                            $targetAccId = !empty($source['variance_account_id']) ? (int)$source['variance_account_id'] : (int)$varianceMapping['account_id'];
                            $lines[] = [
                                'account_id' => $targetAccId,
                                'description' => 'Cost adjustment / variance · Inv ' . $source['invoice_number'],
                                'debit' => max(0.0, $adjustment),
                                'credit' => max(0.0, -$adjustment),
                            ];
                        }
                        if ($lineTotal > 0.009) {
                            $apLines[] = [
                                'account_id' => (int)$ap['account_id'],
                                'description' => 'Accounts Payable · Inv ' . $source['invoice_number'] . ($supplierDesc !== '' ? ' · ' . $supplierDesc : ''),
                                'debit' => 0.0,
                                'credit' => $lineTotal,
                            ];
                        }
                    } else {
                        $adjustment = round($lineTotal - $grniAmt, 2);
                        if (abs($adjustment) > 0.009) {
                            $targetAccId = !empty($source['variance_account_id']) ? (int)$source['variance_account_id'] : (int)$varianceMapping['account_id'];
                            $lines[] = [
                                'account_id' => $targetAccId,
                                'description' => 'Received inventory cost adjustment · Inv ' . $source['invoice_number'],
                                'debit' => max(0.0, $adjustment),
                                'credit' => max(0.0, -$adjustment),
                            ];
                            $apLines[] = [
                                'account_id' => (int)$ap['account_id'],
                                'description' => 'Accounts Payable adjustment · Inv ' . $source['invoice_number'],
                                'debit' => max(0.0, -$adjustment),
                                'credit' => max(0.0, $adjustment),
                            ];
                        }
                    }
                } elseif ($lineTotal > 0.009) {
                    $lines[] = [
                        'account_id' => (int)$inventory['account_id'],
                        'description' => 'Inventory recognition · Inv ' . $source['invoice_number'],
                        'debit' => $lineTotal,
                        'credit' => 0.0,
                    ];
                    $apLines[] = [
                        'account_id' => (int)$ap['account_id'],
                        'description' => 'Accounts Payable · Inv ' . $source['invoice_number'] . ($supplierDesc !== '' ? ' · ' . $supplierDesc : ''),
                        'debit' => 0.0,
                        'credit' => $lineTotal,
                    ];
                }
            }

            $unallocatedAmount = round($invoiceAmount - $totalLineAmount, 2);
            if (abs($unallocatedAmount) > 0.009) {
                $lines[] = [
                    'account_id' => (int)$inventory['account_id'],
                    'description' => 'Unallocated invoice cost · Inv ' . $source['invoice_number'],
                    'debit' => max(0.0, $unallocatedAmount),
                    'credit' => max(0.0, -$unallocatedAmount),
                ];
                $apLines[] = [
                    'account_id' => (int)$ap['account_id'],
                    'description' => 'Accounts Payable adjustment · Inv ' . $source['invoice_number'],
                    'debit' => max(0.0, -$unallocatedAmount),
                    'credit' => max(0.0, $unallocatedAmount),
                ];
            }
            array_push($lines, ...$apLines);
        } else {
            // Fallback for legacy invoice without line items:
            $grniCleared = round((float)($source['total_grni_cleared'] ?? 0), 2);
            if ($grniCleared > 0) {
                $grni = gl_active_mapping($pdo, 'Purchases', 'GRNI Clearing', 'LIABILITY', 'Liability');
                $lines[] = [
                    'account_id' => (int)$grni['account_id'],
                    'description' => 'GRNI cleared · Invoice ' . $source['invoice_number'],
                    'debit' => $grniCleared,
                    'credit' => 0.0,
                ];
                $diff = round($invoiceAmount - $grniCleared, 2);
                if ($diff > 0.009) {
                    $varianceAcc = gl_active_mapping($pdo, 'Purchases', 'Inventory Price Variance', 'ASSET', 'Asset');
                    $lines[] = [
                        'account_id' => (int)$varianceAcc['account_id'],
                        'description' => 'Variance adjustment · Invoice ' . $source['invoice_number'],
                        'debit' => $diff,
                        'credit' => 0.0,
                    ];
                } elseif ($diff < -0.009) {
                    $varianceAcc = gl_active_mapping($pdo, 'Purchases', 'Inventory Price Variance', 'ASSET', 'Asset');
                    $lines[] = [
                        'account_id' => (int)$varianceAcc['account_id'],
                        'description' => 'Variance reduction · Invoice ' . $source['invoice_number'],
                        'debit' => 0.0,
                        'credit' => abs($diff),
                    ];
                }
            } else {
                $inventory = gl_active_mapping($pdo, 'Purchases', 'Inventory Recognition', 'ASSET', 'Asset');
                $lines[] = [
                    'account_id' => (int)$inventory['account_id'],
                    'description' => 'Inventory recognition · Invoice ' . $source['invoice_number'] . ($supplierDesc !== '' ? ' · ' . $supplierDesc : ''),
                    'debit' => $invoiceAmount,
                    'credit' => 0.0,
                ];
            }

            $lines[] = [
                'account_id' => (int)$ap['account_id'],
                'description' => 'Accounts Payable · Invoice ' . $source['invoice_number'] . ($supplierDesc !== '' ? ' · ' . $supplierDesc : ''),
                'debit' => 0.0,
                'credit' => $invoiceAmount,
            ];
        }

        return [
            'date' => $source['invoice_date'],
            'description' => 'Supplier Invoice ' . $source['invoice_number'] . ($supplierDesc !== '' ? ' · ' . $supplierDesc : ''),
            'lines' => $lines
        ];
    }

    if ($entry['source_table'] === 'stock_movements') {
        $stmt = $pdo->prepare('
            SELECT sm.*, ii.name AS item_name
            FROM stock_movements sm
            JOIN inventory_items ii ON ii.id = sm.inventory_item_id
            WHERE sm.id = ? FOR UPDATE
        ');
        $stmt->execute([(int)$entry['source_id']]);
        $mov = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$mov) throw new RuntimeException('Stock movement not found.');
        if (in_array($mov['movement_type'], ['Stock Out', 'stock_out'], true)) {
            throw new RuntimeException('Stock-out movements are inventory-only and cannot be posted to Journal Entries.');
        }
        $cost = round((float)$mov['total_cost'], 2);
        if ($cost <= 0) throw new RuntimeException('Stock movement cost must be greater than zero.');

        $dept = trim((string)($mov['department'] ?? 'Others'));
        $targetAccountId = (int)($mov['expense_account_id'] ?? 0);
        if (!$targetAccountId) {
            $targetAccountId = gl_resolve_account_id_by_category($pdo, 'Stock Out: ' . $dept);
        }
        if (!$targetAccountId) {
            $role = in_array($dept, ['Maintenance', 'Front Desk', 'Admin', 'Office', 'Others', 'General Resort Operations'], true) ? 'OPEX' : 'COS';
            $mapped = gl_active_mapping($pdo, 'Inventory Stock Out', $dept, $role, 'Expense');
            $targetAccountId = (int)$mapped['account_id'];
        }

        $invAsset = gl_active_mapping($pdo, 'Inventory Stock Out', 'Inventory Asset', 'ASSET', 'Asset');

        $lines = [
            [
                'account_id' => $targetAccountId,
                'description' => 'Stock out: ' . $mov['item_name'] . ' · Dept: ' . $dept,
                'debit' => $cost,
                'credit' => 0.0,
            ],
            [
                'account_id' => (int)$invAsset['account_id'],
                'description' => 'Inventory relief: ' . $mov['item_name'] . ' · Ref: ' . ($mov['reference_no'] ?: ('#' . $mov['id'])),
                'debit' => 0.0,
                'credit' => $cost,
            ],
        ];

        $mDate = !empty($mov['movement_date']) ? substr($mov['movement_date'], 0, 10) : date('Y-m-d');
        return [
            'date' => $mDate,
            'description' => 'Stock Out ' . $mov['item_name'] . ' · ' . $dept,
            'lines' => $lines
        ];
    }

    if ($entry['source_table'] === 'grni_resolutions') {
        $stmt = $pdo->prepare('SELECT * FROM grni_resolutions WHERE id = ? FOR UPDATE');
        $stmt->execute([(int)$entry['source_id']]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$res) throw new RuntimeException('GRNI resolution record not found.');
        $amt = round((float)$res['amount'], 2);
        if ($amt <= 0) throw new RuntimeException('Resolution amount must be greater than zero.');

        $grni = gl_active_mapping($pdo, 'Purchases', 'GRNI Clearing', 'LIABILITY', 'Liability');
        $lines = [
            [
                'account_id' => (int)$grni['account_id'],
                'description' => 'GRNI Resolution (' . $res['resolution_type'] . ') · ' . mb_substr($res['justification'], 0, 100),
                'debit' => $amt,
                'credit' => 0.0,
            ],
            [
                'account_id' => (int)$res['offset_account_id'],
                'description' => 'Offset account · ' . mb_substr($res['justification'], 0, 100),
                'debit' => 0.0,
                'credit' => $amt,
            ],
        ];

        return [
            'date' => $res['resolution_date'],
            'description' => 'GRNI Resolution · ' . $res['resolution_type'],
            'lines' => $lines
        ];
    }

    if ($entry['source_table'] === 'guest_deposits') {
        $stmt = $pdo->prepare('SELECT * FROM guest_deposits WHERE id=? FOR UPDATE');
        $stmt->execute([(int)$entry['source_id']]);
        $source = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$source) throw new RuntimeException('Guest deposit record not found.');

        $sourceKey = (string)($entry['source_key'] ?? '');

        if (str_starts_with($sourceKey, 'guest_deposit_earned:')) {
            $eligible = $pdo->prepare("SELECT c.id FROM collections c
                JOIN daily_sales_reports r ON r.id=c.daily_sales_report_id
                WHERE c.id=? AND " . gl_posted_receipt_sql() . " FOR UPDATE");
            $eligible->execute([$source['collection_id']]);
            if (!$eligible->fetchColumn() || !in_array($source['status'], ['Active Deposit','Earned'],true)) {
                throw new RuntimeException('This deposit requires a verified and posted collection.');
            }
            // Transition to Room Revenue when accommodation service is provided
            $parts = explode(':', $sourceKey);
            $customEarned = isset($parts[2]) ? (float)$parts[2] : 0.0;
            $amount = ($customEarned > 0) ? round($customEarned, 2) : round((float)$source['amount_received'], 2);
            if ($amount <= 0) throw new RuntimeException('The deposit amount must be greater than zero to recognize revenue.');
            $liability = gl_active_mapping($pdo, 'Guest Deposits', 'Advance Deposit', 'LIABILITY', 'Liability');
            $revenue = gl_active_mapping($pdo, 'Guest Deposits', 'Service Earned', 'REVENUE', 'Revenue');
            $lines = [
                [
                    'account_id' => (int)$liability['account_id'],
                    'description' => 'Release Guest Deposit · ' . $source['deposit_number'] . ' · ' . $source['guest_name'],
                    'debit' => $amount,
                    'credit' => 0.0,
                ],
                [
                    'account_id' => (int)$revenue['account_id'],
                    'description' => 'Room Revenue Earned · ' . $source['deposit_number'] . ' · ' . $source['accommodation_details'],
                    'debit' => 0.0,
                    'credit' => $amount,
                ],
            ];
            return [
                'date' => $source['service_earned_date'] ?: date('Y-m-d'),
                'description' => 'Service Earned · ' . $source['deposit_number'] . ' · ' . $source['guest_name'],
                'lines' => $lines
            ];
        } else {
            // Advance reservation downpayment received
            $amount = round((float)$source['amount_received'], 2);
            if ($amount <= 0) throw new RuntimeException('The received deposit amount must be greater than zero.');
            $liability = gl_active_mapping($pdo, 'Guest Deposits', 'Advance Deposit', 'LIABILITY', 'Liability');
            $payMethod = trim((string)$source['payment_method']);
            $cash = gl_active_mapping($pdo, 'Guest Deposits Payment', $payMethod !== '' ? $payMethod : 'Cash', 'ASSET', 'Asset');
            $lines = [
                [
                    'account_id' => (int)$cash['account_id'],
                    'description' => 'Guest Downpayment · ' . $source['deposit_number'] . ' · ' . $source['guest_name'],
                    'debit' => $amount,
                    'credit' => 0.0,
                ],
                [
                    'account_id' => (int)$liability['account_id'],
                    'description' => 'Guest Deposit Liability · ' . $source['deposit_number'] . ' · ' . $source['guest_name'],
                    'debit' => 0.0,
                    'credit' => $amount,
                ],
            ];
            return [
                'date' => $source['payment_date'],
                'description' => 'Guest Downpayment ' . $source['deposit_number'] . ' · ' . $source['guest_name'],
                'lines' => $lines
            ];
        }
    }

    throw new RuntimeException('This journal entry is not linked to a supported source transaction.');
}

// The advance is the parent journal. Subsequent movements reference it via source_id.
function gl_fund_account_roles(PDO $pdo): array
{
    $roles = [];
    $sql = "SELECT a.id,a.account_type,a.report_group,
        EXISTS(SELECT 1 FROM accounting_category_mappings m WHERE m.account_id=a.id
            AND m.is_active=1 AND m.module_name='Expenses Payment' AND m.account_role='ASSET') payment,
        EXISTS(SELECT 1 FROM accounting_category_mappings m WHERE m.account_id=a.id
            AND m.account_role='ASSET') assigned_asset
        FROM chart_of_accounts a WHERE a.is_active=1";
    foreach ($pdo->query($sql) as $a) {
        if ($a['account_type']==='Expense' && in_array($a['report_group'], ['COS','OPEX'], true)) {
            $roles[$a['id']] = 'expense';
        } elseif ($a['account_type']==='Asset' && $a['report_group']==='Balance Sheet' && ($a['payment'] || !$a['assigned_asset'])) {
            $roles[$a['id']] = $a['payment'] ? 'payment' : 'fund';
        }
    }
    return $roles;
}

/** Resolve the two accounts for an unused-cash return from its posted advance. */
function gl_fund_return_accounts(PDO $pdo, int $advanceId): array
{
    if (!$pdo->inTransaction()) throw new LogicException('Fund return account resolution requires a transaction.');
    $advanceStmt = $pdo->prepare("SELECT j.id FROM journal_entries j
        WHERE j.id=? AND j.source_table='manual_revolving' AND j.source_id IS NULL
          AND j.source_key LIKE 'fund:Advance:%' AND j.status='Posted'
          AND NOT EXISTS (SELECT 1 FROM journal_entries r WHERE r.reversal_of_id=j.id AND r.status='Posted')
        FOR UPDATE");
    $advanceStmt->execute([$advanceId]);
    if (!$advanceStmt->fetchColumn()) throw new RuntimeException('Choose an active, posted original revolving fund advance.');

    $returnStmt = $pdo->prepare("SELECT id FROM journal_entries WHERE source_table='manual_revolving'
        AND source_id=? AND source_key LIKE 'fund:Return:%' AND status IN ('Draft','Posted') LIMIT 1 FOR UPDATE");
    $returnStmt->execute([$advanceId]);
    if ($returnStmt->fetchColumn()) throw new RuntimeException('A cash return has already been recorded for this revolving fund advance.');

    $linesStmt = $pdo->prepare("SELECT account_id,debit_amount,credit_amount FROM journal_entry_lines
        WHERE journal_entry_id=? ORDER BY id FOR UPDATE");
    $linesStmt->execute([$advanceId]);
    $debitLines = [];
    $creditLines = [];
    foreach ($linesStmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
        if ((float)$line['debit_amount'] > 0 && (float)$line['credit_amount'] == 0.0) $debitLines[] = $line;
        elseif ((float)$line['credit_amount'] > 0 && (float)$line['debit_amount'] == 0.0) $creditLines[] = $line;
        else throw new RuntimeException('The selected advance has invalid journal lines and cannot be returned automatically.');
    }
    if (count($debitLines) !== 1 || count($creditLines) !== 1
        || round((float)$debitLines[0]['debit_amount'], 2) !== round((float)$creditLines[0]['credit_amount'], 2)) {
        throw new RuntimeException('The selected advance does not have one balanced fund and funding account.');
    }
    return [
        'debit_account_id' => (int)$creditLines[0]['account_id'],
        'credit_account_id' => (int)$debitLines[0]['account_id'],
        'original_amount' => round((float)$debitLines[0]['debit_amount'], 2),
    ];
}

function gl_validate_fund(PDO $pdo, string $kind, int $parent, string $date, int $dr, int $cr, float $amount): void
{
    if (!$pdo->inTransaction()) throw new LogicException('Fund posting requires a transaction.');
    $roles = gl_fund_account_roles($pdo);
    $expected = match ($kind) {
        'Advance' => ['fund','payment'],
        'Return' => ['payment','fund'],
        'Liquidation' => ['expense','fund'],
        'Refund' => ['fund','expense'],
        default => throw new RuntimeException('Unknown revolving transaction type.'),
    };
    if ([$roles[$dr] ?? null,$roles[$cr] ?? null] !== $expected || $amount <= 0) {
        throw new RuntimeException('Choose valid revolving accounts and a positive amount.');
    }
    if ($kind === 'Advance' && !$parent) return;
    $lock = $pdo->prepare("SELECT id FROM journal_entries WHERE id=? AND source_table='manual_revolving'
        AND source_id IS NULL AND status='Posted' AND source_key LIKE 'fund:Advance:%' FOR UPDATE");
    $lock->execute([$parent]);
    if (!$lock->fetchColumn() || $kind === 'Advance') throw new RuntimeException('Choose a posted advance.');
    // Lock current balances, excluding reversed movements. Do not allow backdated overdrafts.
    $history = $pdo->prepare("SELECT j.id,j.entry_date,l.account_id,l.debit_amount,l.credit_amount
        FROM journal_entries j JOIN journal_entry_lines l ON l.journal_entry_id=j.id
        LEFT JOIN journal_entries r ON r.reversal_of_id=j.id AND r.status='Posted'
        WHERE j.source_table='manual_revolving' AND (j.id=? OR j.source_id=?)
          AND j.status='Posted' AND r.id IS NULL FOR UPDATE");
    $history->execute([$parent,$parent]);
    $fund = null;
    $payment = null;
    $balance = [];
    foreach ($history as $line) {
        if ($line['entry_date'] > $date) throw new RuntimeException('Use a date on or after the latest fund movement.');
        $id = (int)$line['account_id'];
        if ($line['id']==$parent && $line['debit_amount']>0) $fund = $id;
        if ($line['id']==$parent && $line['credit_amount']>0) $payment = $id;
        $balance[$id] = ($balance[$id] ?? 0) + $line['debit_amount'] - $line['credit_amount'];
    }
    if ($fund !== ($kind==='Refund' ? $dr : $cr) || ($kind==='Return' && $payment !== $dr)) {
        throw new RuntimeException('Check the advance account and remaining fund or refundable expense balance.');
    }
    if (round($balance[$cr] ?? 0,2) < $amount) {
        throw new RuntimeException($kind === 'Return'
            ? 'The return amount exceeds the remaining unliquidated advance balance.'
            : 'Check the advance account and remaining fund or refundable expense balance.');
    }
}

/** Build and post a linked source draft atomically. Caller can bypass permission check for automated workflows. */
function gl_post_source_entry(PDO $pdo, int $entryId, array $user, bool $requirePermission = true): void
{
    if (!$pdo->inTransaction()) throw new LogicException('Journal posting requires an active transaction.');
    if ($requirePermission && function_exists('auth_require_permission')) {
        auth_require_permission($pdo, 'General Ledger', 'post');
    }
    $stmt = $pdo->prepare('SELECT * FROM journal_entries WHERE id=? FOR UPDATE');
    $stmt->execute([$entryId]);
    $entry = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$entry || $entry['status'] !== 'Draft') throw new RuntimeException('Only an unposted Draft entry can be posted.');
    if (in_array($entry['source_table'], ['collections','guest_deposits'], true)
        && !in_array(strtolower((string)($user['role'] ?? '')), ['manager','admin'], true)) {
        throw new RuntimeException('Only a Manager or Admin can post collections.');
    }
    $supportedTables = ['collections', 'expenses', 'supplier_invoices', 'guest_deposits', 'stock_receipts', 'stock_movements', 'grni_resolutions', 'manual_revolving', 'manual_bank_transfer'];
    if (!in_array($entry['source_table'], $supportedTables, true)) throw new RuntimeException('This draft is not linked to a supported source transaction.');
    $source = null;
    if (in_array($entry['source_table'], ['manual_revolving', 'manual_bank_transfer'], true)) {
        $linesStmt = $pdo->prepare("
            SELECT l.account_id,l.line_description,l.debit_amount,l.credit_amount,c.is_active,c.account_type
            FROM journal_entry_lines l
            JOIN chart_of_accounts c ON c.id=l.account_id
            WHERE l.journal_entry_id=? ORDER BY l.id
        ");
        $linesStmt->execute([$entryId]);
        $rows = $linesStmt->fetchAll(PDO::FETCH_ASSOC);
        $lines = [];
        foreach ($rows as $row) {
            if (!(int)$row['is_active']) throw new RuntimeException('A journal account is inactive or no longer exists.');
            if ($entry['source_table'] === 'manual_bank_transfer' && $row['account_type'] !== 'Asset') {
                throw new RuntimeException('A bank transfer must use active Asset accounts only.');
            }
            $lines[] = [
                'account_id'=>(int)$row['account_id'],
                'description'=>(string)$row['line_description'],
                'debit'=>(float)$row['debit_amount'],
                'credit'=>(float)$row['credit_amount'],
            ];
        }
        $source = [
            'date'=>$entry['entry_date'],
            'description'=>$entry['description'],
            'lines'=>$lines,
        ];
        if ($entry['source_table'] === 'manual_revolving') {
            $dr = array_values(array_filter($lines, static fn($l) => $l['debit']>0 && $l['credit']==0));
            $cr = array_values(array_filter($lines, static fn($l) => $l['credit']>0 && $l['debit']==0));
            if (count($lines)!==2 || count($dr)!==1 || count($cr)!==1) throw new RuntimeException('Invalid fund lines.');
            gl_validate_fund($pdo, explode(':',$entry['source_key'])[1] ?? '', (int)$entry['source_id'],
                $entry['entry_date'], $dr[0]['account_id'], $cr[0]['account_id'], $dr[0]['debit']);
        }
        if ($entry['source_table'] === 'manual_bank_transfer' && count($lines) !== 2) {
            throw new RuntimeException('A bank transfer must contain exactly one debit and one credit line.');
        }
        if ($entry['source_table'] === 'manual_bank_transfer') {
            $debitLines = array_values(array_filter($lines, static fn(array $line): bool => (float)$line['debit'] > 0));
            $creditLines = array_values(array_filter($lines, static fn(array $line): bool => (float)$line['credit'] > 0));
            if (count($debitLines) !== 1 || count($creditLines) !== 1 || $debitLines[0]['account_id'] === $creditLines[0]['account_id']) {
                throw new RuntimeException('A bank transfer must debit one account and credit a different account.');
            }
        }
    } else {
        $source = gl_source_lines($pdo, $entry);
    }
    if (in_array($entry['source_table'], ['expenses','collections','stock_receipts'], true)) {
        $duplicate = $pdo->prepare("SELECT id FROM journal_entries
            WHERE source_table=? AND source_id=? AND status='Posted' LIMIT 1 FOR UPDATE");
        $duplicate->execute([$entry['source_table'],$entry['source_id']]);
        if ($duplicate->fetchColumn()) throw new RuntimeException('This source has already been posted.');
    }
    foreach ($source['lines'] as $line) {
        $dr = round((float)$line['debit'],2);
        $cr = round((float)$line['credit'],2);
        if ($dr < 0 || $cr < 0 || ($dr > 0) === ($cr > 0)) {
            throw new RuntimeException('Each line must have exactly one positive debit or credit.');
        }
    }
    $debit = round(array_sum(array_column($source['lines'], 'debit')), 2);
    $credit = round(array_sum(array_column($source['lines'], 'credit')), 2);
    if (!$source['lines'] || number_format($debit, 2, '.', '') !== number_format($credit, 2, '.', '')) throw new RuntimeException('The journal entry is not balanced; no entry was posted.');

    $accountIds = array_values(array_unique(array_map(static fn($line) => (int)$line['account_id'], $source['lines'])));
    $marks = implode(',', array_fill(0, count($accountIds), '?'));
    $accountCheck = $pdo->prepare("SELECT COUNT(*) FROM chart_of_accounts WHERE is_active=1 AND id IN ({$marks})");
    $accountCheck->execute($accountIds);
    if ((int)$accountCheck->fetchColumn() !== count($accountIds)) throw new RuntimeException('A mapped account is inactive or no longer exists. Correct the mapping before posting.');

    $pdo->prepare('DELETE FROM journal_entry_lines WHERE journal_entry_id=?')->execute([$entryId]);
    $lineInsert = $pdo->prepare('INSERT INTO journal_entry_lines (journal_entry_id,account_id,line_description,debit_amount,credit_amount) VALUES (?,?,?,?,?)');
    foreach ($source['lines'] as $line) {
        $lineInsert->execute([$entryId, $line['account_id'], $line['description'], number_format($line['debit'], 2, '.', ''), number_format($line['credit'], 2, '.', '')]);
    }
    $number = in_array($entry['source_table'], ['manual_revolving', 'manual_bank_transfer'], true)
        ? $entry['entry_number']
        : sprintf('JE-%06d', $entryId);
    $update = $pdo->prepare("UPDATE journal_entries SET entry_number=?,entry_date=?,description=?,status='Posted',posted_by=?,posted_at=NOW() WHERE id=? AND status='Draft'");
    $update->execute([$number, $source['date'], mb_substr($source['description'], 0, 500), gl_actor($user), $entryId]);
    if ($update->rowCount() !== 1) throw new RuntimeException('The journal draft changed before it could be posted. Reload and try again.');
    if (function_exists('pi_audit')) pi_audit($pdo, 'Post Journal Entry', 'journal_entries', $entryId, ['source_key' => $entry['source_key'], 'debit' => $debit, 'credit' => $credit], gl_actor($user));
}

/** Try an automatic source post, optionally relying on an already-authorized workflow. */
function gl_try_auto_post_source(PDO $pdo, int $entryId, array $user, bool $requirePermission = true): ?string
{
    if ($requirePermission && !auth_user_can($pdo, 'General Ledger', 'post')) return null;
    $managedTx = !$pdo->inTransaction();
    if ($managedTx) {
        $pdo->beginTransaction();
    } else {
        $pdo->exec('SAVEPOINT gl_source_post');
    }
    try {
        gl_post_source_entry($pdo, $entryId, $user, $requirePermission);
        if ($managedTx) {
            $pdo->commit();
        } else {
            $pdo->exec('RELEASE SAVEPOINT gl_source_post');
        }
        return null;
    } catch (Throwable $e) {
        if ($managedTx) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } else {
            try { $pdo->exec('ROLLBACK TO SAVEPOINT gl_source_post'); } catch (Throwable) {}
            try { $pdo->exec('RELEASE SAVEPOINT gl_source_post'); } catch (Throwable) {}
        }
        error_log('Automatic General Ledger posting left draft ' . $entryId . ' unposted: ' . $e->getMessage());
        return $e instanceof RuntimeException ? $e->getMessage() : 'Posting validation failed.';
    }
}

/** Reverse a posted journal without altering its original history. */
function gl_reverse_entry(PDO $pdo, int $entryId, string $reason, array $user): int
{
    auth_require_permission($pdo, 'General Ledger', 'reverse');
    $stmt = $pdo->prepare('SELECT * FROM journal_entries WHERE id=? FOR UPDATE');
    $stmt->execute([$entryId]);
    $original = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$original || $original['status'] !== 'Posted' || $original['reversal_of_id'] !== null) throw new RuntimeException('Only an original Posted entry can be reversed.');
    if ($original['source_table']==='manual_revolving') {
        $parent = $original['source_id'] ?: $entryId;
        $pdo->prepare('SELECT id FROM journal_entries WHERE id=? FOR UPDATE')->execute([$parent]);
        $later = $pdo->prepare("SELECT j.id FROM journal_entries j
            LEFT JOIN journal_entries r ON r.reversal_of_id=j.id
            WHERE j.source_table='manual_revolving' AND j.source_id=? AND j.status='Posted'
            AND r.id IS NULL AND (j.entry_date>? OR (j.entry_date=? AND j.id>?) OR ?=?) AND j.id<>? FOR UPDATE");
        $later->execute([$parent,$original['entry_date'],$original['entry_date'],$entryId,$parent,$entryId,$entryId]);
        if ($later->fetchColumn()) throw new RuntimeException('Reverse later fund movements first.');
    }
    $existing = $pdo->prepare('SELECT id FROM journal_entries WHERE reversal_of_id=?');
    $existing->execute([$entryId]);
    if ($existing->fetchColumn()) throw new RuntimeException('This journal entry already has a reversal.');
    $lines = $pdo->prepare('SELECT account_id,line_description,debit_amount,credit_amount FROM journal_entry_lines WHERE journal_entry_id=? ORDER BY id');
    $lines->execute([$entryId]);
    $originalLines = $lines->fetchAll(PDO::FETCH_ASSOC);
    if (!$originalLines) throw new RuntimeException('The posted entry has no journal lines and cannot be reversed safely.');
    $originalDebit=round(array_sum(array_column($originalLines,'debit_amount')),2);
    $originalCredit=round(array_sum(array_column($originalLines,'credit_amount')),2);
    if(number_format($originalDebit,2,'.','')!==number_format($originalCredit,2,'.',''))throw new RuntimeException('The original journal lines do not balance, so a reversal cannot be created safely.');
    $number = sprintf('JE-R-%06d-%s', $entryId, date('ymdHis'));
    $insert = $pdo->prepare("INSERT INTO journal_entries (entry_number,entry_date,description,source_module,source_table,source_id,source_key,status,reversal_of_id,created_by,posted_by,posted_at) VALUES (?,?,?,?,?,?,?,'Posted',?,?,?,NOW())");
    $insert->execute([$number, date('Y-m-d'), 'Reversal of ' . $original['entry_number'] . ': ' . mb_substr($reason, 0, 350), 'General Ledger', 'journal_entries', $entryId, 'reversal:' . $entryId, $entryId, gl_actor($user), gl_actor($user)]);
    $reversalId = (int)$pdo->lastInsertId();
    $lineInsert = $pdo->prepare('INSERT INTO journal_entry_lines (journal_entry_id,account_id,line_description,debit_amount,credit_amount) VALUES (?,?,?,?,?)');
    foreach ($originalLines as $line) {
        $lineInsert->execute([$reversalId, (int)$line['account_id'], mb_substr('Reversal · ' . (string)$line['line_description'], 0, 255), $line['credit_amount'], $line['debit_amount']]);
    }
    if (function_exists('pi_audit')) pi_audit($pdo, 'Reverse Journal Entry', 'journal_entries', $entryId, ['reversal_entry_id' => $reversalId, 'reason' => $reason], gl_actor($user));
    return $reversalId;
}

/**
 * Legacy compatibility helper. Stock-out movements remain inventory-only.
 *
 * @param PDO $pdo
 * @param int $movementId
 * @param array $actorUser
 * @return int|null Always returns null because stock-outs are exempt from posting.
 */
function gl_auto_post_stock_movement(PDO $pdo, int $movementId, array $actorUser): ?int
{
    $stmt = $pdo->prepare('SELECT movement_type FROM stock_movements WHERE id = ? FOR UPDATE');
    $stmt->execute([$movementId]);
    $mov = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$mov) {
        throw new RuntimeException("Stock movement #{$movementId} not found.");
    }
    if (!in_array($mov['movement_type'], ['Stock Out', 'stock_out'], true)) {
        throw new RuntimeException('Automatic Journal Entry posting is only defined for stock-out movements.');
    }
    $pdo->prepare("UPDATE stock_movements SET gl_status = 'Exempt' WHERE id = ?")->execute([$movementId]);
    return null;
}

/**
 * Mark legacy pending stock-outs as exempt instead of posting them.
 */
function gl_process_historical_pending_stock_outs(PDO $pdo, array $actorUser): int
{
    $stmt = $pdo->prepare("
        UPDATE stock_movements
        SET gl_status = 'Exempt'
        WHERE movement_type IN ('Stock Out', 'stock_out')
          AND (gl_status IS NULL OR gl_status IN ('Pending Classification', 'Pending'))
    ");
    $stmt->execute();
    return $stmt->rowCount();
}


