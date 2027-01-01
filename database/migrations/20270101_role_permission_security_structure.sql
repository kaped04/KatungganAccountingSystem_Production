-- Align operational role scopes and retire individual permission overrides.
-- Existing app_user_permissions rows are deliberately preserved as history.
START TRANSACTION;

DELETE permission_row
FROM app_role_permissions AS permission_row
JOIN app_roles AS role_row ON role_row.id = permission_row.role_id
WHERE role_row.name = 'Receptionist'
  AND permission_row.module_name <> 'Collections & Revenue';

DELETE permission_row
FROM app_role_permissions AS permission_row
JOIN app_roles AS role_row ON role_row.id = permission_row.role_id
WHERE role_row.name = 'Encoder'
  AND permission_row.module_name NOT IN (
      'Collections & Revenue',
      'Purchase & Payables',
      'Expenses',
      'Inventory'
  );

DELETE permission_row
FROM app_role_permissions AS permission_row
JOIN app_roles AS role_row ON role_row.id = permission_row.role_id
WHERE role_row.name = 'Manager'
  AND permission_row.module_name = 'User Accounts'
  AND permission_row.permission_name IN ('delete', 'deactivate');

DELETE manager_permission
FROM app_role_permissions AS manager_permission
JOIN app_roles AS manager_role ON manager_role.id = manager_permission.role_id
JOIN app_roles AS admin_role ON admin_role.name = 'Admin'
LEFT JOIN app_role_permissions AS admin_permission
  ON admin_permission.role_id = admin_role.id
 AND admin_permission.module_name = manager_permission.module_name
 AND admin_permission.permission_name = manager_permission.permission_name
WHERE manager_role.name = 'Manager'
  AND admin_permission.role_id IS NULL;

DELETE permission_row
FROM app_role_permissions AS permission_row
JOIN app_roles AS role_row ON role_row.id = permission_row.role_id
WHERE permission_row.permission_name = 'manage_mappings'
  AND role_row.name <> 'IT Super Admin';

DELETE permission_row
FROM app_role_permissions AS permission_row
JOIN app_roles AS role_row ON role_row.id = permission_row.role_id
WHERE role_row.name = 'IT Super Admin'
  AND NOT (
      (permission_row.module_name = 'Audit Log' AND permission_row.permission_name IN ('view', 'export', 'view_audit_log'))
      OR (permission_row.module_name = 'Database Backup & Restore' AND permission_row.permission_name IN ('view', 'manage_backup_retention', 'manage_backup_storage'))
      OR (permission_row.module_name = 'General Ledger' AND permission_row.permission_name IN ('view', 'manage_mappings'))
      OR (permission_row.module_name = 'IT Maintenance & Recovery Center' AND permission_row.permission_name IN ('manage_maintenance', 'manage_security_pin_recovery'))
      OR (permission_row.module_name = 'Settings' AND permission_row.permission_name IN ('view', 'edit'))
      OR (permission_row.module_name = 'System Diagnostics' AND permission_row.permission_name IN ('view', 'view_error_logs', 'view_system_diagnostics'))
      OR (permission_row.module_name = 'User Accounts' AND permission_row.permission_name IN ('view', 'manage_permissions'))
  );

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT role_row.id, permission_set.module_name, permission_set.permission_name
FROM app_roles AS role_row
CROSS JOIN (
    SELECT 'Audit Log' AS module_name, 'view' AS permission_name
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
) AS permission_set
WHERE role_row.name = 'IT Super Admin';

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT role_row.id, 'Purchase & Payables', permission_set.permission_name
FROM app_roles AS role_row
CROSS JOIN (
    SELECT 'view' AS permission_name
    UNION ALL SELECT 'add'
    UNION ALL SELECT 'edit'
    UNION ALL SELECT 'export'
    UNION ALL SELECT 'receive_delivery'
) AS permission_set
WHERE role_row.name = 'Encoder';

UPDATE app_user_permission_modes
SET mode = 'inherit', updated_at = NOW()
WHERE mode = 'custom';

INSERT INTO audit_log (user_id, actor, action, entity, record_id, details, created_at)
VALUES (
    NULL,
    'Role permission security migration',
    'Role Permission Structure Updated',
    'app_role_permissions',
    NULL,
    JSON_OBJECT(
        'migration', '20270101_role_permission_security_structure',
        'receptionist_modules', JSON_ARRAY('Collections & Revenue'),
        'encoder_modules', JSON_ARRAY('Collections & Revenue', 'Purchase & Payables', 'Expenses', 'Inventory'),
        'encoder_purchase_actions', JSON_ARRAY('view', 'add', 'edit', 'export', 'receive_delivery'),
        'manager_role_grants', 'match Admin except User Accounts delete and deactivate',
        'manager_user_delete_and_deactivate', 'removed',
        'it_super_admin_scope', JSON_ARRAY('Audit Log', 'Database Backup & Restore', 'General Ledger mappings', 'IT Maintenance & Recovery Center', 'Settings', 'System Diagnostics', 'User Accounts permissions'),
        'manage_mappings', 'IT Super Admin only',
        'custom_modes', 'changed to inherit; app_user_permissions history preserved',
        'staff_role_and_assignments', 'preserved'
    ),
    NOW()
);

COMMIT;
