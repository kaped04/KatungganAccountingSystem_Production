-- Inherit the same role-level Shift Reports permissions for Admin and Manager.
INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT admin_role.`id`, manager_permission.`module_name`, manager_permission.`permission_name`
FROM `app_roles` admin_role
JOIN `app_roles` manager_role ON LOWER(manager_role.`name`) = 'manager'
JOIN `app_role_permissions` manager_permission ON manager_permission.`role_id` = manager_role.`id`
WHERE LOWER(admin_role.`name`) = 'admin'
  AND manager_permission.`module_name` = 'Daily Sales / Shift Summary'
  AND manager_permission.`permission_name` IN ('submit', 'check', 'return');
