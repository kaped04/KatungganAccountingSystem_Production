-- =============================================================================
-- KATUNGGAN ACCOUNTING MANAGEMENT SYSTEM
-- DOCUMENT 43: CLEAN DATABASE BASELINE SEED DATA
-- Target Database: katunggan_accounting_production
-- Database Engine: MariaDB 10.4.32 / MySQL 8.0+
-- Generated Date: 2026-11-22
--
-- STRICT ARCHITECTURAL & AUDIT GUARANTEES:
-- 1. Idempotent: Uses INSERT INTO ... ON DUPLICATE KEY UPDATE / INSERT IGNORE
-- 2. Complete Baseline: Populates Roles (8), Permissions (304+),
--    Chart of Accounts (41), and Accounting Category Mappings (67).
-- 3. Owner-Approved Revenue Mappings:
--    - 11 Approved Revenue Categories: Food, Beverage, Pool F&B, Souvenir, Room,
--      Cafe, Entrance, Transpo, Tour, Event, Others
--    - Special Mappings:
--      * Pool Towel -> Pool F&B Revenue (AccID 13, AccCode 4040)
--      * Corkage -> Beverage Revenue (AccID 12, AccCode 4030)
--      * Pool + Lunch Package -> Entrance Fee Revenue (AccID 16, AccCode 4070)
--      * Rental Pool Bar -> Pool F&B Revenue (AccID 13, AccCode 4040)
-- 4. NO Mock Transactions: Zero collections, zero expenses, zero purchases,
--    zero journal entries, zero inventory items, zero guest folios.
-- 5. NO Pre-configured Users: Application wizard (public/setup.php) or owner
--    creates authentic admin user credentials upon initial launch.
-- =============================================================================

USE `katunggan_accounting_production`;

SET FOREIGN_KEY_CHECKS = 0;

-- -----------------------------------------------------------------------------
-- SECTION 1: CORE AND STAFF-SPECIFIC ROLES
-- -----------------------------------------------------------------------------
INSERT INTO `app_roles` (`id`, `name`, `is_system`) VALUES
(1, 'Admin', 1),
(2, 'Manager', 1),
(3, 'Staff', 1),
(4, 'Accounting', 1),
(5, 'Receptionist', 0),
(6, 'Encoder', 0),
(7, 'Pantry', 0),
(8, 'IT Super Admin', 1)
ON DUPLICATE KEY UPDATE `is_system` = VALUES(`is_system`);

