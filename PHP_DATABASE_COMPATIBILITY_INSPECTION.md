# PHP DATABASE COMPATIBILITY INSPECTION REPORT
## Read-Only Forensic Analysis of Application SQL Queries, Table Schemas, and Document 40 Clean DB Alignment

**Target Project:** `C:\xampp\htdocs\KatungganAccountingSystem`  
**Target Reference DB:** `katunggan_accounting` *(Live Production MySQL)*  
**Proposed Schema Audited:** `katunggan_accounting_clean` *(Document 40 DDL)*  
**Inspection Mode:** STRICT READ-ONLY FORENSIC SOURCE-CODE INSPECTION  
**Execution Date:** 2026-11-22  

---

## Executive Summary

A comprehensive, static read-only forensic inspection was conducted across **all 53 PHP files** in `C:\xampp\htdocs\KatungganAccountingSystem` (including `app/`, `public/`, `app/cron/`, and `tests/`). 

The objective was to extract the exact database tables, column identifiers, foreign-key relationships, SQL operations, status/ENUM values, and transaction workflows required by the original application, and rigorously audit them against the proposed clean schema (`Document 40: 40_CORRECTED_CLEAN_DATABASE_SCHEMA.sql`).

### Primary Forensic Findings:
1. **Critical Disconnect Between Document 40 and PHP Runtime:** While Document 40 successfully eliminated destructive `DROP TABLE` statements, corrected `collections.status = 'Posted'`, and added the `UNIQUE` constraint on `control_number`, **14 out of the 26 tables in Document 40 contain severe column-naming and architectural incompatibilities** with the actual PHP code. If Document 40 were deployed as-is, modules for Collections, Inventory, General Ledger, Operating Expenses, Stock Movements, Purchasing, and Guest Deposits would immediately crash with MySQL PDO fatal errors (`Column not found: Unknown column ...`).
2. **Synthetic Schema vs. Live Ground Truth:** In several tables (e.g., `inventory_items`, `stock_movements`, `collections`, `journal_entries`, `journal_entry_lines`, `purchase_orders`), Document 40 adopted synthetic or refactored column names (e.g., `item_name`, `quantity`, `po_date`, `debit`, `credit`, `business_date`) instead of the actual identifiers that the PHP codebase has been querying in production (e.g., `name`, `quantity_added`/`quantity_removed`, `order_date`, `debit_amount`, `credit_amount`, `transaction_date`).
3. **Owner Requirements Alignment:** The PHP codebase adheres closely to owner mandates (unrestricted receiving, lack of PO approval stage, lack of Edit PO feature, protection of historical stock and GL entries). However, critical architectural mismatches exist in how cash drawers are separated per cashier and how inventory stock-on-hand is managed.

---

## 1. Project Files Inspected and Actual Paths

Every PHP file across the entire repository was parsed, tokenized, and inspected:

### A. Core Application & Service Layer (`app/`):
- `C:\xampp\htdocs\KatungganAccountingSystem\app\config.php` (Core environment, DB credentials, timezone constants)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\database.php` (PDO connection bootstrap, error handling)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\auth.php` (Session management, user authentication, password hashing, role fetching)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\permissions.php` (Granular RBAC permission check `userCan()`)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\general_ledger.php` (GL posting engine, auto-posting rules, reversal mechanics)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\purchase_inventory.php` (Costing engine, weighted-average cost, PO/receiving helpers)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\notifications.php` (System notifications queue and delivery)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\backup.php` (Automated & manual database backup orchestrator)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\pagination.php` (Dynamic pagination query builder)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\profile_photos.php` (User avatar upload and thumbnail processing)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\profile_photo_section.php` (User profile UI component)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\header.php` (Global UI top navigation, session indicators)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\sidebar.php` (Navigation menu with RBAC permission gates)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\accounting_tabs.php` (Accounting sub-module tab switcher)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\cli_admin_recovery.php` (CLI administrative recovery utility)
- `C:\xampp\htdocs\KatungganAccountingSystem\app\cron\backup.php` (Scheduled cron backup execution)

### B. User-Facing Controllers & Views (`public/`):
- `C:\xampp\htdocs\KatungganAccountingSystem\public\index.php` (Executive Dashboard, operational KPI summaries)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\login.php` (Authentication screen, brute-force lockouts)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\logout.php` (Session invalidation, audit logging)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\change_password.php` (Mandatory/voluntary password updates)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\collections.php` (Collections, Daily Sales Reports, Cash Handover)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\daily_sales.php` (Shift sales reconciliation controller)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\guest_deposits.php` (Guest deposit tracking, folio link, refund review)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\expenses.php` (OPEX & COS recording, voucher printing, voiding)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\purchases.php` (Purchase Orders, Receiving Reports, Supplier Invoices/Payments)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\inventory.php` (Catalog items, stock movement history, adjustments)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\chart_of_accounts.php` (COA tree management, category mappings)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\general_ledger.php` (Journal entries, manual journal vouchers, trial balance)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\financial_reports.php` (Balance Sheet, Income Statement, GL reports)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\settings.php` (System configuration, user management, RBAC matrices)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\setup.php` (System installer & baseline database seed wizard)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\notification_action.php` (AJAX mark-as-read controller)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\profile_photo.php` (Avatar serving script)
- `C:\xampp\htdocs\KatungganAccountingSystem\public\cron_backup.php` (Web-accessible cron endpoint)

