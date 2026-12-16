# Katunggan Accounting Management System – Database Architecture

This directory contains the database schema and migration scripts for the Katunggan Cove Resort Accounting Management System (`katunggan_accounting`).

> **CRITICAL DATABASE POLICY:**
> - Only work with the accounting database named `katunggan_accounting`.
> - **NEVER** modify, reset, or drop the resort's Front Office System (FOS) database.

---

## 1. Fresh Database Installation

For new deployments or complete clean setups, use the consolidated deployment script:

- **[`deploy_full_schema.sql`](deploy_full_schema.sql)**:
  Contains the complete, consolidated schema (all 21 tables, foreign keys, indexes, and constraints) plus baseline reference seed data:
  - System roles (`Admin`, `Manager`, `Staff`, `Accounting`)
  - Standard role permissions matrix (277 permissions)
  - Standard Chart of Accounts (39 account codes: Assets, Liabilities, Equity, Revenue, COS, OPEX)
  - Standard Accounting Category Mappings (36 posting rules for Collections, Expenses, and Payment Methods)

### Installation Steps:
1. Open phpMyAdmin or your MySQL client.
2. Ensure the database `katunggan_accounting` is created with `utf8mb4_unicode_ci`.
3. Import `database/deploy_full_schema.sql`.
4. Import `database/migrations/027_department_roles_and_users.sql`, `database/migrations/028_department_access_hardening.sql`, and `database/migrations/029_daily_collection_register.sql`.
5. Open the application in your browser and visit `/public/setup.php` to securely create your initial Administrator account.
6. Sign in as an Administrator and create each employee account individually in Settings > User Accounts, using a distinct administrator-controlled temporary password for each account.

---

## 2. Migrations Archive (`migrations/`)

The `migrations/` folder preserves the incremental schema evolution scripts:

| Migration File | Description |
| :--- | :--- |
| `001_purchase_inventory_schema.sql` | Baseline tables for Inventory, Purchase Orders, Receipts, Supplier Invoices & Payments |
| `002_optional_costs_and_statuses.sql` | Makes PO unit costs optional for unpriced orders; adds cancellation reasons |
| `003_settings_users_roles.sql` | Role-based access control tables (`app_roles`, `app_users`, `app_role_permissions`, `audit_log`, `app_security_settings`) |
| `004_expenses_module.sql` | Creates operational expenses tracking table (`expenses`) |
| `005_general_ledger.sql` | Creates double-entry ledger foundation (`chart_of_accounts`, `journal_entries`, `journal_entry_lines`) |
| `005b_remove_supplier_directory.sql` | Converts rigid supplier directory into text-based supplier names across POs and invoices |
| `006_extended_role_permissions.sql` | Extends role permissions for GL posting, reversals, and supplier payments |
| `007_accounting_category_mappings.sql` | Creates automated category-to-COA mapping table (`accounting_category_mappings`) |
| `008_user_profile_photos.sql` | Adds profile photo column to user accounts |
| `009_shift_workflow_and_notifications.sql` | Introduces manager shift review queue, cash handover status, and `app_notifications` |
| `010_restrict_admin_shift_edit.sql` | Hardens shift summaries to maintain operational cashier integrity |
| `011_allow_admin_add_revenue.sql` | Grants authorized administrative collection adjustments |
| `012_allow_multiple_reports_per_shift.sql` | Removes single-report constraint to allow multi-register shift summaries |
| `013_default_payment_method_mappings.sql` | Configures payment method GL mappings (Cash, Card, GCash, Bank Transfer, Check) |
| `027_department_roles_and_users.sql` | Adds Receptionist, Inventory Staff, and Pantry Staff roles |
| `028_department_access_hardening.sql` | Reconciles department roles to least-privilege grants |
| `029_daily_collection_register.sql` | Adds collection department attribution and enforces control-number uniqueness per collection date |

*Note: Existing deployments should take a verified backup and apply only missing migrations. Never re-import the full schema over an active database. Staff passwords are never seeded in SQL.*

