<?php

function canonicalRevenueCategory(string $category): string
{
    return trim($category);
}

function revenueCategorySqlExpression(string $categoryExpression): string
{
    return "TRIM({$categoryExpression})";
}
