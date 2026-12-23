# Katunggan Cove Resort Management & Accounting System

PHP and MariaDB application for resort operations, accounting, inventory,
collections, purchasing, and reporting.

## Installation and operation

- Start with [Deployment Preparation](./DEPLOYMENT.md).
- For schema, seed, migration, and database backup guidance, see
  [Database instructions](./database/README.md).
- Configure Apache to use `public/` as its document root. Keep project
  configuration and database files outside the web root.
- Do not run database-backed tests against the production database.

## Project structure

- `app/` — authentication, database access, permissions, and shared services.
- `database/` — maintained schema, baseline seed, deployment export, and
  migration files.
- `public/` — web entry points, user interface assets, and pages.
- `storage/` — runtime upload and backup locations; preserve its subfolders.
- The test and diagnostic suite is archived outside the production project.
  See the [test-folder cleanup report](./PROJECT_TEST_FOLDER_CLEANUP_REPORT.md)
  before restoring or running any archived script.

See the current [project cleanup report](./PROJECT_CLEANUP_REPORT.md),
[file removal log](./PROJECT_FILE_REMOVAL_LOG.md), and
[updated project structure](./UPDATED_PROJECT_STRUCTURE.md) for the cleanup
record. The [second-pass test/debug review](./PROJECT_TEST_DEBUG_SECOND_PASS_REPORT.md)
records the remaining related paths and why they were retained.
