<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/user_security_pins.php';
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
$categories = ['OPEX'=>[], 'COS'=>[]];
$categoryQuery = $pdo->query("SELECT m.account_role,m.transaction_category
    FROM accounting_category_mappings m JOIN chart_of_accounts a ON a.id=m.account_id
    WHERE m.module_name='Expenses' AND m.is_active=1 AND a.is_active=1
      AND a.account_type='Expense' AND a.report_group=m.account_role AND m.account_role IN ('COS','OPEX')
    ORDER BY m.transaction_category");
foreach ($categoryQuery as $mapping) {
    $categories[$mapping['account_role']][] = $mapping['transaction_category'];
}
foreach ($categories as $role=>$choices) {
    $categories[$role] = array_unique(array_merge($choices, ['Others']));
}
$onlineProviderOrder = ['GCash', 'Maya'];
$onlineProviders = [];
$paymentMethodColumn = $pdo->query("SHOW COLUMNS FROM expenses LIKE 'payment_method'")->fetch(PDO::FETCH_ASSOC) ?: [];
$storedPaymentMethods = [];
if (preg_match('/^enum\((.*)\)$/i', (string)($paymentMethodColumn['Type'] ?? ''), $enumMatch)) {
    preg_match_all("/'([^']*)'/", $enumMatch[1], $enumValues);
    $storedPaymentMethods = $enumValues[1] ?? [];
}
$nonProviderMethods = ['Cash', 'Card', 'Credit Card', 'Online', 'Check', 'Bank Transfer', 'Other'];
$onlineProviderQuery = $pdo->query("SELECT DISTINCT m.transaction_category
    FROM accounting_category_mappings m
    JOIN chart_of_accounts a ON a.id=m.account_id
    WHERE m.module_name='Expenses Payment' AND m.account_role='ASSET'
      AND m.is_active=1 AND a.is_active=1 AND a.account_type='Asset'
    ORDER BY m.transaction_category");
foreach ($onlineProviderQuery->fetchAll(PDO::FETCH_COLUMN) as $provider) {
    $provider = (string)$provider;
    if (in_array($provider, $nonProviderMethods, true)
        || str_starts_with($provider, 'Check Voucher -')
        || !in_array($provider, $storedPaymentMethods, true)) {
        continue;
    }
    $onlineProviders[] = $provider;
}
usort($onlineProviders, static function (string $left, string $right) use ($onlineProviderOrder): int {
    $priority = array_flip($onlineProviderOrder);
    return ($priority[$left] ?? PHP_INT_MAX) <=> ($priority[$right] ?? PHP_INT_MAX)
        ?: strcasecmp($left, $right);
});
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
            if ($bankName === '' || $bankName === 'Maya' || $checkNumber === '' || strlen($checkNumber) > 80) {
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
            $onlineProvider = trim((string)($_POST['online_provider'] ?? ''));
            $voucherType = match ($selectedPaymentMethod) {
                'Cash Voucher' => 'Cash Voucher',
                'Check Voucher' => 'Check Voucher',
                default => 'Standard',
            };
            $date = trim((string)($_POST['expense_date'] ?? ''));
            $class = (string)($_POST['classification'] ?? '');
            $category = trim((string)($_POST['category'] ?? ''));
            $payee = trim((string)($_POST['payee'] ?? ''));
            if ($payee === '') throw new RuntimeException('Enter a Payee/Vendor.');
            $amountRaw = trim((string)($_POST['amount'] ?? ''));
            $method = $selectedPaymentMethod;
            $reference = trim((string)($_POST['reference_number'] ?? ''));
            $paymentReferenceNumber = trim((string)($_POST['payment_reference_number'] ?? ''));
            $bankChoice = trim((string)($_POST['bank_name'] ?? ''));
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
                if (!in_array($bankChoice, ['Security Bank', 'Maya'], true)) {
                    throw new RuntimeException('Choose a bank for the check voucher.');
                }
                $bankName = $bankChoice;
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
                        throw new RuntimeException('This check number has already been used for the selected bank. Please enter a different check number.');
                    }
                }
            }
            if ($selectedPaymentMethod === 'Online') {
                if (!in_array($onlineProvider, $onlineProviders, true)) {
                    throw new RuntimeException('Choose an active Online payment provider.');
                }
                $method = $onlineProvider;
                $bankName = $onlineProvider === 'Maya' ? 'Maya' : '';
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
            if (!isset($categories[$class])) throw new RuntimeException('Choose a valid classification.');
            if ($category === 'Others') {
                if ($customCategory === '') throw new RuntimeException('Please specify the category description for Others.');
                $category = 'Others: ' . substr($customCategory, 0, 90);
            } elseif (!isset($categories[$class]) || !in_array($category, $categories[$class], true)) {
                throw new RuntimeException('The selected category does not match the classification.');
            }
            if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $amountRaw) || !is_finite((float)$amountRaw) || (float)$amountRaw <= 0) throw new RuntimeException('Enter a positive amount with up to two decimal places.');
            $allowedMethods = match ($voucherType) {
                'Cash Voucher' => ['Cash'],
                'Check Voucher' => ['Check', 'Maya'],
                default => $selectedPaymentMethod === 'Online' ? $onlineProviders : ['Cash', 'Credit Card', 'Online'],
            };
            if (!in_array($method, $allowedMethods, true)) {
                throw new RuntimeException('Choose a valid payment method.');
            }
            $pdo->beginTransaction();
            $hasExpenseProcessorUserId = (bool)$pdo->query("SHOW COLUMNS FROM expenses LIKE 'created_by_user_id'")->fetchColumn();
            $processorUserInsertColumn = $hasExpenseProcessorUserId ? ',created_by_user_id' : '';
            $processorUserInsertValue = $hasExpenseProcessorUserId ? ',?' : '';
            $insert = $pdo->prepare("
                INSERT INTO expenses(
                    submission_token,expense_date,voucher_date,classification,category,payee,amount,payment_method,
                    reference_number,payment_reference_number,voucher_type,bank_name,bank_account_number,check_number,
                    description,remarks,status,created_by{$processorUserInsertColumn}
                ) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'Recorded',?{$processorUserInsertValue})
            ");
            $insert->execute([
                $submissionToken,$date,$voucherDate,$class,$category,$payee ?: null,$amountRaw,$method,
                $reference ?: null,$paymentReferenceNumber ?: null,$voucherType,$bankName ?: null,$bankAccount ?: null,$checkNumber ?: null,
                $description,$remarks ?: null,substr($user['name'].' ['.$user['role'].']',0,100),
                ...($hasExpenseProcessorUserId ? [(int)$authUser['id']] : [])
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
            $enteredAdminPin = (string)($_POST['admin_pin'] ?? '');
            user_security_verify_admin_pin($pdo, $authUser, $enteredAdminPin, 'Expense Void Admin PIN Verification');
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
    if ($e instanceof PDOException && $e->getCode() === '23000'
        && ($_POST['payment_method'] ?? '') === 'Check Voucher'
        && str_contains($e->getMessage(), 'uq_expenses_bank_check')) {
        $error = 'This check number has already been used for the selected bank. Please enter a different check number.';
    }
    if (!($e instanceof RuntimeException)) error_log('Expenses module error: '.$e->getMessage());
}

$dateFilter = strtolower(trim((string)($_GET['date_filter'] ?? 'monthly')));
if (!in_array($dateFilter, ['all', 'today', 'weekly', 'monthly', 'yearly', 'specific', 'range'], true)) $dateFilter = 'monthly';
$specificExpenseDate = trim((string)($_GET['date'] ?? ''));
$hasSpecificExpenseDate = ex_valid_date($specificExpenseDate);
$expenseDateFromInput = trim((string)($_GET['date_from'] ?? ''));
$expenseDateToInput = trim((string)($_GET['date_to'] ?? ''));
$expenseDateFilterError = '';
$today = new DateTimeImmutable('today', app_time_zone($pdo));
[$from, $to] = match ($dateFilter) {
    'all' => ['', ''],
    'today' => [$today->format('Y-m-d'), $today->format('Y-m-d')],
    'weekly' => [
        $today->modify('-' . ((int)$today->format('N') - 1) . ' days')->format('Y-m-d'),
        $today->modify((7 - (int)$today->format('N')) . ' days')->format('Y-m-d'),
    ],
    'yearly' => [$today->format('Y-01-01'), $today->format('Y-12-31')],
    'specific', 'range' => ['', ''],
    default => [$today->format('Y-m-01'), $today->format('Y-m-t')],
};
if ($dateFilter === 'specific') {
    if ($hasSpecificExpenseDate) $from = $to = $specificExpenseDate;
    else $expenseDateFilterError = 'Choose a valid date.';
} elseif ($dateFilter === 'range') {
    $expenseDateFromValid = $expenseDateFromInput === '' || ex_valid_date($expenseDateFromInput);
    $expenseDateToValid = $expenseDateToInput === '' || ex_valid_date($expenseDateToInput);
    if (!$expenseDateFromValid || !$expenseDateToValid) {
        $expenseDateFilterError = 'Choose valid start and end dates.';
    } elseif ($expenseDateFromInput === '' && $expenseDateToInput === '') {
        $expenseDateFilterError = 'Choose at least one date range boundary.';
    } elseif ($expenseDateFromInput !== '' && $expenseDateToInput !== '' && $expenseDateFromInput > $expenseDateToInput) {
        $expenseDateFilterError = 'Date From must be on or before Date To.';
    } else {
        $from = $expenseDateFromInput;
        $to = $expenseDateToInput;
    }
}
$classFilter = (string)($_GET['classification'] ?? 'All');
$categoryFilter = trim((string)($_GET['category'] ?? 'All'));
$statusFilter = (string)($_GET['status'] ?? 'All');
$search = trim((string)($_GET['search'] ?? ''));
$expenseWhere = ['1=1'];
$expenseParams = [];
if ($expenseDateFilterError !== '') $expenseWhere[] = '1=0';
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
} elseif ($categoryFilter !== '' && $categoryFilter !== 'All') {
    $expenseWhere[] = 'category = ?';
    $expenseParams[] = $categoryFilter;
}
if ($statusFilter === 'Valid') $expenseWhere[] = "status='Recorded' AND line_id IS NOT NULL";
elseif ($statusFilter === 'Voided') $expenseWhere[] = "status='Voided'";
if ($search !== '') {
    $expenseWhere[] = '(payee LIKE ? OR reference_number LIKE ? OR payment_reference_number LIKE ? OR description LIKE ? OR category LIKE ? OR payment_method LIKE ?)';
    $like = '%' . $search . '%';
    array_push($expenseParams, $like, $like, $like, $like, $like, $like);
}
$expenseFilterSql = implode(' AND ', $expenseWhere);

