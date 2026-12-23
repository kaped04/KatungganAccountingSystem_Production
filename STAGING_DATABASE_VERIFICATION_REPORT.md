# Staging Database Verification Report

**Date:** 2026-12-23  
**Project:** `C:\xampp\htdocs\KatungganAccountingSystem_Production`  
**Production database:** `katunggan_accounting_production`  
**Staging database:** `katunggan_accounting_staging`  
**Overall result:** Staging import completed; schema checks passed. One baseline seed-data warning requires review.

## Summary

| Check | Result | Evidence |
|---|---|---|
| MariaDB running | PASS | XAMPP `mysql` service was `Running`; `mysqld` process was present. |
| MariaDB version | PASS | `10.4.32-MariaDB` |
| Production database exists | PASS | Found before import. Its table and FK counts were 28 and 31 both before and after the staging import. No write was issued against production. |
| Staging database created separately | PASS | It did not exist before this task; created as `utf8mb4` / `utf8mb4_unicode_ci` with zero tables before import. |
| Consolidated export imported | PASS WITH WARNING | MariaDB client exit code `0`; no SQL errors. One data truncation warning is detailed below. |
| Tables and foreign keys | PASS | All 28 table names match the export; 31 foreign-key constraints are present. |
| Primary keys and indexes | PASS | All 28 tables have primary keys; 87 secondary indexes match the export. |
| Baseline seed data | PASS WITH WARNING | Expected baseline tables are populated and checked for orphan references; the Guest Deposits account has an invalid empty `report_group`. |
| Production accounts/transactions absent from fresh install | PASS | Export inserts target only reference/configuration tables; staging user and operational records are zero. |
| Deployment SQL unchanged | PASS | SHA-256 before and after import is identical. |

## Server and database checks

- MariaDB was running locally on `127.0.0.1:3306`; version reported by the server: `10.4.32-MariaDB`.
- `katunggan_accounting_production` existed before import. Read-only metadata queries found 28 base tables and 31 foreign-key constraints before import, and the same counts after import.
- `katunggan_accounting_staging` was absent before this task. It was created separately with `utf8mb4_unicode_ci`; it contained zero tables before import.
- The staging import used only `database\katunggan_accounting_production.sql`, not a full production backup.

## Deployment export and import

- File: `C:\xampp\htdocs\KatungganAccountingSystem_Production\database\katunggan_accounting_production.sql`
- Size: 61,178 bytes
- SHA-256 before and after import: `B3976BCE2BBADA012733EAF823DDB7833C19B52DD8F757BC388BEE332D7F814E`
- The export contains production-named `CREATE DATABASE` / `USE` directives. To ensure the import could not select production, only those directives were redirected to `katunggan_accounting_staging` in the in-memory import stream. The export file itself was not edited; its hash and size are unchanged.
- Import exit code: `0`; no SQL errors were reported.
- MariaDB emitted an informational `Note (Code 1007)` because the export's `CREATE DATABASE IF NOT EXISTS` encountered the staging database already created for the import. This was expected.
- MariaDB also emitted **`Warning (Code 1265): Data truncated for column 'report_group' at row 40`**. This is a genuine baseline seed issue, not an import failure. Seed account code `2020` (`Guest Deposits`, Liability) supplies an empty string for `report_group`, but the column is an enum that does not allow an empty value. Staging consequently contains this account with a blank `report_group`. No correction was made to staging or to the export.

## Schema, constraints, keys, and indexes

| Verification | Expected / export | Staging result |
|---|---:|---:|
| Table definitions / base tables | 28 | 28; exact names match |
| Foreign-key definitions / constraints | 31 | 31 |
| Primary-key definitions / tables with a primary key | 28 | 28 |
| Secondary index definitions / indexes | 87 | 87 |
| Total indexes, including primary keys | 115 | 115 |
| Tables missing a primary key | 0 | 0 |

The 31 foreign-key constraints and 31 referenced-column entries are present. Read-only orphan checks on seeded relationships found zero orphaned accounting mappings, role-permission rows, or chart-of-account parent references.

## Baseline seed verification

| Seed table | Staging records |
|---|---:|
| `app_roles` | 4 |
| `app_role_permissions` | 302 |
| `chart_of_accounts` | 44 |
| `accounting_category_mappings` | 73 |
| `app_security_settings` | 4 |

These are baseline roles, permissions, accounts, mappings, and setting keys. The `chart_of_accounts` count includes the seeded Guest Deposits account with the invalid blank `report_group` noted above.

## Staging row counts

| Table | Rows | Table | Rows |
|---|---:|---|---:|
| `accounting_category_mappings` | 73 | `app_notifications` | 0 |
| `app_role_permissions` | 302 | `app_roles` | 4 |
| `app_security_settings` | 4 | `app_user_permissions` | 0 |
| `app_users` | 0 | `audit_log` | 0 |
| `chart_of_accounts` | 44 | `collection_revenue_items` | 0 |
| `collections` | 0 | `daily_sales_reports` | 0 |
| `database_backups` | 0 | `expenses` | 0 |
| `grni_resolutions` | 0 | `guest_deposits` | 0 |
| `inventory_corrections` | 0 | `inventory_items` | 0 |
| `journal_entries` | 0 | `journal_entry_lines` | 0 |
| `purchase_order_items` | 0 | `purchase_orders` | 0 |
| `stock_movements` | 0 | `stock_receipt_items` | 0 |
| `stock_receipts` | 0 | `supplier_invoice_items` | 0 |
| `supplier_invoices` | 0 | `supplier_payments` | 0 |

The export's `INSERT` targets are only `accounting_category_mappings`, `app_roles`, `app_security_settings`, and `chart_of_accounts`. Staging contains no user accounts, audit records, collections, expenses, inventory, journal entries, purchase orders, receipts, invoices, payments, or other operational transactions.

## Scope and limitations

- Production was inspected using read-only metadata queries; no production records, schema, or configuration were changed.
- Only the staging database was created and populated.
- No archived tests, database-backed application tests, or application integration tests were run.
- The seed warning remains unresolved. This report records the imported state; neither the deployment SQL nor staging data was changed to work around it.
