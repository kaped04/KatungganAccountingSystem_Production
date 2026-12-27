-- Normalize historical labels before storing only canonical shift statuses.
UPDATE `daily_sales_reports` report
JOIN `app_users` verifier ON verifier.`full_name` = report.`checked_by`
JOIN `app_roles` verifier_role ON verifier_role.`id` = verifier.`role_id`
SET report.`status` = 'Checked'
WHERE CAST(report.`status` AS CHAR) = 'Cash Received'
  AND verifier_role.`name` = 'Manager';

UPDATE `daily_sales_reports`
SET `status` = 'Submitted'
WHERE CAST(`status` AS CHAR) IN ('Cash Received', 'Submitted for Review');

ALTER TABLE `daily_sales_reports`
  MODIFY COLUMN `status` enum('Open','Submitted','Checked','Returned for Correction') NOT NULL DEFAULT 'Open';
