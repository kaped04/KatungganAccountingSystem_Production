<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/general_ledger.php';
require_once __DIR__ . '/../app/pagination.php';

$user = auth_require_login($pdo);

$canPostGL = auth_user_can($pdo, 'General Ledger', 'post');
$canReverseGL = auth_user_can($pdo, 'General Ledger', 'reverse');
$canExportGL = auth_user_can($pdo, 'General Ledger', 'export');
$canManageMappings = auth_is_it_super_admin($pdo, $user)
    && auth_user_can($pdo, 'General Ledger', 'manage_mappings');
$canAddGL = auth_user_can($pdo, 'General Ledger', 'add');

$canViewGL = auth_user_can($pdo, 'General Ledger', 'view');
$canViewCOA = auth_user_can($pdo, 'Chart of Accounts', 'view');
$canAddCOA = auth_user_can($pdo, 'Chart of Accounts', 'add');
$canEditCOA = auth_user_can($pdo, 'Chart of Accounts', 'edit');
$canExportCOA = auth_user_can($pdo, 'Chart of Accounts', 'export');
$currencySymbol = app_currency_symbol($pdo);

$canViewReports = auth_user_can($pdo, 'Financial Reports', 'view');
$canExportReports = auth_user_can($pdo, 'Financial Reports', 'export');

if (!$canViewGL && !$canViewCOA && !$canViewReports) {
    auth_require_permission($pdo, 'General Ledger', 'view');
}

$csrf = auth_csrf_token();
$message = '';
$error = '';

// Determine current slider tab
$rawTab = trim((string)($_GET['tab'] ?? 'general-ledger'));
$isPostingMappingsTab = $rawTab === 'posting-mappings';
if ($isPostingMappingsTab && !$canManageMappings) {
    auth_deny_access($pdo, 'Access denied. Posting Mappings is restricted to the IT Super Admin.');
}
$currentTab = $isPostingMappingsTab ? 'general-ledger' : match($rawTab) {
    'financial_reports', 'financial-reports' => 'financial-reports',
    'chart_of_accounts', 'chart-of-accounts' => 'chart-of-accounts',
    default => 'general-ledger'
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && !in_array((string)($_GET['export'] ?? ''), ['gl_csv', 'coa_csv', 'fr_csv'], true)) {
    $canViewRequestedTab = match($currentTab) {
        'financial-reports' => $canViewReports,
        'chart-of-accounts' => $canViewCOA,
        default => $canViewGL,
    };
    if (!$canViewRequestedTab) {
        $fallbackTab = $canViewGL ? 'general-ledger' : ($canViewReports ? 'financial-reports' : ($canViewCOA ? 'chart-of-accounts' : ''));
        if ($fallbackTab === '') {
            auth_require_permission($pdo, 'General Ledger', 'view');
        }
        $redirectParams = $_GET;
        $redirectParams['tab'] = $fallbackTab;
        header('Location: general_ledger.php?' . http_build_query($redirectParams));
        exit;
    }
}

$types = ['Asset', 'Liability', 'Equity', 'Revenue', 'Expense'];
$groups = ['Balance Sheet', 'Revenue', 'COS', 'OPEX', 'Equity'];
$normalByType = ['Asset' => 'Debit', 'Expense' => 'Debit', 'Liability' => 'Credit', 'Equity' => 'Credit', 'Revenue' => 'Credit'];
$groupByType = ['Asset' => 'Balance Sheet', 'Liability' => 'Balance Sheet', 'Equity' => 'Equity', 'Revenue' => 'Revenue', 'Expense' => ['COS', 'OPEX']];

