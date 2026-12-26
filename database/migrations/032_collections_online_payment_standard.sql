-- Collections & Revenue payment-method consolidation.
-- Before applying, take and verify a full database backup.
-- All data updates below are transactional. MariaDB DDL auto-commits, so a
-- failed DDL phase is rolled back by restoring the verified pre-migration dump.

START TRANSACTION;

-- Rebuild allocations only for single-item collections with no allocation
-- rows. This preserves legacy one-method records without inventing splits for
-- multi-category receipts.
INSERT IGNORE INTO collection_revenue_item_payments (revenue_item_id, payment_method, amount)
SELECT ri.id, 'Cash',
       CASE WHEN COALESCE(c.cash_amount + c.card_amount + c.online_amount + c.bank_transfer_amount, 0) > 0
            THEN c.cash_amount
            WHEN c.payment_method = 'Cash' THEN c.amount ELSE 0 END
FROM collection_revenue_items ri
JOIN collections c ON c.id = ri.collection_id
WHERE (SELECT COUNT(*) FROM collection_revenue_items items WHERE items.collection_id = ri.collection_id) = 1
  AND NOT EXISTS (SELECT 1 FROM collection_revenue_item_payments p WHERE p.revenue_item_id = ri.id)
  AND CASE WHEN COALESCE(c.cash_amount + c.card_amount + c.online_amount + c.bank_transfer_amount, 0) > 0
           THEN c.cash_amount WHEN c.payment_method = 'Cash' THEN c.amount ELSE 0 END > 0
UNION ALL
SELECT ri.id, 'Card',
       CASE WHEN COALESCE(c.cash_amount + c.card_amount + c.online_amount + c.bank_transfer_amount, 0) > 0
            THEN c.card_amount
            WHEN c.payment_method = 'Card' THEN c.amount ELSE 0 END
FROM collection_revenue_items ri
JOIN collections c ON c.id = ri.collection_id
WHERE (SELECT COUNT(*) FROM collection_revenue_items items WHERE items.collection_id = ri.collection_id) = 1
  AND NOT EXISTS (SELECT 1 FROM collection_revenue_item_payments p WHERE p.revenue_item_id = ri.id)
  AND CASE WHEN COALESCE(c.cash_amount + c.card_amount + c.online_amount + c.bank_transfer_amount, 0) > 0
           THEN c.card_amount WHEN c.payment_method = 'Card' THEN c.amount ELSE 0 END > 0
UNION ALL
SELECT ri.id, 'Online',
       CASE WHEN COALESCE(c.cash_amount + c.card_amount + c.online_amount + c.bank_transfer_amount, 0) > 0
            THEN c.online_amount + c.bank_transfer_amount
            WHEN c.payment_method IN ('Online', 'Bank Transfer') THEN c.amount ELSE 0 END
FROM collection_revenue_items ri
JOIN collections c ON c.id = ri.collection_id
WHERE (SELECT COUNT(*) FROM collection_revenue_items items WHERE items.collection_id = ri.collection_id) = 1
  AND NOT EXISTS (SELECT 1 FROM collection_revenue_item_payments p WHERE p.revenue_item_id = ri.id)
  AND CASE WHEN COALESCE(c.cash_amount + c.card_amount + c.online_amount + c.bank_transfer_amount, 0) > 0
           THEN c.online_amount + c.bank_transfer_amount
           WHEN c.payment_method IN ('Online', 'Bank Transfer') THEN c.amount ELSE 0 END > 0;

-- Merge per-category allocations, adding amounts if an Online allocation exists.
INSERT INTO collection_revenue_item_payments (revenue_item_id, payment_method, amount)
SELECT legacy_payment.revenue_item_id, 'Online', legacy_payment.amount
FROM collection_revenue_item_payments AS legacy_payment
WHERE legacy_payment.payment_method = 'Bank Transfer'
ON DUPLICATE KEY UPDATE amount = collection_revenue_item_payments.amount + VALUES(amount);
DELETE FROM collection_revenue_item_payments WHERE payment_method = 'Bank Transfer';

-- Preserve the original receipt total while moving the full payment amount.
UPDATE collections
SET online_amount = ROUND(COALESCE(online_amount, 0) + COALESCE(bank_transfer_amount, 0), 2),
    bank_transfer_amount = 0,
    payment_method = CASE WHEN payment_method = 'Bank Transfer' THEN 'Online' ELSE payment_method END;

UPDATE guest_deposits SET payment_method = 'Online' WHERE payment_method = 'Bank Transfer';
UPDATE guest_deposits SET refund_payment_method = 'Online' WHERE refund_payment_method = 'Bank Transfer';

-- Reclassify historical collection and guest-deposit journal lines. Debit and
-- credit amounts stay unchanged; reversed entries follow their original source.
UPDATE journal_entry_lines jel
JOIN journal_entries je ON je.id = jel.journal_entry_id
LEFT JOIN journal_entries original_je ON original_je.id = je.reversal_of_id
JOIN accounting_category_mappings online_map
  ON online_map.module_name = CASE
       WHEN COALESCE(NULLIF(je.source_table, ''), original_je.source_table) = 'collections' THEN 'Collections Payment'
       ELSE 'Guest Deposits Payment'
     END
 AND online_map.transaction_category = 'Online'
 AND online_map.account_role = 'ASSET'
SET jel.account_id = online_map.account_id,
    jel.line_description = REPLACE(jel.line_description, 'Bank Transfer', 'Online')
WHERE COALESCE(NULLIF(je.source_table, ''), original_je.source_table) IN ('collections', 'guest_deposits')
  AND jel.line_description LIKE '%Bank Transfer%';

-- The online mapping is retained; legacy separate mappings are removed.
DELETE FROM accounting_category_mappings
WHERE module_name IN ('Collections Payment', 'Guest Deposits Payment')
  AND transaction_category = 'Bank Transfer';

COMMIT;

-- These ALTER statements are intentionally after the transactional data phase.
-- Re-running after a DDL error is safe only after restoring the verified backup.
ALTER TABLE collections
  MODIFY COLUMN payment_method ENUM('Cash','Card','Online','Multiple') NOT NULL,
  DROP COLUMN bank_transfer_amount;

ALTER TABLE collection_revenue_item_payments
  MODIFY COLUMN payment_method ENUM('Cash','Card','Online') NOT NULL;

ALTER TABLE guest_deposits
  MODIFY COLUMN payment_method ENUM('Cash','Card','GCash','Online','Check','Other') NOT NULL DEFAULT 'Cash',
  MODIFY COLUMN refund_payment_method ENUM('Cash','Card','GCash','Online','Check','Other') DEFAULT NULL;