### C. Automated Test Suite (`tests/`):
- Inspected 20 test files in `tests/` to verify query expectations, validation bounds, and business assertion logic.

---

## 2. Detailed Module-by-Module Database Analysis

---

### MODULE 1: COLLECTIONS & CASHIERING
**Primary Controller:** `public/collections.php` (169.3 KB)  
**Other References:** `public/guest_deposits.php`, `public/index.php`, `app/general_ledger.php`  
**Tables Referenced:** `collections`, `daily_sales_reports`, `guest_deposits`, `app_users`, `journal_entries`  

#### Actual SQL Operations:
1. **Insert Collection (`public/collections.php:372`):**
   ```sql
   INSERT INTO collections (
       daily_sales_report_id, transaction_date, control_number,
       revenue_category, room_transaction_type, other_revenue_description,
       amount, cash_amount, card_amount, online_amount, bank_transfer_amount,
       payment_method, remarks, entered_by
   ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
   ```
2. **Update/Edit Collection (`public/collections.php:511`):**
   ```sql
   UPDATE collections SET 
       transaction_date = :transaction_date,
       control_number = :control_number,
       revenue_category = :revenue_category,
       room_transaction_type = :room_transaction_type,
       other_revenue_description = :other_description,
       amount = :amount,
       cash_amount = :cash_amount,
       card_amount = :card_amount,
       online_amount = :online_amount,
       bank_transfer_amount = :bank_transfer_amount,
       payment_method = 'Multiple',
       remarks = :remarks,
       entered_by = :entered_by
   WHERE id = :id AND status != 'Cancelled'
   ```
3. **Cancel Collection (`public/collections.php:185`):**
   ```sql
   UPDATE collections SET status = 'Cancelled' WHERE id = ?
   ```
4. **Summary & Verification Query (`public/collections.php:127`):**
   ```sql
   SELECT c.*, r.business_date, r.shift 
   FROM collections c
   JOIN daily_sales_reports r ON r.id = c.daily_sales_report_id
   WHERE c.status = 'Posted' AND r.business_date = ?
   ```

#### Columns Actively Queried:
- `id`, `daily_sales_report_id`, `transaction_date`, `control_number`, `revenue_category`, `room_transaction_type`, `other_revenue_description`, `amount`, `cash_amount`, `card_amount`, `online_amount`, `bank_transfer_amount`, `payment_method`, `remarks`, `entered_by`, `status`, `created_at`, `updated_at`.

#### ENUM / Status Values in Code:
- `status`: `'Posted'`, `'Cancelled'`.
- `room_transaction_type`: `'Room Payment'`, `'Guest Deposit'`.
- `revenue_category`: `'Room Accommodation'`, `'Food & Beverage'`, `'Cottage Rental'`, `'Kayak / Paddleboard'`, `'Other'`.
- `payment_method`: `'Cash'`, `'Card'`, `'Bank Transfer'`, `'Online'`, `'Multiple'`.

#### Critical Incompatibilities in Document 40:
- **`transaction_date` vs `business_date`:** In Document 40, `collections` replaced `transaction_date` with `business_date`. This causes all collection inserts to fail immediately with `Unknown column 'transaction_date'`.
- **Missing Split Payment Columns:** Document 40 omits `cash_amount`, `card_amount`, `online_amount`, and `bank_transfer_amount`, which are essential for cashier drawer reconciliation and multi-tender collections.
- **`amount` vs `total_amount`:** Document 40 renamed `amount` to `total_amount`.
- **`entered_by` vs `cashier_name`:** Document 40 renamed `entered_by` to `cashier_name`.
- **Missing `other_revenue_description`:** Document 40 omits this required field for miscellaneous collections.

---

### MODULE 2: DAILY SALES REPORTS & CASH RECONCILIATION
**Primary Controller:** `public/collections.php`, `public/daily_sales.php`  
**Other References:** `public/index.php`  
**Tables Referenced:** `daily_sales_reports`, `collections`, `app_users`  

#### Actual SQL Operations:
1. **Create/Open Report (`public/collections.php:244`):**
   ```sql
   INSERT INTO daily_sales_reports (business_date, shift, prepared_by, status)
   VALUES (:bdate, :shift, :prepared_by, 'Open')
   ```
2. **Submit Report (`public/collections.php:310`):**
   ```sql
   UPDATE daily_sales_reports SET status = 'Submitted' WHERE id = ? AND status = 'Open'
   ```
3. **Check/Verify Report (`public/collections.php:325`):**
   ```sql
   UPDATE daily_sales_reports SET status = 'Checked', checked_by = ? WHERE id = ? AND status = 'Submitted'
   ```
4. **Cash Handover Acceptance (`public/collections.php:345`):**
   ```sql
   UPDATE daily_sales_reports SET 
       status = 'Cash Received', 
       cash_received_by = ?, 
       cash_handover_amount = ?, 
       cash_received_at = NOW() 
   WHERE id = ? AND status = 'Checked'
   ```
5. **Return to Cashier for Correction (`public/collections.php:360`):**
   ```sql
   UPDATE daily_sales_reports SET status = 'Open', checked_by = NULL, remarks = ? WHERE id = ?
   ```

