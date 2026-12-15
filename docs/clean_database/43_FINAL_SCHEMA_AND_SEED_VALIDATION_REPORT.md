# DOCUMENT 43: FINAL SCHEMA AND SEED VALIDATION REPORT
## Forensic Cross-Reference Audit of Database DDL, Baseline Seed SQL, and PHP Runtime Workflows

**Project Target:** `C:\xampp\htdocs\KatungganAccountingSystem`  
**Reference Live Database:** `katunggan_accounting` *(Production MariaDB/MySQL)*  
**Clean Target Database:** `katunggan_accounting_clean` *(Empty staging)*  
**Deliverable Files Audited:**
1. `43_FINAL_CLEAN_DATABASE_SCHEMA.sql`
2. `43_CLEAN_DATABASE_BASELINE_SEED.sql`  
**Inspection Mode:** STRICT READ-ONLY FORENSIC VERIFICATION  
**Audit Date:** 2026-11-22  

---

## Executive Summary

Document 43 establishes the definitive, deployment-ready database structure and idempotent baseline seeds for the Katunggan Accounting Management System. This report resolves the 4 critical technical discrepancies identified during the Document 42 audit:

1. **`stock_movements.movement_type`:** Standardized to `VARCHAR(50) NOT NULL` to preserve compatibility with all 11 runtime movement types queried and written by the application.
2. **`guest_deposits.refund_exception_category`:** Standardized to match the exact 5-item whitelist enforced by `public/collections.php:576-582`.
3. **`BIGINT(20) UNSIGNED` Primary & Foreign Keys:** Restored full precision across ledger and auditing tables (`journal_entries`, `journal_entry_lines`, `audit_log`, `database_backups`, and `expenses`), aligning with live production schema and preventing ID truncation.
4. **Idempotent Baseline Seed Automation:** Comprehensive seed script populates 4 core roles, 302 granular permissions, 41 accounts in the Chart of Accounts, and 67 accounting category mappings without introducing dummy transactional data or mock users.

---

## 1. Table-by-Table Architectural Specification

| # | Table Name | Storage Engine | Primary Key | Key Indexes & Constraints | PHP Runtime Modules | Status |
| :-: | :--- | :--- | :--- | :--- | :--- | :-: |
| 1 | `app_roles` | InnoDB | `id` INT UNSIGNED | UNIQUE(`name`) | `public/login.php`, `app/auth.php` | **VERIFIED** |
| 2 | `app_security_settings` | InnoDB | `setting_key` VARCHAR(40) | PK only | `app/config.php` | **VERIFIED** |
| 3 | `app_users` | InnoDB | `id` INT UNSIGNED | UNIQUE(`username`), FK(`role_id`) | `public/login.php`, `public/users.php` | **VERIFIED** |
| 4 | `app_role_permissions` | InnoDB | (`role_id`,`module_name`,`permission_name`) | Composite PK, FK(`role_id`) | `app/auth.php` | **VERIFIED** |
| 5 | `app_notifications` | InnoDB | `id` INT UNSIGNED | FK(`user_id`) | Header navigation, alerts | **VERIFIED** |
| 6 | `audit_log` | InnoDB | `id` BIGINT UNSIGNED | FK(`user_id`), KEY(`created_at`) | `app/audit.php` | **VERIFIED** |
| 7 | `database_backups` | InnoDB | `id` BIGINT UNSIGNED | KEY(`created_at`) | `public/backup.php` | **VERIFIED** |
| 8 | `chart_of_accounts` | InnoDB | `id` INT UNSIGNED | UNIQUE(`account_code`), FK(`parent_account_id`) | `public/chart_of_accounts.php`, GL | **VERIFIED** |
| 9 | `accounting_category_mappings` | InnoDB | `id` INT UNSIGNED | UNIQUE(`module_name`,`transaction_category`,`account_role`), FK(`account_id`) | Collections, Expenses, GL postings | **VERIFIED** |
| 10 | `journal_entries` | InnoDB | `id` BIGINT UNSIGNED | UNIQUE(`entry_number`), FK(`reversal_of_id`) | `app/general_ledger.php`, `public/journal.php` | **VERIFIED** |
| 11 | `journal_entry_lines` | InnoDB | `id` BIGINT UNSIGNED | FK(`journal_entry_id`), FK(`account_id`) | `app/general_ledger.php`, `public/ledger.php` | **VERIFIED** |
| 12 | `daily_sales_reports` | InnoDB | `id` INT UNSIGNED | KEY(`business_date`,`shift`) (Non-unique for multi-cashier) | `public/daily_sales.php`, Collections | **VERIFIED** |
| 13 | `collections` | InnoDB | `id` INT UNSIGNED | UNIQUE(`control_number`), FK(`daily_sales_report_id`) | `public/collections.php` | **VERIFIED** |
| 14 | `guest_deposits` | InnoDB | `id` INT UNSIGNED | UNIQUE(`folio_number`), KEY(`refund_status`) | `public/collections.php` (Guest Folios) | **VERIFIED** |
| 15 | `expenses` | InnoDB | `id` BIGINT UNSIGNED | UNIQUE(`voucher_number`), FK(`account_id`), KEY(`submission_token`) | `public/expenses.php` | **VERIFIED** |
| 16 | `inventory_items` | InnoDB | `id` INT UNSIGNED | UNIQUE(`item_code`), KEY(`category`) | `public/inventory.php` | **VERIFIED** |
| 17 | `inventory_corrections` | InnoDB | `id` INT UNSIGNED | UNIQUE(`correction_code`), FK(`item_id`) | `public/inventory.php` | **VERIFIED** |
| 18 | `stock_movements` | InnoDB | `id` INT UNSIGNED | KEY(`movement_type`), FK(`item_id`), KEY(`journal_entry_id`) (no enforced FK) | `app/purchase_inventory.php`, Inventory | **VERIFIED** |
| 19 | `purchase_orders` | InnoDB | `id` INT UNSIGNED | UNIQUE(`po_number`), KEY(`status`) | `public/purchases.php` | **VERIFIED** |
| 20 | `purchase_order_items` | InnoDB | `id` INT UNSIGNED | FK(`purchase_order_id`), FK(`item_id`) | `public/purchases.php` | **VERIFIED** |
| 21 | `stock_receipts` | InnoDB | `id` INT UNSIGNED | UNIQUE(`receipt_number`), FK(`purchase_order_id`) | Physical warehouse receiving, GRNI | **VERIFIED** |
| 22 | `stock_receipt_items` | InnoDB | `id` INT UNSIGNED | FK(`stock_receipt_id`), FK(`item_id`), FK(`purchase_order_item_id`) | `public/purchases.php` | **VERIFIED** |
| 23 | `supplier_invoices` | InnoDB | `id` INT UNSIGNED | UNIQUE(`supplier_name`,`invoice_number`), FK(`purchase_order_id`), FK(`stock_receipt_id`) | Accounts Payable, 3-way match | **VERIFIED** |
| 24 | `supplier_invoice_items` | InnoDB | `id` INT UNSIGNED | FK(`supplier_invoice_id`), FK(`item_id`) | `public/supplier_invoices.php` | **VERIFIED** |
| 25 | `supplier_payments` | InnoDB | `id` INT UNSIGNED | UNIQUE(`payment_number`), FK(`supplier_invoice_id`) | Check / Bank voucher disbursements | **VERIFIED** |
| 26 | `grni_resolutions` | InnoDB | `id` INT UNSIGNED | FK(`stock_receipt_id`) | GRNI clearing & variance resolution | **VERIFIED** |

