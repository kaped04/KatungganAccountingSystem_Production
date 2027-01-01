-- Add a database-backed visibility scope for Chart of Accounts records.
-- The scope is assigned through existing liability mapping relationships;
-- no account IDs, names, balances, or transaction records are changed.
ALTER TABLE chart_of_accounts
    ADD COLUMN IF NOT EXISTS visibility_scope ENUM('all', 'it_super_admin_only') NOT NULL DEFAULT 'all'
    AFTER is_system;

UPDATE chart_of_accounts AS coa
JOIN accounting_category_mappings AS mapping
  ON mapping.account_id = coa.id
 AND mapping.is_active = 1
 AND mapping.account_role = 'LIABILITY'
SET coa.visibility_scope = 'it_super_admin_only'
WHERE coa.account_type = 'Liability'
  AND (
      (mapping.module_name = 'Collections' AND LOWER(TRIM(mapping.transaction_category)) = 'guest deposit')
      OR (mapping.module_name = 'Purchases' AND LOWER(TRIM(mapping.transaction_category)) IN ('goods receipt grni', 'grni clearing'))
  );

-- Rollback (only if no account visibility overrides have since been configured):
-- ALTER TABLE chart_of_accounts DROP COLUMN visibility_scope;