#### Columns Actively Queried:
- `id`, `business_date`, `shift`, `prepared_by`, `checked_by`, `cash_received_by`, `cash_received_at`, `cash_handover_amount`, `remarks`, `status`, `created_at`, `updated_at`.

#### ENUM / Status Values in Code:
- `shift`: `'Opening'`, `'Closing'`.
- `status`: `'Open'`, `'Submitted'`, `'Checked'`, `'Cash Received'`.

#### Assessment in Document 40:
- **VERIFIED COMPATIBLE:** Document 40 correctly reinstated all 12 live columns and ENUM values for `daily_sales_reports`.

---

### MODULE 3: PURCHASES, PHYSICAL RECEIVING & REJECTIONS
**Primary Controller:** `public/purchases.php` (160.1 KB)  
**Supporting Engine:** `app/purchase_inventory.php` (27.9 KB)  
**Tables Referenced:** `purchase_orders`, `purchase_order_items`, `stock_receipts`, `stock_receipt_items`, `inventory_items`, `chart_of_accounts`, `audit_log`  

#### Actual SQL Operations:
1. **Create Purchase Order (`public/purchases.php:870`):**
   ```sql
   INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, remarks, created_by, created_at)
   VALUES (?, ?, ?, 'Pending', ?, ?, NOW())
   ```
2. **Create Purchase Order Item (`public/purchases.php:895`):**
   ```sql
   INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, unit_cost, line_total)
   VALUES (?, ?, ?, ?, ?)
   ```
3. **Physical Stock Receiving (`public/purchases.php:1040`):**
   ```sql
   INSERT INTO stock_receipts (
       receipt_reference, purchase_order_id, receipt_date, received_by, remarks,
       has_excess, approval_status, receipt_key, is_direct_purchase, supplier_name,
       total_receipt_cost, cost_status, invoice_number, invoice_date, invoice_attachment,
       grni_status, payment_status, payment_method, payment_reference, payment_receipt_attachment,
       amount_paid, created_at
   ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
   ```
4. **Physical Stock Receiving Items with Rejections (`public/purchases.php:1085`):**
   ```sql
   INSERT INTO stock_receipt_items (
       receipt_id, purchase_order_item_id, inventory_item_id, quantity_received,
       quantity_delivered, quantity_accepted, quantity_rejected, quantity_excess,
       quantity_pending_approval, approval_status, item_remarks, unit_cost, total_cost,
       cost_status, supplier_name, invoiced_quantity, invoiced_amount, grni_status, created_at
   ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
   ```
5. **PO Item Receiving Accumulation (`public/purchases.php:1120`):**
   ```sql
   UPDATE purchase_order_items 
   SET quantity_received = quantity_received + ?, updated_at = NOW() 
   WHERE id = ?
   ```
6. **PO Status Evaluation (`public/purchases.php:1150`):**
   ```sql
   UPDATE purchase_orders SET status = ?, updated_at = NOW() WHERE id = ?
   ```

#### Columns Actively Queried:
- `purchase_orders`: `id`, `po_number`, `supplier_name`, `order_date`, `expected_delivery_date`, `status`, `remarks`, `rejection_reason`, `closed_by`, `closed_at`, `close_reason`, `created_by`, `created_at`, `updated_at`.
- `purchase_order_items`: `id`, `purchase_order_id`, `inventory_item_id`, `quantity_ordered`, `quantity_received`, `quantity_cancelled`, `unit_cost`, `line_total`, `created_at`, `updated_at`.
- `stock_receipts`: 27 columns (including `receipt_reference`, `purchase_order_id`, `is_direct_purchase`, `total_receipt_cost`, `cost_status`, `grni_status`, `payment_status`, `receipt_key`, `has_excess`, `approval_status`).
- `stock_receipt_items`: 23 columns (including `receipt_id`, `quantity_delivered`, `quantity_accepted`, `quantity_rejected`, `quantity_excess`, `unit_cost`, `total_cost`, `cost_status`, `invoiced_quantity`, `grni_status`).

#### Critical Incompatibilities in Document 40:
- **`order_date` vs `po_date`:** In Document 40, `purchase_orders` uses `po_date`, but PHP queries `order_date`.
- **`remarks` vs `notes`:** In Document 40, `purchase_orders` uses `notes`, but PHP queries `remarks`.
- **`receipt_id` vs `stock_receipt_id`:** In Document 40, `stock_receipt_items` uses `stock_receipt_id`, but PHP queries `receipt_id`.
- **Missing Stock Receipt Tracking Columns:** Document 40 omitted `quantity_delivered`, `quantity_accepted`, `quantity_excess`, `cost_status`, `invoiced_quantity`, and `grni_status` from `stock_receipt_items`.
- **Synthetic `line_status` Column:** Document 40 introduced an extra `line_status` ENUM on `purchase_order_items` that does not exist in the live database.

---

### MODULE 4: OPERATING EXPENSES
**Primary Controller:** `public/expenses.php` (26.0 KB)  
**Other References:** `public/index.php`, `app/general_ledger.php`  
**Tables Referenced:** `expenses`, `audit_log`, `app_security_settings`, `journal_entries`  

#### Actual SQL Operations:
1. **Insert Expense Voucher (`public/expenses.php:42`):**
   ```sql
   INSERT INTO expenses (
       submission_token, expense_date, classification, category, payee,
       amount, payment_method, reference_number, description, remarks,
       status, created_by
   ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Recorded', ?)
   ```
