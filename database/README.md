# Database

The application uses the MariaDB database `katunggan_accounting_production`.
The production connection deliberately rejects any other database name.

## Fresh installation

Import [`katunggan_accounting_production.sql`](./katunggan_accounting_production.sql)
into a new, empty MariaDB database. The export creates the database if needed,
creates the 28 application tables and their indexes/foreign keys, and seeds
reference data (roles, permissions, chart of accounts, mappings, and settings).
It does not create user accounts or operational transactions.

Do not import the fresh-install export over an existing installation. Use the
application's initial setup flow to create the first administrator, then create
employee accounts from Settings.

The export is assembled from [`production_schema.sql`](./production_schema.sql)
and [`production_baseline_seed.sql`](./production_baseline_seed.sql); those two
files remain the maintained schema and seed components.

## Existing installations

Take and verify a database backup before applying any migration. Apply only a
migration that is missing from that installation. The active
[`migrations/029_daily_collection_register.sql`](./migrations/029_daily_collection_register.sql)
is for older databases that lack collection department attribution and the
date/control-number unique key; both are already present in the fresh-install
schema. [`migrations/032_bank_maya_gl_mappings.sql`](./migrations/032_bank_maya_gl_mappings.sql)
adds separate Security Bank and Maya asset mappings for expense and receipt
posting. The fresh-install schema and seed already include these accounts and
mappings. [`migrations/033_expense_payment_reference_scopes.sql`](./migrations/033_expense_payment_reference_scopes.sql)
stores Maya transaction references separately and scopes check-number uniqueness
to the bank and account number without changing existing expense rows.
[`migrations/034_receipt_payment_accounts.sql`](./migrations/034_receipt_payment_accounts.sql)
adds explicit paid receipt account storage and Security Bank/Maya purchase-payment
mappings without changing existing receipt history.

One-off legacy migration and account-seeding files are not part of the current
fresh-install or production deployment workflow. Do not run archived seeders
or migrations without reviewing their purpose and the target database first.

## Backups and access

Use the Settings backup feature or the CLI backup runner. Backups are stored
outside the web root when possible. The `database/` directory is denied direct
web access; configure Apache's document root to the project's `public/`
directory as well.