-- -----------------------------------------------------------------------------
-- SECTION 2: SYSTEM ROLE PERMISSIONS (302 Baseline Permissions)
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`) VALUES
(1, 'Audit Log', 'view'),
(1, 'Audit Log', 'add'),
(1, 'Audit Log', 'edit'),
(1, 'Audit Log', 'delete'),
(1, 'Audit Log', 'export'),
(1, 'Audit Log', 'submit'),
(1, 'Audit Log', 'check'),
(1, 'Audit Log', 'return'),
(1, 'Audit Log', 'stock_in'),
(1, 'Audit Log', 'stock_out'),
(1, 'Audit Log', 'receive_delivery'),
(1, 'Audit Log', 'manage_users'),
(1, 'Audit Log', 'manage_permissions'),
(1, 'Audit Log', 'manage_accounts'),
(1, 'Audit Log', 'manage_mappings'),
(1, 'Audit Log', 'post'),
(1, 'Audit Log', 'reverse'),
(1, 'Audit Log', 'record_payment'),
(1, 'Audit Log', 'void'),
(1, 'Audit Log', 'adjust_stock'),
(1, 'Audit Log', 'view_audit_log'),
(1, 'Chart of Accounts', 'view'),
(1, 'Chart of Accounts', 'add'),
(1, 'Chart of Accounts', 'edit'),
(1, 'Chart of Accounts', 'delete'),
(1, 'Chart of Accounts', 'export'),
(1, 'Chart of Accounts', 'submit'),
(1, 'Chart of Accounts', 'check'),
(1, 'Chart of Accounts', 'return'),
(1, 'Chart of Accounts', 'stock_in'),
(1, 'Chart of Accounts', 'stock_out'),
(1, 'Chart of Accounts', 'receive_delivery'),
(1, 'Chart of Accounts', 'manage_users'),
(1, 'Chart of Accounts', 'manage_permissions'),
(1, 'Chart of Accounts', 'manage_accounts'),
(1, 'Chart of Accounts', 'manage_mappings'),
(1, 'Chart of Accounts', 'post'),
(1, 'Chart of Accounts', 'reverse'),
(1, 'Chart of Accounts', 'record_payment'),
(1, 'Chart of Accounts', 'void'),
(1, 'Chart of Accounts', 'adjust_stock'),
(1, 'Chart of Accounts', 'view_audit_log'),
(1, 'Collections & Revenue', 'view'),
(1, 'Collections & Revenue', 'add'),
(1, 'Collections & Revenue', 'edit'),
(1, 'Collections & Revenue', 'export'),
(1, 'Collections & Revenue', 'stock_in'),
(1, 'Collections & Revenue', 'stock_out'),
(1, 'Collections & Revenue', 'receive_delivery'),
(1, 'Collections & Revenue', 'manage_users'),
(1, 'Collections & Revenue', 'manage_permissions'),
(1, 'Collections & Revenue', 'manage_accounts'),
(1, 'Collections & Revenue', 'manage_mappings'),
(1, 'Collections & Revenue', 'post'),
(1, 'Collections & Revenue', 'reverse'),
(1, 'Collections & Revenue', 'record_payment'),
(1, 'Collections & Revenue', 'void'),
(1, 'Collections & Revenue', 'adjust_stock'),
(1, 'Collections & Revenue', 'view_audit_log'),
(1, 'Daily Sales / Shift Summary', 'view'),
(1, 'Daily Sales / Shift Summary', 'add'),
(1, 'Daily Sales / Shift Summary', 'edit'),
(1, 'Daily Sales / Shift Summary', 'export'),
(1, 'Daily Sales / Shift Summary', 'stock_in'),
(1, 'Daily Sales / Shift Summary', 'stock_out'),
(1, 'Daily Sales / Shift Summary', 'receive_delivery'),
(1, 'Daily Sales / Shift Summary', 'manage_users'),
(1, 'Daily Sales / Shift Summary', 'manage_permissions'),
(1, 'Daily Sales / Shift Summary', 'manage_accounts'),
(1, 'Daily Sales / Shift Summary', 'manage_mappings'),
(1, 'Daily Sales / Shift Summary', 'post'),
(1, 'Daily Sales / Shift Summary', 'reverse'),
(1, 'Daily Sales / Shift Summary', 'record_payment'),
(1, 'Daily Sales / Shift Summary', 'void'),
(1, 'Daily Sales / Shift Summary', 'adjust_stock'),
(1, 'Daily Sales / Shift Summary', 'view_audit_log'),
(1, 'Dashboard', 'view'),
(1, 'Dashboard', 'add'),
(1, 'Dashboard', 'edit'),
(1, 'Dashboard', 'delete'),
(1, 'Dashboard', 'export'),
(1, 'Dashboard', 'submit'),
(1, 'Dashboard', 'check'),
(1, 'Dashboard', 'return'),
(1, 'Dashboard', 'stock_in'),
(1, 'Dashboard', 'stock_out'),
(1, 'Dashboard', 'receive_delivery'),
(1, 'Dashboard', 'manage_users'),
(1, 'Dashboard', 'manage_permissions'),
(1, 'Dashboard', 'manage_accounts'),
(1, 'Dashboard', 'manage_mappings'),
(1, 'Dashboard', 'post'),
(1, 'Dashboard', 'reverse'),
(1, 'Dashboard', 'record_payment'),
(1, 'Dashboard', 'void'),
(1, 'Dashboard', 'adjust_stock'),
(1, 'Dashboard', 'view_audit_log'),
(1, 'Expenses', 'view'),
(1, 'Expenses', 'add'),
(1, 'Expenses', 'edit'),
(1, 'Expenses', 'delete'),
(1, 'Expenses', 'export'),
(1, 'Expenses', 'submit'),
(1, 'Expenses', 'check'),
(1, 'Expenses', 'return'),
(1, 'Expenses', 'stock_in'),
(1, 'Expenses', 'stock_out'),
(1, 'Expenses', 'receive_delivery'),
(1, 'Expenses', 'manage_users'),
(1, 'Expenses', 'manage_permissions'),
(1, 'Expenses', 'manage_accounts'),
(1, 'Expenses', 'manage_mappings'),
(1, 'Expenses', 'post'),
(1, 'Expenses', 'reverse'),
(1, 'Expenses', 'record_payment'),
(1, 'Expenses', 'void'),
(1, 'Expenses', 'adjust_stock'),
(1, 'Expenses', 'view_audit_log'),
(1, 'Financial Reports', 'view'),
(1, 'Financial Reports', 'add'),
(1, 'Financial Reports', 'edit'),
(1, 'Financial Reports', 'delete'),
(1, 'Financial Reports', 'export'),
(1, 'Financial Reports', 'submit'),
(1, 'Financial Reports', 'check'),
(1, 'Financial Reports', 'return'),
(1, 'Financial Reports', 'stock_in'),
(1, 'Financial Reports', 'stock_out'),
(1, 'Financial Reports', 'receive_delivery'),
(1, 'Financial Reports', 'manage_users'),
(1, 'Financial Reports', 'manage_permissions'),
(1, 'Financial Reports', 'manage_accounts'),
(1, 'Financial Reports', 'manage_mappings'),
(1, 'Financial Reports', 'post'),
(1, 'Financial Reports', 'reverse'),
(1, 'Financial Reports', 'record_payment'),
(1, 'Financial Reports', 'void'),
(1, 'Financial Reports', 'adjust_stock'),
(1, 'Financial Reports', 'view_audit_log'),
(1, 'General Ledger', 'view'),
(1, 'General Ledger', 'add'),
(1, 'General Ledger', 'edit'),
(1, 'General Ledger', 'delete'),
(1, 'General Ledger', 'export'),
(1, 'General Ledger', 'submit'),
(1, 'General Ledger', 'check'),
(1, 'General Ledger', 'return'),
(1, 'General Ledger', 'stock_in'),
(1, 'General Ledger', 'stock_out'),
(1, 'General Ledger', 'receive_delivery'),
(1, 'General Ledger', 'manage_users'),
(1, 'General Ledger', 'manage_permissions'),
(1, 'General Ledger', 'manage_accounts'),
(1, 'General Ledger', 'manage_mappings'),
(1, 'General Ledger', 'post'),
(1, 'General Ledger', 'reverse'),
(1, 'General Ledger', 'record_payment'),
(1, 'General Ledger', 'void'),
(1, 'General Ledger', 'adjust_stock'),
(1, 'General Ledger', 'view_audit_log'),
(1, 'Guest Deposits', 'view'),
(1, 'Guest Deposits', 'add'),
(1, 'Guest Deposits', 'edit'),
(1, 'Guest Deposits', 'delete'),
(1, 'Guest Deposits', 'export'),
(1, 'Guest Deposits', 'post'),
(1, 'Inventory', 'view'),
(1, 'Inventory', 'add'),
(1, 'Inventory', 'edit'),
(1, 'Inventory', 'delete'),
(1, 'Inventory', 'export'),
(1, 'Inventory', 'submit'),
(1, 'Inventory', 'check'),
(1, 'Inventory', 'return'),
(1, 'Inventory', 'stock_in'),
(1, 'Inventory', 'stock_out'),
(1, 'Inventory', 'receive_delivery'),
(1, 'Inventory', 'manage_catalog'),
(1, 'Inventory', 'manage_users'),
(1, 'Inventory', 'manage_permissions'),
(1, 'Inventory', 'manage_accounts'),
(1, 'Inventory', 'manage_mappings'),
(1, 'Inventory', 'post'),
(1, 'Inventory', 'reverse'),
(1, 'Inventory', 'record_payment'),
(1, 'Inventory', 'void'),
(1, 'Inventory', 'adjust_stock'),
(1, 'Inventory', 'view_audit_log'),
(1, 'Payroll', 'view'),
(1, 'Payroll', 'add'),
(1, 'Payroll', 'edit'),
(1, 'Payroll', 'delete'),
(1, 'Payroll', 'export'),
(1, 'Purchase & Payables', 'view'),
(1, 'Purchase & Payables', 'add'),
(1, 'Purchase & Payables', 'edit'),
(1, 'Purchase & Payables', 'delete'),
(1, 'Purchase & Payables', 'export'),
(1, 'Purchase & Payables', 'submit'),
(1, 'Purchase & Payables', 'check'),
(1, 'Purchase & Payables', 'return'),
(1, 'Purchase & Payables', 'stock_in'),
(1, 'Purchase & Payables', 'stock_out'),
(1, 'Purchase & Payables', 'receive_delivery'),
(1, 'Purchase & Payables', 'approve_excess_delivery'),
(1, 'Purchase & Payables', 'manage_users'),
(1, 'Purchase & Payables', 'manage_permissions'),
(1, 'Purchase & Payables', 'manage_accounts'),
(1, 'Purchase & Payables', 'manage_mappings'),
(1, 'Purchase & Payables', 'post'),
(1, 'Purchase & Payables', 'reverse'),
(1, 'Purchase & Payables', 'void'),
(1, 'Purchase & Payables', 'adjust_stock'),
(1, 'Purchase & Payables', 'view_audit_log'),
(1, 'Reports', 'view'),
(1, 'Reports', 'add'),
(1, 'Reports', 'edit'),
(1, 'Reports', 'delete'),
(1, 'Reports', 'export'),
(1, 'Settings', 'view'),
(1, 'Settings', 'add'),
(1, 'Settings', 'edit'),
(1, 'Settings', 'delete'),
(1, 'Settings', 'export'),
(1, 'User Accounts', 'view'),
(1, 'User Accounts', 'add'),
(1, 'User Accounts', 'edit'),
(1, 'User Accounts', 'delete'),
(1, 'User Accounts', 'export'),
(1, 'User Accounts', 'submit'),
(1, 'User Accounts', 'check'),
(1, 'User Accounts', 'return'),
(1, 'User Accounts', 'stock_in'),
(1, 'User Accounts', 'stock_out'),
(1, 'User Accounts', 'receive_delivery'),
(1, 'User Accounts', 'manage_users'),
(1, 'User Accounts', 'manage_permissions'),
(1, 'User Accounts', 'manage_accounts'),
(1, 'User Accounts', 'manage_mappings'),
(1, 'User Accounts', 'post'),
(1, 'User Accounts', 'reverse'),
(1, 'User Accounts', 'record_payment'),
(1, 'User Accounts', 'void'),
(1, 'User Accounts', 'adjust_stock'),
(1, 'User Accounts', 'view_audit_log'),
(2, 'Collections & Revenue', 'view'),
(2, 'Collections & Revenue', 'add'),
(2, 'Collections & Revenue', 'edit'),
(2, 'Daily Sales / Shift Summary', 'view'),
(2, 'Daily Sales / Shift Summary', 'add'),
(2, 'Daily Sales / Shift Summary', 'edit'),
(2, 'Daily Sales / Shift Summary', 'submit'),
(2, 'Daily Sales / Shift Summary', 'check'),
(2, 'Daily Sales / Shift Summary', 'return'),
(2, 'Dashboard', 'view'),
(2, 'Expenses', 'view'),
(2, 'Financial Reports', 'view'),
(2, 'Financial Reports', 'export'),
(2, 'Guest Deposits', 'view'),
(2, 'Guest Deposits', 'add'),
(2, 'Guest Deposits', 'edit'),
(2, 'Inventory', 'view'),
(2, 'Inventory', 'add'),
(2, 'Inventory', 'edit'),
(2, 'Inventory', 'delete'),
(2, 'Inventory', 'stock_in'),
(2, 'Inventory', 'stock_out'),
(2, 'Inventory', 'adjust_stock'),
(2, 'Purchase & Payables', 'view'),
(2, 'Purchase & Payables', 'receive_delivery'),
(2, 'Purchase & Payables', 'approve_excess_delivery'),
(3, 'Collections & Revenue', 'view'),
(3, 'Collections & Revenue', 'add'),
(3, 'Collections & Revenue', 'edit'),
(3, 'Daily Sales / Shift Summary', 'view'),
(3, 'Daily Sales / Shift Summary', 'add'),
(3, 'Daily Sales / Shift Summary', 'edit'),
(3, 'Daily Sales / Shift Summary', 'submit'),
(3, 'Dashboard', 'view'),
(3, 'Guest Deposits', 'view'),
(3, 'Guest Deposits', 'add'),
(3, 'Guest Deposits', 'edit'),
(3, 'Inventory', 'view'),
(3, 'Inventory', 'add'),
(3, 'Inventory', 'edit'),
(3, 'Inventory', 'stock_in'),
(3, 'Inventory', 'stock_out'),
(3, 'Purchase & Payables', 'view'),
(3, 'Purchase & Payables', 'receive_delivery'),
(4, 'Chart of Accounts', 'view'),
(4, 'Collections & Revenue', 'view'),
(4, 'Dashboard', 'view'),
(4, 'Expenses', 'view'),
(4, 'Financial Reports', 'view'),
(4, 'Financial Reports', 'export'),
(4, 'General Ledger', 'view'),
(4, 'General Ledger', 'add'),
(4, 'General Ledger', 'post'),
(4, 'General Ledger', 'reverse'),
(4, 'Guest Deposits', 'view'),
(4, 'Guest Deposits', 'export'),
(4, 'Purchase & Payables', 'view');

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`) VALUES
(5, 'Collections & Revenue', 'add'),
(5, 'Collections & Revenue', 'edit'),
(5, 'Collections & Revenue', 'view'),
(5, 'Daily Sales / Shift Summary', 'add'),
(5, 'Daily Sales / Shift Summary', 'edit'),
(5, 'Daily Sales / Shift Summary', 'submit'),
(5, 'Daily Sales / Shift Summary', 'view'),
(5, 'Guest Deposits', 'add'),
(5, 'Guest Deposits', 'edit'),
(5, 'Guest Deposits', 'view'),
(6, 'Collections & Revenue', 'add'),
(6, 'Collections & Revenue', 'edit'),
(6, 'Collections & Revenue', 'view'),
(6, 'Daily Sales / Shift Summary', 'add'),
(6, 'Daily Sales / Shift Summary', 'edit'),
(6, 'Daily Sales / Shift Summary', 'submit'),
(6, 'Daily Sales / Shift Summary', 'view'),
(6, 'Expenses', 'add'),
(6, 'Expenses', 'edit'),
(6, 'Expenses', 'view'),
(6, 'Inventory', 'add'),
(6, 'Inventory', 'edit'),
(6, 'Inventory', 'export'),
(6, 'Inventory', 'manage_catalog'),
(6, 'Inventory', 'receive_delivery'),
(6, 'Inventory', 'stock_in'),
(6, 'Inventory', 'stock_out'),
(6, 'Inventory', 'view'),
(7, 'Inventory', 'add'),
(7, 'Inventory', 'edit'),
(7, 'Inventory', 'export'),
(7, 'Inventory', 'receive_delivery'),
(7, 'Inventory', 'stock_in'),
(7, 'Inventory', 'stock_out'),
(7, 'Inventory', 'view'),
(7, 'Purchase & Payables', 'add'),
(7, 'Purchase & Payables', 'edit'),
(7, 'Purchase & Payables', 'export'),
(7, 'Purchase & Payables', 'receive_delivery'),
(7, 'Purchase & Payables', 'view');

