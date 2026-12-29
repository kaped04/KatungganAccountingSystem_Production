-- Goods Receipt expense recognition and inventory category mappings.
-- Apply once to the application database before deploying the PHP changes.
-- Existing posted journal entries and inventory movements are not rewritten.

CREATE TABLE IF NOT EXISTS inventory_categories (
    category_name varchar(100) NOT NULL,
    expense_category varchar(100) DEFAULT NULL,
    is_active tinyint(1) NOT NULL DEFAULT 1,
    created_at timestamp NOT NULL DEFAULT current_timestamp(),
    updated_at timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (category_name),
    KEY idx_inventory_categories_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO inventory_categories (category_name, expense_category, is_active) VALUES
('Food & Kitchen Ingredients', 'Food Supplies and Ingredients', 1),
('Beverage & Bar', 'Beverage Supplies', 1),
('Room Supplies & Linens', 'Room Supplies and Guest Amenities', 1),
('Guest Amenities', 'Room Supplies and Guest Amenities', 1),
('Maintenance & Cleaning', 'Miscellaneous Operating Expense', 1),
('Pool & Grounds', 'Pool and Recreation Supplies', 1),
('Souvenir', 'Souvenir Costs', 1)
ON DUPLICATE KEY UPDATE
    expense_category = VALUES(expense_category),
    is_active = VALUES(is_active);

-- Reuse the active card clearing account already configured for Collections when
-- Purchases Payment does not yet have its own Card mapping.
INSERT IGNORE INTO accounting_category_mappings
    (module_name,transaction_category,account_role,account_id,description,is_active)
SELECT 'Purchases Payment','Card','ASSET',m.account_id,
       'Goods Receipt card payments use the configured card clearing account',1
FROM accounting_category_mappings m
WHERE m.module_name='Collections Payment' AND m.transaction_category='Card'
  AND m.account_role='ASSET' AND m.is_active=1
LIMIT 1;

-- Keep historical categories and their item records visible for audit, but retire
-- unsupported/unknown categories from new item creation until an Admin maps them.
INSERT IGNORE INTO inventory_categories (category_name, expense_category, is_active)
SELECT DISTINCT TRIM(category), NULL, 0
FROM inventory_items
WHERE category IS NOT NULL AND TRIM(category) <> ''
  AND TRIM(category) NOT IN (
    'Food & Kitchen Ingredients', 'Beverage & Bar', 'Room Supplies & Linens',
    'Guest Amenities', 'Maintenance & Cleaning', 'Pool & Grounds', 'Souvenir'
  );

-- The live catalog inspection found one clearly classifiable Hardwares item:
-- Nail is a maintenance supply. Preserve its item/receipt/movement IDs and audit
-- the category change before updating its catalog classification.
INSERT INTO audit_log (user_id,actor,action,entity,record_id,details,created_at)
SELECT NULL,'System [Inventory Category Migration]','Reclassify Inventory Category','inventory_items',ii.id,
       JSON_OBJECT('name',ii.name,'before_category',ii.category,'after_category','Maintenance & Cleaning',
                   'reason','Nail is a maintenance supply'),NOW()
FROM inventory_items ii
WHERE LOWER(TRIM(ii.name))='nail' AND LOWER(TRIM(ii.category))='hardwares';

UPDATE inventory_items
SET category='Maintenance & Cleaning',updated_at=NOW()
WHERE LOWER(TRIM(name))='nail' AND LOWER(TRIM(category))='hardwares';

ALTER TABLE expenses
    MODIFY classification enum('OPEX','COS','Inventory Purchases') NOT NULL,
    MODIFY payee varchar(1000) DEFAULT NULL,
    MODIFY payment_method enum('Cash','Card','Online','Check','Credit Card','GCash','Bank Transfer','Maya','Unpaid') NOT NULL,
    ADD COLUMN source_receipt_id int(10) unsigned DEFAULT NULL AFTER submission_token,
    ADD COLUMN source_receipt_category varchar(100) DEFAULT NULL AFTER source_receipt_id,
    ADD UNIQUE KEY uq_expense_receipt_category (source_receipt_id, source_receipt_category),
    ADD KEY idx_expense_source_receipt (source_receipt_id),
    ADD CONSTRAINT fk_expense_source_receipt FOREIGN KEY (source_receipt_id)
        REFERENCES stock_receipts (id) ON UPDATE CASCADE ON DELETE RESTRICT;