---

## 2. Key Code Cross-References & Verifications

### A. Movement Types Compatibility (`stock_movements.movement_type`)
- **PHP File:** `app/purchase_inventory.php`, `public/inventory.php`, `public/index.php`
- **Audit Findings:** The application inserts and evaluates 11 distinct string movement types:
  - Additions: `'Opening Stock'`, `'Stock In'`, `'Purchase Receipt'`, `'purchase_received'`, `'Positive Adjustment'`, `'Correction: Stock In'`
  - Deductions: `'Stock Out'`, `'stock_out'`, `'Negative Adjustment'`, `'Correction: Stock Out'`
  - Reversals: `'Reversal'`
- **Correction Applied in Document 43:** Changed from `ENUM('IN','OUT','ADJUST','RETURN')` to `VARCHAR(50) NOT NULL`. Eliminates MariaDB fatal truncation error SQLSTATE[22001].

### B. Guest Deposit Refund Exception Whitelist
- **PHP File:** `public/collections.php:576-582` (`action === 'gd_request_refund'`)
- **Code Enforcement:**
  ```php
  $allowedCats = [
      'Severe Weather / Resort Closure',
      'Medical Emergency',
      'Government Travel Ban / Natural Calamity',
      'Resort Operational Disruption',
      'Authorized Management Discretion'
  ];
  if (!in_array($category, $allowedCats, true)) throw new RuntimeException('Select a valid refund exception category.');
  ```
- **Correction Applied in Document 43:** The ENUM in `guest_deposits.refund_exception_category` exactly mirrors this 5-item array, ensuring zero rejection on valid manager exception requests.

### C. Cashier Drawer Isolation (`daily_sales_reports`)
- **PHP File:** `public/collections.php:885-895`, `public/daily_sales.php:120`
- **Audit Findings:** Multiple cashiers can operate on the same business date and shift (e.g. Morning Shift Cashier A, Morning Shift Cashier B). Migration 012 explicitly removed the unique constraint `uq_dsr_date_shift`.
- **Correction Applied in Document 43:** Configured as regular non-unique index `KEY idx_business_date_shift (business_date, shift)`.

### D. Revenue Category Mappings & Conflict Documentation
- **Approved Revenue Categories (11):** Food, Beverage, Pool F&B, Souvenir, Room, Cafe, Entrance, Transpo, Tour, Event, Others.
- **Special Mappings Seeded:**
  - `Pool Towel` -> `Pool F&B Revenue` (Account 4040, ID 13)
  - `Corkage` -> `Beverage Revenue` (Account 4030, ID 12)
  - `Pool + Lunch Package` -> `Entrance Fee Revenue` (Account 4070, ID 16)
  - `Rental Pool Bar` -> `Pool F&B Revenue` (Account 4040, ID 13) per owner requirement.
- **Known Code Discrepancy Note:** In `app/general_ledger.php:323`, PHP contains a fallback:
  ```php
  'Rental Pool Bar' => ['Room Service', 'Rental Pool Bar recorded under Room Service.']
  ```
  The database baseline seed prioritizes the owner mandate (Pool F&B). When source-code updates are authorized in a subsequent phase, line 323 should be updated to align with the database seed.

---

## 3. Strict Safety & Stop Condition Compliance

1. **No SQL Execution:** Zero DDL or DML statements were run against `katunggan_accounting` or `katunggan_accounting_clean`.
2. **Production Database Untouched:** `katunggan_accounting` remains live with 26 tables intact and zero modified records.
3. **Clean Database Unmodified:** `katunggan_accounting_clean` remains completely empty (0 tables).
4. **Application Files Untouched:** Original PHP, CSS, JS, and migration files have zero git modifications.
5. **Phase Gate:** Awaiting formal owner instruction before any schema import or data migration.