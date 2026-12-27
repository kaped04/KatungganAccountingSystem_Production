-- Per-category control numbers for Shift Reports (Collections & Revenue).
--
-- One Shift Report may contain one or many revenue categories. Each revenue
-- category row (collection_revenue_items) now carries its own manually entered
-- control number, linked to its parent collection and parent shift report:
--   daily_sales_reports (1) -> collections (1..n) -> collection_revenue_items (1..n)
--   collection_revenue_items: id, report_id, collection_id, control_number
--
-- Historical rows keep their existing values: existing revenue items inherit the
-- control number of their parent collection/receipt, so historical reports, the
-- shift report details, register, and exports keep displaying the same numbers.
-- Nothing is auto-generated at save time. The application validates that a
-- control number is unique inside a Shift Report; the database enforces the
-- same rule through the unique (report_id, control_number_key) key. Only
-- historical category rows that already reused a control number inside the same
-- business date are marked as legacy duplicates so the constraint can be added
-- without deleting or merging any record.

START TRANSACTION;

ALTER TABLE `collection_revenue_items`
  ADD COLUMN `report_id` int(10) unsigned DEFAULT NULL AFTER `id`,
  ADD COLUMN `control_number` varchar(50) DEFAULT NULL AFTER `collection_id`,
  ADD COLUMN `control_number_key` varchar(50) GENERATED ALWAYS AS (UPPER(TRIM(`control_number`))) STORED AFTER `control_number`,
  ADD KEY `idx_cri_report_id` (`report_id`),
  ADD KEY `idx_cri_control_number` (`control_number`),
  ADD CONSTRAINT `fk_cri_daily_sales_reports`
    FOREIGN KEY (`report_id`) REFERENCES `daily_sales_reports` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE;

-- Backfill existing category rows from their parent collection (historical data).
UPDATE `collection_revenue_items` cri
JOIN `collections` c ON c.`id` = cri.`collection_id`
SET cri.`control_number` = COALESCE(NULLIF(TRIM(cri.`control_number`), ''), c.`control_number`),
    cri.`report_id` = COALESCE(cri.`report_id`, c.`daily_sales_report_id`)
WHERE cri.`control_number` IS NULL
   OR TRIM(cri.`control_number`) = ''
   OR cri.`report_id` IS NULL;

-- Collections that predate the category breakdown rows get one category row per
-- collection so every revenue category has a control number row. The row keeps
-- the receipt's historical control number (nothing is generated).
INSERT INTO `collection_revenue_items`
  (`report_id`, `collection_id`, `control_number`, `category`, `other_description`, `amount`)
SELECT c.`daily_sales_report_id`,
       c.`id`,
       c.`control_number`,
       c.`revenue_category`,
       CASE WHEN c.`revenue_category` = 'Others' THEN c.`other_revenue_description` ELSE NULL END,
       c.`amount`
FROM `collections` c
WHERE NOT EXISTS (
    SELECT 1 FROM `collection_revenue_items` existing WHERE existing.`collection_id` = c.`id`
);

-- Historical rows that reused the same control number on the same business date
-- are preserved. Only the category rows that would otherwise violate the new
-- per-date uniqueness are marked, keeping the original number as a prefix.
UPDATE `collection_revenue_items` cri
JOIN (
    SELECT `report_id`, `control_number_key`
    FROM `collection_revenue_items`
    WHERE `report_id` IS NOT NULL
      AND `control_number_key` IS NOT NULL
    GROUP BY `report_id`, `control_number_key`
    HAVING COUNT(*) > 1
) duplicate_keys
  ON duplicate_keys.`report_id` = cri.`report_id`
 AND duplicate_keys.`control_number_key` = cri.`control_number_key`
SET cri.`control_number` = LEFT(CONCAT(TRIM(cri.`control_number`), ' (legacy #', cri.`id`, ')'), 50);

ALTER TABLE `collection_revenue_items`
  ADD UNIQUE KEY `uq_cri_report_control_number` (`report_id`,`control_number_key`);

COMMIT;
