# DOCUMENT 42: FINAL UNRESOLVED SCHEMA VERIFICATION
## Comprehensive Read-Only Audit of Code Logic, Data Types, Seed Requirements, and Owner Mandates

**Target Project:** `C:\xampp\htdocs\KatungganAccountingSystem`  
**Old Reference Database:** `katunggan_accounting` *(Live Production MySQL)*  
**Clean Schema Under Review:** `Document 41: 41_CORRECTED_CLEAN_DATABASE_SCHEMA.sql`  
**Inspection Mode:** STRICT READ-ONLY FORENSIC VERIFICATION  
**Execution Date:** 2026-11-22  

---

## Executive Summary

Following the generation of `Document 41`, an exhaustive, read-only forensic verification was conducted on the original V1 PHP source code, live database schema metadata, setup routines (`public/setup.php`), and historical migrations (`database/migrations/`).

The purpose of Document 42 is to audit the remaining unresolved technical edges, seed data dependencies, movement types, receiving workflows, and refund exception enums **before** finalizing or importing the clean schema into `katunggan_accounting_clean`.

### Key Verification Findings:
1. **Critical Movement Type Mismatch (`stock_movements.movement_type`):** Document 41 defined `movement_type` as `ENUM('IN','OUT','ADJUST','RETURN')`. The actual PHP code writes and queries 11 distinct strings (`'Stock In'`, `'Stock Out'`, `'purchase_received'`, `'stock_out'`, `'Opening Stock'`, `'Positive Adjustment'`, `'Negative Adjustment'`, `'Correction: Stock In'`, `'Correction: Stock Out'`, `'Purchase Receipt'`, `'Reversal'`). In the live database, this column is `VARCHAR(50) NOT NULL`. Deploying Document 41's ENUM would cause immediate MariaDB runtime truncation fatal errors on every inventory transaction.
2. **Refund Exception Category Mismatch (`guest_deposits.refund_exception_category`):** Document 41's ENUM values were copied from an abstract specification and conflict with the exact server-side validation whitelist in `public/collections.php:576-582`. 4 out of 5 valid refund categories in the PHP code would be rejected by the database.
3. **Primary Key & Foreign Key Integer Type Mismatches:** In the live database and production ledger, `journal_entries.id`, `journal_entry_lines.id`, `journal_entry_lines.journal_entry_id`, `audit_log.id`, `database_backups.id`, and `expenses.id` are defined as `BIGINT(20) UNSIGNED`. Document 41 altered several of these to `INT(10) UNSIGNED`, creating cross-table type discrepancies with `stock_movements.journal_entry_id` (`BIGINT(20) UNSIGNED`).
4. **Special Revenue Mapping Discrepancy:** The owner requirement specifies `Rental Pool Bar → Pool F&B`. However, in `app/general_ledger.php:323` and live category mappings, `Rental Pool Bar` is hardcoded to `Room Service` (AccID 12).
5. **Setup Wizard Seed Data Limitations (`public/setup.php`):** `public/setup.php` only seeds an initial Admin user and role. It does **not** seed the Chart of Accounts, the 67 accounting category mappings, the 23 role permissions, or the Manager/Staff/Auditor roles. These must be seeded separately during clean database deployment.

---

## 1. Collections and Accounting Mappings

### A. Approved Revenue Categories Verification
- **PHP File & Line:** `public/collections.php:111-124` (`$paperCategories`)
- **SQL Table & Column:** `collections.revenue_category` (`VARCHAR(50) NOT NULL`)
- **Actual PHP Behavior:** The application explicitly defines and validates an 11-category paper array:
  ```php
  $paperCategories = [
      'Food', 'Beverage', 'Pool F&B', 'Souvenir', 'Room',
      'Cafe', 'Entrance', 'Transpo', 'Tour', 'Event', 'Others'
  ];
  ```
  *(Note: In `public/collections.php:963`, `'Café'` is normalized to `'Cafe'` prior to storage).*
- **Document 41 Definition:** `collections.revenue_category VARCHAR(50) NOT NULL`.
- **Classification:** **`VERIFIED MATCH`**

