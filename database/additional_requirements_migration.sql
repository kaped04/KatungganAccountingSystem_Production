USE `katunggan_accounting_production`;

SET FOREIGN_KEY_CHECKS = 0;

DELETE FROM `app_role_permissions` WHERE `module_name`='Revolving Fund';
DROP TABLE IF EXISTS `revolving_fund_transactions`;

ALTER TABLE `app_role_permissions`
  MODIFY COLUMN `permission_name` enum(
    'view','add','edit','delete','export','submit','check','return','stock_in','stock_out',
    'receive_delivery','manage_users','manage_permissions','manage_accounts','manage_mappings',
    'post','reverse','record_payment','void','adjust_stock','view_audit_log',
    'approve_excess_delivery','approve_refund','reset_liza_password'
  ) NOT NULL;

ALTER TABLE `expenses`
  ADD COLUMN `voucher_type` enum('Standard','Cash Voucher','Check Voucher') NOT NULL DEFAULT 'Standard' AFTER `reference_number`,
  ADD COLUMN `bank_name` varchar(160) DEFAULT NULL AFTER `voucher_type`,
  ADD COLUMN `bank_account_number` varchar(80) DEFAULT NULL AFTER `bank_name`,
  ADD COLUMN `check_number` varchar(80) DEFAULT NULL AFTER `bank_account_number`;

ALTER TABLE `expenses`
  MODIFY COLUMN `payment_method`
  enum('Cash','Card','Online','Check','Credit Card','GCash','Bank Transfer') NOT NULL;

ALTER TABLE `expenses`
  ADD UNIQUE KEY `uq_expenses_voucher_reference` (`voucher_type`,`reference_number`),
  ADD UNIQUE KEY `uq_expenses_check_number` (`check_number`);

CREATE TABLE IF NOT EXISTS `revolving_fund_transactions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `transaction_date` date NOT NULL,
  `reference_number` varchar(50) NOT NULL,
  `transaction_type` enum('Debit','Credit') NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `description` varchar(500) NOT NULL,
  `offset_account_id` int(10) unsigned NOT NULL,
  `running_balance` decimal(14,2) NOT NULL DEFAULT 0.00,
  `status` enum('Recorded','Voided') NOT NULL DEFAULT 'Recorded',
  `journal_entry_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` varchar(100) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rf_reference` (`reference_number`),
  KEY `idx_rf_date_status` (`transaction_date`,`status`),
  KEY `fk_rf_offset_account` (`offset_account_id`),
  KEY `fk_rf_journal_entry` (`journal_entry_id`),
  CONSTRAINT `fk_rf_offset_account` FOREIGN KEY (`offset_account_id`) REFERENCES `chart_of_accounts` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_rf_journal_entry` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `app_user_permissions` (
  `user_id` int(10) unsigned NOT NULL,
  `module_name` varchar(80) NOT NULL,
  `permission_name` varchar(40) NOT NULL,
  PRIMARY KEY (`user_id`,`module_name`,`permission_name`),
  KEY `idx_user_permissions_module` (`module_name`,`permission_name`),
  CONSTRAINT `fk_app_user_permissions_user` FOREIGN KEY (`user_id`) REFERENCES `app_users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `chart_of_accounts`
  (`account_code`,`account_name`,`account_type`,`report_group`,`normal_balance`,`description`,`is_active`,`is_system`)
VALUES
  ('1011','Cash in Bank – Security Bank','Asset','Balance Sheet','Debit','Security Bank bank account',1,0),
  ('1001','Nata – Revolving Petty Cash','Asset','Balance Sheet','Debit','Revolving petty cash fund',1,0),
  ('2001','Long-Term Loan','Liability','Balance Sheet','Credit','Long-term financing liability',1,0)
ON DUPLICATE KEY UPDATE
  `account_name`=VALUES(`account_name`),
  `account_type`=VALUES(`account_type`),
  `report_group`=VALUES(`report_group`),
  `normal_balance`=VALUES(`normal_balance`),
  `is_active`=1;

SET FOREIGN_KEY_CHECKS = 1;
