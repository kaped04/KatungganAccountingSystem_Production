-- Store Manager verification identity and time separately from cash receipt.
ALTER TABLE `daily_sales_reports`
  ADD COLUMN `verified_by_user_id` int(10) unsigned DEFAULT NULL AFTER `checked_by`,
  ADD COLUMN `verified_at` datetime DEFAULT NULL AFTER `verified_by_user_id`,
  ADD KEY `idx_daily_sales_verified_by` (`verified_by_user_id`),
  ADD CONSTRAINT `fk_daily_sales_verified_by`
    FOREIGN KEY (`verified_by_user_id`) REFERENCES `app_users` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE;

-- Backfill verification only where the old reviewer field identifies a Manager.
-- Cash receipt alone is deliberately not used as verification evidence.
UPDATE `daily_sales_reports` report
JOIN `app_users` verifier ON verifier.`full_name` = report.`checked_by`
JOIN `app_roles` role ON role.`id` = verifier.`role_id` AND role.`name` = 'Manager'
SET report.`verified_by_user_id` = verifier.`id`,
    report.`verified_at` = COALESCE(report.`cash_received_at`, report.`updated_at`, report.`created_at`),
    report.`status` = CASE WHEN CAST(report.`status` AS CHAR) = 'Cash Received' THEN 'Checked' ELSE report.`status` END
WHERE CAST(report.`status` AS CHAR) IN ('Checked', 'Cash Received');
