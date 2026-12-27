<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/general_ledger.php';
require_once __DIR__ . '/../app/expense_vouchers.php';
require_once __DIR__ . '/../app/pagination.php';

$authUser = auth_require_login($pdo);
$isVoucherReferenceRequest = $_SERVER['REQUEST_METHOD'] === 'GET'
    && ($_GET['action'] ?? '') === 'generate_voucher_reference';
$isPaymentReferenceCheckRequest = $_SERVER['REQUEST_METHOD'] === 'GET'
    && ($_GET['action'] ?? '') === 'validate_payment_reference';
if (!$isVoucherReferenceRequest && !$isPaymentReferenceCheckRequest) auth_require_permission($pdo, 'Expenses', 'view');
$user = pi_current_user();
$success = '';
$error = '';
$ledgerNotice = '';
$opexCategories = ['Payroll','Electricity','Water','Internet and Communications','Fuel and Transportation','Repairs and Maintenance','Marketing and Advertising','Licenses and Taxes','Office and Administrative Supplies','Others'];
$cosCategories = ['Food Supplies and Ingredients','Room Supplies','Souvenir Costs','Transportation and Tour Costs','Pool and Recreation Supplies','Event Supplies','Tools and Equipment','Others'];
$categories = ['OPEX' => $opexCategories, 'COS' => $cosCategories];
$canAdd = auth_user_can($pdo, 'Expenses', 'add');
$canVoid = auth_user_can($pdo, 'Expenses', 'void');
$csrf = $_SESSION['expenses_csrf'] ??= bin2hex(random_bytes(32));
$submissionToken = $_SESSION['expenses_submission_token'] ??= bin2hex(random_bytes(32));
$voucherReferenceNonce = bin2hex(random_bytes(16));

