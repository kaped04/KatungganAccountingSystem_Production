-- Ensure Inventory Management has its category lookup on older installations.
-- Existing category mappings are never overwritten; historical item categories
-- absent from the lookup are retained as inactive records for display/history.
CREATE TABLE IF NOT EXISTS `inventory_categories` (
  `category_name` varchar(100) NOT NULL,
  `expense_category` varchar(100) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`category_name`),
  KEY `idx_inventory_categories_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `inventory_categories` (`category_name`, `expense_category`, `is_active`) VALUES
('Food & Kitchen Ingredients', 'Food Supplies and Ingredients', 1),
('Beverage & Bar', 'Beverage Supplies', 1),
('Room Supplies & Linens', 'Room Supplies and Guest Amenities', 1),
('Guest Amenities', 'Room Supplies and Guest Amenities', 1),
('Maintenance & Cleaning', 'Miscellaneous Operating Expense', 1),
('Pool & Grounds', 'Pool and Recreation Supplies', 1),
('Souvenir', 'Souvenir Costs', 1);

INSERT IGNORE INTO `inventory_categories` (`category_name`, `expense_category`, `is_active`)
SELECT DISTINCT TRIM(`category`), NULL, 0
FROM `inventory_items`
WHERE `category` IS NOT NULL
  AND TRIM(`category`) <> ''
  AND TRIM(`category`) NOT IN (
    'Food & Kitchen Ingredients', 'Beverage & Bar', 'Room Supplies & Linens',
    'Guest Amenities', 'Maintenance & Cleaning', 'Pool & Grounds', 'Souvenir'
  );
