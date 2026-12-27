-- Store one manually entered control number for each revenue category row.
-- Existing category rows retain their parent collection date and continue to
-- display the parent collection control number as historical fallback.
ALTER TABLE `collection_revenue_items`
  ADD COLUMN `transaction_date` date DEFAULT NULL AFTER `collection_id`,
  ADD COLUMN `control_number` varchar(50) DEFAULT NULL AFTER `transaction_date`;

UPDATE `collection_revenue_items` revenue_item
JOIN `collections` collection_row ON collection_row.id = revenue_item.collection_id
SET revenue_item.transaction_date = collection_row.transaction_date
WHERE revenue_item.transaction_date IS NULL;

ALTER TABLE `collection_revenue_items`
  MODIFY COLUMN `transaction_date` date NOT NULL,
  ADD UNIQUE KEY `uq_cri_date_control_number` (`transaction_date`,`control_number`);
