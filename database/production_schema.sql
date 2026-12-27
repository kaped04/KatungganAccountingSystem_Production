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
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_target_role` (`target_role`,`is_read`,`created_at`),
  KEY `idx_target_user` (`target_user_id`,`is_read`,`created_at`)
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
  `permission_name` enum('view','add','edit','delete','export','submit','check','return','stock_in','stock_out','receive_delivery','manage_users','manage_permissions','manage_accounts','manage_mappings','post','reverse','record_payment','void','adjust_stock','manage_catalog','view_audit_log','approve_excess_delivery','approve_refund','reset_liza_password','reset_password','deactivate','save_and_quit','manage_maintenance','manage_security_pin_recovery','manage_backup_retention','manage_backup_storage','view_system_diagnostics','view_error_logs') NOT NULL,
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
  `profile_photo_path` varchar(64) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `last_login` datetime DEFAULT NULL,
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
  UNIQUE KEY `uq_collections_date_control_number` (`transaction_date`,`control_number`),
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
  UNIQUE KEY `uq_cri_date_control_number` (`transaction_date`,`control_number`),
  UNIQUE KEY `uq_cri_report_control_number` (`report_id`,`control_number_key`),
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
  `status` enum('Open','Submitted','Checked','Returned for Correction') NOT NULL DEFAULT 'Open',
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
  UNIQUE KEY `uq_expenses_bank_check` (`bank_name`,`bank_account_number`,`check_number`),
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
  `status` enum('Active Deposit','Earned','Cancelled','Refunded','Partially Refunded') NOT NULL DEFAULT 'Active Deposit',
  `is_non_refundable` tinyint(1) NOT NULL DEFAULT 1,
  `retained_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `cancellation_date` date DEFAULT NULL,
  `cancelled_by` varchar(100) DEFAULT NULL,
  `cancellation_reason` text DEFAULT NULL,
  `cancellation_revenue_confirmed` tinyint(1) NOT NULL DEFAULT 0,
  `refund_status` enum('No Refund Requested','Pending Review','Approved','Rejected','Partially Refunded','Fully Refunded') NOT NULL DEFAULT 'No Refund Requested',
  `refund_exception_category` enum('Severe Weather / Resort Closure','Safety Concerns','Resort-Initiated Cancellation','Medical or Family Emergency','Other Approved Emergency') DEFAULT NULL,
  `refund_requested_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `refund_approved_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `refund_actual_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `refund_reason` text DEFAULT NULL,
  `refund_supporting_notes` text DEFAULT NULL,
  `refund_requested_by` varchar(100) DEFAULT NULL,
  `refund_requested_at` datetime DEFAULT NULL,
  `refund_reviewed_by` varchar(100) DEFAULT NULL,
  `refund_reviewed_at` datetime DEFAULT NULL,
  `refund_review_notes` text DEFAULT NULL,
  `refund_paid_at` datetime DEFAULT NULL,
  `refund_paid_by` varchar(100) DEFAULT NULL,
  `refund_payment_method` enum('Cash','Card','GCash','Online','Check','Other') DEFAULT NULL,
  `refund_payment_reference` varchar(100) DEFAULT NULL,
  `service_earned_date` date DEFAULT NULL,
  `service_earned_by` varchar(100) DEFAULT NULL,
  `recorded_by` varchar(100) NOT NULL,
  `remarks` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `deposit_number` (`deposit_number`),
  KEY `idx_gd_status` (`status`),
  KEY `idx_gd_refund_status` (`refund_status`),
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
  `closed_by` varchar(100) DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `close_reason` varchar(255) DEFAULT NULL,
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

-- Table: supplier_payments

CREATE TABLE `supplier_payments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int(10) unsigned DEFAULT NULL,
  `receipt_id` int(10) unsigned DEFAULT NULL,
  `payment_reference` varchar(100) NOT NULL,
  `payment_date` date NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `payment_method` enum('Cash','Card','Bank Transfer','GCash','Online','Check','Other','Security Bank','Maya') NOT NULL DEFAULT 'Other',
  `payment_key` char(64) NOT NULL,
  `remarks` text DEFAULT NULL,
  `recorded_by` varchar(100) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_key` (`payment_key`),
  KEY `idx_payment_invoice` (`invoice_id`),
  KEY `idx_payment_date` (`payment_date`),
  KEY `idx_payment_receipt` (`receipt_id`),
  CONSTRAINT `fk_payment_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `supplier_invoices` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_payment_receipt` FOREIGN KEY (`receipt_id`) REFERENCES `stock_receipts` (`id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;


