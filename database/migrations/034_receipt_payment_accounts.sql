-- Store an explicitly selected cash/bank Asset account for paid receipts that
-- use an organization-specific payment method. Existing receipts stay intact.
ALTER TABLE `stock_receipts`
  ADD COLUMN `payment_account_id` int(10) unsigned DEFAULT NULL AFTER `payment_method`,
  ADD KEY `idx_receipt_payment_account` (`payment_account_id`),
  ADD CONSTRAINT `fk_receipt_payment_account`
    FOREIGN KEY (`payment_account_id`) REFERENCES `chart_of_accounts` (`id`)
    ON UPDATE CASCADE;

ALTER TABLE `supplier_payments`
  MODIFY COLUMN `payment_method` enum('Cash','Card','Bank Transfer','GCash','Online','Check','Other','Security Bank','Maya') NOT NULL DEFAULT 'Other';

INSERT INTO `accounting_category_mappings`
  (`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Purchases Payment','Security Bank','ASSET',c.`id`,'Security Bank payments recorded on goods receipts',1
FROM `chart_of_accounts` c WHERE c.`account_name`='Cash in Bank – Security Bank' AND c.`is_active`=1
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`),`description`=VALUES(`description`),`is_active`=1;

INSERT INTO `accounting_category_mappings`
  (`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Purchases Payment','Maya','ASSET',c.`id`,'Maya payments recorded on goods receipts',1
FROM `chart_of_accounts` c WHERE c.`account_name`='Cash in Bank – Maya' AND c.`is_active`=1
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`),`description`=VALUES(`description`),`is_active`=1;
