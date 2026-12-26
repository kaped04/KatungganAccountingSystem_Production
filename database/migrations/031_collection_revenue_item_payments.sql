-- Per-category payment allocations for Collections & Revenue.
-- Existing collection totals remain valid and are derived from these allocations.

CREATE TABLE IF NOT EXISTS `collection_revenue_item_payments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `revenue_item_id` int unsigned NOT NULL,
  `payment_method` enum('Cash','Card','Online','Bank Transfer') NOT NULL,
  `amount` decimal(12,2) NOT NULL DEFAULT 0.00,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_revenue_item_payment` (`revenue_item_id`,`payment_method`),
  KEY `idx_revenue_item_payment_method` (`payment_method`),
  CONSTRAINT `fk_revenue_item_payment_item`
    FOREIGN KEY (`revenue_item_id`) REFERENCES `collection_revenue_items` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Preserve known legacy allocations when a collection has exactly one revenue item.
-- Multi-category legacy records remain untouched because their historical method
-- splits cannot be attributed to categories without inventing information.
INSERT IGNORE INTO `collection_revenue_item_payments` (`revenue_item_id`, `payment_method`, `amount`)
SELECT ri.id, 'Cash', c.cash_amount
FROM collection_revenue_items ri
JOIN collections c ON c.id = ri.collection_id
WHERE c.cash_amount > 0
  AND ROUND(c.cash_amount + c.card_amount + c.online_amount + c.bank_transfer_amount, 2) = ROUND(ri.amount, 2)
  AND (SELECT COUNT(*) FROM collection_revenue_items items WHERE items.collection_id = ri.collection_id) = 1
UNION ALL
SELECT ri.id, 'Card', c.card_amount
FROM collection_revenue_items ri
JOIN collections c ON c.id = ri.collection_id
WHERE c.card_amount > 0
  AND ROUND(c.cash_amount + c.card_amount + c.online_amount + c.bank_transfer_amount, 2) = ROUND(ri.amount, 2)
  AND (SELECT COUNT(*) FROM collection_revenue_items items WHERE items.collection_id = ri.collection_id) = 1
UNION ALL
SELECT ri.id, 'Online', c.online_amount
FROM collection_revenue_items ri
JOIN collections c ON c.id = ri.collection_id
WHERE c.online_amount > 0
  AND ROUND(c.cash_amount + c.card_amount + c.online_amount + c.bank_transfer_amount, 2) = ROUND(ri.amount, 2)
  AND (SELECT COUNT(*) FROM collection_revenue_items items WHERE items.collection_id = ri.collection_id) = 1
UNION ALL
SELECT ri.id, 'Bank Transfer', c.bank_transfer_amount
FROM collection_revenue_items ri
JOIN collections c ON c.id = ri.collection_id
WHERE c.bank_transfer_amount > 0
  AND ROUND(c.cash_amount + c.card_amount + c.online_amount + c.bank_transfer_amount, 2) = ROUND(ri.amount, 2)
  AND (SELECT COUNT(*) FROM collection_revenue_items items WHERE items.collection_id = ri.collection_id) = 1;