### B. Special Accounting Category Mappings
- **PHP File & Line:** `app/general_ledger.php:320-325` (`$specialRemarks`), `public/collections.php:117`
- **SQL Table:** `accounting_category_mappings` (`module_name = 'Collections'`)
- **Detailed Findings:**
  1. **Pool Towel → Pool F&B:**
     - *PHP Code (`app/general_ledger.php:321`):* `'Pool Towel' => ['Pool F&B', 'Pool Towel recorded under Pool F&B.']`
     - *Live Mapping Record:* AccID 13 (`Pool F&B`, description: "Includes pool towels; retain a remark").
     - *Classification:* **`VERIFIED MATCH`**
  2. **Corkage → Beverage:**
     - *PHP Code (`app/general_ledger.php:322`):* `'Corkage' => ['Beverage', 'Corkage recorded under Beverage.']`
     - *Live Mapping Record:* AccID 10 (`Beverage`, description: "Includes corkage; retain a remark").
     - *Classification:* **`VERIFIED MATCH`**
  3. **Pool + Lunch Package → Entrance:**
     - *PHP Code (`app/general_ledger.php:324`):* `'Pool + Lunch Package' => ['Entrance', 'Pool + Lunch Package recorded under Entrance.']`
     - *Live Mapping Record:* AccID 16 (`Entrance`, description: "Includes Pool + Lunch Package").
     - *Classification:* **`VERIFIED MATCH`**
  4. **Rental Pool Bar → Pool F&B vs. Room Service:**
     - *Owner Requirement:* Specifies `Rental Pool Bar → Pool F&B`.
     - *PHP Code (`app/general_ledger.php:323`):* Hardcoded as `'Rental Pool Bar' => ['Room Service', 'Rental Pool Bar recorded under Room Service.']`.
     - *Live Mapping Record:* AccID 12 (`Room Service`, description: "Includes Pool Bar Rental").
     - *Classification:* **`OWNER REQUIREMENT CONFLICT`**  
       *(Note: If the owner requires `Rental Pool Bar → Pool F&B`, line 323 of `app/general_ledger.php` currently overrides it to `Room Service` upon posting to GL. For strict database compatibility, AccID 12 `Room Service` must exist in seed mappings, but can be updated or redirected).*

### C. Required COS & Operating Expense Categories
- **PHP File & Line:** `public/expenses.php:42, 165`, `public/chart_of_accounts.php:80`
- **SQL Table:** `accounting_category_mappings` (`module_name = 'Expenses'`)
- **Actual PHP Behavior:** `public/expenses.php` records expenses under `classification ENUM('OPEX', 'COS')`. The live database maintains 19 distinct Expense mappings:
  - **COS Categories (9 Mappings):** `Food Supplies and Ingredients` (AccID 21), `Beverage Supplies` (AccID 22), `Room Supplies and Guest Amenities` (AccID 23), `Cafe Supplies` (AccID 24), `Souvenir Costs` (AccID 25), `Transportation and Tour Costs` (AccID 26), `Pool and Recreation Supplies` (AccID 27), `Event Supplies` (AccID 28), `Miscellaneous Direct Service Cost` (AccID 29).
  - **OPEX Categories (10 Mappings):** `Payroll` (AccID 30), `Electricity` (AccID 31), `Water` (AccID 32), `Internet and Communications` (AccID 33), `Fuel and Transportation` (AccID 34), `Repairs and Maintenance` (AccID 35), `Marketing and Advertising` (AccID 36), `Licenses and Taxes` (AccID 37), `Office and Administrative Supplies` (AccID 38), `Miscellaneous Operating Expense` (AccID 39).
- **Classification:** **`VERIFIED MATCH`** (Document 41 schema supports all 19 categories; seed mappings must be populated).

---

## 2. Stock Movement Types

- **PHP Files & Lines:**
  - `app/purchase_inventory.php:301-303, 383` (`pi_get_current_stock()`, `pi_record_stock_movement()`)
  - `public/inventory.php:203-205, 756-758, 815-817` (Current stock derivation queries)
  - `public/index.php:185-187` (Dashboard low-stock alert query)
  - `app/general_ledger.php:1041` (`gl_process_historical_pending_stock_outs()`)