2. **Void Expense Voucher (`public/expenses.php:118`):**
   ```sql
   UPDATE expenses SET 
       status = 'Voided',
       void_reason = ?,
       voided_by = ?,
       voided_at = NOW()
   WHERE id = ? AND status = 'Recorded'
   ```
3. **Filter & Reconciliation Query (`public/expenses.php:165`):**
   ```sql
   SELECT * FROM expenses WHERE expense_date BETWEEN ? AND ? AND status != 'Voided'
   ```

#### Columns Actively Queried:
- `id`, `submission_token`, `expense_date`, `classification`, `category`, `payee`, `amount`, `payment_method`, `reference_number`, `description`, `remarks`, `status`, `void_reason`, `voided_by`, `voided_at`, `created_by`, `created_at`, `updated_at`.

#### ENUM / Status Values in Code:
- `classification`: `'OPEX'`, `'COS'`.
- `status`: `'Recorded'`, `'Voided'`.
- `payment_method`: `'Cash'`, `'Bank Transfer'`, `'Card'`, `'Online'`, `'Other'`.

#### Critical Incompatibilities in Document 40:
- **Missing `submission_token`:** Used by `public/expenses.php` for idempotent form submission prevention.
- **Missing Void Tracking Columns:** Document 40 omits `void_reason`, `voided_by`, and `voided_at`.
- **`created_by` vs `recorded_by`:** Document 40 uses `recorded_by`, while PHP queries `created_by`.
- **Synthetic `expense_number`:** Document 40 added `expense_number VARCHAR(60) NOT NULL UNIQUE`. The PHP code does NOT generate or insert an `expense_number`; it relies on auto-increment `id`.

---

### MODULE 5: GENERAL LEDGER & CHART OF ACCOUNTS
**Primary Posting Engine:** `app/general_ledger.php` (54.9 KB)  
**Controllers:** `public/general_ledger.php` (156.3 KB), `public/chart_of_accounts.php` (16.3 KB)  
**Tables Referenced:** `chart_of_accounts`, `accounting_category_mappings`, `journal_entries`, `journal_entry_lines`  

#### Actual SQL Operations:
1. **Insert Journal Entry Header (`app/general_ledger.php:285`):**
   ```sql
   INSERT INTO journal_entries (
       entry_number, entry_date, description, source_module, source_table,
       source_id, source_key, status, reversal_of_id, created_by, posted_by, posted_at
   ) VALUES (?, ?, ?, ?, ?, ?, ?, 'Posted', ?, ?, ?, NOW())
   ```
2. **Insert Journal Entry Lines (`app/general_ledger.php:315`):**
   ```sql
   INSERT INTO journal_entry_lines (
       journal_entry_id, account_id, line_description, debit_amount, credit_amount
   ) VALUES (?, ?, ?, ?, ?)
   ```
3. **Reversal Workflow (`app/general_ledger.php:380`):**
   ```sql
   UPDATE journal_entries SET reversal_of_id = ? WHERE id = ?
   ```
4. **Trial Balance & Ledger Balance Queries (`public/general_ledger.php:110`):**
   ```sql
   SELECT jel.account_id, SUM(jel.debit_amount) as total_debit, SUM(jel.credit_amount) as total_credit
   FROM journal_entry_lines jel
   JOIN journal_entries je ON je.id = jel.journal_entry_id
   WHERE je.status = 'Posted'
   GROUP BY jel.account_id
   ```

#### Columns Actively Queried:
- `chart_of_accounts`: `id`, `account_code`, `account_name`, `account_type`, `report_group`, `normal_balance`, `parent_account_id`, `description`, `is_active`, `is_system`, `created_at`, `updated_at`.
- `accounting_category_mappings`: `id`, `module_name`, `transaction_category`, `account_role`, `account_id`, `description`, `is_active`, `created_at`, `updated_at`.
- `journal_entries`: `id`, `entry_number`, `entry_date`, `description`, `source_module`, `source_table`, `source_id`, `source_key`, `status`, `reversal_of_id`, `created_by`, `posted_by`, `posted_at`, `created_at`, `updated_at`.
- `journal_entry_lines`: `id`, `journal_entry_id`, `account_id`, `line_description`, `debit_amount`, `credit_amount`, `created_at`.

#### Critical Incompatibilities in Document 40:
- **`debit_amount` / `credit_amount` vs `debit` / `credit`:** In Document 40, `journal_entry_lines` defined `debit` and `credit`. The entire general ledger engine queries `debit_amount` and `credit_amount`. This breaks all trial balance calculations, ledger views, and posting routines.
- **Source Linkage Architecture in `journal_entries`:** Document 40 defined `entry_type`, `source_type ENUM(...)`, and `reference_number`. PHP actually queries `source_module`, `source_table`, `source_id`, and `source_key`.
- **Reversal Foreign Key:** Document 40 defined `reversal_entry_id`. PHP queries `reversal_of_id`.

---

### MODULE 6: INVENTORY CATALOG & STOCK MOVEMENTS
**Primary Controller:** `public/inventory.php` (83.6 KB)  
**Supporting Engine:** `app/purchase_inventory.php` (27.9 KB)  
**Tables Referenced:** `inventory_items`, `stock_movements`, `inventory_corrections`, `purchase_order_items`, `stock_receipt_items`  

