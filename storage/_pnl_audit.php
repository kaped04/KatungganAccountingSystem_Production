<?php
echo 'intl=' . (extension_loaded('intl') ? 'yes' : 'no') . PHP_EOL;
$c = "Café";
if (class_exists('Normalizer')) {
    $d = Normalizer::normalize($c, Normalizer::FORM_D);
    $w = preg_replace('/\p{Mn}+/u', '', $d);
    echo 'norm=[' . $w . ']' . PHP_EOL;
} else {
    echo "no Normalizer\n";
}
$a = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $c);
echo 'iconv=[' . var_export($a, true) . ']' . PHP_EOL;

$pdo = new PDO('mysql:host=localhost;dbname=katunggan_accounting_production;charset=utf8mb4', 'root', '');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "collate unicode: " . $pdo->query("SELECT 'Cafe' = 'Café' COLLATE utf8mb4_unicode_ci")->fetchColumn() . PHP_EOL;
echo "collate general: " . $pdo->query("SELECT 'Cafe' = 'Café' COLLATE utf8mb4_general_ci")->fetchColumn() . PHP_EOL;

echo "--- mappings collation ---\n";
$row = $pdo->query("SHOW FULL COLUMNS FROM accounting_category_mappings LIKE 'transaction_category'")->fetch(PDO::FETCH_ASSOC);
echo $row['Collation'] . PHP_EOL;
$row = $pdo->query("SHOW FULL COLUMNS FROM collection_revenue_items LIKE 'category'")->fetch(PDO::FETCH_ASSOC);
echo 'cri.category ' . $row['Collation'] . PHP_EOL;

echo "--- revenue journals vs collections ---\n";
$q = $pdo->query("SELECT
  (SELECT COALESCE(SUM(amount),0) FROM collections WHERE status='Posted') posted_collections,
  (SELECT COALESCE(SUM(cri.amount),0) FROM collection_revenue_items cri JOIN collections c ON c.id=cri.collection_id WHERE c.status='Posted') item_sum,
  (SELECT COUNT(*) FROM collections c WHERE c.status='Posted' AND NOT EXISTS (SELECT 1 FROM collection_revenue_items cri WHERE cri.collection_id=c.id)) collections_without_items
");
print_r($q->fetch(PDO::FETCH_ASSOC));

echo "--- expense categories ---\n";
foreach ($pdo->query("SELECT status, category, classification, COUNT(*) n, SUM(amount) amt FROM expenses GROUP BY status, category, classification") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}

echo "--- journals ---\n";
foreach ($pdo->query("SELECT source_table, status, COUNT(*) n FROM journal_entries GROUP BY source_table, status") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}

echo "--- stock ---\n";
foreach ($pdo->query("SELECT movement_type, gl_status, COUNT(*) n, ROUND(SUM(total_cost),2) cost FROM stock_movements GROUP BY movement_type, gl_status") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}

echo "--- revenue GL ---\n";
foreach ($pdo->query("SELECT coa.account_code, coa.account_name, ROUND(SUM(l.credit_amount-l.debit_amount),2) amt
 FROM journal_entry_lines l
 JOIN journal_entries je ON je.id=l.journal_entry_id AND je.status='Posted'
 JOIN chart_of_accounts coa ON coa.id=l.account_id
 WHERE coa.report_group='Revenue'
 GROUP BY coa.id ORDER BY coa.account_code") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}

echo "--- expense GL ---\n";
foreach ($pdo->query("SELECT coa.account_code, coa.account_name, coa.report_group, ROUND(SUM(l.debit_amount-l.credit_amount),2) amt
 FROM journal_entry_lines l
 JOIN journal_entries je ON je.id=l.journal_entry_id AND je.status='Posted'
 JOIN chart_of_accounts coa ON coa.id=l.account_id
 WHERE coa.report_group IN ('COS','OPEX')
 GROUP BY coa.id ORDER BY coa.account_code") as $r) {
    echo implode(' | ', $r) . PHP_EOL;
}

echo "--- unposted collections/expenses ---\n";
echo 'unposted collections ' . $pdo->query("SELECT COUNT(*) FROM collections c WHERE c.status='Posted' AND NOT EXISTS(SELECT 1 FROM journal_entries je WHERE je.source_table='collections' AND je.source_id=c.id AND je.status='Posted')")->fetchColumn() . PHP_EOL;
echo 'unposted expenses ' . $pdo->query("SELECT COUNT(*) FROM expenses e WHERE e.status='Recorded' AND NOT EXISTS(SELECT 1 FROM journal_entries je WHERE je.source_table='expenses' AND je.source_id=e.id AND je.status='Posted')")->fetchColumn() . PHP_EOL;

echo "--- po / receipts status ---\n";
foreach ($pdo->query("SELECT status, COUNT(*) n FROM purchase_orders GROUP BY status") as $r) echo 'po ' . implode(' | ', $r) . PHP_EOL;
foreach ($pdo->query("SELECT status, COUNT(*) n FROM stock_receipts GROUP BY status") as $r) echo 'sr ' . implode(' | ', $r) . PHP_EOL;
foreach ($pdo->query("SELECT status, COUNT(*) n, ROUND(SUM(total_amount),2) amt FROM supplier_invoices GROUP BY status") as $r) echo 'inv ' . implode(' | ', $r) . PHP_EOL;

echo "--- category mismatch vs mapping ---\n";
foreach ($pdo->query("SELECT DISTINCT cri.category
 FROM collection_revenue_items cri
 LEFT JOIN accounting_category_mappings m
   ON m.module_name='Collections' AND m.account_role='REVENUE' AND m.is_active=1
  AND m.transaction_category = cri.category
 WHERE m.id IS NULL") as $r) {
    echo 'unmatched exact: [' . $r['category'] . ']' . PHP_EOL;
}