-- Posting Mappings are reserved for the database-designated Super Admin.
DELETE FROM `app_role_permissions`
WHERE `permission_name` = 'manage_mappings';

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT `id`, 'General Ledger', 'manage_mappings'
FROM `app_roles`
WHERE `name` = 'IT Super Admin';

-- Managers inherit Admin's business permissions, while account deletion,
-- deactivation, and IT-only controls stay protected.
INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT manager_role.`id`, admin_permission.`module_name`, admin_permission.`permission_name`
FROM `app_role_permissions` admin_permission
JOIN `app_roles` admin_role ON admin_role.`id` = admin_permission.`role_id` AND admin_role.`name` = 'Admin'
JOIN `app_roles` manager_role ON manager_role.`name` = 'Manager'
WHERE admin_permission.`module_name` NOT IN (
    'IT Maintenance & Recovery Center',
    'System Diagnostics',
    'Database Backup & Restore'
)
AND admin_permission.`permission_name` NOT IN (
    'manage_maintenance',
    'manage_security_pin_recovery',
    'manage_backup_retention',
    'manage_backup_storage',
    'view_system_diagnostics',
    'view_error_logs'
)
AND NOT (
    admin_permission.`module_name` = 'User Accounts'
    AND admin_permission.`permission_name` IN ('delete', 'deactivate')
);

