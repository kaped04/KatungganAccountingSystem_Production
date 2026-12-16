-- Add department attribution and enforce receipt-number uniqueness per collection date.
-- Existing collections are preserved; resolve any same-day duplicate pairs before applying.
ALTER TABLE `collections`
  ADD COLUMN `department` varchar(100) DEFAULT NULL AFTER `transaction_date`,
  ADD UNIQUE KEY `uq_collections_date_control_number` (`transaction_date`, `control_number`);
