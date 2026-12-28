-- Control numbers are descriptive references and may legitimately repeat.
-- Drop these unique indexes conditionally because some installations were
-- created from schema snapshots that did not contain every index.
SET @drop_collection_control_index = (
  SELECT IF(COUNT(*) > 0,
    'ALTER TABLE `collections` DROP INDEX `uq_collections_date_control_number`',
    'SELECT 1')
  FROM information_schema.statistics
  WHERE table_schema = DATABASE()
    AND table_name = 'collections'
    AND index_name = 'uq_collections_date_control_number'
);
PREPARE drop_collection_control_index FROM @drop_collection_control_index;
EXECUTE drop_collection_control_index;
DEALLOCATE PREPARE drop_collection_control_index;

SET @drop_category_date_control_index = (
  SELECT IF(COUNT(*) > 0,
    'ALTER TABLE `collection_revenue_items` DROP INDEX `uq_cri_date_control_number`',
    'SELECT 1')
  FROM information_schema.statistics
  WHERE table_schema = DATABASE()
    AND table_name = 'collection_revenue_items'
    AND index_name = 'uq_cri_date_control_number'
);
PREPARE drop_category_date_control_index FROM @drop_category_date_control_index;
EXECUTE drop_category_date_control_index;
DEALLOCATE PREPARE drop_category_date_control_index;

SET @drop_report_control_index = (
  SELECT IF(COUNT(*) > 0,
    'ALTER TABLE `collection_revenue_items` DROP INDEX `uq_cri_report_control_number`',
    'SELECT 1')
  FROM information_schema.statistics
  WHERE table_schema = DATABASE()
    AND table_name = 'collection_revenue_items'
    AND index_name = 'uq_cri_report_control_number'
);
PREPARE drop_report_control_index FROM @drop_report_control_index;
EXECUTE drop_report_control_index;
DEALLOCATE PREPARE drop_report_control_index;
