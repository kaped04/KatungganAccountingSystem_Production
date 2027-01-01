-- Katunggan Cove Resort Management & Accounting System
-- Fresh-install schema and baseline reference data for MariaDB/XAMPP.
-- Target database: katunggan_accounting_production
-- Import only into a new, empty database; never over an active installation.
-- Generated from production_schema.sql and production_baseline_seed.sql.
CREATE DATABASE IF NOT EXISTS `katunggan_accounting_production` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

USE `katunggan_accounting_production`;

SET FOREIGN_KEY_CHECKS = 0;

-- Table: accounting_category_mappings

CREATE TABLE `accounting_category_mappings` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `module_name` varchar(50) NOT NULL,
  `transaction_category` varchar(100) NOT NULL,
  `account_role` enum('REVENUE','COS','OPEX','ASSET','LIABILITY') NOT NULL,
  `account_id` int(10) unsigned NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_accounting_mapping` (`module_name`,`transaction_category`,`account_role`),
  KEY `fk_accounting_mapping_account` (`account_id`),
  CONSTRAINT `fk_accounting_mapping_account` FOREIGN KEY (`account_id`) REFERENCES `chart_of_accounts` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: app_notifications

CREATE TABLE `app_notifications` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `target_role` varchar(40) DEFAULT NULL,
  `target_user_id` int(10) unsigned DEFAULT NULL,
  `title` varchar(150) NOT NULL,
  `message` text NOT NULL,
  `link_url` varchar(255) NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `read_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_target_role` (`target_role`,`is_read`,`created_at`),
  KEY `idx_target_user` (`target_user_id`,`is_read`,`created_at`),
  KEY `idx_notification_read_retention` (`is_read`,`read_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: app_roles

CREATE TABLE `app_roles` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(40) NOT NULL,
  `is_system` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Table: app_role_permissions