function ex_valid_date(string $value): bool {
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}
function ex_h($value): string { return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8'); }
function ex_audit(PDO $pdo, string $action, int $id, array $details, array $user): void {
    $q=$pdo->prepare('INSERT INTO audit_log(user_id,actor,action,entity,record_id,details,created_at) VALUES(NULL,?,?,?,?,?,NOW())');
    $q->execute([substr($user['name'].' ['.$user['role'].']',0,100),$action,'expenses',$id,json_encode($details,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
}

if ($isVoucherReferenceRequest) {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        if (!auth_user_can($pdo, 'Expenses', 'view')) {
            http_response_code(403);
            echo json_encode(['error' => 'You do not have permission to view Expenses. Ask an Admin to review your access.']);
            exit;
        }
        if (!auth_user_can($pdo, 'Expenses', 'add')) {
            http_response_code(403);
            echo json_encode(['error' => 'You do not have permission to add expenses. Ask an Admin to grant Expenses add permission.']);
            exit;
        }
        $voucherType = trim((string)($_GET['voucher_type'] ?? ''));
        $prefix = match ($voucherType) {
            'Cash Voucher' => 'CV',
            'Check Voucher' => 'CHV',
            default => '',
        };
        $nonce = trim((string)($_GET['nonce'] ?? ''));
        if ($prefix === '' || preg_match('/^[a-f0-9]{32}$/', $nonce) !== 1) {
            http_response_code(400);
            echo json_encode(['error' => 'Choose a valid voucher type and reload the form.']);
            exit;
        }

        $issuedReferences = $_SESSION['expenses_voucher_references'] ?? [];
        if (!is_array($issuedReferences)) $issuedReferences = [];
        foreach ($issuedReferences as $issuedNonce => $issued) {
            if (!is_array($issued) || (int)($issued['created_at'] ?? 0) < time() - 3600) {
                unset($issuedReferences[$issuedNonce]);
            }
        }
        $reservedReferences = [];
        foreach ($issuedReferences as $issued) {
            foreach (($issued['references'] ?? []) as $referencesByType) {
                if (!is_array($referencesByType)) continue;
                foreach (array_keys($referencesByType) as $issuedReference) {
                    $reservedReferences[(string)$issuedReference] = true;
                }
            }
        }
        $referenceSet = $issuedReferences[$nonce] ?? [
            'submission_token' => $submissionToken,
            'created_at' => time(),
            'references' => [],
        ];
        if (!hash_equals($submissionToken, (string)($referenceSet['submission_token'] ?? ''))) {
            http_response_code(400);
            echo json_encode(['error' => 'This voucher form has expired. Reload and try again.']);
            exit;
        }

        $reference = ex_unique_voucher_reference($pdo, $prefix, $reservedReferences);
        $referenceSet['created_at'] = time();
        $referenceSet['references'][$voucherType][$reference] = true;
        $issuedReferences[$nonce] = $referenceSet;
        $_SESSION['expenses_voucher_references'] = $issuedReferences;
        echo json_encode(['reference_number' => $reference]);
    } catch (PDOException $e) {
        http_response_code(500);
        error_log('Voucher reference database query failed: ' . $e->getMessage());
        echo json_encode(['error' => 'Voucher reference storage is unavailable. Verify the Expenses table and reference-number database index.']);
    } catch (RuntimeException $e) {
        http_response_code(503);
        echo json_encode(['error' => $e->getMessage()]);
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('Voucher reference generation failed: ' . $e->getMessage());
        echo json_encode(['error' => 'A server error prevented voucher reference generation. Check the PHP error log.']);
    }
    exit;
}

if ($isPaymentReferenceCheckRequest) {
    header('Content-Type: application/json; charset=UTF-8');
    try {
        if (!auth_user_can($pdo, 'Expenses', 'view') || !auth_user_can($pdo, 'Expenses', 'add')) {
            http_response_code(403);
            echo json_encode(['error' => 'You do not have permission to validate expense payment references.']);
            exit;
        }
        $referenceType = trim((string)($_GET['reference_type'] ?? ''));
        if ($referenceType === 'check') {
            $bankName = trim((string)($_GET['bank_name'] ?? ''));
            $checkNumber = trim((string)($_GET['check_number'] ?? ''));
            if ($bankName === '' || strlen($bankName) > 80 || $checkNumber === '' || strlen($checkNumber) > 80) {
                http_response_code(400);
                echo json_encode(['error' => 'Enter the bank and check number.']);
                exit;
            }
            $duplicate = $pdo->prepare('SELECT 1 FROM expenses WHERE bank_name=? AND check_number=? LIMIT 1');
            $duplicate->execute([$bankName, $checkNumber]);
        } elseif ($referenceType === 'maya') {
            $paymentReference = trim((string)($_GET['payment_reference_number'] ?? ''));
            if ($paymentReference === '' || strlen($paymentReference) > 100) {
                http_response_code(400);
                echo json_encode(['error' => 'Enter the Maya transaction reference number.']);
                exit;
            }
            $duplicate = $pdo->prepare("SELECT 1 FROM expenses WHERE payment_method='Maya' AND payment_reference_number=? LIMIT 1");
            $duplicate->execute([$paymentReference]);
        } else {
            http_response_code(400);
            echo json_encode(['error' => 'Choose a supported payment reference type.']);
            exit;
        }
        $isAvailable = $duplicate->fetchColumn() === false;
        echo json_encode([
            'available' => $isAvailable,
            'message' => $isAvailable ? '' : ($referenceType === 'check'
                ? 'This check number was already used for this bank account.'
                : 'This Maya transaction reference number was already recorded.'),
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        error_log('Expense payment-reference validation failed: ' . $e->getMessage());
        echo json_encode(['error' => 'Payment reference validation is temporarily unavailable.']);
    }
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($csrf, (string)($_POST['_csrf'] ?? ''))) throw new RuntimeException('Your page session expired. Reload and try again.');
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'create') {
            auth_require_permission($pdo, 'Expenses', 'add');
            if (!hash_equals($submissionToken, (string)($_POST['submission_token'] ?? ''))) throw new RuntimeException('This expense form was already submitted or has expired. Reload the page before trying again.');
            $selectedPaymentMethod = trim((string)($_POST['payment_method'] ?? ''));
            $voucherType = match ($selectedPaymentMethod) {
                'Cash Voucher' => 'Cash Voucher',
                'Check Voucher' => 'Check Voucher',
                default => 'Standard',
            };
            $date = trim((string)($_POST['expense_date'] ?? ''));
            $class = (string)($_POST['classification'] ?? '');
            $category = trim((string)($_POST['category'] ?? ''));
            $payee = trim((string)($_POST['payee'] ?? ''));
            $amountRaw = trim((string)($_POST['amount'] ?? ''));
            $method = $selectedPaymentMethod;
            $reference = trim((string)($_POST['reference_number'] ?? ''));
            $paymentReferenceNumber = trim((string)($_POST['payment_reference_number'] ?? ''));
            $bankChoice = trim((string)($_POST['bank_name'] ?? ''));
            $otherBankName = trim((string)($_POST['other_bank_name'] ?? ''));
            $bankName = '';
            $bankAccount = '';
            $checkNumber = trim((string)($_POST['check_number'] ?? ''));
            $voucherReferenceNonce = trim((string)($_POST['voucher_reference_nonce'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            $remarks = trim((string)($_POST['remarks'] ?? ''));
            $customCategory = trim((string)($_POST['custom_category'] ?? ''));
            if ($voucherType === 'Cash Voucher') {
                $method = 'Cash';
            }
            if ($voucherType !== 'Standard') {
                $issued = $_SESSION['expenses_voucher_references'][$voucherReferenceNonce] ?? null;
                if (
                    !is_array($issued) ||
                    !hash_equals($submissionToken, (string)($issued['submission_token'] ?? '')) ||
                    empty($issued['references'][$voucherType][$reference])
                ) {
                    throw new RuntimeException('The voucher reference is missing or expired. Reselect the voucher type and try again.');
                }
                $duplicateReference = $pdo->prepare('SELECT 1 FROM expenses WHERE reference_number=? LIMIT 1');
                $duplicateReference->execute([$reference]);
                if ($reference === '' || $duplicateReference->fetchColumn() !== false) {
                    throw new RuntimeException('This voucher reference is no longer available. Reselect the voucher type to generate another.');
                }
            }
            if ($voucherType === 'Check Voucher') {
                if (!in_array($bankChoice, ['Security Bank', 'Maya', 'Others'], true)) {
                    throw new RuntimeException('Choose a bank for the check voucher.');
                }
                $bankName = $bankChoice === 'Others' ? $otherBankName : $bankChoice;
                if ($bankName === '' || strlen($bankName) > 80) {
                    throw new RuntimeException('Choose a valid bank for the check voucher.');
                }
                if ($bankName === 'Maya') {
                    $method = 'Maya';
                    $bankAccount = '';
                    $checkNumber = '';
                } else {
                    $method = 'Check';
                    if ($checkNumber === '') {
                        throw new RuntimeException('Check payments require a check number.');
                    }
                    $duplicateCheck = $pdo->prepare('SELECT id FROM expenses WHERE bank_name=? AND check_number=? LIMIT 1');
                    $duplicateCheck->execute([$bankName, $checkNumber]);
                    if ($duplicateCheck->fetchColumn() !== false) {
                        throw new RuntimeException('This check number was already used for this bank.');
                    }
                }
            }
            $isMayaPayment = $method === 'Maya';
            if ($isMayaPayment) {
                if ($paymentReferenceNumber === '' || strlen($paymentReferenceNumber) > 100) {
                    throw new RuntimeException('Enter a Maya transaction reference number of 100 characters or fewer.');
                }
                $duplicateMayaReference = $pdo->prepare("SELECT id FROM expenses WHERE payment_method='Maya' AND payment_reference_number=? LIMIT 1");
                $duplicateMayaReference->execute([$paymentReferenceNumber]);
                if ($duplicateMayaReference->fetchColumn() !== false) {
                    throw new RuntimeException('This Maya transaction reference number has already been recorded.');
                }
                if ($voucherType === 'Standard') $bankName = '';
            } else {
                $paymentReferenceNumber = '';
                if ($voucherType !== 'Check Voucher') {
                    $bankAccount = '';
                    $checkNumber = '';
                }
            }
            if (!ex_valid_date($date)) throw new RuntimeException('Choose a valid expense date.');
            $voucherDate = null;
            if ($voucherType === 'Cash Voucher' || ($voucherType === 'Check Voucher' && $bankName !== 'Maya')) {
                $voucherDate = trim((string)($_POST['voucher_date'] ?? ''));
                if (!ex_valid_date($voucherDate)) throw new RuntimeException($voucherType === 'Check Voucher' ? 'Choose a valid Check Date.' : 'Choose a valid Voucher Date.');
            }
            if ($category === 'Tools and Equipment') {
                $class = 'OPEX';
            }
            if ($category === 'Others') {
                if ($customCategory === '') throw new RuntimeException('Please specify the category description for Others.');
                $category = 'Others: ' . substr($customCategory, 0, 90);
            } elseif (!isset($categories[$class]) || !in_array($category, $categories[$class], true)) {
                throw new RuntimeException('The selected category does not match the classification.');
            }
            if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $amountRaw) || !is_finite((float)$amountRaw)) throw new RuntimeException('Enter a non-negative amount with up to two decimal places.');
            if (!in_array($method, ['Cash','Credit Card','Online','Maya','Check'], true)) {
                throw new RuntimeException('Choose a valid payment method.');
            }
            $pdo->beginTransaction();
            $insert = $pdo->prepare("
                INSERT INTO expenses(
                    submission_token,expense_date,voucher_date,classification,category,payee,amount,payment_method,
                    reference_number,payment_reference_number,voucher_type,bank_name,bank_account_number,check_number,
                    description,remarks,status,created_by
                ) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'Recorded',?)
            ");
            $insert->execute([
                $submissionToken,$date,$voucherDate,$class,$category,$payee ?: null,$amountRaw,$method,
                $reference ?: null,$paymentReferenceNumber ?: null,$voucherType,$bankName ?: null,$bankAccount ?: null,$checkNumber ?: null,
                $description,$remarks ?: null,substr($user['name'].' ['.$user['role'].']',0,100)
            ]);
            $id = (int)$pdo->lastInsertId();
            $entryDescription = match ($voucherType) {
                'Cash Voucher' => 'Cash Voucher Expense ' . $category . ' · ' . $reference,
                'Check Voucher' => $bankName === 'Maya'
                    ? 'Check Voucher Expense ' . $category . ' · Maya Ref ' . $paymentReferenceNumber . ' · ' . $reference
                    : 'Check Voucher Expense ' . $category . ' · ' . $bankName . ' · Check ' . $checkNumber . ' · ' . $reference,
                default => 'Expense ' . $category . ' · ' . ($paymentReferenceNumber ?: ($reference ?: ('#' . $id))),
            };
            $entryId = gl_create_source_draft($pdo, 'expenses', $id, $date, $entryDescription, $authUser);
            $postingIssue = gl_try_auto_post_source($pdo, $entryId, $authUser, false);
            ex_audit($pdo, 'Record Expense', $id, [
                'classification'=>$class,
                'category'=>$category,
                'amount'=>$amountRaw,
                'payment_method'=>$method,
                'voucher_type'=>$voucherType,
                'reference_number'=>$reference ?: null,
                'payment_reference_number'=>$paymentReferenceNumber ?: null,
                'voucher_date'=>$voucherDate,
                'bank_name'=>$bankName ?: null,
                'bank_account_number_last_four'=>$bankAccount !== '' ? substr($bankAccount, -4) : null,
                'check_number'=>$checkNumber ?: null
            ], $user);
            $pdo->commit();
            if ($voucherReferenceNonce !== '') unset($_SESSION['expenses_voucher_references'][$voucherReferenceNonce]);
            $_SESSION['expenses_submission_token'] = bin2hex(random_bytes(32));
            $submissionToken = $_SESSION['expenses_submission_token'];
            $success = 'Expense recorded.';
            if ($postingIssue !== null) $ledgerNotice = 'The expense was saved, but its General Ledger entry remains a draft: ' . $postingIssue;
        } elseif ($action === 'void') {
            auth_require_permission($pdo, 'Expenses', 'void');
            $reason = trim((string)($_POST['void_reason'] ?? ''));
            $id = filter_var($_POST['expense_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id || $reason === '') throw new RuntimeException('A valid expense and voiding reason are required.');
            $pinHash = '';
            try { $q=$pdo->prepare("SELECT setting_value FROM app_security_settings WHERE setting_key='admin_pin_hash'"); $q->execute(); $pinHash=(string)$q->fetchColumn(); } catch (Throwable $ignored) {}
            if ($pinHash === '' || !password_verify((string)($_POST['admin_pin'] ?? ''), $pinHash)) throw new RuntimeException('Admin verification failed. Configure and enter the Admin PIN before voiding.');
            $pdo->beginTransaction();
            $postedEntry = $pdo->prepare("SELECT id FROM journal_entries WHERE source_table='expenses' AND source_id=? AND status='Posted' FOR UPDATE");
            $postedEntry->execute([(int)$id]);
            $postedEntryId = $postedEntry->fetchColumn();
            if ($postedEntryId && !auth_user_can($pdo, 'General Ledger', 'reverse')) throw new RuntimeException('This expense has a posted journal entry. General Ledger reverse permission is required before it can be voided.');
            $q=$pdo->prepare("UPDATE expenses SET status='Voided',void_reason=?,voided_by=?,voided_at=NOW() WHERE id=? AND status='Recorded'");
            $q->execute([$reason,substr($user['name'].' [Admin]',0,100),$id]);
            if ($q->rowCount() !== 1) throw new RuntimeException('This expense is already voided or no longer exists.');
            if ($postedEntryId) gl_reverse_entry($pdo, (int)$postedEntryId, 'Expense voided: ' . $reason, $authUser);
            ex_audit($pdo,'Void Expense',(int)$id,['reason'=>$reason],$user);
            $pdo->commit();
            $success = $postedEntryId ? 'Expense voided and a reversing journal entry was posted.' : 'Expense marked voided. Its unposted draft remains excluded from financial reports.';
        } else throw new RuntimeException('Unsupported expense action.');
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $error = $e instanceof RuntimeException ? $e->getMessage() : 'Unable to save the expense. Please check the Expenses migration and try again.';
    if (!($e instanceof RuntimeException)) error_log('Expenses module error: '.$e->getMessage());
}

$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));
$classFilter = (string)($_GET['classification'] ?? 'All');
$categoryFilter = trim((string)($_GET['category'] ?? 'All'));
$statusFilter = (string)($_GET['status'] ?? 'All');
$search = trim((string)($_GET['search'] ?? ''));
if ($from !== '' && !ex_valid_date($from)) $from = '';
if ($to !== '' && !ex_valid_date($to)) $to = '';
if ($from !== '' && $to !== '' && $to < $from) { $to = $from; }
$expenseWhere = ['1=1'];
$expenseParams = [];
if ($from !== '') { $expenseWhere[] = 'expense_date >= ?'; $expenseParams[] = $from; }
if ($to !== '') { $expenseWhere[] = 'expense_date <= ?'; $expenseParams[] = $to; }
if (isset($categories[$classFilter])) {
    $expenseWhere[] = 'classification = ?';
    $expenseParams[] = $classFilter;
} elseif ($classFilter === 'Inventory Purchases') {
    $expenseWhere[] = '1=0';
}
if ($categoryFilter === 'Inventory Purchases') {
    $expenseWhere[] = '1=0';
} elseif ($categoryFilter !== '' && $categoryFilter !== 'All' && in_array($categoryFilter, array_merge($opexCategories, $cosCategories), true)) {
    $expenseWhere[] = 'category = ?';
    $expenseParams[] = $categoryFilter;
}
if ($statusFilter === 'Valid') $expenseWhere[] = "status='Recorded'";
elseif ($statusFilter === 'Voided') $expenseWhere[] = "status='Voided'";
if ($search !== '') {
    $expenseWhere[] = '(payee LIKE ? OR reference_number LIKE ? OR payment_reference_number LIKE ? OR description LIKE ?)';
    $like = '%' . $search . '%';
    array_push($expenseParams, $like, $like, $like, $like);
}
$expenseFilterSql = implode(' AND ', $expenseWhere);

$inventoryPurchaseWhere = ['1=1'];
$inventoryPurchaseParams = [];
if ($from !== '') { $inventoryPurchaseWhere[] = 'receipt_rows.expense_date >= ?'; $inventoryPurchaseParams[] = $from; }
if ($to !== '') { $inventoryPurchaseWhere[] = 'receipt_rows.expense_date <= ?'; $inventoryPurchaseParams[] = $to; }
if (isset($categories[$classFilter])) $inventoryPurchaseWhere[] = '1=0';
if ($categoryFilter !== '' && $categoryFilter !== 'All' && in_array($categoryFilter, array_merge($opexCategories, $cosCategories), true)) {
    $inventoryPurchaseWhere[] = '1=0';
}
if ($statusFilter === 'Voided') $inventoryPurchaseWhere[] = '1=0';
if ($search !== '') {
    $inventoryPurchaseWhere[] = '(receipt_rows.payee LIKE ? OR receipt_rows.po_number LIKE ? OR receipt_rows.receipt_reference LIKE ? OR receipt_rows.payment_method LIKE ?)';
    $like = '%' . $search . '%';
    array_push($inventoryPurchaseParams, $like, $like, $like, $like);
}
$inventoryPurchaseFilterSql = implode(' AND ', $inventoryPurchaseWhere);

$expenses = [];
$reportExpenses = [];
$summary = ['total' => 0, 'opex' => 0, 'cos' => 0, 'voided' => 0, 'inventory_purchases' => 0];
$schemaReady = false;
$inventoryPurchasesReady = false;
$inventoryPurchasesUnavailable = false;
$totalExpensesCount = 0;
$expensePerPageChoice = (int)($_GET['per_page'] ?? 25);
$expensePage = (int)($_GET['page'] ?? 1);
try {
    $schemaReady=(bool)$pdo->query("SHOW TABLES LIKE 'expenses'")->fetchColumn();
    if ($schemaReady) {
        $requiredInventoryTables = ['stock_receipts', 'stock_receipt_items', 'purchase_orders', 'supplier_payments'];
        $missingInventoryTables = [];
        foreach ($requiredInventoryTables as $tableName) {
            if (!$pdo->query('SHOW TABLES LIKE ' . $pdo->quote($tableName))->fetchColumn()) {
                $missingInventoryTables[] = $tableName;
            }
        }
        $inventoryPurchasesReady = $missingInventoryTables === [];
        $inventoryPurchasesUnavailable = !$inventoryPurchasesReady;
        if ($inventoryPurchasesUnavailable) {
            error_log('Inventory Purchases display unavailable; missing Purchase & Payables tables: ' . implode(', ', $missingInventoryTables));
        }

        $expenseRegisterSql = "
            SELECT
                id AS record_id,
                'expense' AS source_type,
                expense_date,
                voucher_date,
                classification,
                category,
                payee,
                description,
                payment_method,
                reference_number,
                payment_reference_number,
                amount,
                status,
                void_reason,
                NULL AS po_number,
                NULL AS receipt_reference
            FROM expenses
            WHERE {$expenseFilterSql}
        ";
        $registerSql = $expenseRegisterSql;
        $registerParams = $expenseParams;

        if ($inventoryPurchasesReady) {
            $receiptBaseSql = "
                SELECT
                    sr.id AS record_id,
                    DATE(sr.receipt_date) AS expense_date,
                    po.po_number,
                    sr.receipt_reference,
                    COALESCE(NULLIF(sr.supplier_name, ''), '') AS payee,
                    COALESCE(sr.total_receipt_cost, receipt_totals.receipt_cost, 0) AS amount,
                    (
                        CASE
                            WHEN sr.payment_status = 'Paid' AND COALESCE(sr.amount_paid, 0) <= 0.009
                                THEN COALESCE(sr.total_receipt_cost, receipt_totals.receipt_cost, 0)
                            ELSE COALESCE(sr.amount_paid, 0)
                        END + COALESCE(supplier_payment_totals.amount_paid, 0)
                    ) AS paid_total,
                    CASE
                        WHEN COALESCE(NULLIF(sr.payment_method, ''), 'Unpaid') = 'Unpaid'
                            THEN COALESCE(NULLIF(supplier_payment_totals.payment_methods, ''), 'Unpaid')
                        WHEN COALESCE(supplier_payment_totals.payment_methods, '') = ''
                            THEN sr.payment_method
                        WHEN FIND_IN_SET(sr.payment_method, supplier_payment_totals.payment_methods) > 0
                            THEN supplier_payment_totals.payment_methods
                        ELSE CONCAT(sr.payment_method, ', ', supplier_payment_totals.payment_methods)
                    END AS payment_method
                FROM stock_receipts sr
                JOIN purchase_orders po ON po.id = sr.purchase_order_id
                LEFT JOIN (
                    SELECT
                        sri.receipt_id,
                        SUM(CASE
                            WHEN sri.approval_status IS NULL OR sri.approval_status <> 'Rejected'
                                THEN COALESCE(sri.total_cost, sri.quantity_accepted * sri.unit_cost, 0)
                            ELSE 0
                        END) AS receipt_cost
                    FROM stock_receipt_items sri
                    GROUP BY sri.receipt_id
                ) receipt_totals ON receipt_totals.receipt_id = sr.id
                LEFT JOIN (
                    SELECT
                        receipt_id,
                        COALESCE(SUM(amount), 0) AS amount_paid,
                        GROUP_CONCAT(DISTINCT payment_method ORDER BY payment_method SEPARATOR ', ') AS payment_methods
                    FROM supplier_payments
                    WHERE receipt_id IS NOT NULL
                        AND COALESCE(remarks, '') <> 'Paid at receipt confirmation'
                    GROUP BY receipt_id
                ) supplier_payment_totals ON supplier_payment_totals.receipt_id = sr.id
                WHERE sr.is_direct_purchase = 0
                    AND sr.approval_status IN ('Received', 'Excess Approved', 'Excess Rejected')
            ";
            $receiptRegisterSql = "
                SELECT
                    receipt_rows.record_id,
                    'inventory_purchase' AS source_type,
                    receipt_rows.expense_date,
                    NULL AS voucher_date,
                    'Inventory Purchases' AS classification,
                    'Inventory Purchases' AS category,
                    receipt_rows.payee,
                    CONCAT('PO ', receipt_rows.po_number, ' · Receiving ', receipt_rows.receipt_reference) AS description,
                    receipt_rows.payment_method,
                    CONCAT(receipt_rows.po_number, ' · ', receipt_rows.receipt_reference) AS reference_number,
                    NULL AS payment_reference_number,
                    receipt_rows.amount,
                    CASE
                        WHEN receipt_rows.amount > 0.009 AND receipt_rows.paid_total >= receipt_rows.amount - 0.009 THEN 'Paid'
                        WHEN receipt_rows.paid_total > 0.009 THEN 'Partially Paid'
                        ELSE 'Unpaid'
                    END AS status,
                    NULL AS void_reason,
                    receipt_rows.po_number,
                    receipt_rows.receipt_reference
                FROM ({$receiptBaseSql}) receipt_rows
                WHERE {$inventoryPurchaseFilterSql}
            ";
            $registerSql .= ' UNION ALL ' . $receiptRegisterSql;
            $registerParams = array_merge($expenseParams, $inventoryPurchaseParams);
        }

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM ({$registerSql}) register_records");
        $countStmt->execute($registerParams);
        $totalExpensesCount=(int)$countStmt->fetchColumn();

        $expensePagination = app_paginate($totalExpensesCount, $expensePage, $expensePerPageChoice);

        $q = $pdo->prepare("
            SELECT * FROM ({$registerSql}) register_records
            ORDER BY expense_date DESC, record_id DESC, source_type ASC
            LIMIT {$expensePagination['per_page']} OFFSET {$expensePagination['offset']}
        ");
        $q->execute($registerParams);
        $expenses=$q->fetchAll();

        // Matching records for export / print reports preview (up to 1000)
        $q = $pdo->prepare("
            SELECT * FROM ({$registerSql}) register_records
            ORDER BY expense_date DESC, record_id DESC, source_type ASC
        ");
        $q->execute($registerParams);
        $reportExpenses=$q->fetchAll();

        $q = $pdo->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN status='Recorded' THEN amount ELSE 0 END), 0) AS total,
                COALESCE(SUM(CASE WHEN status='Recorded' AND classification='OPEX' THEN amount ELSE 0 END), 0) AS opex,
                COALESCE(SUM(CASE WHEN status='Recorded' AND classification='COS' THEN amount ELSE 0 END), 0) AS cos,
                COALESCE(SUM(CASE WHEN status='Voided' THEN amount ELSE 0 END), 0) AS voided
            FROM expenses
            WHERE {$expenseFilterSql}
        ");
        $q->execute($expenseParams);
        $summary=$q->fetch() ?: $summary;
        if ($inventoryPurchasesReady) {
            $q = $pdo->prepare("SELECT COALESCE(SUM(inventory_rows.amount), 0) FROM ({$receiptRegisterSql}) inventory_rows");
            $q->execute($inventoryPurchaseParams);
            $summary['inventory_purchases'] = (float)$q->fetchColumn();
        }
    } else {
        $expensePagination = app_paginate(0, $expensePage, $expensePerPageChoice);
    }
} catch (Throwable $e) {
    error_log('Expense listing failed: '.$e->getMessage());
    $expensePagination = app_paginate(0, $expensePage, $expensePerPageChoice);
}
$allCategories=array_merge($opexCategories,$cosCategories);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Expenses &amp; Cost of Services</title><link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>"><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet"><link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>"><link rel="stylesheet" href="css/collections.css?v=20261223_01"><link rel="stylesheet" href="css/expenses.css?v=<?= filemtime(__DIR__ . '/css/expenses.css') ?>"></head><body>
<div class="page-layout"><?php require __DIR__.'/../app/sidebar.php'; ?><main class="main-content expenses-page"><?php require __DIR__.'/../app/header.php'; ?>
<div class="print-header" style="display: none;">
    <div class="print-brand">
        <h2>KATUNGGAN COVE RESORT</h2>
        <h1>Expenses &amp; Cost of Services Report</h1>
        <p>OPEX and COS disbursements; Inventory Purchases shown for monitoring only.</p>
    </div>
    <div class="print-meta">
        <div>Date: <strong><?= date('m-d-Y') ?></strong></div>
        <div>System: <strong>Accounting Management System</strong></div>
    </div>
</div>
<header class="page-header"><div><h1 class="page-title">Expenses &amp; Cost of Services</h1><p class="page-description">Manage resort operating expenses, vendor disbursements, and direct service costs.</p></div><div class="header-actions"><?php if($canAdd): ?><button class="btn btn-primary" type="button" data-open-modal="recordExpenseModal">+ Record Expense</button><?php endif ?><button class="btn btn-secondary" type="button" data-open-modal="expenseReportsModal">Reports</button></div></header>
<?php if ($success): ?><div class="notice notice-success" role="status"><?=ex_h($success)?></div><?php endif ?><?php if ($error): ?><div class="notice notice-error" role="alert"><?=ex_h($error)?></div><?php endif ?><?php if ($ledgerNotice): ?><div class="notice notice-info" role="status"><?=ex_h($ledgerNotice)?> Review the entry in General Ledger.</div><?php endif ?>
<?php if (!$schemaReady): ?><div class="notice notice-error"><strong>Expenses database setup required.</strong> Verify <code>katunggan_accounting_production</code> is initialized and reload this page.</div><?php endif ?>
<?php if ($schemaReady && $inventoryPurchasesUnavailable): ?><div class="notice notice-error" role="alert">Inventory Purchases monitoring is unavailable because one or more Purchase &amp; Payables tables are missing.</div><?php endif ?>
<!-- Summary cards removed: the report period controls are the primary report summary. -->
<!-- <section class="summary-grid">
    <article class="summary-card"><span class="summary-label">Total Disbursements</span><strong class="summary-value">₱<?=number_format((float)$summary['total'],2)?></strong></article>
    <article class="summary-card"><span class="summary-label">Operating Expenses (OPEX)</span><strong class="summary-value">₱<?=number_format((float)$summary['opex'],2)?></strong></article>
    <article class="summary-card"><span class="summary-label">Direct Cost of Services (COS)</span><strong class="summary-value">₱<?=number_format((float)$summary['cos'],2)?></strong></article>
</section> -->
<section class="panel expenses-table-panel">
    <div class="panel-header"><div><h2 class="panel-title">Expense Records</h2><p class="panel-subtitle">Amounts follow the selected filters and date range.</p></div></div>
    <div class="table-wrap">
        <table class="data-table expenses-register-table">
            <thead><tr><th>Date</th><th>Payee / Vendor</th><th>Description / Purpose</th><th>Payment</th><th class="numeric">Amount</th><th>Status</th><th class="action-column">Actions</th></tr></thead>
            <tbody>
            <?php if (!$expenses): ?>
                <tr><td colspan="7" class="empty-state">No records match these filters.</td></tr>
            <?php else: foreach ($expenses as $expense): ?>
                <?php
                $isInventoryPurchase = $expense['source_type'] === 'inventory_purchase';
                $inventoryStatusClass = match ($expense['status']) {
                    'Paid' => 'inventory-payment-status-paid',
                    'Partially Paid' => 'inventory-payment-status-partial',
                    default => 'inventory-payment-status-unpaid',
                };
                $displayReferences = array_filter(
                    [$expense['reference_number'] ?? null, !empty($expense['payment_reference_number']) ? 'Maya ' . $expense['payment_reference_number'] : null],
                    static fn($value) => $value !== null && $value !== ''
                );
                $detailPayload = [
                    'source_type' => $expense['source_type'],
                    'expense_date' => pi_date($expense['expense_date']),
                    'voucher_date' => !empty($expense['voucher_date']) ? pi_date($expense['voucher_date']) : '—',
                    'classification' => $expense['classification'],
                    'category' => $expense['category'],
                    'payee' => $expense['payee'] ?: '—',
                    'description' => $expense['description'] ?: '—',
                    'payment_method' => $expense['payment_method'] ?: '—',
                    'reference' => implode(' · ', $displayReferences) ?: '—',
                    'amount' => '₱' . number_format((float)$expense['amount'], 2),
                    'status' => $expense['status'],
                    'void_reason' => $expense['void_reason'] ?: '—',
                    'po_number' => $expense['po_number'] ?: '—',
                    'receipt_reference' => $expense['receipt_reference'] ?: '—',
                ];
                $displayDescription = $isInventoryPurchase
                    ? 'Inventory · ' . ($expense['po_number'] ?: 'Purchase')
                    : ($expense['description'] ?: '—');
                ?>
                <tr data-source-type="<?=ex_h($expense['source_type'])?>">
                    <td data-label="Date"><?=pi_date($expense['expense_date'])?></td>
                    <td data-label="Payee / Vendor"><?=ex_h($expense['payee'] ?: '—')?></td>
                    <td data-label="Description / Purpose" class="expense-register-description" title="<?=ex_h($displayDescription)?>"><?=ex_h($displayDescription)?></td>
                    <td data-label="Payment"><?=ex_h($expense['payment_method'])?></td>
                    <td data-label="Amount" class="numeric">₱<?=number_format((float)$expense['amount'], 2)?></td>
                    <td data-label="Status"><span class="status-pill <?=$isInventoryPurchase ? $inventoryStatusClass : ($expense['status'] === 'Voided' ? 'status-cancelled' : 'status-posted')?>"><?=ex_h($expense['status'])?></span></td>
                    <td data-label="Actions" class="action-column">
                        <button type="button" class="expense-row-action" data-view-expense="<?=ex_h(json_encode($detailPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT))?>" title="View Details" aria-label="View details for <?=ex_h($expense['payee'] ?: ($expense['po_number'] ?: 'expense'))?>">
                            View
                        </button>
                        <?php if (!$isInventoryPurchase && $canVoid && $expense['status'] === 'Recorded'): ?>
                            <button type="button" class="expense-row-action expense-row-action-void" data-void-expense="<?=$expense['record_id']?>" data-expense-label="<?=ex_h(pi_date($expense['expense_date']) . ' · ' . $expense['category'] . ' · ₱' . number_format((float)$expense['amount'], 2))?>" title="Void Expense" aria-label="Void expense for <?=ex_h($expense['payee'] ?: 'vendor')?>">
                                Void
                            </button>
                        <?php endif ?>
                    </td>
                </tr>
            <?php endforeach; endif ?>
            </tbody>
        </table>
    </div>
    <?=app_render_pagination($expensePagination, 'expenses.php', $_GET, 'expense records')?>
</section>
</main></div>
<div class="modal" id="expenseDetailsModal" aria-hidden="true">
    <div class="modal-dialog modal-paper">
        <div class="modal-header">
            <div><h2>Expense Details</h2></div>
            <div class="expense-details-header-actions">
                <span id="expenseDetailStatus" class="status-pill expense-details-status" hidden></span>
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>
        </div>
        <div class="modal-body">
            <div class="expense-details-content">
                <section class="expense-details-highlight" aria-label="Expense amount and record summary">
                    <div class="expense-details-amount"><span>Total Expense</span><strong id="expenseDetailAmount">?</strong></div>
                    <div class="expense-details-highlight-meta">
                        <div><span>Record Type</span><strong id="expenseDetailSourceType">?</strong></div>
                        <div><span>Expense Date</span><strong id="expenseDetailHighlightDate">?</strong></div>
                    </div>
                </section>
                <section class="expense-details-section">
                    <h3>Basic Information</h3>
                    <dl class="expense-details-grid">
                        <div><dt>Payee / Vendor</dt><dd id="expenseDetailPayee">?</dd></div>
                        <div><dt>Payment Method</dt><dd id="expenseDetailPayment">?</dd></div>
                        <div><dt>Classification</dt><dd id="expenseDetailClassification">?</dd></div>
                        <div><dt>Category</dt><dd id="expenseDetailCategory">?</dd></div>
                        <div><dt>Date</dt><dd id="expenseDetailDate">?</dd></div>
                        <div><dt>Voucher Date</dt><dd id="expenseDetailVoucherDate">?</dd></div>
                    </dl>
                </section>
                <section class="expense-details-section">
                    <h3>Transaction References</h3>
                    <dl class="expense-details-grid expense-details-reference-grid">
                        <div><dt>Purchase Order</dt><dd id="expenseDetailPurchaseOrder">?</dd></div>
                        <div><dt>Receipt Reference</dt><dd id="expenseDetailReceiptReference">?</dd></div>
                        <div><dt>Reference</dt><dd id="expenseDetailReference">?</dd></div>
                    </dl>
                </section>
                <section class="expense-details-section expense-details-description">
                    <h3>Description / Purpose</h3>
                    <p id="expenseDetailDescription">?</p>
                </section>
                <section id="expenseDetailVoidSection" class="expense-details-section expense-details-void" hidden>
                    <h3>Void Information</h3>
                    <dl class="expense-details-grid"><div class="expense-details-wide"><dt>Void Reason</dt><dd id="expenseDetailVoidReason">?</dd></div></dl>
                </section>
            </div>
        </div>
    </div>
</div>
<div class="modal" id="recordExpenseModal" aria-hidden="true"><div class="modal-dialog modal-wide"><form method="post" id="recordExpenseForm"><input type="hidden" name="_csrf" value="<?=ex_h($csrf)?>"><input type="hidden" name="submission_token" value="<?=ex_h($submissionToken)?>"><input type="hidden" name="voucher_reference_nonce" value="<?=ex_h($voucherReferenceNonce)?>"><input type="hidden" name="action" value="create"><div class="modal-header"><div><h2>Record Expense or Voucher</h2><p>Record a standard expense, cash voucher, or check voucher.</p></div><button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button></div><div class="modal-body"><?php if(!$canAdd): ?><div class="notice notice-error" role="alert">Your current session role (<?=ex_h($user['role'])?>) does not have permission to save expenses. An Admin must grant the Expenses add permission in Settings.</div><?php endif ?><div class="form-grid expenses-form-grid">
<label id="expenseDateLabel"><span id="expenseDateText">Expense Date</span><input type="date" name="expense_date" id="expenseDate" required value="<?=date('Y-m-d')?>"></label>
<label id="voucherDateLabel" style="display:none;"><span id="voucherDateText">Voucher Date</span><input type="date" name="voucher_date" id="voucherDate"></label>
<label>Classification<select name="classification" id="expenseClassification" required><option value="">Choose classification</option><option value="OPEX">Operating Expense (OPEX)</option><option value="COS">Cost of Services (COS)</option></select></label>
<label>Category<select name="category" id="expenseCategory" required disabled><option value="">Choose classification first</option></select></label>
<div id="expenseCustomCategoryWrap" style="display:none;"><label><span class="expense-required-label">Specify Category <span style="color:#b91c1c;">*</span></span><input name="custom_category" id="expenseCustomCategory" maxlength="90" placeholder="e.g. Specialized equipment rental"></label></div>
<label>Payee / Vendor<input name="payee" maxlength="160" placeholder="Supplier, utility, employee, or vendor"></label>
<label>Amount (₱)<input name="amount" type="number" min="0.01" max="9999999999.99" step="0.01" required></label>
<label id="paymentMethodLabel">Payment Method<select name="payment_method" id="paymentMethod" required><option value="">Choose payment method</option><option value="Cash">Cash</option><option value="Credit Card">Card</option><option value="Online">Online</option><option value="Maya">Maya</option><option value="Cash Voucher">Cash Voucher</option><option value="Check Voucher">Check Voucher</option></select></label>
<label id="mayaPaymentAccountLabel" style="display:none;">Payment Account<input type="text" value="Cash in Bank – Maya" readonly></label>
<label id="mayaTransactionReferenceLabel" style="display:none;"><span class="expense-required-label">Transaction Reference Number<span style="color:#b91c1c;"> *</span></span><input name="payment_reference_number" id="mayaTransactionReference" maxlength="100" placeholder="Enter the reference from the Maya transaction receipt"><small id="mayaReferenceValidationMessage" class="voucher-reference-message" role="status" aria-live="polite" hidden></small></label>
<label id="referenceNumberLabel" style="display:none;">Reference Number<input name="reference_number" id="referenceNumber" maxlength="100" placeholder="Generated automatically" readonly><small id="voucherReferenceMessage" class="voucher-reference-message" role="status" aria-live="polite" hidden></small></label>
<label id="bankNameLabel" style="display:none;"><span class="expense-required-label">Bank Name<span style="color:#b91c1c;"> *</span></span><select name="bank_name" id="bankName"><option value="">Choose bank</option><option value="Security Bank">Security Bank</option><option value="Maya">Maya</option><option value="Others">Others</option></select></label>
<label id="otherBankNameLabel" style="display:none;"><span class="expense-required-label">Bank or Financial Institution Name<span style="color:#b91c1c;"> *</span></span><input name="other_bank_name" id="otherBankName" maxlength="80" placeholder="Enter bank or institution name"></label>
<label id="checkNumberLabel" style="display:none;"><span class="expense-required-label">Check Number<span style="color:#b91c1c;"> *</span></span><input name="check_number" id="checkNumber" maxlength="80" placeholder="Enter check number"><small id="checkDuplicateValidationMessage" class="voucher-reference-message" role="status" aria-live="polite" hidden></small></label>
<label class="expenses-wide">Description / Purpose<textarea name="description" rows="3" maxlength="2000" placeholder="State the specific purpose or item breakdown for this expense"></textarea></label>
</div></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-close-modal>Cancel</button><button type="submit" class="btn btn-primary" <?=(!$schemaReady||!$canAdd)?'disabled':''?>>Save Expense Record</button></div></form></div></div>
<?php if($canVoid): ?><div class="modal" id="voidExpenseModal" aria-hidden="true"><div class="modal-dialog"><form method="post" id="voidExpenseForm"><input type="hidden" name="_csrf" value="<?=ex_h($csrf)?>"><input type="hidden" name="action" value="void"><input type="hidden" name="expense_id" id="voidExpenseId"><div class="modal-header"><div><h2>Void Expense</h2><p id="voidExpenseLabel"></p></div><button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button></div><div class="modal-body"><label>Reason for voiding<textarea name="void_reason" required rows="3"></textarea></label><label class="expenses-pin-label">Admin PIN<div class="password-field-wrapper" style="margin-top: 4px;"><input type="password" name="admin_pin" required autocomplete="current-password" placeholder="Enter Admin PIN"><button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN"><svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg><svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg></button></div></label></div><div class="modal-footer"><button type="submit" class="btn btn-primary expenses-confirm-void">Confirm Void</button></div></form></div></div><?php endif ?>
<div class="modal" id="expenseReportsModal" aria-hidden="true">
    <div class="modal-dialog modal-wide">
        <div class="modal-header">
            <div><h2>Expenses &amp; COS Reports</h2><p>Generate a report for the selected date or period.</p></div>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <div class="modal-body">
            <div class="report-filters expense-report-filters">
                <div class="filter-field"><label for="expenseReportMode">Date filter</label>
                    <select id="expenseReportMode">
                        <option value="date" selected>Date</option>
                        <option value="range">Date Range</option><option value="week">Weekly</option><option value="month">Monthly</option>
                    </select>
                </div>
                <div class="filter-field" id="expenseReportDateField" hidden><label for="expenseReportDate">Date</label><input type="date" id="expenseReportDate"></div>
                <div class="report-date-range" id="expenseReportRangeFields" hidden>
                    <div class="filter-field"><label for="expenseReportFrom">Date from</label><input type="date" id="expenseReportFrom"></div>
                    <div class="filter-field"><label for="expenseReportTo">Date to</label><input type="date" id="expenseReportTo"></div>
                </div>
                <div class="filter-field" id="expenseReportWeekField" hidden><label for="expenseReportWeek">Week of</label><input type="date" id="expenseReportWeek"></div>
                <div class="filter-field" id="expenseReportMonthField" hidden><label for="expenseReportMonth">Month</label><input type="month" id="expenseReportMonth"></div>
                <button type="button" class="btn btn-primary" id="generateExpenseReport">Generate Report</button>
                <div class="expense-report-actions">
                    <div class="report-export-menu-wrap">
                        <button type="button" class="report-export-toggle" id="expenseReportExportToggle" aria-label="Download report" aria-haspopup="menu" aria-controls="expenseReportExportMenu" aria-expanded="false" disabled>
                            <svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><path d="M12 3v11m0 0 4-4m-4 4-4-4M5 17v3h14v-3" /></svg>
                        </button>
                        <div class="report-export-menu" id="expenseReportExportMenu" role="menu" aria-label="Report export options" hidden>
                            <button type="button" id="expensePrint" role="menuitem" disabled>Download PDF</button>
                            <button type="button" id="expenseExport" role="menuitem" disabled>Export CSV</button>
                        </div>
                    </div>
                </div>
            </div>
            <div class="report-generation-error" id="expenseReportError" role="alert" hidden></div>
            <div class="report-summary expense-report-summary">
                <div><div class="muted-text">Report Period</div><strong id="expenseReportPeriod">All Dates</strong></div>
                <div><div class="muted-text">Transactions</div><strong id="expenseReportTransactions"><?=number_format(count($reportExpenses))?></strong></div>
            </div>
            <div class="table-wrap expenses-report-preview">
                <table class="data-table" id="expenseReportTable">
                    <thead><tr><th>Date</th><th>Control Number(s)</th><th>Description</th><th class="numeric">Cash</th><th class="numeric">Card</th><th class="numeric">Online</th><th class="numeric">Total</th><th>Remarks</th></tr></thead>
                    <tbody id="expenseReportTableBody">
                    <?php if (!$reportExpenses): ?>
                        <tr><td colspan="8" class="empty-state">No records match this report.</td></tr>
                    <?php else: foreach ($reportExpenses as $expense): ?>
                        <?php
                        $reportSourceType = (string)$expense['source_type'];
                        $reportPaymentMethod = trim((string)($expense['payment_method'] ?? ''));
                        $reportMethodKey = strtolower($reportPaymentMethod);
                        $reportAmount = (float)$expense['amount'];
                        $reportCash = in_array($reportMethodKey, ['cash', 'cash voucher'], true) ? $reportAmount : 0.0;
                        $reportCard = in_array($reportMethodKey, ['card', 'credit card'], true) ? $reportAmount : 0.0;
                        $reportOnline = in_array($reportMethodKey, ['online', 'maya', 'gcash'], true) ? $reportAmount : 0.0;
                        $reportControl = $reportSourceType === 'inventory_purchase'
                            ? implode(' | ', array_filter([trim((string)($expense['po_number'] ?? '')), trim((string)($expense['receipt_reference'] ?? ''))]))
                            : (trim((string)($expense['reference_number'] ?? '')) ?: trim((string)($expense['payment_reference_number'] ?? '')));
                        $reportDescriptionParts = [
                            $reportSourceType === 'inventory_purchase' ? 'Inventory Purchase' : (string)$expense['category'],
                            trim((string)($expense['payee'] ?? '')),
                        ];
                        if ($reportSourceType !== 'inventory_purchase') {
                            $reportDescriptionParts[] = trim((string)($expense['description'] ?? ''));
                        }
                        $reportDescription = implode(' | ', array_filter($reportDescriptionParts));
                        $reportRemarks = trim((string)($expense['status'] ?? ''));
                        if (!in_array($reportMethodKey, ['cash', 'cash voucher', 'card', 'credit card', 'online', 'maya', 'gcash'], true) && $reportPaymentMethod !== '') {
                            $reportRemarks = trim($reportRemarks . '; Paid via ' . $reportPaymentMethod, '; ');
                        }
                        if (!empty($expense['void_reason'])) $reportRemarks = trim($reportRemarks . '; ' . $expense['void_reason'], '; ');
                        ?>
                        <tr data-expense-report-row data-date="<?=ex_h($expense['expense_date'])?>" data-cash="<?=number_format($reportCash, 2, '.', '')?>" data-card="<?=number_format($reportCard, 2, '.', '')?>" data-online="<?=number_format($reportOnline, 2, '.', '')?>" data-total="<?=number_format($reportAmount, 2, '.', '')?>">
                            <td><?=pi_date($expense['expense_date'])?></td>
                            <td><?= $reportControl !== '' ? ex_h($reportControl) : '&mdash;' ?></td>
                            <td><?= $reportDescription !== '' ? ex_h($reportDescription) : '&mdash;' ?></td>
                            <td class="numeric">&#8369;<?=number_format($reportCash, 2)?></td>
                            <td class="numeric">&#8369;<?=number_format($reportCard, 2)?></td>
                            <td class="numeric">&#8369;<?=number_format($reportOnline, 2)?></td>
                            <td class="numeric">&#8369;<?=number_format($reportAmount, 2)?></td>
                            <td><?= $reportRemarks !== '' ? ex_h($reportRemarks) : '&mdash;' ?></td>
                        </tr>
                    <?php endforeach; endif ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<script>window.expenseCategories=<?=json_encode($categories,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?>;</script><script src="js/plain_report_print.js?v=20261227_standard01"></script><script src="js/report_export_menu.js?v=<?= filemtime(__DIR__ . '/js/report_export_menu.js') ?>" defer></script><script src="js/expenses.js?v=<?= filemtime(__DIR__ . '/js/expenses.js') ?>" defer></script></body></html>
