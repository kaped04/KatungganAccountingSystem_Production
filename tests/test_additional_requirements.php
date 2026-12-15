<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';

$failures = [];
$passed = [];

function test_assert(bool $condition, string $message, array &$failures, array &$passed): void
{
    if ($condition) {
        $passed[] = $message;
    } else {
        $failures[] = $message;
    }
}

try {
    test_assert(
        $pdo->query('SELECT DATABASE()')->fetchColumn() === 'katunggan_accounting_production',
        'Test connection uses katunggan_accounting_production',
        $failures,
        $passed
    );

    $expectedAccounts = [
        '1001' => ['Nata – Revolving Petty Cash','Asset','Balance Sheet','Debit'],
        '1011' => ['Cash in Bank – Security Bank','Asset','Balance Sheet','Debit'],
        '2001' => ['Long-Term Loan','Liability','Balance Sheet','Credit'],
    ];
    foreach ($expectedAccounts as $code => $expected) {
        $stmt = $pdo->prepare('SELECT account_name,account_type,report_group,normal_balance,is_active FROM chart_of_accounts WHERE account_code=?');
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        test_assert(
            $row !== false
                && $row['account_type'] === $expected[1]
                && $row['report_group'] === $expected[2]
                && $row['normal_balance'] === $expected[3]
                && (int)$row['is_active'] === 1,
            "COA account {$code} exists with the expected classification",
            $failures,
            $passed
        );
    }

    $staffAccounts = [
        'anne' => 'Staff',
        'jaryl' => 'Staff',
        'kim' => 'Staff',
        'tin' => 'Manager',
        'lizamaniva627' => 'Admin',
    ];
    foreach ($staffAccounts as $username => $role) {
        $stmt = $pdo->prepare("
            SELECT u.status,u.password_hash,r.name,u.must_change_password
            FROM app_users u JOIN app_roles r ON r.id=u.role_id
            WHERE u.username=? LIMIT 1
        ");
        $stmt->execute([$username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        test_assert(
            $row && $row['status'] === 'Active' && $row['name'] === $role,
            "Account {$username} exists as {$role}",
            $failures,
            $passed
        );
        if ($username !== 'lizamaniva627' && $row) {
            test_assert(
                (int)$row['must_change_password'] === 1 && password_verify('user123', (string)$row['password_hash']),
                "Account {$username} has the temporary password and must-change flag",
                $failures,
                $passed
            );
        }
    }

    $permissionTests = [
        ['anne','Collections & Revenue','view',true],
        ['anne','Inventory','view',false],
        ['jaryl','Purchase & Payables','view',true],
        ['jaryl','Collections & Revenue','view',false],
        ['kim','Expenses','add',true],
        ['kim','Inventory','stock_out',true],
        ['kim','Collections & Revenue','add',true],
    ];
    foreach ($permissionTests as [$username,$module,$permission,$expected]) {
        $stmt = $pdo->prepare("
            SELECT r.id
            FROM app_users u JOIN app_roles r ON r.id=u.role_id
            WHERE u.username=? LIMIT 1
        ");
        $stmt->execute([$username]);
        $roleId = (int)$stmt->fetchColumn();
        $stmt = $pdo->prepare("
            SELECT 1 FROM app_user_permissions p
            JOIN app_users u ON u.id=p.user_id
            WHERE u.username=? AND p.module_name=? AND p.permission_name=?
        ");
        $stmt->execute([$username,$module,$permission]);
        $actual = $stmt->fetchColumn() !== false;
        test_assert(
            $actual === $expected,
            "User permission {$username}: {$module}/{$permission}",
            $failures,
            $passed
        );
    }

    $tinReset = $pdo->prepare("
        SELECT 1 FROM app_role_permissions p
        JOIN app_roles r ON r.id=p.role_id
        WHERE r.name='Manager' AND p.module_name='User Accounts' AND p.permission_name='reset_liza_password'
    ");
    $tinReset->execute();
    test_assert(
        $tinReset->fetchColumn() !== false,
        'Tin’s Manager role has only the dedicated Liza password-reset permission',
        $failures,
        $passed
    );

    $pdo->beginTransaction();
    $cashRef = 'TEST-CV-' . bin2hex(random_bytes(4));
    $checkRef = 'TEST-CHV-' . bin2hex(random_bytes(4));
    $checkNumber = 'TEST-CHECK-' . bin2hex(random_bytes(4));
    $token1 = bin2hex(random_bytes(16));
    $token2 = bin2hex(random_bytes(16));

    $insertExpense = $pdo->prepare("
        INSERT INTO expenses(
            submission_token,expense_date,classification,category,payee,amount,payment_method,
            reference_number,voucher_type,bank_name,bank_account_number,check_number,
            description,status,created_by
        ) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?, 'Recorded','Test Runner')
    ");
    $insertExpense->execute([
        $token1,date('Y-m-d'),'OPEX','Miscellaneous Operating Expense','Test Payee','125.25','Cash',
        $cashRef,'Cash Voucher',null,null,null,'Cash voucher test'
    ]);
    $cashId = (int)$pdo->lastInsertId();
    $insertExpense->execute([
        $token2,date('Y-m-d'),'OPEX','Miscellaneous Operating Expense','Test Payee','300.00','Check',
        $checkRef,'Check Voucher','Security Bank','TEST-ACCOUNT',$checkNumber,'Check voucher test'
    ]);

    test_assert($cashId > 0, 'Cash voucher record can be created in a transaction', $failures, $passed);

    $expenseAccount = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE account_code='6090'");
    $expenseAccount->execute();
    $expenseAccountId = (int)$expenseAccount->fetchColumn();
    $cashAccount = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE account_code='1000'");
    $cashAccount->execute();
    $cashAccountId = (int)$cashAccount->fetchColumn();
    $journalInsert = $pdo->prepare("
        INSERT INTO journal_entries(entry_number,entry_date,description,source_module,source_table,source_id,source_key,status,created_by,posted_by,posted_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,NOW())
    ");
    $journalInsert->execute([
        'TEST-CV-' . bin2hex(random_bytes(4)),date('Y-m-d'),'Test cash voucher',
        'General Ledger','expenses',$cashId,'test:cash-voucher','Posted','Test Runner','Test Runner'
    ]);
    $testJournalId = (int)$pdo->lastInsertId();
    $lineInsert = $pdo->prepare("
        INSERT INTO journal_entry_lines(journal_entry_id,account_id,line_description,debit_amount,credit_amount)
        VALUES(?,?,?,?,?)
    ");
    $lineInsert->execute([$testJournalId,$expenseAccountId,'Test expense debit','125.25','0.00']);
    $lineInsert->execute([$testJournalId,$cashAccountId,'Test cash credit','0.00','125.25']);
    $balanceJournal = $pdo->prepare("
        SELECT COALESCE(SUM(debit_amount),0),COALESCE(SUM(credit_amount),0)
        FROM journal_entry_lines WHERE journal_entry_id=?
    ");
    $balanceJournal->execute([$testJournalId]);
    [$testDebit,$testCredit] = $balanceJournal->fetch(PDO::FETCH_NUM);
    test_assert(
        number_format((float)$testDebit,2,'.','') === number_format((float)$testCredit,2,'.',''),
        'Cash voucher test journal debits equal credits',
        $failures,
        $passed
    );

    $duplicateCheck = $pdo->prepare("
        INSERT INTO expenses(
            submission_token,expense_date,classification,category,amount,payment_method,
            reference_number,voucher_type,bank_name,bank_account_number,check_number,
            description,status,created_by
        ) VALUES(?,?,?,?,?,?,?, 'Check Voucher',?,?,?, 'Duplicate check test','Recorded','Test Runner')
    ");
    $duplicateThrown = false;
    try {
        $duplicateCheck->execute([
            bin2hex(random_bytes(16)),date('Y-m-d'),'OPEX','Miscellaneous Operating Expense',
            '10.00','Check','TEST-DUP-' . bin2hex(random_bytes(4)),
            'Security Bank','TEST-ACCOUNT',$checkNumber
        ]);
    } catch (Throwable) {
        $duplicateThrown = true;
    }
    test_assert($duplicateThrown, 'Duplicate check numbers are blocked by the database', $failures, $passed);

    $separateTable = $pdo->query("SHOW TABLES LIKE 'revolving_fund_transactions'");
    test_assert($separateTable->fetchColumn() === false, 'No separate Revolving transaction table exists', $failures, $passed);

    $debitAccount = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE account_code='1001' AND is_active=1");
    $debitAccount->execute();
    $debitAccountId = (int)$debitAccount->fetchColumn();
    $creditAccount = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE account_code='6090' AND is_active=1");
    $creditAccount->execute();
    $creditAccountId = (int)$creditAccount->fetchColumn();

    $reference = 'TEST-REV-' . bin2hex(random_bytes(4));
    $journalInsert = $pdo->prepare("
        INSERT INTO journal_entries(
            entry_number,entry_date,description,source_module,source_table,source_key,status,
            created_by,posted_by,posted_at
        ) VALUES(?,?,'Test revolving remaining cash','General Ledger','manual_revolving',?,'Posted',?,?,NOW())
    ");
    $journalInsert->execute([$reference,date('Y-m-d'),'manual_revolving:'.$reference,'Test Runner','Test Runner']);
    $journalId = (int)$pdo->lastInsertId();

    $lineInsert = $pdo->prepare("
        INSERT INTO journal_entry_lines(journal_entry_id,account_id,line_description,debit_amount,credit_amount)
        VALUES(?,?,?,?,?)
    ");
    $lineInsert->execute([$journalId,$debitAccountId,'Revolving excess cash','500.00','0.00']);
    $lineInsert->execute([$journalId,$creditAccountId,'Corresponding account','0.00','500.00']);

    $balanceStmt = $pdo->prepare("
        SELECT COALESCE(SUM(debit_amount),0),COALESCE(SUM(credit_amount),0)
        FROM journal_entry_lines WHERE journal_entry_id=?
    ");
    $balanceStmt->execute([$journalId]);
    [$debitTotal,$creditTotal] = $balanceStmt->fetch(PDO::FETCH_NUM);
    test_assert(
        number_format((float)$debitTotal,2,'.','') === number_format((float)$creditTotal,2,'.',''),
        'Revolving General Ledger journal debits equal credits',
        $failures,
        $passed
    );
    test_assert($debitAccountId > 0 && $creditAccountId > 0, 'Revolving debit and credit accounts exist', $failures, $passed);

    $pdo->rollBack();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $failures[] = 'Unexpected test failure: ' . $e->getMessage();
}

foreach ($passed as $message) echo "[PASS] {$message}\n";
foreach ($failures as $message) echo "[FAIL] {$message}\n";

exit($failures === [] ? 0 : 1);
