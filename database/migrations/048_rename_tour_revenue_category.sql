-- Rename the existing Collection revenue mapping without changing its account.
-- This also updates historical source labels and linked journal descriptions.
SET NAMES utf8mb4;
START TRANSACTION;

UPDATE journal_entries j
JOIN collections c
  ON j.source_table = 'collections'
 AND j.source_id = c.id
SET j.description = REPLACE(j.description, ' · Tour', ' · Transpo and Tour')
WHERE LOWER(TRIM(c.revenue_category)) = 'tour'
   OR EXISTS (
       SELECT 1
       FROM collection_revenue_items ri
       WHERE ri.collection_id = c.id
         AND LOWER(TRIM(ri.category)) = 'tour'
   );

UPDATE journal_entry_lines l
JOIN journal_entries j ON j.id = l.journal_entry_id
JOIN collections c
  ON j.source_table = 'collections'
 AND j.source_id = c.id
SET l.line_description = REPLACE(l.line_description, 'Tour Revenue', 'Transpo and Tour Revenue')
WHERE (LOWER(TRIM(c.revenue_category)) = 'tour'
    OR EXISTS (
        SELECT 1
        FROM collection_revenue_items ri
        WHERE ri.collection_id = c.id
          AND LOWER(TRIM(ri.category)) = 'tour'
    ))
  AND l.line_description LIKE '%Tour Revenue%';

UPDATE accounting_category_mappings
SET transaction_category = 'Transpo and Tour',
    description = 'Transportation and tour revenue'
WHERE module_name = 'Collections'
  AND account_role = 'REVENUE'
  AND LOWER(TRIM(transaction_category)) = 'tour';

UPDATE collections
SET revenue_category = 'Transpo and Tour'
WHERE LOWER(TRIM(revenue_category)) = 'tour';

UPDATE collection_revenue_items
SET category = 'Transpo and Tour'
WHERE LOWER(TRIM(category)) = 'tour';

-- Align the existing Café mapping label with the category already used by records.
UPDATE accounting_category_mappings
SET transaction_category = 'Café',
    description = 'Café revenue'
WHERE module_name = 'Collections'
  AND account_role = 'REVENUE'
  AND BINARY TRIM(transaction_category) = BINARY 'Cafe';

UPDATE chart_of_accounts c
JOIN accounting_category_mappings m ON m.account_id = c.id
SET c.account_name = CASE
    WHEN BINARY TRIM(m.transaction_category) = BINARY 'Transpo and Tour' THEN 'Transpo and Tour Revenue'
    WHEN BINARY TRIM(m.transaction_category) = BINARY 'Café' THEN 'Café Revenue'
    ELSE c.account_name
END
WHERE m.module_name = 'Collections'
  AND m.account_role = 'REVENUE'
  AND ((BINARY TRIM(m.transaction_category) = BINARY 'Transpo and Tour' AND c.account_name = 'Tour Revenue')
    OR (BINARY TRIM(m.transaction_category) = BINARY 'Café' AND c.account_name = 'Cafe Revenue'));

COMMIT;