$inventoryPurchaseWhere = ['1=1'];
$inventoryPurchaseParams = [];
if ($expenseDateFilterError !== '') $inventoryPurchaseWhere[] = '1=0';
if ($from !== '') { $inventoryPurchaseWhere[] = 'receipt_rows.expense_date >= ?'; $inventoryPurchaseParams[] = $from; }
if ($to !== '') { $inventoryPurchaseWhere[] = 'receipt_rows.expense_date <= ?'; $inventoryPurchaseParams[] = $to; }
if (isset($categories[$classFilter])) $inventoryPurchaseWhere[] = '1=0';
if ($categoryFilter !== '' && $categoryFilter !== 'All' && $categoryFilter !== 'Inventory Purchases') {
    $inventoryPurchaseWhere[] = 'receipt_rows.category_breakdown LIKE ?';
    $inventoryPurchaseParams[] = '%' . $categoryFilter . '%';
}
if ($statusFilter === 'Voided') $inventoryPurchaseWhere[] = '1=0';
if ($search !== '') {
    $inventoryPurchaseWhere[] = '(receipt_rows.payee LIKE ? OR receipt_rows.po_number LIKE ? OR receipt_rows.receipt_reference LIKE ? OR receipt_rows.payment_method LIKE ? OR receipt_rows.category_breakdown LIKE ?)';
    $like = '%' . $search . '%';
    array_push($inventoryPurchaseParams, $like, $like, $like, $like, $like);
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
        $requiredInventoryTables = ['stock_receipts', 'stock_receipt_items', 'purchase_orders'];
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

        $registerHasProcessorUserId = (bool)$pdo->query("SHOW COLUMNS FROM expenses LIKE 'created_by_user_id'")->fetchColumn();
        $processorUserJoinSql = $registerHasProcessorUserId
            ? 'LEFT JOIN app_users processed_by_user ON processed_by_user.id=e.created_by_user_id'
            : '';
        $processorUserNameSql = $registerHasProcessorUserId
            ? "NULLIF(TRIM(CONVERT(processed_by_user.full_name USING utf8mb4) COLLATE utf8mb4_unicode_ci), '')"
            : 'NULL';
        $journalProcessorSql = "COALESCE({$processorUserNameSql}, NULLIF(TRIM(SUBSTRING_INDEX(COALESCE(e.created_by, ''), ' [', 1)), ''), NULLIF(TRIM(je.created_by), ''), '-')";
        $expenseProcessorSql = "COALESCE({$processorUserNameSql}, NULLIF(TRIM(SUBSTRING_INDEX(COALESCE(e.created_by, ''), ' [', 1)), ''), '-')";

        // One signed row per posted expense line. Keep reversals on their posting dates.
        $postedExpenseEntry = gl_report_entry_sql();
        $expenseRegisterSql = "
            SELECT * FROM (
                SELECT COALESCE(e.id,je.id) record_id,
                    IF(e.id IS NULL OR je.reversal_of_id IS NOT NULL,'journal','expense') source_type,
                    je.entry_date expense_date,COALESCE(e.created_at,je.created_at) created_at,e.voucher_date,a.report_group classification,
                    a.account_name category,
                    (SELECT GROUP_CONCAT(DISTINCT category_account.account_name ORDER BY category_account.account_name SEPARATOR ', ')
                     FROM journal_entry_lines category_line
                     JOIN chart_of_accounts category_account ON category_account.id=category_line.account_id
                     WHERE category_line.journal_entry_id=je.id AND category_account.account_type='Expense'
                       AND category_account.report_group IN ('COS','OPEX')) AS category_display,
                    COALESCE(e.payee,je.source_module) payee,
                    {$journalProcessorSql} AS processed_by,
                    CONCAT_WS(' · ',je.entry_number,NULLIF(e.bank_name,''),NULLIF(e.check_number,''),
                        COALESCE(NULLIF(e.description,''),NULLIF(l.line_description,''),IF(e.id IS NULL,je.description,e.voucher_type))) description,
                    COALESCE(NULLIF(e.payment_method,''),payment.accounts,je.source_module) payment_method,
                    COALESCE(NULLIF(e.reference_number,''),NULLIF(e.payment_reference_number,''),je.entry_number) reference_number,
                    e.payment_reference_number,l.debit_amount-l.credit_amount amount,
                    CASE WHEN je.reversal_of_id IS NOT NULL THEN 'Reversal'
                         WHEN e.status='Voided' THEN 'Voided'
                         WHEN rev.id IS NOT NULL THEN 'Reversed'
                         ELSE 'Recorded' END status,
                    CASE WHEN je.reversal_of_id IS NOT NULL OR rev.id IS NOT NULL THEN 'Reversal'
                         WHEN je.status='Posted' THEN 'Posted'
                         ELSE NULL END AS display_status,
                    e.void_reason,NULL po_number,NULL receipt_reference,l.id line_id,je.id journal_id
                FROM journal_entries je
                JOIN journal_entry_lines l ON l.journal_entry_id=je.id
                JOIN chart_of_accounts a ON a.id=l.account_id
                LEFT JOIN journal_entries orig ON orig.id=je.reversal_of_id
                LEFT JOIN journal_entries rev ON rev.reversal_of_id=je.id AND rev.status='Posted'
                LEFT JOIN expenses e ON COALESCE(orig.source_table,je.source_table)='expenses'
                    AND e.id=COALESCE(orig.source_id,je.source_id)
                {$processorUserJoinSql}
                LEFT JOIN (
                    SELECT x.journal_entry_id,GROUP_CONCAT(DISTINCT c.account_name ORDER BY c.account_name SEPARATOR ', ') accounts
                    FROM journal_entry_lines x JOIN chart_of_accounts c ON x.account_id=c.id
                    WHERE c.account_type IN ('Asset','Liability') GROUP BY x.journal_entry_id
                ) payment ON payment.journal_entry_id=je.id
                WHERE {$postedExpenseEntry} AND je.source_table<>'stock_receipts'
                  AND a.account_type='Expense' AND a.report_group IN ('COS','OPEX')
                  AND l.debit_amount<>l.credit_amount
                UNION ALL
                SELECT e.id,'expense',e.expense_date,e.created_at,e.voucher_date,e.classification,e.category,e.category,e.payee,
                    {$expenseProcessorSql} AS processed_by,
                    e.description,e.payment_method,e.reference_number,e.payment_reference_number,e.amount,
                    IF(e.status='Recorded','Pending',e.status),NULL,e.void_reason,NULL,NULL,NULL,NULL
                FROM expenses e {$processorUserJoinSql} WHERE NOT EXISTS (
                    SELECT 1 FROM journal_entries j WHERE j.source_table='expenses'
                    AND j.source_id=e.id AND j.status='Posted'
                ) AND e.source_receipt_id IS NULL
            ) expense_lines WHERE {$expenseFilterSql}
        ";
        $registerSql = $expenseRegisterSql;
        $registerParams = $expenseParams;

        if ($inventoryPurchasesReady) {
            $receiptBaseSql = "
                SELECT
                    sr.id AS record_id,
                    DATE(sr.receipt_date) AS expense_date,
                    sr.created_at,
                    po.po_number,
                    sr.receipt_reference,
                    COALESCE(
                        NULLIF(TRIM(sr.supplier_name), ''),
                        NULLIF(receipt_totals.supplier_names, ''),
                        NULLIF(TRIM(po.supplier_name), ''),
                        NULL
                    ) AS payee,
                    NULLIF(TRIM(SUBSTRING_INDEX(COALESCE(sr.received_by, ''), ' [', 1)), '') AS processed_by,
                    COALESCE(sr.total_receipt_cost, receipt_totals.receipt_cost, 0) AS amount,
                    (
                        CASE
                            WHEN sr.payment_status = 'Paid' AND COALESCE(sr.amount_paid, 0) <= 0.009
                                THEN COALESCE(sr.total_receipt_cost, receipt_totals.receipt_cost, 0)
                            ELSE COALESCE(sr.amount_paid, 0)
                        END
                    ) AS paid_total,
                    NULLIF(sr.payment_method, '') AS payment_method,
                    sr.payment_reference AS payment_reference_number
                    ,COALESCE(NULLIF(receipt_expense_totals.category_breakdown,''),NULLIF(mapped_categories.category_breakdown,''),'Expense category pending') AS category_breakdown
                FROM stock_receipts sr
                JOIN purchase_orders po ON po.id = sr.purchase_order_id
                LEFT JOIN (
                    SELECT
                        sri.receipt_id,
                        SUM(CASE
                            WHEN sri.approval_status IS NULL OR sri.approval_status <> 'Rejected'
                                THEN COALESCE(sri.total_cost, sri.quantity_accepted * sri.unit_cost, 0)
                            ELSE 0
                        END) AS receipt_cost,
                        GROUP_CONCAT(
                            DISTINCT NULLIF(TRIM(sri.supplier_name), '')
                            ORDER BY NULLIF(TRIM(sri.supplier_name), '') SEPARATOR ' · '
                        ) AS supplier_names
                    FROM stock_receipt_items sri
                    GROUP BY sri.receipt_id
                ) receipt_totals ON receipt_totals.receipt_id = sr.id
                LEFT JOIN (
                    SELECT category_amounts.receipt_id,
                        GROUP_CONCAT(CONCAT(category_amounts.expense_category, ' (', FORMAT(category_amounts.amount, 2), ')') ORDER BY category_amounts.expense_category SEPARATOR ' · ') AS category_breakdown
                    FROM (
                        SELECT sri.receipt_id,ic.expense_category,
                            SUM(CASE WHEN sri.approval_status IS NULL OR sri.approval_status<>'Rejected'
                                THEN COALESCE(sri.total_cost,sri.quantity_accepted*sri.unit_cost,0) ELSE 0 END) AS amount
                        FROM stock_receipt_items sri
                        JOIN inventory_items ii ON ii.id=sri.inventory_item_id
                        JOIN inventory_categories ic ON ic.category_name=ii.category AND ic.is_active=1
                        WHERE ic.expense_category IS NOT NULL AND TRIM(ic.expense_category)<>''
                        GROUP BY sri.receipt_id,ic.expense_category
                    ) category_amounts
                    GROUP BY category_amounts.receipt_id
                ) mapped_categories ON mapped_categories.receipt_id=sr.id
                LEFT JOIN (
                    SELECT source_receipt_id,
                        GROUP_CONCAT(CONCAT(category, ' (', FORMAT(amount, 2), ')') ORDER BY category SEPARATOR ' · ') AS category_breakdown
                    FROM expenses WHERE source_receipt_id IS NOT NULL AND status='Recorded'
                    GROUP BY source_receipt_id
                ) receipt_expense_totals ON receipt_expense_totals.source_receipt_id=sr.id
                WHERE sr.is_direct_purchase = 0
                    AND sr.approval_status IN ('Received', 'Excess Approved', 'Excess Rejected')
                    AND EXISTS (
                        SELECT 1
                        FROM journal_entries posted_receipt
                        WHERE posted_receipt.id = sr.journal_entry_id
                            AND posted_receipt.source_table = 'stock_receipts'
                            AND posted_receipt.source_id = sr.id
                            AND posted_receipt.status = 'Posted'
                    )
            ";
            $receiptRegisterSql = "
                SELECT
                    receipt_rows.record_id,
                    'inventory_purchase' AS source_type,
                    receipt_rows.expense_date,
                    receipt_rows.created_at,
                    NULL AS voucher_date,
                    'Inventory Purchases' AS classification,
                    receipt_rows.category_breakdown AS category,
                    receipt_rows.category_breakdown AS category_display,
                    receipt_rows.payee,
                    receipt_rows.processed_by,
                    CONCAT('PO ', receipt_rows.po_number, ' · Receiving ', receipt_rows.receipt_reference, ' · ', receipt_rows.category_breakdown) AS description,
                    receipt_rows.payment_method,
                    CONCAT(receipt_rows.po_number, ' · ', receipt_rows.receipt_reference) AS reference_number,
                    receipt_rows.payment_reference_number,
                    receipt_rows.amount,
                    CASE
                        WHEN receipt_rows.amount > 0.009 AND receipt_rows.paid_total >= receipt_rows.amount - 0.009 THEN 'Paid'
                        WHEN receipt_rows.paid_total > 0.009 THEN 'Partially Paid'
                        ELSE 'Unpaid'
                    END AS status,
                    'Posted' AS display_status,
                    NULL AS void_reason,
                    receipt_rows.po_number,
                    receipt_rows.receipt_reference, NULL AS line_id, NULL AS journal_id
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
            ORDER BY expense_date DESC, created_at DESC, record_id DESC, source_type ASC, line_id ASC
            LIMIT {$expensePagination['per_page']} OFFSET {$expensePagination['offset']}
        ");
        $q->execute($registerParams);
        $expenses=$q->fetchAll();

        // Monitoring receipts and unposted source records never enter expense totals.
        $q = $pdo->prepare("SELECT * FROM ({$expenseRegisterSql}) posted
            WHERE line_id IS NOT NULL ORDER BY expense_date DESC,line_id DESC");
        $q->execute($expenseParams);
        $reportExpenses=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($reportExpenses as $row) {
            $summary['total'] += $row['amount'];
            $summary[strtolower($row['classification'])] += $row['amount'];
        }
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

?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?=app_page_title($pdo, 'Expenses & Cost of Services')?></title><link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>"><link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap" rel="stylesheet"><link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>"><link rel="stylesheet" href="css/collections.css?v=<?= filemtime(__DIR__ . '/css/collections.css') ?>"><link rel="stylesheet" href="css/expenses.css?v=<?= filemtime(__DIR__ . '/css/expenses.css') ?>"></head><body>
<div class="page-layout"><?php require __DIR__.'/../app/sidebar.php'; ?><main class="main-content expenses-page"><?php require __DIR__.'/../app/header.php'; ?>
<div class="print-header" style="display: none;">
    <div class="print-brand">
        <h2><?= htmlspecialchars(mb_strtoupper(app_general_setting($pdo, 'business_name'), 'UTF-8'), ENT_QUOTES, 'UTF-8') ?></h2>
        <?php if (($businessContactLine = app_business_contact_line($pdo)) !== ''): ?><p><?= $businessContactLine ?></p><?php endif; ?>
        <h1>Expenses &amp; Cost of Services Report</h1>
        <p>OPEX and COS disbursements; Inventory Purchases shown for monitoring only.</p>
    </div>
    <div class="print-meta">
        <div>System: <strong><?= htmlspecialchars(app_general_setting($pdo, 'system_name'), ENT_QUOTES, 'UTF-8') ?></strong></div>
    </div>
</div>
<header class="page-header"><div><h1 class="page-title">Expenses &amp; Cost of Services</h1><p class="page-description">Manage resort operating expenses, vendor disbursements, and direct service costs.</p></div><div class="header-actions"><?php if($canAdd): ?><button class="btn btn-primary" type="button" data-open-modal="recordExpenseModal">+ Record Expense</button><?php endif ?><button class="btn btn-secondary" type="button" data-open-modal="expenseReportsModal">Reports</button></div></header>
<?php if ($success): ?><div class="notice notice-success" role="status"><?=ex_h($success)?></div><?php endif ?><?php if ($error): ?><div class="notice notice-error" role="alert"><span class="validation-note"><?=ex_h($error)?></span></div><?php endif ?><?php if ($ledgerNotice): ?><div class="notice notice-info" role="status"><?=ex_h($ledgerNotice)?> Review the entry in General Ledger.</div><?php endif ?>
<?php if ($error === 'This check number has already been used for the selected bank. Please enter a different check number.'): ?><div class="modal show" id="duplicateCheckWarning" role="alertdialog" aria-modal="true" aria-labelledby="duplicateCheckWarningTitle" aria-hidden="false"><div class="modal-dialog"><div class="modal-header"><h2 id="duplicateCheckWarningTitle">Duplicate Check Number</h2><button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button></div><div class="modal-body"><p>This check number has already been used for the selected bank. Please enter a different check number.</p></div><div class="modal-footer"><button type="button" class="btn btn-primary" data-close-modal>OK</button></div></div></div><?php endif ?>
<?php if (!$schemaReady): ?><div class="notice notice-error"><strong>Expenses database setup required.</strong> Verify <code>katunggan_accounting_production</code> is initialized and reload this page.</div><?php endif ?>
<?php if ($schemaReady && $inventoryPurchasesUnavailable): ?><div class="notice notice-error" role="alert">Inventory Purchases monitoring is unavailable because one or more Purchase &amp; Payables tables are missing.</div><?php endif ?>
<!-- Summary cards removed: the report period controls are the primary report summary. -->
<!-- <section class="summary-grid">
    <article class="summary-card"><span class="summary-label">Total Disbursements</span><strong class="summary-value"><?=pi_money($summary['total'])?></strong></article>
    <article class="summary-card"><span class="summary-label">Operating Expenses (OPEX)</span><strong class="summary-value"><?=pi_money($summary['opex'])?></strong></article>
    <article class="summary-card"><span class="summary-label">Direct Cost of Services (COS)</span><strong class="summary-value"><?=pi_money($summary['cos'])?></strong></article>
</section> -->
<section class="panel expenses-table-panel">
    <div class="panel-header"><div><h2 class="panel-title">Expense Records</h2><p class="panel-subtitle">Amounts follow the selected filters and date range.</p></div></div>
    <form method="get" action="expenses.php" class="expense-date-filter report-filters" id="expenseListFilterForm" aria-label="Filter expense records">
        <div class="filter-field"><label for="expenseListDateFilter">Date</label>
            <select id="expenseListDateFilter" name="date_filter">
                <option value="all" <?=$dateFilter === 'all' ? 'selected' : ''?>>All Dates</option>
                <option value="today" <?=$dateFilter === 'today' ? 'selected' : ''?>>Today</option>
                <option value="weekly" <?=$dateFilter === 'weekly' ? 'selected' : ''?>>Weekly</option>
                <option value="monthly" <?=$dateFilter === 'monthly' ? 'selected' : ''?>>Monthly</option>
                <option value="yearly" <?=$dateFilter === 'yearly' ? 'selected' : ''?>>Yearly</option>
                <option value="specific" <?=$hasSpecificExpenseDate || $dateFilter === 'specific' ? 'selected' : ''?>>Specific Date</option>
                <option value="range" <?=$dateFilter === 'range' ? 'selected' : ''?>>Date Range</option>
            </select>
        </div>
        <div class="filter-field" <?=$dateFilter !== 'specific' ? 'hidden' : ''?>><label for="date">Choose a date</label>
            <input type="date" id="date" name="date" value="<?=$hasSpecificExpenseDate ? ex_h($specificExpenseDate) : ''?>">
        </div>
        <div class="filter-field" <?=$dateFilter !== 'range' ? 'hidden' : ''?>><label for="expenseDateFrom">Date From</label>
            <input type="date" id="expenseDateFrom" name="date_from" value="<?=ex_h($expenseDateFromInput)?>">
        </div>
        <div class="filter-field" <?=$dateFilter !== 'range' ? 'hidden' : ''?>><label for="expenseDateTo">Date To</label>
            <input type="date" id="expenseDateTo" name="date_to" value="<?=ex_h($expenseDateToInput)?>">
        </div>
        <div class="filter-field expense-register-search"><label for="expenseListSearch">Search expenses</label>
            <input type="search" id="expenseListSearch" name="search" value="<?=ex_h($search)?>" placeholder="Reference, payee, category, or description">
        </div>
        <p class="notice notice-error expense-date-filter-error" role="alert" <?=$expenseDateFilterError === '' ? 'hidden' : ''?>><?=ex_h($expenseDateFilterError)?></p>
        <?php foreach (['classification' => $classFilter, 'category' => $categoryFilter, 'status' => $statusFilter] as $filterName => $filterValue): ?>
            <?php if ($filterValue !== '' && $filterValue !== 'All'): ?><input type="hidden" name="<?=ex_h($filterName)?>" value="<?=ex_h($filterValue)?>"><?php endif; ?>
        <?php endforeach; ?>
        <a class="btn btn-clear-filters" href="expenses.php?date_filter=all">Clear Filters</a>
    </form>
    <div class="table-wrap">
        <table class="data-table expenses-register-table">
            <thead><tr><th>Date</th><th>Reference / Expense #</th><th>Payee / Vendor</th><th>Category</th><th>Description / Particulars</th><th>Payment Method / Provider</th><th class="numeric">Amount</th><th>Status</th><th class="action-column">Actions</th></tr></thead>
            <tbody>
            <?php if (!$expenses): ?>
                <tr><td colspan="9" class="empty-state">No records match these filters.</td></tr>
            <?php else: foreach ($expenses as $expense): ?>
                <?php
                $isInventoryPurchase = $expense['source_type'] === 'inventory_purchase';
                $categoryDisplay = trim((string)($expense['category_display'] ?? $expense['category'] ?? ''));
                $displayStatus = trim((string)($expense['display_status'] ?? ''));
                $statusClass = $displayStatus === 'Reversal' ? 'status-reversal' : 'status-posted';
                $displayReferences = array_filter(
                    [$expense['reference_number'] ?? null, !empty($expense['payment_reference_number']) ? $expense['payment_method'] . ' ' . $expense['payment_reference_number'] : null],
                    static fn($value) => $value !== null && $value !== ''
                );
                $detailPayload = [
                    'source_type' => $expense['source_type'],
                    'expense_date' => pi_date($expense['expense_date']),
                    'voucher_date' => !empty($expense['voucher_date']) ? pi_date($expense['voucher_date']) : '—',
                    'classification' => $expense['classification'],
                    'category' => $categoryDisplay,
                    'payee' => $expense['payee'] ?: '—',
                    'description' => $expense['description'] ?: '—',
                    'payment_method' => $expense['payment_method'] ?: '—',
                    'reference' => implode(' · ', $displayReferences) ?: '—',
                    'amount' => pi_money($expense['amount']),
                    'status' => $displayStatus,
                    'void_reason' => $expense['void_reason'] ?: '—',
                    'po_number' => $expense['po_number'] ?: '—',
                    'receipt_reference' => $expense['receipt_reference'] ?: '—',
                ];
                $displayDescription = $isInventoryPurchase
                    ? 'Inventory · ' . ($expense['po_number'] ?: 'Purchase') . ' · ' . (string)$expense['category']
                    : implode(' · ', array_filter([$expense['category'], $expense['reference_number'], $expense['description']]));
                ?>
                <tr class="expense-record-row" data-source-type="<?=ex_h($expense['source_type'])?>" data-view-expense="<?=ex_h(json_encode($detailPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT))?>" tabindex="0" aria-label="Open expense details for <?=ex_h($expense['payee'] ?: ($expense['po_number'] ?: 'expense'))?>">
                    <td data-label="Date"><?=pi_date($expense['expense_date'])?></td>
                    <td data-label="Reference / Expense #" class="expense-register-reference" title="<?=ex_h($expense['reference_number'] ?? '')?>"><span><?=app_display_value($expense['reference_number'] ?? null)?></span></td>
                    <td data-label="Payee / Vendor" class="expense-register-payee"><?php if ($isInventoryPurchase && str_contains((string)$expense['payee'], ' · ')): ?><small><?=ex_h($expense['payee'])?></small><?php else: ?><?=app_display_value($expense['payee'] ?? null)?><?php endif ?></td>
                    <td data-label="Category" class="expense-register-category" title="<?=ex_h($categoryDisplay)?>"><span class="expense-register-category-text"><?=app_display_value($categoryDisplay ?: null)?></span></td>
                    <td data-label="Description / Particulars" class="expense-register-description" title="<?=ex_h($displayDescription)?>"><?=app_display_value($expense['description'] ?? null)?></td>
                    <td data-label="Payment Method / Provider"><?=app_display_value($expense['payment_method'] ?? null)?></td>
                    <td data-label="Amount" class="numeric"><?=pi_money($expense['amount'])?></td>
                    <td data-label="Status"><?=$displayStatus !== '' ? '<span class="status-pill ' . ex_h($statusClass) . '">' . ex_h($displayStatus) . '</span>' : app_display_value(null)?></td>
                    <td data-label="Actions" class="action-column">
                        <?php if ($expense['source_type'] === 'expense' && $canVoid && in_array($expense['status'], ['Recorded', 'Pending'], true)): ?>
                            <button type="button" class="expense-row-action expense-row-action-void" data-void-expense="<?=$expense['record_id']?>" data-expense-label="<?=ex_h(pi_date($expense['expense_date']) . ' - ' . $expense['category'] . ' - ' . pi_money($expense['amount']))?>" title="Void Expense" aria-label="Void expense for <?=ex_h($expense['payee'] ?: 'vendor')?>">
                                Void
                            </button>
                        <?php else: ?>
                            <?=app_display_value(null)?>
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
            <div class="expense-details-title-group">
                <h2>Expense Details</h2>
                <span id="expenseDetailStatus" class="status-pill expense-details-status" hidden></span>
            </div>
            <div class="expense-details-header-actions">
                <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
            </div>
        </div>
        <div class="modal-body">
            <div class="expense-details-content">
                <section class="expense-details-highlight" aria-label="Expense amount and record summary">
                    <div class="expense-details-amount">
                        <span class="expense-details-highlight-icon expense-details-icon-blue" aria-hidden="true">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"/><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"/></svg>
                        </span>
                        <div class="expense-details-highlight-text">
                            <span>Total Expense</span>
                            <strong id="expenseDetailAmount">?</strong>
                        </div>
                    </div>
                    <div class="expense-details-highlight-meta">
                        <div class="expense-details-meta-item">
                            <span class="expense-details-highlight-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h5"/></svg>
                            </span>
                            <div class="expense-details-highlight-text">
                                <span>Record Type</span>
                                <strong id="expenseDetailSourceType">?</strong>
                            </div>
                        </div>
                        <div class="expense-details-meta-item">
                            <span class="expense-details-highlight-icon" aria-hidden="true">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                            </span>
                            <div class="expense-details-highlight-text">
                                <span>Expense Date</span>
                                <strong id="expenseDetailHighlightDate">?</strong>
                            </div>
                        </div>
                    </div>
                </section>
                <section class="expense-details-section">
                    <h3>
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M8 13h8M8 17h5"/></svg>
                        Basic Information
                    </h3>
                    <dl class="expense-details-grid expense-details-info-card">
                        <div class="expense-details-info-cell">
                            <svg class="expense-details-micro-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9l1-5h16l1 5M5 9v10a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V9M9 20v-6h6v6"/></svg>
                            <div><dt>Payee / Vendor</dt><dd id="expenseDetailPayee">?</dd></div>
                        </div>
                        <div class="expense-details-info-cell">
                            <svg class="expense-details-micro-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg>
                            <div><dt>Payment Method</dt><dd id="expenseDetailPayment">?</dd></div>
                        </div>
                        <div class="expense-details-info-cell">
                            <svg class="expense-details-micro-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg>
                            <div><dt>Classification</dt><dd id="expenseDetailClassification">?</dd></div>
                        </div>
                        <div class="expense-details-info-cell">
                            <svg class="expense-details-micro-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><circle cx="7" cy="7" r="1.2"/></svg>
                            <div><dt>Category</dt><dd id="expenseDetailCategory">?</dd></div>
                        </div>
                        <div class="expense-details-info-cell">
                            <svg class="expense-details-micro-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                            <div><dt>Date</dt><dd id="expenseDetailDate">?</dd></div>
                        </div>
                        <div class="expense-details-info-cell">
                            <svg class="expense-details-micro-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2z"/><path d="M13 5v14"/></svg>
                            <div><dt>Voucher Date</dt><dd id="expenseDetailVoucherDate">?</dd></div>
                        </div>
                    </dl>
                </section>
                <section class="expense-details-section">
                    <h3>
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
                        Transaction References
                    </h3>
                    <dl class="expense-details-grid expense-details-reference-grid">
                        <div class="expense-details-ref-card">
                            <dt><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><circle cx="7" cy="7" r="1.2"/></svg>Purchase Order</dt>
                            <dd><span id="expenseDetailPurchaseOrder" class="expense-details-ref-badge expense-details-ref-badge-blue">?</span></dd>
                        </div>
                        <div class="expense-details-ref-card">
                            <dt><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1z"/><path d="M8 7h8M8 11h8M8 15h5"/></svg>Receipt Reference</dt>
                            <dd><span id="expenseDetailReceiptReference" class="expense-details-ref-badge expense-details-ref-badge-blue">?</span></dd>
                        </div>
                        <div class="expense-details-ref-card">
                            <dt><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>Reference</dt>
                            <dd><span id="expenseDetailReference" class="expense-details-ref-badge expense-details-ref-badge-slate">?</span></dd>
                        </div>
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
<div class="modal" id="recordExpenseModal" aria-hidden="true"><div class="modal-dialog modal-wide"><form method="post" id="recordExpenseForm"><input type="hidden" name="_csrf" value="<?=ex_h($csrf)?>"><input type="hidden" name="submission_token" value="<?=ex_h($submissionToken)?>"><input type="hidden" name="voucher_reference_nonce" value="<?=ex_h($voucherReferenceNonce)?>"><input type="hidden" name="action" value="create"><div class="modal-header"><div><h2>Record Expense</h2><p>Record a standard expense, cash voucher, or check voucher.</p></div><button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button></div><div class="modal-body"><?php if(!$canAdd): ?><div class="notice notice-error" role="alert">Your current session role (<?=ex_h($user['role'])?>) does not have permission to save expenses. An Admin must grant the Expenses add permission in Settings.</div><?php endif ?><div class="form-grid expenses-form-grid">
<label id="expenseDateLabel"><span id="expenseDateText">Expense Date</span><input type="date" name="expense_date" id="expenseDate" required value="<?=date('Y-m-d')?>"></label>
<label>Classification<select name="classification" id="expenseClassification" required><option value="">Choose classification</option><option value="OPEX">Operating Expense (OPEX)</option><option value="COS">Cost of Services (COS)</option></select></label>
<label>Category<select name="category" id="expenseCategory" required disabled><option value="">Choose classification first</option></select></label>
<div id="expenseCustomCategoryWrap" style="display:none;"><label>Specify Category<input name="custom_category" id="expenseCustomCategory" maxlength="90" placeholder="e.g. Specialized equipment rental"></label></div>
<label>Payee / Vendor<input name="payee" maxlength="160" required placeholder="Supplier, utility, employee, or vendor"></label>
<label>Amount (<?=htmlspecialchars(app_currency_symbol($pdo), ENT_QUOTES, 'UTF-8')?>)<input name="amount" type="number" min="0.01" max="9999999999.99" step="0.01" required></label>
<label id="paymentMethodLabel">Payment Method<select name="payment_method" id="paymentMethod" required><option value="">Choose payment method</option><option value="Cash">Cash</option><option value="Credit Card">Card</option><option value="Online">Online</option><option value="Cash Voucher">Cash Voucher</option><option value="Check Voucher">Check Voucher</option></select></label>
<div id="expensePaymentDetails" class="expenses-payment-details expenses-wide" style="display:none;">
<label id="onlineProviderLabel" style="display:none;">Online Payment Provider<select name="online_provider" id="onlineProvider"><option value="">Choose provider</option><?php foreach ($onlineProviders as $provider): ?><option value="<?=ex_h($provider)?>"><?=ex_h($provider)?></option><?php endforeach; ?></select></label>
<label id="voucherDateLabel" style="display:none;"><span id="voucherDateText">Voucher Date</span><input type="date" name="voucher_date" id="voucherDate"></label>
<label id="bankNameLabel" style="display:none;">Bank Name<select name="bank_name" id="bankName"><option value="">Choose bank</option><option value="Security Bank">Security Bank</option><option value="Maya">Maya</option></select></label>
<label id="checkNumberLabel" style="display:none;">Check Number<input name="check_number" id="checkNumber" maxlength="80" placeholder="Enter check number"><small id="checkDuplicateValidationMessage" class="validation-note voucher-reference-message" role="status" aria-live="polite" hidden></small></label>
<label id="mayaTransactionReferenceLabel" style="display:none;">Transaction Reference Number<input name="payment_reference_number" id="mayaTransactionReference" maxlength="100" placeholder="Enter the reference from the Maya transaction receipt"><small id="mayaReferenceValidationMessage" class="validation-note voucher-reference-message" role="status" aria-live="polite" hidden></small></label>
<label id="referenceNumberLabel" style="display:none;">Reference Number<output id="referenceNumberDisplay" class="expense-generated-reference">Generating automatically...</output><input type="hidden" name="reference_number" id="referenceNumber"><small id="voucherReferenceMessage" class="validation-note voucher-reference-message" role="status" aria-live="polite" hidden></small></label>
</div>
<label class="expenses-wide">Description / Purpose<textarea name="description" rows="3" maxlength="2000" placeholder="State the specific purpose or item breakdown for this expense"></textarea></label>
</div></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-close-modal>Cancel</button><button type="submit" class="btn btn-primary" <?=(!$schemaReady||!$canAdd)?'disabled':''?>>Save Expense Record</button></div></form></div></div>
<div class="modal expense-confirmation-modal" id="confirmExpenseModal" role="alertdialog" aria-modal="true" aria-labelledby="expenseConfirmationTitle" aria-describedby="expenseConfirmationMessage" aria-hidden="true" data-currency-symbol="<?=ex_h(app_currency_symbol($pdo))?>">
    <div class="modal-dialog">
        <div class="modal-header"><div><h2 id="expenseConfirmationTitle">Confirm Expense Details</h2><p id="expenseConfirmationMessage">Please review the expense information below and confirm that all details are correct before saving.</p></div></div>
        <div class="modal-body">
            <dl class="expense-confirmation-grid" id="expenseConfirmationDetails"></dl>
            <p class="expense-confirmation-warning"><strong>Important:</strong> Once you confirm and save this expense, this action cannot be undone. Make sure all details are correct before proceeding.</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" id="expenseBackToEditButton">Back to Edit</button>
            <button type="button" class="btn btn-primary" id="confirmExpenseSaveButton">Confirm &amp; Save</button>
        </div>
    </div>
</div>
<?php if($canVoid): ?><div class="modal" id="voidExpenseModal" aria-hidden="true"><div class="modal-dialog"><form method="post" id="voidExpenseForm"><input type="hidden" name="_csrf" value="<?=ex_h($csrf)?>"><input type="hidden" name="action" value="void"><input type="hidden" name="expense_id" id="voidExpenseId"><div class="modal-header"><div><h2>Void Expense</h2><p id="voidExpenseLabel"></p></div><button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button></div><div class="modal-body"><label>Reason for voiding<textarea name="void_reason" required rows="3"></textarea></label><label class="expenses-pin-label">Admin PIN<div class="password-field-wrapper" style="margin-top: 4px;"><input type="password" name="admin_pin" inputmode="numeric" pattern="(?:[0-9]{4}|[0-9]{8})" minlength="4" maxlength="8" required autocomplete="current-password" placeholder="Enter 4 digits (or your complete legacy 8-digit PIN)"><button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN"><svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg><svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11 8-11 8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg></button></div></label></div><div class="modal-footer"><button type="submit" class="btn btn-primary expenses-confirm-void">Confirm Void</button></div></form></div></div><?php endif ?>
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
                        <option value="range">Date Range</option><option value="week">Weekly</option><option value="month">Monthly</option><option value="year">Annual</option>
                    </select>
                </div>
                <div class="filter-field" id="expenseReportDateField" hidden><label for="expenseReportDate">Date</label><input type="date" id="expenseReportDate"></div>
                <div class="report-date-range" id="expenseReportRangeFields" hidden>
                    <div class="filter-field"><label for="expenseReportFrom">Date from</label><input type="date" id="expenseReportFrom"></div>
                    <div class="filter-field"><label for="expenseReportTo">Date to</label><input type="date" id="expenseReportTo"></div>
                </div>
                <div class="filter-field" id="expenseReportWeekField" hidden><label for="expenseReportWeek">Week of</label><input type="date" id="expenseReportWeek"></div>
                <div class="filter-field" id="expenseReportMonthField" hidden><label for="expenseReportMonth">Month</label><input type="month" id="expenseReportMonth"></div>
                <div class="filter-field" id="expenseReportYearField" hidden><label for="expenseReportYear">Year</label><input type="number" id="expenseReportYear" min="1000" max="9999" value="<?= date('Y') ?>"></div>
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
            <div class="validation-note report-generation-error" id="expenseReportError" role="alert" hidden></div>
            <div class="report-summary expense-report-summary">
                <div><div class="muted-text">Report Period</div><strong id="expenseReportPeriod">All Dates</strong></div>
                <div><div class="muted-text">Transactions</div><strong id="expenseReportTransactions"><?=number_format(count(array_unique(array_column($reportExpenses, 'journal_id'))))?></strong></div>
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
                        <tr data-expense-report-row data-journal="<?= (int)$expense['journal_id'] ?>" data-date="<?=ex_h($expense['expense_date'])?>" data-cash="<?=number_format($reportCash, 2, '.', '')?>" data-card="<?=number_format($reportCard, 2, '.', '')?>" data-online="<?=number_format($reportOnline, 2, '.', '')?>" data-total="<?=number_format($reportAmount, 2, '.', '')?>">
                            <td><?=pi_date($expense['expense_date'])?></td>
                            <td><?= $reportControl !== '' ? ex_h($reportControl) : '&mdash;' ?></td>
                            <td><?= $reportDescription !== '' ? ex_h($reportDescription) : '&mdash;' ?></td>
                            <td class="numeric"><?=pi_money($reportCash)?></td>
                            <td class="numeric"><?=pi_money($reportCard)?></td>
                            <td class="numeric"><?=pi_money($reportOnline)?></td>
                            <td class="numeric"><?=pi_money($reportAmount)?></td>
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
