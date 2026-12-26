-- RBAC User Permissions Matrix Update (2026-12-26)
-- Reuses the existing app_user_permissions allowlist table and app_role_permissions table.
-- Preserves all users, passwords, roles, protected accounts, and accounting records.
--
-- Exact Matrix:
--   Liza (Admin)      : All pages and system functions (preserved; protected business_admin)
--   Tin (Manager)     : All operational pages + User Accounts view & PIN-protected reset_password ONLY
--   Anne (Staff)      : Collections & Revenue ONLY (including Daily Sales/Shift Summary & Guest Deposits inside collections.php)
--   Jaryl (Staff)     : Inventory, Purchases & Payables, and Expenses ONLY
--   Kim (Staff)       : Inventory ONLY
--   IT Super Admin    : Preserved untouched (protected it_super_admin)

START TRANSACTION;

-- 1. Ensure Manager role cannot receive restricted admin/settings/audit permissions.
DELETE FROM app_role_permissions
WHERE role_id = (SELECT id FROM app_roles WHERE name = 'Manager' LIMIT 1)
  AND (
      permission_name IN ('manage_users', 'manage_permissions', 'view_audit_log')
      OR module_name IN ('Audit Log', 'Settings')
      OR (module_name = 'User Accounts' AND permission_name NOT IN ('view', 'reset_password'))
  );

INSERT INTO app_role_permissions (role_id, module_name, permission_name)
SELECT id, 'User Accounts', 'view'
FROM app_roles WHERE name = 'Manager'
ON DUPLICATE KEY UPDATE permission_name = VALUES(permission_name);

INSERT INTO app_role_permissions (role_id, module_name, permission_name)
SELECT id, 'User Accounts', 'reset_password'
FROM app_roles WHERE name = 'Manager'
ON DUPLICATE KEY UPDATE permission_name = VALUES(permission_name);

-- 2. Replace per-user allowlist permissions for Anne, Jaryl, and Kim.
--    In app/permissions.php, any row in app_user_permissions turns the user's
--    effective permissions into a strict allowlist (blocking fallback to Staff role defaults).
DELETE FROM app_user_permissions
WHERE user_id IN (
    SELECT id FROM app_users WHERE username IN ('anne', 'jaryl', 'kim')
);

-- ANNE (Staff): Collections & Revenue ONLY
INSERT INTO app_user_permissions (user_id, module_name, permission_name)
SELECT u.id, p.module_name, p.permission_name
FROM app_users u
JOIN (
    SELECT 'Collections & Revenue' AS module_name, 'view' AS permission_name
    UNION ALL SELECT 'Collections & Revenue', 'add'
    UNION ALL SELECT 'Collections & Revenue', 'edit'
    UNION ALL SELECT 'Daily Sales / Shift Summary', 'view'
    UNION ALL SELECT 'Daily Sales / Shift Summary', 'add'
    UNION ALL SELECT 'Daily Sales / Shift Summary', 'edit'
    UNION ALL SELECT 'Daily Sales / Shift Summary', 'submit'
    UNION ALL SELECT 'Guest Deposits', 'view'
    UNION ALL SELECT 'Guest Deposits', 'add'
    UNION ALL SELECT 'Guest Deposits', 'edit'
) p
WHERE u.username = 'anne'
ON DUPLICATE KEY UPDATE permission_name = VALUES(permission_name);

-- JARYL (Staff): Inventory, Purchases & Payables, and Expenses ONLY
INSERT INTO app_user_permissions (user_id, module_name, permission_name)
SELECT u.id, p.module_name, p.permission_name
FROM app_users u
JOIN (
    SELECT 'Inventory' AS module_name, 'view' AS permission_name
    UNION ALL SELECT 'Inventory', 'add'
    UNION ALL SELECT 'Inventory', 'edit'
    UNION ALL SELECT 'Inventory', 'export'
    UNION ALL SELECT 'Inventory', 'stock_in'
    UNION ALL SELECT 'Inventory', 'stock_out'
    UNION ALL SELECT 'Inventory', 'receive_delivery'
    UNION ALL SELECT 'Purchase & Payables', 'view'
    UNION ALL SELECT 'Purchase & Payables', 'add'
    UNION ALL SELECT 'Purchase & Payables', 'edit'
    UNION ALL SELECT 'Purchase & Payables', 'export'
    UNION ALL SELECT 'Purchase & Payables', 'receive_delivery'
    UNION ALL SELECT 'Purchase & Payables', 'record_payment'
    UNION ALL SELECT 'Expenses', 'view'
    UNION ALL SELECT 'Expenses', 'add'
    UNION ALL SELECT 'Expenses', 'edit'
    UNION ALL SELECT 'Expenses', 'export'
) p
WHERE u.username = 'jaryl'
ON DUPLICATE KEY UPDATE permission_name = VALUES(permission_name);

-- KIM (Staff): Inventory ONLY
INSERT INTO app_user_permissions (user_id, module_name, permission_name)
SELECT u.id, p.module_name, p.permission_name
FROM app_users u
JOIN (
    SELECT 'Inventory' AS module_name, 'view' AS permission_name
    UNION ALL SELECT 'Inventory', 'add'
    UNION ALL SELECT 'Inventory', 'edit'
    UNION ALL SELECT 'Inventory', 'export'
    UNION ALL SELECT 'Inventory', 'stock_in'
    UNION ALL SELECT 'Inventory', 'stock_out'
    UNION ALL SELECT 'Inventory', 'receive_delivery'
) p
WHERE u.username = 'kim'
ON DUPLICATE KEY UPDATE permission_name = VALUES(permission_name);

COMMIT;
