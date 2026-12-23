-- Store the date printed on a Cash Voucher separately from the expense transaction date.
-- Existing expense dates and records are preserved; the new field remains NULL for history.
ALTER TABLE `expenses`
  ADD COLUMN `voucher_date` date DEFAULT NULL AFTER `expense_date`;