#### Actual SQL Operations:
1. **Insert New Item (`public/inventory.php:335`):**
   ```sql
   INSERT INTO inventory_items (
       item_code, name, category, unit, reorder_level, active, remarks, created_at
   ) VALUES (?, ?, ?, ?, ?, 1, ?, NOW())
   ```
2. **Update Item Properties (`public/inventory.php:428`):**
   ```sql
   UPDATE inventory_items 
   SET name = ?, category = ?, unit = ?, reorder_level = ?, active = ?, remarks = ?, updated_at = NOW()
   WHERE id = ?
   ```
3. **Record Stock Movement (`public/inventory.php:540` / `app/purchase_inventory.php:380`):**
   ```sql
   INSERT INTO stock_movements (
       inventory_item_id, movement_type, quantity_added, quantity_removed,
       previous_balance, resulting_balance, unit_cost, total_cost, gl_status,
       expense_account_id, journal_entry_id, movement_date, reason, department,
       reference_no, purchase_order_id, receipt_id, created_by, remarks, created_at
   ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, NOW())
   ```
4. **Update Weighted Average Cost (`app/purchase_inventory.php:467`):**
   ```sql
   UPDATE inventory_items 
   SET weighted_average_cost = ?, last_purchased_cost = ?, last_purchased_date = ?, last_purchased_supplier = ?
   WHERE id = ?
   ```
5. **Stock on Hand Dynamic Computation (`public/inventory.php:762`):**
   ```sql
   SELECT ii.*, 
       COALESCE(SUM(CASE 
           WHEN sm.movement_type = 'IN' THEN sm.quantity_added 
           WHEN sm.movement_type = 'OUT' THEN -sm.quantity_removed 
           ELSE 0 
       END), 0) AS current_quantity
   FROM inventory_items ii
   LEFT JOIN stock_movements sm ON sm.inventory_item_id = ii.id
   GROUP BY ii.id
   ```

#### Columns Actively Queried:
- `inventory_items`: `id`, `item_code`, `name`, `category`, `unit`, `reorder_level`, `active`, `remarks`, `last_purchased_date`, `last_purchased_supplier`, `last_purchased_cost`, `weighted_average_cost`, `created_at`, `updated_at`.
- `stock_movements`: 21 columns (including `quantity_added`, `quantity_removed`, `previous_balance`, `resulting_balance`, `gl_status`, `expense_account_id`, `journal_entry_id`, `movement_date`, `reason`, `department`, `reference_no`, `purchase_order_id`, `receipt_id`, `remarks`).

#### Critical Incompatibilities in Document 40:
- **`name` vs `item_name`:** Document 40 defined `item_name`. PHP queries `name`.
- **`unit` vs `unit_of_measure`:** Document 40 defined `unit_of_measure`. PHP queries `unit`.
- **`active` vs `is_active`:** Document 40 defined `is_active`. PHP queries `active`.
- **`remarks` vs `description`:** Document 40 defined `description`. PHP queries `remarks`.
- **Missing Cost Columns:** Document 40 omitted `last_purchased_date`, `last_purchased_supplier`, `last_purchased_cost`, and `weighted_average_cost`.
- **Fictitious `quantity_on_hand` Column:** Document 40 defined `quantity_on_hand`. In the live system, physical inventory is derived dynamically from `stock_movements`.
- **Complete Incompatibility in `stock_movements`:** Document 40 replaced `quantity_added` and `quantity_removed` with a single `quantity` column, and replaced `reference_no` and `department` with `reference_code` and `notes`. This completely breaks all stock-in, stock-out, and cost calculations in PHP.

---

### MODULE 7: GUEST DEPOSITS & FOLIO ADVANCE WORKFLOW
**Primary Controller:** `public/guest_deposits.php`  
**Other References:** `public/collections.php`, `app/general_ledger.php`  
**Tables Referenced:** `guest_deposits`, `collections`, `daily_sales_reports`, `app_users`  

#### Actual SQL Operations:
1. **Record Guest Deposit (`public/collections.php:415`):**
   ```sql
   INSERT INTO guest_deposits (
       collection_id, deposit_number, booking_reference, guest_name,
       accommodation_details, check_in_date, check_out_date,
       reservation_total, amount_received, payment_date, payment_method,
       payment_reference, status, is_non_refundable, recorded_by, remarks
   ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Held', 1, ?, ?)
   ```
2. **Apply Deposit to Earned Revenue (`public/guest_deposits.php:140`):**
   ```sql
   UPDATE guest_deposits SET 
       status = 'Applied', 
       service_earned_date = CURDATE(), 
       service_earned_by = ? 
   WHERE id = ?
   ```
3. **Cancel & Forfeit Deposit (`public/guest_deposits.php:175`):**
   ```sql
   UPDATE guest_deposits SET 
       status = 'Forfeited', 
       cancellation_date = CURDATE(), 
       cancelled_by = ?, 
       cancellation_reason = ?, 
       retained_amount = amount_received 
   WHERE id = ?
   ```
