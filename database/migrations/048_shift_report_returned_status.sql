-- Add a distinct persisted Returned state while retaining legacy status values.
ALTER TABLE `daily_sales_reports`
  MODIFY COLUMN `status` enum(
    'Open',
    'Submitted',
    'Submitted for Review',
    'Checked',
    'Cash Received',
    'Returned for Correction',
    'Returned'
  ) NOT NULL DEFAULT 'Open';

-- Normalize reports returned by the previous workflow without altering remarks or audit history.
UPDATE `daily_sales_reports`
SET `status` = 'Returned'
WHERE `status` = 'Returned for Correction'
   OR (`status` = 'Open' AND `remarks` LIKE '%[Returned by %');
