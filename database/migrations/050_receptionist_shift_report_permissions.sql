-- Restore the role-based permissions needed to create and edit a user's own
-- Open Shift Reports. Submission remains a separate, explicitly assigned grant.
START TRANSACTION;

INSERT IGNORE INTO app_role_permissions (role_id, module_name, permission_name)
SELECT role_row.id, 'Daily Sales / Shift Summary', permission_set.permission_name
FROM app_roles AS role_row
CROSS JOIN (
    SELECT 'view' AS permission_name
    UNION ALL SELECT 'add'
    UNION ALL SELECT 'edit'
) AS permission_set
WHERE role_row.name = 'Receptionist';

COMMIT;