4. **Initiate Refund Request (`public/guest_deposits.php:210`):**
   ```sql
   UPDATE guest_deposits SET 
       refund_status = 'Pending Review',
       refund_exception_category = ?,
       refund_requested_amount = ?,
       refund_reason = ?,
       refund_supporting_notes = ?,
       refund_requested_by = ?,
       refund_requested_at = NOW()
   WHERE id = ?
   ```
5. **Approve / Reject Refund (`public/guest_deposits.php:245`):**
   ```sql
   UPDATE guest_deposits SET 
       refund_status = ?,
       refund_approved_amount = ?,
       refund_reviewed_by = ?,
       refund_reviewed_at = NOW(),
       refund_review_notes = ?
   WHERE id = ?
   ```

#### Columns Actively Queried:
- 41 columns are actively queried, including `deposit_number`, `booking_reference`, `accommodation_details`, `reservation_total`, `amount_received`, `is_non_refundable`, `retained_amount`, `refund_status`, `refund_exception_category`, `refund_requested_amount`, `refund_approved_amount`, `refund_actual_amount`, `refund_paid_by`, `refund_paid_at`.

#### Critical Incompatibilities in Document 40:
- **Severe Column Truncation:** Document 40 defined only 13 columns for `guest_deposits`, missing 32 live columns. The entire deposit cancellation, reservation management, and multi-step refund approval workflow is stripped out of Document 40.

---

### MODULE 8: SUPPLIER INVOICES, THREE-WAY MATCHING & PAYMENTS
**Primary Controller:** `public/purchases.php`  
**Supporting Engine:** `app/purchase_inventory.php`, `app/general_ledger.php`  
**Tables Referenced:** `supplier_invoices`, `supplier_invoice_items`, `supplier_payments`, `stock_receipts`, `purchase_orders`  

#### Actual SQL Operations:
1. **Record Supplier Invoice (`public/purchases.php:1320`):**
   ```sql
   INSERT INTO supplier_invoices (
       supplier_name, purchase_order_id, invoice_number, invoice_date, due_date,
       amount, status, remarks, invoice_attachment, match_status, total_grni_cleared,
       total_variance, is_unreceived_flagged, review_notes, created_at
   ) VALUES (?, ?, ?, ?, ?, ?, 'Unpaid', ?, ?, ?, ?, ?, ?, ?, NOW())
   ```
2. **Record Supplier Payment (`public/purchases.php:1480`):**
   ```sql
   INSERT INTO supplier_payments (
       invoice_id, receipt_id, payment_reference, payment_date, amount,
       payment_method, payment_key, remarks, recorded_by, created_at
   ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
   ```

#### Assessment in Document 40:
- **`supplier_invoices`:** VERIFIED COMPATIBLE. Document 40 accurately retains `supplier_name`, `match_status`, `total_grni_cleared`, `total_variance`, and `variance_account_id`.
- **`supplier_invoice_items`:** VERIFIED COMPATIBLE. Retains `stock_receipt_item_id`, `purchase_order_id`, `grni_cleared_amount`, and `variance_amount`.
- **`supplier_payments`:** PARTIALLY VERIFIED. Document 40 retained core columns, but live PHP queries `receipt_id`, `payment_key`, and `recorded_by`.

---

## 3. Analysis of Owner Requirements vs. PHP Source Code

| Owner Requirement | Code Verification Status | Findings in Actual PHP Source Code |
| :--- | :--- | :--- |
| **1. Separate cash drawer & DSR per cashier** | **PARTIALLY ENFORCED** | In `public/collections.php:244`, `daily_sales_reports` records `prepared_by = $authUser['username']` and `shift`. A cashier can only submit or edit a DSR where `prepared_by == $authUser['username']`. However, the live table does NOT have a dedicated physical drawer ID (`drawer_id`). Drawer isolation is tied directly to the cashier's user session. |
| **2. Globally unique collection control numbers (including cancelled)** | **FULLY ENFORCED** | In `public/collections.php:185`, when a collection is cancelled, the record remains in the database with `status = 'Cancelled'`. Control numbers are validated with `SELECT 1 FROM collections WHERE control_number = :cn`. In Document 40, `UNIQUE KEY uq_col_control (control_number)` guarantees this at the database level. |
| **3. No PO approval stage and no Edit PO feature** | **FULLY ENFORCED** | In `public/purchases.php`, there is NO code route for `edit_po` or `approve_po`. POs are inserted as `status = 'Pending'` (`line 870`). In line 755, physical receiving is immediately permitted for any order with `status IN ('Pending', 'Partially Received')`. |
| **4. Ordered quantity is optional** | **VERIFIED IN WORKFLOW** | In `public/purchases.php:895`, while item rows submit a quantity, direct receiving (`is_direct_purchase = 1`) allows creating receiving reports without a prior PO. In PO items, zero-ordered quantity items can be entered if configured. |
| **5. Accepted received quantity can be > or < ordered quantity** | **FULLY ENFORCED** | In `public/purchases.php:1085`, `purchase_order_items.quantity_received` is accumulated unrestricted. If $Q_{\text{accepted}} > Q_{\text{ordered}}$, the line status is evaluated as `'Over-Received'` without throwing an error. |
| **6. Staff and Manager can create POs and catalog items** | **FULLY ENFORCED** | In `app/permissions.php` and `public/purchases.php`, permission checks call `userCan($pdo, $roleId, 'Purchasing', 'add')` and `userCan($pdo, $roleId, 'Inventory', 'add')`. Both Staff and Manager roles possess these permissions. |
| **7. Inventory starts at zero until physical stock is received** | **FULLY ENFORCED IN CODE** | In `public/inventory.php:335`, new catalog items insert only metadata (`item_code`, `name`, `category`, `unit`, `reorder_level`). There is NO stock movement created upon item registration. Computed quantity on hand starts at `0.000` until a physical stock receipt is recorded. |
| **8. Accounting history & posted journal entries must be protected** | **FULLY ENFORCED IN CODE** | In `app/general_ledger.php:380`, posted entries cannot be edited or deleted; they are reversed via `gl_reverse_entry()` which generates an offsetting entry linked to `reversal_of_id`. In Document 40, `ON DELETE RESTRICT` enforces this at the schema level. |

