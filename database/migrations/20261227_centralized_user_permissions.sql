-- Centralized, database-backed role grants and per-user inheritance/overrides.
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

CREATE TABLE IF NOT EXISTS app_user_permission_modes (
    user_id int(10) unsigned NOT NULL,
    mode enum('inherit','custom') NOT NULL DEFAULT 'inherit',
    updated_by int(10) unsigned DEFAULT NULL,
    updated_at timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (user_id),
    KEY idx_user_permission_modes_updated_by (updated_by),
    CONSTRAINT fk_user_permission_modes_user
        FOREIGN KEY (user_id) REFERENCES app_users (id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_user_permission_modes_updated_by
        FOREIGN KEY (updated_by) REFERENCES app_users (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

START TRANSACTION;

-- Existing per-user grants are strict allowlists. Record that explicitly so
-- accounts with no grants inherit their role and empty custom allowlists remain valid.
INSERT IGNORE INTO app_user_permission_modes (user_id, mode)
SELECT u.id,
       CASE WHEN EXISTS (
           SELECT 1 FROM app_user_permissions up WHERE up.user_id = u.id
       ) THEN 'custom' ELSE 'inherit' END
FROM app_users u;

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT id, 'Inventory', 'manage_catalog'
FROM app_roles
WHERE name = 'Admin';

-- A Manager's own role receives the business capabilities assigned to Admin,
-- except for protected IT functions and user-account deletion/deactivation.
INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT manager_role.id, admin_permission.module_name, admin_permission.permission_name
FROM app_role_permissions admin_permission
JOIN app_roles admin_role ON admin_role.id = admin_permission.role_id AND admin_role.name = 'Admin'
JOIN app_roles manager_role ON manager_role.name = 'Manager'
WHERE admin_permission.module_name NOT IN (
          'IT Maintenance & Recovery Center',
          'System Diagnostics',
          'Database Backup & Restore'
      )
  AND admin_permission.permission_name NOT IN (
          'manage_maintenance',
          'manage_security_pin_recovery',
          'manage_backup_retention',
          'manage_backup_storage',
          'view_system_diagnostics',
          'view_error_logs',
          'reset_liza_password'
      )
  AND NOT (
      admin_permission.module_name = 'User Accounts'
      AND admin_permission.permission_name IN ('delete', 'deactivate')
  );

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT id, 'User Accounts', 'deactivate'
FROM app_roles
WHERE name = 'Admin';

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT roles.id, 'User Accounts', grant_list.permission_name
FROM app_roles roles
JOIN (
    SELECT 'view' AS permission_name
    UNION ALL SELECT 'add'
    UNION ALL SELECT 'edit'
    UNION ALL SELECT 'delete'
    UNION ALL SELECT 'manage_users'
    UNION ALL SELECT 'manage_permissions'
    UNION ALL SELECT 'reset_password'
    UNION ALL SELECT 'deactivate'
) grant_list
WHERE roles.name = 'Admin';

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT roles.id, 'User Accounts', grant_list.permission_name
FROM app_roles roles
JOIN (
    SELECT 'view' AS permission_name
    UNION ALL SELECT 'add'
    UNION ALL SELECT 'edit'
    UNION ALL SELECT 'manage_users'
    UNION ALL SELECT 'manage_permissions'
    UNION ALL SELECT 'reset_password'
) grant_list
WHERE roles.name = 'Manager';

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT id, 'Settings', 'save_and_quit'
FROM app_roles
WHERE name IN ('Admin', 'Manager');

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT it_role.id, admin_permission.module_name, admin_permission.permission_name
FROM app_role_permissions admin_permission
JOIN app_roles admin_role ON admin_role.id = admin_permission.role_id AND admin_role.name = 'Admin'
JOIN app_roles it_role ON it_role.name = 'IT Super Admin';

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT it_role.id, grant_list.module_name, grant_list.permission_name
FROM app_roles it_role
JOIN (
    SELECT 'IT Maintenance & Recovery Center' AS module_name, 'manage_maintenance' AS permission_name
    UNION ALL SELECT 'IT Maintenance & Recovery Center', 'manage_security_pin_recovery'
    UNION ALL SELECT 'System Diagnostics', 'view_system_diagnostics'
    UNION ALL SELECT 'System Diagnostics', 'view_error_logs'
    UNION ALL SELECT 'Database Backup & Restore', 'view'
    UNION ALL SELECT 'Database Backup & Restore', 'manage_backup_retention'
    UNION ALL SELECT 'Database Backup & Restore', 'manage_backup_storage'
) grant_list
WHERE it_role.name = 'IT Super Admin';

DELETE role_permission
FROM app_role_permissions role_permission
JOIN app_roles manager_role ON manager_role.id = role_permission.role_id
WHERE manager_role.name = 'Manager'
  AND (
      (role_permission.module_name = 'User Accounts' AND role_permission.permission_name IN ('delete', 'deactivate'))
      OR role_permission.module_name IN (
          'IT Maintenance & Recovery Center',
          'System Diagnostics',
          'Database Backup & Restore'
      )
      OR role_permission.permission_name IN (
          'manage_maintenance',
          'manage_security_pin_recovery',
          'manage_backup_retention',
          'manage_backup_storage',
          'view_system_diagnostics',
          'view_error_logs',
          'reset_liza_password'
      )
  );

-- Remove only the exact legacy Manager allowlist introduced by the previous
-- migration. Other pre-existing Manager custom grants remain untouched.
CREATE TEMPORARY TABLE tmp_legacy_manager_permission_users (
    user_id int(10) unsigned NOT NULL PRIMARY KEY
) ENGINE=Memory;

INSERT INTO tmp_legacy_manager_permission_users (user_id)
SELECT u.id
FROM app_users u
JOIN app_roles r ON r.id = u.role_id AND r.name = 'Manager'
WHERE (SELECT COUNT(*) FROM app_user_permissions up WHERE up.user_id = u.id) = 2
  AND EXISTS (
      SELECT 1 FROM app_user_permissions up
      WHERE up.user_id = u.id
        AND up.module_name = 'User Accounts'
        AND up.permission_name = 'view'
  )
  AND EXISTS (
      SELECT 1 FROM app_user_permissions up
      WHERE up.user_id = u.id
        AND up.module_name = 'User Accounts'
        AND up.permission_name = 'reset_password'
  );

UPDATE app_user_permission_modes permission_mode_row
JOIN tmp_legacy_manager_permission_users legacy ON legacy.user_id = permission_mode_row.user_id
SET permission_mode_row.mode = 'inherit', permission_mode_row.updated_by = NULL, permission_mode_row.updated_at = NOW();

DELETE up
FROM app_user_permissions up
JOIN tmp_legacy_manager_permission_users legacy ON legacy.user_id = up.user_id;

DROP TEMPORARY TABLE tmp_legacy_manager_permission_users;

-- Keep Kim's established account and credentials while applying the requested
-- Collections, Expenses, and Inventory scope to the existing user override.
DELETE FROM app_user_permissions
WHERE user_id = (SELECT id FROM app_users WHERE username = 'kim' LIMIT 1);

INSERT IGNORE INTO app_user_permissions (user_id, module_name, permission_name)
SELECT u.id, grant_list.module_name, grant_list.permission_name
FROM app_users u
JOIN (
    SELECT 'Collections & Revenue' AS module_name, 'view' AS permission_name
    UNION ALL SELECT 'Collections & Revenue', 'add'
    UNION ALL SELECT 'Collections & Revenue', 'edit'
    UNION ALL SELECT 'Daily Sales / Shift Summary', 'view'
    UNION ALL SELECT 'Daily Sales / Shift Summary', 'add'
    UNION ALL SELECT 'Daily Sales / Shift Summary', 'edit'
    UNION ALL SELECT 'Daily Sales / Shift Summary', 'submit'
    UNION ALL SELECT 'Expenses', 'view'
    UNION ALL SELECT 'Expenses', 'add'
    UNION ALL SELECT 'Expenses', 'edit'
    UNION ALL SELECT 'Inventory', 'view'
    UNION ALL SELECT 'Inventory', 'add'
    UNION ALL SELECT 'Inventory', 'edit'
    UNION ALL SELECT 'Inventory', 'export'
    UNION ALL SELECT 'Inventory', 'stock_in'
    UNION ALL SELECT 'Inventory', 'stock_out'
    UNION ALL SELECT 'Inventory', 'receive_delivery'
    UNION ALL SELECT 'Inventory', 'manage_catalog'
) grant_list
WHERE u.username = 'kim';

UPDATE app_user_permission_modes permission_mode_row
JOIN app_users u ON u.id = permission_mode_row.user_id AND u.username = 'kim'
SET permission_mode_row.mode = 'custom', permission_mode_row.updated_by = NULL, permission_mode_row.updated_at = NOW();

COMMIT;
