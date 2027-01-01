# Deployment Preparation and Safety

## Deployment status

Do not deploy this workspace to the resort production PC until its operating
system and PHP/MariaDB versions are confirmed and upgraded to supported
releases. The currently inspected local XAMPP environment is Windows 10 Pro
version 1709 (build 16299), PHP 8.2.12, and MariaDB 10.4.32. Those are not a
supported production baseline as of January 2027. The resort PC itself could
not be inspected, so its versions and settings remain unverified.

Use a supported Windows release on supported hardware, then install maintained
PHP and MariaDB releases. Validate the application against that exact runtime
in an isolated staging copy before deployment. Because `app/database.php`
rejects database names other than `katunggan_accounting_production`, staging
must use a separate isolated database server/instance where that name points
only to disposable staging data. Do not remove the guard or point staging at
production. Do not upgrade the existing resort PC or its services in place as
part of this source review.

## Database

The consolidated fresh-install export is
[`database/katunggan_accounting_production.sql`](./database/katunggan_accounting_production.sql).
It combines [`database/production_schema.sql`](./database/production_schema.sql)
and [`database/production_baseline_seed.sql`](./database/production_baseline_seed.sql),
creates 33 application tables, and inserts reference data. It does not create
user accounts or operational transactions.

**Fresh install only:** import it into a new, empty staging or production
database. Never import it over an active installation. It creates/selects
`katunggan_accounting_production`; the MariaDB account needs permission to
create that database, or an empty database with that exact name must be created
first.

For an existing installation, first create and verify a restorable backup.
Compare its schema with the current application and apply only migrations that
are missing. Review each migration before applying it. In particular, the
inventory category lookup migration is
[`database/migrations/20270101_inventory_categories.sql`](./database/migrations/20270101_inventory_categories.sql).
Do not run all historical migration files indiscriminately. Never use the
fresh-install export to upgrade an existing database.

## Application and web server

Set `DB_HOST`, `DB_PORT`, `DB_USER`, and `DB_PASS`, or provide an
untracked `app/config.local.php`. The database name is intentionally fixed to
`katunggan_accounting_production` by `app/database.php`. Configure a
dedicated least-privilege MariaDB account; do not deploy with the local XAMPP
default `root`/empty-password configuration.

Configure Apache's document root to the project's `public/` directory. The
project root also now contains an access rule that denies HTTP access to files
outside `public/`; keep that rule and verify the actual virtual-host
configuration. Keep database exports, source, logs, and backups outside the
public document root. Never commit production credentials.

## Backups and scheduled maintenance

Use the application's backup feature or CLI backup runner. On Windows, the
configured backup directory is `C:\KatungganSecureBackups`, outside
`htdocs`. Verify each backup archive and its recorded hash before relying on
it. Create and verify a fresh backup on the target server immediately before
deployment.

The notification cleanup runner is `app/cron/notifications.php`. Schedule it
in Windows Task Scheduler using the PHP executable from the installed XAMPP
directory, with the project directory as the working directory. Run it daily
during a low-traffic period. The script uses a database lock and is safe to
invoke repeatedly. Confirm the task's service account can read the project and
connect to the database. Do not schedule it until the deployed PHP/database
runtime has passed staging validation.

## Initial administrator and users

The fresh-install seed contains roles and permission definitions but no user
accounts. Create the initial administrator through the server-authorized setup
or recovery workflow, then create employee accounts through Settings. Assign
users to roles; effective access must follow the database-backed role and
permissions. Do not provision permissions or exceptions by employee identity.

## Verification checklist

1. Confirm the target server OS, PHP, MariaDB, Apache, extensions, timezone, and
   writable storage paths.
2. Confirm the database name and dedicated database account.
3. Import the export into a fresh isolated database and verify all 33 tables,
   indexes, foreign keys, and baseline reference data.
4. For an existing database, compare schema and apply only reviewed missing
   migrations after a verified backup.
5. Create test accounts and verify role access, authentication, and protected
   actions in staging.
6. Exercise collections, shift summaries, expenses, purchasing, inventory,
   journal posting, and reports with disposable staging data.
7. Verify journal debit/credit balances, stock changes, and foreign-key
   integrity.
8. Verify backups, restoration into a disposable database, and the scheduled
   notification cleanup task.
9. Obtain explicit client approval before live deployment.

Do not run database-backed tests against the production database. The former
test and diagnostic suite is archived outside the production project under
`C:\KatungganSecureBackups\project_test_cleanup_precleanup_20261223_233100\archived_testing_files\tests`.
Some archived scripts use the production-only database connection and can
write or delete records. Review them and configure an isolated disposable
staging database before running any test.

## Current environment compatibility

The local review environment reports Windows 10 Pro version 1709/build 16299,
PHP 8.2.12, and MariaDB 10.4.32. The resort PC was not available for direct
inspection. Confirm and document its actual environment separately. Do not
treat the local XAMPP versions as evidence of what is installed on the resort
PC.
