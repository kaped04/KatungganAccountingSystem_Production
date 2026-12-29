-- Check numbers are unique per bank across every recorded state, including
-- voided and cancelled rows. NULL check numbers on non-check payments remain
-- unaffected by MySQL's unique-index NULL behavior.
ALTER TABLE `expenses`
  DROP INDEX `uq_expenses_bank_check`,
  ADD UNIQUE KEY `uq_expenses_bank_check` (`bank_name`,`check_number`);
