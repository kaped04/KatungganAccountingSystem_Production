# Deployment Preparation

## Database

The production schema and clean baseline seed target only:

- Database: `katunggan_accounting_production`
- Schema: `database/production_schema.sql`
- Seed: `database/production_baseline_seed.sql`

The scripts contain no historical collections, expenses, purchases, inventory movements, journal entries, guest deposits, users, or operational records.

Before import, run:

```sql
SELECT SCHEMA_NAME
FROM information_schema.SCHEMATA
WHERE SCHEMA_NAME = 'katunggan_accounting_production';
```

If the database unexpectedly exists, stop and obtain approval before overwriting or modifying it.

Import in a new MariaDB/MySQL environment:

```bash
mysql -u <database_user> -p < database/production_schema.sql
mysql -u <database_user> -p katunggan_accounting_production < database/production_baseline_seed.sql
```

Do not use the original `katunggan_accounting` database.

## Application Configuration

Set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASS`, or create an untracked `app/config.local.php` override. `DB_NAME` must be `katunggan_accounting_production`.

Credentials must not be committed to source control or deployment documentation.

## Backup

Use the application's backup feature. Backups are written under `storage/backups/` using the production database prefix.

Before restoration, verify the SQL file and confirm that the active PDO database is `katunggan_accounting_production`.

## Initial Administrator

No operational users are seeded. Use the server-authorized setup or `app/cli_admin_recovery.php` process to create the initial administrator. Do not create or distribute a shared account.

## Deployment Checklist

1. Confirm the target database name.
2. Confirm PHP/PDO can connect.
3. Import schema and seed.
4. Create the initial administrator.
5. Verify roles and permissions.
6. Test revenue, expenses, purchases, inventory, GL posting, and report totals.
7. Verify journal debit/credit balances.
8. Verify no original-database records or settings are present.
9. Obtain explicit client approval before live deployment.
