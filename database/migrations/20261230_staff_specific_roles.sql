-- Create specific staff roles from the current per-user permission allowlists.
-- Existing per-user modes and grants are deliberately left unchanged.

START TRANSACTION;

INSERT INTO app_roles (name, is_system) VALUES
    ('Receptionist', 0),
    ('Encoder', 0),
    ('Pantry', 0)
ON DUPLICATE KEY UPDATE is_system = VALUES(is_system);

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT receptionist_role.id, user_permission.module_name, user_permission.permission_name
FROM app_users user_account
JOIN app_user_permission_modes permission_mode
    ON permission_mode.user_id = user_account.id AND permission_mode.mode = 'custom'
JOIN app_user_permissions user_permission ON user_permission.user_id = user_account.id
JOIN app_roles receptionist_role ON receptionist_role.name = 'Receptionist'
WHERE user_account.full_name = 'Anne'
  AND user_account.role_id = (SELECT id FROM app_roles WHERE name = 'Staff' LIMIT 1);

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT encoder_role.id, user_permission.module_name, user_permission.permission_name
FROM app_users user_account
JOIN app_user_permission_modes permission_mode
    ON permission_mode.user_id = user_account.id AND permission_mode.mode = 'custom'
JOIN app_user_permissions user_permission ON user_permission.user_id = user_account.id
JOIN app_roles encoder_role ON encoder_role.name = 'Encoder'
WHERE user_account.full_name = 'Kim'
  AND user_account.role_id = (SELECT id FROM app_roles WHERE name = 'Staff' LIMIT 1);

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT pantry_role.id, user_permission.module_name, user_permission.permission_name
FROM app_users user_account
JOIN app_user_permission_modes permission_mode
    ON permission_mode.user_id = user_account.id AND permission_mode.mode = 'custom'
JOIN app_user_permissions user_permission ON user_permission.user_id = user_account.id
JOIN app_roles pantry_role ON pantry_role.name = 'Pantry'
WHERE user_account.full_name = 'Jaryl'
  AND user_account.role_id = (SELECT id FROM app_roles WHERE name = 'Staff' LIMIT 1);

UPDATE app_users user_account
JOIN app_roles target_role ON target_role.name = 'Receptionist'
SET user_account.role_id = target_role.id
WHERE user_account.full_name = 'Anne'
  AND user_account.role_id = (SELECT id FROM app_roles WHERE name = 'Staff' LIMIT 1);

UPDATE app_users user_account
JOIN app_roles target_role ON target_role.name = 'Encoder'
SET user_account.role_id = target_role.id
WHERE user_account.full_name = 'Kim'
  AND user_account.role_id = (SELECT id FROM app_roles WHERE name = 'Staff' LIMIT 1);

UPDATE app_users user_account
JOIN app_roles target_role ON target_role.name = 'Pantry'
SET user_account.role_id = target_role.id
WHERE user_account.full_name = 'Jaryl'
  AND user_account.role_id = (SELECT id FROM app_roles WHERE name = 'Staff' LIMIT 1);

COMMIT;
