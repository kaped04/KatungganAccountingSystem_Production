<?php
require __DIR__ . '/../app/database.php';

$normalizeRevenueCategoryKey = static function (string $category): string {
    $category = trim($category);
    if (class_exists('Normalizer')) {
        $decomposedCategory = Normalizer::normalize($category, Normalizer::FORM_D);
        if (is_string($decomposedCategory)) {
            $withoutDiacritics = preg_replace('/\p{Mn}+/u', '', $decomposedCategory);
            if (is_string($withoutDiacritics)) $category = $withoutDiacritics;
        }
    }
    return function_exists('mb_strtolower') ? mb_strtolower($category, 'UTF-8') : strtolower($category);
};

$fromFR = '';
$toFR = '';
$reportDateRangeSql = static function (string $column) use ($fromFR, $toFR): string {
    return "{$column} IS NOT NULL";
};
$revenueCategoryBaseSql = "TRIM(COALESCE(NULLIF(cri.category, ''), c.revenue_category))";
$revenueCategoryAmountSql = 'CASE WHEN cri.id IS NULL THEN c.amount ELSE cri.amount END';
$stmt = $pdo->prepare("SELECT {$revenueCategoryBaseSql} AS category, COALESCE(SUM({$revenueCategoryAmountSql}), 0) AS value
    FROM collections c
    LEFT JOIN collection_revenue_items cri ON cri.collection_id = c.id
    WHERE c.status = 'Posted'
        AND {$reportDateRangeSql('c.transaction_date')}
        AND LOWER(TRIM({$revenueCategoryBaseSql})) <> 'guest deposit'
        AND NOT (LOWER(TRIM({$revenueCategoryBaseSql})) = 'room' AND LOWER(TRIM(COALESCE(c.room_transaction_type, ''))) = 'guest deposit')
    GROUP BY {$revenueCategoryBaseSql}
    ORDER BY category");
$stmt->execute();
$revenueMappings = $pdo->query("SELECT m.transaction_category FROM accounting_category_mappings m WHERE m.module_name = 'Collections' AND m.account_role = 'REVENUE' AND m.is_active = 1 ORDER BY m.transaction_category")->fetchAll(PDO::FETCH_COLUMN);
$labels = [];
foreach ($revenueMappings as $category) {
    $category = trim((string)$category);
    if ($category === '') continue;
    $labels[$normalizeRevenueCategoryKey($category)] ??= $category;
}
echo "SOURCE ROWS\n";
$totals = [];
foreach ($stmt as $row) {
    $source = trim((string)$row['category']);
    $key = $normalizeRevenueCategoryKey($source);
    $label = $labels[$key] ?? $source;
    echo " source [$source] key [$key] label [$label] value {$row['value']}\n";
    $totals[$label] = ($totals[$label] ?? 0) + (float)$row['value'];
}
echo "DISPLAY\n";
foreach ($labels as $key => $category) {
    $value = $totals[$category] ?? 0;
    echo " $category = " . number_format($value, 2, '.', '') . "\n";
    unset($totals[$category]);
}
foreach ($totals as $category => $value) {
    echo " EXTRA $category = " . number_format($value, 2, '.', '') . "\n";
}

echo "DASHBOARD STYLE\n";
$dash = $pdo->query("SELECT CASE
            WHEN TRIM(cri.category) = 'Others'
                 AND COALESCE(NULLIF(TRIM(cri.other_description), ''), NULLIF(TRIM(c.other_revenue_description), '')) IS NOT NULL
            THEN CONCAT('Others: ', COALESCE(NULLIF(TRIM(cri.other_description), ''), NULLIF(TRIM(c.other_revenue_description), '')))
            ELSE TRIM(cri.category)
         END AS category, SUM(cri.amount) total
         FROM collections c
         JOIN collection_revenue_items cri ON cri.collection_id = c.id
         WHERE c.status='Posted'
         GROUP BY category");
foreach ($dash as $row) echo " {$row['category']} = {$row['total']}\n";

echo "cancelled collections " . $pdo->query("SELECT COUNT(*), COALESCE(SUM(amount),0) FROM collections WHERE status='Cancelled'")->fetch(PDO::FETCH_NUM)[0] . ' ' . $pdo->query("SELECT COALESCE(SUM(amount),0) FROM collections WHERE status='Cancelled'")->fetchColumn() . "\n";
echo "guest deposits earned journals " . $pdo->query("SELECT COUNT(*) FROM journal_entries WHERE source_table='guest_deposits'")->fetchColumn() . "\n";
