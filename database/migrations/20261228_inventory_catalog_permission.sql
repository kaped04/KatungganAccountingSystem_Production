-- Add a dedicated permission for editing inventory catalog fields.
-- Back up the target database before applying this migration.

ALTER TABLE app_role_permissions
    MODIFY COLUMN permission_name ENUM(
        'view','add','edit','delete','export','submit','check','return',
        'stock_in','stock_out','receive_delivery','manage_users','manage_permissions',
        'manage_accounts','manage_mappings','post','reverse','record_payment','void',
        'adjust_stock','manage_catalog','view_audit_log','approve_excess_delivery','approve_refund',
        'reset_liza_password','reset_password','deactivate','save_and_quit',
        'manage_maintenance','manage_security_pin_recovery','manage_backup_retention',
        'manage_backup_storage','view_system_diagnostics','view_error_logs'
    ) NOT NULL;

START TRANSACTION;

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT id, 'Inventory', 'manage_catalog'
FROM app_roles
WHERE name IN ('Admin', 'Manager', 'IT Super Admin');

INSERT IGNORE INTO app_user_permissions (user_id, module_name, permission_name)
SELECT id, 'Inventory', 'manage_catalog'
FROM app_users
WHERE username = 'kim';

COMMIT;
