-- Normalize the legacy “Tub in Tub” category spelling to “Tub”.
-- Receipt category values and existing journal entries are not otherwise changed.

START TRANSACTION;

-- If the canonical mapping already exists, leave that mapping in place and
-- deactivate the duplicate legacy spelling.
UPDATE accounting_category_mappings AS legacy_mapping
JOIN accounting_category_mappings AS canonical_mapping
  ON canonical_mapping.module_name = legacy_mapping.module_name
 AND canonical_mapping.transaction_category = 'Tub'
 AND canonical_mapping.account_role = legacy_mapping.account_role
SET legacy_mapping.is_active = 0
WHERE legacy_mapping.module_name = 'Collections'
  AND legacy_mapping.transaction_category = 'Tub in Tub'
  AND legacy_mapping.account_role = 'REVENUE';

-- Otherwise rename the legacy mapping, preserving its existing account.
UPDATE accounting_category_mappings AS legacy_mapping
LEFT JOIN accounting_category_mappings AS canonical_mapping
  ON canonical_mapping.module_name = legacy_mapping.module_name
 AND canonical_mapping.transaction_category = 'Tub'
 AND canonical_mapping.account_role = legacy_mapping.account_role
SET legacy_mapping.transaction_category = 'Tub',
    legacy_mapping.description = 'Tub revenue mapping'
WHERE legacy_mapping.module_name = 'Collections'
  AND legacy_mapping.transaction_category = 'Tub in Tub'
  AND legacy_mapping.account_role = 'REVENUE'
  AND canonical_mapping.id IS NULL;

UPDATE collection_revenue_items
SET category = 'Tub'
WHERE TRIM(category) = 'Tub in Tub';

UPDATE collections
SET revenue_category = 'Tub'
WHERE TRIM(revenue_category) = 'Tub in Tub';

COMMIT;