CREATE TABLE `app_role_permissions` (
  `role_id` int(10) unsigned NOT NULL,
  `module_name` varchar(80) NOT NULL,
  `permission_name` enum('view','add','edit','delete','export','submit','check','return','stock_in','stock_out','receive_delivery','manage_users','manage_permissions','manage_accounts','manage_mappings','post','reverse','record_payment','void','adjust_stock','manage_catalog','view_audit_log','approve_excess_delivery','reset_liza_password','reset_password','deactivate','save_and_quit','manage_maintenance','manage_security_pin_recovery','manage_backup_retention','manage_backup_storage','view_system_diagnostics','view_error_logs') NOT NULL,
  PRIMARY KEY (`role_id`,`module_name`,`permission_name`),
  CONSTRAINT `fk_app_permissions_role` FOREIGN KEY (`role_id`) REFERENCES `app_roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Table: app_user_permissions

CREATE TABLE `app_user_permissions` (
  `user_id` int(10) unsigned NOT NULL,
  `module_name` varchar(80) NOT NULL,
  `permission_name` varchar(40) NOT NULL,
  PRIMARY KEY (`user_id`,`module_name`,`permission_name`),
  KEY `idx_user_permissions_module` (`module_name`,`permission_name`),
  CONSTRAINT `fk_app_user_permissions_user` FOREIGN KEY (`user_id`) REFERENCES `app_users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Table: app_user_permission_modes

CREATE TABLE `app_user_permission_modes` (
  `user_id` int(10) unsigned NOT NULL,
  `mode` enum('inherit','custom') NOT NULL DEFAULT 'inherit',
  `updated_by` int(10) unsigned DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`),
  KEY `idx_user_permission_modes_updated_by` (`updated_by`),
  CONSTRAINT `fk_user_permission_modes_user` FOREIGN KEY (`user_id`) REFERENCES `app_users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_user_permission_modes_updated_by` FOREIGN KEY (`updated_by`) REFERENCES `app_users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Table: app_security_settings

CREATE TABLE `app_security_settings` (
  `setting_key` varchar(40) NOT NULL,
  `setting_value` varchar(255) NOT NULL,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Table: app_login_rate_limits

CREATE TABLE `app_login_rate_limits` (
  `scope` enum('ip','username') NOT NULL,
  `identifier_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `failed_attempts` smallint unsigned NOT NULL DEFAULT 0,
  `window_started_at` datetime NOT NULL,
  `locked_until` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`scope`,`identifier_hash`),
  KEY `idx_app_login_rate_limits_expiry` (`locked_until`),
  KEY `idx_app_login_rate_limits_window` (`window_started_at`),
  KEY `idx_app_login_rate_limits_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: app_users

CREATE TABLE `app_users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `full_name` varchar(160) NOT NULL,
  `username` varchar(80) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role_id` int(10) unsigned NOT NULL,
  `status` enum('Active','Inactive') NOT NULL DEFAULT 'Active',
  `failed_login_attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `last_login` datetime DEFAULT NULL,
  `password_changed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  KEY `fk_app_users_role` (`role_id`),
  CONSTRAINT `fk_app_users_role` FOREIGN KEY (`role_id`) REFERENCES `app_roles` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Table: app_protected_accounts

CREATE TABLE `app_protected_accounts` (
  `user_id` int(10) unsigned NOT NULL,
  `account_type` enum('it_super_admin','business_admin') NOT NULL,
  `assigned_by` int(10) unsigned DEFAULT NULL,
  `assigned_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `uq_protected_account_type` (`account_type`),
  CONSTRAINT `fk_protected_account_user` FOREIGN KEY (`user_id`) REFERENCES `app_users` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_protected_account_assigner` FOREIGN KEY (`assigned_by`) REFERENCES `app_users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: app_user_security_pins

CREATE TABLE `app_user_security_pins` (
  `user_id` int(10) unsigned NOT NULL,
  `pin_hash` varchar(255) NOT NULL,
  `must_change` tinyint(1) NOT NULL DEFAULT 1,
  `failed_attempts` smallint unsigned NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `updated_by` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  CONSTRAINT `fk_user_security_pin_user` FOREIGN KEY (`user_id`) REFERENCES `app_users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_user_security_pin_updater` FOREIGN KEY (`updated_by`) REFERENCES `app_users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: audit_log

CREATE TABLE `audit_log` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned DEFAULT NULL,
  `actor` varchar(100) DEFAULT NULL,
  `action` varchar(80) NOT NULL,
  `entity` varchar(80) NOT NULL,
  `record_id` bigint(20) unsigned DEFAULT NULL,
  `details` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`details`)),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_audit_entity_record` (`entity`,`record_id`),
  KEY `idx_audit_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: chart_of_accounts

CREATE TABLE `chart_of_accounts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `account_code` varchar(20) NOT NULL,
  `account_name` varchar(150) NOT NULL,
  `account_type` enum('Asset','Liability','Equity','Revenue','Expense') NOT NULL,
  `report_group` enum('Balance Sheet','Revenue','COS','OPEX','Equity') NOT NULL,
  `normal_balance` enum('Debit','Credit') NOT NULL,
  `parent_account_id` int(10) unsigned DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `visibility_scope` enum('all','it_super_admin_only') NOT NULL DEFAULT 'all',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_coa_account_code` (`account_code`),
  KEY `idx_coa_type` (`account_type`),
  KEY `idx_coa_report_group` (`report_group`),
  KEY `idx_coa_parent` (`parent_account_id`),
  CONSTRAINT `fk_coa_parent` FOREIGN KEY (`parent_account_id`) REFERENCES `chart_of_accounts` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: collections

CREATE TABLE `collections` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `daily_sales_report_id` int(10) unsigned DEFAULT NULL,
  `transaction_date` date NOT NULL,
  `department` varchar(100) DEFAULT NULL,
  `control_number` varchar(50) NOT NULL,
  `batch_reference` varchar(64) DEFAULT NULL,
  `revenue_category` varchar(50) NOT NULL,
  `room_transaction_type` enum('Room Payment','Guest Deposit') DEFAULT NULL,
  `amount` decimal(12,2) NOT NULL,
  `cash_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `card_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `online_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `payment_method` enum('Cash','Card','Online','Multiple') NOT NULL,
  `remarks` text DEFAULT NULL,
  `status` enum('Posted','Cancelled') NOT NULL DEFAULT 'Posted',
  `entered_by` varchar(50) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `other_revenue_description` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_collections_daily_sales_report_id` (`daily_sales_report_id`),
  KEY `idx_col_room_trans_type` (`room_transaction_type`),
  KEY `idx_collections_batch_ref` (`batch_reference`),
  CONSTRAINT `fk_collections_daily_sales_reports` FOREIGN KEY (`daily_sales_report_id`) REFERENCES `daily_sales_reports` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: collection_revenue_items

CREATE TABLE `collection_revenue_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `report_id` int(10) unsigned DEFAULT NULL,
  `collection_id` int(10) unsigned NOT NULL,
  `transaction_date` date NOT NULL,
  `control_number` varchar(50) DEFAULT NULL,
  `control_number_key` varchar(50) GENERATED ALWAYS AS (upper(trim(`control_number`))) STORED,
  `category` varchar(50) NOT NULL,
  `other_description` varchar(255) DEFAULT NULL,
  `amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_cri_collection_id` (`collection_id`),
  KEY `idx_cri_report_id` (`report_id`),
  KEY `idx_cri_control_number` (`control_number`),
  KEY `idx_cri_category` (`category`),
  CONSTRAINT `fk_cri_collections` FOREIGN KEY (`collection_id`) REFERENCES `collections` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cri_daily_sales_reports` FOREIGN KEY (`report_id`) REFERENCES `daily_sales_reports` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: collection_revenue_item_payments

CREATE TABLE `collection_revenue_item_payments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `revenue_item_id` int(10) unsigned NOT NULL,
  `payment_method` enum('Cash','Card','Online') NOT NULL,
  `amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_revenue_item_payment` (`revenue_item_id`,`payment_method`),
  KEY `idx_revenue_item_payment_method` (`payment_method`),
  CONSTRAINT `fk_revenue_item_payment_item` FOREIGN KEY (`revenue_item_id`) REFERENCES `collection_revenue_items` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: daily_sales_reports

CREATE TABLE `daily_sales_reports` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `business_date` date NOT NULL,
  `shift` enum('Opening','Closing') NOT NULL,
  `prepared_by` varchar(100) DEFAULT NULL,
  `created_by_user_id` int(10) unsigned DEFAULT NULL,
  `submitted_at` datetime DEFAULT NULL,
  `checked_by` varchar(100) DEFAULT NULL,
  `verified_by_user_id` int(10) unsigned DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `cash_received_by` varchar(100) DEFAULT NULL,
  `cash_received_at` datetime DEFAULT NULL,
  `cash_handover_amount` decimal(12,2) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `status` enum('Open','Submitted','Submitted for Review','Checked','Cash Received','Returned for Correction','Returned') NOT NULL DEFAULT 'Open',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_business_date_shift` (`business_date`,`shift`),
  KEY `idx_daily_sales_created_by` (`created_by_user_id`),
  KEY `idx_daily_sales_verified_by` (`verified_by_user_id`),
  CONSTRAINT `fk_daily_sales_created_by` FOREIGN KEY (`created_by_user_id`) REFERENCES `app_users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_daily_sales_verified_by` FOREIGN KEY (`verified_by_user_id`) REFERENCES `app_users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Table: database_backups

CREATE TABLE `database_backups` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `backup_type` enum('Manual','Automatic','Pre-Restore') NOT NULL DEFAULT 'Manual',
  `file_name` varchar(255) NOT NULL,
  `database_name` varchar(128) DEFAULT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size` bigint(20) unsigned NOT NULL DEFAULT 0,
  `sha256` char(64) DEFAULT NULL,
  `status` enum('Successful','Failed') NOT NULL DEFAULT 'Successful',
  `error_details` text DEFAULT NULL,
  `tables_count` int(10) unsigned NOT NULL DEFAULT 0,
  `records_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_by` varchar(100) NOT NULL DEFAULT 'Admin',
  `created_at` datetime NOT NULL,
  `verified_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_status_created` (`status`,`created_at`),
  KEY `idx_backup_type` (`backup_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: expenses

CREATE TABLE `expenses` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `submission_token` char(64) NOT NULL,
  `expense_date` date NOT NULL,
  `voucher_date` date DEFAULT NULL,
  `classification` enum('OPEX','COS') NOT NULL,
  `category` varchar(100) NOT NULL,
  `payee` varchar(160) DEFAULT NULL,
  `amount` decimal(12,2) NOT NULL,
  `payment_method` enum('Cash','Card','Online','Check','Credit Card','GCash','Bank Transfer','Maya') NOT NULL,
  `reference_number` varchar(100) DEFAULT NULL,
  `payment_reference_number` varchar(100) DEFAULT NULL,
  `voucher_type` enum('Standard','Cash Voucher','Check Voucher') NOT NULL DEFAULT 'Standard',
  `bank_name` varchar(160) DEFAULT NULL,
  `bank_account_number` varchar(80) DEFAULT NULL,
  `check_number` varchar(80) DEFAULT NULL,
  `description` text NOT NULL,
  `remarks` text DEFAULT NULL,
  `status` enum('Recorded','Voided') NOT NULL DEFAULT 'Recorded',
  `void_reason` text DEFAULT NULL,
  `voided_by` varchar(100) DEFAULT NULL,
  `voided_at` datetime DEFAULT NULL,
  `created_by` varchar(100) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_expenses_submission_token` (`submission_token`),
  UNIQUE KEY `uq_expenses_voucher_reference` (`voucher_type`,`reference_number`),
  UNIQUE KEY `uq_expenses_bank_check` (`bank_name`,`check_number`),
  UNIQUE KEY `uq_expenses_payment_reference` (`payment_method`,`payment_reference_number`),
  KEY `idx_expenses_date_status` (`expense_date`,`status`),
  KEY `idx_expenses_class_category` (`classification`,`category`),
  KEY `idx_expenses_payee` (`payee`),
  KEY `idx_expenses_reference` (`reference_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: grni_resolutions

CREATE TABLE `grni_resolutions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `stock_receipt_id` int(10) unsigned NOT NULL,
  `stock_receipt_item_id` int(10) unsigned DEFAULT NULL,
  `resolution_type` enum('Direct Cash Settlement','Write-Off','Supplier Credit Adjustment','Other') NOT NULL,
  `resolution_date` date NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `offset_account_id` int(10) unsigned NOT NULL,
  `justification` text NOT NULL,
  `resolved_by` varchar(100) NOT NULL,
  `resolution_reference` varchar(40) DEFAULT NULL,
  `journal_entry_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_grni_res_receipt` (`stock_receipt_id`),
  KEY `idx_grni_res_item` (`stock_receipt_item_id`),
  KEY `idx_grni_res_account` (`offset_account_id`),
  UNIQUE KEY `uq_grni_resolution_reference` (`resolution_reference`),
  CONSTRAINT `fk_grni_res_account` FOREIGN KEY (`offset_account_id`) REFERENCES `chart_of_accounts` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_grni_res_receipt` FOREIGN KEY (`stock_receipt_id`) REFERENCES `stock_receipts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: guest_deposits

CREATE TABLE `guest_deposits` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `collection_id` int(10) unsigned DEFAULT NULL,
  `deposit_number` varchar(50) NOT NULL,
  `booking_reference` varchar(100) NOT NULL,
  `guest_name` varchar(180) NOT NULL,
  `guest_contact` varchar(100) DEFAULT NULL,
  `guest_email` varchar(150) DEFAULT NULL,
  `accommodation_details` varchar(255) NOT NULL,
  `check_in_date` date NOT NULL,
  `check_out_date` date NOT NULL,
  `reservation_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `required_downpayment` decimal(14,2) NOT NULL DEFAULT 0.00,
  `amount_received` decimal(14,2) NOT NULL DEFAULT 0.00,
  `payment_date` date NOT NULL,
  `payment_method` enum('Cash','Card','GCash','Online','Check','Other') NOT NULL DEFAULT 'Cash',
  `payment_reference` varchar(100) DEFAULT NULL,
  `status` varchar(40) NOT NULL DEFAULT 'Active Deposit',
  `is_non_refundable` tinyint(1) NOT NULL DEFAULT 1,
  `retained_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `cancellation_date` date DEFAULT NULL,
  `cancelled_by` varchar(100) DEFAULT NULL,
  `cancellation_reason` text DEFAULT NULL,
  `cancellation_revenue_confirmed` tinyint(1) NOT NULL DEFAULT 0,
  `service_earned_date` date DEFAULT NULL,
  `service_earned_by` varchar(100) DEFAULT NULL,
  `recorded_by` varchar(100) NOT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `deposit_number` (`deposit_number`),
  KEY `idx_gd_status` (`status`),
  KEY `idx_gd_booking_ref` (`booking_reference`),
  KEY `idx_gd_dates` (`check_in_date`,`check_out_date`),
  KEY `idx_gd_guest_name` (`guest_name`),
  KEY `idx_gd_collection_id` (`collection_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: inventory_corrections

CREATE TABLE `inventory_corrections` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `correction_code` varchar(40) NOT NULL,
  `inventory_item_id` int(10) unsigned NOT NULL,
  `original_movement_id` int(10) unsigned DEFAULT NULL,
  `correction_type` enum('Add Stock','Deduct Stock') NOT NULL,
  `quantity` decimal(14,3) NOT NULL,
  `reason` varchar(255) NOT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `submitted_by` varchar(100) NOT NULL,
  `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `processed_by` varchar(100) DEFAULT NULL,
  `processed_at` datetime DEFAULT NULL,
  `processing_notes` varchar(255) DEFAULT NULL,
  `resulting_movement_id` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_inv_correction_code` (`correction_code`),
  KEY `idx_inv_corr_item` (`inventory_item_id`),
  KEY `idx_inv_corr_status` (`status`),
  KEY `idx_inv_corr_orig_mov` (`original_movement_id`),
  KEY `fk_inv_corr_res_mov` (`resulting_movement_id`),
  CONSTRAINT `fk_inv_corr_item` FOREIGN KEY (`inventory_item_id`) REFERENCES `inventory_items` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_inv_corr_orig_mov` FOREIGN KEY (`original_movement_id`) REFERENCES `stock_movements` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_inv_corr_res_mov` FOREIGN KEY (`resulting_movement_id`) REFERENCES `stock_movements` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: inventory_items

CREATE TABLE `inventory_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `item_code` varchar(60) DEFAULT NULL,
  `name` varchar(180) NOT NULL,
  `category` varchar(100) DEFAULT NULL,
  `unit` varchar(40) NOT NULL,
  `reorder_level` decimal(14,3) NOT NULL DEFAULT 0.000,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `remarks` text DEFAULT NULL,
  `last_purchased_date` date DEFAULT NULL,
  `last_purchased_supplier` varchar(180) DEFAULT NULL,
  `last_purchased_cost` decimal(14,2) DEFAULT NULL,
  `weighted_average_cost` decimal(14,2) NOT NULL DEFAULT 0.00,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_inventory_code` (`item_code`),
  KEY `idx_inventory_name` (`name`),
  KEY `idx_inventory_category` (`category`),
  KEY `idx_inventory_active` (`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: inventory_categories

CREATE TABLE `inventory_categories` (
  `category_name` varchar(100) NOT NULL,
  `expense_category` varchar(100) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`category_name`),
  KEY `idx_inventory_categories_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: journal_entries

CREATE TABLE `journal_entries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `entry_number` varchar(50) NOT NULL,
  `entry_date` date NOT NULL,
  `description` varchar(500) NOT NULL,
  `source_module` varchar(60) DEFAULT NULL,
  `source_table` varchar(80) DEFAULT NULL,
  `source_id` bigint(20) unsigned DEFAULT NULL,
  `source_key` varchar(191) DEFAULT NULL,
  `status` enum('Draft','Posted','Cancelled') NOT NULL DEFAULT 'Draft',
  `reversal_of_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` varchar(100) DEFAULT NULL,
  `posted_by` varchar(100) DEFAULT NULL,
  `posted_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_journal_entry_number` (`entry_number`),
  UNIQUE KEY `uq_journal_source_key` (`source_key`),
  UNIQUE KEY `uq_journal_reversal` (`reversal_of_id`),
  KEY `idx_journal_entry_date` (`entry_date`),
  KEY `idx_journal_status_date` (`status`,`entry_date`),
  KEY `idx_journal_source` (`source_module`,`source_table`,`source_id`),
  CONSTRAINT `fk_journal_reversal` FOREIGN KEY (`reversal_of_id`) REFERENCES `journal_entries` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: journal_entry_lines

CREATE TABLE `journal_entry_lines` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `journal_entry_id` bigint(20) unsigned NOT NULL,
  `account_id` int(10) unsigned NOT NULL,
  `line_description` varchar(255) DEFAULT NULL,
  `debit_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `credit_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_journal_lines_entry` (`journal_entry_id`),
  KEY `idx_journal_lines_account` (`account_id`),
  CONSTRAINT `fk_journal_lines_account` FOREIGN KEY (`account_id`) REFERENCES `chart_of_accounts` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_journal_lines_entry` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `chk_journal_line_amounts` CHECK (`debit_amount` >= 0 and `credit_amount` >= 0 and (`debit_amount` <= 0 or `credit_amount` <= 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: purchase_orders

CREATE TABLE `purchase_orders` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `po_number` varchar(40) NOT NULL,
  `supplier_name` varchar(180) DEFAULT NULL,
  `order_date` date NOT NULL,
  `expected_delivery_date` date DEFAULT NULL,
  `status` varchar(40) NOT NULL DEFAULT 'Pending',
  `remarks` text DEFAULT NULL,
  `rejection_reason` varchar(255) DEFAULT NULL,
  `created_by` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_po_number` (`po_number`),
  KEY `idx_po_order_date` (`order_date`),
  KEY `idx_po_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: purchase_order_items

CREATE TABLE `purchase_order_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `purchase_order_id` int(10) unsigned NOT NULL,
  `inventory_item_id` int(10) unsigned NOT NULL,
  `quantity_ordered` decimal(14,3) DEFAULT NULL,
  `unit_cost` decimal(14,2) DEFAULT NULL,
  `line_total` decimal(14,2) DEFAULT NULL,
  `quantity_received` decimal(14,3) NOT NULL DEFAULT 0.000,
  `quantity_cancelled` decimal(14,3) NOT NULL DEFAULT 0.000,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_poi_po` (`purchase_order_id`),
  KEY `idx_poi_item` (`inventory_item_id`),
  CONSTRAINT `fk_poi_item` FOREIGN KEY (`inventory_item_id`) REFERENCES `inventory_items` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_poi_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: stock_movements

CREATE TABLE `stock_movements` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `inventory_item_id` int(10) unsigned NOT NULL,
  `movement_type` varchar(50) NOT NULL,
  `quantity_added` decimal(14,3) NOT NULL DEFAULT 0.000,
  `quantity_removed` decimal(14,3) NOT NULL DEFAULT 0.000,
  `previous_balance` decimal(14,3) DEFAULT NULL,
  `resulting_balance` decimal(14,3) DEFAULT NULL,
  `unit_cost` decimal(14,2) DEFAULT NULL,
  `total_cost` decimal(14,2) DEFAULT NULL,
  `gl_status` enum('Not Applicable','Pending Classification','Posted','Exempt') NOT NULL DEFAULT 'Not Applicable',
  `expense_account_id` int(10) unsigned DEFAULT NULL,
  `resolution_reference` varchar(40) DEFAULT NULL,
  `journal_entry_id` bigint(20) unsigned DEFAULT NULL,
  `movement_date` datetime NOT NULL DEFAULT current_timestamp(),
  `reason` varchar(255) NOT NULL,
  `department` varchar(100) DEFAULT NULL,
  `reference_no` varchar(100) DEFAULT NULL,
  `purchase_order_id` int(10) unsigned DEFAULT NULL,
  `receipt_id` int(10) unsigned DEFAULT NULL,
  `created_by` varchar(100) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_movement_item_date` (`inventory_item_id`,`movement_date`),
  KEY `idx_movement_receipt` (`receipt_id`),
  KEY `idx_movement_po` (`purchase_order_id`),
  KEY `idx_movement_type` (`movement_type`),
  CONSTRAINT `fk_movement_item` FOREIGN KEY (`inventory_item_id`) REFERENCES `inventory_items` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_movement_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_movement_receipt` FOREIGN KEY (`receipt_id`) REFERENCES `stock_receipts` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: stock_receipts

CREATE TABLE `stock_receipts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `receipt_reference` varchar(50) NOT NULL,
  `purchase_order_id` int(10) unsigned DEFAULT NULL,
  `is_direct_purchase` tinyint(1) NOT NULL DEFAULT 0,
  `supplier_name` varchar(180) DEFAULT NULL,
  `total_receipt_cost` decimal(14,2) DEFAULT NULL,
  `cost_status` enum('Valued','Estimated','Awaiting Cost') NOT NULL DEFAULT 'Valued',
  `invoice_number` varchar(100) DEFAULT NULL,
  `invoice_date` date DEFAULT NULL,
  `invoice_attachment` varchar(255) DEFAULT NULL,
  `grni_status` enum('Unbilled','Partially Invoiced','Invoiced','Written Off') NOT NULL DEFAULT 'Unbilled',
  `payment_status` enum('Paid','Unpaid') DEFAULT NULL,
  `payment_method` varchar(50) DEFAULT NULL,
  `payment_account_id` int(10) unsigned DEFAULT NULL,
  `payment_reference` varchar(100) DEFAULT NULL,
  `payment_receipt_attachment` varchar(255) DEFAULT NULL,
  `amount_paid` decimal(14,2) NOT NULL DEFAULT 0.00,
  `resolution_reference` varchar(40) DEFAULT NULL,
  `journal_entry_id` bigint(20) unsigned DEFAULT NULL,
  `receipt_date` datetime NOT NULL DEFAULT current_timestamp(),
  `received_by` varchar(100) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `has_excess` tinyint(1) NOT NULL DEFAULT 0,
  `approval_status` varchar(40) NOT NULL DEFAULT 'Received',
  `excess_approved_by` varchar(100) DEFAULT NULL,
  `excess_approved_at` datetime DEFAULT NULL,
  `excess_approval_reason` varchar(255) DEFAULT NULL,
  `receipt_key` char(64) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_receipt_reference` (`receipt_reference`),
  UNIQUE KEY `uq_receipt_key` (`receipt_key`),
  KEY `idx_receipt_po` (`purchase_order_id`),
  KEY `idx_receipt_date` (`receipt_date`),
  KEY `idx_receipt_approval_status` (`approval_status`),
  KEY `idx_receipt_payment_account` (`payment_account_id`),
  CONSTRAINT `fk_receipt_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_receipt_payment_account` FOREIGN KEY (`payment_account_id`) REFERENCES `chart_of_accounts` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: stock_receipt_items

CREATE TABLE `stock_receipt_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `receipt_id` int(10) unsigned NOT NULL,
  `purchase_order_item_id` int(10) unsigned DEFAULT NULL,
  `inventory_item_id` int(10) unsigned NOT NULL,
  `supplier_name` varchar(180) DEFAULT NULL,
  `quantity_delivered` decimal(14,3) NOT NULL DEFAULT 0.000,
  `quantity_accepted` decimal(14,3) NOT NULL DEFAULT 0.000,
  `quantity_rejected` decimal(14,3) NOT NULL DEFAULT 0.000,
  `quantity_excess` decimal(14,3) NOT NULL DEFAULT 0.000,
  `quantity_pending_approval` decimal(14,3) NOT NULL DEFAULT 0.000,
  `approval_status` enum('Approved','Pending','Rejected') NOT NULL DEFAULT 'Approved',
  `rejection_reason` varchar(255) DEFAULT NULL,
  `excess_reason` varchar(100) DEFAULT NULL,
  `item_remarks` varchar(255) DEFAULT NULL,
  `quantity_received` decimal(14,3) NOT NULL,
  `unit_cost` decimal(14,2) DEFAULT NULL,
  `total_cost` decimal(14,2) DEFAULT NULL,
  `cost_status` enum('Valued','Estimated','Awaiting Cost') NOT NULL DEFAULT 'Valued',
  `estimated_unit_cost` decimal(14,2) DEFAULT NULL,
  `invoiced_quantity` decimal(14,3) NOT NULL DEFAULT 0.000,
  `invoiced_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `grni_status` enum('Unbilled','Partially Invoiced','Invoiced','Written Off') NOT NULL DEFAULT 'Unbilled',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_receipt_items_receipt` (`receipt_id`),
  KEY `idx_receipt_items_po_item` (`purchase_order_item_id`),
  KEY `idx_receipt_items_item` (`inventory_item_id`),
  KEY `idx_sri_approval_status` (`approval_status`),
  CONSTRAINT `fk_receipt_item_inventory` FOREIGN KEY (`inventory_item_id`) REFERENCES `inventory_items` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_receipt_item_poi` FOREIGN KEY (`purchase_order_item_id`) REFERENCES `purchase_order_items` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_receipt_item_receipt` FOREIGN KEY (`receipt_id`) REFERENCES `stock_receipts` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: supplier_invoices

CREATE TABLE `supplier_invoices` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `supplier_name` varchar(180) DEFAULT NULL,
  `purchase_order_id` int(10) unsigned DEFAULT NULL,
  `invoice_number` varchar(100) NOT NULL,
  `invoice_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `amount` decimal(14,2) NOT NULL,
  `invoice_attachment` varchar(255) DEFAULT NULL,
  `match_status` enum('Awaiting Match','Fully Matched','Variance for Review','Unreceived for Review') NOT NULL DEFAULT 'Fully Matched',
  `total_grni_cleared` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_variance` decimal(14,2) NOT NULL DEFAULT 0.00,
  `variance_account_id` int(10) unsigned DEFAULT NULL,
  `is_unreceived_flagged` tinyint(1) NOT NULL DEFAULT 0,
  `review_notes` text DEFAULT NULL,
  `status` enum('Unpaid','Partially Paid','Paid') NOT NULL DEFAULT 'Unpaid',
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_invoice_po` (`purchase_order_id`),
  KEY `idx_invoice_due` (`due_date`),
  KEY `idx_invoice_status` (`status`),
  CONSTRAINT `fk_invoice_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: supplier_invoice_items

CREATE TABLE `supplier_invoice_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int(10) unsigned NOT NULL,
  `stock_receipt_item_id` int(10) unsigned DEFAULT NULL,
  `purchase_order_id` int(10) unsigned DEFAULT NULL,
  `purchase_order_item_id` int(10) unsigned DEFAULT NULL,
  `inventory_item_id` int(10) unsigned DEFAULT NULL,
  `item_description` varchar(255) NOT NULL,
  `quantity` decimal(14,3) NOT NULL DEFAULT 0.000,
  `unit_cost` decimal(14,2) DEFAULT NULL,
  `line_total` decimal(14,2) NOT NULL DEFAULT 0.00,
  `grni_cleared_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `cost_adjustment_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `target_account_id` int(10) unsigned DEFAULT NULL,
  `match_status` enum('Matched','Variance for Review','Unreceived for Review','Direct Expense') NOT NULL DEFAULT 'Matched',
  `review_notes` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_sii_invoice` (`invoice_id`),
  KEY `idx_sii_receipt_item` (`stock_receipt_item_id`),
  KEY `idx_sii_po` (`purchase_order_id`),
  KEY `idx_sii_inventory_item` (`inventory_item_id`),
  CONSTRAINT `fk_sii_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `supplier_invoices` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sii_item` FOREIGN KEY (`inventory_item_id`) REFERENCES `inventory_items` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_sii_po` FOREIGN KEY (`purchase_order_id`) REFERENCES `purchase_orders` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_sii_receipt_item` FOREIGN KEY (`stock_receipt_item_id`) REFERENCES `stock_receipt_items` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;



-- =============================================================================
-- KATUNGGAN ACCOUNTING MANAGEMENT SYSTEM
-- DOCUMENT 43: CLEAN DATABASE BASELINE SEED DATA
-- Target Database: katunggan_accounting_production
-- Database Engine: MariaDB 10.4.32 / MySQL 8.0+
-- Generated Date: 2026-11-22
--
-- STRICT ARCHITECTURAL & AUDIT GUARANTEES:
-- 1. Idempotent: Uses INSERT INTO ... ON DUPLICATE KEY UPDATE / INSERT IGNORE
-- 2. Complete Baseline: Populates Roles (8), Permissions (304+),
--    Chart of Accounts (41), and Accounting Category Mappings (67).
-- 3. Owner-Approved Revenue Mappings:
--    - 11 Approved Revenue Categories: Food, Beverage, Pool F&B, Souvenir, Room,
--      Café, Entrance, Transpo, Transpo and Tour, Event, Others
--    - Special Mappings:
--      * Pool Towel -> Pool F&B Revenue (AccID 13, AccCode 4040)
--      * Corkage -> Beverage Revenue (AccID 12, AccCode 4030)
--      * Pool + Lunch Package -> Entrance Fee Revenue (AccID 16, AccCode 4070)
--      * Rental Pool Bar -> Pool F&B Revenue (AccID 13, AccCode 4040)
-- 4. NO Mock Transactions: Zero collections, zero expenses, zero purchases,
--    zero journal entries, zero inventory items, zero guest folios.
-- 5. NO Pre-configured Users: Application wizard (public/setup.php) or owner
--    creates authentic admin user credentials upon initial launch.
-- =============================================================================

USE `katunggan_accounting_production`;

SET FOREIGN_KEY_CHECKS = 0;

-- -----------------------------------------------------------------------------
-- SECTION 1: CORE AND STAFF-SPECIFIC ROLES
-- -----------------------------------------------------------------------------
INSERT INTO `app_roles` (`id`, `name`, `is_system`) VALUES
(1, 'Admin', 1),
(2, 'Manager', 1),
(3, 'Staff', 1),
(4, 'Accounting', 1),
(5, 'Receptionist', 0),
(6, 'Encoder', 0),
(7, 'Pantry', 0),
(8, 'IT Super Admin', 1)
ON DUPLICATE KEY UPDATE `is_system` = VALUES(`is_system`);

-- -----------------------------------------------------------------------------
-- SECTION 2: SYSTEM ROLE PERMISSIONS (302 Baseline Permissions)
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`) VALUES
(1, 'Audit Log', 'view'),
(1, 'Audit Log', 'add'),
(1, 'Audit Log', 'edit'),
(1, 'Audit Log', 'delete'),
(1, 'Audit Log', 'export'),
(1, 'Audit Log', 'submit'),
(1, 'Audit Log', 'check'),
(1, 'Audit Log', 'return'),
(1, 'Audit Log', 'stock_in'),
(1, 'Audit Log', 'stock_out'),
(1, 'Audit Log', 'receive_delivery'),
(1, 'Audit Log', 'manage_users'),
(1, 'Audit Log', 'manage_permissions'),
(1, 'Audit Log', 'manage_accounts'),
(1, 'Audit Log', 'manage_mappings'),
(1, 'Audit Log', 'post'),
(1, 'Audit Log', 'reverse'),
(1, 'Audit Log', 'record_payment'),
(1, 'Audit Log', 'void'),
(1, 'Audit Log', 'adjust_stock'),
(1, 'Audit Log', 'view_audit_log'),
(1, 'Chart of Accounts', 'view'),
(1, 'Chart of Accounts', 'add'),
(1, 'Chart of Accounts', 'edit'),
(1, 'Chart of Accounts', 'delete'),
(1, 'Chart of Accounts', 'export'),
(1, 'Chart of Accounts', 'submit'),
(1, 'Chart of Accounts', 'check'),
(1, 'Chart of Accounts', 'return'),
(1, 'Chart of Accounts', 'stock_in'),
(1, 'Chart of Accounts', 'stock_out'),
(1, 'Chart of Accounts', 'receive_delivery'),
(1, 'Chart of Accounts', 'manage_users'),
(1, 'Chart of Accounts', 'manage_permissions'),
(1, 'Chart of Accounts', 'manage_accounts'),
(1, 'Chart of Accounts', 'manage_mappings'),
(1, 'Chart of Accounts', 'post'),
(1, 'Chart of Accounts', 'reverse'),
(1, 'Chart of Accounts', 'record_payment'),
(1, 'Chart of Accounts', 'void'),
(1, 'Chart of Accounts', 'adjust_stock'),
(1, 'Chart of Accounts', 'view_audit_log'),
(1, 'Collections & Revenue', 'view'),
(1, 'Collections & Revenue', 'add'),
(1, 'Collections & Revenue', 'edit'),
(1, 'Collections & Revenue', 'export'),
(1, 'Collections & Revenue', 'stock_in'),
(1, 'Collections & Revenue', 'stock_out'),
(1, 'Collections & Revenue', 'receive_delivery'),
(1, 'Collections & Revenue', 'manage_users'),
(1, 'Collections & Revenue', 'manage_permissions'),
(1, 'Collections & Revenue', 'manage_accounts'),
(1, 'Collections & Revenue', 'manage_mappings'),
(1, 'Collections & Revenue', 'post'),
(1, 'Collections & Revenue', 'reverse'),
(1, 'Collections & Revenue', 'record_payment'),
(1, 'Collections & Revenue', 'void'),
(1, 'Collections & Revenue', 'adjust_stock'),
(1, 'Collections & Revenue', 'view_audit_log'),
(1, 'Daily Sales / Shift Summary', 'view'),
(1, 'Daily Sales / Shift Summary', 'add'),
(1, 'Daily Sales / Shift Summary', 'edit'),
(1, 'Daily Sales / Shift Summary', 'export'),
(1, 'Daily Sales / Shift Summary', 'stock_in'),
(1, 'Daily Sales / Shift Summary', 'stock_out'),
(1, 'Daily Sales / Shift Summary', 'receive_delivery'),
(1, 'Daily Sales / Shift Summary', 'manage_users'),
(1, 'Daily Sales / Shift Summary', 'manage_permissions'),
(1, 'Daily Sales / Shift Summary', 'manage_accounts'),
(1, 'Daily Sales / Shift Summary', 'manage_mappings'),
(1, 'Daily Sales / Shift Summary', 'post'),
(1, 'Daily Sales / Shift Summary', 'reverse'),
(1, 'Daily Sales / Shift Summary', 'record_payment'),
(1, 'Daily Sales / Shift Summary', 'void'),
(1, 'Daily Sales / Shift Summary', 'adjust_stock'),
(1, 'Daily Sales / Shift Summary', 'view_audit_log'),
(1, 'Dashboard', 'view'),
(1, 'Dashboard', 'add'),
(1, 'Dashboard', 'edit'),
(1, 'Dashboard', 'delete'),
(1, 'Dashboard', 'export'),
(1, 'Dashboard', 'submit'),
(1, 'Dashboard', 'check'),
(1, 'Dashboard', 'return'),
(1, 'Dashboard', 'stock_in'),
(1, 'Dashboard', 'stock_out'),
(1, 'Dashboard', 'receive_delivery'),
(1, 'Dashboard', 'manage_users'),
(1, 'Dashboard', 'manage_permissions'),
(1, 'Dashboard', 'manage_accounts'),
(1, 'Dashboard', 'manage_mappings'),
(1, 'Dashboard', 'post'),
(1, 'Dashboard', 'reverse'),
(1, 'Dashboard', 'record_payment'),
(1, 'Dashboard', 'void'),
(1, 'Dashboard', 'adjust_stock'),
(1, 'Dashboard', 'view_audit_log'),
(1, 'Expenses', 'view'),
(1, 'Expenses', 'add'),
(1, 'Expenses', 'edit'),
(1, 'Expenses', 'delete'),
(1, 'Expenses', 'export'),
(1, 'Expenses', 'submit'),
(1, 'Expenses', 'check'),
(1, 'Expenses', 'return'),
(1, 'Expenses', 'stock_in'),
(1, 'Expenses', 'stock_out'),
(1, 'Expenses', 'receive_delivery'),
(1, 'Expenses', 'manage_users'),
(1, 'Expenses', 'manage_permissions'),
(1, 'Expenses', 'manage_accounts'),
(1, 'Expenses', 'manage_mappings'),
(1, 'Expenses', 'post'),
(1, 'Expenses', 'reverse'),
(1, 'Expenses', 'record_payment'),
(1, 'Expenses', 'void'),
(1, 'Expenses', 'adjust_stock'),
(1, 'Expenses', 'view_audit_log'),
(1, 'Financial Reports', 'view'),
(1, 'Financial Reports', 'add'),
(1, 'Financial Reports', 'edit'),
(1, 'Financial Reports', 'delete'),
(1, 'Financial Reports', 'export'),
(1, 'Financial Reports', 'submit'),
(1, 'Financial Reports', 'check'),
(1, 'Financial Reports', 'return'),
(1, 'Financial Reports', 'stock_in'),
(1, 'Financial Reports', 'stock_out'),
(1, 'Financial Reports', 'receive_delivery'),
(1, 'Financial Reports', 'manage_users'),
(1, 'Financial Reports', 'manage_permissions'),
(1, 'Financial Reports', 'manage_accounts'),
(1, 'Financial Reports', 'manage_mappings'),
(1, 'Financial Reports', 'post'),
(1, 'Financial Reports', 'reverse'),
(1, 'Financial Reports', 'record_payment'),
(1, 'Financial Reports', 'void'),
(1, 'Financial Reports', 'adjust_stock'),
(1, 'Financial Reports', 'view_audit_log'),
(1, 'General Ledger', 'view'),
(1, 'General Ledger', 'add'),
(1, 'General Ledger', 'edit'),
(1, 'General Ledger', 'delete'),
(1, 'General Ledger', 'export'),
(1, 'General Ledger', 'submit'),
(1, 'General Ledger', 'check'),
(1, 'General Ledger', 'return'),
(1, 'General Ledger', 'stock_in'),
(1, 'General Ledger', 'stock_out'),
(1, 'General Ledger', 'receive_delivery'),
(1, 'General Ledger', 'manage_users'),
(1, 'General Ledger', 'manage_permissions'),
(1, 'General Ledger', 'manage_accounts'),
(1, 'General Ledger', 'manage_mappings'),
(1, 'General Ledger', 'post'),
(1, 'General Ledger', 'reverse'),
(1, 'General Ledger', 'record_payment'),
(1, 'General Ledger', 'void'),
(1, 'General Ledger', 'adjust_stock'),
(1, 'General Ledger', 'view_audit_log'),
(1, 'Guest Deposits', 'view'),
(1, 'Guest Deposits', 'add'),
(1, 'Guest Deposits', 'edit'),
(1, 'Guest Deposits', 'delete'),
(1, 'Guest Deposits', 'export'),
(1, 'Guest Deposits', 'post'),
(1, 'Inventory', 'view'),
(1, 'Inventory', 'add'),
(1, 'Inventory', 'edit'),
(1, 'Inventory', 'delete'),
(1, 'Inventory', 'export'),
(1, 'Inventory', 'submit'),
(1, 'Inventory', 'check'),
(1, 'Inventory', 'return'),
(1, 'Inventory', 'stock_in'),
(1, 'Inventory', 'stock_out'),
(1, 'Inventory', 'receive_delivery'),
(1, 'Inventory', 'manage_catalog'),
(1, 'Inventory', 'manage_users'),
(1, 'Inventory', 'manage_permissions'),
(1, 'Inventory', 'manage_accounts'),
(1, 'Inventory', 'manage_mappings'),
(1, 'Inventory', 'post'),
(1, 'Inventory', 'reverse'),
(1, 'Inventory', 'record_payment'),
(1, 'Inventory', 'void'),
(1, 'Inventory', 'adjust_stock'),
(1, 'Inventory', 'view_audit_log'),
(1, 'Payroll', 'view'),
(1, 'Payroll', 'add'),
(1, 'Payroll', 'edit'),
(1, 'Payroll', 'delete'),
(1, 'Payroll', 'export'),
(1, 'Purchase & Payables', 'view'),
(1, 'Purchase & Payables', 'add'),
(1, 'Purchase & Payables', 'edit'),
(1, 'Purchase & Payables', 'delete'),
(1, 'Purchase & Payables', 'export'),
(1, 'Purchase & Payables', 'submit'),
(1, 'Purchase & Payables', 'check'),
(1, 'Purchase & Payables', 'return'),
(1, 'Purchase & Payables', 'stock_in'),
(1, 'Purchase & Payables', 'stock_out'),
(1, 'Purchase & Payables', 'receive_delivery'),
(1, 'Purchase & Payables', 'approve_excess_delivery'),
(1, 'Purchase & Payables', 'manage_users'),
(1, 'Purchase & Payables', 'manage_permissions'),
(1, 'Purchase & Payables', 'manage_accounts'),
(1, 'Purchase & Payables', 'manage_mappings'),
(1, 'Purchase & Payables', 'post'),
(1, 'Purchase & Payables', 'reverse'),
(1, 'Purchase & Payables', 'void'),
(1, 'Purchase & Payables', 'adjust_stock'),
(1, 'Purchase & Payables', 'view_audit_log'),
(1, 'Reports', 'view'),
(1, 'Reports', 'add'),
(1, 'Reports', 'edit'),
(1, 'Reports', 'delete'),
(1, 'Reports', 'export'),
(1, 'Settings', 'view'),
(1, 'Settings', 'add'),
(1, 'Settings', 'edit'),
(1, 'Settings', 'delete'),
(1, 'Settings', 'export'),
(1, 'User Accounts', 'view'),
(1, 'User Accounts', 'add'),
(1, 'User Accounts', 'edit'),
(1, 'User Accounts', 'delete'),
(1, 'User Accounts', 'export'),
(1, 'User Accounts', 'submit'),
(1, 'User Accounts', 'check'),
(1, 'User Accounts', 'return'),
(1, 'User Accounts', 'stock_in'),
(1, 'User Accounts', 'stock_out'),
(1, 'User Accounts', 'receive_delivery'),
(1, 'User Accounts', 'manage_users'),
(1, 'User Accounts', 'manage_permissions'),
(1, 'User Accounts', 'manage_accounts'),
(1, 'User Accounts', 'manage_mappings'),
(1, 'User Accounts', 'post'),
(1, 'User Accounts', 'reverse'),
(1, 'User Accounts', 'record_payment'),
(1, 'User Accounts', 'void'),
(1, 'User Accounts', 'adjust_stock'),
(1, 'User Accounts', 'view_audit_log'),
(2, 'Collections & Revenue', 'view'),
(2, 'Collections & Revenue', 'add'),
(2, 'Collections & Revenue', 'edit'),
(2, 'Daily Sales / Shift Summary', 'view'),
(2, 'Daily Sales / Shift Summary', 'add'),
(2, 'Daily Sales / Shift Summary', 'edit'),
(2, 'Daily Sales / Shift Summary', 'submit'),
(2, 'Daily Sales / Shift Summary', 'check'),
(2, 'Daily Sales / Shift Summary', 'return'),
(2, 'Dashboard', 'view'),
(2, 'Expenses', 'view'),
(2, 'Financial Reports', 'view'),
(2, 'Financial Reports', 'export'),
(2, 'Guest Deposits', 'view'),
(2, 'Guest Deposits', 'add'),
(2, 'Guest Deposits', 'edit'),
(2, 'Inventory', 'view'),
(2, 'Inventory', 'add'),
(2, 'Inventory', 'edit'),
(2, 'Inventory', 'delete'),
(2, 'Inventory', 'stock_in'),
(2, 'Inventory', 'stock_out'),
(2, 'Inventory', 'adjust_stock'),
(2, 'Purchase & Payables', 'view'),
(2, 'Purchase & Payables', 'receive_delivery'),
(2, 'Purchase & Payables', 'approve_excess_delivery'),
(3, 'Collections & Revenue', 'view'),
(3, 'Collections & Revenue', 'add'),
(3, 'Collections & Revenue', 'edit'),
(3, 'Daily Sales / Shift Summary', 'view'),
(3, 'Daily Sales / Shift Summary', 'add'),
(3, 'Daily Sales / Shift Summary', 'edit'),
(3, 'Daily Sales / Shift Summary', 'submit'),
(3, 'Dashboard', 'view'),
(3, 'Guest Deposits', 'view'),
(3, 'Guest Deposits', 'add'),
(3, 'Guest Deposits', 'edit'),
(3, 'Inventory', 'view'),
(3, 'Inventory', 'add'),
(3, 'Inventory', 'edit'),
(3, 'Inventory', 'stock_in'),
(3, 'Inventory', 'stock_out'),
(3, 'Purchase & Payables', 'view'),
(3, 'Purchase & Payables', 'receive_delivery'),
(4, 'Chart of Accounts', 'view'),
(4, 'Collections & Revenue', 'view'),
(4, 'Dashboard', 'view'),
(4, 'Expenses', 'view'),
(4, 'Financial Reports', 'view'),
(4, 'Financial Reports', 'export'),
(4, 'General Ledger', 'view'),
(4, 'General Ledger', 'add'),
(4, 'General Ledger', 'post'),
(4, 'General Ledger', 'reverse'),
(4, 'Guest Deposits', 'view'),
(4, 'Guest Deposits', 'export'),
(4, 'Purchase & Payables', 'view');

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`) VALUES
(5, 'Collections & Revenue', 'add'),
(5, 'Collections & Revenue', 'edit'),
(5, 'Collections & Revenue', 'view'),
(5, 'Daily Sales / Shift Summary', 'add'),
(5, 'Daily Sales / Shift Summary', 'edit'),
(5, 'Daily Sales / Shift Summary', 'submit'),
(5, 'Daily Sales / Shift Summary', 'view'),
(5, 'Guest Deposits', 'add'),
(5, 'Guest Deposits', 'edit'),
(5, 'Guest Deposits', 'view'),
(6, 'Collections & Revenue', 'add'),
(6, 'Collections & Revenue', 'edit'),
(6, 'Collections & Revenue', 'view'),
(6, 'Daily Sales / Shift Summary', 'add'),
(6, 'Daily Sales / Shift Summary', 'edit'),
(6, 'Daily Sales / Shift Summary', 'submit'),
(6, 'Daily Sales / Shift Summary', 'view'),
(6, 'Expenses', 'add'),
(6, 'Expenses', 'edit'),
(6, 'Expenses', 'view'),
(6, 'Inventory', 'add'),
(6, 'Inventory', 'edit'),
(6, 'Inventory', 'export'),
(6, 'Inventory', 'manage_catalog'),
(6, 'Inventory', 'receive_delivery'),
(6, 'Inventory', 'stock_in'),
(6, 'Inventory', 'stock_out'),
(6, 'Inventory', 'view'),
(7, 'Inventory', 'add'),
(7, 'Inventory', 'edit'),
(7, 'Inventory', 'export'),
(7, 'Inventory', 'receive_delivery'),
(7, 'Inventory', 'stock_in'),
(7, 'Inventory', 'stock_out'),
(7, 'Inventory', 'view'),
(7, 'Purchase & Payables', 'add'),
(7, 'Purchase & Payables', 'edit'),
(7, 'Purchase & Payables', 'export'),
(7, 'Purchase & Payables', 'receive_delivery'),
(7, 'Purchase & Payables', 'view');

-- Posting Mappings are reserved for the database-designated Super Admin.
DELETE FROM `app_role_permissions`
WHERE `permission_name` = 'manage_mappings';

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT `id`, 'General Ledger', 'manage_mappings'
FROM `app_roles`
WHERE `name` = 'IT Super Admin';

-- Managers inherit Admin's business permissions, while account deletion,
-- deactivation, and IT-only controls stay protected.
INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT manager_role.`id`, admin_permission.`module_name`, admin_permission.`permission_name`
FROM `app_role_permissions` admin_permission
JOIN `app_roles` admin_role ON admin_role.`id` = admin_permission.`role_id` AND admin_role.`name` = 'Admin'
JOIN `app_roles` manager_role ON manager_role.`name` = 'Manager'
WHERE admin_permission.`module_name` NOT IN (
    'IT Maintenance & Recovery Center',
    'System Diagnostics',
    'Database Backup & Restore'
)
AND admin_permission.`permission_name` NOT IN (
    'manage_maintenance',
    'manage_security_pin_recovery',
    'manage_backup_retention',
    'manage_backup_storage',
    'view_system_diagnostics',
    'view_error_logs'
)
AND NOT (
    admin_permission.`module_name` = 'User Accounts'
    AND admin_permission.`permission_name` IN ('delete', 'deactivate')
);

DELETE role_permission
FROM `app_role_permissions` role_permission
JOIN `app_roles` manager_role ON manager_role.`id` = role_permission.`role_id`
WHERE manager_role.`name` = 'Manager'
  AND role_permission.`module_name` = 'User Accounts'
  AND role_permission.`permission_name` IN ('delete', 'deactivate');

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT role_row.`id`, 'User Accounts', grant_row.`permission_name`
FROM `app_roles` role_row
JOIN (
    SELECT 'view' AS `permission_name`
    UNION ALL SELECT 'add'
    UNION ALL SELECT 'edit'
    UNION ALL SELECT 'delete'
    UNION ALL SELECT 'manage_users'
    UNION ALL SELECT 'manage_permissions'
    UNION ALL SELECT 'reset_password'
    UNION ALL SELECT 'deactivate'
) grant_row
WHERE role_row.`name` = 'Admin';

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT role_row.`id`, 'User Accounts', grant_row.`permission_name`
FROM `app_roles` role_row
JOIN (
    SELECT 'view' AS `permission_name`
    UNION ALL SELECT 'add'
    UNION ALL SELECT 'edit'
    UNION ALL SELECT 'manage_users'
    UNION ALL SELECT 'manage_permissions'
    UNION ALL SELECT 'reset_password'
) grant_row
WHERE role_row.`name` = 'Manager';

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT role_row.`id`, 'Settings', 'save_and_quit'
FROM `app_roles` role_row
WHERE role_row.`name` IN ('Admin', 'Manager');

-- Final operational role scopes and protected IT permissions.
DELETE permission_row
FROM `app_role_permissions` AS permission_row
JOIN `app_roles` AS role_row ON role_row.`id` = permission_row.`role_id`
WHERE role_row.`name` = 'Receptionist'
  AND permission_row.`module_name` <> 'Collections & Revenue';

DELETE permission_row
FROM `app_role_permissions` AS permission_row
JOIN `app_roles` AS role_row ON role_row.`id` = permission_row.`role_id`
WHERE role_row.`name` = 'Encoder'
  AND permission_row.`module_name` NOT IN (
      'Collections & Revenue', 'Purchase & Payables', 'Expenses', 'Inventory'
  );

DELETE manager_permission
FROM `app_role_permissions` AS manager_permission
JOIN `app_roles` AS manager_role ON manager_role.`id` = manager_permission.`role_id`
LEFT JOIN `app_role_permissions` AS admin_permission
  ON admin_permission.`role_id` = (SELECT `id` FROM `app_roles` WHERE `name` = 'Admin' LIMIT 1)
 AND admin_permission.`module_name` = manager_permission.`module_name`
 AND admin_permission.`permission_name` = manager_permission.`permission_name`
WHERE manager_role.`name` = 'Manager'
  AND admin_permission.`role_id` IS NULL;

DELETE manager_permission
FROM `app_role_permissions` AS manager_permission
JOIN `app_roles` AS manager_role ON manager_role.`id` = manager_permission.`role_id`
WHERE manager_role.`name` = 'Manager'
  AND manager_permission.`module_name` = 'User Accounts'
  AND manager_permission.`permission_name` IN ('delete', 'deactivate');

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT manager_role.`id`, admin_permission.`module_name`, admin_permission.`permission_name`
FROM `app_roles` AS admin_role
JOIN `app_role_permissions` AS admin_permission ON admin_permission.`role_id` = admin_role.`id`
JOIN `app_roles` AS manager_role ON manager_role.`name` = 'Manager'
WHERE admin_role.`name` = 'Admin'
  AND NOT (admin_permission.`module_name` = 'User Accounts' AND admin_permission.`permission_name` IN ('delete', 'deactivate'));

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT role_row.`id`, 'Purchase & Payables', permission_row.`permission_name`
FROM `app_roles` AS role_row
CROSS JOIN (
    SELECT 'view' AS `permission_name`
    UNION ALL SELECT 'add'
    UNION ALL SELECT 'edit'
    UNION ALL SELECT 'export'
    UNION ALL SELECT 'receive_delivery'
) AS permission_row
WHERE role_row.`name` = 'Encoder';

INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT role_row.`id`, permission_row.`module_name`, permission_row.`permission_name`
FROM `app_roles` AS role_row
CROSS JOIN (
    SELECT 'Audit Log' AS `module_name`, 'view' AS `permission_name`
    UNION ALL SELECT 'Audit Log', 'export'
    UNION ALL SELECT 'Audit Log', 'view_audit_log'
    UNION ALL SELECT 'Database Backup & Restore', 'view'
    UNION ALL SELECT 'Database Backup & Restore', 'manage_backup_retention'
    UNION ALL SELECT 'Database Backup & Restore', 'manage_backup_storage'
    UNION ALL SELECT 'General Ledger', 'view'
    UNION ALL SELECT 'General Ledger', 'manage_mappings'
    UNION ALL SELECT 'IT Maintenance & Recovery Center', 'manage_maintenance'
    UNION ALL SELECT 'IT Maintenance & Recovery Center', 'manage_security_pin_recovery'
    UNION ALL SELECT 'Settings', 'view'
    UNION ALL SELECT 'Settings', 'edit'
    UNION ALL SELECT 'System Diagnostics', 'view'
    UNION ALL SELECT 'System Diagnostics', 'view_error_logs'
    UNION ALL SELECT 'System Diagnostics', 'view_system_diagnostics'
    UNION ALL SELECT 'User Accounts', 'view'
    UNION ALL SELECT 'User Accounts', 'manage_permissions'
) AS permission_row
WHERE role_row.`name` = 'IT Super Admin';

-- The IT Super Admin receives the existing Admin dashboard's read-only data
-- permissions without gaining its create, edit, posting, or approval actions.
INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT it_role.`id`, admin_permission.`module_name`, admin_permission.`permission_name`
FROM `app_roles` AS admin_role
JOIN `app_role_permissions` AS admin_permission
  ON admin_permission.`role_id` = admin_role.`id`
JOIN `app_roles` AS it_role
  ON it_role.`name` = 'IT Super Admin'
WHERE admin_role.`name` = 'Admin'
  AND admin_permission.`permission_name` = 'view'
  AND admin_permission.`module_name` IN (
      'Dashboard',
      'Collections & Revenue',
      'Expenses',
      'Financial Reports',
      'Inventory',
      'Purchase & Payables'
  );

-- -----------------------------------------------------------------------------
-- SECTION 3: CHART OF ACCOUNTS (41 Verified Production Accounts)
-- -----------------------------------------------------------------------------
INSERT INTO `chart_of_accounts` (`id`, `account_code`, `account_name`, `account_type`, `report_group`, `normal_balance`, `parent_account_id`, `description`, `is_active`, `is_system`) VALUES
(1, '1000', 'Cash on Hand', 'Asset', 'Balance Sheet', 'Debit', NULL, 'Physical cash held by the resort', 1, 1),
(2, '1010', 'Bank Account', 'Asset', 'Balance Sheet', 'Debit', NULL, 'Resort bank balances', 1, 1),
(3, '1020', 'Card Clearing', 'Asset', 'Balance Sheet', 'Debit', NULL, 'Card collections awaiting settlement', 1, 1),
(4, '1030', 'Online and GCash Clearing', 'Asset', 'Balance Sheet', 'Debit', NULL, 'Online collections awaiting settlement', 1, 1),
(5, '1200', 'Inventory', 'Asset', 'Balance Sheet', 'Debit', NULL, 'Inventory asset account; confirm applicable accounting treatment', 1, 1),
(6, '2000', 'Accounts Payable', 'Liability', 'Balance Sheet', 'Credit', NULL, 'Amounts owed to suppliers', 1, 1),
(7, '2010', 'Credit Card Payable', 'Liability', 'Balance Sheet', 'Credit', NULL, 'Amounts owed through credit card payments', 1, 1),
(8, '3000', 'Opening Balances and Equity', 'Equity', 'Equity', 'Credit', NULL, 'Requires review before opening balances are entered', 1, 1),
(9, '4000', 'Food Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(10, '4010', 'Beverage Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(11, '4020', 'Room Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(12, '4030', 'Room Service Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(13, '4040', 'Pool F&B Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(14, '4050', 'Souvenir Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(15, '4060', 'Café Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(16, '4070', 'Entrance Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(17, '4080', 'Transportation Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(18, '4090', 'Transpo and Tour Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(19, '4100', 'Event Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(20, '4190', 'Other Revenue', 'Revenue', 'Revenue', 'Credit', NULL, '', 1, 1),
(21, '5000', 'Food Supplies and Ingredients', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(22, '5010', 'Beverage Supplies', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(23, '5020', 'Room Supplies and Guest Amenities', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(24, '5030', 'Cafe Supplies', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(25, '5040', 'Souvenir Costs', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(26, '5050', 'Transportation and Tour Costs', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(27, '5060', 'Pool and Recreation Supplies', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(28, '5070', 'Event Supplies', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(29, '5090', 'Miscellaneous Direct Service Costs', 'Expense', 'COS', 'Debit', NULL, '', 1, 1),
(30, '6000', 'Payroll', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(31, '6010', 'Electricity', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(32, '6020', 'Water', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(33, '6030', 'Internet and Communications', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(34, '6040', 'Fuel and Transportation', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(35, '6050', 'Repairs and Maintenance', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(36, '6060', 'Marketing and Advertising', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(37, '6070', 'Licenses and Taxes', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(38, '6080', 'Office and Administrative Supplies', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(39, '6090', 'Miscellaneous Operating Expense', 'Expense', 'OPEX', 'Debit', NULL, '', 1, 1),
(40, '2020', 'Guest Deposits', 'Liability', '', 'Credit', NULL, 'Customer advance deposits, downpayments, and reservation prepayments awaiting accommodation service delivery', 1, 0),
(41, '2030', 'Goods Received Not Invoiced (GRNI)', 'Liability', 'Balance Sheet', 'Credit', NULL, 'Current liability for received goods and deliveries awaiting supplier billing invoice', 1, 1)
ON DUPLICATE KEY UPDATE `account_name`=VALUES(`account_name`), `account_type`=VALUES(`account_type`), `report_group`=VALUES(`report_group`), `normal_balance`=VALUES(`normal_balance`), `description`=VALUES(`description`), `is_active`=VALUES(`is_active`), `is_system`=VALUES(`is_system`);

INSERT INTO `chart_of_accounts`
  (`account_code`,`account_name`,`account_type`,`report_group`,`normal_balance`,`description`,`is_active`,`is_system`)
VALUES
  ('1001','Nata – Revolving Petty Cash','Asset','Balance Sheet','Debit','Revolving petty cash fund',1,0),
  ('1011','Cash in Bank – Security Bank','Asset','Balance Sheet','Debit','Security Bank bank account',1,0),
  ('1013','Cash in Bank – Maya','Asset','Balance Sheet','Debit','Maya e-wallet account',1,0),
  ('2001','Long-Term Loan','Liability','Balance Sheet','Credit','Long-term financing liability',1,0)
ON DUPLICATE KEY UPDATE
  `account_name`=VALUES(`account_name`),
  `account_type`=VALUES(`account_type`),
  `report_group`=VALUES(`report_group`),
  `normal_balance`=VALUES(`normal_balance`),
  `description`=VALUES(`description`),
  `is_active`=1;

-- -----------------------------------------------------------------------------
-- SECTION 4: ACCOUNTING CATEGORY MAPPINGS (67 Verified Category Mappings)
-- -----------------------------------------------------------------------------
INSERT INTO `accounting_category_mappings` (`id`, `module_name`, `transaction_category`, `account_role`, `account_id`, `description`, `is_active`) VALUES
(2, 'Collections', 'Beverage', 'REVENUE', 10, 'Includes corkage; retain a remark', 1),
(7, 'Collections', 'Café', 'REVENUE', 15, 'Café revenue', 1),
(8, 'Collections', 'Entrance', 'REVENUE', 16, 'Includes Pool + Lunch Package', 1),
(11, 'Collections', 'Event', 'REVENUE', 19, 'Event revenue', 1),
(1, 'Collections', 'Food', 'REVENUE', 9, 'Food collections', 1),
(61, 'Collections', 'Guest Deposit', 'LIABILITY', 40, 'Default Guest Deposits', 1),
(12, 'Collections', 'Others', 'REVENUE', 20, 'Requires a specific transaction title', 1),
(3, 'Collections', 'Pool F&B', 'REVENUE', 13, 'Includes pool towels; retain a remark', 1),
(4, 'Collections', 'Room', 'REVENUE', 11, 'Room revenue', 1),
(5, 'Collections', 'Room Service', 'REVENUE', 12, 'Includes Pool Bar Rental', 1),
(6, 'Collections', 'Souvenir', 'REVENUE', 14, 'Souvenir revenue', 1),
(10, 'Collections', 'Transpo and Tour', 'REVENUE', 18, 'Transportation and tour revenue', 1),
(9, 'Collections', 'Transpo', 'REVENUE', 17, 'Transportation revenue', 1),
(45, 'Collections Payment', 'Card', 'ASSET', 3, 'Default Card Clearing', 1),
(41, 'Collections Payment', 'Cash', 'ASSET', 1, 'Default Cash on Hand', 1),
(42, 'Collections Payment', 'Online', 'ASSET', 4, 'Default Online and GCash Clearing', 1),
(17, 'Expenses', 'Beverage Supplies', 'COS', 22, 'Beverage COS', 1),
(19, 'Expenses', 'Cafe Supplies', 'COS', 24, 'Cafe COS', 1),
(32, 'Expenses', 'Electricity', 'OPEX', 31, 'Operating expense - electricity', 1),
(23, 'Expenses', 'Event Supplies', 'COS', 28, 'Event COS', 1),
(16, 'Expenses', 'Food Supplies and Ingredients', 'COS', 21, 'Food COS', 1),
(35, 'Expenses', 'Fuel and Transportation', 'OPEX', 34, 'Fuel and transportation', 1),
(34, 'Expenses', 'Internet and Communications', 'OPEX', 33, 'Internet and communications', 1),
(38, 'Expenses', 'Licenses and Taxes', 'OPEX', 37, 'Licenses and taxes', 1),
(37, 'Expenses', 'Marketing and Advertising', 'OPEX', 36, 'Marketing and advertising', 1),
(24, 'Expenses', 'Miscellaneous Direct Service Cost', 'COS', 29, 'Miscellaneous direct service COS', 1),
(40, 'Expenses', 'Miscellaneous Operating Expense', 'OPEX', 39, 'Miscellaneous operating expense', 1),
(39, 'Expenses', 'Office and Administrative Supplies', 'OPEX', 38, 'Office and administrative supplies', 1),
(31, 'Expenses', 'Payroll', 'OPEX', 30, 'Operating expense - payroll', 1),
(22, 'Expenses', 'Pool and Recreation Supplies', 'COS', 27, 'Pool and recreation COS', 1),
(36, 'Expenses', 'Repairs and Maintenance', 'OPEX', 35, 'Repairs and maintenance', 1),
(18, 'Expenses', 'Room Supplies and Guest Amenities', 'COS', 23, 'Room COS', 1),
(20, 'Expenses', 'Souvenir Costs', 'COS', 25, 'Souvenir COS', 1),
(21, 'Expenses', 'Transportation and Tour Costs', 'COS', 26, 'Transportation and Tour COS', 1),
(33, 'Expenses', 'Water', 'OPEX', 32, 'Operating expense - water', 1),
(63, 'Expenses Payment', 'Bank Transfer', 'ASSET', 2, 'Default Bank Account', 1),
(43, 'Expenses Payment', 'Cash', 'ASSET', 1, 'Default Cash on Hand', 1),
(44, 'Expenses Payment', 'GCash', 'ASSET', 4, 'Default Online and GCash Clearing', 1),
(46, 'Guest Deposits', 'Advance Deposit', 'LIABILITY', 40, 'Liability credit for advance guest reservation downpayment', 1),
(47, 'Guest Deposits', 'Service Earned', 'REVENUE', 11, 'Revenue earned upon completion of guest accommodation service', 1),
(54, 'Guest Deposits Payment', 'Card', 'ASSET', 3, 'Card Clearing for guest deposit collection', 1),
(52, 'Guest Deposits Payment', 'Cash', 'ASSET', 1, 'Cash on Hand for guest deposit collection', 1),
(55, 'Guest Deposits Payment', 'GCash', 'ASSET', 4, 'Online & GCash Clearing for guest deposit collection', 1),
(56, 'Guest Deposits Payment', 'Online', 'ASSET', 4, 'Online & GCash Clearing for guest deposit collection', 1),
(68, 'Inventory Stock Out', 'Bar', 'COS', 22, 'Direct beverage expense from stock out', 1),
(72, 'Inventory Stock Out', 'Front Desk', 'OPEX', 38, 'Office supplies expense from stock out', 1),
(76, 'Inventory Stock Out', 'General Resort Operations', 'OPEX', 39, 'Default Miscellaneous Operating Expense', 1),
(69, 'Inventory Stock Out', 'Housekeeping', 'COS', 23, 'Room supplies and amenities expense from stock out', 1),
(74, 'Inventory Stock Out', 'Inventory Asset', 'ASSET', 5, 'Inventory asset credit upon stock out', 1),
(67, 'Inventory Stock Out', 'Kitchen', 'COS', 21, 'Direct food ingredients expense from stock out', 1),
(70, 'Inventory Stock Out', 'Maintenance', 'OPEX', 35, 'Repairs and maintenance expense from stock out', 1),
(73, 'Inventory Stock Out', 'Others', 'OPEX', 39, 'General operating expense from unassigned stock out', 1),
(71, 'Inventory Stock Out', 'Pool', 'COS', 27, 'Pool and recreation supplies expense from stock out', 1),
(75, 'Inventory Stock Out', 'Souvenirs', 'COS', 25, 'Default Souvenir Costs', 1),
(64, 'Purchases', 'Goods Receipt GRNI', 'LIABILITY', 41, 'Liability credit for valued goods received awaiting vendor invoice', 1),
(65, 'Purchases', 'GRNI Clearing', 'LIABILITY', 41, 'Liability debit clearing GRNI upon recording supplier invoice', 1),
(66, 'Purchases', 'Inventory Price Variance', 'ASSET', 5, 'Asset adjustment for variance between received cost and invoice amount', 1),
(50, 'Purchases', 'Inventory Recognition', 'ASSET', 5, 'Inventory asset debit recognized on supplier invoice', 1),
(49, 'Purchases', 'Supplier Invoice', 'LIABILITY', 6, 'Accounts payable liability recognized on supplier invoice', 1),
(58, 'Purchases Payment', 'Bank Transfer', 'ASSET', 2, 'Bank account used for paid receipt recording', 1),
(57, 'Purchases Payment', 'Cash', 'ASSET', 1, 'Cash on hand used for paid receipt recording', 1),
(59, 'Purchases Payment', 'Check', 'ASSET', 2, 'Bank Account for supplier check payments', 1),
(60, 'Purchases Payment', 'Online', 'ASSET', 4, 'Online clearing used for paid receipt recording', 1)
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=VALUES(`is_active`);

-- Keep liability accounts used by guest deposits and GRNI available to the
-- designated IT Super Admin while excluding them from ordinary Admin/Manager views.
UPDATE chart_of_accounts AS coa
JOIN accounting_category_mappings AS mapping
  ON mapping.account_id = coa.id
 AND mapping.is_active = 1
 AND mapping.account_role = 'LIABILITY'
SET coa.visibility_scope = 'it_super_admin_only'
WHERE coa.account_type = 'Liability'
  AND (
      (mapping.module_name = 'Collections' AND LOWER(TRIM(mapping.transaction_category)) = 'guest deposit')
      OR (mapping.module_name = 'Purchases' AND LOWER(TRIM(mapping.transaction_category)) IN ('goods receipt grni', 'grni clearing'))
  );

-- -----------------------------------------------------------------------------
-- SECTION 5: SECURITY SETTINGS & SYSTEM CONFIGURATION
-- -----------------------------------------------------------------------------
INSERT INTO `app_security_settings` (`setting_key`, `setting_value`) VALUES
('currency_symbol', '₱'),
('system_name', 'Katunggan Accounting Management System'),
('business_name', 'Katunggan Beach Resort'),
('business_address', ''),
('business_contact', ''),
('business_email', ''),
('currency_code', 'PHP'),
('date_format', 'm-d-Y'),
('time_zone', 'Asia/Manila'),
('default_landing_page', 'index.php'),
('default_accounting_period', 'Calendar'),
('inventory_costing_method', 'Weighted Average')
ON DUPLICATE KEY UPDATE `setting_value` = `setting_value`;


INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`) VALUES
('Collections','Rental Pool Bar','REVENUE',13,'Owner-required Rental Pool Bar mapping to Pool F&B',1),
('Collections','Tub','REVENUE',20,'Tub revenue posted to Other Revenue (4190)',1),
('Expenses','Tools and Equipment','OPEX',38,'Ordinary operating tools and equipment mapped to Office and Administrative Supplies',1),
('Expenses Payment','Credit Card','LIABILITY',7,'Credit Card Payable liability mapping',1),
('Expenses Payment','Check','ASSET',2,'Default bank account for expense check payments',1),
('Expenses Payment','Online','ASSET',4,'Default online clearing for expense payments',1),
('Expenses Payment','Other','ASSET',1,'Default cash account for other expense payments',1)
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=VALUES(`is_active`);

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Expenses Payment','Maya','ASSET',c.id,'Maya e-wallet expense payments',1
FROM `chart_of_accounts` c WHERE c.account_name LIKE 'Cash in Bank%Maya' AND c.account_name NOT LIKE '%Security Bank%'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Expenses Payment','Check Voucher - Security Bank','ASSET',c.id,'Security Bank check voucher payments',1
FROM `chart_of_accounts` c WHERE c.account_name LIKE 'Cash in Bank%Security Bank'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Expenses Payment','Check Voucher - Maya','ASSET',c.id,'Maya check voucher payments',1
FROM `chart_of_accounts` c WHERE c.account_name LIKE 'Cash in Bank%Maya' AND c.account_name NOT LIKE '%Security Bank%'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Collections Payment','Online','ASSET',c.id,'Maya receipt payments (existing Online collection source)',1
FROM `chart_of_accounts` c WHERE c.account_name LIKE 'Cash in Bank%Maya' AND c.account_name NOT LIKE '%Security Bank%'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Collections Payment','Bank Transfer','ASSET',c.id,'Security Bank receipt payments (existing Bank Transfer collection source)',1
FROM `chart_of_accounts` c WHERE c.account_name LIKE 'Cash in Bank%Security Bank'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Purchases Payment','Security Bank','ASSET',c.id,'Security Bank payments recorded on goods receipts',1
FROM `chart_of_accounts` c WHERE c.account_name='Cash in Bank – Security Bank' AND c.is_active=1
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT INTO `accounting_category_mappings`
(`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Purchases Payment','Maya','ASSET',c.id,'Maya payments recorded on goods receipts',1
FROM `chart_of_accounts` c WHERE c.account_name='Cash in Bank – Maya' AND c.is_active=1
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`), `description`=VALUES(`description`), `is_active`=1;

INSERT IGNORE INTO `inventory_categories` (`category_name`, `expense_category`, `is_active`) VALUES
('Food & Kitchen Ingredients', 'Food Supplies and Ingredients', 1),
('Beverage & Bar', 'Beverage Supplies', 1),
('Room Supplies & Linens', 'Room Supplies and Guest Amenities', 1),
('Guest Amenities', 'Room Supplies and Guest Amenities', 1),
('Maintenance & Cleaning', 'Miscellaneous Operating Expense', 1),
('Pool & Grounds', 'Pool and Recreation Supplies', 1),
('Souvenir', 'Souvenir Costs', 1);

SET FOREIGN_KEY_CHECKS = 1;

-- =============================================================================
-- IT Super Admin may manage eligible user accounts through the normal User
-- Accounts actions. Application-side protected-account checks remain active.
INSERT IGNORE INTO `app_role_permissions` (`role_id`, `module_name`, `permission_name`)
SELECT it_role.`id`, 'User Accounts', permission_set.`permission_name`
FROM `app_roles` AS it_role
CROSS JOIN (
  SELECT 'add' AS `permission_name`
  UNION ALL SELECT 'edit'
  UNION ALL SELECT 'delete'
  UNION ALL SELECT 'export'
  UNION ALL SELECT 'manage_users'
  UNION ALL SELECT 'reset_password'
  UNION ALL SELECT 'deactivate'
) AS permission_set
WHERE it_role.`name` = 'IT Super Admin';

-- END OF DOCUMENT 43 BASELINE SEED SQL
-- =============================================================================

-- Retire legacy permission assignments after all compatible seed statements
-- have been imported. Then keep the enum aligned with active application keys.
DELETE FROM app_role_permissions
WHERE module_name IN ('Guest Deposits', 'Reports', 'Payroll')
   OR permission_name IN (
       'stock_in','receive_delivery','manage_accounts','post','adjust_stock',
       'manage_catalog','approve_excess_delivery','reset_liza_password'
   );

ALTER TABLE app_role_permissions
  MODIFY COLUMN permission_name ENUM(
    'view','add','edit','delete','export','submit','check','return','stock_out',
    'manage_users','manage_permissions','manage_mappings','reverse','record_payment',
    'void','view_audit_log','reset_password','deactivate','save_and_quit',
    'manage_maintenance','manage_security_pin_recovery','manage_backup_retention',
    'manage_backup_storage','view_system_diagnostics','view_error_logs'
  ) NOT NULL;


