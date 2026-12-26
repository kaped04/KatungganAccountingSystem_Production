# Deployment Preparation

## Database

Use a new, empty MariaDB database named `katunggan_accounting_production`.
The consolidated fresh-install export is
[`database/katunggan_accounting_production.sql`](./database/katunggan_accounting_production.sql).
It contains the schema and baseline reference data, but no users or operational
transactions.

Before importing, check whether the target database already exists:

```sql
SELECT SCHEMA_NAME
FROM information_schema.SCHEMATA
WHERE SCHEMA_NAME = 'katunggan_accounting_production';
```

If it exists, stop and verify that it is an empty staging database. Never import
the fresh-install export over an active installation. The export creates and
selects `katunggan_accounting_production`; the MariaDB account therefore needs
permission to create that database, or it must be created empty first.

Import with phpMyAdmin into a new database, or from a command prompt:

```bash
mysql -u <database_user> -p < database/katunggan_accounting_production.sql
```

For an existing deployment, back it up first and apply only its missing
migrations. Migration `029_daily_collection_register.sql` upgrades an older
daily collection register. Migration `030_expense_voucher_date.sql` adds a
nullable Cash Voucher date without changing existing expense dates. Apply
missing migrations before deploying code that uses their fields. The current
fresh-install export already includes both changes.

## Application configuration

Set `DB_HOST`, `DB_PORT`, `DB_USER`, and `DB_PASS`, or use an untracked
`app/config.local.php` override. The database name is intentionally fixed to
`katunggan_accounting_production` by `app/database.php` to prevent accidental
connection to another system. A hosting provider that requires a prefixed
database name needs an explicit, reviewed change to that guard before
deployment.

Never commit production credentials. Configure Apache's document root to the
project's `public/` directory; the project root and database files must not be
web-accessible.

## Backups

Use the application's backup feature or CLI runner. On Windows, the preferred
backup directory is `C:\KatungganSecureBackups`, outside `htdocs`; Linux
deployments use a directory outside `public_html` when available. Verify the
backup file before relying on it for restoration.

## Initial administrator and users

No user accounts are seeded. Use the server-authorized setup page or
`app/cli_admin_recovery.php` to create the initial administrator. Create
employee accounts individually from Settings with administrator-controlled
temporary passwords.

## Production administration hierarchy

Before deploying the administration hierarchy, create and verify a restorable
production backup, test `database/migrations/20261224_admin_security_hierarchy.sql`
against an isolated restore, and apply that migration only to
`katunggan_accounting_production`. Then run
`php app/cli_provision_it_super_admin.php` locally on the server to provision
`sgayonoche.admin`; the command refuses any other database and generates a
one-time password for the local terminal. Do not copy that password into
source code, logs, or chat. Tin must change her individually provisioned
Security PIN before using password-reset or restore actions.

The business Admin can administer operational users and permissions but cannot
access technical maintenance controls or backup configuration. Only the
designated IT Super Admin can change maintenance mode and technical backup
settings. Restore is limited to verified server-side production archives that
include the currently designated IT account and the security hierarchy.

## Verification checklist

1. Confirm the database name and PHP/PDO connection.
2. Import the export into a fresh MariaDB database and verify tables, indexes,
   foreign keys, and baseline reference data.
3. Create the initial administrator and verify authentication and permissions.
4. Test collections, shift summaries, expenses, purchasing, inventory, journal
   posting, and reports against a disposable staging database.
5. Verify journal debit/credit balances and foreign-key integrity.
6. Obtain explicit client approval before live deployment.

Do not run database-backed tests against the production database. The former
test and diagnostic suite is archived outside the production project under
`C:\KatungganSecureBackups\project_test_cleanup_precleanup_20261223_233100\archived_testing_files\tests`.
Several scripts use the production-only database connection and write or
delete records. Restore and run tests only after reviewing them and configuring
an isolated, disposable staging database. The production project deliberately
does not contain the test suite.
