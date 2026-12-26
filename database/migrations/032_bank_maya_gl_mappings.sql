-- Add separate Security Bank and Maya accounting accounts and route existing
-- receipt and expense payment sources to the correct asset accounts.
-- Existing accounts with the target names are reused; the legacy combined
-- Security Bank/Maya account and all of its history remain untouched.

INSERT INTO `chart_of_accounts`
  (`account_code`,`account_name`,`account_type`,`report_group`,`normal_balance`,`description`,`is_active`,`is_system`)
SELECT '1012','Cash in Bank – Security Bank','Asset','Balance Sheet','Debit','Security Bank bank account',1,0
WHERE NOT EXISTS (
  SELECT 1 FROM `chart_of_accounts` WHERE `account_name`='Cash in Bank – Security Bank'
)
AND NOT EXISTS (
  SELECT 1 FROM `chart_of_accounts` WHERE `account_code`='1012'
);

INSERT INTO `chart_of_accounts`
  (`account_code`,`account_name`,`account_type`,`report_group`,`normal_balance`,`description`,`is_active`,`is_system`)
SELECT '1013','Cash in Bank – Maya','Asset','Balance Sheet','Debit','Maya e-wallet account',1,0
WHERE NOT EXISTS (
  SELECT 1 FROM `chart_of_accounts` WHERE `account_name`='Cash in Bank – Maya'
)
AND NOT EXISTS (
  SELECT 1 FROM `chart_of_accounts` WHERE `account_code`='1013'
);

INSERT INTO `accounting_category_mappings`
  (`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Expenses Payment','Maya','ASSET',c.`id`,'Maya e-wallet expense payments',1
FROM `chart_of_accounts` c WHERE c.`account_name` LIKE 'Cash in Bank%Maya' AND c.`account_name` NOT LIKE '%Security Bank%'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`),`description`=VALUES(`description`),`is_active`=1;

INSERT INTO `accounting_category_mappings`
  (`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Expenses Payment','Check Voucher - Security Bank','ASSET',c.`id`,'Security Bank check voucher payments',1
FROM `chart_of_accounts` c WHERE c.`account_name` LIKE 'Cash in Bank%Security Bank'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`),`description`=VALUES(`description`),`is_active`=1;

INSERT INTO `accounting_category_mappings`
  (`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Expenses Payment','Check Voucher - Maya','ASSET',c.`id`,'Maya check voucher payments',1
FROM `chart_of_accounts` c WHERE c.`account_name` LIKE 'Cash in Bank%Maya' AND c.`account_name` NOT LIKE '%Security Bank%'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`),`description`=VALUES(`description`),`is_active`=1;

INSERT INTO `accounting_category_mappings`
  (`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Collections Payment','Online','ASSET',c.`id`,'Maya receipt payments (existing Online collection source)',1
FROM `chart_of_accounts` c WHERE c.`account_name` LIKE 'Cash in Bank%Maya' AND c.`account_name` NOT LIKE '%Security Bank%'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`),`description`=VALUES(`description`),`is_active`=1;

INSERT INTO `accounting_category_mappings`
  (`module_name`,`transaction_category`,`account_role`,`account_id`,`description`,`is_active`)
SELECT 'Collections Payment','Bank Transfer','ASSET',c.`id`,'Security Bank receipt payments (existing Bank Transfer collection source)',1
FROM `chart_of_accounts` c WHERE c.`account_name` LIKE 'Cash in Bank%Security Bank'
ON DUPLICATE KEY UPDATE `account_id`=VALUES(`account_id`),`description`=VALUES(`description`),`is_active`=1;

ALTER TABLE `expenses`
  MODIFY COLUMN `payment_method` enum('Cash','Card','Online','Check','Credit Card','GCash','Bank Transfer','Maya') NOT NULL;
