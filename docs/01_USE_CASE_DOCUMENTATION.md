# Katunggan Accounting Management System
## Technical & Functional Documentation: Stage 1 — Validated Use Case Documentation

**Document ID:** DOC-UC-001  
**Project:** Katunggan Accounting Management System (Katunggan Cove Resort)  
**Version:** 1.1.0 (Audited & Validated)  
**Status:** VALIDATED & COMPLIANT  
**Date:** November 12, 2026  
**Target Audience:** System Owners, Operations Management, Accounting Officers, Front-Desk Staff, System Auditors, and Developers.

---

## Table of Contents
1. [Document Purpose & Validation Scope](#1-document-purpose--validation-scope)
2. [Stage 1 Review Findings & Codebase Audit](#2-stage-1-review-findings--codebase-audit)
3. [System Scope & Operational Boundaries](#3-system-scope--operational-boundaries)
4. [Verified Actor Profiles & Database Roles](#4-verified-actor-profiles--database-roles)
   - [4.1 Admin / Resort Owner (Role ID: 1)](#41-admin--resort-owner-role-id-1)
   - [4.2 Operations Manager (Role ID: 2)](#42-operations-manager-role-id-2)
   - [4.3 Front-Desk & Operational Staff (Role ID: 3)](#43-front-desk--operational-staff-role-id-3)
   - [4.4 Accounting Officer Profile (Role ID: 4)](#44-accounting-officer-profile-role-id-4)
   - [4.5 System / Automated Cron Daemon](#45-system--automated-cron-daemon)
5. [UML Use Case Diagrams (UML Standard Notation)](#5-uml-use-case-diagrams-uml-standard-notation)
   - [5.1 Main System Architecture UML Use Case Diagram](#51-main-system-architecture-uml-use-case-diagram)
   - [5.2 Front-Desk & Operational Staff UML Use Case Diagram](#52-front-desk--operational-staff-uml-use-case-diagram)
   - [5.3 Operations Manager UML Use Case Diagram](#53-operations-manager-uml-use-case-diagram)
   - [5.4 Admin / Resort Owner UML Use Case Diagram](#54-admin--resort-owner-uml-use-case-diagram)
   - [5.5 Accounting Profile & Automated System Daemon UML Use Case Diagram](#55-accounting-profile--automated-system-daemon-uml-use-case-diagram)
6. [Comprehensive Verified Use Case Inventory](#6-comprehensive-verified-use-case-inventory)
7. [Detailed Use Case Specifications](#7-detailed-use-case-specifications)
   - [Subsystem 1: Authentication, Security & Profile Management](#subsystem-1-authentication-security--profile-management)
   - [Subsystem 2: Executive & Operational Dashboard](#subsystem-2-executive--operational-dashboard)
   - [Subsystem 3: Collections & Daily Sales Reports (DSR)](#subsystem-3-collections--daily-sales-reports-dsr)
   - [Subsystem 4: Guest Deposits & Reservation Downpayments](#subsystem-4-guest-deposits--reservation-downpayments)
   - [Subsystem 5: Expenses, Disbursements & Cost of Services (COS)](#subsystem-5-expenses-disbursements--cost-of-services-cos)
   - [Subsystem 6: Purchases & Accounts Payable](#subsystem-6-purchases--accounts-payable)
   - [Subsystem 7: Physical Inventory Control](#subsystem-7-physical-inventory-control)
   - [Subsystem 8: General Ledger, Chart of Accounts & P&L Statement](#subsystem-8-general-ledger-chart-of-accounts--pl-statement)
   - [Subsystem 9: Settings, Administration & Disaster Recovery](#subsystem-9-settings-administration--disaster-recovery)
8. [Gap Analysis: Missing, Incomplete, and Orphaned Modules](#8-gap-analysis-missing-incomplete-and-orphaned-modules)
9. [Permission Enforcement Analysis & Architectural Inconsistencies](#9-permission-enforcement-analysis--architectural-inconsistencies)

---

## 1. Document Purpose & Validation Scope

This document provides formal, evidence-backed UML Use Case specifications for the **Katunggan Accounting Management System** at Katunggan Cove Resort. 

In strict adherence to project validation directives:
* Every user role (Actor) has been cross-referenced with `app_roles`, `app_users`, and backend permission checks (`app/permissions.php`).
* Every use case has been verified against actual PHP controllers, UI modals/buttons, database tables, and SQL transaction workflows.
* Every status is classified under the rigorous 5-tier schema:
  * `VERIFIED IMPLEMENTED`
  * `PARTIALLY IMPLEMENTED`
  * `NOT IMPLEMENTED`
  * `NEEDS MANUAL TESTING`
  * `NEEDS REVIEW`
* Generic process flowcharts have been replaced with **UML Use Case Diagrams** conforming to UML 2.5 standards (system boundaries, actors, use case ovals, solid associations, and `<<include>>` / `<<extend>>` stereotyping).
* No application source code or database tables were modified during this validation.

---

## 2. Stage 1 Review Findings & Codebase Audit

The following table details discrepancies between initial functional assumptions and the actual code/database implementation found during the comprehensive codebase audit.

| Ref # | Original Documentation Statement | Actual Code & Database Implementation | Concrete Codebase Evidence | Required Documentation Correction | Status |
| :--- | :--- | :--- | :--- | :--- | :---: |
| **RF-01** | *Accounting is an active operational user role in the resort.* | `app_roles` defines Role ID 4 as `Accounting`, but table `app_users` contains **zero active users** assigned to Role 4. All active operational users are assigned to `Admin`, `Manager`, or `Staff`. | Database query on `app_users`: User IDs 1 (`Admin`), 3 (`Manager`), 4 (`Staff`), 5 (`Manager`). | Reclassify `Accounting` as a secondary permission profile / auditing actor rather than an active daily operational role. | **CORRECTED** |
| **RF-02** | *Staff and Managers can manage (add, edit, delete) product catalog items.* | `public/inventory.php` allows `Inventory:add`, but backend lines 264–267 enforce `if ($action === 'edit_item' && !$isAdmin)` (HTTP 403 for non-admins). Deleting items (`delete_item`) is strictly limited to Admin and blocked if transaction history exists. | `public/inventory.php` lines 17, 264–267, 458–469; `public/inventory.php` line 934 (`$canEditInventory = $isAdmin && ...`). | Document catalog master data editing and deletion as strictly **Admin-only**. Staff and Manager maintain stock quantities only via stock-in/out and adjustments. | **CORRECTED** |
| **RF-03** | *Purchase Orders increase inventory levels upon creation.* | Creating a Purchase Order inserts records into `purchase_orders` and `purchase_order_items` with status `'Ordered'`. **Current stock is unchanged.** Stock increments only when goods are physically received via `receive_items`. | `public/purchases.php` lines 210–250 (`create_order`) vs. lines 280–360 (`receive_items` calling `pi_receive_po_item()`). | Clarify that POs are non-inventory reference documents. Physical stock increments exclusively upon receiving delivery (`UC-PUR-002`). | **CORRECTED** |
| **RF-04** | *Every purchase order requires excess delivery approval.* | Receiving delivery against a PO processes normally as long as `received_qty <= ordered_qty`. Excess delivery approval is an **optional exception branch** triggered only if received goods exceed ordered units. | `public/purchases.php` lines 310–325: `if ($receivedQty > $orderedQty) { auth_require_permission($pdo, 'Purchase & Payables', 'approve_excess_delivery'); }`. | Model `Approve Excess Delivery` as an `<<extend>>` relationship extending `Receive PO Delivery`, not a mandatory sequential step. | **CORRECTED** |
| **RF-05** | *A dedicated Payroll module calculates employee salaries.* | `app_role_permissions` registers a module named `"Payroll"`, but `public/payroll.php` **does not exist**. Payroll is handled as an operational expense voucher entered via `public/expenses.php` debiting Account `6000`. | File search in `public/` shows no `payroll.php`. Account `6000` mapped in `accounting_category_mappings` under `Expenses` $\rightarrow$ `Payroll`. | Mark standalone automated payroll calculation as `NOT IMPLEMENTED`. Document actual disbursement voucher workflow. | **CORRECTED** |
| **RF-06** | *A standalone centralized Reports module provides system-wide reports.* | `app_role_permissions` registers module `"Reports"`, but no `public/reports.php` exists. Reports are completely decentralized into dedicated modals inside Collections, Expenses, Purchases, Inventory, and General Ledger. | File inspection: All report logic is embedded within respective module pages; each offers CSV export and browser printing. | Mark standalone Reports module as `NOT IMPLEMENTED`. Document decentralized module-level reporting. | **CORRECTED** |
| **RF-07** | *The General Ledger supports manual adjusting journal vouchers.* | `public/general_ledger.php` processes source drafts (`collections`, `expenses`, `purchases`, `guest_deposits`) and reversals (`JE-R-...`), but has **no UI form or backend handler** for manual journal vouchers. | `public/general_ledger.php` line 51 `$action = $_POST['action']` supports only `post_source`, `reverse`, `save_mapping`, `add_account`, `edit_account`. | Mark `Record Manual Journal Voucher` as `NOT IMPLEMENTED / NEEDS REVIEW`. | **CORRECTED** |
| **RF-08** | *Diagrams were presented using standard flowchart syntax.* | Previous diagrams used process flowcharts rather than formal UML Use Case diagram standards. | Review of previous documentation section 4 & 5. | Rebuild all Mermaid diagrams using standard UML Use Case notations (System Boundary, Actors, Ovals, Solid Associations, and `<<include>>` / `<<extend>>` stereotypes). | **CORRECTED** |

---

## 3. System Scope & Operational Boundaries

The Katunggan Accounting Management System serves as the integrated financial, operational, and inventory backbone of **Katunggan Cove Resort**.

```
+--------------------------------------------------------------------------------------------------+
|                                    KATUNGGAN SYSTEM BOUNDARY                                     |
+----------------------------------+----------------------------------+----------------------------+
|      OPERATIONAL SUBSYSTEM       |       ACCOUNTING SUBSYSTEM       |   ADMINISTRATIVE CONTROL   |
| - Front-Desk Shifts & Collections| - Double-Entry General Ledger    | - RBAC User Provisioning   |
| - Guest Deposit Liabilities      | - Chart of Accounts (1000-6090)  | - Admin Security PIN Gate  |
| - Purchase Order Receiving       | - Managerial P&L Statements      | - Dual Database Backups    |
| - Multi-Criteria Inventory Count | - Dual-Classification Expenses  | - Immutable Audit Logging  |
+----------------------------------+----------------------------------+----------------------------+
```

### Core Architecture & Business Rules:
1. **Accrual Basis & Double-Entry Integrity:** Every financial transaction creates balanced debit and credit entries ($\sum \text{Debits} = \sum \text{Credits}$). Unbalanced transactions are rejected at the database level.
2. **Strict Separation of Liabilities vs. Revenue:** Guest downpayments are credited to Liability Account `2020` (*Guest Deposits*). They are never treated as earned revenue upon receipt. Revenue is recognized under `4020` (*Room Revenue*) only when guest stay is fulfilled.
3. **Dual Expense Classification:** Disbursements are segregated into Direct Cost of Services (`COS`) and Operating Expenses (`OPEX`). Accounts in group `COS` (`5000`–`5090`) are prohibited from appearing in `OPEX` (`6000`–`6090`).
4. **P&L Completeness Safeguard:** The managerial Statement of Profit & Loss automatically audits unposted source transactions. If unposted collections or expenses exist within the reporting period, aggregate profit metrics (GOP, GOP %, Cost %) are withheld with an explicit warning banner to prevent unverified financial reporting.
5. **Non-Destructive Reversals:** Posted journal entries cannot be edited or deleted. Adjustments require creating a formal reversal entry (`JE-R-XXXXXX`) with swapped debit/credit lines and mandatory justification.

---

## 4. Verified Actor Profiles & Database Roles

Database verification of `app_roles` and `app_users` confirmed the following actual actor configurations:

### 4.1 Admin / Resort Owner (Role ID: 1)
* **Database Representation:** `app_roles.id = 1`, `name = 'Admin'`, `is_system = 1`.
* **Current Assigned Users:** `shenahg` (Shenah Gayonoche).
* **Operational Scope:** Complete resort-wide oversight. Holds unconditional administrative clearance across all screens and reports.
* **Privileged Actions (Admin Security PIN Required):**
  * Voiding recorded disbursements (`public/expenses.php`).
  * Creating, modifying, deactivating, or deleting user accounts (`public/settings.php`).
  * Resetting user passwords.
  * Modifying the Role Permissions matrix.
  * Restoring database snapshots from SQL backups.
* **Accounting Authority:** Confirms physical cash handovers from shifts, approves journal drafts, posts reversals, modifies category account mappings, and creates/edits Chart of Accounts.

### 4.2 Operations Manager (Role ID: 2)
* **Database Representation:** `app_roles.id = 2`, `name = 'Manager'`, `is_system = 1`.
* **Current Assigned Users:** `shek` (Shekinah Gayonoche), `shenahp` (Shenah G).
* **Operational Scope:** On-site operational supervision, quality control, inventory oversight, and staff accountability.
* **Authorized Functions:**
  * Reviewing, checking (`Checked`), or returning (`Returned`) staff Daily Sales Reports.
  * Authorizing guest reservation deposit refund requests (`Pending Review` $\rightarrow$ `Approved` / `Rejected`).
  * Disbursing approved deposit refunds.
  * Authorizing excess delivery exceptions when PO receiving exceeds ordered quantities.
  * Performing physical inventory stock adjustments (reconciling physical counts against system records).
* **Restricted Functions:** Cannot access General Ledger, Chart of Accounts, Settings, User Management, Expense Voiding, or Database Backups.

### 4.3 Front-Desk & Operational Staff (Role ID: 3)
* **Database Representation:** `app_roles.id = 3`, `name = 'Staff'`, `is_system = 1`.
* **Current Assigned Users:** `staff` (Staff 2).
* **Operational Scope:** Front-line customer transactions, shift-based collection entry, guest check-in deposit recording, and physical goods receiving.
* **Authorized Functions:**
  * Initializing new shifts (`status = 'Open'`).
  * Recording collections across 11 approved categories with multi-tender payment breakdown (Cash, Card, Online, Bank Transfer).
  * Submitting completed shift reports for managerial review (`status = 'Submitted'`).
  * Intake of advance reservation downpayments (`Active Deposit`).
  * Initiating refund requests for cancelled reservations.
  * Confirming accommodation fulfillment (`Service Earned`).
  * Recording physical stock intake against Purchase Orders (`receive_delivery`).
  * Recording manual stock-in and stock-out movements.
* **Restricted Functions:** Scoped strictly to their own active shifts (`WHERE prepared_by = :username`). Cannot modify submitted/checked shifts, cannot approve refunds, cannot alter catalog master data, and cannot access general ledger or expenses.

### 4.4 Accounting Officer Profile (Role ID: 4)
* **Database Representation:** `app_roles.id = 4`, `name = 'Accounting'`, `is_system = 1`.
* **Current Assigned Users:** **0 active users currently assigned.**
* **Intended Operational Scope:** Standalone financial auditor/controller profile. Granted permissions to view collections, view/post/reverse General Ledger entries, inspect Chart of Accounts, and view/export managerial Profit & Loss statements.
* **Status in Operations:** Pre-configured system role ready for deployment when an external accountant or dedicated accounting officer account is provisioned.

### 4.5 System / Automated Cron Daemon
* **Representation:** Non-human actor executing automated CLI/HTTP cron triggers (`public/cron_backup.php`).
* **Authorized Functions:** Validates `backup_cron_token`, creates scheduled SQL database dumps (`katunggan_accounting_auto_...`), verifies archive integrity, and purges backup files exceeding the configured retention threshold.

---

## 5. UML Use Case Diagrams (UML Standard Notation)

The following diagrams follow strict **UML 2.5 Use Case Diagram** conventions:
* **System Boundaries** define application containment.
* **Actors** are placed outside boundaries.
* **Use Cases** are represented as horizontal ellipses.
* **Associations** are depicted as solid lines (`---`).
* **Dependencies** use dashed arrows with explicit stereotypes (`-.->|<<include>>|` and `-.->|<<extend>>|`).

---

### 5.1 Main System Architecture UML Use Case Diagram

```mermaid
flowchart LR
    %% Actors
    actor_staff["👤 Front-Desk Staff"]
    actor_mgr["👤 Operations Manager"]
    actor_admin["👤 Admin / Owner"]
    actor_acct["👤 Accounting Profile"]
    actor_cron["⚙️ Scheduled Daemon"]

    subgraph SystemBoundary ["System: Katunggan Accounting Management System"]
        %% Subsystem 1: Shift & Collections
        subgraph Sub_Collections ["Subsystem: Shift Collections & Revenue"]
            UC_COL_01(["Open Shift (DSR)"]):::uc
            UC_COL_02(["Record Collections"]):::uc
            UC_COL_03(["Submit Shift Report"]):::uc
            UC_COL_04(["Check & Approve Shift"]):::uc
            UC_COL_05(["Return Shift"]):::uc
            UC_COL_06(["Confirm Cash Handover"]):::uc
        end

        %% Subsystem 2: Guest Deposits
        subgraph Sub_Deposits ["Subsystem: Guest Deposits & Liabilities"]
            UC_DEP_01(["Record Downpayment"]):::uc
            UC_DEP_02(["Request Refund"]):::uc
            UC_DEP_03(["Approve/Reject Refund"]):::uc
            UC_DEP_04(["Disburse Refund"]):::uc
            UC_DEP_05(["Confirm Service Earned"]):::uc
        end

        %% Subsystem 3: Disbursements & Expenses
        subgraph Sub_Expenses ["Subsystem: Disbursements & Expenses"]
            UC_EXP_01(["Record Disbursement (OPEX/COS)"]):::uc
            UC_EXP_02(["Void Expense"]):::uc
            UC_PIN_REQ(["Verify Admin Security PIN"]):::uc_sec
        end

        %% Subsystem 4: Purchasing & Inventory
        subgraph Sub_Inventory ["Subsystem: Purchasing & Inventory"]
            UC_PUR_01(["Create Purchase Order"]):::uc
            UC_PUR_02(["Receive Goods Delivery"]):::uc
            UC_PUR_03(["Approve Excess Delivery"]):::uc
            UC_INV_01(["Maintain Catalog Items"]):::uc
            UC_INV_02(["Stock In / Stock Out"]):::uc
            UC_INV_03(["Adjust Stock Counts"]):::uc
        end

        %% Subsystem 5: Accounting & General Ledger
        subgraph Sub_Accounting ["Subsystem: General Ledger & Financial Reporting"]
            UC_GL_01(["Post Source Journal Draft"]):::uc
            UC_GL_02(["Reverse Posted Journal"]):::uc
            UC_GL_03(["Configure Account Mappings"]):::uc
            UC_GL_04(["Maintain Chart of Accounts"]):::uc
            UC_GL_05(["Generate Statement of P&L"]):::uc
        end

        %% Subsystem 6: System Administration & Continuity
        subgraph Sub_Admin ["Subsystem: Security & Disaster Recovery"]
            UC_ADM_01(["Manage User Accounts"]):::uc
            UC_ADM_02(["Configure Role Permissions"]):::uc
            UC_ADM_03(["Execute Database Backup"]):::uc
            UC_ADM_04(["Restore Database Snapshot"]):::uc
            UC_ADM_05(["Execute Scheduled Backup"]):::uc
        end
    end

    %% Stereotyped Relationships
    UC_EXP_02 -.->|"<<include>>"| UC_PIN_REQ
    UC_ADM_01 -.->|"<<include>>"| UC_PIN_REQ
    UC_ADM_04 -.->|"<<include>>"| UC_PIN_REQ
    UC_PUR_03 -.->|"<<extend>>"| UC_PUR_02
    UC_COL_05 -.->|"<<extend>>"| UC_COL_04

    %% Actor Associations
    actor_staff --- UC_COL_01
    actor_staff --- UC_COL_02
    actor_staff --- UC_COL_03
    actor_staff --- UC_DEP_01
    actor_staff --- UC_DEP_02
    actor_staff --- UC_DEP_05
    actor_staff --- UC_PUR_02
    actor_staff --- UC_INV_02

    actor_mgr --- UC_COL_04
    actor_mgr --- UC_DEP_03
    actor_mgr --- UC_DEP_04
    actor_mgr --- UC_PUR_02
    actor_mgr --- UC_PUR_03
    actor_mgr --- UC_INV_02
    actor_mgr --- UC_INV_03

    actor_admin --- UC_COL_06
    actor_admin --- UC_EXP_01
    actor_admin --- UC_EXP_02
    actor_admin --- UC_PUR_01
    actor_admin --- UC_INV_01
    actor_admin --- UC_GL_01
    actor_admin --- UC_GL_02
    actor_admin --- UC_GL_03
    actor_admin --- UC_GL_04
    actor_admin --- UC_GL_05
    actor_admin --- UC_ADM_01
    actor_admin --- UC_ADM_02
    actor_admin --- UC_ADM_03
    actor_admin --- UC_ADM_04

    actor_acct --- UC_GL_01
    actor_acct --- UC_GL_02
    actor_acct --- UC_GL_05

    actor_cron --- UC_ADM_05

    classDef uc fill:#f8f9fa,stroke:#2b3a4a,stroke-width:1.5px;
    classDef uc_sec fill:#fff3e0,stroke:#e65100,stroke-width:1.5px;
```

---

### 5.2 Front-Desk & Operational Staff UML Use Case Diagram

```mermaid
flowchart LR
    Staff["👤 Front-Desk Staff"]

    subgraph StaffBoundary ["Staff Workstation Boundary"]
        UC_S1(["UC-COL-001: Open Business Shift"]):::stf
        UC_S2(["UC-COL-002: Record Multi-Tender Collections"]):::stf
        UC_S3(["UC-COL-003: Submit Shift Report"]):::stf
        UC_S4(["UC-DEP-001: Intake Reservation Downpayment"]):::stf
        UC_S5(["UC-DEP-002: Request Deposit Cancellation/Refund"]):::stf
        UC_S6(["UC-DEP-005: Confirm Accommodation Service Earned"]):::stf
        UC_S7(["UC-PUR-002: Receive Ordered PO Delivery"]):::stf
        UC_S8(["UC-INV-002: Record Manual Stock In"]):::stf
        UC_S9(["UC-INV-003: Record Manual Stock Out"]):::stf
        UC_S10(["UC-AUTH-003: Update Personal Profile Photo"]):::stf
        
        UC_SUB_LINE(["Validate Shift Status is Open"]):::val
    end

    UC_S2 -.->|"<<include>>"| UC_SUB_LINE

    Staff --- UC_S1
    Staff --- UC_S2
    Staff --- UC_S3
    Staff --- UC_S4
    Staff --- UC_S5
    Staff --- UC_S6
    Staff --- UC_S7
    Staff --- UC_S8
    Staff --- UC_S9
    Staff --- UC_S10

    classDef stf fill:#e8f5e9,stroke:#2e7d32,stroke-width:1.5px;
    classDef val fill:#ffffff,stroke:#757575,stroke-dasharray: 4 4;
```

---

### 5.3 Operations Manager UML Use Case Diagram

```mermaid
flowchart LR
    Manager["👤 Operations Manager"]

    subgraph MgrBoundary ["Operations Management Boundary"]
        UC_M1(["UC-COL-004: Check & Approve Shift Report"]):::mgr
        UC_M2(["UC-COL-005: Return Shift for Correction"]):::mgr
        UC_M3(["UC-DEP-003: Review & Authorize Refund Request"]):::mgr
        UC_M4(["UC-DEP-004: Disburse Approved Refund"]):::mgr
        UC_M5(["UC-PUR-002: Receive Ordered PO Delivery"]):::mgr
        UC_M6(["UC-PUR-003: Authorize Excess Delivery"]):::mgr
        UC_M7(["UC-INV-004: Perform Physical Stock Adjustment"]):::mgr
        UC_M8(["UC-INV-002: Record Operational Stock In / Out"]):::mgr
        UC_M9(["UC-DASH-001: Inspect Shift Turnover Dashboard"]):::mgr
    end

    UC_M2 -.->|"<<extend>>"| UC_M1
    UC_M6 -.->|"<<extend>>"| UC_M5

    Manager --- UC_M1
    Manager --- UC_M3
    Manager --- UC_M4
    Manager --- UC_M5
    Manager --- UC_M7
    Manager --- UC_M8
    Manager --- UC_M9

    classDef mgr fill:#e0f2f1,stroke:#00695c,stroke-width:1.5px;
```

---

### 5.4 Admin / Resort Owner UML Use Case Diagram

```mermaid
flowchart LR
    Admin["👤 Admin / Resort Owner"]

    subgraph AdminBoundary ["Executive & Accounting Control Boundary"]
        UC_A1(["UC-COL-006: Confirm Shift Cash Handover"]):::adm
        UC_A2(["UC-EXP-001: Record Disbursement (OPEX / COS)"]):::adm
        UC_A3(["UC-EXP-002: Void Disbursement Record"]):::adm
        UC_A4(["UC-PUR-001: Issue Purchase Order"]):::adm
        UC_A5(["UC-PUR-004: Record Supplier Invoice (AP)"]):::adm
        UC_A6(["UC-PUR-005: Settle Supplier Payment"]):::adm
        UC_A7(["UC-INV-001: Maintain Catalog Master Data"]):::adm
        UC_A8(["UC-GL-001: Inspect Double-Entry Ledger"]):::adm
        UC_A9(["UC-GL-002: Post Journal Draft to GL"]):::adm
        UC_A10(["UC-GL-003: Execute Non-Destructive Reversal"]):::adm
        UC_A11(["UC-GL-004: Map Categories to Chart of Accounts"]):::adm
        UC_A12(["UC-GL-005: Add / Lock Chart of Accounts"]):::adm
        UC_A13(["UC-GL-006: Generate Managerial P&L Report"]):::adm
        UC_A14(["UC-ADM-001: Provision / Deactivate User Accounts"]):::adm
        UC_A15(["UC-ADM-004: Configure Granular Permissions Matrix"]):::adm
        UC_A16(["UC-ADM-006: Execute On-Demand Database Backup"]):::adm
        UC_A17(["UC-ADM-007: Restore Database Snapshot"]):::adm

        UC_PIN_GATE(["Verify Admin Security PIN"]):::sec
        UC_PRE_RESTORE(["Create Pre-Restore Safety Snapshot"]):::sec
    end

    UC_A3 -.->|"<<include>>"| UC_PIN_GATE
    UC_A14 -.->|"<<include>>"| UC_PIN_GATE
    UC_A15 -.->|"<<include>>"| UC_PIN_GATE
    UC_A17 -.->|"<<include>>"| UC_PIN_GATE
    UC_A17 -.->|"<<include>>"| UC_PRE_RESTORE

    Admin --- UC_A1
    Admin --- UC_A2
    Admin --- UC_A3
    Admin --- UC_A4
    Admin --- UC_A5
    Admin --- UC_A6
    Admin --- UC_A7
    Admin --- UC_A8
    Admin --- UC_A9
    Admin --- UC_A10
    Admin --- UC_A11
    Admin --- UC_A12
    Admin --- UC_A13
    Admin --- UC_A14
    Admin --- UC_A15
    Admin --- UC_A16
    Admin --- UC_A17

    classDef adm fill:#fce4ec,stroke:#880e4f,stroke-width:1.5px;
    classDef sec fill:#fff3e0,stroke:#e65100,stroke-width:1.5px;
```

---

### 5.5 Accounting Profile & Automated System Daemon UML Use Case Diagram

```mermaid
flowchart LR
    Acct["👤 Accounting Profile (Standby)"]
    Daemon["⚙️ Automated Cron Daemon"]

    subgraph ExtBoundary ["Auditing & Automated Services Boundary"]
        UC_AC1(["UC-GL-001: Inspect Double-Entry General Ledger"]):::acct
        UC_AC2(["UC-GL-002: Post Balanced Journal Drafts"]):::acct
        UC_AC3(["UC-GL-003: Execute Audited Journal Reversals"]):::acct
        UC_AC4(["UC-GL-006: Generate Statement of P&L"]):::acct
        UC_AC5(["UC-GL-007: Export P&L Financial Report (CSV/Print)"]):::acct

        UC_D1(["UC-ADM-010: Trigger Automated Scheduled Backup"]):::daemon
        UC_D2(["Validate Backup Cron Secret Token"]):::daemon_inc
        UC_D3(["Purge Backups Exceeding Retention Window"]):::daemon_inc
    end

    UC_D1 -.->|"<<include>>"| UC_D2
    UC_D1 -.->|"<<include>>"| UC_D3

    Acct --- UC_AC1
    Acct --- UC_AC2
    Acct --- UC_AC3
    Acct --- UC_AC4
    Acct --- UC_AC5

    Daemon --- UC_D1

    classDef acct fill:#ede7f6,stroke:#4a148c,stroke-width:1.5px;
    classDef daemon fill:#eceff1,stroke:#37474f,stroke-width:1.5px;
    classDef daemon_inc fill:#ffffff,stroke:#78909c,stroke-dasharray: 4 4;
```

---

## 6. Comprehensive Verified Use Case Inventory

| Use Case ID | Use Case Name | Primary Controller File | Core Method / Action | Primary Actor | Formal Verification Status |
| :--- | :--- | :--- | :--- | :--- | :---: |
| **UC-AUTH-001** | Sign In to System | `public/login.php` | `POST login` / `password_verify` | All Users | **VERIFIED IMPLEMENTED** |
| **UC-AUTH-002** | Sign Out of System | `public/logout.php` | `session_destroy()` | All Users | **VERIFIED IMPLEMENTED** |
| **UC-AUTH-003** | Update Profile Photo | `public/settings.php` | `upload_profile_photo` | All Users | **VERIFIED IMPLEMENTED** |
| **UC-AUTH-004** | Verify Admin Security PIN | `public/settings.php` | `$verifyPin()` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-DASH-001** | View Role-Tailored Dashboard | `public/index.php` | `auth_require_permission('Dashboard', 'view')` | All Users | **VERIFIED IMPLEMENTED** |
| **UC-COL-001** | Open Business Shift (DSR) | `public/collections.php` | `action === 'create_report'` | Staff, Admin | **VERIFIED IMPLEMENTED** |
| **UC-COL-002** | Record Category Collections | `public/collections.php` | `action === 'save_report'` | Staff, Admin | **VERIFIED IMPLEMENTED** |
| **UC-COL-003** | Submit Shift for Review | `public/collections.php` | `action === 'submit_report'` | Staff | **VERIFIED IMPLEMENTED** |
| **UC-COL-004** | Check & Approve Shift Report | `public/collections.php` | `action === 'check_report'` | Manager, Admin | **VERIFIED IMPLEMENTED** |
| **UC-COL-005** | Return Shift for Correction | `public/collections.php` | `action === 'return_report'` | Manager, Admin | **VERIFIED IMPLEMENTED** |
| **UC-COL-006** | Confirm Shift Cash Handover | `public/collections.php` | `action === 'receive_cash'` | Admin / Owner | **VERIFIED IMPLEMENTED** |
| **UC-COL-007** | Export / Print Collections Report | `public/collections.php` | `js/plain_report_print.js` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-DEP-001** | Record Guest Downpayment | `public/guest_deposits.php`| `action === 'create_deposit'` | Staff, Mgr, Admin | **VERIFIED IMPLEMENTED** |
| **UC-DEP-002** | Request Deposit Refund | `public/guest_deposits.php`| `action === 'request_refund'` | Staff, Mgr, Admin | **VERIFIED IMPLEMENTED** |
| **UC-DEP-003** | Authorize Refund Exception | `public/guest_deposits.php`| `action === 'review_refund'` | Manager, Admin | **VERIFIED IMPLEMENTED** |
| **UC-DEP-004** | Disburse Approved Refund | `public/guest_deposits.php`| `action === 'pay_refund'` | Manager, Admin | **VERIFIED IMPLEMENTED** |
| **UC-DEP-005** | Confirm Service Earned | `public/guest_deposits.php`| `action === 'mark_service_earned'`| Staff, Mgr, Admin | **VERIFIED IMPLEMENTED** |
| **UC-DEP-006** | Export / Print Deposits Report | `public/guest_deposits.php`| `export_csv` / `print` | Admin, Acct | **VERIFIED IMPLEMENTED** |
| **UC-EXP-001** | Record Disbursement (OPEX/COS)| `public/expenses.php` | `action === 'create'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-EXP-002** | Void Disbursement with PIN | `public/expenses.php` | `action === 'void'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-EXP-003** | Export / Print Expenses Report | `public/expenses.php` | `id="expenseExport"` / `Print` | Admin, Mgr, Acct | **VERIFIED IMPLEMENTED** |
| **UC-PUR-001** | Issue Purchase Order | `public/purchases.php` | `action === 'create_order'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-PUR-002** | Receive Ordered PO Delivery | `public/purchases.php` | `action === 'receive_items'` | Staff, Mgr, Admin | **VERIFIED IMPLEMENTED** |
| **UC-PUR-003** | Authorize Excess Delivery | `public/purchases.php` | `approve_excess_delivery` check | Manager, Admin | **VERIFIED IMPLEMENTED** |
| **UC-PUR-004** | Record Supplier Invoice (AP) | `public/purchases.php` | `action === 'record_invoice'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-PUR-005** | Settle Supplier Payment | `public/purchases.php` | `action === 'record_payment'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-PUR-006** | Export / Print Purchases Report | `public/purchases.php` | `id="exportPurchasesCsv"` | Admin, Mgr, Staff | **VERIFIED IMPLEMENTED** |
| **UC-INV-001** | Maintain Catalog Master Data | `public/inventory.php` | `add_item`, `edit_item`, `delete_item`| Admin | **VERIFIED IMPLEMENTED** |
| **UC-INV-002** | Record Manual Stock-In | `public/inventory.php` | `action === 'stock_in'` | Staff, Mgr, Admin | **VERIFIED IMPLEMENTED** |
| **UC-INV-003** | Record Manual Stock-Out | `public/inventory.php` | `action === 'stock_out'` | Staff, Mgr, Admin | **VERIFIED IMPLEMENTED** |
| **UC-INV-004** | Perform Physical Stock Adjustment| `public/inventory.php` | `action === 'adjust_stock'` | Manager, Admin | **VERIFIED IMPLEMENTED** |
| **UC-INV-005** | Filter & Sort Product Catalog | `public/inventory.php` | `GET sort`, `category`, `stock_level`| Staff, Mgr, Admin | **VERIFIED IMPLEMENTED** |
| **UC-INV-006** | Export / Print Inventory Report | `public/inventory.php` | `id="exportInventoryReport"` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-GL-001** | Inspect General Ledger | `public/general_ledger.php`| Tab `general-ledger` | Admin, Acct | **VERIFIED IMPLEMENTED** |
| **UC-GL-002** | Post Source Journal Draft to GL | `public/general_ledger.php`| `action === 'post_source'` | Admin, Acct | **VERIFIED IMPLEMENTED** |
| **UC-GL-003** | Execute Journal Reversal | `public/general_ledger.php`| `action === 'reverse'` | Admin, Acct | **VERIFIED IMPLEMENTED** |
| **UC-GL-004** | Map Categories to Chart Accounts| `public/general_ledger.php`| `action === 'save_mapping'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-GL-005** | Maintain Chart of Accounts | `public/general_ledger.php`| `add_account` / `edit_account` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-GL-006** | Generate Statement of P&L | `public/general_ledger.php`| Tab `profit-loss` | Admin, Acct | **VERIFIED IMPLEMENTED** |
| **UC-GL-007** | Export Statement of P&L | `public/general_ledger.php`| `export=fr_csv` / `print` | Admin, Acct | **VERIFIED IMPLEMENTED** |
| **UC-GL-008** | Record Manual Adjusting Voucher | `public/general_ledger.php`| **No handler / modal exists** | Admin, Acct | **NOT IMPLEMENTED** |
| **UC-ADM-001** | Manage User Accounts | `public/settings.php` | `action === 'save_user'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-ADM-002** | Toggle User Active Status | `public/settings.php` | `action === 'toggle_status'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-ADM-003** | Reset User Password | `public/settings.php` | `action === 'reset_password'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-ADM-004** | Configure Permissions Matrix | `public/settings.php` | `action === 'save_permissions'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-ADM-005** | Set / Update Admin Security PIN | `public/settings.php` | `action === 'set_pin'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-ADM-006** | Execute On-Demand SQL Backup | `public/settings.php` | `action === 'create_backup'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-ADM-007** | Restore Database Snapshot | `public/settings.php` | `action === 'restore_backup'` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-ADM-008** | Download Backup SQL Archive | `public/settings.php` | `GET download_backup_id` | Admin | **VERIFIED IMPLEMENTED** |
| **UC-ADM-009** | Configure Backup Schedule | `public/settings.php` | `action === 'update_backup_settings'`| Admin | **VERIFIED IMPLEMENTED** |
| **UC-ADM-010** | Execute Automated CRON Backup | `public/cron_backup.php` | `backup_create_sql_dump('Automatic')`| System / Cron | **VERIFIED IMPLEMENTED** |
| **UC-ADM-011** | Review System Audit Log | `public/settings.php` | Audit Log Tab | Admin | **VERIFIED IMPLEMENTED** |
| **UC-PAY-001** | Standalone Automated Payroll | None | **No controller exists** | Admin | **NOT IMPLEMENTED** |
| **UC-REP-001** | Centralized Reports Hub | None | **No controller exists** | Admin | **NOT IMPLEMENTED** |

---

## 7. Detailed Use Case Specifications

### Subsystem 1: Authentication, Security & Profile Management

#### UC-AUTH-001: Sign In to System
* **Use Case ID:** `UC-AUTH-001`
* **Use Case Name:** Sign In to System
* **Module:** Authentication (`public/login.php`)
* **Primary Actor:** All Users (`Admin`, `Manager`, `Staff`, `Accounting Profile`)
* **Purpose:** Verify user credentials against table `app_users` and initialize a protected user session.
* **Preconditions:** User account exists in database and has `status = 'Active'`.
* **Required Permissions:** Unauthenticated public access to `login.php`.
* **Starting Action:** User enters username and password on the login form and clicks "Sign In".
* **Main Success Scenario:**
  1. System sanitizes input username and password.
  2. System prepares query: `SELECT u.*, r.name AS role FROM app_users u JOIN app_roles r ON r.id = u.role_id WHERE u.username = :user LIMIT 1`.
  3. System verifies password using PHP `password_verify($password, $user['password_hash'])`.
  4. System confirms `u.status === 'Active'`.
  5. System executes `session_regenerate_id(true)` to mitigate session fixation attacks.
  6. System loads identity into `$_SESSION['user_id']`, `$_SESSION['user_role']`, and `$_SESSION['user_name']`.
  7. System redirects user to `index.php`.
* **Alternative Scenarios:**
  * *Invalid Password or Username:* Displays generic alert: *"Invalid username or password."*
  * *Inactive Account:* Rejects login with alert: *"Your account has been deactivated. Please contact an administrator."*
* **Validation & Errors:** Username and password cannot be empty strings. Max string lengths enforced.
* **Expected Result:** Authenticated session established; user redirected to role-tailored dashboard.
* **Related Modules:** Dashboard (`index.php`), Audit Log.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

#### UC-AUTH-004: Verify Admin Security PIN
* **Use Case ID:** `UC-AUTH-004`
* **Use Case Name:** Verify Admin Security PIN
* **Module:** Security & Access Control (`app_security_settings`, `public/expenses.php`, `public/settings.php`)
* **Primary Actor:** Admin / Resort Owner
* **Purpose:** Enforce two-tier challenge verification prior to executing irreversible, destructive, or privileged administrative transactions.
* **Preconditions:** Admin PIN has been initialized (`admin_pin_hash` exists in `app_security_settings`). Logged-in user is `Admin`.
* **Required Permissions:** Role `Admin`.
* **Starting Action:** Triggered via modal invocation during user creation, user deactivation, password reset, permission saving, expense voiding, or database restoration.
* **Main Success Scenario:**
  1. System presents password-masked Admin PIN input.
  2. Admin enters 6-to-12 digit numerical PIN.
  3. Controller queries `admin_pin_hash` from `app_security_settings`.
  4. Controller executes `password_verify($enteredPin, $hash)`.
  5. Verification passes; controller allows privileged transaction to proceed.
* **Alternative Scenarios:**
  * *PIN Mismatch:* Transaction halts immediately; database changes rolled back with exception: *"Admin PIN verification failed. Incorrect PIN entered."*
  * *PIN Uninitialized:* Throws exception prompting Admin to configure security PIN in Settings first.
* **Validation & Errors:** PIN format strictly requires 6 to 12 digits (`/^[0-9]{6,12}$/`).
* **Expected Result:** High-consequence database operation authenticated and logged to `audit_log`.
* **Related Modules:** Expenses (`expenses.php`), Settings (`settings.php`), Backup & Restore.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

### Subsystem 3: Collections & Daily Sales Reports (DSR)

#### UC-COL-002: Record Category Collections
* **Use Case ID:** `UC-COL-002`
* **Use Case Name:** Record Category Collections
* **Module:** Collections & Revenue (`public/collections.php`)
* **Primary Actor:** Front-Desk Staff, Admin
* **Purpose:** Record daily sales receipts under approved client revenue classifications with multi-tender payment breakdown.
* **Preconditions:** A Daily Sales Report exists in `Open` or `Returned` status. For staff, the report's `prepared_by` must match active username.
* **Required Permissions:** `Collections & Revenue:add` or `Collections & Revenue:edit`.
* **Starting Action:** User populates revenue rows in the shift editor table and clicks "Save Collections".
* **Main Success Scenario:**
  1. User selects category from approved client list: `Food`, `Beverage`, `Pool F&B`, `Souvenir`, `Room`, `Café`, `Entrance`, `Transpo`, `Tour`, `Event`, `Others`.
  2. User inputs Control / Receipt Number.
  3. User distributes amounts across payment tender columns: `cash_amount`, `card_amount`, `online_amount`, `bank_transfer_amount`.
  4. System verifies row total matches sum of tenders: $\text{amount} = \text{cash} + \text{card} + \text{online} + \text{bank\_transfer}$.
  5. System executes SQL upsert into table `collections` with `status = 'Posted'`.
  6. System creates linked General Ledger draft entry in `journal_entries` via `gl_create_source_draft()`.
  7. If acting user possesses `General Ledger:post` authorization, system immediately posts the entry via `gl_try_auto_post_source()`.
* **Special Mappings Enforced:**
  * `Corkage` $\rightarrow$ Mapped to `Beverage Revenue` (`4010`) with remark: *"Corkage recorded under Beverage."*
  * `Pool Towel` $\rightarrow$ Mapped to `Pool F&B Revenue` (`4040`) with remark: *"Pool Towel recorded under Pool F&B."*
  * `Rental Pool Bar` $\rightarrow$ Mapped to `Room Service Revenue` (`4030`) with remark: *"Rental Pool Bar recorded under Room Service."*
  * `Pool + Lunch Package` $\rightarrow$ Mapped to `Entrance Revenue` (`4070`) with remark: *"Pool + Lunch Package recorded under Entrance."*
  * `Guest Deposit` $\rightarrow$ Mapped to **Liability Account `2020`**, strictly excluded from revenue.
* **Alternative Scenarios:**
  * *Other Category Missing Description:* If category is `'Others'`, user must provide `other_revenue_description`.
  * *Shift Status Closed:* If shift is `Submitted`, `Checked`, or `Cash Received`, edits are blocked with HTTP 403.
* **Expected Result:** Collection recorded; balanced journal entry lines generated in General Ledger (`Dr: Asset Accounts / Cr: Revenue Accounts`).
* **Related Modules:** General Ledger, Chart of Accounts, Statement of Profit & Loss.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

### Subsystem 4: Guest Deposits & Reservation Downpayments

#### UC-DEP-001: Record Guest Downpayment
* **Use Case ID:** `UC-DEP-001`
* **Use Case Name:** Record Guest Downpayment
* **Module:** Guest Deposits (`public/guest_deposits.php`)
* **Primary Actor:** Front-Desk Staff, Operations Manager, Admin
* **Purpose:** Record advance reservation deposit received prior to guest arrival and establish a balance sheet liability.
* **Preconditions:** User is authenticated.
* **Required Permissions:** `Guest Deposits:add`.
* **Starting Action:** User clicks "Record Downpayment" and submits the modal form.
* **Main Success Scenario:**
  1. User inputs guest full name, contact, booking reference, check-in date, check-out date, and amount received.
  2. User selects payment method (`Cash`, `Card`, `Bank Transfer`, `GCash`, `Online`).
  3. System validates date logic: $\text{check\_out} \ge \text{check\_in}$ and $\text{amount} > 0.00$.
  4. System generates structured deposit identifier: `DEP-YYYYMM-XXXX`.
  5. System inserts record into `guest_deposits` with `status = 'Active Deposit'`.
  6. System creates General Ledger draft:
     $$\text{Debit: Asset [1000/1010/1020/1030]} \quad / \quad \text{Credit: Liability [2020] Guest Deposits}$$
  7. Audit log entry recorded.
* **Alternative Scenarios:**
  * *Negative or Zero Amount:* Form rejects with: *"Deposit amount must be greater than zero."*
* **Expected Result:** Balance sheet liability established under Account `2020`. No revenue recognized in P&L.
* **Related Modules:** General Ledger (Liability `2020`), Collections.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

#### UC-DEP-005: Confirm Accommodation Service Earned
* **Use Case ID:** `UC-DEP-005`
* **Use Case Name:** Confirm Accommodation Service Earned
* **Module:** Guest Deposits (`public/guest_deposits.php`)
* **Primary Actor:** Front-Desk Staff, Operations Manager, Admin
* **Purpose:** Recognize earned revenue upon completion of guest stay, reclassifying deposit balance from liability to revenue.
* **Preconditions:** Deposit status is `'Active Deposit'`.
* **Required Permissions:** `Guest Deposits:edit`.
* **Starting Action:** User clicks "Mark Service Earned" on an active deposit record.
* **Main Success Scenario:**
  1. System prompts confirmation modal displaying guest stay details.
  2. User confirms guest stay has been completed.
  3. Controller updates `guest_deposits`: `status = 'Earned'`, `service_earned_date = CURRENT_DATE`.
  4. System generates and posts double-entry revenue reclassification:
     $$\text{Debit: Liability [2020] Guest Deposits} \quad / \quad \text{Credit: Revenue [4020] Room Revenue}$$
  5. General Ledger updates; Room Revenue recognized on P&L statement.
* **Alternative Scenarios:**
  * Attempting to earn an already refunded or cancelled deposit: Action blocked with error.
* **Expected Result:** Liability cleared; Room Revenue (`4020`) recognized in financial statements.
* **Related Modules:** General Ledger, Statement of Profit & Loss.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

### Subsystem 5: Expenses, Disbursements & Cost of Services (COS)

#### UC-EXP-001: Record Disbursement (OPEX / COS)
* **Use Case ID:** `UC-EXP-001`
* **Use Case Name:** Record Disbursement (OPEX / COS)
* **Module:** Expenses (`public/expenses.php`)
* **Primary Actor:** Admin / Resort Owner
* **Purpose:** Record operational disbursements or direct costs of service under strict dual classification and Chart of Accounts matching.
* **Preconditions:** Acting user has role `Admin`.
* **Required Permissions:** `Expenses:add`.
* **Starting Action:** Admin clicks "+ Record Expense" and submits modal form.
* **Main Success Scenario:**
  1. User selects classification: `OPEX` (Operating Expense) or `COS` (Cost of Services).
  2. System enforces category options based on classification:
     * *OPEX Categories:* `Payroll`, `Electricity`, `Water`, `Internet and Communications`, `Fuel and Transportation`, `Repairs and Maintenance`, `Marketing and Advertising`, `Licenses and Taxes`, `Office and Administrative Supplies`, `Miscellaneous Operating Expense`, `Others`.
     * *COS Categories:* `Food Supplies and Ingredients`, `Beverage Supplies`, `Room Supplies and Guest Amenities`, `Café Supplies`, `Souvenir Costs`, `Transportation and Tour Costs`, `Pool and Recreation Supplies`, `Event Supplies`, `Miscellaneous Direct Service Cost`, `Others`.
  3. User enters date, amount, payee, payment method, reference number, and description.
  4. System validates category matches mapped account's `report_group` (`gl_active_mapping()` verification).
  5. System inserts row into table `expenses` with `status = 'Recorded'`.
  6. System creates linked General Ledger draft via `gl_create_source_draft()`:
     $$\text{Debit: [Mapped Expense/COS Account]} \quad / \quad \text{Credit: [Asset or Credit Card Payable]}$$
  7. System automatically posts entry to General Ledger via `gl_try_auto_post_source()`.
* **Prohibited Expense Classifications:** `Entrance`, `Corkage`, and `Pool Bar` are strictly prohibited as expense categories.
* **Expected Result:** Expense recorded; General Ledger debited; P&L itemized report updated.
* **Related Modules:** General Ledger, Chart of Accounts, Statement of Profit & Loss.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

#### UC-EXP-002: Void Disbursement Record with Admin PIN
* **Use Case ID:** `UC-EXP-002`
* **Use Case Name:** Void Disbursement Record with Admin PIN
* **Module:** Expenses (`public/expenses.php`)
* **Primary Actor:** Admin / Resort Owner
* **Purpose:** Invalidate an erroneous expense disbursement without deleting historical records, creating an automatic General Ledger reversal.
* **Preconditions:** Target expense record status is `'Recorded'`. Acting user is `Admin`.
* **Required Permissions:** `Expenses:void` AND valid Admin Security PIN.
* **Starting Action:** Admin clicks "Void" on an expense record row.
* **Main Success Scenario:**
  1. System presents Void Expense modal requesting mandatory cancellation reason and Admin Security PIN.
  2. Admin inputs void reason and PIN.
  3. Controller executes `$verifyPin()` against `app_security_settings`.
  4. Controller updates `expenses`: `status = 'Voided'`, `void_reason = :reason`, `voided_by = :user`, `voided_at = NOW()`.
  5. If linked General Ledger entry was posted, controller calls `gl_reverse_entry()` creating reversal `JE-R-XXXXXX`.
  6. Audit log entry recorded (`Void Expense`).
* **Alternative Scenarios:**
  * *Incorrect PIN:* Action halted immediately; expense remains `'Recorded'`.
* **Expected Result:** Expense invalidated and excluded from P&L; non-destructive reversal posted in ledger.
* **Related Modules:** General Ledger, Audit Log.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

### Subsystem 6: Purchases & Accounts Payable

#### UC-PUR-001: Issue Purchase Order
* **Use Case ID:** `UC-PUR-001`
* **Use Case Name:** Issue Purchase Order
* **Module:** Purchases & Payables (`public/purchases.php`)
* **Primary Actor:** Admin / Resort Owner
* **Purpose:** Create a formal purchase order referencing supplier items and quantities to be procured.
* **Preconditions:** Supplier and inventory catalog items exist.
* **Required Permissions:** `Purchase & Payables:add` (Admin).
* **Starting Action:** Admin clicks "New Purchase Order" and inputs line items.
* **Main Success Scenario:**
  1. Admin selects supplier, order date, expected delivery date, and adds catalog items with ordered quantities and estimated unit costs.
  2. System calculates order total.
  3. System inserts header into `purchase_orders` (`status = 'Ordered'`) and item lines into `purchase_order_items`.
  4. **Stock levels in `inventory_items` are NOT changed.**
  5. PO is registered as an open procurement reference.
* **Alternative Scenarios:**
  * Missing items or zero quantity: Form validation halts submission.
* **Expected Result:** PO issued with status `'Ordered'`. Inventory current stock remains unchanged until delivery.
* **Related Modules:** Inventory (`inventory.php`), Suppliers.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

#### UC-PUR-002: Receive Ordered PO Delivery
* **Use Case ID:** `UC-PUR-002`
* **Use Case Name:** Receive Ordered PO Delivery
* **Module:** Purchases & Payables (`public/purchases.php`)
* **Primary Actor:** Front-Desk Staff, Operations Manager, Admin
* **Purpose:** Record actual physical delivery of goods against an open Purchase Order, incrementing physical inventory on-hand stock.
* **Preconditions:** Purchase Order exists in `'Ordered'` or `'Partially Received'` status.
* **Required Permissions:** `Purchase & Payables:receive_delivery`.
* **Starting Action:** User clicks "Receive Items" on a Purchase Order.
* **Main Success Scenario:**
  1. System displays modal with PO line items, ordered quantities, and previously received units.
  2. User inputs quantities received in current physical delivery batch.
  3. Controller calls `pi_receive_po_item()` inside database transaction:
     * Inserts receiving batch into `stock_receipts` and `stock_receipt_items`.
     * Increments `inventory_items.current_stock` by received units.
     * Inserts audit movement into `stock_movements` (`movement_type = 'PO Receipt'`).
  4. If all item lines are fully received, PO status updates to `'Received'`; otherwise updates to `'Partially Received'`.
* **Alternative Scenarios (Extension):**
  * *Excess Delivery Exception (`UC-PUR-003`):* If received quantity exceeds ordered quantity, system halts unless user possesses `approve_excess_delivery` permission (Manager or Admin).
* **Expected Result:** Inventory on-hand stock incremented; PO receiving log recorded.
* **Related Modules:** Inventory (`inventory.php`), Stock Movements.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

#### UC-PUR-004: Record Supplier Invoice (Capitalization)
* **Use Case ID:** `UC-PUR-004`
* **Use Case Name:** Record Supplier Invoice (Capitalization)
* **Module:** Purchases & Payables (`public/purchases.php`)
* **Primary Actor:** Admin / Resort Owner
* **Purpose:** Capitalize received inventory goods onto the Balance Sheet and recognize Accounts Payable liability.
* **Preconditions:** Purchase Order items received.
* **Required Permissions:** `Purchase & Payables:add` (Admin).
* **Starting Action:** Admin records supplier invoice number, date, and invoice total.
* **Main Success Scenario:**
  1. Admin submits invoice data.
  2. System inserts row into `supplier_invoices`.
  3. System creates and posts General Ledger entry:
     $$\text{Debit: Asset [1200] Inventory} \quad / \quad \text{Credit: Liability [2000] Accounts Payable}$$
  4. Accounts Payable ledger reflects outstanding supplier balance.
  5. **No expense is recognized on the Statement of Profit & Loss.**
* **Expected Result:** Balance Sheet reflects inventory asset and AP liability; operational P&L untouched.
* **Related Modules:** General Ledger, Chart of Accounts.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

### Subsystem 7: Physical Inventory Control

#### UC-INV-001: Maintain Catalog Master Data
* **Use Case ID:** `UC-INV-001`
* **Use Case Name:** Maintain Catalog Master Data
* **Module:** Inventory (`public/inventory.php`)
* **Primary Actor:** Admin / Resort Owner
* **Purpose:** Create, modify, or retire product catalog items, categories, units of measure, and minimum reorder thresholds.
* **Preconditions:** User is authenticated as `Admin`.
* **Required Permissions:** Admin role (`$isAdmin`) enforced on `edit_item` (line 264) and `delete_item` (line 18).
* **Starting Action:** Admin clicks "+ Add Item", "Edit Item", or "Delete Item" from the catalog toolbar.
* **Main Success Scenario (Add Item):**
  1. Admin enters item name, category, unit of measure, initial stock quantity, and minimum reorder level.
  2. System auto-generates or verifies SKU/item code.
  3. System inserts item into `inventory_items`.
  4. If initial quantity $> 0$, system inserts initial `stock_movements` record.
* **Main Success Scenario (Edit Item):**
  1. Admin modifies name, category, unit, or reorder level.
  2. Controller executes update query; writes event to `audit_log`.
* **Main Success Scenario (Delete Item):**
  1. Admin clicks "Delete Item".
  2. System verifies item has **zero historical dependencies** in `stock_movements`, `purchase_order_items`, and `stock_receipt_items`.
  3. If dependencies exist, deletion is blocked with instruction to mark inactive instead. If zero dependencies, record is safely deleted.
* **Expected Result:** Catalog master data maintained; referential integrity protected.
* **Related Modules:** Purchases & Payables, Stock Movements.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

#### UC-INV-004: Perform Physical Stock Adjustment
* **Use Case ID:** `UC-INV-004`
* **Use Case Name:** Perform Physical Stock Adjustment
* **Module:** Inventory (`public/inventory.php`)
* **Primary Actor:** Operations Manager, Admin
* **Purpose:** Reconcile physical inventory counts against system records to record variances from spoilage, damage, or periodic audit counts.
* **Preconditions:** Product exists in catalog.
* **Required Permissions:** `Inventory:adjust_stock` (Manager, Admin).
* **Starting Action:** Manager opens stock adjustment modal on product row.
* **Main Success Scenario:**
  1. System displays current system on-hand quantity.
  2. User inputs physical counted count and mandatory adjustment justification reason (e.g., "Spoilage", "Breakage", "Quarterly Audit Variance").
  3. System calculates variance: $\Delta = \text{new\_count} - \text{current\_stock}$.
  4. System updates `inventory_items.current_stock = new_count`.
  5. System records `stock_movements` with `movement_type = 'Adjustment'`.
  6. Audit log entry recorded with user, previous stock, new stock, and reason.
* **Alternative Scenarios:**
  * Staff attempt: HTTP 403 Access Denied.
* **Expected Result:** System stock aligned with physical reality; variance audit trail preserved.
* **Related Modules:** Audit Log.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

### Subsystem 8: General Ledger, Chart of Accounts & P&L Statement

#### UC-GL-002: Post Source Journal Draft to GL
* **Use Case ID:** `UC-GL-002`
* **Use Case Name:** Post Source Journal Draft to GL
* **Module:** General Ledger (`public/general_ledger.php`, `app/general_ledger.php`)
* **Primary Actor:** Admin, Accounting Profile
* **Purpose:** Commit an unposted source draft journal entry into the permanent General Ledger.
* **Preconditions:** Target entry exists in `journal_entries` with `status = 'Draft'`.
* **Required Permissions:** `General Ledger:post`.
* **Starting Action:** User clicks "Post" on a draft journal row in the General Ledger tab.
* **Main Success Scenario:**
  1. Controller invokes `gl_post_source_entry($pdo, $entryId, $user)`.
  2. System re-evaluates source lines via `gl_source_lines()`.
  3. System verifies strict double-entry balance:
     $$\sum \text{Debit Amounts} = \sum \text{Credit Amounts}$$
  4. System verifies all mapped accounts in lines are active in `chart_of_accounts`.
  5. System deletes preliminary lines and inserts permanent lines into `journal_entry_lines`.
  6. System updates `journal_entries`: `status = 'Posted'`, `entry_number = JE-XXXXXX`, `posted_by = :actor`, `posted_at = NOW()`.
  7. Entry is permanently posted and flows into Statement of Profit & Loss.
* **Alternative Scenarios:**
  * *Unbalanced Lines:* System throws `RuntimeException('The journal entry is not balanced; no entry was posted.')`.
* **Expected Result:** Journal entry permanently posted; P&L unposted count decremented.
* **Related Modules:** Statement of Profit & Loss.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

#### UC-GL-006: Generate Statement of Profit & Loss (P&L)
* **Use Case ID:** `UC-GL-006`
* **Use Case Name:** Generate Statement of Profit & Loss (P&L)
* **Module:** Financial Reports (`public/general_ledger.php`)
* **Primary Actor:** Admin, Accounting Profile
* **Purpose:** Compile and present the client-approved managerial Statement of Profit & Loss based on posted General Ledger activity.
* **Preconditions:** User is authenticated with financial viewing permissions.
* **Required Permissions:** `Financial Reports:view` or `General Ledger:view`.
* **Starting Action:** User opens "Profit & Loss Statement" tab and selects reporting period (Daily, Monthly, or Custom Date Range).
* **Main Success Scenario:**
  1. System queries posted journal entry lines between selected start and end dates.
  2. System compiles **Revenue** (12 lines in exact client order: Food `4000`, Beverage `4010`, Room Service `4030`, Pool F&B `4040`, Souvenir `4050`, Room `4020`, Café `4060`, Entrance `4070`, Transpo `4080`, Tour `4090`, Event `4100`, Others `4190` $\rightarrow$ **TOTAL REVENUE**).
  3. System compiles **Cost of Services** (7 approved lines: Food Cost `5000`, Beverage Cost `5010`, Room Cost `5020`, Café Cost `5030`, Souvenir Cost `5040`, Transpo Cost `5050`, Tour Cost $\rightarrow$ **TOTAL COST OF SERVICES**).
  4. System compiles **Operating Expenses**:
     * **PAYROLL**: Payroll `6000` $\rightarrow$ **TOTAL PAYROLL**
     * **UTILITIES**: Electricity `6010`, Water `6020`, Fuel `6040` $\rightarrow$ **TOTAL UTILITIES**
     * **OTHER OPERATING EXPENSES**: Departmental operational lines + Overhead (`6030`, `6050`, `6060`, `6070`, `6080`, `6090`) $\rightarrow$ **TOTAL OTHER OPERATING EXPENSES**
     * **TOTAL OPERATING EXPENSES**
  5. System calculates Summary Margins:
     $$\text{Total Cost \& Operating Expenses} = \text{Total COS} + \text{Total OPEX}$$
     $$\text{Gross Operating Profit (GOP)} = \text{Total Revenue} - \text{Total Cost \& Operating Expenses}$$
     $$\text{GOP \%} = \frac{\text{GOP}}{\text{Total Revenue}} \times 100$$
  6. System checks for unposted collections or expenses in the period.
     * *If unposted == 0:* Displays full aggregate metrics and cost percentages.
     * *If unposted > 0:* Displays the **Incomplete Accounting Activity Warning banner** and withholds aggregate profit figures (`—` / `WITHHELD`) as required by completeness rules.
* **Zero Division Protection:** If Total Revenue is `₱0.00`, percentages display `N/A`.
* **Expected Result:** Managerial P&L report generated with full traceability to General Ledger lines.
* **Related Modules:** General Ledger, Chart of Accounts.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

### Subsystem 9: Settings, Administration & Disaster Recovery

#### UC-ADM-007: Restore Database Snapshot with Safety Fallback
* **Use Case ID:** `UC-ADM-007`
* **Use Case Name:** Restore Database Snapshot with Safety Fallback
* **Module:** Backup & Restore (`public/settings.php`, `app/backup.php`)
* **Primary Actor:** Admin / Resort Owner
* **Purpose:** Restore system database from a verified SQL backup file, creating an automatic pre-restore safety dump before execution.
* **Preconditions:** Backup SQL file exists in `storage/backups/`. User is logged in as `Admin`.
* **Required Permissions:** `Settings:edit` AND Admin Security PIN.
* **Starting Action:** Admin selects backup file and clicks "Restore", entering Admin PIN.
* **Main Success Scenario:**
  1. System verifies Admin Security PIN.
  2. System executes `backup_create_sql_dump($pdo, 'Pre-Restore', $actor)` generating immediate fallback copy (`katunggan_accounting_pre_restore_...sql`).
  3. System disables foreign key checks (`SET FOREIGN_KEY_CHECKS = 0`).
  4. System executes SQL statements from target backup file.
  5. System reenables foreign key checks and verifies core tables.
  6. Audit log entry recorded (`Database Restored`).
  7. Success confirmation displayed.
* **Expected Result:** Database safely restored with immediate pre-restore fallback preservation.
* **Related Modules:** Settings, Audit Log.
* **Verification Status:** **VERIFIED IMPLEMENTED**.

---

## 8. Gap Analysis: Missing, Incomplete, and Orphaned Modules

| Module / Function ID | Identified Feature / Permission | Implementation Reality in Codebase | Recommended Architectural Action |
| :--- | :--- | :--- | :--- |
| **UC-GL-008** | **Record Manual Adjusting Journal Voucher** | Table `journal_entries` supports double-entry rows, but `public/general_ledger.php` has no UI form or controller action to input non-source manual adjusting vouchers. | Implement an "Add Journal Voucher" modal allowing selection of active COA accounts, balanced debit/credit rows, and posting with `source_table = 'manual'`. |
| **UC-PAY-001** | **Standalone Automated Payroll Module** | `app_role_permissions` registers a `"Payroll"` module, but no `public/payroll.php` exists. Payroll is processed purely as an expense disbursement under `OPEX: Payroll` (Account `6000`). | Maintain current disbursement voucher workflow; retire the orphan `"Payroll"` permission entry to avoid confusing administrators. |
| **UC-REP-001** | **Centralized Reports Hub** | `app_role_permissions` registers a `"Reports"` module, but no `public/reports.php` exists. Reports are cleanly distributed inside Collections, Expenses, Purchases, Inventory, and P&L. | Maintain decentralized report modals with CSV export and browser printing; remove the redundant `"Reports"` permission entry from `app_role_permissions`. |
| **COS-SPLIT** | **Transportation vs. Tour Cost Account Separation** | Both categories map to shared Account `5050` (*Transportation and Tour Costs*). To prevent double-counting, P&L maps `5050` to Transpo Cost and shows `₱0.00` for Tour Cost. | Add Account `5055 - Tour Costs` (COS) to `chart_of_accounts` and update mappings so both lines report independent totals. |

---

## 9. Permission Enforcement Analysis & Architectural Inconsistencies

1. **Hardcoded Admin Overrides:**
   Several controller actions check `$isAdmin = strcasecmp($role, 'Admin') === 0` in addition to or instead of checking `userCan($pdo, $roleId, $module, $perm)`. Consequently, the `Admin` role effectively bypasses individual permission toggles in `app_role_permissions`.
2. **Dual-Layer Admin Security PIN:**
   High-risk actions (voiding expenses, user management, and database restoration) require entering the **Admin Security PIN** in addition to holding the `Admin` role. This is enforced via `app_security_settings` rather than the RBAC permission matrix.
3. **Staff Scope Isolation in Collections:**
   While Staff have permissions to add and edit collections, backend logic strictly enforces `WHERE prepared_by = :username` and requires the shift to be in `Open` or `Returned` status. Staff cannot view or modify shifts belonging to other staff members.
4. **General Ledger Auto-Posting Workflow:**
   When staff record collections or admin records expenses, the system invokes `gl_try_auto_post_source()`. If the user has `General Ledger:post` permissions (e.g., Admin), the journal entry is posted immediately. If the user lacks this permission (e.g., Staff), the transaction remains as a `Draft` journal entry, requiring subsequent posting by Admin or Accounting in the General Ledger tab.

---

*End of Document — Katunggan Accounting Management System Validated Stage 1 Documentation.*
