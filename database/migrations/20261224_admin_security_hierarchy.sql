-- Production administration security migration.
-- Apply only after a verified backup and the isolated restore test.

ALTER TABLE app_role_permissions
    MODIFY permission_name ENUM(
        'view','add','edit','delete','export','submit','check','return',
        'stock_in','stock_out','receive_delivery','manage_users',
        'manage_permissions','manage_accounts','manage_mappings','post',
        'reverse','record_payment','void','adjust_stock','view_audit_log',
        'approve_excess_delivery','approve_refund','reset_liza_password',
        'reset_password'
    ) NOT NULL;

INSERT INTO app_roles (name, is_system)
VALUES ('IT Super Admin', 1)
ON DUPLICATE KEY UPDATE is_system = 1;

CREATE TABLE IF NOT EXISTS app_protected_accounts (
    user_id INT(10) UNSIGNED NOT NULL,
    account_type ENUM('it_super_admin','business_admin') NOT NULL,
    assigned_by INT(10) UNSIGNED DEFAULT NULL,
    assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    UNIQUE KEY uq_protected_account_type (account_type),
    CONSTRAINT fk_protected_account_user
        FOREIGN KEY (user_id) REFERENCES app_users (id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_protected_account_assigner
        FOREIGN KEY (assigned_by) REFERENCES app_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_user_security_pins (
    user_id INT(10) UNSIGNED NOT NULL,
    pin_hash VARCHAR(255) NOT NULL,
    must_change TINYINT(1) NOT NULL DEFAULT 1,
    failed_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    updated_by INT(10) UNSIGNED DEFAULT NULL,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_user_security_pin_user
        FOREIGN KEY (user_id) REFERENCES app_users (id)
        ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_user_security_pin_updater
        FOREIGN KEY (updated_by) REFERENCES app_users (id)
        ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE database_backups
    ADD COLUMN IF NOT EXISTS database_name VARCHAR(128) DEFAULT NULL AFTER file_name,
    ADD COLUMN IF NOT EXISTS sha256 CHAR(64) DEFAULT NULL AFTER file_size;

-- Tin retains the existing business-module permissions but receives only
-- view and PIN-protected password-reset capabilities for user management.
DELETE FROM app_role_permissions
WHERE role_id = (SELECT id FROM app_roles WHERE name = 'Manager' LIMIT 1)
  AND (
      permission_name IN ('manage_users', 'manage_permissions', 'view_audit_log')
      OR module_name IN ('Audit Log', 'Settings')
      OR module_name = 'User Accounts'
  );

INSERT INTO app_role_permissions (role_id, module_name, permission_name)
SELECT id, 'User Accounts', 'view'
FROM app_roles
WHERE name = 'Manager'
ON DUPLICATE KEY UPDATE permission_name = VALUES(permission_name);

INSERT INTO app_role_permissions (role_id, module_name, permission_name)
SELECT id, 'User Accounts', 'reset_password'
FROM app_roles
WHERE name = 'Manager'
ON DUPLICATE KEY UPDATE permission_name = VALUES(permission_name);

-- Protect Liza's existing business-administrator account without changing it.
INSERT INTO app_protected_accounts (user_id, account_type)
SELECT u.id, 'business_admin'
FROM app_users u
JOIN app_roles r ON r.id = u.role_id
WHERE u.username = 'lizamaniva627' AND r.name = 'Admin'
ON DUPLICATE KEY UPDATE account_type = VALUES(account_type);