DELETE role_permission
FROM `app_role_permissions` role_permission
JOIN `app_roles` manager_role ON manager_role.`id` = role_permission.`role_id`
WHERE manager_role.`name` = 'Manager'
  AND role_permission.`module_name` = 'User Accounts'
  AND role_permission.`permission_name` IN ('delete', 'deactivate');

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT role_row.`id`, 'User Accounts', grant_row.`permission_name`
FROM `app_roles` role_row
JOIN (
    SELECT 'view' AS `permission_name`
    UNION ALL SELECT 'add'
    UNION ALL SELECT 'edit'
    UNION ALL SELECT 'delete'
    UNION ALL SELECT 'manage_users'
    UNION ALL SELECT 'manage_permissions'
    UNION ALL SELECT 'reset_password'
    UNION ALL SELECT 'deactivate'
) grant_row
WHERE role_row.`name` = 'Admin';

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT role_row.`id`, 'User Accounts', grant_row.`permission_name`
FROM `app_roles` role_row
JOIN (
    SELECT 'view' AS `permission_name`
    UNION ALL SELECT 'add'
    UNION ALL SELECT 'edit'
    UNION ALL SELECT 'manage_users'
    UNION ALL SELECT 'manage_permissions'
    UNION ALL SELECT 'reset_password'
) grant_row
WHERE role_row.`name` = 'Manager';

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT role_row.`id`, 'Settings', 'save_and_quit'
FROM `app_roles` role_row
WHERE role_row.`name` IN ('Admin', 'Manager');

