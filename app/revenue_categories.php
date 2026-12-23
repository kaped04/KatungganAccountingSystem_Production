<?php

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
