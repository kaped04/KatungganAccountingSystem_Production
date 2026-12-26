-- Keep check-number uniqueness within the actual bank account and store Maya
-- transaction references independently from generated voucher references.
-- Existing expense rows are preserved; the new reference column starts NULL.
ALTER TABLE `expenses`
  ADD COLUMN `payment_reference_number` varchar(100) DEFAULT NULL AFTER `reference_number`,
  DROP INDEX `uq_expenses_check_number`,
  ADD UNIQUE KEY `uq_expenses_bank_check` (`bank_name`,`bank_account_number`,`check_number`),
  ADD UNIQUE KEY `uq_expenses_payment_reference` (`payment_method`,`payment_reference_number`);
