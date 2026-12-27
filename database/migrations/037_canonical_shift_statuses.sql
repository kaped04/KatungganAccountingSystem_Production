-- Normalize legacy workflow labels before removing them from the status enum.
-- Cash receipt data stays in its dedicated columns and is not changed here.
UPDATE `daily_sales_reports` report
SET report.`status` = CASE
  WHEN report.`verified_at` IS NOT NULL
   AND EXISTS (
     SELECT 1
     FROM `app_users` verifier
     JOIN `app_roles` verifier_role ON verifier_role.`id` = verifier.`role_id`
     WHERE verifier.`id` = report.`verified_by_user_id`
       AND verifier_role.`name` = 'Manager'
   )
  THEN 'Checked'
  ELSE 'Submitted'
END
WHERE report.`status` = 'Cash Received';

UPDATE `daily_sales_reports`
SET `status` = 'Submitted'
WHERE `status` = 'Submitted for Review';

ALTER TABLE `daily_sales_reports`
  MODIFY COLUMN `status` enum('Open','Submitted','Checked','Returned for Correction') NOT NULL DEFAULT 'Open';