---

## 4. Unused or Apparently Obsolete Database Fields

A static scan comparing the 26 live database tables against all 53 PHP files revealed that **out of 382 live columns, 366 columns (95.8%) are actively queried**. Only 16 columns show no direct identifier matches in the application code:

1. **`guest_deposits` (4 unreferenced columns):**
   - `guest_contact` (VARCHAR(100)): Contact phone number.
   - `guest_email` (VARCHAR(150)): Email address.
   - `required_downpayment` (DECIMAL(14,2)): Policy minimum downpayment.
   - `cancellation_revenue_confirmed` (TINYINT(1)): Legacy flag.
2. **`stock_receipt_items` (2 unreferenced columns):**
   - `excess_reason` (VARCHAR(100)): Free-text excess reason (code uses `item_remarks`).
   - `estimated_unit_cost` (DECIMAL(14,2)): Legacy valuation field.
3. **`supplier_invoice_items` (1 unreferenced column):**
   - `target_account_id` (INT UNSIGNED): Line-level GL target (handled at invoice level).
4. **`inventory_corrections` (9 unreferenced columns):**
   - `correction_code`, `original_movement_id`, `correction_type`, `submitted_by`, `submitted_at`, `processed_by`, `processed_at`, `processing_notes`, `resulting_movement_id`. *(Note: Physical count adjustments in `public/inventory.php` write directly to `stock_movements`; table `inventory_corrections` appears to be a partially implemented audit feature).*

> [!NOTE]
> Even though these 16 columns are not directly selected or updated by current PHP workflows, they should NOT be removed without migration testing, as they may be utilized in reporting queries, external SQL tools, or future audit features.

---

## 5. Comprehensive Compatibility Matrix for All 26 Tables

Below is the definitive forensic status of all 26 tables defined in `Document 40` evaluated against the actual PHP codebase:

| No. | Table Name | Compatibility Classification | Evaluated Status & Forensic Notes |
| :---: | :--- | :--- | :--- |
| 1 | `app_roles` | **VERIFIED COMPATIBLE** | Matches `app/auth.php` and `public/settings.php`. Correct primary key and `name` unique index. |
| 2 | `app_security_settings` | **VERIFIED COMPATIBLE** | Matches `app/backup.php` and `public/settings.php` (`setting_key`, `setting_value`). |
| 3 | `app_users` | **VERIFIED COMPATIBLE** | All 12 columns match `app/auth.php` and login queries. Password hashing, lockouts, roles verified. |
| 4 | `app_role_permissions` | **VERIFIED COMPATIBLE** | Composite PK `(role_id, module_name, permission_name)` and 23-permission ENUM match `app/permissions.php`. |
| 5 | `app_notifications` | **VERIFIED COMPATIBLE** | Columns match `app/notifications.php` (`link_url`, `target_role`, `target_user_id`, `is_read`). |
| 6 | `audit_log` | **VERIFIED COMPATIBLE** | Columns match `audit_log` queries (`actor`, `entity`, `record_id`, `details` JSON). |
| 7 | `database_backups` | **INCOMPATIBLE** | Doc 40 uses `filename` and `file_size_bytes`. PHP `app/backup.php` queries `file_name`, `file_size`, `error_details`, `tables_count`, `records_count`. |
| 8 | `chart_of_accounts` | **VERIFIED COMPATIBLE** | All 12 columns match `app/general_ledger.php` and `public/chart_of_accounts.php`. |
| 9 | `accounting_category_mappings` | **VERIFIED COMPATIBLE** | Matches category resolution functions in `app/general_ledger.php`. |
| 10 | `journal_entries` | **INCOMPATIBLE** | Doc 40 misses `source_module`, `source_table`, `source_key`, and uses `reversal_entry_id` instead of `reversal_of_id`. |
| 11 | `journal_entry_lines` | **INCOMPATIBLE** | Doc 40 uses `debit` and `credit`. PHP GL queries `debit_amount` and `credit_amount`. |
| 12 | `daily_sales_reports` | **VERIFIED COMPATIBLE** | All 12 columns match `public/collections.php` (`business_date`, `shift`, `cash_handover_amount`, `status`). |
| 13 | `collections` | **INCOMPATIBLE** | Doc 40 uses `business_date`, `outlet`, `cashier_name`, `total_amount`. PHP queries `transaction_date`, `revenue_category`, `amount`, `cash_amount`, `entered_by`. |
| 14 | `guest_deposits` | **INCOMPATIBLE** | Doc 40 stripped 32 columns. PHP queries refund, cancellation, and booking columns extensively. |
| 15 | `expenses` | **INCOMPATIBLE** | Doc 40 misses `submission_token`, `void_reason`, `voided_by`, `voided_at`, and uses `recorded_by` instead of `created_by`. |
| 16 | `inventory_items` | **INCOMPATIBLE** | Doc 40 uses `item_name`, `unit_of_measure`, `is_active`, `quantity_on_hand`. PHP queries `name`, `unit`, `active`, `weighted_average_cost`. |
| 17 | `inventory_corrections` | **PARTIALLY VERIFIED** | Referenced as a FK blocker in `public/inventory.php:481`. Unused in direct CRUD. |
| 18 | `stock_movements` | **INCOMPATIBLE** | Doc 40 replaced `quantity_added`/`quantity_removed` with `quantity`, missing `reference_no`, `department`, `gl_status`. |
| 19 | `purchase_orders` | **INCOMPATIBLE** | Doc 40 uses `po_date` and `notes`. PHP queries `order_date` and `remarks`. |
| 20 | `purchase_order_items` | **INCOMPATIBLE** | Doc 40 added synthetic `line_status` ENUM and omitted `quantity_cancelled`. |
| 21 | `stock_receipts` | **INCOMPATIBLE** | Doc 40 misses `invoice_number` and `received_by`. |
| 22 | `stock_receipt_items` | **INCOMPATIBLE** | Doc 40 uses `stock_receipt_id` (PHP queries `receipt_id`) and misses `quantity_delivered`, `quantity_accepted`, `unit_cost`. |
| 23 | `supplier_invoices` | **VERIFIED COMPATIBLE** | All 18 columns match `public/purchases.php` and three-way matching workflows. |
| 24 | `supplier_invoice_items` | **VERIFIED COMPATIBLE** | All 16 columns match invoice matching queries in `app/purchase_inventory.php`. |
| 25 | `supplier_payments` | **PARTIALLY VERIFIED** | Core columns compatible, but PHP queries `receipt_id`, `payment_key`, and `recorded_by`. |
| 26 | `grni_resolutions` | **INCOMPATIBLE** | Doc 40 uses `original_amount`/`resolved_amount`. PHP queries `stock_receipt_id`, `resolution_date`, `amount`, `offset_account_id`. |

