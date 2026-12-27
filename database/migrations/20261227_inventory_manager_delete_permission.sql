-- Allow Managers to remove inventory items through the existing permission gate.
INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT id, 'Inventory', 'delete'
FROM app_roles
WHERE name = 'Manager';
