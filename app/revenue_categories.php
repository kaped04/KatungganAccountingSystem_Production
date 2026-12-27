<?php

function canonicalRevenueCategory(string $category): string
{
    $category = trim($category);
    $normalized = function_exists('mb_strtolower')
        ? mb_strtolower($category, 'UTF-8')
        : strtolower($category);

    if (in_array($normalized, ['food', 'cafe', 'café', 'tab'], true)) {
        return 'Café';
    }

    return $category;
}

function revenueCategorySqlExpression(string $categoryExpression): string
{
    return "CASE
        WHEN LOWER(TRIM({$categoryExpression})) IN ('others', 'other', 'corkage') THEN 'Others'
        WHEN LOWER(TRIM({$categoryExpression})) IN ('pool f&b', 'pool & f&b', 'pool and f&b', 'pool towel', 'entrance') THEN 'Entrance'
        WHEN LOWER(TRIM({$categoryExpression})) IN ('food', 'cafe', 'café', 'tab') THEN 'Café'
        WHEN LOWER(TRIM({$categoryExpression})) IN ('beverage', 'souvenir') THEN 'Souvenir'
        WHEN LOWER(TRIM({$categoryExpression})) IN ('transportation', 'transportation revenue', 'transpo', 'tour') THEN 'Tour'
        ELSE TRIM({$categoryExpression})
    END";
}
