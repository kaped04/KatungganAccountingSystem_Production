-- Restrict Jaryl's custom access to her assigned modules and reserve Posting
-- Mappings for accounts explicitly designated as the IT Super Admin.
-- Back up the target database before applying this migration.

START TRANSACTION;

DELETE FROM app_user_permissions
WHERE user_id = (SELECT id FROM app_users WHERE username = 'jaryl' LIMIT 1)
  AND module_name NOT IN ('Purchase & Payables', 'Inventory');

DELETE FROM app_role_permissions
WHERE permission_name = 'manage_mappings';

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT id, 'General Ledger', 'manage_mappings'
FROM app_roles
WHERE name = 'IT Super Admin';

DELETE FROM app_user_permissions
WHERE permission_name = 'manage_mappings';

INSERT IGNORE INTO app_user_permissions (user_id, module_name, permission_name)
SELECT protected.user_id, 'General Ledger', 'manage_mappings'
FROM app_protected_accounts protected
JOIN app_users user_row ON user_row.id = protected.user_id
JOIN app_roles role_row ON role_row.id = user_row.role_id
WHERE protected.account_type = 'it_super_admin'
  AND role_row.name = 'IT Super Admin';

COMMIT;
