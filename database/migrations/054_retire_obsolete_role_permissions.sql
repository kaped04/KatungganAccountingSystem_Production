-- Remove retired permission assignments and make the active permission enum
-- match the permissions still supported by the application.
-- Run only after taking a database backup. This migration does not touch
-- operational, accounting, audit, user, role, or protected-account records.

DELETE FROM `app_role_permissions`
WHERE `module_name` IN ('Guest Deposits', 'Reports', 'Payroll')
   OR `permission_name` IN (
       'stock_in',
       'receive_delivery',
       'manage_accounts',
       'post',
       'adjust_stock',
       'manage_catalog',
       'approve_excess_delivery',
       'reset_liza_password'
   );

ALTER TABLE `app_role_permissions`
  MODIFY COLUMN `permission_name` ENUM(
    'view',
    'add',
    'edit',
    'delete',
    'export',
    'submit',
    'check',
    'return',
    'stock_out',
    'manage_users',
    'manage_permissions',
    'manage_mappings',
    'reverse',
    'record_payment',
    'void',
    'view_audit_log',
    'reset_password',
    'deactivate',
    'save_and_quit',
    'manage_maintenance',
    'manage_security_pin_recovery',
    'manage_backup_retention',
    'manage_backup_storage',
    'view_system_diagnostics',
    'view_error_logs'
  ) NOT NULL;
