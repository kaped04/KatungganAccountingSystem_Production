-- Track the latest password set/reset time. Existing rows remain NULL unless a
-- real timestamp can be read from audit_log at display time.
ALTER TABLE app_users
    ADD COLUMN password_changed_at DATETIME NULL DEFAULT NULL AFTER last_login;
