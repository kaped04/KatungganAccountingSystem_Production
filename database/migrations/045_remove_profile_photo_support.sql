-- Remove the unused account profile-photo column after the application no longer reads it.
-- This migration preserves app_users rows and all account fields other than the obsolete path.
SET @profile_photo_column_exists = (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'app_users'
      AND column_name = 'profile_photo_path'
);

SET @profile_photo_column_ddl = IF(
    @profile_photo_column_exists > 0,
    'ALTER TABLE `app_users` DROP COLUMN `profile_photo_path`',
    'SELECT 1'
);

PREPARE remove_profile_photo_column FROM @profile_photo_column_ddl;
EXECUTE remove_profile_photo_column;
DEALLOCATE PREPARE remove_profile_photo_column;