// ---------------------------------------------------------
// POST Handlers (GL + Chart of Accounts)
// ---------------------------------------------------------
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        auth_verify_csrf();
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'save_mapping' && !$canManageMappings) {
            auth_deny_access($pdo, 'Access denied. Posting Mappings is restricted to the IT Super Admin.');
        }
        if ($action === 'create_manual_entry') {
            auth_require_permission($pdo, 'General Ledger', 'add');
            $entryType = trim((string)($_POST['entry_type'] ?? ''));
            $entryDate = trim((string)($_POST['entry_date'] ?? date('Y-m-d')));
            $description = trim((string)($_POST['description'] ?? ''));
            $amountRaw = trim((string)($_POST['amount'] ?? ''));
            $debitAccountId = filter_var($_POST['debit_account_id'] ?? null, FILTER_VALIDATE_INT);
            $creditAccountId = filter_var($_POST['credit_account_id'] ?? null, FILTER_VALIDATE_INT);

            if (!in_array($entryType, ['Revolving', 'Bank Transfer'], true)) throw new RuntimeException('Choose a valid journal-entry type.');
            $isBankTransfer = $entryType === 'Bank Transfer';
            $date = DateTime::createFromFormat('!Y-m-d', $entryDate);
            if (!$date || $date->format('Y-m-d') !== $entryDate) throw new RuntimeException('Choose a valid transaction date.');
            if ($description === '' || mb_strlen($description) > 500) throw new RuntimeException('Enter a description of 500 characters or fewer.');
            if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $amountRaw) || (float)$amountRaw <= 0) throw new RuntimeException('Enter a positive amount with up to two decimal places.');
            if (!$isBankTransfer) {
                throw new RuntimeException('Revolving Fund Return cannot be saved or posted yet. Accountant approval is required for the debit and credit accounts and whether the return must link to its original fund advance. No journal entry was created.');
            }
            if (!$debitAccountId || !$creditAccountId) throw new RuntimeException('Choose both a debit account and a credit account.');
            if ($debitAccountId === $creditAccountId) throw new RuntimeException('Debit and credit accounts must be different accounts.');

            $reference = '';
            $sourceTable = $isBankTransfer ? 'manual_bank_transfer' : 'manual_revolving';
            $referencePrefix = $isBankTransfer ? 'TRF' : 'REV';
            $pdo->beginTransaction();
            for ($attempt = 0; $attempt < 100; $attempt++) {
                $reference = sprintf('%s-%s-%04d', $referencePrefix, date('Ymd'), random_int(1, 9999));
                $check = $pdo->prepare('SELECT 1 FROM journal_entries WHERE source_key=? LIMIT 1');
                $sourceKey = $sourceTable . ':' . $reference;
                $check->execute([$sourceKey]);
                if ($check->fetchColumn() === false) break;
                $reference = '';
            }
            if ($reference === '') throw new RuntimeException('Unable to generate a unique Revolving reference.');

            $accountQuery = $pdo->prepare('SELECT id,account_code,account_name,account_type FROM chart_of_accounts WHERE id IN (?,?) AND is_active=1');
            $accountQuery->execute([$debitAccountId,$creditAccountId]);
            $activeAccountsById = [];
            foreach ($accountQuery->fetchAll(PDO::FETCH_ASSOC) as $account) {
                $activeAccountsById[(int)$account['id']] = $account;
            }
            if (!isset($activeAccountsById[$debitAccountId]) || !isset($activeAccountsById[$creditAccountId])) {
                throw new RuntimeException('Choose two active accounts.');
            }
            if ($isBankTransfer && ($activeAccountsById[$debitAccountId]['account_type'] !== 'Asset' || $activeAccountsById[$creditAccountId]['account_type'] !== 'Asset')) {
                throw new RuntimeException('A bank transfer must move value between two active Asset accounts.');
            }

            $amount = number_format((float)$amountRaw, 2, '.', '');
            $canPost = auth_user_can($pdo, 'General Ledger', 'post');
            $status = $canPost ? 'Posted' : 'Draft';
            $entryInsert = $pdo->prepare("
                INSERT INTO journal_entries(
                    entry_number,entry_date,description,source_module,source_table,source_id,source_key,status,
                    created_by,posted_by,posted_at
                ) VALUES(?,?,?,?,? ,NULL,?,?, ?,?,?)
            ");
            $entryInsert->execute([
                $reference,$entryDate,$description,'General Ledger',$sourceTable,
                $sourceKey,$status,gl_actor($user),
                $canPost ? gl_actor($user) : null,
                $canPost ? date('Y-m-d H:i:s') : null
            ]);
            $entryId = (int)$pdo->lastInsertId();

            $lineInsert = $pdo->prepare("
                INSERT INTO journal_entry_lines(journal_entry_id,account_id,line_description,debit_amount,credit_amount)
                VALUES(?,?,?,?,?)
            ");
            $lineInsert->execute([$entryId,$debitAccountId,$description,$amount,'0.00']);
            $lineInsert->execute([$entryId,$creditAccountId,$description,'0.00',$amount]);

            pi_audit($pdo,$isBankTransfer ? 'Create Bank Transfer Journal Entry' : 'Create Revolving Journal Entry','journal_entries',$entryId,[
                'entry_type'=>$entryType,
                'reference'=>$reference,
                'debit_account'=>$activeAccountsById[$debitAccountId]['account_code'].' - '.$activeAccountsById[$debitAccountId]['account_name'],
                'credit_account'=>$activeAccountsById[$creditAccountId]['account_code'].' - '.$activeAccountsById[$creditAccountId]['account_name'],
                'amount'=>$amount,
                'status'=>$status
            ],gl_actor($user));

            $pdo->commit();
            $message = $status === 'Posted'
                ? ($isBankTransfer ? "Bank transfer {$reference} posted successfully." : "Revolving journal entry {$reference} posted successfully.")
                : ($isBankTransfer ? "Bank transfer {$reference} saved as Draft. It requires authorized posting." : "Revolving journal entry {$reference} saved as Draft. It requires authorized posting.");
            $currentTab = 'general-ledger';
        } elseif ($action === 'post_source') {
            auth_require_permission($pdo, 'General Ledger', 'post');
            $id = filter_var($_POST['entry_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) throw new RuntimeException('Choose a valid journal draft.');
            $pdo->beginTransaction();
            gl_post_source_entry($pdo, (int)$id, $user);
            $pdo->commit();
            $message = 'Journal entry posted successfully.';
            $currentTab = 'general-ledger';
        } elseif ($action === 'reverse') {
            auth_require_permission($pdo, 'General Ledger', 'reverse');
            $id = filter_var($_POST['entry_id'] ?? null, FILTER_VALIDATE_INT);
            $reason = trim((string)($_POST['reason'] ?? ''));
            if (!$id || $reason === '') throw new RuntimeException('Choose a journal entry and enter a reversal reason.');
            $pdo->beginTransaction();
            gl_reverse_entry($pdo, (int)$id, $reason, $user);
            $pdo->commit();
            $message = 'Reversal entry posted. The original journal entry remains unchanged.';
            $currentTab = 'general-ledger';
        } elseif ($action === 'save_mapping') {
            auth_require_permission($pdo, 'General Ledger', 'manage_mappings');
            $module = trim((string)($_POST['module_name'] ?? ''));
            $category = trim((string)($_POST['transaction_category'] ?? ''));
            $role = trim((string)($_POST['account_role'] ?? ''));
            $accountId = filter_var($_POST['account_id'] ?? '', FILTER_VALIDATE_INT) ?: 0;
            $createCollectionRevenue = ($_POST['create_collection_revenue'] ?? '') === '1';
            $isCollectionRevenue = $module === 'Collections' && $role === 'REVENUE';
            if ($createCollectionRevenue && !$isCollectionRevenue) throw new RuntimeException('Only Collection / Revenue mappings can be created here.');
            if ($createCollectionRevenue && ($category === '' || mb_strlen($category) > 100 || preg_match('/[[:cntrl:]]/u', $category))) {
                throw new RuntimeException('Enter a revenue category name of 1 to 100 characters without control characters.');
            }
            $allowedPaymentMaps = [
                'Collections Payment' => ['Cash'=>'ASSET','Card'=>'ASSET','Online'=>'ASSET'],
                'Expenses Payment' => ['Cash'=>'ASSET','Bank Transfer'=>'ASSET','Check'=>'ASSET','GCash'=>'ASSET','Maya'=>'ASSET','Credit Card'=>'LIABILITY','Check Voucher - Security Bank'=>'ASSET','Check Voucher - Maya'=>'ASSET'],
            ];
            $existingMap = $pdo->prepare('SELECT id,account_id,is_active,description FROM accounting_category_mappings WHERE module_name=? AND transaction_category=? AND account_role=?');
            $existingMap->execute([$module,$category,$role]);
            $existingMapRow = $existingMap->fetch(PDO::FETCH_ASSOC) ?: null;
            $mappingId = $existingMapRow['id'] ?? false;
            $isBankVoucherMap = $module === 'Expenses Payment'
                && $role === 'ASSET'
                && preg_match('/^Check Voucher - .{1,80}$/u', $category) === 1;
            $isPaymentMap = (isset($allowedPaymentMaps[$module][$category]) && $allowedPaymentMaps[$module][$category] === $role)
                || $isBankVoucherMap;
            $validSourceMap = false;
            if (in_array($module, ['Collections','Expenses'], true)) {
                $validSourceMap = $mappingId !== false || ($createCollectionRevenue && $isCollectionRevenue);
            }
            if (!$isPaymentMap && !$validSourceMap) throw new RuntimeException('This accounting mapping is not supported.');

            if ($accountId === 0) {
                $pdo->beginTransaction();
                $mappingLock = $pdo->prepare('SELECT id,account_id,is_active,description FROM accounting_category_mappings WHERE module_name=? AND transaction_category=? AND account_role=? FOR UPDATE');
                $mappingLock->execute([$module,$category,$role]);
                $mappingBefore = $mappingLock->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($mappingBefore !== null && (int)$mappingBefore['is_active'] === 1) {
                    $pdo->prepare('UPDATE accounting_category_mappings SET is_active=0 WHERE id=?')->execute([(int)$mappingBefore['id']]);
                    gl_audit_mapping_change($pdo, $user, 'Deactivate Accounting Mapping', (int)$mappingBefore['id'], [
                        'module' => $module,
                        'category' => $category,
                        'role' => $role,
                        'before' => [
                            'account_id' => (int)$mappingBefore['account_id'],
                            'is_active' => 1,
                            'description' => $mappingBefore['description'],
                        ],
                        'after' => [
                            'account_id' => (int)$mappingBefore['account_id'],
                            'is_active' => 0,
                            'description' => $mappingBefore['description'],
                        ],
                    ]);
                    $message = 'Mapping disabled. New source entries using it will remain Draft until restored.';
                } else {
                    $message = 'Mapping is already disabled or not configured.';
                }
                $pdo->commit();
            } else {
                $accountQuery = $pdo->prepare('SELECT account_type,report_group,is_active FROM chart_of_accounts WHERE id=?');
                $accountQuery->execute([$accountId]);
                $selectedAccount = $accountQuery->fetch(PDO::FETCH_ASSOC);
                if (!$selectedAccount || !(int)$selectedAccount['is_active']) throw new RuntimeException('Choose an active account.');
                $expectedType = match($role) {'REVENUE'=>'Revenue','COS','OPEX'=>'Expense','ASSET'=>'Asset','LIABILITY'=>'Liability',default=>''};
                if ($selectedAccount['account_type'] !== $expectedType) throw new RuntimeException('Choose an account of matching type.');
                if (in_array($role, ['COS','OPEX'], true) && $selectedAccount['report_group'] !== $role) throw new RuntimeException('The mapped expense account must match the COS/OPEX group.');
                if ($module === 'Collections Payment' && $role !== 'ASSET') throw new RuntimeException('Collection payment methods must map to an asset account.');

                $pdo->beginTransaction();
                $description = $isPaymentMap ? 'Payment method mapping' : null;
                if ($createCollectionRevenue) {
                    $categoryNameLock = $pdo->prepare('SELECT id FROM accounting_category_mappings WHERE module_name=? AND transaction_category=? LIMIT 1 FOR UPDATE');
                    $categoryNameLock->execute(['Collections',$category]);
                    if ($categoryNameLock->fetchColumn() !== false) {
                        throw new RuntimeException('That Collection category already has a mapping. Edit or reactivate the existing mapping instead.');
                    }
                }
                $mappingLock = $pdo->prepare('SELECT id,account_id,is_active,description FROM accounting_category_mappings WHERE module_name=? AND transaction_category=? AND account_role=? FOR UPDATE');
                $mappingLock->execute([$module,$category,$role]);
                $mappingBefore = $mappingLock->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($createCollectionRevenue && $mappingBefore !== null) {
                    throw new RuntimeException('That Collection revenue category already has a mapping. Edit or reactivate the existing mapping instead.');
                }
                if ($createCollectionRevenue) {
                    try {
                        $save = $pdo->prepare('INSERT INTO accounting_category_mappings(module_name,transaction_category,account_role,account_id,description,is_active) VALUES(?,?,?,?,?,1)');
                        $save->execute([$module,$category,$role,$accountId,null]);
                    } catch (PDOException $saveError) {
                        if (($saveError->errorInfo[0] ?? '') === '23000') {
                            throw new RuntimeException('That Collection revenue category already exists.');
                        }
                        throw $saveError;
                    }
                } else {
                    $save = $pdo->prepare('INSERT INTO accounting_category_mappings(module_name,transaction_category,account_role,account_id,description,is_active) VALUES(?,?,?,?,?,1) ON DUPLICATE KEY UPDATE account_id=VALUES(account_id),description=COALESCE(VALUES(description),description),is_active=1');
                    $save->execute([$module,$category,$role,$accountId,$description]);
                }
                $savedMap = $pdo->prepare('SELECT id FROM accounting_category_mappings WHERE module_name=? AND transaction_category=? AND account_role=?');
                $savedMap->execute([$module,$category,$role]);
                $savedMapId = (int)$savedMap->fetchColumn();
                if ($savedMapId <= 0) throw new RuntimeException('The posting mapping could not be saved.');
                $descriptionAfter = $description ?? (string)($mappingBefore['description'] ?? '');
                $before = $mappingBefore === null ? null : [
                    'account_id' => (int)$mappingBefore['account_id'],
                    'is_active' => (int)$mappingBefore['is_active'],
                    'description' => $mappingBefore['description'],
                ];
                $after = [
                    'account_id' => $accountId,
                    'is_active' => 1,
                    'description' => $descriptionAfter !== '' ? $descriptionAfter : null,
                ];
                if ($before !== $after) {
                    $mappingAction = $mappingBefore === null
                        ? 'Create Accounting Mapping'
                        : ((int)$mappingBefore['is_active'] !== 1
                            ? ((int)$mappingBefore['account_id'] !== $accountId
                                ? 'Update and Activate Accounting Mapping'
                                : 'Activate Accounting Mapping')
                            : 'Update Accounting Mapping');
                    gl_audit_mapping_change($pdo, $user, $mappingAction, $savedMapId, [
                        'module' => $module,
                        'category' => $category,
                        'role' => $role,
                        'before' => $before,
                        'after' => $after,
                    ]);
                }
                $pdo->commit();
                $message = $createCollectionRevenue ? 'Collection revenue category and account mapping created.' : 'Accounting mapping saved.';
            }
            $currentTab = 'general-ledger';
        } elseif ($action === 'add_account') {
            auth_require_permission($pdo, 'Chart of Accounts', 'add');
            $code = trim((string)($_POST['account_code'] ?? ''));
            $name = trim((string)($_POST['account_name'] ?? ''));
            $type = (string)($_POST['account_type'] ?? '');
            $group = (string)($_POST['report_group'] ?? '');
            $normal = (string)($_POST['normal_balance'] ?? '');
            $parent = filter_var($_POST['parent_account_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
            $description = trim((string)($_POST['description'] ?? ''));
            $validGroup = $type === 'Expense' ? in_array($group, ['COS', 'OPEX'], true) : ($group === ($groupByType[$type] ?? null));
            if (!preg_match('/^[A-Za-z0-9.-]{1,20}$/', $code) || $name === '' || !in_array($type, $types, true) || !$validGroup || $normal !== ($normalByType[$type] ?? null)) {
                throw new RuntimeException('Enter a valid account code, name, type, report group, and normal balance.');
            }
            if ($parent) {
                $q = $pdo->prepare('SELECT id FROM chart_of_accounts WHERE id=?'); $q->execute([$parent]);
                if (!$q->fetchColumn()) throw new RuntimeException('Choose an existing parent account.');
            }
            $pdo->beginTransaction();
            $q = $pdo->prepare('INSERT INTO chart_of_accounts(account_code,account_name,account_type,report_group,normal_balance,parent_account_id,description,is_active,is_system) VALUES(?,?,?,?,?,?,?,1,0)');
            $q->execute([$code, $name, $type, $group, $normal, $parent, $description ?: null]);
            $id = (int)$pdo->lastInsertId();
            pi_audit($pdo, 'Add Chart Account', 'chart_of_accounts', $id, ['account_code' => $code, 'account_name' => $name], gl_actor($user));
            $pdo->commit();
            $message = 'Account added successfully.';
            $currentTab = 'chart-of-accounts';
        } elseif ($action === 'edit_account') {
            auth_require_permission($pdo, 'Chart of Accounts', 'edit');
            $id = filter_var($_POST['account_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) throw new RuntimeException('Choose a valid account.');
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT * FROM chart_of_accounts WHERE id=? FOR UPDATE'); $q->execute([$id]);
            $old = $q->fetch(PDO::FETCH_ASSOC);
            if (!$old) throw new RuntimeException('Account not found.');
            $code = trim((string)($_POST['account_code'] ?? ''));
            $name = trim((string)($_POST['account_name'] ?? ''));
            $type = (string)($_POST['account_type'] ?? '');
            $group = (string)($_POST['report_group'] ?? '');
            $normal = (string)($_POST['normal_balance'] ?? '');
            $parent = filter_var($_POST['parent_account_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
            $description = trim((string)($_POST['description'] ?? ''));
            $active = isset($_POST['is_active']) ? 1 : 0;
            $validGroup = $type === 'Expense' ? in_array($group, ['COS', 'OPEX'], true) : ($group === ($groupByType[$type] ?? null));
            if (!preg_match('/^[A-Za-z0-9.-]{1,20}$/', $code) || $name === '' || !in_array($type, $types, true) || !$validGroup || $normal !== ($normalByType[$type] ?? null)) {
                throw new RuntimeException('Enter valid account details.');
            }
            if ($parent === (int)$id) throw new RuntimeException('An account cannot be its own parent.');
            if ($parent) {
                $p = $pdo->prepare('SELECT id FROM chart_of_accounts WHERE id=?'); $p->execute([$parent]);
                if (!$p->fetchColumn()) throw new RuntimeException('Choose an existing parent account.');
            }
            $cursor = $parent; $seen = [];
            $parentQuery = $pdo->prepare('SELECT parent_account_id FROM chart_of_accounts WHERE id=?');
            while ($cursor) {
                if ((int)$cursor === (int)$id) throw new RuntimeException('This parent choice would create an account hierarchy cycle.');
                if (isset($seen[(int)$cursor])) throw new RuntimeException('The selected parent already belongs to a circular hierarchy.');
                $seen[(int)$cursor] = true;
                $parentQuery->execute([$cursor]);
                $cursor = $parentQuery->fetchColumn() ?: null;
            }
            $used = $pdo->prepare("SELECT 1 FROM chart_of_accounts c WHERE c.id=? AND (EXISTS(SELECT 1 FROM journal_entry_lines l JOIN journal_entries j ON j.id=l.journal_entry_id WHERE l.account_id=c.id AND j.status='Posted') OR EXISTS(SELECT 1 FROM accounting_category_mappings m WHERE m.account_id=c.id AND m.is_active=1)) LIMIT 1");
            $used->execute([$id]);
            $hasPosted = $used->fetchColumn() !== false;
            $structuralChanged = $code !== $old['account_code'] || $name !== $old['account_name'] || $type !== $old['account_type'] || $group !== $old['report_group'] || $normal !== $old['normal_balance'] || ($parent ?: null) !== ($old['parent_account_id'] ? (int)$old['parent_account_id'] : null);
            if ($hasPosted && $structuralChanged) {
                throw new RuntimeException('This account is referenced by posted journal history or an active mapping. Core attributes are locked.');
            }
            $pdo->prepare('UPDATE chart_of_accounts SET account_code=?,account_name=?,account_type=?,report_group=?,normal_balance=?,parent_account_id=?,description=?,is_active=? WHERE id=?')->execute([$code, $name, $type, $group, $normal, $parent, $description ?: null, $active, $id]);
            pi_audit($pdo, 'Edit Chart Account', 'chart_of_accounts', (int)$id, ['account_code' => $code, 'active' => $active], gl_actor($user));
            $pdo->commit();
            $message = 'Account updated successfully.';
            $currentTab = 'chart-of-accounts';
        }
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $error = $e instanceof RuntimeException ? $e->getMessage() : 'The accounting action failed and was rolled back.';
    if (!($e instanceof RuntimeException)) error_log('Accounting action failed: ' . $e->getMessage());
}

// ---------------------------------------------------------
// General Ledger Data Query
// ---------------------------------------------------------
$glMonth = trim((string)($_GET['gl_month'] ?? ''));
$glYear = trim((string)($_GET['gl_year'] ?? ''));
$glMonth = preg_match('/^(0[1-9]|1[0-2])$/', $glMonth) ? $glMonth : '';
$glYear = preg_match('/^\d{4}$/', $glYear) && (int)$glYear >= 1000 ? $glYear : '';
$from = '';
$to = '';
if ($glYear !== '' && $glMonth !== '') {
    $from = $glYear . '-' . $glMonth . '-01';
    $to = (new DateTimeImmutable($from))->modify('last day of this month')->format('Y-m-d');
} elseif ($glYear !== '') {
    $from = $glYear . '-01-01';
    $to = $glYear . '-12-31';
}
$search = trim((string)($_GET['search'] ?? ''));

$whereGL = [];
$paramsGL = [];
$whereGL[] = "NOT EXISTS (
    SELECT 1
    FROM stock_movements stock_out
    WHERE je.source_table = 'stock_movements'
      AND stock_out.id = je.source_id
      AND stock_out.movement_type IN ('Stock Out', 'stock_out')
)";
$whereGL[] = "NOT EXISTS (
    SELECT 1
    FROM journal_entries stock_out_entry
    JOIN stock_movements stock_out ON stock_out.id = stock_out_entry.source_id
    WHERE je.reversal_of_id = stock_out_entry.id
      AND stock_out_entry.source_table = 'stock_movements'
      AND stock_out.movement_type IN ('Stock Out', 'stock_out')
)";
if ($from !== '') { $whereGL[] = 'je.entry_date >= :from_date'; $paramsGL[':from_date'] = $from; }
if ($to !== '') { $whereGL[] = 'je.entry_date <= :to_date'; $paramsGL[':to_date'] = $to; }
if ($glYear === '' && $glMonth !== '') { $whereGL[] = 'MONTH(je.entry_date) = :month'; $paramsGL[':month'] = (int)$glMonth; }
if ($search !== '') {
    $whereGL[] = '(je.entry_number LIKE :search_entry OR je.description LIKE :search_description OR je.source_module LIKE :search_module OR je.source_key LIKE :search_source)';
    $like = '%' . $search . '%';
    $paramsGL[':search_entry'] = $like; $paramsGL[':search_description'] = $like; $paramsGL[':search_module'] = $like; $paramsGL[':search_source'] = $like;
}
$filterSqlGL = $whereGL ? 'WHERE ' . implode(' AND ', $whereGL) : '';

if (isset($_GET['export']) && $_GET['export'] === 'gl_csv') {
    auth_require_permission($pdo, 'General Ledger', 'export');
    $stmt = $pdo->prepare("SELECT je.entry_number,je.entry_date,je.description,je.source_module,je.source_table,je.source_id,je.status,COALESCE(src_c.control_number,src_e.reference_number,src_e.payment_reference_number,CONCAT(je.source_table,'#',je.source_id)) source_reference,coa.account_code,coa.account_name,l.line_description,l.debit_amount,l.credit_amount
        FROM journal_entries je LEFT JOIN collections src_c ON je.source_table='collections' AND src_c.id=je.source_id LEFT JOIN expenses src_e ON je.source_table='expenses' AND src_e.id=je.source_id LEFT JOIN journal_entry_lines l ON l.journal_entry_id=je.id LEFT JOIN chart_of_accounts coa ON coa.id=l.account_id {$filterSqlGL}
        ORDER BY je.entry_date,je.id,l.id");
    $stmt->execute($paramsGL);
    $datePart = ($from ?: 'all') . '_to_' . ($to ?: 'all');
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="Katunggan_General_Ledger_' . $datePart . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
    fputcsv($out, ['Business', app_general_setting($pdo, 'business_name')]);
    fputcsv($out, ['Currency', app_general_setting($pdo, 'currency_code') . ' (' . app_currency_symbol($pdo) . ')']);
    fputcsv($out, ['Entry Number','Date','Description','Source','Source Reference','Status','Account Code','Account Name','Line Description','Debit (' . app_currency_symbol($pdo) . ')','Credit (' . app_currency_symbol($pdo) . ')']);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $debit = (float)$row['debit_amount'];
        $credit = (float)$row['credit_amount'];
        fputcsv($out, [
            $row['entry_number'],
            pi_date($row['entry_date']),
            $row['description'],
            $row['source_module'],
            $row['source_reference'],
            $row['status'],
            $row['account_code'],
            $row['account_name'],
            $row['line_description'],
            number_format($debit, 2, '.', ''),
            number_format($credit, 2, '.', '')
        ]);
    }
    fclose($out);
    exit;
}

$accounts = $pdo->query('SELECT id,account_code,account_name FROM chart_of_accounts ORDER BY account_code')->fetchAll(PDO::FETCH_ASSOC);
$activeAccounts = $pdo->query('SELECT id,account_code,account_name,account_type,report_group FROM chart_of_accounts WHERE is_active=1 ORDER BY account_code')->fetchAll(PDO::FETCH_ASSOC);
$mappingRows = [];
$paymentMappings = [];
$mappingHistory = [];
if ($canManageMappings) {
    $allMappingRows = $pdo->query("SELECT m.*,c.account_code,c.account_name,c.account_type,c.report_group,c.is_active account_active FROM accounting_category_mappings m LEFT JOIN chart_of_accounts c ON c.id=m.account_id WHERE m.module_name IN ('Collections','Expenses','Collections Payment','Expenses Payment') ORDER BY FIELD(m.module_name,'Collections','Expenses','Collections Payment','Expenses Payment'),m.account_role,m.transaction_category")->fetchAll(PDO::FETCH_ASSOC);
    $mappingRows = array_values(array_filter($allMappingRows, static fn($r) => in_array($r['module_name'], ['Collections','Expenses'], true)));
    $configuredMapKeys = [];
    foreach ($allMappingRows as $mr) $configuredMapKeys[$mr['module_name'].'|'.$mr['transaction_category'].'|'.$mr['account_role']] = $mr;
    foreach (['Collections Payment'=>['Cash'=>'ASSET','Card'=>'ASSET','Online'=>'ASSET'],'Expenses Payment'=>['Cash'=>'ASSET','Bank Transfer'=>'ASSET','Check'=>'ASSET','GCash'=>'ASSET','Maya'=>'ASSET','Credit Card'=>'LIABILITY']] as $module => $methods) {
        foreach ($methods as $method => $role) {
            $key = $module . '|' . $method . '|' . $role;
            $paymentMappings[] = $configuredMapKeys[$key] ?? [
                'id' => null, 'module_name' => $module, 'transaction_category' => $method, 'account_role' => $role,
                'account_id' => null, 'account_code' => null, 'account_name' => null, 'is_active' => 0, 'account_active' => 0
            ];
        }
    }
    $checkVoucherMapCategories = ['Check Voucher - Security Bank', 'Check Voucher - Maya'];
    foreach ($checkVoucherMapCategories as $category) {
        $key = 'Expenses Payment|' . $category . '|ASSET';
        $paymentMappings[] = $configuredMapKeys[$key] ?? [
            'id' => null, 'module_name' => 'Expenses Payment', 'transaction_category' => $category, 'account_role' => 'ASSET',
            'account_id' => null, 'account_code' => null, 'account_name' => null, 'is_active' => 0, 'account_active' => 0
        ];
    }
    foreach ($allMappingRows as $mapping) {
        if (
            $mapping['module_name'] === 'Expenses Payment' &&
            str_starts_with((string)$mapping['transaction_category'], 'Check Voucher - ') &&
            !in_array($mapping['transaction_category'], $checkVoucherMapCategories, true)
        ) {
            $paymentMappings[] = $mapping;
        }
    }
    $mappingHistoryQuery = $pdo->prepare(
        "SELECT user_id,actor,action,record_id,details,created_at
         FROM audit_log WHERE entity='accounting_category_mappings'
         ORDER BY id DESC LIMIT 100"
    );
    $mappingHistoryQuery->execute();
    $mappingHistory = $mappingHistoryQuery->fetchAll(PDO::FETCH_ASSOC);
}

$queryGL = $pdo->prepare("SELECT je.*,COALESCE(src_c.control_number,src_e.reference_number,src_e.payment_reference_number,CASE WHEN je.source_table IN ('manual_revolving','manual_bank_transfer') THEN je.entry_number ELSE CONCAT(je.source_table,'#',je.source_id) END) source_reference,
    CASE WHEN (src_c.id IS NOT NULL AND src_c.status='Posted') OR (src_e.id IS NOT NULL AND src_e.status='Recorded') OR je.source_table IN ('manual_revolving','manual_bank_transfer') THEN 1 ELSE 0 END source_eligible,
    COALESCE(la.total_debit,0) total_debit, COALESCE(la.total_credit,0) total_credit, COALESCE(la.line_count,0) line_count, rev.id reversal_id
    FROM journal_entries je
    LEFT JOIN collections src_c ON je.source_table='collections' AND src_c.id=je.source_id
    LEFT JOIN expenses src_e ON je.source_table='expenses' AND src_e.id=je.source_id
    LEFT JOIN (SELECT journal_entry_id,SUM(debit_amount) total_debit,SUM(credit_amount) total_credit,COUNT(*) line_count FROM journal_entry_lines GROUP BY journal_entry_id) la ON la.journal_entry_id=je.id
    LEFT JOIN journal_entries rev ON rev.reversal_of_id=je.id
    {$filterSqlGL}
    ORDER BY je.entry_date DESC, je.id DESC");
$queryGL->execute($paramsGL);
$allEntries = $queryGL->fetchAll(PDO::FETCH_ASSOC);

$statTotalGL = count($allEntries);
$statPostedGL = 0; $statDraftGL = 0; $statTotalDebitGL = 0.0; $statTotalCreditGL = 0.0;
foreach ($allEntries as $eRow) {
    if ($eRow['status'] === 'Posted') $statPostedGL++; else $statDraftGL++;
    $statTotalDebitGL += (float)$eRow['total_debit'];
    $statTotalCreditGL += (float)$eRow['total_credit'];
}

// ---------------------------------------------------------
// Pagination for Journal Entries
// ---------------------------------------------------------
$perPageChoiceGL = strtolower(trim((string)($_GET['per_page'] ?? $_GET['gl_per_page'] ?? '25')));
if (!in_array($perPageChoiceGL, ['10', '25', '50', '100', 'all'], true)) {
    $perPageChoiceGL = '25';
}
$perPageGL = $perPageChoiceGL === 'all' ? max(1, $statTotalGL) : (int)$perPageChoiceGL;
$pageGL = max(1, (int)($_GET['page'] ?? $_GET['gl_page'] ?? 1));
$totalPagesGL = max(1, (int)ceil($statTotalGL / $perPageGL));
if ($pageGL > $totalPagesGL) $pageGL = $totalPagesGL;
$offsetGL = ($pageGL - 1) * $perPageGL;
$displayStartGL = $statTotalGL > 0 ? $offsetGL + 1 : 0;
$displayEndGL = min($offsetGL + $perPageGL, $statTotalGL);

$entries = array_slice($allEntries, $offsetGL, $perPageGL);

function gl_get_pagination_url(int $targetPage, string $anchor = '#journal-entries-section'): string {
    global $perPageChoiceGL;
    $q = $_GET;
    unset($q['export'], $q['action']);
    $q['tab'] = 'general-ledger';
    $q['page'] = $targetPage;
    if (!empty($perPageChoiceGL) && $perPageChoiceGL !== '25') {
        $q['per_page'] = $perPageChoiceGL;
    }
    return 'general_ledger.php?' . http_build_query($q) . $anchor;
}

$entryIds = array_column($entries, 'id');
$entriesLinesMap = [];
if (!empty($entryIds)) {
    $inPlaceholders = implode(',', array_fill(0, count($entryIds), '?'));
    $linesBatchStmt = $pdo->prepare("SELECT l.*, c.account_code, c.account_name FROM journal_entry_lines l JOIN chart_of_accounts c ON c.id=l.account_id WHERE l.journal_entry_id IN ({$inPlaceholders}) ORDER BY l.journal_entry_id, l.id");
    $linesBatchStmt->execute($entryIds);
    foreach ($linesBatchStmt->fetchAll(PDO::FETCH_ASSOC) as $lRow) {
        $entriesLinesMap[(int)$lRow['journal_entry_id']][] = [
            'id' => (int)$lRow['id'],
            'account_code' => $lRow['account_code'],
            'account_name' => $lRow['account_name'],
            'description' => $lRow['line_description'] ?? '',
            'debit' => (float)$lRow['debit_amount'],
            'credit' => (float)$lRow['credit_amount']
        ];
    }
}

// ---------------------------------------------------------
// Chart of Accounts Data Query
// ---------------------------------------------------------
$searchCOA = trim((string)($_GET['coa_search'] ?? ''));
$typeCOA = (string)($_GET['coa_type'] ?? 'Asset');
$groupCOA = (string)($_GET['coa_group'] ?? '');
$activeCOA = (string)($_GET['coa_active'] ?? '');
$clausesCOA = []; $paramsCOA = [];
if ($searchCOA !== '') { $clausesCOA[] = '(c.account_code LIKE :search OR c.account_name LIKE :search)'; $paramsCOA[':search'] = '%' . $searchCOA . '%'; }
if (in_array($typeCOA, $types, true)) { $clausesCOA[] = 'c.account_type=:type'; $paramsCOA[':type'] = $typeCOA; }
if (in_array($groupCOA, $groups, true)) { $clausesCOA[] = 'c.report_group=:report_group'; $paramsCOA[':report_group'] = $groupCOA; }
if ($activeCOA === 'active') $clausesCOA[] = 'c.is_active=1';
elseif ($activeCOA === 'inactive') $clausesCOA[] = 'c.is_active=0';
$filterSqlCOA = $clausesCOA ? 'WHERE ' . implode(' AND ', $clausesCOA) : '';

if (isset($_GET['export']) && $_GET['export'] === 'coa_csv') {
    auth_require_permission($pdo, 'Chart of Accounts', 'export');
    $q = $pdo->prepare("SELECT c.account_code,c.account_name,c.account_type,c.report_group,c.normal_balance,p.account_name parent_name,c.is_active FROM chart_of_accounts c LEFT JOIN chart_of_accounts p ON p.id=c.parent_account_id {$filterSqlCOA} ORDER BY c.account_code");
    $q->execute($paramsCOA);
    $today = date('Y-m-d');
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="Katunggan_Chart_of_Accounts_' . $today . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
    fputcsv($out, ['Business', app_general_setting($pdo, 'business_name')]);
    fputcsv($out, ['Currency', app_general_setting($pdo, 'currency_code') . ' (' . app_currency_symbol($pdo) . ')']);
    fputcsv($out, ['Code', 'Account', 'Type', 'Report Group', 'Normal Balance', 'Parent Account', 'Status']);
    while ($row = $q->fetch(PDO::FETCH_ASSOC)) fputcsv($out, [$row['account_code'],$row['account_name'],$row['account_type'],$row['report_group'],$row['normal_balance'],$row['parent_name'],$row['is_active']?'Active':'Inactive']);
    fclose($out);
    exit;
}

$qCOA = $pdo->prepare("SELECT c.*,p.account_code parent_code,p.account_name parent_name,(EXISTS(SELECT 1 FROM journal_entry_lines l JOIN journal_entries j ON j.id=l.journal_entry_id WHERE l.account_id=c.id AND j.status='Posted') OR EXISTS(SELECT 1 FROM accounting_category_mappings m WHERE m.account_id=c.id AND m.is_active=1)) has_posted_history FROM chart_of_accounts c LEFT JOIN chart_of_accounts p ON p.id=c.parent_account_id {$filterSqlCOA} ORDER BY c.account_code");
$qCOA->execute($paramsCOA);
$allAccounts = $qCOA->fetchAll(PDO::FETCH_ASSOC);
$coaPagination = app_paginate(count($allAccounts), (int)($_GET['page'] ?? 1), (int)($_GET['per_page'] ?? 25));
$pagedAccounts = array_slice($allAccounts, $coaPagination['offset'], $coaPagination['per_page']);
$coaTabCounts = ['All' => (int)$pdo->query('SELECT COUNT(*) FROM chart_of_accounts')->fetchColumn()];
$coaTypeCountRows = $pdo->query('SELECT account_type, COUNT(*) AS total FROM chart_of_accounts GROUP BY account_type')->fetchAll(PDO::FETCH_ASSOC);
foreach ($coaTypeCountRows as $coaTypeCountRow) $coaTabCounts[$coaTypeCountRow['account_type']] = (int)$coaTypeCountRow['total'];

$parentAccounts = $pdo->query('SELECT id,account_code,account_name FROM chart_of_accounts ORDER BY account_code')->fetchAll(PDO::FETCH_ASSOC);

$statTotalCOA = count($allAccounts);
$statActiveCOA = 0; $statAssetsLiabCOA = 0; $statRevExpCOA = 0;
foreach ($allAccounts as $acc) {
    if ((int)$acc['is_active'] === 1) $statActiveCOA++;
    if (in_array($acc['account_type'], ['Asset', 'Liability'], true)) $statAssetsLiabCOA++;
    if (in_array($acc['account_type'], ['Revenue', 'Expense'], true)) $statRevExpCOA++;
}

// ---------------------------------------------------------
// Financial Reports Data Query
// ---------------------------------------------------------
$reportType = 'profit_loss';
$reportTitle = match ($reportType) {
    'trial_balance' => 'Trial Balance',
    'balance_sheet' => 'Balance Sheet',
    'cash_flow' => 'Cash Flow Statement',
    default => 'Statement of Profit & Loss',
};
$reportPeriod = strtolower(trim((string)($_GET['report_period'] ?? 'monthly')));
if (!in_array($reportPeriod, ['daily', 'weekly', 'monthly', 'custom', 'all'], true)) $reportPeriod = 'monthly';
$today = date('Y-m-d');
$monthDefault = date('Y-m');
$dayVal = trim((string)($_GET['day'] ?? $today));
$weekVal = trim((string)($_GET['week_of'] ?? $today));
$monthVal = trim((string)($_GET['month'] ?? $monthDefault));
$fromFR = trim((string)($_GET['from_fr'] ?? ''));
$toFR = trim((string)($_GET['to_fr'] ?? ''));
$financialReportRangeError = '';
$dateIsValid = static function (string $v, string $format): bool {
    $d = DateTime::createFromFormat('!' . $format, $v);
    return $d !== false && $d->format($format) === $v;
};

if ($reportPeriod === 'daily') {
    if (!$dateIsValid($dayVal, 'Y-m-d')) $financialReportRangeError = 'Choose a valid report date.';
    $fromFR = $dayVal;
    $toFR = $dayVal;
} elseif ($reportPeriod === 'weekly') {
    if (!$dateIsValid($weekVal, 'Y-m-d')) {
        $financialReportRangeError = 'Choose a valid date for the selected week.';
    } else {
        $weekStart = new DateTimeImmutable($weekVal);
        $weekStart = $weekStart->modify('-' . ((int)$weekStart->format('N') - 1) . ' days');
        $fromFR = $weekStart->format('Y-m-d');
        $toFR = $weekStart->modify('+6 days')->format('Y-m-d');
    }
} elseif ($reportPeriod === 'monthly') {
    if (!$dateIsValid($monthVal, 'Y-m')) {
        $financialReportRangeError = 'Choose a valid report month.';
    } else {
        $fromFR = $monthVal . '-01';
        $toFR = (new DateTimeImmutable($fromFR))->modify('last day of this month')->format('Y-m-d');
    }
} elseif ($reportPeriod === 'custom') {
    if ($fromFR === '' || $toFR === '' || !$dateIsValid($fromFR, 'Y-m-d') || !$dateIsValid($toFR, 'Y-m-d')) {
        $financialReportRangeError = 'Choose valid start and end dates.';
    } elseif ($fromFR !== '' && $toFR !== '' && $fromFR > $toFR) {
        $financialReportRangeError = 'Date From must be on or before Date To.';
    }
} else {
    $fromFR = '';
    $toFR = '';
}

if ($financialReportRangeError !== '') {
    // An invalid selection produces an empty report instead of silently changing its period.
    $fromFR = $today;
    $toFR = date('Y-m-d', strtotime($today . ' -1 day'));
    $reportPeriodLabel = 'Invalid date selection';
} elseif ($reportPeriod === 'daily') {
    $reportPeriodLabel = pi_date($fromFR);
} elseif ($reportPeriod === 'weekly') {
    $reportPeriodLabel = pi_date($fromFR) . ' to ' . pi_date($toFR);
} elseif ($reportPeriod === 'monthly') {
    $reportPeriodLabel = date('F Y', strtotime($fromFR));
} elseif ($reportPeriod === 'custom') {
    $reportPeriodLabel = $fromFR === '' && $toFR === ''
        ? 'All Dates'
        : pi_date($fromFR) . ' to ' . pi_date($toFR);
} else {
    $reportPeriodLabel = 'All Dates';
}

$reportDateRangeSql = static function (string $column) use ($fromFR, $toFR): string {
    if ($fromFR !== '' && $toFR !== '') {
        return "{$column} >= ? AND {$column} < DATE_ADD(?, INTERVAL 1 DAY)";
    }
    return "{$column} IS NOT NULL";
};
$reportDateRangeParams = $fromFR !== '' && $toFR !== '' ? [$fromFR, $toFR] : [];

$activity = $pdo->prepare("SELECT COUNT(DISTINCT je.id) entry_count,COALESCE(SUM(l.debit_amount),0) debit_total,COALESCE(SUM(l.credit_amount),0) credit_total
    FROM journal_entries je JOIN journal_entry_lines l ON l.journal_entry_id=je.id
    WHERE je.status='Posted' AND {$reportDateRangeSql('je.entry_date')}");
$activity->execute($reportDateRangeParams);
$activityStats = $activity->fetch(PDO::FETCH_ASSOC) ?: ['entry_count' => 0, 'debit_total' => 0, 'credit_total' => 0];

$balancesQuery = $pdo->prepare("SELECT c.id,c.account_code,c.account_name,c.account_type,c.report_group,c.normal_balance,
    COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN l.debit_amount ELSE 0 END),0) debit,
    COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN l.credit_amount ELSE 0 END),0) credit
    FROM chart_of_accounts c LEFT JOIN journal_entry_lines l ON l.account_id=c.id
    LEFT JOIN journal_entries je ON je.id=l.journal_entry_id AND je.status='Posted' AND {$reportDateRangeSql('je.entry_date')}
    WHERE c.report_group IN ('Revenue','COS','OPEX')
    GROUP BY c.id ORDER BY c.account_code");
$balancesQuery->execute($reportDateRangeParams);
$balances = $balancesQuery->fetchAll(PDO::FETCH_ASSOC);

// Supplement posted P&L balances from saved operational sources without invoking posting logic.
$provisionalSourceTotalsByCode = [];
$provisionalSourceCount = 0;
$sourceReportIssueCount = 0;
$collectionCategorySql = "TRIM(COALESCE(NULLIF(cri.category, ''), c.revenue_category))";
$collectionSourcesQuery = $pdo->prepare("SELECT
        c.id,c.amount AS source_amount,c.room_transaction_type,
        cri.id AS revenue_item_id,TRIM(COALESCE(NULLIF(cri.category, ''),c.revenue_category)) AS source_category,
        COALESCE(cri.amount,c.amount) AS line_amount,
        m.id AS mapping_id,coa.account_code,coa.account_type,coa.report_group
    FROM collections c
    LEFT JOIN collection_revenue_items cri ON cri.collection_id=c.id
    LEFT JOIN accounting_category_mappings m
        ON m.module_name='Collections'
        AND m.transaction_category={$collectionCategorySql}
        AND m.account_role='REVENUE'
        AND m.is_active=1
    LEFT JOIN chart_of_accounts coa ON coa.id=m.account_id AND coa.is_active=1
    WHERE c.status='Posted'
        AND {$reportDateRangeSql('c.transaction_date')}
        AND NOT EXISTS (
            SELECT 1 FROM journal_entries je
            WHERE je.source_table='collections'
                AND je.source_id=c.id
                AND je.status='Posted'
        )
    ORDER BY c.id,cri.id");
$collectionSourcesQuery->execute($reportDateRangeParams);
$processCollectionSource = static function (array $source) use (&$provisionalSourceTotalsByCode, &$provisionalSourceCount, &$sourceReportIssueCount): void {
    $sourceAmount = round((float)$source['amount'], 2);
    $detailAmount = 0.0;
    $hasRevenueItems = count($source['lines']) > 0 && $source['lines'][0]['revenue_item_id'] !== null;
    $valid = $sourceAmount > 0;
    $sourceValues = [];

    foreach ($source['lines'] as $line) {
        $lineAmount = round((float)$line['line_amount'], 2);
        $detailAmount += $lineAmount;
        if ($lineAmount < -0.009) {
            $valid = false;
        }

        $category = trim((string)($line['source_category'] ?? ''));
        if ($lineAmount <= 0.009
            || $category === 'Guest Deposit'
            || ($category === 'Room' && $source['room_transaction_type'] === 'Guest Deposit')) {
            continue;
        }
        if (empty($line['mapping_id'])
            || $line['account_type'] !== 'Revenue'
            || $line['report_group'] !== 'Revenue'
            || trim((string)$line['account_code']) === '') {
            $valid = false;
            continue;
        }
        $code = (string)$line['account_code'];
        $sourceValues[$code] = ($sourceValues[$code] ?? 0.0) + $lineAmount;
    }

    if ($hasRevenueItems && abs(round($detailAmount, 2) - $sourceAmount) > 0.009) {
        $valid = false;
    }
    if (!$valid) {
        $sourceReportIssueCount++;
        return;
    }

    if ($sourceValues !== []) {
        $provisionalSourceCount++;
        foreach ($sourceValues as $code => $amount) {
            $provisionalSourceTotalsByCode[$code] = ($provisionalSourceTotalsByCode[$code] ?? 0.0) + $amount;
        }
    }
};
$currentCollectionId = null;
$currentCollectionSource = null;
while ($sourceRow = $collectionSourcesQuery->fetch(PDO::FETCH_ASSOC)) {
    $sourceId = (int)$sourceRow['id'];
    if ($currentCollectionId !== null && $sourceId !== $currentCollectionId) {
        $processCollectionSource($currentCollectionSource);
        $currentCollectionSource = null;
    }
    if ($currentCollectionSource === null) {
        $currentCollectionSource = [
            'amount' => (float)$sourceRow['source_amount'],
            'room_transaction_type' => (string)($sourceRow['room_transaction_type'] ?? ''),
            'lines' => [],
        ];
    }
    $currentCollectionId = $sourceId;
    $currentCollectionSource['lines'][] = $sourceRow;
}
if ($currentCollectionSource !== null) {
    $processCollectionSource($currentCollectionSource);
}

$normalizedExpenseCategorySql = "CASE WHEN e.category='Café Supplies' THEN 'Cafe Supplies' ELSE e.category END";
$effectiveExpenseCategorySql = "CASE
    WHEN EXISTS (
        SELECT 1 FROM accounting_category_mappings em
        JOIN chart_of_accounts ec ON ec.id=em.account_id AND ec.is_active=1
        WHERE em.module_name='Expenses'
            AND em.transaction_category={$normalizedExpenseCategorySql}
            AND em.account_role=e.classification
            AND em.is_active=1
    ) THEN {$normalizedExpenseCategorySql}
    WHEN e.classification='COS' THEN 'Miscellaneous Direct Service Cost'
    ELSE 'Miscellaneous Operating Expense'
END";
$expenseSourcesQuery = $pdo->prepare("SELECT
        e.id,e.amount,e.classification,
        m.id AS mapping_id,coa.account_code,coa.account_type,coa.report_group
    FROM expenses e
    LEFT JOIN accounting_category_mappings m
        ON m.module_name='Expenses'
        AND m.transaction_category={$effectiveExpenseCategorySql}
        AND m.account_role=e.classification
        AND m.is_active=1
    LEFT JOIN chart_of_accounts coa ON coa.id=m.account_id AND coa.is_active=1
    WHERE e.status='Recorded'
        AND {$reportDateRangeSql('e.expense_date')}
        AND NOT EXISTS (
            SELECT 1 FROM journal_entries je
            WHERE je.source_table='expenses'
                AND je.source_id=e.id
                AND je.status='Posted'
        )
    ORDER BY e.id");
$expenseSourcesQuery->execute($reportDateRangeParams);
while ($source = $expenseSourcesQuery->fetch(PDO::FETCH_ASSOC)) {
    $amount = round((float)$source['amount'], 2);
    if ($amount <= 0
        || empty($source['mapping_id'])
        || $source['account_type'] !== 'Expense'
        || $source['report_group'] !== $source['classification']
        || !in_array($source['report_group'], ['COS', 'OPEX'], true)
        || trim((string)$source['account_code']) === '') {
        $sourceReportIssueCount++;
        continue;
    }

    $code = (string)$source['account_code'];
    $provisionalSourceTotalsByCode[$code] = ($provisionalSourceTotalsByCode[$code] ?? 0.0) + $amount;
    $provisionalSourceCount++;
}

$balancesByCode = [];
$sections = ['Revenue' => [], 'COS' => [], 'OPEX' => []];
$rawTotals = ['Revenue' => 0.0, 'COS' => 0.0, 'OPEX' => 0.0];
foreach ($balances as $row) {
    $val = $row['report_group'] === 'Revenue'
        ? (float)$row['credit'] - (float)$row['debit']
        : (float)$row['debit'] - (float)$row['credit'];
    $val = round($val + (float)($provisionalSourceTotalsByCode[$row['account_code']] ?? 0.0), 2);
    $row['value'] = $val;
    $balancesByCode[$row['account_code']] = $row;
    $sections[$row['report_group']][] = $row;
    $rawTotals[$row['report_group']] += $val;
}
foreach ($rawTotals as &$sum) $sum = round($sum, 2);
unset($sum);

// 1. REVENUE
// Show operational collection categories from the same saved source rows used by
// the dashboard, then reconcile the category rows to posted/provisional GL totals.
$revenueCategoryBaseSql = "TRIM(COALESCE(NULLIF(cri.category, ''), c.revenue_category))";
$revenueCategoryAmountSql = 'CASE WHEN cri.id IS NULL THEN c.amount ELSE cri.amount END';
$revenueCategoryRowsQuery = $pdo->prepare("SELECT
        {$revenueCategoryBaseSql} AS category,
        COALESCE(SUM({$revenueCategoryAmountSql}), 0) AS value
    FROM collections c
    LEFT JOIN collection_revenue_items cri ON cri.collection_id = c.id
    WHERE c.status = 'Posted'
        AND {$reportDateRangeSql('c.transaction_date')}
        AND LOWER(TRIM({$revenueCategoryBaseSql})) <> 'guest deposit'
        AND NOT (LOWER(TRIM({$revenueCategoryBaseSql})) = 'room' AND LOWER(TRIM(COALESCE(c.room_transaction_type, ''))) = 'guest deposit')
    GROUP BY {$revenueCategoryBaseSql}
    ORDER BY category");
$revenueCategoryRowsQuery->execute($reportDateRangeParams);
$revenueSourceTotals = [];
$revenueSourceTotal = 0.0;
$revenueAccountByCategory = [];
$revenueCategoryLabels = [];
$normalizeRevenueCategoryKey = static function (string $category): string {
    $category = trim($category);
    if (class_exists('Normalizer')) {
        $decomposedCategory = Normalizer::normalize($category, Normalizer::FORM_D);
        if (is_string($decomposedCategory)) {
            $withoutDiacritics = preg_replace('/\p{Mn}+/u', '', $decomposedCategory);
            if (is_string($withoutDiacritics)) $category = $withoutDiacritics;
        }
    } elseif (function_exists('iconv')) {
        $asciiCategory = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $category);
        if ($asciiCategory !== false) $category = str_replace(["'", '`', '^', '~', '"'], '', $asciiCategory);
    }
    return function_exists('mb_strtolower') ? mb_strtolower($category, 'UTF-8') : strtolower($category);
};
$revenueMappings = $pdo->query("SELECT m.transaction_category, coa.account_code
    FROM accounting_category_mappings m
    JOIN chart_of_accounts coa ON coa.id = m.account_id AND coa.is_active = 1
    WHERE m.module_name = 'Collections' AND m.account_role = 'REVENUE' AND m.is_active = 1
    ORDER BY m.transaction_category")->fetchAll(PDO::FETCH_ASSOC);
foreach ($revenueMappings as $mapping) {
    $category = trim((string)$mapping['transaction_category']);
    if ($category === '') continue;
    $categoryKey = $normalizeRevenueCategoryKey($category);
    $revenueCategoryLabels[$categoryKey] ??= $category;
    $revenueAccountByCategory[$categoryKey] = (string)$mapping['account_code'];
}
foreach ($revenueCategoryRowsQuery->fetchAll(PDO::FETCH_ASSOC) as $sourceCategoryRow) {
    $sourceCategory = trim((string)$sourceCategoryRow['category']);
    if ($sourceCategory === '') continue;
    $categoryKey = $normalizeRevenueCategoryKey($sourceCategory);
    $category = $revenueCategoryLabels[$categoryKey] ?? $sourceCategory;
    $revenueCategoryLabels[$categoryKey] = $category;
    $revenueSourceTotals[$category] = round(($revenueSourceTotals[$category] ?? 0.0) + (float)$sourceCategoryRow['value'], 2);
}
$revenueSourceTotal = round(array_sum($revenueSourceTotals), 2);

$revenueRowsByKey = [];
foreach ($revenueCategoryLabels as $categoryKey => $category) {
    $revenueRowsByKey[$categoryKey] = [
        'code' => $revenueAccountByCategory[$categoryKey] ?? '',
        'name' => $category,
        'remark' => '',
        'value' => 0.0,
    ];
}
foreach ($revenueSourceTotals as $category => $value) {
    $categoryKey = $normalizeRevenueCategoryKey($category);
    $revenueRowsByKey[$categoryKey] ??= [
        'code' => $revenueAccountByCategory[$categoryKey] ?? '',
        'name' => $category,
        'remark' => '',
        'value' => 0.0,
    ];
    $revenueRowsByKey[$categoryKey]['value'] = (float)$value;
}
$revenueRows = array_values($revenueRowsByKey);
$totalRevenue = (float)$rawTotals['Revenue'];
$unallocatedRevenue = round($totalRevenue - $revenueSourceTotal, 2);
if (abs($unallocatedRevenue) >= 0.005) {
    $revenueRows[] = [
        'code' => '',
        'name' => 'Other posted revenue',
        'remark' => 'Revenue not tied to an operational collection category',
        'value' => $unallocatedRevenue,
    ];
}
$totalRevenue = round(array_sum(array_column($revenueRows, 'value')), 2);

// 2. COST OF SERVICES
$cosStructure = [
    ['key' => 'food_cost',     'code' => '5000', 'name' => 'Food Cost',     'remark' => ''],
    ['key' => 'beverage_cost', 'code' => '5010', 'name' => 'Beverage Cost', 'remark' => ''],
    ['key' => 'room_cost',     'code' => '5020', 'name' => 'Room Cost',     'remark' => ''],
    ['key' => 'cafe_cost',     'code' => '5030', 'name' => 'Cafe Cost',     'remark' => ''],
    ['key' => 'souvenir_cost', 'code' => '5040', 'name' => 'Souvenir Cost', 'remark' => ''],
    ['key' => 'transpo_cost',  'code' => '5050', 'name' => 'Transpo Cost',  'remark' => 'Transportation and Tour Costs'],
];

$cosRows = [];
$totalCOS = 0.0;
$listedCosCodes = array_column($cosStructure, 'code');
foreach ($cosStructure as $item) {
    $code = $item['code'];
    $val = isset($balancesByCode[$code]) ? (float)$balancesByCode[$code]['value'] : 0.0;
    $cosRows[] = [
        'code' => $code,
        'name' => $item['name'],
        'remark' => $item['remark'],
        'value' => $val,
    ];
    $totalCOS += $val;
}

$otherCosRows = [];
$totalOtherCOS = 0.0;
foreach ($sections['COS'] as $account) {
    $code = (string)$account['account_code'];
    $value = (float)$account['value'];
    if (in_array($code, $listedCosCodes, true) || abs($value) < 0.005) continue;
    $otherCosRows[] = [
        'code' => $code,
        'name' => (string)$account['account_name'],
        'remark' => '',
        'value' => $value,
    ];
    $totalOtherCOS += $value;
}
$totalOtherCOS = round($totalOtherCOS, 2);
$totalCOS = round($totalCOS + $totalOtherCOS, 2);

// 3. OPERATING EXPENSES (Payroll, Utilities, Other Operating Expenses)
$payrollVal = isset($balancesByCode['6000']) ? (float)$balancesByCode['6000']['value'] : 0.0;
$payrollRows = [
    ['code' => '6000', 'name' => 'Payroll', 'remark' => '', 'value' => $payrollVal],
];
$totalPayroll = round($payrollVal, 2);

$elecVal = isset($balancesByCode['6010']) ? (float)$balancesByCode['6010']['value'] : 0.0;
$waterVal = isset($balancesByCode['6020']) ? (float)$balancesByCode['6020']['value'] : 0.0;
$fuelVal = isset($balancesByCode['6040']) ? (float)$balancesByCode['6040']['value'] : 0.0;
$utilityRows = [
    ['code' => '6010', 'name' => 'Electricity', 'remark' => '', 'value' => $elecVal],
    ['code' => '6020', 'name' => 'Water',       'remark' => '', 'value' => $waterVal],
    ['code' => '6040', 'name' => 'Fuel',        'remark' => 'Fuel and Transportation', 'value' => $fuelVal],
];
$totalUtilities = round($elecVal + $waterVal + $fuelVal, 2);

$listedOpexCodes = ['6000', '6010', '6020', '6040'];
$otherOpexRows = [];
$totalOtherOpex = 0.0;
foreach ($sections['OPEX'] as $account) {
    $code = (string)$account['account_code'];
    $value = (float)$account['value'];
    if (in_array($code, $listedOpexCodes, true) || abs($value) < 0.005) continue;
    $otherOpexRows[] = [
        'code' => $code,
        'name' => (string)$account['account_name'],
        'remark' => '',
        'value' => $value,
    ];
    $totalOtherOpex += $value;
}
$totalOtherOpex = round($totalOtherOpex, 2);

$totalOPEX = round($totalPayroll + $totalUtilities + $totalOtherOpex, 2);
$totalExpenses = round($totalCOS + $totalOPEX, 2);
$grossProfit = round($totalRevenue - $totalCOS, 2);
$netIncome = round($grossProfit - $totalOPEX, 2);

$draftsQuery = $pdo->prepare("SELECT
    (SELECT COUNT(*) FROM collections c WHERE c.status='Posted' AND {$reportDateRangeSql('c.transaction_date')} AND NOT EXISTS(SELECT 1 FROM journal_entries je WHERE je.source_table='collections' AND je.source_id=c.id AND je.status='Posted'))+
    (SELECT COUNT(*) FROM expenses e WHERE e.status='Recorded' AND {$reportDateRangeSql('e.expense_date')} AND NOT EXISTS(SELECT 1 FROM journal_entries je WHERE je.source_table='expenses' AND je.source_id=e.id AND je.status='Posted'))");
$draftsQuery->execute(array_merge($reportDateRangeParams, $reportDateRangeParams));
$unpostedCount = (int)$draftsQuery->fetchColumn();
$trialBalanceQuery = $pdo->prepare("
    SELECT c.id,c.account_code,c.account_name,c.account_type,c.normal_balance,
        COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN l.debit_amount ELSE 0 END),0) AS debit_total,
        COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN l.credit_amount ELSE 0 END),0) AS credit_total
    FROM chart_of_accounts c
    LEFT JOIN journal_entry_lines l ON l.account_id = c.id
    LEFT JOIN journal_entries je ON je.id = l.journal_entry_id
        AND je.status = 'Posted' AND je.entry_date <= ?
    GROUP BY c.id
    ORDER BY c.account_code
");
$trialBalanceQuery->execute([$toFR]);
$trialBalanceRows = [];
$trialBalanceDebit = 0.0;
$trialBalanceCredit = 0.0;
foreach ($trialBalanceQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $netBalance = round((float)$row['debit_total'] - (float)$row['credit_total'], 2);
    $row['debit_balance'] = max(0.0, $netBalance);
    $row['credit_balance'] = max(0.0, -$netBalance);
    if (abs($netBalance) > 0.009 || (float)$row['debit_total'] !== 0.0 || (float)$row['credit_total'] !== 0.0) {
        $trialBalanceRows[] = $row;
        $trialBalanceDebit += $row['debit_balance'];
        $trialBalanceCredit += $row['credit_balance'];
    }
}
$trialBalanceDebit = round($trialBalanceDebit, 2);
$trialBalanceCredit = round($trialBalanceCredit, 2);

$balanceSheetQuery = $pdo->prepare("
    SELECT c.id,c.account_code,c.account_name,c.account_type,c.normal_balance,
        COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN l.debit_amount ELSE 0 END),0) AS debit_total,
        COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN l.credit_amount ELSE 0 END),0) AS credit_total
    FROM chart_of_accounts c
    LEFT JOIN journal_entry_lines l ON l.account_id = c.id
    LEFT JOIN journal_entries je ON je.id = l.journal_entry_id
        AND je.status = 'Posted' AND je.entry_date <= ?
    WHERE c.account_type IN ('Asset','Liability','Equity')
    GROUP BY c.id
    ORDER BY c.account_type,c.account_code
");
$balanceSheetQuery->execute([$toFR]);
$balanceSheetRows = ['Asset' => [], 'Liability' => [], 'Equity' => []];
$balanceSheetTotals = ['Asset' => 0.0, 'Liability' => 0.0, 'Equity' => 0.0];
foreach ($balanceSheetQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $netDebit = (float)$row['debit_total'] - (float)$row['credit_total'];
    $normalBalance = strtolower((string)$row['normal_balance']);
    $row['balance'] = round($normalBalance === 'credit' ? -$netDebit : $netDebit, 2);
    if (abs($row['balance']) > 0.009) {
        $balanceSheetRows[$row['account_type']][] = $row;
        $balanceSheetTotals[$row['account_type']] += $row['balance'];
    }
}
$earningsQuery = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN c.report_group='Revenue' THEN l.credit_amount-l.debit_amount ELSE 0 END),0)
        - COALESCE(SUM(CASE WHEN c.report_group IN ('COS','OPEX') THEN l.debit_amount-l.credit_amount ELSE 0 END),0) AS current_earnings
    FROM journal_entry_lines l
    JOIN journal_entries je ON je.id=l.journal_entry_id AND je.status='Posted' AND je.entry_date <= ?
    JOIN chart_of_accounts c ON c.id=l.account_id
    WHERE c.report_group IN ('Revenue','COS','OPEX')
");
$earningsQuery->execute([$toFR]);
$currentEarnings = round((float)$earningsQuery->fetchColumn(), 2);
$balanceSheetTotals['Equity'] = round($balanceSheetTotals['Equity'] + $currentEarnings, 2);
$balanceSheetTotals['Asset'] = round($balanceSheetTotals['Asset'], 2);
$balanceSheetTotals['Liability'] = round($balanceSheetTotals['Liability'], 2);
$balanceSheetTotals['Equity'] = round($balanceSheetTotals['Equity'], 2);
$balanceSheetDifference = round($balanceSheetTotals['Asset'] - $balanceSheetTotals['Liability'] - $balanceSheetTotals['Equity'], 2);

$cashAccounts = $pdo->query("
    SELECT id,account_code,account_name
    FROM chart_of_accounts
    WHERE account_type='Asset' AND account_code LIKE '10%'
    ORDER BY account_code
")->fetchAll(PDO::FETCH_ASSOC);
$cashAccountBalanceQuery = $pdo->prepare("
    SELECT c.id,c.account_code,c.account_name,
        COALESCE(SUM(CASE WHEN je.id IS NOT NULL THEN l.debit_amount-l.credit_amount ELSE 0 END),0) balance
    FROM chart_of_accounts c
    LEFT JOIN journal_entry_lines l ON l.account_id=c.id
    LEFT JOIN journal_entries je ON je.id=l.journal_entry_id AND je.status='Posted' AND je.entry_date<=?
    WHERE c.account_type='Asset' AND c.account_code LIKE '10%'
    GROUP BY c.id ORDER BY c.account_code
");
$cashAccountBalanceQuery->execute([$toFR]);
$cashAccountBalances = $cashAccountBalanceQuery->fetchAll(PDO::FETCH_ASSOC);
$cashAccountIds = array_map(static function (array $account): int {
    return (int)$account['id'];
}, $cashAccounts);
$cashflowOpening = 0.0;
$cashflowClosing = 0.0;
$cashflowNetChange = 0.0;
$cashflowOperatingIn = 0.0;
$cashflowOperatingOut = 0.0;
$cashflowOther = 0.0;
if ($cashAccountIds !== []) {
    $cashMarks = implode(',', array_fill(0, count($cashAccountIds), '?'));
    $cashBalanceSql = "
        SELECT COALESCE(SUM(l.debit_amount-l.credit_amount),0)
        FROM journal_entry_lines l
        JOIN journal_entries je ON je.id=l.journal_entry_id AND je.status='Posted' %s
        WHERE l.account_id IN ({$cashMarks}) %s
    ";
    $openingQuery = $pdo->prepare(sprintf($cashBalanceSql, 'AND je.entry_date < ?', ''));
    $openingQuery->execute(array_merge([$fromFR], $cashAccountIds));
    $cashflowOpening = round((float)$openingQuery->fetchColumn(), 2);
    $closingQuery = $pdo->prepare(sprintf($cashBalanceSql, 'AND je.entry_date <= ?', ''));
    $closingQuery->execute(array_merge([$toFR], $cashAccountIds));
    $cashflowClosing = round((float)$closingQuery->fetchColumn(), 2);
    $periodQuery = $pdo->prepare("
        SELECT COALESCE(NULLIF(je.source_table,''),'manual') AS source_table,
            SUM(l.debit_amount-l.credit_amount) AS net_cash
        FROM journal_entry_lines l
        JOIN journal_entries je ON je.id=l.journal_entry_id
        WHERE je.status='Posted' AND je.entry_date BETWEEN ? AND ?
            AND l.account_id IN ({$cashMarks})
        GROUP BY COALESCE(NULLIF(je.source_table,''),'manual')
    ");
    $periodQuery->execute(array_merge([$fromFR, $toFR], $cashAccountIds));
    $operatingSources = ['collections','guest_deposits','expenses','supplier_invoices','stock_receipts'];
    foreach ($periodQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $movement = round((float)$row['net_cash'], 2);
        if (in_array((string)$row['source_table'], $operatingSources, true)) {
            if ($movement >= 0) {
                $cashflowOperatingIn += $movement;
            } else {
                $cashflowOperatingOut += abs($movement);
            }
        } else {
            $cashflowOther += $movement;
        }
    }
    $cashflowOperatingIn = round($cashflowOperatingIn, 2);
    $cashflowOperatingOut = round($cashflowOperatingOut, 2);
    $cashflowOther = round($cashflowOther, 2);
    $cashflowNetChange = round($cashflowClosing - $cashflowOpening, 2);
}
$generatedAt = date('Y-m-d H:i:s');

if (isset($_GET['export']) && $_GET['export'] === 'fr_csv') {
    auth_require_permission($pdo, 'Financial Reports', 'export');
    header('Content-Type: text/csv; charset=UTF-8');
    if ($reportType !== 'profit_loss') {
        $reportTitles = [
            'trial_balance' => 'Trial_Balance',
            'balance_sheet' => 'Balance_Sheet',
            'cash_flow' => 'Cash_Flow',
        ];
        $reportFilePeriod = $reportType === 'cash_flow'
            ? 'from_' . $fromFR . '_to_' . $toFR
            : 'as_of_' . $toFR;
        header('Content-Disposition: attachment; filename="Katunggan_' . $reportTitles[$reportType] . '_' . $reportFilePeriod . '.csv"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
        fputcsv($out, ['Business', app_general_setting($pdo, 'business_name')]);
        fputcsv($out, ['Currency', app_general_setting($pdo, 'currency_code') . ' (' . app_currency_symbol($pdo) . ')']);
        if ($reportType === 'trial_balance') {
            fputcsv($out, ['Trial Balance as of ' . pi_date($toFR)]);
            fputcsv($out, ['Account Code', 'Account Name', 'Account Type', 'Debit Balance (' . app_currency_symbol($pdo) . ')', 'Credit Balance (' . app_currency_symbol($pdo) . ')']);
            foreach ($trialBalanceRows as $row) {
                fputcsv($out, [$row['account_code'], $row['account_name'], $row['account_type'], number_format($row['debit_balance'], 2, '.', ''), number_format($row['credit_balance'], 2, '.', '')]);
            }
            fputcsv($out, ['TOTAL', '', '', number_format($trialBalanceDebit, 2, '.', ''), number_format($trialBalanceCredit, 2, '.', '')]);
        } elseif ($reportType === 'balance_sheet') {
            fputcsv($out, ['Balance Sheet as of ' . pi_date($toFR)]);
            fputcsv($out, ['Section', 'Account Code', 'Account Name', 'Balance (' . app_currency_symbol($pdo) . ')']);
            foreach (['Asset' => 'Assets', 'Liability' => 'Liabilities', 'Equity' => 'Equity'] as $type => $label) {
                fputcsv($out, [$label]);
                foreach ($balanceSheetRows[$type] as $row) {
                    fputcsv($out, [$label, $row['account_code'], $row['account_name'], number_format($row['balance'], 2, '.', '')]);
                }
                if ($type === 'Equity') {
                    fputcsv($out, [$label, '', 'Unclosed earnings', number_format($currentEarnings, 2, '.', '')]);
                }
                fputcsv($out, ['Total ' . $label, '', '', number_format($balanceSheetTotals[$type], 2, '.', '')]);
            }
            fputcsv($out, ['Balance check (Assets - Liabilities - Equity)', '', '', number_format($balanceSheetDifference, 2, '.', '')]);
        } else {
            fputcsv($out, ['Cash Flow Statement', pi_date($fromFR) . ' to ' . pi_date($toFR)]);
            fputcsv($out, ['Line Item', 'Amount (' . app_currency_symbol($pdo) . ')']);
            fputcsv($out, ['Operating cash inflows', number_format($cashflowOperatingIn, 2, '.', '')]);
            fputcsv($out, ['Operating cash outflows', number_format($cashflowOperatingOut, 2, '.', '')]);
            fputcsv($out, ['Net operating cash flow', number_format($cashflowOperatingIn - $cashflowOperatingOut, 2, '.', '')]);
            fputcsv($out, ['Other / unclassified cash activity', number_format($cashflowOther, 2, '.', '')]);
            fputcsv($out, ['Net change in cash and cash equivalents', number_format($cashflowNetChange, 2, '.', '')]);
            fputcsv($out, ['Opening cash and cash equivalents', number_format($cashflowOpening, 2, '.', '')]);
            fputcsv($out, ['Closing cash and cash equivalents', number_format($cashflowClosing, 2, '.', '')]);
            fputcsv($out, []);
            fputcsv($out, ['Cash and cash equivalents by account as of ' . pi_date($toFR)]);
            fputcsv($out, ['Account Code', 'Account Name', 'Balance (' . app_currency_symbol($pdo) . ')']);
            foreach ($cashAccountBalances as $cashAccount) {
                fputcsv($out, [$cashAccount['account_code'], $cashAccount['account_name'], number_format((float)$cashAccount['balance'], 2, '.', '')]);
            }
            fputcsv($out, ['Total Cash and Cash Equivalents', '', number_format($cashflowClosing, 2, '.', '')]);
        }
        fclose($out);
        exit;
    }
    $reportFilePeriod = preg_replace('/[^A-Za-z0-9_-]+/', '_', $reportPeriodLabel);
    header('Content-Disposition: attachment; filename="Katunggan_Profit_and_Loss_' . $reportFilePeriod . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
    fputcsv($out, [app_general_setting($pdo, 'business_name') . ' - Statement of Profit & Loss']);
    fputcsv($out, ['Currency', app_general_setting($pdo, 'currency_code') . ' (' . app_currency_symbol($pdo) . ')']);
    fputcsv($out, ['Reporting Period', $reportPeriodLabel]);
    fputcsv($out, ['Generated', $generatedAt]);
    fputcsv($out, []);

    // 1. REVENUE
    fputcsv($out, ['1. REVENUE']);
    foreach ($revenueRows as $line) {
        fputcsv($out, [$line['name'], number_format($line['value'], 2, '.', ''), $line['remark']]);
    }
    fputcsv($out, ['TOTAL REVENUE', number_format($totalRevenue, 2, '.', '')]);
    fputcsv($out, []);

    // 2. COST OF SERVICES
    fputcsv($out, ['2. COST OF SERVICES']);
    foreach ($cosRows as $line) {
        fputcsv($out, [$line['name'], number_format($line['value'], 2, '.', ''), $line['remark']]);
    }
    fputcsv($out, ['OTHER COST OF SERVICES']);
    foreach ($otherCosRows as $line) {
        fputcsv($out, [$line['name'], number_format($line['value'], 2, '.', ''), $line['remark']]);
    }
    fputcsv($out, ['TOTAL OTHER COST OF SERVICES', number_format($totalOtherCOS, 2, '.', '')]);
    fputcsv($out, ['TOTAL COST OF SERVICES', number_format($totalCOS, 2, '.', '')]);
    fputcsv($out, []);

    // 3. OPERATING EXPENSES
    fputcsv($out, ['3. OPERATING EXPENSES']);
    fputcsv($out, ['PAYROLL']);
    foreach ($payrollRows as $line) {
        fputcsv($out, [$line['name'], number_format($line['value'], 2, '.', ''), $line['remark']]);
    }
    fputcsv($out, ['TOTAL PAYROLL', number_format($totalPayroll, 2, '.', '')]);

    fputcsv($out, ['UTILITIES']);
    foreach ($utilityRows as $line) {
        fputcsv($out, [$line['name'], number_format($line['value'], 2, '.', ''), $line['remark']]);
    }
    fputcsv($out, ['TOTAL UTILITIES', number_format($totalUtilities, 2, '.', '')]);

    fputcsv($out, ['OTHER OPERATING EXPENSES']);
    foreach ($otherOpexRows as $line) {
        fputcsv($out, [$line['name'], number_format($line['value'], 2, '.', ''), $line['remark']]);
    }
    fputcsv($out, ['TOTAL OTHER OPERATING EXPENSES', number_format($totalOtherOpex, 2, '.', '')]);
    fputcsv($out, ['TOTAL OPERATING EXPENSES', number_format($totalOPEX, 2, '.', '')]);
    fputcsv($out, ['TOTAL EXPENSES', number_format($totalExpenses, 2, '.', '')]);
    fputcsv($out, ['GROSS PROFIT', number_format($grossProfit, 2, '.', '')]);
    fputcsv($out, ['NET INCOME', number_format($netIncome, 2, '.', '')]);
    fputcsv($out, []);

    fclose($out);
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= app_page_title($pdo, 'Accounting & Financial Ledger') ?></title>
    <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">
    <link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>">
    <link rel="stylesheet" href="css/collections.css?v=20261223_01">
    <link rel="stylesheet" href="css/accounting.css?v=<?= filemtime(__DIR__ . '/css/accounting.css') ?>">
</head>
<body>
<div class="page-layout">
    <?php require __DIR__ . '/../app/sidebar.php'; ?>

    <main class="main-content accounting-page">
        <?php require __DIR__ . '/../app/header.php'; ?>

        <div class="accounting-print-header">
            <h2><?= gl_h(mb_strtoupper(app_general_setting($pdo, 'business_name'), 'UTF-8')) ?></h2>
            <?php if (($businessContactLine = app_business_contact_line($pdo)) !== ''): ?><div class="print-contact"><?= $businessContactLine ?></div><?php endif; ?>
            <h3><?= $currentTab === 'chart-of-accounts' ? 'CHART OF ACCOUNTS CATALOG' : ($currentTab === 'financial-reports' ? gl_h(strtoupper($reportTitle)) : 'GENERAL LEDGER AUDIT REPORT') ?></h3>
            <div class="print-meta">
                <span>Date: <strong><?= gl_h(app_format_date(date('Y-m-d'), $pdo)) ?></strong></span>
                <?php if ($currentTab === 'financial-reports'): ?>
                    <span>Reporting Period: <strong><?= gl_h($reportPeriodLabel) ?></strong></span>
                <?php else: ?>
                    <span>Active Tab: <strong id="printActiveTab"><?= match($currentTab) {'chart-of-accounts'=>'Chart of Accounts',default=>'General Ledger'} ?></strong></span>
                <?php endif; ?>
            </div>
        </div>

        <header class="page-header">
            <div>
                <h1 class="page-title">Accounting Management</h1>
                <p class="page-description">General ledger traceability, chart of accounts, and financial statements based on posted accounting activity.</p>
            </div>
            <div class="header-actions" id="accountingHeaderActions">
                <?php if ($canAddCOA): ?>
                    <button type="button" class="btn btn-primary" id="openAddAccountBtn" style="display: none;">+ Add Account</button>
                <?php endif; ?>
                <?php if ($canAddGL): ?>
                    <button type="button" class="btn btn-primary" id="openAddJournalBtn" style="display: <?= $currentTab === 'general-ledger' ? 'inline-flex' : 'none' ?>;">+ Add</button>
                <?php endif; ?>
            </div>
        </header>

        <!-- Segmented Tab Slider Control -->
        <?php if ($currentTab !== 'financial-reports'): ?>
        <div class="accounting-slider-container">
            <div class="accounting-slider" role="tablist" id="accountingSlider">
                <a href="general_ledger.php?tab=general-ledger" class="accounting-slider-btn <?= $currentTab === 'general-ledger' ? 'active' : '' ?>" data-tab="general-ledger" role="tab" aria-selected="<?= $currentTab === 'general-ledger' ? 'true' : 'false' ?>" aria-controls="pane-general-ledger">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"></path>
                        <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"></path>
                    </svg>
                    <span>General Ledger</span>
                </a>

                <a href="general_ledger.php?tab=chart-of-accounts" class="accounting-slider-btn <?= $currentTab === 'chart-of-accounts' ? 'active' : '' ?>" data-tab="chart-of-accounts" role="tab" aria-selected="<?= $currentTab === 'chart-of-accounts' ? 'true' : 'false' ?>" aria-controls="pane-chart-of-accounts">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="18" y1="20" x2="18" y2="10"></line>
                        <line x1="12" y1="20" x2="12" y2="4"></line>
                        <line x1="6" y1="20" x2="6" y2="14"></line>
                    </svg>
                    <span>Chart of Accounts</span>
                </a>

                <span class="accounting-slider-pill" id="sliderPill"></span>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($message !== ''): ?>
            <div class="notice notice-success" role="status"><?= gl_h($message) ?></div>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <div class="notice notice-error" role="alert"><?= gl_h($error) ?></div>
        <?php endif; ?>

        <!-- ============================================================== -->
        <!-- PANE 1: GENERAL LEDGER                                         -->
        <!-- ============================================================== -->
        <div id="pane-general-ledger" class="accounting-pane <?= $currentTab === 'general-ledger' ? 'active' : '' ?>">
            <!-- Collapsible Posting Mappings Panel -->
            <?php if ($canManageMappings): ?>
                <details class="posting-mappings-panel" <?= ($isPostingMappingsTab || (isset($_POST['action']) && $_POST['action'] === 'save_mapping')) ? 'open' : '' ?>>
                    <summary class="posting-mappings-summary">
                        <div class="summary-heading-box">
                            <h2 class="summary-heading-title">
                                Posting Mappings
                                <span class="status-pill status-other" style="font-size: 11px;">Configuration</span>
                            </h2>
                            <p class="summary-heading-subtitle">Map transaction categories and payment methods to active accounts. Click to expand.</p>
                        </div>
                        <span class="toggle-chevron">
                            <span>Configure Mappings</span>
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
                        </span>
                    </summary>

                    <div class="table-wrap" style="padding: 16px 20px;">
                        <table class="data-table accounting-table mapping-table">
                            <thead>
                                <tr>
                                    <th>Source</th>
                                    <th>Category / Payment Method</th>
                                    <th>Account Role</th>
                                    <th>Mapped Account</th>
                                    <th>Status</th>
                                    <th style="width: 90px;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach (array_merge($mappingRows, $paymentMappings) as $mapIndex => $mapping):
                                $mod = (string)$mapping['module_name'];
                                $role = (string)$mapping['account_role'];
                                $mapType = match($role) {'REVENUE'=>'Revenue','COS','OPEX'=>'Expense','ASSET'=>'Asset','LIABILITY'=>'Liability',default=>''};
                                $isActiveMap = (int)($mapping['is_active'] ?? 0) === 1 && (int)($mapping['account_active'] ?? 0) === 1;
                                $mapFormId = 'mapping-form-' . $mapIndex;
                            ?>
                                <tr>
                                    <td><strong><?= gl_h($mod) ?></strong></td>
                                    <td><?= gl_h($mapping['transaction_category']) ?></td>
                                    <td><span class="type-pill type-<?= strtolower($mapType) ?>"><?= gl_h($role) ?></span></td>
                                    <td>
                                        <select name="account_id" form="<?= gl_h($mapFormId) ?>" style="font-size: 12.5px;">
                                            <option value="">Choose active account</option>
                                            <?php foreach ($activeAccounts as $account):
                                                if ($account['account_type'] !== $mapType) continue;
                                                if (in_array($role, ['COS', 'OPEX'], true) && $account['report_group'] !== $role) continue;
                                            ?>
                                                <option value="<?= $account['id'] ?>" <?= (int)($mapping['account_id'] ?? 0) === (int)$account['id'] ? 'selected' : '' ?>>
                                                    <?= gl_h($account['account_code'] . ' · ' . $account['account_name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
                                    <td>
                                        <?= $isActiveMap ? '<span class="status-pill status-posted">Active</span>' : '<span class="status-pill status-cancelled">Not configured</span>' ?>
                                    </td>
                                    <td>
                                        <form id="<?= gl_h($mapFormId) ?>" method="post">
                                            <input type="hidden" name="_auth_csrf" value="<?= gl_h($csrf) ?>">
                                            <input type="hidden" name="action" value="save_mapping">
                                            <input type="hidden" name="module_name" value="<?= gl_h($mod) ?>">
                                            <input type="hidden" name="transaction_category" value="<?= gl_h($mapping['transaction_category']) ?>">
                                            <input type="hidden" name="account_role" value="<?= gl_h($role) ?>">
                                            <input type="hidden" name="tab" value="general-ledger">
                                        </form>
                                        <button class="btn btn-primary btn-sm" type="submit" form="<?= gl_h($mapFormId) ?>">Save</button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <form method="post" class="mapping-create-form" style="display:flex;align-items:end;gap:12px;flex-wrap:wrap;padding:0 20px 16px;">
                        <input type="hidden" name="_auth_csrf" value="<?= gl_h($csrf) ?>">
                        <input type="hidden" name="action" value="save_mapping">
                        <input type="hidden" name="module_name" value="Collections">
                        <input type="hidden" name="account_role" value="REVENUE">
                        <input type="hidden" name="create_collection_revenue" value="1">
                        <input type="hidden" name="tab" value="general-ledger">
                        <label>New Collection revenue category
                            <input type="text" name="transaction_category" maxlength="100" required autocomplete="off">
                        </label>
                        <label>Revenue account
                            <select name="account_id" required>
                                <option value="">Choose active Revenue account</option>
                                <?php foreach ($activeAccounts as $account): if ($account['account_type'] !== 'Revenue') continue; ?>
                                    <option value="<?= (int)$account['id'] ?>"><?= gl_h($account['account_code'] . ' · ' . $account['account_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button class="btn btn-primary btn-sm" type="submit">Add Revenue Category</button>
                    </form>
                    <details class="mapping-history-details">
                        <summary>Posting Mapping History</summary>
                        <div class="table-wrap">
                            <table class="data-table accounting-table mapping-history-table">
                                <thead>
                                    <tr>
                                        <th>Timestamp</th>
                                        <th>User</th>
                                        <th>Action</th>
                                        <th>Mapping ID</th>
                                        <th>Changes</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!$mappingHistory): ?>
                                        <tr><td colspan="5" class="empty-state">No posting mapping changes have been recorded.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($mappingHistory as $history): ?>
                                            <tr>
                                                <td><?= gl_h((string)$history['created_at']) ?></td>
                                                <td><?= gl_h((string)($history['actor'] ?? 'Unknown user')) ?><?= !empty($history['user_id']) ? ' (#' . (int)$history['user_id'] . ')' : '' ?></td>
                                                <td><?= gl_h((string)$history['action']) ?></td>
                                                <td><?= (int)($history['record_id'] ?? 0) ?: '—' ?></td>
                                                <td><pre class="mapping-audit-details"><?= gl_h((string)($history['details'] ?? '')) ?></pre></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </details>
                </details>
            <?php endif; ?>

            <!-- Journal Entries Table -->
            <section class="panel" id="journal-entries-section" style="scroll-margin-top: 80px;">
                <div class="panel-header">
                    <div>
                        <h2 class="panel-title">Journal Entries</h2>
                        <p class="panel-subtitle">Drafts are kept for operational verification and excluded from financial reports until posted.</p>
                    </div>
                </div>

                <section class="accounting-filter">
                    <form method="get" class="accounting-filter-form gl-filter-form" id="glFilters">
                        <input type="hidden" name="tab" value="general-ledger">
                        <label>
                            Month
                            <select name="gl_month">
                                <option value="">All months</option>
                                <?php for ($monthNumber = 1; $monthNumber <= 12; $monthNumber++): $monthOption = sprintf('%02d', $monthNumber); ?>
                                    <option value="<?= $monthOption ?>" <?= $glMonth === $monthOption ? 'selected' : '' ?>><?= date('F', mktime(0, 0, 0, $monthNumber, 1)) ?></option>
                                <?php endfor; ?>
                            </select>
                        </label>
                        <label>
                            Year
                            <input type="number" name="gl_year" min="1000" max="9999" step="1" inputmode="numeric" value="<?= gl_h($glYear) ?>" placeholder="All years">
                        </label>
                        <label class="accounting-search">
                            Search
                            <input type="search" name="search" value="<?= gl_h($search) ?>" placeholder="Search entry #, description, source...">
                        </label>
                        <div class="accounting-filter-actions">
                            <?php if ($perPageChoiceGL !== '25'): ?>
                                <input type="hidden" name="per_page" value="<?= gl_h($perPageChoiceGL) ?>">
                            <?php endif; ?>
                            <a class="btn btn-clear-filters" href="general_ledger.php?tab=general-ledger">Clear filters</a>
                            <div class="accounting-export-slot" id="accountingExportSlot-general-ledger">
                                <?php if ($canExportGL || $canExportCOA || $canExportReports || $canViewGL || $canViewCOA || $canViewReports): ?>
                                    <div class="report-export-menu-wrap accounting-export-menu-wrap">
                                        <button type="button" class="report-export-toggle" id="accountingExportToggle" aria-label="Export accounting report" aria-haspopup="menu" aria-controls="accountingExportMenu" aria-expanded="false">
                                            <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><path d="M12 3v11m0 0 4-4m-4 4-4-4M5 17v3h14v-3" /></svg>
                                        </button>
                                        <div class="report-export-menu" id="accountingExportMenu" role="menu" aria-label="Accounting report export options" hidden>
                                            <?php if ($canViewGL || $canViewCOA || $canViewReports): ?><button type="button" id="btnGlPrint" role="menuitem">Download PDF</button><?php endif; ?>
                                            <?php if ($canExportGL || $canExportCOA || $canExportReports): ?><a id="exportCsvBtn" role="menuitem" href="?export=gl_csv" <?= (($currentTab === 'general-ledger' && !$canExportGL) || ($currentTab === 'chart-of-accounts' && !$canExportCOA) || ($currentTab === 'financial-reports' && !$canExportReports)) ? 'hidden' : '' ?>>Export CSV</a><?php endif; ?>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </form>
                </section>

                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th style="width: 130px;">Entry #</th>
                                <th style="width: 105px;">Date</th>
                                <th>Description</th>
                                <th>Source / Reference</th>
                                <th style="width: 120px;">Status</th>
                                <th class="numeric" style="width: 110px;">Debit</th>
                                <th class="numeric" style="width: 110px;">Credit</th>
                                    <th style="width: 130px;" class="action-column">Journal Lines</th>
                                    <th style="width: 120px;" class="action-column">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$entries): ?>
                            <tr>
                                <td colspan="9" class="empty-state">No journal entries match these filters.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($entries as $entry): ?>
                                <tr class="journal-entry-row" data-entry-id="<?= (int)$entry['id'] ?>" title="Click row to view details for Entry #<?= gl_h($entry['entry_number']) ?>">
                                    <td><strong style="color: var(--primary);"><?= gl_h($entry['entry_number']) ?></strong></td>
                                    <td><?= pi_date($entry['entry_date']) ?></td>
                                    <td><?= gl_h($entry['description']) ?></td>
                                    <td>
                                        <span style="font-weight: 500;"><?= gl_h($entry['source_module'] ?? '') ?></span>
                                        <?php if (!empty($entry['source_reference'])): ?>
                                            <br><small class="text-muted"><?= gl_h($entry['source_reference']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="status-pill <?= $entry['status'] === 'Posted' ? 'status-posted' : 'status-draft' ?>">
                                            <?= gl_h($entry['status'] === 'Draft' && !(int)$entry['source_eligible'] ? 'Draft (Awaiting source)' : $entry['status']) ?>
                                        </span>
                                    </td>
                                    <td class="numeric"><?= gl_money($entry['total_debit']) ?></td>
                                    <td class="numeric"><?= gl_money($entry['total_credit']) ?></td>
                                    <td style="text-align: center;" class="action-column">
                                        <button type="button" class="btn btn-secondary btn-sm js-view-lines"
                                                data-entry-id="<?= (int)$entry['id'] ?>"
                                                data-entry-number="<?= gl_h($entry['entry_number']) ?>"
                                                data-entry-date="<?= gl_h($entry['entry_date']) ?>"
                                                data-entry-status="<?= gl_h($entry['status']) ?>"
                                                data-entry-desc="<?= gl_h($entry['description']) ?>"
                                                data-entry-source="<?= gl_h(($entry['source_module'] ?? '') . ($entry['source_reference'] ? ' · ' . $entry['source_reference'] : '')) ?>"
                                                data-entry-debit="<?= gl_money($entry['total_debit']) ?>"
                                                data-entry-credit="<?= gl_money($entry['total_credit']) ?>">
                                            View Lines (<?= (int)$entry['line_count'] ?>)
                                        </button>
                                    </td>
                                    <td class="action-column">
                                        <div class="accounting-actions" style="justify-content: flex-end;">
                                            <?php if ($entry['status'] === 'Draft' && (int)$entry['source_eligible'] === 1 && $canPostGL && in_array($entry['source_table'], ['collections', 'expenses', 'manual_revolving', 'manual_bank_transfer'], true)): ?>
                                                <form method="post" onsubmit="return confirm('Post this journal entry to the General Ledger?')">
                                                    <input type="hidden" name="_auth_csrf" value="<?= gl_h($csrf) ?>">
                                                    <input type="hidden" name="action" value="post_source">
                                                    <input type="hidden" name="entry_id" value="<?= $entry['id'] ?>">
                                                    <input type="hidden" name="tab" value="general-ledger">
                                                    <button class="btn btn-primary btn-sm" type="submit">Post</button>
                                                </form>
                                            <?php endif; ?>

                                            <?php if ($entry['status'] === 'Posted' && $canReverseGL && empty($entry['reversal_id']) && empty($entry['reversal_of_id'])): ?>
                                                <button type="button" class="btn btn-secondary btn-sm js-open-reverse"
                                                        data-entry-id="<?= (int)$entry['id'] ?>"
                                                        data-entry-number="<?= gl_h($entry['entry_number']) ?>">
                                                    Reverse
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                        <?php if ($entries): ?>
                        <tfoot>
                            <?php if ($totalPagesGL > 1 && $perPageChoiceGL !== 'all'): ?>
                            <?php
                                $pageDebit = 0.0;
                                $pageCredit = 0.0;
                                foreach ($entries as $pe) {
                                    $pageDebit += (float)$pe['total_debit'];
                                    $pageCredit += (float)$pe['total_credit'];
                                }
                            ?>
                            <tr class="excel-total-row page-subtotal-row" style="background: #f8fafc; font-size: 13px;">
                                <td colspan="5"><strong>Page <?= $pageGL ?> Subtotal (<?= count($entries) ?> entries)</strong></td>
                                <td class="numeric"><?= gl_money($pageDebit) ?></td>
                                <td class="numeric"><?= gl_money($pageCredit) ?></td>
                                <td colspan="2" class="action-column"></td>
                            </tr>
                            <?php endif; ?>
                            <tr class="excel-total-row">
                                <td colspan="5"><strong>TOTALS (<?= number_format($statTotalGL) ?> journal entries)</strong></td>
                                <td class="numeric"><strong><?= gl_money($statTotalDebitGL) ?></strong></td>
                                <td class="numeric"><strong><?= gl_money($statTotalCreditGL) ?></strong></td>
                                <td colspan="2" class="action-column"></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>

                <!-- Pagination Bar -->
                <div class="pagination-bar">
                    <div class="pagination-info">
                        Showing <strong><?= number_format($displayStartGL) ?></strong> &ndash; <strong><?= number_format($displayEndGL) ?></strong> of <strong><?= number_format($statTotalGL) ?></strong> journal entries
                    </div>

                    <?php if ($totalPagesGL > 1): ?>
                        <nav class="pagination-controls" aria-label="Journal entry pages">
                            <?php if ($pageGL > 1): ?>
                                <a href="<?= gl_get_pagination_url($pageGL - 1) ?>" class="btn btn-secondary btn-sm">&lsaquo; Previous</a>
                            <?php else: ?>
                                <span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true">&lsaquo; Previous</span>
                            <?php endif; ?>

                            <?php
                            $visibleStart = max(1, min($pageGL - 2, $totalPagesGL - 4));
                            $visibleEnd = min($totalPagesGL, $visibleStart + 4);
                            if ($visibleStart > 1):
                            ?>
                                <a href="<?= gl_get_pagination_url(1) ?>" class="btn btn-secondary btn-sm">1</a>
                                <?php if ($visibleStart > 2): ?><span class="pagination-ellipsis" aria-hidden="true">&hellip;</span><?php endif; ?>
                            <?php endif; ?>

                            <?php for ($p = $visibleStart; $p <= $visibleEnd; $p++): ?>
                                <?php if ($p === $pageGL): ?>
                                    <span class="btn btn-primary btn-sm" aria-current="page"><?= $p ?></span>
                                <?php else: ?>
                                    <a href="<?= gl_get_pagination_url($p) ?>" class="btn btn-secondary btn-sm"><?= $p ?></a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($visibleEnd < $totalPagesGL): ?>
                                <?php if ($visibleEnd < $totalPagesGL - 1): ?><span class="pagination-ellipsis" aria-hidden="true">&hellip;</span><?php endif; ?>
                                <a href="<?= gl_get_pagination_url($totalPagesGL) ?>" class="btn btn-secondary btn-sm"><?= $totalPagesGL ?></a>
                            <?php endif; ?>

                            <?php if ($pageGL < $totalPagesGL): ?>
                                <a href="<?= gl_get_pagination_url($pageGL + 1) ?>" class="btn btn-secondary btn-sm">Next &rsaquo;</a>
                            <?php else: ?>
                                <span class="btn btn-secondary btn-sm is-disabled" aria-disabled="true">Next &rsaquo;</span>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>

                    <form method="GET" action="general_ledger.php#journal-entries-section" class="pagination-size-form">
                        <input type="hidden" name="tab" value="general-ledger">
                        <?php if ($glMonth !== ''): ?><input type="hidden" name="gl_month" value="<?= gl_h($glMonth) ?>"><?php endif; ?>
                        <?php if ($glYear !== ''): ?><input type="hidden" name="gl_year" value="<?= gl_h($glYear) ?>"><?php endif; ?>
                        <?php if ($search !== ''): ?><input type="hidden" name="search" value="<?= gl_h($search) ?>"><?php endif; ?>
                        <input type="hidden" name="page" value="1">
                        <label for="glPerPage">Entries per page</label>
                        <select id="glPerPage" name="per_page" onchange="this.form.submit()">
                            <option value="10" <?= $perPageChoiceGL === '10' ? 'selected' : '' ?>>10 entries</option>
                            <option value="25" <?= $perPageChoiceGL === '25' ? 'selected' : '' ?>>25 entries</option>
                            <option value="50" <?= $perPageChoiceGL === '50' ? 'selected' : '' ?>>50 entries</option>
                            <option value="100" <?= $perPageChoiceGL === '100' ? 'selected' : '' ?>>100 entries</option>
                            <option value="all" <?= $perPageChoiceGL === 'all' ? 'selected' : '' ?>>All entries</option>
                        </select>
                    </form>
                </div>
            </section>
        </div>

        <!-- ============================================================== -->
        <!-- PANE 2: CHART OF ACCOUNTS                                      -->
        <!-- ============================================================== -->
        <div id="pane-chart-of-accounts" class="accounting-pane <?= $currentTab === 'chart-of-accounts' ? 'active' : '' ?>">
            <!-- Chart of Accounts Data Table -->
            <section class="panel" id="coa-table-section" style="scroll-margin-top: 80px;">
                <div class="panel-header">
                    <div>
                        <h2 class="panel-title">Accounts List</h2>
                        <p class="panel-subtitle">Accounts referenced in posted entries or active mappings have their core attributes locked for audit safety.</p>
                    </div>
                </div>

                <section class="accounting-filter">
                    <form method="get" class="accounting-filter-form coa-filter-form">
                        <input type="hidden" name="tab" value="chart-of-accounts">
                        <input type="hidden" name="page" value="1">
                        <label class="accounting-search">
                            Search
                            <input type="search" name="coa_search" value="<?= gl_h($searchCOA) ?>" placeholder="Search account code or name...">
                        </label>
                        <label>
                            Account type
                            <select name="coa_type">
                                <option value="">All types</option>
                                <?php foreach ($types as $t): ?>
                                    <option <?= $typeCOA === $t ? 'selected' : '' ?>><?= gl_h($t) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>
                            Report group
                            <select name="coa_group">
                                <option value="">All groups</option>
                                <?php foreach ($groups as $g): ?>
                                    <option <?= $groupCOA === $g ? 'selected' : '' ?>><?= gl_h($g) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>
                            Status
                            <select name="coa_active">
                                <option value="">All Status</option>
                                <option value="active" <?= $activeCOA === 'active' ? 'selected' : '' ?>>Active</option>
                                <option value="inactive" <?= $activeCOA === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                            </select>
                        </label>
                        <div class="accounting-filter-actions">
                            <a href="general_ledger.php?tab=chart-of-accounts" class="btn btn-clear-filters">Clear filters</a>
                            <div class="accounting-export-slot" id="accountingExportSlot-chart-of-accounts"></div>
                        </div>
                    </form>
                </section>

                <div class="coa-account-type-tabs" role="tablist" aria-label="Filter accounts by type">
                    <?php
                        $coaTabParams = $_GET;
                        unset($coaTabParams['export'], $coaTabParams['page']);
                        $coaTabParams['tab'] = 'chart-of-accounts';
                        $coaTabs = array_combine($types, $types);
                        foreach ($coaTabs as $coaTabValue => $coaTabLabel):
                            $tabParams = $coaTabParams;
                            $tabParams['coa_type'] = $coaTabValue;
                            $tabUrl = 'general_ledger.php?' . http_build_query($tabParams);
                            $tabCount = $coaTabCounts[$coaTabValue] ?? 0;
                    ?>
                        <a href="<?= gl_h($tabUrl) ?>" class="coa-account-type-tab <?= $typeCOA === $coaTabValue ? 'active' : '' ?>" role="tab" aria-selected="<?= $typeCOA === $coaTabValue ? 'true' : 'false' ?>">
                            <?= gl_h($coaTabLabel) ?><span class="coa-tab-badge"><?= number_format($tabCount) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <div class="table-wrap">
                    <table class="data-table accounting-table">
                        <thead>
                            <tr>
                                <th style="width: 110px;">Code</th>
                                <th>Account Name</th>
                                <th style="width: 110px;">Type</th>
                                <th style="width: 140px;">Report Group</th>
                                <th style="width: 120px;">Normal Balance</th>
                                <th>Parent Account</th>
                                <th style="width: 100px;">Status</th>
                                <?php if ($canEditCOA): ?>
                                    <th style="width: 90px;" class="action-column">Action</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$pagedAccounts): ?>
                            <tr>
                                <td colspan="<?= $canEditCOA ? 8 : 7 ?>" class="empty-state">No accounts match these filters.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($pagedAccounts as $a):
                                $tClass = strtolower($a['account_type']);
                            ?>
                                <tr>
                                    <td><strong style="color: var(--primary); font-family: monospace; font-size: 13.5px;"><?= gl_h($a['account_code']) ?></strong></td>
                                    <td>
                                        <strong><?= gl_h($a['account_name']) ?></strong>
                                        <?php if ($a['is_system']): ?>
                                            <small class="text-muted" style="margin-left: 4px;">(System)</small>
                                        <?php endif; ?>
                                        <?php if (!empty($a['description'])): ?>
                                            <br><small class="text-muted"><?= gl_h($a['description']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="type-pill type-<?= $tClass ?>"><?= gl_h($a['account_type']) ?></span></td>
                                    <td><?= gl_h($a['report_group']) ?></td>
                                    <td>
                                        <span style="font-weight: 500; font-size: 12px; color: <?= $a['normal_balance'] === 'Debit' ? '#0369a1' : '#b45309' ?>;">
                                            <?= gl_h($a['normal_balance']) ?>
                                        </span>
                                    </td>
                                    <td><?= gl_h($a['parent_name'] ? ($a['parent_code'] . ' · ' . $a['parent_name']) : '—') ?></td>
                                    <td>
                                        <span class="status-pill <?= $a['is_active'] ? 'status-posted' : 'status-cancelled' ?>">
                                            <?= $a['is_active'] ? 'Active' : 'Inactive' ?>
                                        </span>
                                    </td>
                                    <?php if ($canEditCOA): ?>
                                        <td style="text-align: right;" class="action-column">
                                            <button type="button" class="btn btn-secondary btn-sm js-edit-account"
                                                    data-id="<?= (int)$a['id'] ?>"
                                                    data-code="<?= gl_h($a['account_code']) ?>"
                                                    data-name="<?= gl_h($a['account_name']) ?>"
                                                    data-type="<?= gl_h($a['account_type']) ?>"
                                                    data-group="<?= gl_h($a['report_group']) ?>"
                                                    data-normal="<?= gl_h($a['normal_balance']) ?>"
                                                    data-parent="<?= (int)($a['parent_account_id'] ?? 0) ?>"
                                                    data-description="<?= gl_h($a['description'] ?? '') ?>"
                                                    data-active="<?= (int)$a['is_active'] ?>"
                                                    data-has-posted="<?= (int)$a['has_posted_history'] ?>">
                                                Edit
                                            </button>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                        <?php if ($coaPagination['total'] > 0): ?>
                        <tfoot>
                            <tr class="excel-total-row">
                                <td colspan="4"><strong>TOTAL CHART OF ACCOUNTS (<?= number_format($coaPagination['total']) ?> accounts cataloged)</strong></td>
                                <td colspan="<?= $canEditCOA ? 3 : 3 ?>"></td>
                                <?php if ($canEditCOA): ?>
                                    <td class="action-column"></td>
                                <?php endif; ?>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
                <?= app_render_pagination($coaPagination, 'general_ledger.php', array_merge($_GET, ['tab' => 'chart-of-accounts']), 'accounts') ?>
            </section>
        </div>

        <!-- ============================================================== -->
        <!-- PANE 3: FINANCIAL REPORTS                                      -->
        <!-- ============================================================== -->
        <div id="pane-financial-reports" class="accounting-pane <?= $currentTab === 'financial-reports' ? 'active' : '' ?>">
            <!-- Financial Reports Filter Section -->
            <section class="accounting-filter">
                <form method="get" class="accounting-filter-form" id="frReportFilters">
                    <input type="hidden" name="tab" value="financial-reports">
                    <input type="hidden" name="report_type" value="profit_loss">
                    <label>
                        Period
                        <select name="report_period" id="frReportPeriod">
                            <option value="daily" <?= $reportPeriod === 'daily' ? 'selected' : '' ?>>Daily</option>
                            <option value="weekly" <?= $reportPeriod === 'weekly' ? 'selected' : '' ?>>Weekly</option>
                            <option value="monthly" <?= $reportPeriod === 'monthly' ? 'selected' : '' ?>>Monthly</option>
                            <option value="custom" <?= $reportPeriod === 'custom' ? 'selected' : '' ?>>Custom date range</option>
                        </select>
                    </label>
                    <label data-fr-period="daily" <?= $reportPeriod === 'daily' ? '' : 'hidden' ?>>
                        Report date
                        <input type="date" name="day" value="<?= gl_h($dayVal) ?>">
                    </label>
                    <label data-fr-period="monthly" <?= $reportPeriod === 'monthly' ? '' : 'hidden' ?>>
                        Report month
                        <input type="month" name="month" value="<?= gl_h($monthVal) ?>">
                    </label>
                    <label data-fr-period="custom" <?= $reportPeriod === 'custom' ? '' : 'hidden' ?>>
                        Start date
                        <input type="date" name="from_fr" value="<?= gl_h($fromFR) ?>">
                    </label>
                    <label data-fr-period="custom" <?= $reportPeriod === 'custom' ? '' : 'hidden' ?>>
                        End date
                        <input type="date" name="to_fr" value="<?= gl_h($toFR) ?>">
                    </label>
                    <div class="accounting-filter-actions">
                        <button class="btn btn-primary" type="submit">Generate Statement</button>
                        <div class="accounting-export-slot" id="accountingExportSlot-financial-reports"></div>
                    </div>
                </form>
            </section>

            <?php if ($reportType === 'profit_loss'): ?>
            <!-- Financial Reports KPI Cards -->
            <div class="summary-grid">
                <a href="#report-section-revenue" class="summary-card is-clickable js-report-jump" title="Click to view posted revenue breakdown">
                    <div class="summary-label">Total Revenue</div>
                    <div class="summary-value"><?= gl_money($totalRevenue) ?></div>
                </a>
                <a href="#report-section-cos" class="summary-card is-clickable js-report-jump" title="Click to view Cost of Services breakdown">
                    <div class="summary-label">Cost of Services (COS)</div>
                    <div class="summary-value"><?= gl_money($totalCOS) ?></div>
                </a>
                <a href="#report-section-opex" class="summary-card is-clickable js-report-jump" title="Click to view Operating Expenses breakdown">
                    <div class="summary-label">Operating Expenses (OPEX)</div>
                    <div class="summary-value"><?= gl_money($totalOPEX) ?></div>
                </a>
            </div>

            <?php if ((int)$activityStats['entry_count'] === 0 && $unpostedCount === 0): ?>
                <section class="panel">
                    <div class="accounting-empty">
                        <strong style="display: block; font-size: 16px; margin-bottom: 6px; color: var(--text);">No posted accounting activity found for this period.</strong>
                        No posted journal entries or eligible saved collection/expense sources were found for this reporting period.
                    </div>
                </section>
            <?php else: ?>
                <!-- P&L Statement Paper Container (Screen View) -->
                <div class="report-paper-container report-screen-only" style="margin-top: 18px;">
                    <div class="report-header-banner">
                        <div>
                            <h2>Statement of Profit &amp; Loss</h2>
                            <p>Reporting Period: <strong><?= gl_h($reportPeriodLabel) ?></strong></p>
                        </div>

                    </div>

                    <!-- 1. REVENUE -->
                    <div class="report-section" id="report-section-revenue" style="scroll-margin-top: 80px;">
                        <h3>
                            <span>1. Revenue</span>
                            <span style="font-weight: 500; font-size: 12px; text-transform: none;">12 line items</span>
                        </h3>
                        <?php foreach ($revenueRows as $line): ?>
                            <div class="report-line">
                                <span>
                                    <strong><?= gl_h($line['name']) ?></strong>
                                    <?php if ($line['remark'] !== ''): ?>
                                        <span class="report-remark"><?= gl_h($line['remark']) ?></span>
                                    <?php endif; ?>
                                </span>
                                <span class="numeric"><?= gl_money($line['value']) ?></span>
                            </div>
                        <?php endforeach; ?>
                        <div class="report-line total">
                            <span>TOTAL REVENUE</span>
                            <span class="numeric"><?= gl_money($totalRevenue) ?></span>
                        </div>
                    </div>

                    <!-- 2. COST OF SERVICES -->
                    <div class="report-section" id="report-section-cos" style="scroll-margin-top: 80px;">
                        <h3>
                            <span>2. Cost of Services</span>
                            <span style="font-weight: 500; font-size: 12px; text-transform: none;"><?= count($cosRows) + count($otherCosRows) ?> line items</span>
                        </h3>
                        <?php foreach ($cosRows as $line): ?>
                            <div class="report-line">
                                <span>
                                    <strong><?= gl_h($line['name']) ?></strong>
                                    <?php if ($line['remark'] !== ''): ?>
                                        <span class="report-remark"><?= gl_h($line['remark']) ?></span>
                                    <?php endif; ?>
                                </span>
                                <span class="numeric"><?= gl_money($line['value']) ?></span>
                            </div>
                        <?php endforeach; ?>
                        <div class="report-subsection-header" style="margin-top: 10px;">OTHER COST OF SERVICES</div>
                        <?php foreach ($otherCosRows as $line): ?>
                            <div class="report-line sub-line">
                                <span><strong><?= gl_h($line['name']) ?></strong><?php if ($line['remark'] !== ''): ?> <span class="report-remark"><?= gl_h($line['remark']) ?></span><?php endif; ?></span>
                                <span class="numeric"><?= gl_money($line['value']) ?></span>
                            </div>
                        <?php endforeach; ?>
                        <div class="report-line sub-total">
                            <span>TOTAL OTHER COST OF SERVICES</span>
                            <span class="numeric"><?= gl_money($totalOtherCOS) ?></span>
                        </div>
                        <div class="report-line total">
                            <span>TOTAL COST OF SERVICES</span>
                            <span class="numeric"><?= gl_money($totalCOS) ?></span>
                        </div>
                    </div>

                    <!-- 3. OPERATING EXPENSES -->
                    <div class="report-section" id="report-section-opex" style="scroll-margin-top: 80px;">
                        <h3>
                            <span>3. Operating Expenses</span>
                            <span style="font-weight: 500; font-size: 12px; text-transform: none;">Payroll, Utilities, Other</span>
                        </h3>

                        <!-- PAYROLL -->
                        <div class="report-subsection-header">PAYROLL</div>
                        <?php foreach ($payrollRows as $line): ?>
                            <div class="report-line sub-line">
                                <span>
                                    <strong><?= gl_h($line['name']) ?></strong>
                                    <?php if ($line['remark'] !== ''): ?>
                                        <span class="report-remark"><?= gl_h($line['remark']) ?></span>
                                    <?php endif; ?>
                                </span>
                                <span class="numeric"><?= gl_money($line['value']) ?></span>
                            </div>
                        <?php endforeach; ?>
                        <div class="report-line sub-total">
                            <span>TOTAL PAYROLL</span>
                            <span class="numeric"><?= gl_money($totalPayroll) ?></span>
                        </div>

                        <!-- UTILITIES -->
                        <div class="report-subsection-header" style="margin-top: 10px;">UTILITIES</div>
                        <?php foreach ($utilityRows as $line): ?>
                            <div class="report-line sub-line">
                                <span>
                                    <strong><?= gl_h($line['name']) ?></strong>
                                    <?php if ($line['remark'] !== ''): ?>
                                        <span class="report-remark"><?= gl_h($line['remark']) ?></span>
                                    <?php endif; ?>
                                </span>
                                <span class="numeric"><?= gl_money($line['value']) ?></span>
                            </div>
                        <?php endforeach; ?>
                        <div class="report-line sub-total">
                            <span>TOTAL UTILITIES</span>
                            <span class="numeric"><?= gl_money($totalUtilities) ?></span>
                        </div>

                        <!-- OTHER OPERATING EXPENSES -->
                        <div class="report-subsection-header" style="margin-top: 10px;">OTHER OPERATING EXPENSES</div>
                        <?php foreach ($otherOpexRows as $line): ?>
                            <div class="report-line sub-line">
                                <span>
                                    <strong><?= gl_h($line['name']) ?></strong>
                                    <?php if ($line['remark'] !== ''): ?>
                                        <span class="report-remark"><?= gl_h($line['remark']) ?></span>
                                    <?php endif; ?>
                                </span>
                                <span class="numeric"><?= gl_money($line['value']) ?></span>
                            </div>
                        <?php endforeach; ?>
                        <div class="report-line sub-total">
                            <span>TOTAL OTHER OPERATING EXPENSES</span>
                            <span class="numeric"><?= gl_money($totalOtherOpex) ?></span>
                        </div>

                        <!-- TOTAL OPERATING EXPENSES -->
                        <div class="report-line total" style="margin-top: 8px;">
                            <span>TOTAL OPERATING EXPENSES</span>
                            <span class="numeric"><?= gl_money($totalOPEX) ?></span>
                        </div>
                        <div class="report-line total">
                            <span>TOTAL EXPENSES</span>
                            <span class="numeric"><?= gl_money($totalExpenses) ?></span>
                        </div>
                        <div class="report-line total">
                            <span>GROSS PROFIT</span>
                            <span class="numeric"><?= gl_money($grossProfit) ?></span>
                        </div>
                        <div class="report-line total">
                            <span>NET INCOME</span>
                            <span class="numeric"><?= gl_money($netIncome) ?></span>
                        </div>
                    </div>
                </div>

                <!-- Print / Save as PDF table -->
                <div class="pnl-print-only" style="display: none;">
                    <table class="excel-print-table">
                        <thead>
                            <tr>
                                <th>Line Item</th>
                                <th style="width: 150px;">Amount (<?= gl_h($currencySymbol) ?>)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr class="excel-section-row"><td colspan="2"><strong>1. REVENUE</strong></td></tr>
                            <?php foreach ($revenueRows as $line): ?>
                                <tr class="excel-data-row">
                                    <td><?= gl_h($line['name']) ?><?php if ($line['remark'] !== ''): ?> <span class="excel-remark">(<?= gl_h($line['remark']) ?>)</span><?php endif; ?></td>
                                    <td class="numeric"><?= gl_money($line['value']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="excel-total-row">
                                <td><strong>TOTAL REVENUE</strong></td>
                                <td class="numeric"><strong><?= gl_money($totalRevenue) ?></strong></td>
                            </tr>
                            <tr class="excel-spacer-row"><td colspan="2"></td></tr>

                            <tr class="excel-section-row"><td colspan="2"><strong>2. COST OF SERVICES</strong></td></tr>
                            <?php foreach ($cosRows as $line): ?>
                                <tr class="excel-data-row">
                                    <td><?= gl_h($line['name']) ?><?php if ($line['remark'] !== ''): ?> <span class="excel-remark">(<?= gl_h($line['remark']) ?>)</span><?php endif; ?></td>
                                    <td class="numeric"><?= gl_money($line['value']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="excel-subsection-row"><td colspan="2">OTHER COST OF SERVICES</td></tr>
                            <?php foreach ($otherCosRows as $line): ?>
                                <tr class="excel-data-row">
                                    <td style="padding-left: 18px;"><?= gl_h($line['name']) ?></td>
                                    <td class="numeric"><?= gl_money($line['value']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="excel-subtotal-row">
                                <td style="padding-left: 18px;"><strong>TOTAL OTHER COST OF SERVICES</strong></td>
                                <td class="numeric"><strong><?= gl_money($totalOtherCOS) ?></strong></td>
                            </tr>
                            <tr class="excel-total-row">
                                <td><strong>TOTAL COST OF SERVICES</strong></td>
                                <td class="numeric"><strong><?= gl_money($totalCOS) ?></strong></td>
                            </tr>
                            <tr class="excel-spacer-row"><td colspan="2"></td></tr>

                            <tr class="excel-section-row"><td colspan="2"><strong>3. OPERATING EXPENSES</strong></td></tr>
                            <tr class="excel-subsection-row"><td colspan="2">PAYROLL</td></tr>
                            <?php foreach ($payrollRows as $line): ?>
                                <tr class="excel-data-row">
                                    <td style="padding-left: 18px;"><?= gl_h($line['name']) ?></td>
                                    <td class="numeric"><?= gl_money($line['value']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="excel-subtotal-row">
                                <td style="padding-left: 18px;"><strong>TOTAL PAYROLL</strong></td>
                                <td class="numeric"><strong><?= gl_money($totalPayroll) ?></strong></td>
                            </tr>

                            <tr class="excel-subsection-row"><td colspan="2">UTILITIES</td></tr>
                            <?php foreach ($utilityRows as $line): ?>
                                <tr class="excel-data-row">
                                    <td style="padding-left: 18px;"><?= gl_h($line['name']) ?><?php if ($line['remark'] !== ''): ?> <span class="excel-remark">(<?= gl_h($line['remark']) ?>)</span><?php endif; ?></td>
                                    <td class="numeric"><?= gl_money($line['value']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="excel-subtotal-row">
                                <td style="padding-left: 18px;"><strong>TOTAL UTILITIES</strong></td>
                                <td class="numeric"><strong><?= gl_money($totalUtilities) ?></strong></td>
                            </tr>

                            <tr class="excel-subsection-row"><td colspan="2">OTHER OPERATING EXPENSES</td></tr>
                            <?php foreach ($otherOpexRows as $line): ?>
                                <tr class="excel-data-row">
                                    <td style="padding-left: 18px;"><?= gl_h($line['name']) ?><?php if ($line['remark'] !== ''): ?> <span class="excel-remark">(<?= gl_h($line['remark']) ?>)</span><?php endif; ?></td>
                                    <td class="numeric"><?= gl_money($line['value']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="excel-subtotal-row">
                                <td style="padding-left: 18px;"><strong>TOTAL OTHER OPERATING EXPENSES</strong></td>
                                <td class="numeric"><strong><?= gl_money($totalOtherOpex) ?></strong></td>
                            </tr>
                            <tr class="excel-total-row">
                                <td><strong>TOTAL OPERATING EXPENSES</strong></td>
                                <td class="numeric"><strong><?= gl_money($totalOPEX) ?></strong></td>
                            </tr>
                            <tr class="excel-total-row">
                                <td><strong>TOTAL EXPENSES</strong></td>
                                <td class="numeric"><strong><?= gl_money($totalExpenses) ?></strong></td>
                            </tr>
                            <tr class="excel-total-row">
                                <td><strong>GROSS PROFIT</strong></td>
                                <td class="numeric"><strong><?= gl_money($grossProfit) ?></strong></td>
                            </tr>
                            <tr class="excel-total-row">
                                <td><strong>NET INCOME</strong></td>
                                <td class="numeric"><strong><?= gl_money($netIncome) ?></strong></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php elseif ($reportType === 'trial_balance'): ?>
                <section class="report-paper-container financial-statement-print" style="margin-top: 18px;">
                    <div class="report-header-banner">
                        <div>
                            <h2>Trial Balance</h2>
                            <p>As of: <strong><?= pi_date($toFR) ?></strong> · Posted journal entries only</p>
                        </div>
                        <span class="status-pill <?= abs($trialBalanceDebit - $trialBalanceCredit) < 0.01 ? 'status-posted' : 'status-draft' ?>">
                            <?= abs($trialBalanceDebit - $trialBalanceCredit) < 0.01 ? 'Balanced' : 'Out of Balance' ?>
                        </span>
                    </div>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead><tr><th>Account Code</th><th>Account Name</th><th>Type</th><th class="numeric">Debit Balance</th><th class="numeric">Credit Balance</th></tr></thead>
                            <tbody>
                                <?php foreach ($trialBalanceRows as $row): ?>
                                    <tr>
                                        <td><?= gl_h($row['account_code']) ?></td>
                                        <td><?= gl_h($row['account_name']) ?></td>
                                        <td><?= gl_h($row['account_type']) ?></td>
                                        <td class="numeric"><?= $row['debit_balance'] > 0.009 ? gl_money($row['debit_balance']) : '—' ?></td>
                                        <td class="numeric"><?= $row['credit_balance'] > 0.009 ? gl_money($row['credit_balance']) : '—' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if ($trialBalanceRows === []): ?>
                                    <tr><td colspan="5" class="empty-state">No posted journal balances exist as of this date.</td></tr>
                                <?php endif; ?>
                            </tbody>
                            <tfoot><tr><th colspan="3">Total</th><th class="numeric"><?= gl_money($trialBalanceDebit) ?></th><th class="numeric"><?= gl_money($trialBalanceCredit) ?></th></tr></tfoot>
                        </table>
                    </div>
                </section>
            <?php elseif ($reportType === 'balance_sheet'): ?>
                <section class="report-paper-container financial-statement-print" style="margin-top: 18px;">
                    <div class="report-header-banner">
                        <div>
                            <h2>Balance Sheet</h2>
                            <p>As of: <strong><?= pi_date($toFR) ?></strong> · Posted journal entries only</p>
                        </div>
                        <span class="status-pill <?= abs($balanceSheetDifference) < 0.01 ? 'status-posted' : 'status-draft' ?>">
                            <?= abs($balanceSheetDifference) < 0.01 ? 'Balanced' : 'Review Balance' ?>
                        </span>
                    </div>
                    <p class="muted-text" style="margin: 0 0 12px;">Unclosed posted Profit &amp; Loss account balances are included in equity.</p>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead><tr><th>Account</th><th class="numeric">Balance</th></tr></thead>
                            <tbody>
                                <tr><th colspan="2">Assets</th></tr>
                                <?php foreach ($balanceSheetRows['Asset'] as $row): ?>
                                    <tr><td><?= gl_h($row['account_code'] . ' · ' . $row['account_name']) ?></td><td class="numeric"><?= gl_money($row['balance']) ?></td></tr>
                                <?php endforeach; ?>
                                <tr><th>Total Assets</th><th class="numeric"><?= gl_money($balanceSheetTotals['Asset']) ?></th></tr>
                                <tr><th colspan="2">Liabilities</th></tr>
                                <?php foreach ($balanceSheetRows['Liability'] as $row): ?>
                                    <tr><td><?= gl_h($row['account_code'] . ' · ' . $row['account_name']) ?></td><td class="numeric"><?= gl_money($row['balance']) ?></td></tr>
                                <?php endforeach; ?>
                                <tr><th>Total Liabilities</th><th class="numeric"><?= gl_money($balanceSheetTotals['Liability']) ?></th></tr>
                                <tr><th colspan="2">Equity</th></tr>
                                <?php foreach ($balanceSheetRows['Equity'] as $row): ?>
                                    <tr><td><?= gl_h($row['account_code'] . ' · ' . $row['account_name']) ?></td><td class="numeric"><?= gl_money($row['balance']) ?></td></tr>
                                <?php endforeach; ?>
                                <tr><td>Unclosed earnings</td><td class="numeric"><?= gl_money($currentEarnings) ?></td></tr>
                                <tr><th>Total Equity</th><th class="numeric"><?= gl_money($balanceSheetTotals['Equity']) ?></th></tr>
                                <tr><th>Liabilities and Equity</th><th class="numeric"><?= gl_money($balanceSheetTotals['Liability'] + $balanceSheetTotals['Equity']) ?></th></tr>
                                <tr><th>Balance Check (Assets − Liabilities − Equity)</th><th class="numeric"><?= gl_money($balanceSheetDifference) ?></th></tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php else: ?>
                <section class="report-paper-container financial-statement-print" style="margin-top: 18px;">
                    <div class="report-header-banner">
                        <div>
                            <h2>Cash Flow Statement</h2>
                            <p>Reporting Period: <strong><?= gl_h($reportPeriodLabel) ?></strong></p>
                        </div>
                        <span class="status-pill status-posted">Posted entries only</span>
                    </div>
                    <p class="muted-text" style="margin: 0 0 12px;">Cash and cash equivalents are identified from active asset accounts with 10xx account codes. Receipt, supplier invoice and receipt, expense, collection, and guest-deposit entries are classified as operating activity; other posted sources are shown separately.</p>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead><tr><th>Cash Flow</th><th class="numeric">Amount</th></tr></thead>
                            <tbody>
                                <tr><th colspan="2">Operating Activities</th></tr>
                                <tr><td>Cash inflows</td><td class="numeric"><?= gl_money($cashflowOperatingIn) ?></td></tr>
                                <tr><td>Cash outflows</td><td class="numeric"><?= gl_money($cashflowOperatingOut) ?></td></tr>
                                <tr><th>Net Operating Cash Flow</th><th class="numeric"><?= gl_money($cashflowOperatingIn - $cashflowOperatingOut) ?></th></tr>
                                <tr><td>Other / unclassified posted cash activity</td><td class="numeric"><?= gl_money($cashflowOther) ?></td></tr>
                                <tr><th>Net Change in Cash and Cash Equivalents</th><th class="numeric"><?= gl_money($cashflowNetChange) ?></th></tr>
                                <tr><td>Opening Cash and Cash Equivalents</td><td class="numeric"><?= gl_money($cashflowOpening) ?></td></tr>
                                <tr><th>Closing Cash and Cash Equivalents</th><th class="numeric"><?= gl_money($cashflowClosing) ?></th></tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="muted-text" style="margin: 16px 0 8px;">Cash and cash equivalents by account, as of <?= pi_date($toFR) ?>.</p>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead><tr><th>Account</th><th class="numeric">Balance</th></tr></thead>
                            <tbody>
                                <?php foreach ($cashAccountBalances as $account): ?>
                                    <tr><td><?= gl_h($account['account_code'] . ' · ' . $account['account_name']) ?></td><td class="numeric"><?= gl_money($account['balance']) ?></td></tr>
                                <?php endforeach; ?>
                                <tr><th>Total Cash and Cash Equivalents</th><th class="numeric"><?= gl_money($cashflowClosing) ?></th></tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>
        </div>
    </main>
</div>

<!-- ============================================================== -->
<!-- MODALS                                                         -->
<!-- ============================================================== -->

<!-- Modal: Journal Lines Viewer -->
<div class="modal" id="journalLinesModal" role="dialog" aria-modal="true" aria-labelledby="journalLinesTitle" hidden aria-hidden="true">
    <div class="modal-dialog modal-journal-dialog">
        <div class="modal-header">
            <div class="journal-modal-title-group">
                <h2 id="journalLinesTitle" class="journal-modal-title">Journal Entry Details</h2>
                <p class="journal-modal-subtitle">Review the entry summary and its account lines.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <div class="modal-body">
            <div class="modal-journal-meta">
                <div class="modal-journal-meta-item">
                    <span class="modal-journal-meta-label">Entry Number</span>
                    <span class="modal-journal-meta-value" id="modalEntryNumber">—</span>
                </div>
                <div class="modal-journal-meta-item">
                    <span class="modal-journal-meta-label">Accounting Date</span>
                    <span class="modal-journal-meta-value" id="modalEntryDate">—</span>
                </div>
                <div class="modal-journal-meta-item">
                    <span class="modal-journal-meta-label">Posting Status</span>
                    <span class="modal-journal-meta-value" id="modalEntryStatus">—</span>
                </div>
                <div class="modal-journal-meta-item">
                    <span class="modal-journal-meta-label">Source &amp; Reference</span>
                    <span class="modal-journal-meta-value" id="modalEntrySource">—</span>
                </div>
                <div class="modal-journal-meta-item meta-full-width">
                    <span class="modal-journal-meta-label">Description / Purpose</span>
                    <span class="modal-journal-meta-value" id="modalEntryDesc" style="font-weight: 500;">—</span>
                </div>
            </div>

            <div class="table-wrap journal-lines-table-wrap">
                <table class="data-table journal-lines-table">
                    <thead>
                        <tr>
                            <th class="journal-col-account">Account Code &amp; Name</th>
                            <th class="journal-col-desc">Line Description</th>
                            <th class="numeric journal-col-debit">Debit</th>
                            <th class="numeric journal-col-credit">Credit</th>
                        </tr>
                    </thead>
                    <tbody id="modalLinesBody">
                        <tr><td colspan="4" class="empty-state">No lines found.</td></tr>
                    </tbody>
                    <tfoot>
                        <tr class="journal-totals-row">
                            <th colspan="2">Total:</th>
                            <th class="numeric journal-col-debit" id="modalTotalDebit"><?= gl_h($currencySymbol) ?>0.00</th>
                            <th class="numeric journal-col-credit" id="modalTotalCredit"><?= gl_h($currencySymbol) ?>0.00</th>
                        </tr>
                    </tfoot>
                </table>
            </div>

        </div>

        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-close-modal>Close</button>
        </div>
    </div>
</div>

<!-- Modal: Add Journal Entry -->
<?php if ($canAddGL): ?>
<div class="modal" id="addJournalModal" role="dialog" aria-modal="true" aria-labelledby="addJournalTitle" hidden aria-hidden="true">
    <div class="modal-dialog modal-wide">
        <div class="modal-header">
            <div>
                <h2 id="addJournalTitle">Add Journal Entry</h2>
                <p>Create a balanced journal entry using existing General Ledger accounts.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>
        <form method="post" id="addJournalEntryForm">
            <input type="hidden" name="_auth_csrf" value="<?= gl_h($csrf) ?>">
            <input type="hidden" name="action" value="create_manual_entry">
            <input type="hidden" name="tab" value="general-ledger">
            <div class="modal-body">
                <div class="modal-notice modal-notice-info">
                    <span class="revolving-entry-help">Revolving records unused or excess fund cash returned to the resort. Posting is waiting for accountant approval of the debit account, credit account, and whether each return must link to its original fund advance. No entry will be saved until these rules are approved.</span>
                    <span class="bank-transfer-entry-help" hidden>For Bank Transfer, debit the account receiving funds and credit the account sending funds; transfers use active Asset accounts and do not affect revenue or expenses.</span>
                </div>
                <div class="form-grid" style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;">
                    <label>Journal Entry Type
                        <select name="entry_type" id="manualEntryType" required>
                            <option value="Revolving">Revolving</option>
                            <option value="Bank Transfer">Bank Transfer</option>
                        </select>
                    </label>
                    <label>Transaction Date
                        <input type="date" name="entry_date" id="manualEntryDate" value="<?= date('Y-m-d') ?>" required>
                    </label>
                    <label>Reference Number
                        <input type="text" value="Generated automatically" readonly>
                    </label>
                    <label><span class="manual-amount-label">Amount Returned (<?= gl_h($currencySymbol) ?>)</span>
                        <input type="number" name="amount" min="0.01" step="0.01" required>
                    </label>
                    <label class="manual-account-field">Corresponding Debit Account
                        <select name="debit_account_id" id="manualDebitAccount" required>
                            <option value="">Choose debit account</option>
                            <?php foreach ($activeAccounts as $account): ?>
                                <option value="<?= (int)$account['id'] ?>" data-account-type="<?= gl_h($account['account_type']) ?>"><?= gl_h($account['account_code'].' · '.$account['account_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="manual-account-field">Corresponding Credit Account
                        <select name="credit_account_id" id="manualCreditAccount" required>
                            <option value="">Choose credit account</option>
                            <?php foreach ($activeAccounts as $account): ?>
                                <option value="<?= (int)$account['id'] ?>" data-account-type="<?= gl_h($account['account_type']) ?>"><?= gl_h($account['account_code'].' · '.$account['account_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label style="grid-column:1/-1;">Description / Explanation
                        <textarea name="description" rows="3" maxlength="500" required placeholder="Describe the returned revolving fund"></textarea>
                    </label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary" id="manualEntrySubmit"><?= $canPostGL ? 'Save &amp; Post' : 'Save as Draft' ?></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Modal: Reverse Journal Entry -->
<div class="modal" id="reverseModal" role="dialog" aria-modal="true" aria-labelledby="reverseModalTitle" hidden aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="reverseModalTitle">Reverse Journal Entry</h2>
                <p>Post an offsetting journal entry to nullify recorded accounting activity.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <form method="post" id="reverseEntryForm">
            <input type="hidden" name="_auth_csrf" value="<?= gl_h($csrf) ?>">
            <input type="hidden" name="action" value="reverse">
            <input type="hidden" name="entry_id" id="reverseEntryId" value="">
            <input type="hidden" name="tab" value="general-ledger">

            <div class="modal-body">
                <div class="modal-notice modal-notice-warning">
                    <strong>Audit Integrity Note:</strong> The original journal entry will NOT be deleted or modified. A new reversal entry with swapped debits and credits will be generated and posted automatically.
                </div>

                <div class="form-field" style="margin-bottom: 14px;">
                    <label style="font-size: 12.5px; font-weight: 600; color: var(--text);">Target Entry</label>
                    <input type="text" id="reverseEntryNumberDisplay" readonly style="background: #f8fafc; font-weight: 600;">
                </div>

                <div class="form-field">
                    <label for="reverseReasonInput" style="font-size: 12.5px; font-weight: 600; color: var(--text);">
                        Reason for Reversal <span style="color: var(--danger);">*</span>
                    </label>
                    <textarea name="reason" id="reverseReasonInput" rows="3" required maxlength="350"
                              placeholder="Explain why this entry is being reversed..."
                              style="width: 100%; padding: 10px; border: 1px solid var(--border); border-radius: 7px; font: inherit;"></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-danger">Confirm &amp; Post Reversal</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Add New Account -->
<?php if ($canAddCOA): ?>
<div class="modal" id="addAccountModal" role="dialog" aria-modal="true" aria-labelledby="addAccountTitle" hidden aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="addAccountTitle">Add Account</h2>
                <p>Register a new account code in the general ledger chart.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <form method="post" id="addAccountForm">
            <input type="hidden" name="_auth_csrf" value="<?= gl_h($csrf) ?>">
            <input type="hidden" name="action" value="add_account">
            <input type="hidden" name="tab" value="chart-of-accounts">

            <div class="modal-body">
                <div class="form-grid">
                    <div class="form-field">
                        <label for="addAccountCode">Account Code <span style="color: var(--danger);">*</span></label>
                        <input type="text" name="account_code" id="addAccountCode" required maxlength="20" placeholder="e.g. 1010 or 4010">
                    </div>

                    <div class="form-field">
                        <label for="addAccountName">Account Name <span style="color: var(--danger);">*</span></label>
                        <input type="text" name="account_name" id="addAccountName" required maxlength="150" placeholder="e.g. Cash in Vault">
                    </div>

                    <div class="form-field">
                        <label for="addAccountType">Account Type <span style="color: var(--danger);">*</span></label>
                        <select name="account_type" id="addAccountType" required>
                            <?php foreach ($types as $t): ?>
                                <option><?= gl_h($t) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="addReportGroup">Report Group <span style="color: var(--danger);">*</span></label>
                        <select name="report_group" id="addReportGroup" required>
                            <option value="Balance Sheet">Balance Sheet</option>
                            <option value="Revenue">Revenue</option>
                            <option value="COS">Cost of Sales (COS)</option>
                            <option value="OPEX">Operating Expenses (OPEX)</option>
                            <option value="Equity">Equity</option>
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="addNormalBalance">Normal Balance <span style="color: var(--danger);">*</span></label>
                        <select name="normal_balance" id="addNormalBalance" required>
                            <option value="Debit">Debit</option>
                            <option value="Credit">Credit</option>
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="addParentAccount">Parent Account</label>
                        <select name="parent_account_id" id="addParentAccount">
                            <option value="">No parent (Top level)</option>
                            <?php foreach ($parentAccounts as $p): ?>
                                <option value="<?= $p['id'] ?>"><?= gl_h($p['account_code'] . ' · ' . $p['account_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field full-width">
                        <label for="addDescription">Description / Usage Note</label>
                        <input type="text" name="description" id="addDescription" maxlength="255" placeholder="Optional notes regarding account usage">
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Create Account</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Modal: Edit Account -->
<?php if ($canEditCOA): ?>
<div class="modal" id="editAccountModal" role="dialog" aria-modal="true" aria-labelledby="editAccountTitle" hidden aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-header">
            <div>
                <h2 id="editAccountTitle">Edit Account</h2>
                <p id="editAccountSubtitle">Update account details and operational status.</p>
            </div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close dialog">&times;</button>
        </div>

        <form method="post" id="editAccountForm" onsubmit="return confirm('Save changes to this account?')">
            <input type="hidden" name="_auth_csrf" value="<?= gl_h($csrf) ?>">
            <input type="hidden" name="action" value="edit_account">
            <input type="hidden" name="account_id" id="editAccountId" value="">
            <input type="hidden" name="tab" value="chart-of-accounts">

            <!-- Shadow inputs when locked -->
            <input type="hidden" name="account_code" id="editCodeHidden" disabled>
            <input type="hidden" name="account_name" id="editNameHidden" disabled>
            <input type="hidden" name="account_type" id="editTypeHidden" disabled>
            <input type="hidden" name="report_group" id="editGroupHidden" disabled>
            <input type="hidden" name="normal_balance" id="editNormalHidden" disabled>
            <input type="hidden" name="parent_account_id" id="editParentHidden" disabled>

            <div class="modal-body">
                <div class="modal-notice modal-notice-info" id="editLockedNotice" hidden>
                    <strong>Structural Attributes Locked:</strong> This account has posted journal entries or active mapping rules. Its Code, Name, Type, Report Group, and Parent are protected to ensure financial integrity. You can safely update its Description and Active status below.
                </div>

                <div class="form-grid">
                    <div class="form-field">
                        <label for="editAccountCode">Account Code <span style="color: var(--danger);">*</span></label>
                        <input type="text" name="account_code" id="editAccountCode" required maxlength="20">
                    </div>

                    <div class="form-field">
                        <label for="editAccountName">Account Name <span style="color: var(--danger);">*</span></label>
                        <input type="text" name="account_name" id="editAccountName" required maxlength="150">
                    </div>

                    <div class="form-field">
                        <label for="editAccountType">Account Type <span style="color: var(--danger);">*</span></label>
                        <select name="account_type" id="editAccountType" required>
                            <?php foreach ($types as $t): ?>
                                <option><?= gl_h($t) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="editReportGroup">Report Group <span style="color: var(--danger);">*</span></label>
                        <select name="report_group" id="editReportGroup" required>
                            <option value="Balance Sheet">Balance Sheet</option>
                            <option value="Revenue">Revenue</option>
                            <option value="COS">COS</option>
                            <option value="OPEX">OPEX</option>
                            <option value="Equity">Equity</option>
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="editNormalBalance">Normal Balance <span style="color: var(--danger);">*</span></label>
                        <select name="normal_balance" id="editNormalBalance" required>
                            <option value="Debit">Debit</option>
                            <option value="Credit">Credit</option>
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="editParentAccount">Parent Account</label>
                        <select name="parent_account_id" id="editParentAccount">
                            <option value="">No parent</option>
                            <?php foreach ($parentAccounts as $p): ?>
                                <option value="<?= $p['id'] ?>"><?= gl_h($p['account_code'] . ' · ' . $p['account_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field full-width">
                        <label for="editDescription">Description</label>
                        <input type="text" name="description" id="editDescription" maxlength="255">
                    </div>

                    <div class="form-field full-width" style="padding-top: 8px;">
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 13.5px; font-weight: 500;">
                            <input type="checkbox" name="is_active" id="editIsActive" value="1" style="width: 18px; height: 18px; margin: 0;">
                            Active (Account is selectable in postings and mappings)
                        </label>
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Embed GL Lines Data -->
<script id="glLinesData" type="application/json">
<?= json_encode($entriesLinesMap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>
</script>

<script>
window.accountingReportConfig = {
    financial: {
        reportType: <?= json_encode($reportType) ?>,
        reportTitle: <?= json_encode($reportTitle) ?>,
        from: <?= json_encode($fromFR) ?>,
        to: <?= json_encode($toFR) ?>,
        periodText: <?= json_encode($reportPeriodLabel) ?>
    },
    pnl: {
        from: <?= json_encode($fromFR) ?>,
        to: <?= json_encode($toFR) ?>,
        periodText: <?= json_encode($reportPeriodLabel) ?>,
    },
    gl: {
        from: <?= json_encode($from) ?>,
        to: <?= json_encode($to) ?>,
        periodText: <?= json_encode($from !== '' ? pi_date($from) . ' — ' . pi_date($to) : 'All dates') ?>
    },
    coa: {
        asOf: <?= json_encode(app_format_date(date('Y-m-d'), $pdo)) ?>
    },
    permissions: {
        exportGl: <?= json_encode((bool)$canExportGL) ?>,
        exportCoa: <?= json_encode((bool)$canExportCOA) ?>,
        exportReports: <?= json_encode((bool)$canExportReports) ?>,
        viewGl: <?= json_encode((bool)$canViewGL) ?>,
        viewCoa: <?= json_encode((bool)$canViewCOA) ?>,
        viewReports: <?= json_encode((bool)$canViewReports) ?>
    }
};
</script>
<script src="js/plain_report_print.js?v=20261227_standard01"></script>
<script src="js/report_export_menu.js?v=<?= filemtime(__DIR__ . '/js/report_export_menu.js') ?>" defer></script>

<script>
(() => {
    // -------------------------------------------------------------
    // Slider Tab Switcher
    // -------------------------------------------------------------
    const slider = document.getElementById('accountingSlider');
    const pill = document.getElementById('sliderPill');
    const buttons = slider ? slider.querySelectorAll('.accounting-slider-btn') : [];
    const panes = document.querySelectorAll('.accounting-pane');
    const exportCsvBtn = document.getElementById('exportCsvBtn');
    const accountingExportWrap = document.querySelector('.accounting-export-menu-wrap');
    const accountingExportToggle = document.getElementById('accountingExportToggle');
    const accountingExportMenu = document.getElementById('accountingExportMenu');
    const pdfMenuItem = document.getElementById('btnGlPrint');
    const openAddAccountBtn = document.getElementById('openAddAccountBtn');
    const printActiveTab = document.getElementById('printActiveTab');
    const reportFilterForm = document.getElementById('frReportFilters');
    const glFilterForm = document.getElementById('glFilters');
    const coaFilterForm = document.querySelector('.coa-filter-form');
    let selectedTab = <?= json_encode($currentTab) ?>;

    // Switch account types with the existing server-side filters and replace only
    // the COA results. Keeping the request in the background prevents anchor jumps.
    const coaPanel = document.getElementById('pane-chart-of-accounts');
    async function loadCoaType(url, addHistory = true) {
        if (!coaPanel) return;
        const currentTabs = coaPanel.querySelector('.coa-account-type-tabs');
        const currentTable = coaPanel.querySelector('.table-wrap');
        const currentPagination = coaPanel.querySelector('[data-pagination-bar]');
        try {
            const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error('Could not load accounts.');
            const html = await response.text();
            const nextDocument = new DOMParser().parseFromString(html, 'text/html');
            const nextPanel = nextDocument.getElementById('pane-chart-of-accounts');
            const nextTabs = nextPanel?.querySelector('.coa-account-type-tabs');
            const nextTable = nextPanel?.querySelector('.table-wrap');
            const nextPagination = nextPanel?.querySelector('[data-pagination-bar]');
            if (!nextTabs || !nextTable) throw new Error('Account list was not found.');
            currentTabs?.replaceWith(nextTabs);
            currentTable?.replaceWith(nextTable);
            if (currentPagination && nextPagination) currentPagination.replaceWith(nextPagination);
            else if (nextPagination && currentTable) currentTable.insertAdjacentElement('afterend', nextPagination);
            else currentPagination?.remove();
            const params = new URL(url, window.location.href).searchParams;
            const typeSelect = coaFilterForm?.querySelector('[name="coa_type"]');
            if (typeSelect) typeSelect.value = params.get('coa_type') || '';
            if (addHistory) history.pushState({ coaType: params.get('coa_type') || '' }, '', url);
        } catch (error) {
            window.location.assign(url);
        }
    }
    coaPanel?.addEventListener('click', (event) => {
        const link = event.target.closest('.coa-account-type-tab');
        if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        loadCoaType(link.href);
    });
    window.addEventListener('popstate', () => {
        const url = new URL(window.location.href);
        if (url.searchParams.get('tab') === 'chart-of-accounts') loadCoaType(url.href, false);
    });

    if (coaFilterForm) {
        coaFilterForm.querySelectorAll('select').forEach((select) => {
            select.addEventListener('change', () => coaFilterForm.requestSubmit());
        });
    }

    function placeAccountingExportMenu(targetTab) {
        const slot = document.getElementById('accountingExportSlot-' + targetTab);
        if (accountingExportWrap && slot && accountingExportWrap.parentElement !== slot) {
            slot.appendChild(accountingExportWrap);
        }
    }

    function updateFinancialReportExport() {
        if (!exportCsvBtn || !reportFilterForm) return;
        const params = new URLSearchParams(new FormData(reportFilterForm));
        params.set('tab', 'financial-reports');
        params.set('export', 'fr_csv');
        exportCsvBtn.href = '?' + params.toString();
    }

    function updateAccountingExports(targetTab) {
        placeAccountingExportMenu(targetTab);
        const permissions = window.accountingReportConfig?.permissions || {};
        const exportKey = targetTab === 'chart-of-accounts' ? 'exportCoa' :
                         (targetTab === 'financial-reports' ? 'exportReports' : 'exportGl');
        const viewKey = targetTab === 'chart-of-accounts' ? 'viewCoa' :
                       (targetTab === 'financial-reports' ? 'viewReports' : 'viewGl');
        if (exportCsvBtn) {
            exportCsvBtn.hidden = !permissions[exportKey];
            if (targetTab === 'general-ledger' && glFilterForm) {
                const params = new URLSearchParams(new FormData(glFilterForm));
                params.set('tab', targetTab);
                params.set('export', 'gl_csv');
                exportCsvBtn.href = '?' + params.toString();
            } else if (targetTab === 'chart-of-accounts') {
                exportCsvBtn.href = '?tab=chart-of-accounts&export=coa_csv';
            } else if (targetTab === 'financial-reports') {
                updateFinancialReportExport();
            }
        }
        if (pdfMenuItem) pdfMenuItem.hidden = !permissions[viewKey];
        if (accountingExportWrap) {
            accountingExportWrap.hidden = !(permissions[exportKey] || permissions[viewKey]);
        }
    }

    function selectedFinancialReportTitle() {
        const reportSelect = reportFilterForm?.querySelector('[name="report_type"]');
        return reportSelect?.selectedOptions?.[0]?.textContent?.trim() || 'Profit & Loss Statement';
    }

    if (selectedTab === 'financial-reports') updateFinancialReportExport();
    reportFilterForm?.addEventListener('change', updateFinancialReportExport);

    function updatePill(btn) {
        if (!btn || !pill) return;
        pill.style.width = btn.offsetWidth + 'px';
        pill.style.transform = `translateX(${btn.offsetLeft - 4}px)`;
    }

    function switchTab(targetTab) {
        selectedTab = targetTab;
        buttons.forEach((btn) => {
            const isMatch = (btn.dataset.tab === targetTab);
            btn.classList.toggle('active', isMatch);
            btn.setAttribute('aria-selected', isMatch ? 'true' : 'false');
            if (isMatch) updatePill(btn);
        });

        panes.forEach((p) => {
            p.classList.toggle('active', p.id === 'pane-' + targetTab);
        });

        if (exportCsvBtn) {
            if (targetTab === 'financial-reports') updateFinancialReportExport();
        }
        updateAccountingExports(targetTab);

        if (openAddAccountBtn) {
            openAddAccountBtn.style.display = (targetTab === 'chart-of-accounts') ? 'inline-flex' : 'none';
        }
        const openAddJournalBtn = document.getElementById('openAddJournalBtn');
        if (openAddJournalBtn) {
            openAddJournalBtn.style.display = (targetTab === 'general-ledger') ? 'inline-flex' : 'none';
        }

        if (printActiveTab) {
            printActiveTab.textContent = targetTab === 'chart-of-accounts' ? 'Chart of Accounts' :
                                        (targetTab === 'financial-reports' ? selectedFinancialReportTitle() : 'General Ledger');
        }

        const url = new URL(window.location.href);
        url.searchParams.set('tab', targetTab);
        window.history.replaceState(null, '', url.toString());
    }

    buttons.forEach((btn) => {
        btn.addEventListener('click', (event) => {
            event.preventDefault();
            switchTab(btn.dataset.tab);
        });
    });

    const activeBtn = slider ? slider.querySelector('.accounting-slider-btn.active') : null;
    if (activeBtn) {
        setTimeout(() => updatePill(activeBtn), 50);
        switchTab(activeBtn.dataset.tab);
    } else {
        switchTab(selectedTab);
    }

    glFilterForm?.addEventListener('change', (event) => {
        if (event.target.matches('[name="gl_month"], [name="gl_year"]')) glFilterForm.requestSubmit();
    });
    const glSearchInput = glFilterForm?.querySelector('[name="search"]');
    let glSearchTimer;
    glSearchInput?.addEventListener('input', () => {
        clearTimeout(glSearchTimer);
        glSearchTimer = setTimeout(() => glFilterForm.requestSubmit(), 350);
    });
    window.addEventListener('resize', () => {
        const cur = slider ? slider.querySelector('.accounting-slider-btn.active') : null;
        if (cur) updatePill(cur);
    });

    // -------------------------------------------------------------
    // General Ledger Modals
    // -------------------------------------------------------------
    let linesData = {};
    try {
        const raw = document.getElementById('glLinesData');
        if (raw && raw.textContent.trim()) linesData = JSON.parse(raw.textContent);
    } catch (e) {
        console.error('Failed to parse lines cache:', e);
    }

    const linesModal = document.getElementById('journalLinesModal');
    const reverseModal = document.getElementById('reverseModal');

    let savedScrollY = 0;
    let savedBodyPaddingRight = '';

    const openModal = (m) => {
        if (!m) return;
        if (!document.querySelector('.modal.show')) {
            // Measure the actual layout change caused by locking scroll. The
            // stable scrollbar gutter may already reserve the needed space.
            savedScrollY = window.scrollY || document.documentElement.scrollTop || 0;
            savedBodyPaddingRight = document.body.style.paddingRight;
            const beforeLockWidth = document.documentElement.clientWidth;
            document.documentElement.classList.add('modal-open');
            document.body.classList.add('modal-open');
            const afterLockWidth = document.documentElement.clientWidth;
            const releasedGutter = Math.max(0, afterLockWidth - beforeLockWidth);
            if (releasedGutter > 0) {
                const currentPadding = parseFloat(getComputedStyle(document.body).paddingRight) || 0;
                document.body.style.paddingRight = `${currentPadding + releasedGutter}px`;
            }
        }

        m.hidden = false;
        m.setAttribute('aria-hidden', 'false');
        m.classList.add('show');
    };

    const closeModal = (m) => {
        if (!m) return;
        m.classList.remove('show');
        m.hidden = true;
        m.setAttribute('aria-hidden', 'true');

        if (!document.querySelector('.modal.show')) {
            document.documentElement.classList.remove('modal-open');
            document.body.classList.remove('modal-open');
            document.body.style.paddingRight = savedBodyPaddingRight;
            window.scrollTo(0, savedScrollY);
        }
    };

    // Ensure all modals start closed and hidden, and prevent wheel scrolling on background
    document.querySelectorAll('.modal').forEach((m) => {
        if (!m.classList.contains('show')) {
            m.hidden = true;
            m.setAttribute('aria-hidden', 'true');
        }
        m.addEventListener('wheel', (e) => {
            const body = e.target.closest('.modal-body');
            if (!body) {
                e.preventDefault();
                return;
            }
            const isAtTop = body.scrollTop <= 0 && e.deltaY < 0;
            const isAtBottom = (body.scrollTop + body.clientHeight >= body.scrollHeight - 1) && e.deltaY > 0;
            if (isAtTop || isAtBottom) {
                e.preventDefault();
            }
        }, { passive: false });
    });

    document.addEventListener('click', (e) => {
        if (e.target.matches('[data-close-modal]') || e.target.closest('[data-close-modal]')) {
            const om = e.target.closest('.modal');
            if (om) closeModal(om);
        }
        if (e.target.classList.contains('modal') && e.target.classList.contains('show') && e.target !== linesModal) {
            closeModal(e.target);
        }
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            document.querySelectorAll('.modal.show').forEach((modal) => {
                if (modal !== linesModal) closeModal(modal);
            });
        }
    });

    const showEntryDetails = (btn) => {
        if (!btn) return;
        const entryId = btn.dataset.entryId;
        document.getElementById('modalEntryNumber').innerHTML = '<strong style="color: #08306b; font-family: \'Poppins\', sans-serif;">' + escapeHtml(btn.dataset.entryNumber || '—') + '</strong>';
        document.getElementById('modalEntryDate').textContent = btn.dataset.entryDate || '—';
        document.getElementById('modalEntryStatus').innerHTML = '<span class="status-pill ' + (btn.dataset.entryStatus === 'Posted' ? 'status-posted' : 'status-draft') + '">' + escapeHtml(btn.dataset.entryStatus || '—') + '</span>';
        document.getElementById('modalEntryDesc').textContent = btn.dataset.entryDesc || '—';
        document.getElementById('modalEntrySource').textContent = btn.dataset.entrySource || '—';
        document.getElementById('modalTotalDebit').textContent = btn.dataset.entryDebit || window.KatungganSettings.formatCurrency(0);
        document.getElementById('modalTotalCredit').textContent = btn.dataset.entryCredit || window.KatungganSettings.formatCurrency(0);

        const tbody = document.getElementById('modalLinesBody');
        tbody.innerHTML = '';
        const lines = linesData[entryId] || [];
        if (lines.length === 0) {
            tbody.innerHTML = '<tr><td colspan="4" class="empty-state">No journal lines recorded yet.</td></tr>';
        } else {
            lines.forEach((l) => {
                const tr = document.createElement('tr');
                const debitNum = Number(l.debit || 0);
                const creditNum = Number(l.credit || 0);
                const dFmt = debitNum > 0 ? window.KatungganSettings.formatCurrency(debitNum) : '<span class="text-muted" style="color: #94a3b8;">—</span>';
                const cFmt = creditNum > 0 ? window.KatungganSettings.formatCurrency(creditNum) : '<span class="text-muted" style="color: #94a3b8;">—</span>';
                const dClass = debitNum > 0 ? 'journal-amount-debit' : '';
                const cClass = creditNum > 0 ? 'journal-amount-credit' : '';

                tr.innerHTML = `<td class="journal-col-account"><span class="journal-account-badge">${escapeHtml(l.account_code)}</span> <strong style="color: #1e293b;">${escapeHtml(l.account_name)}</strong></td><td class="journal-col-desc"><div class="journal-line-desc-text">${escapeHtml(l.description || '—')}</div></td><td class="numeric journal-col-debit ${dClass}">${dFmt}</td><td class="numeric journal-col-credit ${cClass}">${cFmt}</td>`;
                tbody.appendChild(tr);
            });
        }
        openModal(linesModal);
    };

    document.querySelectorAll('.js-view-lines').forEach((btn) => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            showEntryDetails(btn);
        });
    });

    document.querySelectorAll('.journal-entry-row').forEach((row) => {
        row.addEventListener('click', (e) => {
            if (e.target.closest('button, a, input, select, textarea, form')) return;
            e.preventDefault();
            const btn = row.querySelector('.js-view-lines');
            if (btn) showEntryDetails(btn);
        });
    });

    document.querySelectorAll('.js-open-reverse').forEach((btn) => {
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            document.getElementById('reverseEntryId').value = btn.dataset.entryId;
            document.getElementById('reverseEntryNumberDisplay').value = btn.dataset.entryNumber || '';
            document.getElementById('reverseReasonInput').value = '';
            openModal(reverseModal);
        });
    });

    // -------------------------------------------------------------
    // Chart of Accounts Modals & Form Handlers
    // -------------------------------------------------------------
    const addAccountModal = document.getElementById('addAccountModal');
    const editAccountModal = document.getElementById('editAccountModal');
    const openAddJournalBtn = document.getElementById('openAddJournalBtn');
    const addJournalModal = document.getElementById('addJournalModal');
    const manualEntryType = document.getElementById('manualEntryType');
    const manualAccountSelects = [document.getElementById('manualDebitAccount'), document.getElementById('manualCreditAccount')].filter(Boolean);
    const manualAccountFields = Array.from(document.querySelectorAll('.manual-account-field'));
    const manualEntrySubmit = document.getElementById('manualEntrySubmit');

    const updateManualAccountOptions = () => {
        const bankTransfer = manualEntryType?.value === 'Bank Transfer';
        manualAccountFields.forEach(field => { field.style.display = bankTransfer ? '' : 'none'; });
        manualAccountSelects.forEach(select => {
            select.required = bankTransfer;
            Array.from(select.options).forEach(option => {
                if (!option.value) return;
                option.disabled = bankTransfer && option.dataset.accountType !== 'Asset';
                if (option.disabled && option.selected) select.value = '';
            });
        });
        document.querySelector('.revolving-entry-help')?.toggleAttribute('hidden', bankTransfer);
        document.querySelector('.bank-transfer-entry-help')?.toggleAttribute('hidden', !bankTransfer);
        const amountLabel = document.querySelector('.manual-amount-label');
        if (amountLabel) amountLabel.textContent = bankTransfer ? `Amount (${window.KatungganSettings.currencySymbol})` : `Amount Returned (${window.KatungganSettings.currencySymbol})`;
        if (manualEntrySubmit) {
            manualEntrySubmit.textContent = bankTransfer
                ? (<?= $canPostGL ? 'true' : 'false' ?> ? 'Save & Post' : 'Save as Draft')
                : 'Save & Post';
            manualEntrySubmit.disabled = false;
            manualEntrySubmit.title = bankTransfer ? '' : 'Posting is waiting for accountant approval of the accounts and original-advance treatment.';
        }
    };
    manualEntryType?.addEventListener('change', updateManualAccountOptions);
    updateManualAccountOptions();

    document.getElementById('addJournalEntryForm')?.addEventListener('submit', (event) => {
        if (manualEntryType?.value !== 'Revolving') return;
        event.preventDefault();
        const approvalMessage = document.querySelector('.revolving-entry-help');
        if (approvalMessage) {
            approvalMessage.textContent = 'Cannot save or post this Revolving Fund Return yet. Accountant approval is required for (1) the debit account code and name, (2) the credit account code and name, and (3) whether the return must link to its original revolving fund advance. No draft or journal entry was created.';
            approvalMessage.setAttribute('role', 'alert');
            approvalMessage.setAttribute('aria-live', 'assertive');
        }
    });

    if (openAddJournalBtn && addJournalModal) {
        openAddJournalBtn.addEventListener('click', () => openModal(addJournalModal));
    }

    if (openAddAccountBtn && addAccountModal) {
        openAddAccountBtn.addEventListener('click', () => openModal(addAccountModal));
    }

    const typeSelect = document.getElementById('addAccountType');
    const groupSelect = document.getElementById('addReportGroup');
    const normalSelect = document.getElementById('addNormalBalance');

    if (typeSelect) {
        typeSelect.addEventListener('change', () => {
            const v = typeSelect.value;
            if (v === 'Asset') { groupSelect.value = 'Balance Sheet'; normalSelect.value = 'Debit'; }
            else if (v === 'Liability') { groupSelect.value = 'Balance Sheet'; normalSelect.value = 'Credit'; }
            else if (v === 'Equity') { groupSelect.value = 'Equity'; normalSelect.value = 'Credit'; }
            else if (v === 'Revenue') { groupSelect.value = 'Revenue'; normalSelect.value = 'Credit'; }
            else if (v === 'Expense') { if (groupSelect.value !== 'COS' && groupSelect.value !== 'OPEX') groupSelect.value = 'OPEX'; normalSelect.value = 'Debit'; }
        });
    }

    document.querySelectorAll('.js-edit-account').forEach((btn) => {
        btn.addEventListener('click', () => {
            const id = btn.dataset.id;
            const code = btn.dataset.code || '';
            const name = btn.dataset.name || '';
            const type = btn.dataset.type || '';
            const group = btn.dataset.group || '';
            const normal = btn.dataset.normal || '';
            const parent = btn.dataset.parent || '';
            const desc = btn.dataset.description || '';
            const active = btn.dataset.active === '1';
            const hasPosted = btn.dataset.hasPosted === '1';

            document.getElementById('editAccountId').value = id;
            document.getElementById('editAccountTitle').textContent = `Edit Account: ${code}`;
            const codeInput = document.getElementById('editAccountCode');
            const nameInput = document.getElementById('editAccountName');
            const typeInput = document.getElementById('editAccountType');
            const groupInput = document.getElementById('editReportGroup');
            const normalInput = document.getElementById('editNormalBalance');
            const parentInput = document.getElementById('editParentAccount');
            const descInput = document.getElementById('editDescription');
            const activeCheckbox = document.getElementById('editIsActive');
            const lockedNotice = document.getElementById('editLockedNotice');

            codeInput.value = code; nameInput.value = name; typeInput.value = type;
            groupInput.value = group; normalInput.value = normal; parentInput.value = parent;
            descInput.value = desc; activeCheckbox.checked = active;

            Array.from(parentInput.options).forEach((opt) => { opt.disabled = (opt.value === String(id)); });

            const codeHidden = document.getElementById('editCodeHidden');
            const nameHidden = document.getElementById('editNameHidden');
            const typeHidden = document.getElementById('editTypeHidden');
            const groupHidden = document.getElementById('editGroupHidden');
            const normalHidden = document.getElementById('editNormalHidden');
            const parentHidden = document.getElementById('editParentHidden');

            if (hasPosted) {
                lockedNotice.hidden = false;
                codeInput.readOnly = true; codeInput.style.background = '#f8fafc';
                nameInput.readOnly = true; nameInput.style.background = '#f8fafc';
                typeInput.disabled = true; typeInput.style.background = '#f8fafc';
                groupInput.disabled = true; groupInput.style.background = '#f8fafc';
                normalInput.disabled = true; normalInput.style.background = '#f8fafc';
                parentInput.disabled = true; parentInput.style.background = '#f8fafc';

                codeHidden.disabled = false; codeHidden.value = code;
                nameHidden.disabled = false; nameHidden.value = name;
                typeHidden.disabled = false; typeHidden.value = type;
                groupHidden.disabled = false; groupHidden.value = group;
                normalHidden.disabled = false; normalHidden.value = normal;
                parentHidden.disabled = false; parentHidden.value = parent;
            } else {
                lockedNotice.hidden = true;
                codeInput.readOnly = false; codeInput.style.background = '#fff';
                nameInput.readOnly = false; nameInput.style.background = '#fff';
                typeInput.disabled = false; typeInput.style.background = '#fff';
                groupInput.disabled = false; groupInput.style.background = '#fff';
                normalInput.disabled = false; normalInput.style.background = '#fff';
                parentInput.disabled = false; parentInput.style.background = '#fff';

                codeHidden.disabled = true; nameHidden.disabled = true;
                typeHidden.disabled = true; groupHidden.disabled = true;
                normalHidden.disabled = true; parentHidden.disabled = true;
            }
            openModal(editAccountModal);
        });
    });

    // -------------------------------------------------------------
    // Financial Reports Period Toggle
    // -------------------------------------------------------------
    const frPeriodSelect = document.getElementById('frReportPeriod');
    if (frPeriodSelect) {
        const frFields = document.querySelectorAll('[data-fr-period]');
        const toggleFrFields = () => {
            const p = frPeriodSelect.value;
            frFields.forEach((f) => {
                const match = f.dataset.frPeriod === p;
                f.hidden = !match;
                const inp = f.querySelector('input');
                if (inp) inp.disabled = !match;
            });
        };
        frPeriodSelect.addEventListener('change', toggleFrFields);
        toggleFrFields();
    }

    // -------------------------------------------------------------
    // Smooth Scroll & Highlight for Clickable Summary Cards
    // -------------------------------------------------------------
    document.querySelectorAll('a.summary-card[href^="#"], .js-report-jump, .js-gl-scroll').forEach(function (link) {
        link.addEventListener('click', function (e) {
            const href = this.getAttribute('href');
            if (!href || !href.startsWith('#')) return;
            const targetId = href.slice(1);
            const targetEl = document.getElementById(targetId);
            if (targetEl) {
                e.preventDefault();
                targetEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
                targetEl.classList.remove('gl-card-target-flash');
                void targetEl.offsetWidth; // trigger reflow
                targetEl.classList.add('gl-card-target-flash');
            }
        });
    });

    // Auto-scroll on initial load if URL contains hash (e.g. from filtered card click)
    if (window.location.hash) {
        const hashTarget = document.getElementById(window.location.hash.slice(1));
        if (hashTarget) {
            setTimeout(function () {
                hashTarget.scrollIntoView({ behavior: 'smooth', block: 'start' });
                hashTarget.classList.add('gl-card-target-flash');
            }, 150);
        }
    }

    function getAccountingDocOpts() {
        const activeTab = selectedTab;
        const cfg = window.accountingReportConfig || {};

        if (activeTab === 'financial-reports') {
            const financialCfg = cfg.financial || {};
            if (financialCfg.reportType && financialCfg.reportType !== 'profit_loss') {
                const statementTable = document.querySelector('#pane-financial-reports .financial-statement-print table');
                if (!statementTable) {
                    alert('Financial statement table not found.');
                    return null;
                }
                return {
                    title: String(financialCfg.reportTitle || 'Financial Statement').toUpperCase(),
                    subtitle: 'Posted Accounting Activity',
                    period: financialCfg.reportType === 'balance_sheet' || financialCfg.reportType === 'trial_balance'
                        ? 'As of ' + (financialCfg.to || 'report date')
                        : financialCfg.periodText || 'All dates',
                    filename: `Katunggan_${financialCfg.reportType}_${financialCfg.from || 'report'}_to_${financialCfg.to || 'date'}.pdf`,
                    orientation: 'portrait',
                    tableHtml: statementTable.outerHTML
                };
            }
            const pnlTable = document.querySelector('.pnl-print-only table');
            if (!pnlTable) {
                alert('Financial report table not found.');
                return null;
            }
            const pnlCfg = cfg.pnl || {};
            return {
                title: 'STATEMENT OF PROFIT & LOSS',
                subtitle: 'Managerial Statement of Profit & Loss',
                period: pnlCfg.periodText || 'All dates',
                filename: `Katunggan_Profit_and_Loss_${pnlCfg.from || 'report'}_to_${pnlCfg.to || 'date'}.pdf`,
                orientation: 'portrait',
                tableHtml: pnlTable.outerHTML
            };
        } else if (activeTab === 'chart-of-accounts') {
            const coaTable = document.querySelector('#pane-chart-of-accounts table.accounting-table');
            if (!coaTable) {
                alert('Chart of accounts table not found.');
                return null;
            }
            const coaClone = coaTable.cloneNode(true);
            coaClone.querySelectorAll('.action-column').forEach(el => el.remove());

            const rowCount = coaClone.querySelectorAll('tbody tr:not(:has(.empty-state))').length;
            if (!coaClone.querySelector('tfoot')) {
                const tfoot = document.createElement('tfoot');
                tfoot.innerHTML = `
                    <tr class="excel-total-row">
                        <td colspan="6"><strong>TOTAL ACCOUNTS LISTED (${rowCount} accounts)</strong></td>
                        <td></td>
                    </tr>
                `;
                coaClone.appendChild(tfoot);
            }

            const coaCfg = cfg.coa || {};
            return {
                title: 'CHART OF ACCOUNTS CATALOG',
                subtitle: 'Resort Account Code Classifications & Normal Balances',
                period: 'As of ' + (coaCfg.asOf || window.KatungganSettings.formatDate(new Date().toISOString())),
                filename: `Katunggan_Chart_of_Accounts_${new Date().toISOString().slice(0,10)}.pdf`,
                orientation: 'landscape',
                summaryItems: [
                    { label: 'Active Catalog Items', value: String(rowCount) }
                ],
                tableHtml: coaClone.outerHTML
            };
        } else {
            // general-ledger
            const glTable = document.querySelector('#pane-general-ledger table.accounting-table');
            if (!glTable) {
                alert('General ledger table not found.');
                return null;
            }
            const glClone = glTable.cloneNode(true);
            glClone.querySelectorAll('.action-column').forEach(el => el.remove());

            // Calculate totals
            let totalDebit = 0;
            let totalCredit = 0;
            const rows = glClone.querySelectorAll('tbody tr:not(:has(.empty-state))');
            rows.forEach(r => {
                const cells = r.querySelectorAll('td');
                if (cells.length >= 7) {
                    const dVal = Number(cells[5].textContent.replace(/[^0-9.-]+/g, '')) || 0;
                    const cVal = Number(cells[6].textContent.replace(/[^0-9.-]+/g, '')) || 0;
                    totalDebit += dVal;
                    totalCredit += cVal;
                }
            });

            if (!glClone.querySelector('tfoot')) {
                const tfoot = document.createElement('tfoot');
                tfoot.innerHTML = `
                    <tr class="excel-total-row">
                        <td colspan="5"><strong>TOTAL GENERAL LEDGER JOURNAL BALANCES (${rows.length} entries)</strong></td>
                        <td class="numeric"><strong>${window.KatungganSettings.formatCurrency(totalDebit)}</strong></td>
                        <td class="numeric"><strong>${window.KatungganSettings.formatCurrency(totalCredit)}</strong></td>
                    </tr>
                `;
                glClone.appendChild(tfoot);
            }

            const glCfg = cfg.gl || {};
            return {
                title: 'GENERAL LEDGER AUDIT REPORT',
                subtitle: 'Journal Entry Audit Trail & Traceability',
                period: glCfg.periodText || 'All dates',
                filename: `Katunggan_General_Ledger_${glCfg.from || 'report'}_to_${glCfg.to || 'date'}.pdf`,
                orientation: 'landscape',
                summaryItems: [
                    { label: 'Report Period', value: glCfg.periodText || 'All dates' },
                    { label: 'Journal Entries', value: String(rows.length) }
                ],
                tableHtml: glClone.outerHTML
            };
        }
    }

    document.getElementById('btnGlPrint')?.addEventListener('click', () => {
        const opts = getAccountingDocOpts();
        if (opts && window.KatungganPlainPrint) {
            window.KatungganPlainPrint(opts);
        }
    });

    function escapeHtml(str) {
        if (!str) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }
})();
</script>
</body>
</html>

