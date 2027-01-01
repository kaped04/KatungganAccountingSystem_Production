-- Grant the designated IT Super Admin role its existing full user-account
-- management scope while leaving protected-account checks in PHP enforced.
START TRANSACTION;

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT it_role.id, 'User Accounts', permission_set.permission_name
FROM app_roles AS it_role
CROSS JOIN (
    SELECT 'add' AS permission_name
    UNION ALL SELECT 'edit'
    UNION ALL SELECT 'delete'
    UNION ALL SELECT 'export'
    UNION ALL SELECT 'manage_users'
    UNION ALL SELECT 'reset_password'
    UNION ALL SELECT 'deactivate'
) AS permission_set
WHERE it_role.name = 'IT Super Admin';

COMMIT;