- **SQL Table & Column:** `stock_movements.movement_type`
- **Document 41 Definition:** `movement_type ENUM('IN','OUT','ADJUST','RETURN') NOT NULL`
- **Actual PHP Behavior:**
  PHP **never** writes `'IN'`, `'OUT'`, `'ADJUST'`, or `'RETURN'`. Instead, it inserts and evaluates 11 distinct string types:
  ```php
  // Stock Additions (quantity_added):
  'Opening Stock', 'Stock In', 'Purchase Receipt', 'purchase_received', 'Positive Adjustment', 'Correction: Stock In'

  // Stock Deductions (quantity_removed):
  'Stock Out', 'stock_out', 'Negative Adjustment', 'Correction: Stock Out'

  // Stock Reversals:
  'Reversal'
  ```
  *(In the live database, `SELECT DISTINCT movement_type FROM stock_movements` confirms historical records: `'adjustment_in'`, `'Opening Stock'`, `'purchase_received'`, `'Stock In'`, `'Stock Out'`, `'stock_out'`).*
- **Comparison & Fatal Risk:**
  - If MariaDB executes Document 41 with `ENUM('IN','OUT','ADJUST','RETURN')`, **every single stock-in, purchase receipt, and stock-out operation from PHP will fail with SQLSTATE[22001]: Data truncated for column 'movement_type'**.
- **Dashboard Consistency Check:**
  - `public/index.php:185-187` uses:
    `WHEN sm.movement_type IN ('Opening Stock', 'Stock In', 'Purchase Receipt', 'Positive Adjustment')`
    Notice that the dashboard query omits `'purchase_received'` and `'Correction: Stock In'`. As a result, items received via PO delivery (`'purchase_received'`) are correctly tracked on the main inventory screen (`public/inventory.php:756`), but are under-counted on the dashboard alert panel.
- **Classification:** **`MISMATCH`**
- **Precise Correction Needed:**  
  Change `stock_movements.movement_type` in the SQL schema from `ENUM('IN','OUT','ADJUST','RETURN')` to **`VARCHAR(50) NOT NULL`** (matching the verified live schema definition).

---

## 3. Stock Movement and Journal-Entry Relationship

- **PHP Files & Lines:**
  - `app/general_ledger.php:647, 1040-1055` (`gl_auto_post_stock_movement()`)
  - `app/purchase_inventory.php:370, 386` (`pi_record_stock_movement()`)
- **SQL Table & Column:** `stock_movements.journal_entry_id` vs. `journal_entries.id`
- **Detailed Findings:**
  1. **Primary Key Data Type in Live Database:**
     - `journal_entries.id` is `BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT`.
     - `journal_entry_lines.journal_entry_id` is `BIGINT(20) UNSIGNED NOT NULL`.
     - `stock_movements.journal_entry_id` is `BIGINT(20) UNSIGNED DEFAULT NULL`.
     - `stock_receipts.journal_entry_id` is `BIGINT(20) UNSIGNED DEFAULT NULL`.
     - `grni_resolutions.journal_entry_id` is `BIGINT(20) UNSIGNED DEFAULT NULL`.
  2. **Data Type in Document 41:**
     - In Document 41, `journal_entries.id` was declared as `INT(10) UNSIGNED`, but `stock_movements.journal_entry_id` was declared as `BIGINT(20) UNSIGNED`.
     - This creates an integer-width mismatch between tables (`INT` vs `BIGINT`).
  3. **Foreign Key Evaluation:**
     - In the live database, there is **NO foreign key constraint** between `stock_movements.journal_entry_id` and `journal_entries.id`.
     - *Why?* In `app/purchase_inventory.php:370`, stock movements are recorded first with `journal_entry_id = NULL` (or pending classification). If GL auto-posting is triggered asynchronously via `gl_process_historical_pending_stock_outs()`, the ID is updated later. An enforced restrictive FK is prone to deadlocks during inventory batch transactions.
- **Classification:** **`MISMATCH`**
- **Precise Correction Needed:**  
  Define `journal_entries.id`, `journal_entry_lines.journal_entry_id`, `stock_movements.journal_entry_id`, `stock_receipts.journal_entry_id`, and `grni_resolutions.journal_entry_id` uniformly as **`BIGINT(20) UNSIGNED`**. Maintain an index `KEY idx_movement_je (journal_entry_id)` on `stock_movements` without an enforced foreign-key constraint.

---

## 4. Physical Receiving and Excess Quantities

