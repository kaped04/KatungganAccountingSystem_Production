<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/revenue_categories.php';

$passed = 0;
$failed = 0;

function collectionRegisterCheck(bool $condition, string $name): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}\n";
    }
}

$dateOne = '2099-12-16';
$dateTwo = '2099-12-17';
$dateThree = '2099-11-18';
$controlNumbers = ['00001', '00002', '00003', '00004', '00008', '00009', '00010'];
$existingTestRows = $pdo->prepare(
    'SELECT COUNT(*) FROM collections WHERE transaction_date IN (?, ?, ?) AND control_number IN (?, ?, ?, ?, ?, ?, ?)'
);
$existingTestRows->execute(array_merge([$dateOne, $dateTwo, $dateThree], $controlNumbers));
if ((int)$existingTestRows->fetchColumn() > 0) {
    fwrite(STDERR, "Test control numbers already exist for the reserved test dates.\n");
    exit(2);
}

$pdo->beginTransaction();
try {
    $insertReceipt = $pdo->prepare(
        "INSERT INTO collections (
            transaction_date, department, control_number, revenue_category, amount,
            cash_amount, card_amount, online_amount, bank_transfer_amount,
            payment_method, entered_by, status
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 'Multiple', 'Collections QA', 'Posted')"
    );
    $insertItem = $pdo->prepare(
        'INSERT INTO collection_revenue_items (collection_id, category, other_description, amount) VALUES (?, ?, NULL, ?)'
    );

    $record = static function (
        string $date,
        string $controlNumber,
        string $department,
        float $revenue,
        float $cash,
        float $card,
        float $online,
        array $items
    ) use ($pdo, $insertReceipt, $insertItem): void {
        $primaryCategory = count($items) > 1 ? 'Multiple' : $items[0][0];
        $insertReceipt->execute([$date, $department, $controlNumber, $primaryCategory, $revenue, $cash, $card, $online]);
        $collectionId = (int)$pdo->lastInsertId();
        foreach ($items as [$category, $amount]) {
            $insertItem->execute([$collectionId, $category, $amount]);
        }
    };

    $record($dateOne, '00008', 'Kitchen', 300.00, 300.00, 0.00, 0.00, [['Food', 300.00]]);
    $record($dateOne, '00001', 'Front Desk', 700.00, 500.00, 200.00, 0.00, [['Food', 500.00], ['Beverage', 200.00]]);
    $insertReceipt->execute([$dateOne, 'Kitchen', '00004', 'Food', 100.00, 100.00, 0.00, 0.00]);
    $record($dateOne, '00002', 'Kitchen', 400.00, 0.00, 0.00, 0.00, [['Room', 400.00]]);
    $record($dateOne, '00003', 'Kitchen', 700.00, 500.00, 0.00, 0.00, [['Food', 700.00]]);
    $record($dateThree, '00009', 'Front Desk', 9300.00, 9300.00, 0.00, 0.00, [['Cafe', 9300.00]]);
    $record($dateThree, '00010', 'Kitchen', 15000.00, 15000.00, 0.00, 0.00, [['Food', 15000.00]]);

    $duplicateRejected = false;
    try {
        $duplicateAttempt = $pdo->prepare(
            "INSERT INTO collections (
                transaction_date, department, control_number, revenue_category, amount,
                cash_amount, card_amount, online_amount, bank_transfer_amount,
                payment_method, entered_by, status
            ) VALUES (?, 'Kitchen', '00001', 'Food', 100, 100, 0, 0, 0, 'Cash', 'Second Encoder', 'Posted')"
        );
        $duplicateAttempt->execute([$dateOne]);
    } catch (PDOException $exception) {
        $duplicateRejected = (int)($exception->errorInfo[1] ?? 0) === 1062;
    }
    collectionRegisterCheck($duplicateRejected, 'Same-date control number is unique across departments');

    $record($dateTwo, '00001', 'Front Desk', 100.00, 100.00, 0.00, 0.00, [['Food', 100.00]]);
    collectionRegisterCheck(true, 'Control number can be reused on another date');

    $reportInsert = $pdo->prepare(
        "INSERT INTO daily_sales_reports (business_date, shift, prepared_by) VALUES (?, 'Opening', 'collections-qa')"
    );
    $reportInsert->execute([$dateOne]);
    $reportId = (int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE collections SET daily_sales_report_id = ? WHERE transaction_date = ? AND control_number = ?')
        ->execute([$reportId, $dateOne, '00001']);
    $existingReportTotals = $pdo->prepare(
        'SELECT SUM(c.amount) AS revenue_total, SUM(c.cash_amount) AS cash_total, SUM(c.card_amount) AS card_total
         FROM collections c WHERE c.daily_sales_report_id = ? AND c.status = \'Posted\''
    );
    $existingReportTotals->execute([$reportId]);
    $reportTotals = $existingReportTotals->fetch(PDO::FETCH_ASSOC);
    collectionRegisterCheck(
        $reportTotals
        && (float)$reportTotals['revenue_total'] === 700.0
        && (float)$reportTotals['cash_total'] === 500.0
        && (float)$reportTotals['card_total'] === 200.0,
        'Existing shift report totals remain valid'
    );

    $sortedStatement = $pdo->prepare(
        "SELECT control_number FROM collections
         WHERE transaction_date = ?
         ORDER BY CASE WHEN control_number REGEXP '^[0-9]+$' THEN 0 ELSE 1 END,
                  CASE WHEN control_number REGEXP '^[0-9]+$' THEN CAST(control_number AS DECIMAL(65,0)) END,
                  control_number"
    );
    $sortedStatement->execute([$dateOne]);
    collectionRegisterCheck(
        $sortedStatement->fetchAll(PDO::FETCH_COLUMN) === ['00001', '00002', '00003', '00004', '00008'],
        'Register sorts by control number rather than entry order'
    );

    $registerRevenueExpr = 'COALESCE((SELECT SUM(cri.amount) FROM collection_revenue_items cri WHERE cri.collection_id = c.id), c.amount)';
    $registerPaidExpr = '(COALESCE(c.cash_amount, 0) + COALESCE(c.card_amount, 0) + COALESCE(c.online_amount, 0))';
    $registerStatusExpr = "CASE WHEN {$registerPaidExpr} = 0 AND {$registerRevenueExpr} > 0 THEN 'Unpaid' WHEN {$registerPaidExpr} > 0 AND {$registerPaidExpr} < {$registerRevenueExpr} THEN 'Partially Paid' ELSE 'Paid' END";
    $registerQuery = $pdo->prepare(
        "SELECT c.id, c.control_number, c.department, c.entered_by,
                c.revenue_category, c.other_revenue_description, COALESCE(r.shift, '') AS shift,
                {$registerRevenueExpr} AS revenue_total,
                COALESCE(c.cash_amount, 0) AS cash_amount,
                COALESCE(c.card_amount, 0) AS card_amount,
                COALESCE(c.online_amount, 0) AS online_amount,
                {$registerPaidExpr} AS paid_total,
                ({$registerRevenueExpr} - {$registerPaidExpr}) AS balance_due,
                {$registerStatusExpr} AS payment_status
         FROM collections c
         LEFT JOIN daily_sales_reports r ON r.id = c.daily_sales_report_id
         WHERE c.transaction_date = :date AND c.status = 'Posted'
         ORDER BY CASE WHEN c.control_number REGEXP '^[0-9]+$' THEN 0 ELSE 1 END,
                  CASE WHEN c.control_number REGEXP '^[0-9]+$' THEN CAST(c.control_number AS DECIMAL(65,0)) END,
                  c.control_number"
    );
    $registerQuery->execute([':date' => $dateOne]);
    $registerRows = $registerQuery->fetchAll(PDO::FETCH_ASSOC);
    collectionRegisterCheck(
        count($registerRows) === 5 && $registerRows[0]['control_number'] === '00001',
        'Daily register query returns sorted, itemized receipt rows'
    );
    $registerFilterStatement = $pdo->prepare(
        "SELECT COUNT(*) FROM collections c
         LEFT JOIN daily_sales_reports r ON r.id = c.daily_sales_report_id
         WHERE c.transaction_date = :date AND c.status = 'Posted'
           AND c.department = :department AND r.shift = :shift
           AND {$registerStatusExpr} = :payment_status"
    );
    $registerFilterStatement->execute([
        ':date' => $dateOne,
        ':department' => 'Front Desk',
        ':shift' => 'Opening',
        ':payment_status' => 'Paid',
    ]);
    collectionRegisterCheck((int)$registerFilterStatement->fetchColumn() === 1, 'Register filters by department, shift, and payment status');

    $receiptCheck = $pdo->prepare(
        "SELECT c.amount, COALESCE(SUM(cri.amount), 0) AS detail_total,
                c.cash_amount + c.card_amount + c.online_amount AS paid_total
         FROM collections c
         JOIN collection_revenue_items cri ON cri.collection_id = c.id
         WHERE c.transaction_date = ? AND c.control_number = '00001'
         GROUP BY c.id"
    );
    $receiptCheck->execute([$dateOne]);
    $twoCategoryReceipt = $receiptCheck->fetch(PDO::FETCH_ASSOC);
    collectionRegisterCheck(
        $twoCategoryReceipt
        && (float)$twoCategoryReceipt['amount'] === 700.0
        && (float)$twoCategoryReceipt['detail_total'] === 700.0,
        'One receipt total is the sum of its multiple revenue categories'
    );
    collectionRegisterCheck(
        $twoCategoryReceipt && (float)$twoCategoryReceipt['paid_total'] === 700.0,
        'Cash and card payment breakdown totals correctly'
    );

    $partialStatement = $pdo->prepare(
        "SELECT c.amount - (c.cash_amount + c.card_amount + c.online_amount) AS balance_due,
                CASE WHEN c.cash_amount + c.card_amount + c.online_amount = 0 THEN 'Unpaid'
                     WHEN c.cash_amount + c.card_amount + c.online_amount < c.amount THEN 'Partially Paid'
                     ELSE 'Paid' END AS payment_status
         FROM collections c WHERE c.transaction_date = ? AND c.control_number = ?"
    );
    $partialStatement->execute([$dateOne, '00003']);
    $partialReceipt = $partialStatement->fetch(PDO::FETCH_ASSOC);
    collectionRegisterCheck(
        $partialReceipt
        && (float)$partialReceipt['balance_due'] === 200.0
        && $partialReceipt['payment_status'] === 'Partially Paid',
        'Partial payment reports the correct balance and derived status'
    );
    $partialStatement->execute([$dateOne, '00002']);
    $unpaidReceipt = $partialStatement->fetch(PDO::FETCH_ASSOC);
    collectionRegisterCheck($unpaidReceipt && $unpaidReceipt['payment_status'] === 'Unpaid', 'Zero payment derives Unpaid status');

    $dailyTotalStatement = $pdo->prepare(
        "SELECT COUNT(*) AS receipt_count,
                COALESCE(SUM({$registerRevenueExpr}), 0) AS revenue_total,
                COALESCE(SUM(COALESCE(c.cash_amount, 0)), 0) AS cash_total,
                COALESCE(SUM(COALESCE(c.card_amount, 0)), 0) AS card_total,
                COALESCE(SUM(COALESCE(c.online_amount, 0)), 0) AS online_total,
                COALESCE(SUM({$registerPaidExpr}), 0) AS paid_total,
                COALESCE(SUM({$registerRevenueExpr} - {$registerPaidExpr}), 0) AS balance_total
         FROM collections c
         LEFT JOIN daily_sales_reports r ON r.id = c.daily_sales_report_id
         WHERE c.transaction_date = ? AND c.status = 'Posted'"
    );
    $dailyTotalStatement->execute([$dateOne]);
    $dailyTotals = $dailyTotalStatement->fetch(PDO::FETCH_ASSOC);
    collectionRegisterCheck(
        (int)$dailyTotals['receipt_count'] === 5
        && (float)$dailyTotals['revenue_total'] === 2200.0
        && (float)$dailyTotals['paid_total'] === 1600.0
        && (float)$dailyTotals['cash_total'] === 1400.0
        && (float)$dailyTotals['card_total'] === 200.0
        && (float)$dailyTotals['online_total'] === 0.0
        && (float)$dailyTotals['balance_total'] === 600.0,
        'Daily totals count receipts once and aggregate revenue and payments separately'
    );

    $monthlyChartTotalsStatement = $pdo->prepare(
        "SELECT COUNT(*) AS receipt_count,
                COALESCE(SUM({$registerRevenueExpr}), 0) AS revenue_total
         FROM collections c
         WHERE c.transaction_date BETWEEN ? AND ? AND c.status = 'Posted'"
    );
    $monthlyChartTotalsStatement->execute([
        date('Y-m-01', strtotime($dateOne)),
        date('Y-m-t', strtotime($dateOne)),
    ]);
    $monthlyChartTotals = $monthlyChartTotalsStatement->fetch(PDO::FETCH_ASSOC);
    collectionRegisterCheck(
        (int)$monthlyChartTotals['receipt_count'] === 6
        && (float)$monthlyChartTotals['revenue_total'] === 2300.0,
        'Monthly chart range aggregates posted receipts across the selected month'
    );

    $categoryTotalsStatement = $pdo->prepare(
        "SELECT category, SUM(revenue_total) AS revenue_total
         FROM (
             SELECT CASE WHEN cri.category = 'Others' AND NULLIF(TRIM(cri.other_description), '') IS NOT NULL
                         THEN CONCAT('Others: ', cri.other_description) ELSE cri.category END AS category,
                    SUM(cri.amount) AS revenue_total
             FROM collections c
             JOIN collection_revenue_items cri ON cri.collection_id = c.id
             WHERE c.transaction_date = ?
             GROUP BY category
             UNION ALL
             SELECT c.revenue_category AS category, SUM(c.amount) AS revenue_total
             FROM collections c
             WHERE c.transaction_date = ?
               AND NOT EXISTS (SELECT 1 FROM collection_revenue_items cri WHERE cri.collection_id = c.id)
             GROUP BY c.revenue_category
         ) category_rows
         GROUP BY category"
    );
    $categoryTotalsStatement->execute([$dateOne, $dateOne]);
    $categoryTotals = [];
    foreach ($categoryTotalsStatement->fetchAll(PDO::FETCH_ASSOC) as $categoryTotal) {
        $categoryTotals[$categoryTotal['category']] = (float)$categoryTotal['revenue_total'];
    }
    collectionRegisterCheck(
        ($categoryTotals['Food'] ?? 0.0) === 1600.0
        && array_sum($categoryTotals) === 2200.0,
        'Category totals merge legacy and detailed revenue without double-counting receipts'
    );

    $normalizedCafeExpr = revenueCategorySqlExpression('cri.category');
    $normalizedCafeStatement = $pdo->prepare(
        "SELECT {$normalizedCafeExpr} AS category, SUM(cri.amount) AS revenue_total
         FROM collections c
         JOIN collection_revenue_items cri ON cri.collection_id = c.id
         WHERE c.transaction_date = ?
         GROUP BY {$normalizedCafeExpr}"
    );
    $normalizedCafeStatement->execute([$dateThree]);
    $normalizedCafeRows = $normalizedCafeStatement->fetchAll(PDO::FETCH_ASSOC);
    collectionRegisterCheck(
        count($normalizedCafeRows) === 1
        && $normalizedCafeRows[0]['category'] === 'Café'
        && (float)$normalizedCafeRows[0]['revenue_total'] === 24300.0,
        'Mixed Cafe and Food values consolidate into one Café total'
    );

    $indexExists = $pdo->query("SHOW INDEX FROM collections WHERE Key_name = 'uq_collections_date_control_number'")->fetch(PDO::FETCH_ASSOC);
    collectionRegisterCheck((bool)$indexExists, 'Database has the date/control-number unique index');
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
