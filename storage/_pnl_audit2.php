<?php
$pdo = new PDO('mysql:host=localhost;dbname=katunggan_accounting_production;charset=utf8mb4', 'root', '');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "=== expense mappings ===\n";
foreach ($pdo->query("SELECT transaction_category, account_role, is_active, (SELECT account_code FROM chart_of_accounts c WHERE c.id=m.account_id) code FROM accounting_category_mappings m WHERE module_name='Expenses' ORDER BY transaction_category") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}

echo "=== unposted expense ===\n";
foreach ($pdo->query("SELECT id, category, classification, amount, status, expense_date FROM expenses e WHERE e.status='Recorded' AND NOT EXISTS(SELECT 1 FROM journal_entries je WHERE je.source_table='expenses' AND je.source_id=e.id AND je.status='Posted')") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}

echo "=== stock receipt journal accounts ===\n";
foreach ($pdo->query("SELECT coa.account_code, coa.account_name, coa.account_type, coa.report_group, ROUND(SUM(l.debit_amount),2) dr, ROUND(SUM(l.credit_amount),2) cr
 FROM journal_entry_lines l
 JOIN journal_entries je ON je.id=l.journal_entry_id AND je.status='Posted' AND je.source_table='stock_receipts'
 JOIN chart_of_accounts coa ON coa.id=l.account_id
 GROUP BY coa.id ORDER BY coa.account_code") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}

echo "=== supplier invoice journals ===\n";
echo 'count ' . $pdo->query("SELECT COUNT(*) FROM journal_entries WHERE source_table='supplier_invoices'")->fetchColumn() . PHP_EOL;

echo "=== collection vs GL revenue ===\n";
echo 'posted collection revenue excl deposits ' . $pdo->query("SELECT ROUND(SUM(CASE WHEN cri.id IS NULL THEN c.amount ELSE cri.amount END),2)
 FROM collections c LEFT JOIN collection_revenue_items cri ON cri.collection_id=c.id
 WHERE c.status='Posted'
 AND LOWER(TRIM(COALESCE(NULLIF(cri.category,''), c.revenue_category))) <> 'guest deposit'
 AND NOT (LOWER(TRIM(COALESCE(NULLIF(cri.category,''), c.revenue_category)))='room' AND LOWER(TRIM(COALESCE(c.room_transaction_type,'')))='guest deposit')")->fetchColumn() . PHP_EOL;

echo 'GL revenue ' . $pdo->query("SELECT ROUND(SUM(l.credit_amount-l.debit_amount),2)
 FROM journal_entry_lines l JOIN journal_entries je ON je.id=l.journal_entry_id AND je.status='Posted'
 JOIN chart_of_accounts coa ON coa.id=l.account_id WHERE coa.report_group='Revenue'")->fetchColumn() . PHP_EOL;

echo "=== unposted collection categories ===\n";
foreach ($pdo->query("SELECT COALESCE(NULLIF(cri.category,''), c.revenue_category) cat, COUNT(*) n, ROUND(SUM(COALESCE(cri.amount,c.amount)),2) amt
 FROM collections c LEFT JOIN collection_revenue_items cri ON cri.collection_id=c.id
 WHERE c.status='Posted' AND NOT EXISTS(SELECT 1 FROM journal_entries je WHERE je.source_table='collections' AND je.source_id=c.id AND je.status='Posted')
 GROUP BY cat") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}

echo "=== others rows ===\n";
foreach ($pdo->query("SELECT cri.id, cri.category, cri.other_description, cri.amount, c.revenue_category, c.other_revenue_description, c.status FROM collection_revenue_items cri JOIN collections c ON c.id=cri.collection_id WHERE cri.category LIKE 'Other%' OR c.revenue_category LIKE 'Other%' OR cri.other_description IS NOT NULL") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}

echo "=== duplicate journal per collection ===\n";
foreach ($pdo->query("SELECT source_id, COUNT(*) n FROM journal_entries WHERE source_table='collections' AND status='Posted' GROUP BY source_id HAVING n>1") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}
echo "done dups\n";

echo "=== voided expense journals ===\n";
foreach ($pdo->query("SELECT e.id, e.status, e.amount, je.status je_status, je.id je_id FROM expenses e LEFT JOIN journal_entries je ON je.source_table='expenses' AND je.source_id=e.id WHERE e.status<>'Recorded'") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}