-- Final operational role scopes and protected IT permissions.
DELETE permission_row
FROM `app_role_permissions` AS permission_row
JOIN `app_roles` AS role_row ON role_row.`id` = permission_row.`role_id`
WHERE role_row.`name` = 'Receptionist'
  AND permission_row.`module_name` <> 'Collections & Revenue';

DELETE permission_row
FROM `app_role_permissions` AS permission_row
JOIN `app_roles` AS role_row ON role_row.`id` = permission_row.`role_id`
WHERE role_row.`name` = 'Encoder'
  AND permission_row.`module_name` NOT IN (
      'Collections & Revenue', 'Purchase & Payables', 'Expenses', 'Inventory'
  );

DELETE manager_permission
FROM `app_role_permissions` AS manager_permission
JOIN `app_roles` AS manager_role ON manager_role.`id` = manager_permission.`role_id`
LEFT JOIN `app_role_permissions` AS admin_permission
  ON admin_permission.`role_id` = (SELECT `id` FROM `app_roles` WHERE `name` = 'Admin' LIMIT 1)
 AND admin_permission.`module_name` = manager_permission.`module_name`
 AND admin_permission.`permission_name` = manager_permission.`permission_name`
WHERE manager_role.`name` = 'Manager'
  AND admin_permission.`role_id` IS NULL;

DELETE manager_permission
FROM `app_role_permissions` AS manager_permission
JOIN `app_roles` AS manager_role ON manager_role.`id` = manager_permission.`role_id`
WHERE manager_role.`name` = 'Manager'
  AND manager_permission.`module_name` = 'User Accounts'
  AND manager_permission.`permission_name` IN ('delete', 'deactivate');

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT manager_role.`id`, admin_permission.`module_name`, admin_permission.`permission_name`
FROM `app_roles` AS admin_role
JOIN `app_role_permissions` AS admin_permission ON admin_permission.`role_id` = admin_role.`id`
JOIN `app_roles` AS manager_role ON manager_role.`name` = 'Manager'
WHERE admin_role.`name` = 'Admin'
  AND NOT (admin_permission.`module_name` = 'User Accounts' AND admin_permission.`permission_name` IN ('delete', 'deactivate'));

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT role_row.`id`, 'Purchase & Payables', permission_row.`permission_name`
FROM `app_roles` AS role_row
CROSS JOIN (
    SELECT 'view' AS `permission_name`
    UNION ALL SELECT 'add'
    UNION ALL SELECT 'edit'
    UNION ALL SELECT 'export'
    UNION ALL SELECT 'receive_delivery'
) AS permission_row
WHERE role_row.`name` = 'Encoder';

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT role_row.`id`, permission_row.`module_name`, permission_row.`permission_name`
FROM `app_roles` AS role_row
CROSS JOIN (
    SELECT 'Audit Log' AS `module_name`, 'view' AS `permission_name`
    UNION ALL SELECT 'Audit Log', 'export'
    UNION ALL SELECT 'Audit Log', 'view_audit_log'
    UNION ALL SELECT 'Database Backup & Restore', 'view'
    UNION ALL SELECT 'Database Backup & Restore', 'manage_backup_retention'
    UNION ALL SELECT 'Database Backup & Restore', 'manage_backup_storage'
    UNION ALL SELECT 'General Ledger', 'view'
    UNION ALL SELECT 'General Ledger', 'manage_mappings'
    UNION ALL SELECT 'IT Maintenance & Recovery Center', 'manage_maintenance'
    UNION ALL SELECT 'IT Maintenance & Recovery Center', 'manage_security_pin_recovery'
    UNION ALL SELECT 'Settings', 'view'
    UNION ALL SELECT 'Settings', 'edit'
    UNION ALL SELECT 'System Diagnostics', 'view'
    UNION ALL SELECT 'System Diagnostics', 'view_error_logs'
    UNION ALL SELECT 'System Diagnostics', 'view_system_diagnostics'
    UNION ALL SELECT 'User Accounts', 'view'
    UNION ALL SELECT 'User Accounts', 'manage_permissions'
) AS permission_row
WHERE role_row.`name` = 'IT Super Admin';