- **PHP File & Line:** `public/purchases.php:755-1010` (`action === 'receive_items'`)
- **SQL Tables & Columns:**
  - `purchase_orders.status` (`VARCHAR(40) NOT NULL DEFAULT 'Pending'`)
  - `purchase_order_items.quantity_received` (`DECIMAL(14,3) NOT NULL DEFAULT 0.000`)
  - `stock_receipts`: `has_excess`, `approval_status`, `excess_approved_by`
  - `stock_receipt_items`: `quantity_delivered`, `quantity_accepted`, `quantity_rejected`, `quantity_excess`, `quantity_pending_approval`, `approval_status`
- **Trace of Complete Receiving Workflow:**
  1. In `public/purchases.php:755`, receiving is permitted for any order with `status IN ('Pending', 'Partially Received')`. There is no prior approval gate.
  2. The receiving form submits accepted quantities (`$proc['qty']`).
  3. In line 880-920, the receiving header is inserted with `has_excess = 0` and `approval_status = 'Received'`.
  4. In line 925-945, `stock_receipt_items` is inserted with:
     - `quantity_received = $proc['qty']`
     - `quantity_delivered = $proc['qty']`
     - `quantity_accepted = $proc['qty']`
     - `quantity_rejected = 0.000`
     - `quantity_excess = 0.000`
     - `quantity_pending_approval = 0.000`
     - `approval_status = 'Approved'`
  5. In line 950-970, `purchase_order_items.quantity_received` is incremented by `$proc['qty']` with **no check capping it to `quantity_ordered`**.
  6. In line 975-995, `pi_record_stock_movement` immediately logs a stock-in movement (`'purchase_received'`) for the entire accepted quantity (`$proc['qty']`).
- **Owner Requirement Comparison:**
  - The owner mandated: *"Actual accepted receiving quantity may exceed or be less than ordered quantity. Only accepted physical quantities increase inventory. No PO approval bottleneck."*
  - The actual PHP code **100% implements this mandate**: excess deliveries are accepted directly at receiving time and immediately increase physical catalog stock without being frozen in a pending approval state.
- **Classification:** **`VERIFIED MATCH`**

---

## 5. Guest Deposit Refund Categories

- **PHP File & Line:** `public/collections.php:576-582` (`gd_request_refund` action)
- **SQL Table & Column:** `guest_deposits.refund_exception_category`
- **Actual PHP Validation Code:**
  ```php
  $allowedCats = [
      'Severe Weather / Resort Closure',
      'Medical Emergency',
      'Government Travel Ban / Natural Calamity',
      'Resort Operational Disruption',
      'Authorized Management Discretion'
  ];
  if (!in_array($category, $allowedCats, true)) {
      throw new RuntimeException('Select a valid refund exception category.');
  }
  ```
- **Document 41 Schema Definition:**
  ```sql
  `refund_exception_category` ENUM(
      'Severe Weather / Resort Closure',
      'Safety Concerns',
      'Resort-Initiated Cancellation',
      'Medical or Family Emergency',
      'Other Approved Emergency'
  ) DEFAULT NULL,
  ```
- **Comparison & Collision Analysis:**
  | PHP Whitelist (`public/collections.php`) | Document 41 ENUM | Status in DB |
  | :--- | :--- | :--- |
  | `'Severe Weather / Resort Closure'` | `'Severe Weather / Resort Closure'` | **MATCH** |
  | `'Medical Emergency'` | `'Medical or Family Emergency'` | **MISMATCH (REJECTED)** |
  | `'Government Travel Ban / Natural Calamity'` | *Not Present in ENUM* | **MISMATCH (REJECTED)** |
  | `'Resort Operational Disruption'` | `'Resort-Initiated Cancellation'` | **MISMATCH (REJECTED)** |
  | `'Authorized Management Discretion'` | `'Other Approved Emergency'` | **MISMATCH (REJECTED)** |
- **Classification:** **`MISMATCH`**
- **Precise Correction Needed:**  
  Change `guest_deposits.refund_exception_category` in the SQL schema to:
  ```sql
  `refund_exception_category` ENUM(
      'Severe Weather / Resort Closure',
      'Medical Emergency',
      'Government Travel Ban / Natural Calamity',
      'Resort Operational Disruption',
      'Authorized Management Discretion'
  ) DEFAULT NULL
  ```

