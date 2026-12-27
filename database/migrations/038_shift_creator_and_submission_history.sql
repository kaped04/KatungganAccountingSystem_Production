-- Persist report ownership and the latest submission time for workflow views.
ALTER TABLE `daily_sales_reports`
  ADD COLUMN `created_by_user_id` int(10) unsigned DEFAULT NULL AFTER `prepared_by`,
  ADD COLUMN `submitted_at` datetime DEFAULT NULL AFTER `created_by_user_id`,
  ADD KEY `idx_daily_sales_created_by` (`created_by_user_id`),
  ADD CONSTRAINT `fk_daily_sales_created_by`
    FOREIGN KEY (`created_by_user_id`) REFERENCES `app_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE;

UPDATE `daily_sales_reports` report
SET report.`created_by_user_id` = (
  SELECT u.`id`
  FROM `app_users` u
  WHERE u.`username` = report.`prepared_by`
     OR u.`full_name` = report.`prepared_by`
  ORDER BY (u.`username` = report.`prepared_by`) DESC, u.`id`
  LIMIT 1
)
WHERE report.`created_by_user_id` IS NULL;

UPDATE `daily_sales_reports` report
JOIN `app_users` verifier
  ON verifier.`full_name` = report.`checked_by`
  OR verifier.`username` = report.`checked_by`
JOIN `app_roles` verifier_role
  ON verifier_role.`id` = verifier.`role_id`
 AND verifier_role.`name` = 'Manager'
SET report.`verified_by_user_id` = COALESCE(report.`verified_by_user_id`, verifier.`id`),
    report.`verified_at` = COALESCE(
      report.`verified_at`,
      report.`cash_received_at`,
      report.`updated_at`,
      report.`created_at`
    )
WHERE report.`status` = 'Checked'
  AND (report.`verified_by_user_id` IS NULL OR report.`verified_at` IS NULL);

UPDATE `daily_sales_reports` report
SET report.`submitted_at` = (
  SELECT MAX(al.`created_at`)
  FROM `audit_log` al
  WHERE al.`entity` = 'daily_sales_reports'
    AND al.`record_id` = report.`id`
    AND al.`action` IN (
      'Submit Shift Report',
      'Resubmit Shift Report for Manager Review',
      'Submit Manager Shift for Finalization'
    )
)
WHERE report.`submitted_at` IS NULL
  AND report.`status` <> 'Open';

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT ar.`id`, granted_permission.`module_name`, granted_permission.`permission_name`
FROM `app_roles` ar
CROSS JOIN (
  SELECT 'Collections & Revenue' AS `module_name`, 'add' AS `permission_name`
  UNION ALL SELECT 'Collections & Revenue', 'edit'
  UNION ALL SELECT 'Daily Sales / Shift Summary', 'add'
  UNION ALL SELECT 'Daily Sales / Shift Summary', 'edit'
  UNION ALL SELECT 'Daily Sales / Shift Summary', 'submit'
) granted_permission
WHERE ar.`name` = 'Manager';
