<?php

function canonicalRevenueCategory(string $category): string
{
    return trim($category);
}

/** Return active collection revenue categories from the existing mapping registry. */
function revenueCategoryNames(PDO $pdo): array
{
    $othersStmt = $pdo->query("SELECT MIN(id)
        FROM accounting_category_mappings
        WHERE module_name = 'Collections'
          AND account_role = 'REVENUE'
          AND is_active = 1
          AND LOWER(TRIM(transaction_category)) = 'others'");
    $othersId = (int)$othersStmt->fetchColumn();

    $stmt = $pdo->query("SELECT id, transaction_category
        FROM accounting_category_mappings
        WHERE module_name = 'Collections'
          AND account_role = 'REVENUE'
          AND is_active = 1
          AND TRIM(transaction_category) <> ''
        ORDER BY id");
    $categories = [];
    $othersCategory = null;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $category = trim((string)($row['transaction_category'] ?? ''));
        if ($category === '') continue;
        if ($othersId > 0 && (int)($row['id'] ?? 0) === $othersId) {
            $othersCategory = $category;
            continue;
        }
        $categories[] = $category;
    }
    if ($othersCategory !== null) {
        $categories = array_values(array_filter(
            $categories,
            static fn(string $category): bool => strcasecmp($category, $othersCategory) !== 0
        ));
        $categories[] = $othersCategory;
    }
    return array_values(array_unique($categories));
}

function revenueCategorySqlExpression(string $categoryExpression): string
{
    return "TRIM({$categoryExpression})";
}