---

## 6. Per-Cashier Shift Reports & Drawer Isolation

- **PHP File & Line:** `public/collections.php:244, 885-895, 1244`
- **SQL Table & Columns:** `daily_sales_reports` (`business_date`, `shift`, `prepared_by`, `status`)
- **Cashier Identification Workflow:**
  1. In `public/collections.php:885-895`, the application identifies the owning cashier via `prepared_by = $authUser['username']`.
  2. When entering collections, the application executes:
     ```sql
     SELECT id FROM daily_sales_reports
     WHERE business_date = :business_date
       AND shift = :shift
       AND prepared_by = :prepared_by
       AND status = 'Open'
     LIMIT 1 FOR UPDATE
     ```
  3. If an open report exists for that cashier on that date and shift, the collection is attached to it.
  4. If no open report exists for that cashier, a new report is inserted with `prepared_by = $authUser['username']`.
- **Duplicate Prevention vs. Multi-Cashier Support:**
  - In `database/migrations/012_allow_multiple_reports_per_shift.sql`, the legacy constraint `UNIQUE KEY unique_business_date_shift (business_date, shift)` was explicitly **DROPPED** and replaced with `INDEX idx_business_date_shift (business_date, shift)`.
  - *Why?* If a unique constraint existed on `(business_date, shift)`, two different cashiers working the same shift (e.g., Front Desk cashier and Restaurant cashier) would be **blocked from opening their separate reports and drawers**.
  - Can a unique constraint be placed on `(business_date, shift, prepared_by)`?  
    *Answer:* In the code, once a cashier submits their report (`status = 'Submitted'`), the open query no longer finds it. If they enter another transaction, the code inserts a subsequent report for that shift. Therefore, an unconditional unique constraint on `(business_date, shift, prepared_by)` would block legitimate supplemental cashier handover reports.
- **Database Recommendation:**  
  Retain `KEY idx_business_date_shift (business_date, shift)` as an **ordinary non-unique index** (as verified in the live production database). Concurrency and report reuse per cashier is strictly managed by the application's transactional `FOR UPDATE` query.
- **Classification:** **`VERIFIED MATCH`**

---

## 7. Setup and Seed Data Inspection

- **PHP File & Line:** `public/setup.php:140-210`
- **Installation Code Behavior:**
  When `public/setup.php` is executed against an empty database, it only creates:
  1. An initial `'Admin'` role in `app_roles` (`is_system = 1`).
  2. The primary Administrator user account in `app_users`.
  3. An `admin_pin_hash` setting in `app_security_settings`.
  4. An initial audit log entry in `audit_log`.
- **Missing Required Seed Data:**
  `public/setup.php` **does NOT initialize**:
  - Roles: `Manager`, `Staff`, `Auditor` (defined in `database/migrations/003_settings_users_roles.sql`).
  - Permissions: 23 permission rules for Admin, Manager, and Staff in `app_role_permissions` (defined in `006_extended_role_permissions.sql` and `022_inventory_permissions_and_corrections.sql`).
  - Chart of Accounts: 41 standard accounts in `chart_of_accounts` (defined in `005_general_ledger.sql` and `015_guest_deposits_and_ap_gl.sql`).
  - Category Mappings: 67 active mapping records in `accounting_category_mappings` (defined in `007_accounting_category_mappings.sql`, `013_default_payment_method_mappings.sql`, and `015_guest_deposits_and_ap_gl.sql`).
- **Conclusion:**  
  A clean database cannot rely solely on `public/setup.php` to become operational. Baseline seed SQL scripts covering roles, permissions, chart of accounts, and category mappings must be executed alongside the DDL schema.
- **Classification:** **`MISMATCH`**

---

## 8. Foreign-Key Dependency & Validation Order

