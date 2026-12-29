-- Allow the Encoder role to use the existing Inventory delete handler.
INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT id, 'Inventory', 'delete'
FROM app_roles
WHERE name = 'Encoder';

-- Custom per-user allowlists take precedence over role grants. Add the same
-- permission for Encoder accounts already using that existing permission mode.
INSERT IGNORE INTO app_user_permissions (user_id, module_name, permission_name)
SELECT user_account.id, 'Inventory', 'delete'
FROM app_users user_account
JOIN app_roles encoder_role ON encoder_role.id = user_account.role_id AND encoder_role.name = 'Encoder'
JOIN app_user_permission_modes permission_mode
    ON permission_mode.user_id = user_account.id AND permission_mode.mode = 'custom';