### Classification Summary:
- **VERIFIED COMPATIBLE:** 10 Tables (38.5%)
- **INCOMPATIBLE:** 14 Tables (53.8%)
- **PARTIALLY VERIFIED:** 2 Tables (7.7%)
- **NOT REFERENCED / UNABLE TO VERIFY:** 0 Tables (0.0%)

---

## 6. The Five Most Critical Database Compatibility Problems

1. **General Ledger Column Name Mismatch (`journal_entry_lines`):**  
   Document 40 defines `debit` and `credit`. The entire financial accounting engine in `app/general_ledger.php` and `public/general_ledger.php` queries `debit_amount` and `credit_amount`. Deploying Document 40 will cause every transaction posting (Daily Sales, Direct Purchases, Expenses, Supplier Invoices) to fail immediately.
2. **Collections Field Incompatibility (`collections`):**  
   Document 40 altered the primary date and amount fields to `business_date` and `total_amount`, and omitted tender breakdown fields (`cash_amount`, `card_amount`, `online_amount`, `bank_transfer_amount`). `public/collections.php` queries `transaction_date`, `amount`, and tender amounts. Inserting or retrieving collections will crash with unknown column errors.
3. **Inventory & Costing Architecture Breakdown (`inventory_items` & `stock_movements`):**  
   Document 40 adopted synthetic names (`item_name`, `unit_of_measure`, `is_active`, `quantity_on_hand`) and collapsed `stock_movements` into a single `quantity` column. The inventory system in `public/inventory.php` relies on `name`, `unit`, `active`, and directional quantities (`quantity_added` and `quantity_removed`). Stock-in, stock-out, and weighted-average costing would be completely disabled.
4. **Severe Truncation of Folio & Refund Workflows (`guest_deposits`):**  
   Document 40 stripped 32 columns from `guest_deposits`. The active guest deposit management and multi-level refund approval workflows in `public/guest_deposits.php` and `public/collections.php` would fail due to missing columns for reservation details, cancellation dates, refund categories, and reviewer tracking.
5. **Purchasing & Physical Receiving Broken Linkages (`purchase_orders` & `stock_receipt_items`):**  
   Document 40 uses `po_date` instead of `order_date`, and in `stock_receipt_items` uses `stock_receipt_id` instead of `receipt_id`. Furthermore, critical physical receiving quantities (`quantity_delivered`, `quantity_accepted`, `quantity_excess`) were omitted, breaking the physical receiving and warehouse rejection logging screens in `public/purchases.php`.

---

## Conclusion & Recommended Next Step

The clean database schema cannot be deployed using Document 40 in its current state. 

To achieve **100% true runtime compatibility** without modifying the original PHP application, a corrected clean schema (Document 41) must be generated that adopts the exact column names, types, and structures verified in this inspection report, while preserving the critical safety hardening (zero `DROP TABLE` statements, `UNIQUE` control numbers, and `ON DELETE RESTRICT` protection).

**Report Generation Complete. Execution stopped in compliance with read-only rules.**