-- -----------------------------------------------------------------------------
-- SECTION 3: CHART OF ACCOUNTS (41 Verified Production Accounts)
-- -----------------------------------------------------------------------------
INSERT INTO `chart_of_accounts` (`id`, `account_code`, `account_name`, `account_type`, `report_group`, `normal_balance`, `parent_account_id`, `description`, `is_active`, `is_system`) VALUES
(1, '1000', 'Cash on Hand', 'Asset', 'Balance Sheet', 'Debit', NULL, 'Physical cash held by the resort', 1, 1),
(2, '1010', 'Bank Account', 'Asset', 'Balance Sheet', 'Debit', NULL, 'Resort bank balances', 1, 1),
(3, '1020', 'Card Clearing', 'Asset', 'Balance Sheet', 'Debit', NULL, 'Card collections awaiting settlement', 1, 1),
(4, '1030', 'Online and GCash Clearing', 'Asset', 'Balance Sheet', 'Debit', NULL, 'Online collections awaiting settlement', 1, 1),
(5, '1200', 'Inventory', 'Asset', 'Balance Sheet', 'Debit', NULL, 'Inventory asset account; confirm applicable accounting treatment', 1, 1),
(6, '2000', 'Accounts Payable', 'Liability', 'Balance Sheet', 'Credit', NULL, 'Amounts owed to suppliers', 1, 1),
(7, '2010', 'Credit Card Payable', 'Liability', 'Balance Sheet', 'Credit', NULL, 'Amounts owed through credit card payments', 1, 1),
(8, '3000', 'Opening Balances and Equity', 'Equity', 'Equity', 'Credit', NULL, 'Requires review before opening balances are entered', 1, 1),
(9, '4000', 'Food Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(10, '4010', 'Beverage Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(11, '4020', 'Room Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(12, '4030', 'Room Service Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(13, '4040', 'Pool F&B Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(14, '4050', 'Souvenir Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(15, '4060', 'Cafe Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(16, '4070', 'Entrance Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(17, '4080', 'Transportation Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(18, '4090', 'Tour Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(19, '4100', 'Event Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(20, '4190', 'Other Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(21, '5000', 'Food Supplies and Ingredients', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(22, '5010', 'Beverage Supplies', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(23, '5020', 'Room Supplies and Guest Amenities', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(24, '5030', 'Cafe Supplies', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(25, '5040', 'Souvenir Costs', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(26, '5050', 'Transportation and Tour Costs', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(27, '5060', 'Pool and Recreation Supplies', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(28, '5070', 'Event Supplies', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(29, '5090', 'Miscellaneous Direct Service Costs', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(30, '6000', 'Payroll', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(31, '6010', 'Electricity', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(32, '6020', 'Water', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(33, '6030', 'Internet and Communications', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(34, '6040', 'Fuel and Transportation', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(35, '6050', 'Repairs and Maintenance', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(36, '6060', 'Marketing and Advertising', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(37, '6070', 'Licenses and Taxes', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(38, '6080', 'Office and Administrative Supplies', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(39, '6090', 'Miscellaneous Operating Expense', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(40, '2020', 'Guest Deposits', 'Liability', '', 'Credit', NULL, 'Customer advance deposits, downpayments, and reservation prepayments awaiting accommodation service delivery', 1, 0),
(41, '2030', 'Goods Received Not Invoiced (GRNI)', 'Liability', 'Balance Sheet', 'Credit', NULL, 'Current liability for received goods and deliveries awaiting supplier billing invoice', 1, 1)
ON DUPLICATE KEY UPDATE `account_name`=VALUES(`account_name`), `account_type`=VALUES(`account_type`), `report_group`=VALUES(`report_group`), `normal_balance`=VALUES(`normal_balance`), `description`=VALUES(`description`), `is_active`=VALUES(`is_active`), `is_system`=VALUES(`is_system`);

INSERT INTO `chart_of_accounts`
  (`account_code`,`account_name`,`account_type`,`report_group`,`normal_balance`,`description`,`is_active`,`is_system`)
VALUES
  ('1001','Nata – Revolving Petty Cash','Asset','Balance Sheet','Debit','Revolving petty cash fund',1,0),
  ('1011','Cash in Bank – Security Bank','Asset','Balance Sheet','Debit','Security Bank bank account',1,0),
  ('1013','Cash in Bank – Maya','Asset','Balance Sheet','Debit','Maya e-wallet account',1,0),
  ('2001','Long-Term Loan','Liability','Balance Sheet','Credit','Long-term financing liability',1,0)
ON DUPLICATE KEY UPDATE
  `account_name`=VALUES(`account_name`),
  `account_type`=VALUES(`account_type`),
  `report_group`=VALUES(`report_group`),
  `normal_balance`=VALUES(`normal_balance`),
  `description`=VALUES(`description`),
  `is_active`=1;

-- -----------------------------------------------------------------------------
-- SECTION 4: ACCOUNTING CATEGORY MAPPINGS (67 Verified Category Mappings)
-- -----------------------------------------------------------------------------
INSERT INTO `accounting_category_mappings` (`id`, `module_name`, `transaction_category`, `account_role`, `account_id`, `description`, `is_active`) VALUES
(2, 'Collections', 'Beverage', 'REVENUE', 10, 'Includes corkage; retain a remark', 1),
(7, 'Collections', 'Cafe', 'REVENUE', 15, 'Cafe revenue', 1),
(8, 'Collections', 'Entrance', 'REVENUE', 16, 'Includes Pool + Lunch Package', 1),
(11, 'Collections', 'Event', 'REVENUE', 19, 'Event revenue', 1),
(1, 'Collections', 'Food', 'REVENUE', 9, 'Food collections', 1),
(61, 'Collections', 'Guest Deposit', 'LIABILITY', 40, 'Default Guest Deposits', 1),
(12, 'Collections', 'Others', 'REVENUE', 20, 'Requires a specific transaction title', 1),
(3, 'Collections', 'Pool F&B', 'REVENUE', 13, 'Includes pool towels; retain a remark', 1),
(4, 'Collections', 'Room', 'REVENUE', 11, 'Room revenue', 1),
(5, 'Collections', 'Room Service', 'REVENUE', 12, 'Includes Pool Bar Rental', 1),
(6, 'Collections', 'Souvenir', 'REVENUE', 14, 'Souvenir revenue', 1),
(10, 'Collections', 'Tour', 'REVENUE', 18, 'Tour and activity revenue', 1),
(9, 'Collections', 'Transpo', 'REVENUE', 17, 'Transportation revenue', 1),
(45, 'Collections Payment', 'Card', 'ASSET', 3, 'Default Card Clearing', 1),
(41, 'Collections Payment', 'Cash', 'ASSET', 1, 'Default Cash on Hand', 1),
(42, 'Collections Payment', 'Online', 'ASSET', 4, 'Default Online and GCash Clearing', 1),
(17, 'Expenses', 'Beverage Supplies', 'COS', 22, 'Beverage COS', 1),
(19, 'Expenses', 'Cafe Supplies', 'COS', 24, 'Cafe COS', 1),
(32, 'Expenses', 'Electricity', 'OPEX', 31, 'Operating expense - electricity', 1),
(23, 'Expenses', 'Event Supplies', 'COS', 28, 'Event COS', 1),
(16, 'Expenses', 'Food Supplies and Ingredients', 'COS', 21, 'Food COS', 1),
(35, 'Expenses', 'Fuel and Transportation', 'OPEX', 34, 'Fuel and transportation', 1),
(34, 'Expenses', 'Internet and Communications', 'OPEX', 33, 'Internet and communications', 1),
(38, 'Expenses', 'Licenses and Taxes', 'OPEX', 37, 'Licenses and taxes', 1),
(37, 'Expenses', 'Marketing and Advertising', 'OPEX', 36, 'Marketing and advertising', 1),
(24, 'Expenses', 'Miscellaneous Direct Service Cost', 'COS', 29, 'Miscellaneous direct service COS', 1),
(40, 'Expenses', 'Miscellaneous Operating Expense', 'OPEX', 39, 'Miscellaneous operating expense', 1),
(39, 'Expenses', 'Office and Administrative Supplies', 'OPEX', 38, 'Office and administrative supplies', 1),
(31, 'Expenses', 'Payroll', 'OPEX', 30, 'Operating expense - payroll', 1),
(22, 'Expenses', 'Pool and Recreation Supplies', 'COS', 27, 'Pool and recreation COS', 1),
(36, 'Expenses', 'Repairs and Maintenance', 'OPEX', 35, 'Repairs and maintenance', 1),
(18, 'Expenses', 'Room Supplies and Guest Amenities', 'COS', 23, 'Room COS', 1),
(20, 'Expenses', 'Souvenir Costs', 'COS', 25, 'Souvenir COS', 1),
(21, 'Expenses', 'Transportation and Tour Costs', 'COS', 26, 'Transportation and Tour COS', 1),
(33, 'Expenses', 'Water', 'OPEX', 32, 'Operating expense - water', 1),
(63, 'Expenses Payment', 'Bank Transfer', 'ASSET', 2, 'Default Bank Account', 1),
(43, 'Expenses Payment', 'Cash', 'ASSET', 1, 'Default Cash on Hand', 1),
(44, 'Expenses Payment', 'GCash', 'ASSET', 4, 'Default Online and GCash Clearing', 1),
(46, 'Guest Deposits', 'Advance Deposit', 'LIABILITY', 40, 'Liability credit for advance guest reservation downpayment', 1),
(47, 'Guest Deposits', 'Service Earned', 'REVENUE', 11, 'Revenue earned upon completion of guest accommodation service', 1),
(54, 'Guest Deposits Payment', 'Card', 'ASSET', 3, 'Card Clearing for guest deposit collection', 1),
(52, 'Guest Deposits Payment', 'Cash', 'ASSET', 1, 'Cash on Hand for guest deposit collection', 1),
(55, 'Guest Deposits Payment', 'GCash', 'ASSET', 4, 'Online & GCash Clearing for guest deposit collection', 1),
(56, 'Guest Deposits Payment', 'Online', 'ASSET', 4, 'Online & GCash Clearing for guest deposit collection', 1),
(68, 'Inventory Stock Out', 'Bar', 'COS', 22, 'Direct beverage expense from stock out', 1),
(72, 'Inventory Stock Out', 'Front Desk', 'OPEX', 38, 'Office supplies expense from stock out', 1),
(76, 'Inventory Stock Out', 'General Resort Operations', 'OPEX', 39, 'Default Miscellaneous Operating Expense', 1),
(69, 'Inventory Stock Out', 'Housekeeping', 'COS', 23, 'Room supplies and amenities expense from stock out', 1),
(74, 'Inventory Stock Out', 'Inventory Asset', 'ASSET', 5, 'Inventory asset credit upon stock out', 1),
(67, 'Inventory Stock Out', 'Kitchen', 'COS', 21, 'Direct food ingredients expense from stock out', 1),
(70, 'Inventory Stock Out', 'Maintenance', 'OPEX', 35, 'Repairs and maintenance expense from stock out', 1),
(73, 'Inventory Stock Out', 'Others', 'OPEX', 39, 'General operating expense from unassigned stock out', 1),
(71, 'Inventory Stock Out', 'Pool', 'COS', 27, 'Pool and recreation supplies expense from stock out', 1),
(75, 'Inventory Stock Out', 'Souvenirs', 'COS', 25, 'Default Souvenir Costs', 1),
(64, 'Purchases', 'Goods Receipt GRNI', 'LIABILITY', 41, 'Liability credit for valued goods received awaiting vendor invoice', 1),
(65, 'Purchases', 'GRNI Clearing', 'LIABILITY', 41, 'Liability debit clearing GRNI upon recording supplier invoice', 1),
(66, 'Purchases', 'Inventory Price Variance', 'ASSET', 5, 'Asset adjustment for variance between received cost and invoice amount', 1),
(50, 'Purchases', 'Inventory Recognition', 'ASSET', 5, 'Inventory asset debit recognized on supplier invoice', 1),
(49, 'Purchases', 'Supplier Invoice', 'LIABILITY', 6, 'Accounts payable liability recognized on supplier invoice', 1),
(58, 'Purchases Payment', 'Bank Transfer', 'ASSET', 2, 'Bank account used for paid receipt recording', 1),
(57, 'Purchases Payment', 'Cash', 'ASSET', 1, 'Cash on hand used for paid receipt recording', 1),
(59, 'Purchases Payment', 'Check', 'ASSET', 2, 'Bank Account for supplier check payments', 1),
(60, 'Purchases Payment', 'Online', 'ASSET', 4, 'Online clearing used for paid receipt recording', 1)
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=VALUES(`is_active`);

-- -----------------------------------------------------------------------------
-- SECTION 5: SECURITY SETTINGS & SYSTEM CONFIGURATION
-- -----------------------------------------------------------------------------
INSERT INTO `app_security_settings` (`setting_key`, `setting_value`) VALUES
('currency_symbol', '₱'),
('system_name', 'Katunggan Accounting Management System'),
('business_name', 'Katunggan Beach Resort'),
('business_address', ''),
('business_contact', ''),
('business_email', ''),
('currency_code', 'PHP'),
('date_format', 'm-d-Y'),
('time_zone', 'Asia/Manila'),
('default_landing_page', 'index.php'),
('default_accounting_period', 'Calendar'),
('inventory_costing_method', 'Weighted Average')
ON DUPLICATE KEY UPDATE `setting_value` = `setting_value`;


INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`) VALUES
('Collections','Rental Pool Bar','REVENUE',13,'Owner-required Rental Pool Bar mapping to Pool F&B',1),
('Collections','Tub','REVENUE',20,'Tub revenue posted to Other Revenue (4190)',1),
('Expenses','Tools and Equipment','OPEX',38,'Ordinary operating tools and equipment mapped to Office and Administrative Supplies',1),
('Expenses Payment','Credit Card','LIABILITY',7,'Credit Card Payable liability mapping',1),
('Expenses Payment','Check','ASSET',2,'Default bank account for expense check payments',1),
('Expenses Payment','Online','ASSET',4,'Default online clearing for expense payments',1),
('Expenses Payment','Other','ASSET',1,'Default cash account for other expense payments',1)
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=VALUES(`is_active`);

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Expenses Payment','Maya','ASSET',c.id,'Maya e-wallet expense payments',1
FROM `chart_of_accounts` c WHERE c.account_name LIKE 'Cash in Bank%Maya' AND c.account_name NOT LIKE '%Security Bank%'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Expenses Payment','Check Voucher - Security Bank','ASSET',c.id,'Security Bank check voucher payments',1
FROM `chart_of_accounts` c WHERE c.account_name LIKE 'Cash in Bank%Security Bank'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Expenses Payment','Check Voucher - Maya','ASSET',c.id,'Maya check voucher payments',1
FROM `chart_of_accounts` c WHERE c.account_name LIKE 'Cash in Bank%Maya' AND c.account_name NOT LIKE '%Security Bank%'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Collections Payment','Online','ASSET',c.id,'Maya receipt payments (existing Online collection source)',1
FROM `chart_of_accounts` c WHERE c.account_name LIKE 'Cash in Bank%Maya' AND c.account_name NOT LIKE '%Security Bank%'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Collections Payment','Bank Transfer','ASSET',c.id,'Security Bank receipt payments (existing Bank Transfer collection source)',1
FROM `chart_of_accounts` c WHERE c.account_name LIKE 'Cash in Bank%Security Bank'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Purchases Payment','Security Bank','ASSET',c.id,'Security Bank payments recorded on goods receipts',1
FROM `chart_of_accounts` c WHERE c.account_name='Cash in Bank – Security Bank' AND c.is_active=1
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Purchases Payment','Maya','ASSET',c.id,'Maya payments recorded on goods receipts',1
FROM `chart_of_accounts` c WHERE c.account_name='Cash in Bank – Maya' AND c.is_active=1
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT IGNORE INTO `inventory_categories` (`category_name`, `expense_category`, `is_active`) VALUES
('Food & Kitchen Ingredients', 'Food Supplies and Ingredients', 1),
('Beverage & Bar', 'Beverage Supplies', 1),
('Room Supplies & Linens', 'Room Supplies and Guest Amenities', 1),
('Guest Amenities', 'Room Supplies and Guest Amenities', 1),
('Maintenance & Cleaning', 'Miscellaneous Operating Expense', 1),
('Pool & Grounds', 'Pool and Recreation Supplies', 1),
('Souvenir', 'Souvenir Costs', 1);

SET FOREIGN_KEY_CHECKS = 1;

-- =============================================================================
-- END OF DOCUMENT 43 BASELINE SEED SQL
-- =============================================================================


