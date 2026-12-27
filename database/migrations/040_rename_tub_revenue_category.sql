-- Rename the existing Collection revenue mapping from Tub to Tub.
-- Collection transaction records and posted journal entries are not modified.

START TRANSACTION;

UPDATE accounting_category_mappings AS old_mapping
JOIN accounting_category_mappings AS tub_mapping
  ON tub_mapping.module_name = old_mapping.module_name
 AND tub_mapping.transaction_category = 'Tub'
 AND tub_mapping.account_role = old_mapping.account_role
SET old_mapping.is_active = 0
WHERE old_mapping.module_name = 'Collections'
  AND old_mapping.transaction_category = 'Tub'
  AND old_mapping.account_role = 'REVENUE';

UPDATE accounting_category_mappings AS old_mapping
LEFT JOIN accounting_category_mappings AS tub_mapping
  ON tub_mapping.module_name = old_mapping.module_name
 AND tub_mapping.transaction_category = 'Tub'
 AND tub_mapping.account_role = old_mapping.account_role
SET old_mapping.transaction_category = 'Tub',
    old_mapping.description = 'Tub revenue posted to Other Revenue (4190)'
WHERE old_mapping.module_name = 'Collections'
  AND old_mapping.transaction_category = 'Tub'
  AND old_mapping.account_role = 'REVENUE'
  AND tub_mapping.id IS NULL;

COMMIT;
