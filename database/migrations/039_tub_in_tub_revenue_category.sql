-- Add the Tub in Tub Collections category using the existing Other Revenue account.
-- This changes the category mapping only; it does not alter existing entries.

START TRANSACTION;

INSERT INTO accounting_category_mappings
    (module_name, transaction_category, account_role, account_id, description, is_active)
VALUES
    (
        'Collections',
        'Tub in Tub',
        'REVENUE',
        (
            SELECT id
            FROM chart_of_accounts
            WHERE account_code = '4190'
              AND account_type = 'Revenue'
              AND is_active = 1
            LIMIT 1
        ),
        'Tub in Tub revenue posted to Other Revenue (4190)',
        1
    )
ON DUPLICATE KEY UPDATE
    account_id = VALUES(account_id),
    description = VALUES(description),
    is_active = 1;

COMMIT;
