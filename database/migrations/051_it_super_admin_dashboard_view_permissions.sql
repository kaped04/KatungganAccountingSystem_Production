-- Give the existing IT Super Admin role the read permissions used by the
-- current Admin dashboard. No non-view actions or other roles are changed.
START TRANSACTION;

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT it_role.id, admin_permission.module_name, admin_permission.permission_name
FROM app_roles AS admin_role
JOIN app_role_permissions AS admin_permission
  ON admin_permission.role_id = admin_role.id
JOIN app_roles AS it_role
  ON it_role.name = 'IT Super Admin'
WHERE admin_role.name = 'Admin'
  AND admin_permission.permission_name = 'view'
  AND admin_permission.module_name IN (
      'Dashboard',
      'Collections & Revenue',
      'Expenses',
      'Financial Reports',
      'Inventory',
      'Purchase & Payables'
  );

COMMIT;
