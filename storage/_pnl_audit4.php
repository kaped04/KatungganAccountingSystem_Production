<?php
$pdo = new PDO('mysql:host=localhost;dbname=katunggan_accounting_production;charset=utf8mb4', 'root', '');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
echo "transaction date range collections\n";
print_r($pdo->query("SELECT MIN(transaction_date), MAX(transaction_date), SUM(transaction_date BETWEEN '2026-12-01' AND '2026-12-31') FROM collections")->fetch(PDO::FETCH_NUM));
echo "cafe/others dates\n";
foreach ($pdo->query("SELECT c.transaction_date, cri.category, cri.other_description, cri.amount FROM collection_revenue_items cri JOIN collections c ON c.id=cri.collection_id WHERE cri.category IN ('Café','Cafe','Others') OR cri.other_description IS NOT NULL") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}
echo "expense dates\n";
foreach ($pdo->query("SELECT id, expense_date, category, amount, status FROM expenses") as $r) echo implode(' | ', $r) . PHP_EOL;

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
echo "effective unposted expense\n";
$q = $pdo->query("SELECT e.id, e.category, e.classification, {$effectiveExpenseCategorySql} AS effective, e.amount, coa.account_code, coa.account_name
 FROM expenses e
 LEFT JOIN accounting_category_mappings m ON m.module_name='Expenses' AND m.transaction_category={$effectiveExpenseCategorySql} AND m.account_role=e.classification AND m.is_active=1
 LEFT JOIN chart_of_accounts coa ON coa.id=m.account_id
 WHERE e.status='Recorded' AND NOT EXISTS (SELECT 1 FROM journal_entries je WHERE je.source_table='expenses' AND je.source_id=e.id AND je.status='Posted')");
foreach ($q as $r) echo implode(' | ', $r) . PHP_EOL;

echo "recorded expense total vs posted expense GL\n";
echo 'recorded ' . $pdo->query("SELECT ROUND(SUM(amount),2) FROM expenses WHERE status='Recorded'")->fetchColumn() . PHP_EOL;
echo 'gl cos+opex ' . $pdo->query("SELECT ROUND(SUM(l.debit_amount-l.credit_amount),2) FROM journal_entry_lines l JOIN journal_entries je ON je.id=l.journal_entry_id AND je.status='Posted' JOIN chart_of_accounts c ON c.id=l.account_id WHERE c.report_group IN ('COS','OPEX')")->fetchColumn() . PHP_EOL;
echo 'posted expense source sum ' . $pdo->query("SELECT ROUND(SUM(e.amount),2) FROM expenses e WHERE e.status='Recorded' AND EXISTS (SELECT 1 FROM journal_entries je WHERE je.source_table='expenses' AND je.source_id=e.id AND je.status='Posted')")->fetchColumn() . PHP_EOL;