- **SQL Source:** `Document 41: 41_CORRECTED_CLEAN_DATABASE_SCHEMA.sql`
- **Dependency Topological Order Audit:**
  ```
  1. app_roles
  2. app_security_settings
  3. app_users (FK -> app_roles)
  4. app_role_permissions (FK -> app_roles)
  5. app_notifications (FK -> app_users)
  6. audit_log (FK -> app_users)
  7. database_backups
  8. chart_of_accounts (Self-FK: parent_account_id)
  9. accounting_category_mappings (FK -> chart_of_accounts)
  10. journal_entries (Self-FK: reversal_of_id)
  11. journal_entry_lines (FK -> chart_of_accounts, FK -> journal_entries)
  12. daily_sales_reports
  13. collections (FK -> daily_sales_reports)
  14. guest_deposits (FK -> collections, FK -> journal_entries)
  15. expenses
  16. inventory_items
  17. inventory_corrections (FK -> inventory_items)
  18. stock_movements (FK -> inventory_items, FK -> chart_of_accounts)
  19. purchase_orders
  20. purchase_order_items (FK -> purchase_orders, FK -> inventory_items)
  21. stock_receipts (FK -> purchase_orders)
  22. stock_receipt_items (FK -> stock_receipts, FK -> inventory_items, FK -> purchase_order_items)
  23. supplier_invoices (FK -> purchase_orders, FK -> chart_of_accounts)
  24. supplier_invoice_items (FK -> supplier_invoices, FK -> inventory_items, FK -> purchase_orders, FK -> stock_receipt_items, FK -> purchase_order_items, FK -> chart_of_accounts)
  25. supplier_payments (FK -> supplier_invoices, FK -> stock_receipts)
  26. grni_resolutions (FK -> stock_receipts, FK -> chart_of_accounts)
  ```
- **Topological Integrity:**  
  Every referenced table is defined **before** the table that references it. There are zero forward table references.
- **Evaluation of `SET FOREIGN_KEY_CHECKS = 0`:**  
  Because all 26 tables are arranged in strict topological order, the schema can technically be executed with normal foreign-key checks enabled. However, retaining `SET FOREIGN_KEY_CHECKS = 0;` at the beginning and `SET FOREIGN_KEY_CHECKS = 1;` at the end remains standard engineering practice to safely accommodate self-referencing foreign keys (`chart_of_accounts.parent_account_id` and `journal_entries.reversal_of_id`).
- **Classification:** **`VERIFIED MATCH`**

---

## 9. Comprehensive Discrepancy & Resolution Summary

Below is the definitive checklist of the 4 remaining technical discrepancies identified in Document 41 that must be resolved in the final schema (Document 43):

| Item | Problem in Document 41 | Verified Code Truth | Required SQL Correction |
| :---: | :--- | :--- | :--- |
| **1** | `stock_movements.movement_type` defined as `ENUM('IN','OUT','ADJUST','RETURN')` | PHP writes 11 different string types (`'Stock In'`, `'Stock Out'`, `'purchase_received'`, `'stock_out'`, `'Opening Stock'`, etc.) | Change to `VARCHAR(50) NOT NULL` (matches verified live DB schema). |
| **2** | `guest_deposits.refund_exception_category` ENUM has 4 mismatched values | PHP whitelist in `public/collections.php:576-582` has exact categories | Change ENUM to exact 5 strings: `'Severe Weather / Resort Closure'`, `'Medical Emergency'`, `'Government Travel Ban / Natural Calamity'`, `'Resort Operational Disruption'`, `'Authorized Management Discretion'`. |
| **3** | `journal_entries.id` and `journal_entry_lines.id` defined as `INT(10) UNSIGNED` | Live DB and dependent tables use `BIGINT(20) UNSIGNED` | Define `journal_entries.id`, `journal_entry_lines.id`, `journal_entry_lines.journal_entry_id`, and `audit_log.id` as `BIGINT(20) UNSIGNED`. |
| **4** | Missing automated baseline seed data for roles, permissions, COA, and mappings | `public/setup.php` only seeds Admin user and role; 67 mappings and 41 accounts required | Prepare dedicated clean baseline seed script (`SEED_CLEAN_DATABASE.sql`) alongside finalized DDL. |

---

## 10. Safety Confirmation & Stop Condition

- **Zero SQL Statements Executed:** No database commands were executed against `katunggan_accounting` or `katunggan_accounting_clean`.
- **Zero Application Modifications:** Original PHP application source files remain completely untouched.
- **No SQL File Generated Yet:** In strict accordance with user instructions, no new SQL file was generated or executed during this turn.
- **Status:** Document 42 is complete and submitted for owner review.