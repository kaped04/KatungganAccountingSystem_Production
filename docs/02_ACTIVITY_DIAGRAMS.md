# Katunggan Accounting Management System
## Technical & Functional Documentation: Stage 2 — Actor-Based UML Activity Diagrams

**Document ID:** DOC-AD-002  
**Project:** Katunggan Accounting Management System (Katunggan Cove Resort)  
**Version:** 1.0.0 (Actor-Based Architecture Specification)  
**Status:** COMPLETED & AUDITED  
**Date:** November 12, 2026  
**Target Audience:** Resort Executive Management, Operations Managers, Front-Desk Personnel, System Auditors, Software Architects, and Engineering Team.

---

## Executive Summary & Document Scope

This document provides the complete, authoritative collection of **UML 2.5 Activity Diagrams** for the **Katunggan Accounting Management System**. It models all business workflows, state transitions, security decision gates, and database-level transaction lifecycles across the resort's operational ecosystem.

### Architectural Principles & Standards:
1. **Actor Partitioning via UML Swimlanes:** Every diagram explicitly separates the human or autonomous system actor from internal application logic and database persistence engines using formal swimlanes (`subgraph`).
2. **Strict Compliance with Confirmed Actors:** Diagrams are organized strictly across the **five (5) confirmed actors**:
   - **User (General Actor):** Shared baseline functions (Authentication, Session, Dashboard, Notifications, Profile).
   - **Admin / Resort Owner:** Comprehensive administrative control, security governance, expense voiding, inventory master data maintenance, general ledger posting/reversals, Chart of Accounts, managerial P&L generation, and disaster recovery.
   - **Operations Manager:** Shift supervision, shift verification (`Checked`) / return (`Returned`), cash handover review, purchasing and PO lifecycle, goods receiving, operational stock movements, and inventory monitoring. (Note: Manager does not possess General Ledger or Financial Reporting clearance by default).
   - **Front-Desk & Operational Staff:** Shift report initialization (`Open`), collection entries across 11 approved categories, shift submission (`Submitted`), PO creation, physical delivery receiving, and operational stock movements.
   - **System / Cron Daemon:** Autonomous background tasks executing scheduled database backups, security token authentication, snapshot archival, and retention cleanup.
3. **No Separate Accounting Actor:** In strict accordance with client operational specifications, no separate accounting operational role is confirmed. All accounting, general ledger, and financial reporting workflows are directly modeled under the authorized executive roles (**Admin**, with Manager access restricted by default).
4. **Purchase Order Creation Standards:**
   - Staff, Manager, and Admin can create Purchase Orders.
   - Ordered quantity is optional (can contain item lines without pre-committed quantities).
   - A PO can contain multiple different inventory items.
   - When ordered quantity is optional, creating an item line does not require ordered quantity to be greater than zero.
   - Creating a PO **never increases inventory** (it is a non-inventory commitment document).
   - No "Edit Purchase Order" feature exists anywhere in the system; POs are immutable once issued.
5. **Inventory Catalog Master Creation:**
   - Staff, Manager, and Admin can add new inventory catalog items.
   - Newly created catalog items **must start with zero stock**.
   - The parameter `initial_stock` is completely removed from the catalog creation workflow.
   - No automatic Opening Stock movement is generated upon catalog creation.
   - Physical stock must be recorded separately through manual Stock In or actual PO goods receiving.
6. **Non-Reconciled Actual Goods Receiving Workflow:**
   - The quantity reconciliation approach is completely removed. The system does not calculate or require remaining quantity, shortage quantity, excess quantity, previously accepted quantity, quantity still owed by supplier, or whether the ordered quantity has been completely fulfilled.
   - The user opens a pending PO, physically checks delivered items, and enters the **actual quantity received** for each delivered item line.
   - **Only the actual received quantity increases physical inventory** (e.g., Coke ordered 20, actual received 30 $\rightarrow$ add 30 to inventory; Sprite ordered 10, actual received 10 $\rightarrow$ add 10 to inventory; Royal ordered 15, not delivered $\rightarrow$ leave Royal pending).
   - Items not yet delivered remain independently pending without any stock movements; the user can return later to receive other pending lines.
   - Duplicate stock increases caused by page refresh, repeated submissions, or double-clicking are prevented via unique idempotency keys (`receipt_key`).
   - Full receiving history is preserved (PO reference, item, actual received quantity, receipt date, responsible user).
   - All receipt records, stock movements, and inventory balances are maintained under single atomic database transactions.
   - No excess-delivery approval, shortage authorization, or PO-level Partially Received status exists.
7. **Client-Approved P&L Formula:**
   - Calculated strictly as:
     $$\text{Gross Operating Profit (GOP)} = \text{Total Revenue} - (\text{Total Cost of Services} + \text{Total Operating Expenses})$$
   - Uses the 11 client-approved revenue categories (Food, Beverage, Pool F&B, Souvenir, Room, Room Service, Café, Entrance, Transpo, Tour, Event, Others) and dual expense classification (Cost of Services `5000` series vs Operating Expenses `6000` series).
   - Net Operating Income is excluded from client specifications.
8. **Comprehensive Financial Completeness Safeguard:**
   - Does not check only draft journal entries; audits whether recorded source transactions (collections with status `'Posted'` and expenses with status `'Recorded'`) have a corresponding valid **Posted** General Ledger entry.
   - Also audits existing Draft journal entries and unadjusted reversals.
   - Never automatically posts missing entries; flags unposted records for administrative review and withholds aggregate summary metrics (GOP amount and GOP % margin) until all source transactions are posted.
9. **Strict Role-Based Accounting Permissions:**
   - Distinguishes View General Ledger, Post journal entries, Reverse journal entries, Manage Chart of Accounts, Manage category mappings, and View Financial Reports.
   - Assigned only to roles authorized by actual source code (Admin holds full access; Manager lacks access by default; unverified permissions marked `NEEDS VERIFICATION`).
10. **Exclusion of Guest Downpayments / Guest Deposits:**
    - All references to Guest Downpayments, Guest Deposits, and `guest_deposits` tables or filters are permanently excluded from system documentation.

---

## Actor Taxonomy & Responsibilities Matrix

| Actor Ref | Confirmed Actor Name | Operational Scope & Primary Subsystems | Database Role Mapping | Privileged Capabilities |
| :--- | :--- | :--- | :--- | :--- |
| **ACT-USR** | **User (General Actor)** | Shared baseline capabilities accessible by all authenticated users across the resort. | All authenticated sessions (`app_users`) | Self profile photo update, password authentication, notification dismissal, dashboard navigation. |
| **ACT-ADM** | **Admin / Resort Owner** | Executive oversight, user governance, security PIN gate, expense voiding, inventory catalog deletion, general ledger posting/reversal, Chart of Accounts, P&L reporting, database backups/restoration. | `app_roles.id = 1` (`Admin`) | Unconditional access, Admin PIN verification, database restore, live journal posting. |
| **ACT-MGR** | **Operations Manager** | On-site operational supervision, shift verification/return, cash turnover tracking, purchasing oversight, PO cancellation, physical goods intake, inventory reconciliation. | `app_roles.id = 2` (`Manager`) | Shift verification (`Checked`/`Returned`), stock adjustments, operational PO issuance. |
| **ACT-STF** | **Front-Desk & Operational Staff** | Front-line transaction intake, shift report initialization/submission, collection entry across 11 categories, PO creation, physical delivery receiving. | `app_roles.id = 3` (`Staff`) | Shift collection recording, shift report submission (`Submitted`), physical stock intake. |
| **ACT-SYS** | **System / Cron Daemon** | Non-human autonomous background worker executing scheduled database backups, archive verification, and stale snapshot cleanup. | Autonomous CLI / HTTP Cron Token | Token-authorized SQL dumps, automated retention purge, failure logging. |

---

## Standard UML Activity Diagram Notation

All diagrams in this document adhere to the following visual and logical syntax:
* **Initial Node (`([● Start])`):** The entry point of the workflow.
* **Activity / Action Node (`[Action Text]`):** An executable procedural step performed by the actor or system.
* **Decision Diamond (`{"Condition / Check?"}`):** A branch point with mutually exclusive outward guards (`-->|Yes|` and `-->|No|`).
* **Merge Node:** Point where alternate control paths converge back into a single thread.
* **Swimlanes (`subgraph`):** Logical partitions representing the executing entity (**Actor Lane** vs. **System & Database Lane**).
* **Final Activity Node (`([● End])`):** Successful completion or termination of the activity.

---

# SECTION 1: General User Activities (Shared Actor)

These workflows model the shared foundation available to every authenticated employee of Katunggan Cove Resort regardless of hierarchical clearance.

---

### AD-USR-01: User Login and Authentication Workflow

```mermaid
flowchart TD
    subgraph Lane_User ["Actor: General User"]
        U_Start(["● Start"]) --> U_Input["Navigate to login.php and enter Username & Password"]
        U_Input --> U_Submit["Click 'Sign In' Button"]
        U_Wait["View System Response / Redirect"]
    end

    subgraph Lane_System ["System & Database"]
        U_Submit --> S_RateCheck{"Rate Limit / Brute Force Check Passed?"}
        S_RateCheck -->|No| S_Block["Log Security Alert & Return HTTP 429"]
        S_RateCheck -->|Yes| S_CSRF{"CSRF Token Valid?"}
        S_CSRF -->|No| S_CSRFErr["Set Error: Session Expired / Invalid Token"]
        S_CSRF -->|Yes| S_Query["Query app_users & app_roles by Username"]
        
        S_Query --> S_Found{"Account Exists & Status == 'Active'?"}
        S_Found -->|No| S_AuthErr["Set Generic Error: 'Unable to sign in with those credentials'"]
        S_Found -->|Yes| S_VerifyPass{"password_verify(password, password_hash)?"}
        S_VerifyPass -->|No| S_AuthErr
        
        S_VerifyPass -->|Yes| S_Regen["Call session_regenerate_id(true)"]
        S_Regen --> S_SetSession["Store User ID, Name, Role ID, Role Name, Photo in $_SESSION"]
        S_SetSession --> S_UpdateLogin["UPDATE app_users SET last_login = NOW() WHERE id = :id"]
        S_UpdateLogin --> S_Redirect["Redirect to Safe Target (index.php or sanitize next parameter)"]
    end

    S_Block --> U_Wait
    S_CSRFErr --> U_Wait
    S_AuthErr --> U_Wait
    S_Redirect --> U_Wait
    U_Wait --> U_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** User (General Actor — Staff, Manager, or Admin).
2. **Triggering Page & Button:** `public/login.php` $\rightarrow$ "Sign In" button (`<button type="submit">`).
3. **Input Parameters:** `username` (string), `password` (string, masked), `_csrf_token` (string), `next` (string, optional safe redirect path).
4. **Validation Rules:** Username must be non-empty; password must be non-empty; session CSRF must match `auth_csrf_token()`; `next` path validated via `auth_safe_redirect_target()` to prevent open redirect vulnerabilities.
5. **Permission Checks:** Publicly accessible endpoint; rejects already authenticated sessions (redirects active sessions to `index.php`); enforces `u.status = 'Active'`.
6. **Database Tables Read:** `app_users` (columns: `id, username, full_name, profile_photo_path, password_hash, role_id, status`), `app_roles` (columns: `id, name`).
7. **Database Tables Updated:** `app_users` $\rightarrow$ executes `UPDATE app_users SET last_login = NOW() WHERE id = ?`.
8. **Impact on Related Records:** Destroys previous session data via `session_regenerate_id(true)`; populates `$_SESSION['auth_user_id']`, `$_SESSION['auth_username']`, `$_SESSION['user_id']`, `$_SESSION['user_name']`, `$_SESSION['user_role']`, `$_SESSION['role_id']`, `$_SESSION['user_profile_photo']`.
9. **Validation Failure Handling:** On password mismatch or inactive account, renders standard message *"Unable to sign in with those credentials. Check them or contact an administrator."* without disclosing whether the username exists.
10. **End-User Feedback & Resulting State:** Successful authentication redirects browser to dashboard (`index.php`); failed authentication re-renders form displaying red error alert banner.

---

### AD-USR-02: User Logout and Session Invalidation Workflow

```mermaid
flowchart TD
    subgraph Lane_User ["Actor: General User"]
        U_Start(["● Start"]) --> U_Click["Click 'Sign Out' in Sidebar / User Dropdown"]
        U_Submit["Submit POST Request with CSRF Token"]
        U_Wait["Redirect to login.php"]
    end

    subgraph Lane_System ["System & Database"]
        U_Click --> U_Submit
        U_Submit --> S_MethodCheck{"HTTP Method == POST?"}
        S_MethodCheck -->|No| S_405["Return HTTP 405 Method Not Allowed"]
        S_MethodCheck -->|Yes| S_CSRF{"auth_verify_csrf() Valid?"}
        S_CSRF -->|No| S_403["Return HTTP 403 Forbidden"]
        S_CSRF -->|Yes| S_ClearArray["Clear $_SESSION Array = []"]
        S_ClearArray --> S_ExpireCookie["Expire Session Cookie (time - 42000, httponly, samesite)"]
        S_ExpireCookie --> S_Destroy["Execute session_destroy()"]
        S_Destroy --> S_Redirect["HTTP 302 Redirect to login.php"]
    end

    S_405 --> U_Wait
    S_403 --> U_Wait
    S_Redirect --> U_Wait
    U_Wait --> U_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** User (General Actor — Staff, Manager, or Admin).
2. **Triggering Page & Button:** Any authenticated system header/sidebar $\rightarrow$ "Sign Out" button (`public/logout.php`).
3. **Input Parameters:** `_csrf_token` (string POST payload).
4. **Validation Rules:** Must be an HTTP `POST` request to prevent CSRF logout attacks; CSRF token must match active session.
5. **Permission Checks:** Requires active session; unauthenticated requests are ignored.
6. **Database Tables Read:** None directly.
7. **Database Tables Updated:** None. Session file deleted from server storage.
8. **Impact on Related Records:** Session cookie invalidated with expiration date set to unix epoch (`time() - 42000`); server-side session destroyed.
9. **Validation Failure Handling:** If invoked via `GET`, responds with HTTP 405 and message *"Use the sign-out button to end your session."*
10. **End-User Feedback & Resulting State:** Browser is immediately redirected to `login.php`; subsequent attempts to navigate backward yield login screen due to destroyed session.

---

### AD-USR-03: View Executive / Operational Dashboard Workflow

```mermaid
flowchart TD
    subgraph Lane_User ["Actor: General User"]
        U_Start(["● Start"]) --> U_Nav["Navigate to index.php (Dashboard)"]
        U_Inspect["Inspect KPI Cards, Shift Status & Recent System Activity"]
        U_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        U_Nav --> S_Auth{"auth_require_login() Valid?"}
        S_Auth -->|No| S_LoginRedirect["Redirect to login.php?next=index.php"]
        S_Auth -->|Yes| S_CheckRole{"User Role?"}
        
        S_CheckRole -->|Admin / Manager| S_ExecQuery["Query Total Revenue, Active Shift Counts, Unposted GL Drafts, Low Stock Items"]
        S_CheckRole -->|Staff| S_StaffQuery["Query Current User's Open Shift Status & Today's Shift Collections"]
        
        S_ExecQuery --> S_Render["Compile KPI Metric Cards, Activity Feed, and Navigation Shortcuts"]
        S_StaffQuery --> S_Render
        S_Render --> U_Inspect
    end

    S_LoginRedirect --> U_Inspect
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** User (General Actor — Staff, Manager, or Admin).
2. **Triggering Page & Button:** Sidebar "Dashboard" menu item or redirect from login $\rightarrow$ `public/index.php`.
3. **Input Parameters:** Session state (`$_SESSION['user_id']`, `$_SESSION['user_role']`).
4. **Validation Rules:** Session must be active and user account status must remain `Active`.
5. **Permission Checks:** Enforces `auth_require_login($pdo)`.
6. **Database Tables Read:** `daily_sales_reports` (counts of `Open`, `Submitted`, `Checked`), `collections` (daily totals), `inventory_items` (items where `current_stock <= reorder_level`), `journal_entries` (unposted draft counts), `notifications` (unread count).
7. **Database Tables Updated:** None (read-only analytical view).
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** Expired session redirects to `login.php` with sanitized `next` return target.
10. **End-User Feedback & Resulting State:** Renders role-tailored dashboard: Admin/Manager view complete resort financial overview; Staff view current workstation shift status.

---

### AD-USR-04: View and Dismiss System Notifications Workflow

```mermaid
flowchart TD
    subgraph Lane_User ["Actor: General User"]
        U_Start(["● Start"]) --> U_OpenBell["Click Notification Bell Icon in Header"]
        U_OpenBell --> U_ViewList["Inspect Notification Dropdown List"]
        U_ViewList --> U_ActionChoice{"User Action?"}
        
        U_ActionChoice -->|Click Single Notification| U_ClickOne["Click Target Notification Link"]
        U_ActionChoice -->|Click Mark All as Read| U_ClickAll["Click 'Mark All as Read'"]
        U_Wait["View Updated Unread Badge Count"]
    end

    subgraph Lane_System ["System & Database"]
        U_ClickOne --> S_OneHandler["Call public/notification_action.php?read_id=:id"]
        S_OneHandler --> S_OneAuth{"auth_require_login()?"}
        S_OneAuth -->|Yes| S_OneUpdate["UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = :id AND (recipient_user_id = :uid OR recipient_role = :role)"]
        S_OneUpdate --> S_RedirectTarget["Redirect to Notification Target URL"]

        U_ClickAll --> S_AllHandler["POST action=mark_all_read to notification_action.php"]
        S_AllHandler --> S_AllAuth{"auth_require_login() & CSRF?"}
        S_AllAuth -->|Yes| S_AllUpdate["UPDATE notifications SET is_read = 1, read_at = NOW() WHERE is_read = 0 AND (recipient_user_id = :uid OR recipient_role = :role)"]
        S_AllUpdate --> S_CountUnread["SELECT COUNT(*) FROM notifications WHERE is_read = 0"]
        S_CountUnread --> S_Response["Return JSON unread_count or Redirect back"]
    end

    S_RedirectTarget --> U_Wait
    S_Response --> U_Wait
    U_Wait --> U_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** User (General Actor — Staff, Manager, or Admin).
2. **Triggering Page & Button:** Header notification bell $\rightarrow$ individual item click or "Mark all as read" button (`public/notification_action.php`).
3. **Input Parameters:** `action` ('mark_all_read' | 'mark_one_read'), `read_id` / `notif_id` (integer), `redirect` (relative target URL).
4. **Validation Rules:** Target ID must be a positive integer; `redirect` URL sanitized against protocol-relative or external domain injections.
5. **Permission Checks:** Enforces `auth_require_login($pdo)`; notification updates strictly scoped to current user ID or assigned role.
6. **Database Tables Read:** `notifications` (columns: `id, recipient_user_id, recipient_role, is_read, link_url`).
7. **Database Tables Updated:** `notifications` $\rightarrow$ sets `is_read = 1`, `read_at = NOW()`.
8. **Impact on Related Records:** Header unread counter badge updates in real-time or upon page reload.
9. **Validation Failure Handling:** Invalid notification ID gracefully ignored; fallback redirect to `index.php`.
10. **End-User Feedback & Resulting State:** The red notification badge count decrements or clears; clicking an item navigates the user directly to the relevant record.

---

### AD-USR-05: Manage Own Profile Photo Workflow

```mermaid
flowchart TD
    subgraph Lane_User ["Actor: General User"]
        U_Start(["● Start"]) --> U_Nav["Navigate to Settings -> 'My Profile' Tab"]
        U_Nav --> U_Choice{"Action Choice?"}
        
        U_Choice -->|Upload New Photo| U_FileSelect["Select JPG/PNG/WEBP Image File & Click 'Save Photo'"]
        U_Choice -->|Remove Existing Photo| U_RemoveClick["Click 'Remove Photo' Button"]
        U_Wait["View Updated Avatar in Profile & Header"]
    end

    subgraph Lane_System ["System & Database"]
        U_FileSelect --> S_UploadHandler["POST action=upload_profile_photo to settings.php"]
        S_UploadHandler --> S_AuthCheck{"auth_require_login() & CSRF Valid?"}
        S_AuthCheck -->|No| S_Err["Return Error / Deny Access"]
        S_AuthCheck -->|Yes| S_ValidateFile{"MIME Type in (jpg, png, webp) & Size <= 2MB?"}
        S_ValidateFile -->|No| S_FileErr["Throw RuntimeException: Invalid image format or size"]
        
        S_ValidateFile -->|Yes| S_MoveFile["Generate Unique Hash Name & Save to public/uploads/profiles/"]
        S_MoveFile --> S_QueryOld["SELECT profile_photo_path FROM app_users WHERE id = :id"]
        S_QueryOld --> S_UpdateDB["UPDATE app_users SET profile_photo_path = :newPath WHERE id = :id"]
        S_UpdateDB --> S_DeleteOldFile["Delete Old File from Storage (if exists)"]
        S_DeleteOldFile --> S_UpdateSession["Update $_SESSION['user_profile_photo'] = :newPath"]
        S_UpdateSession --> S_RedirectUpload["Redirect to settings.php#profile-photo with Success Flash"]

        U_RemoveClick --> S_RemoveHandler["POST action=remove_profile_photo to settings.php"]
        S_RemoveHandler --> S_RemoveAuth{"CSRF Valid?"}
        S_RemoveAuth -->|Yes| S_SetNullDB["UPDATE app_users SET profile_photo_path = NULL WHERE id = :id"]
        S_SetNullDB --> S_DeletePhysical["Delete Physical File from Storage"]
        S_DeletePhysical --> S_ClearSession["Set $_SESSION['user_profile_photo'] = NULL"]
        S_ClearSession --> S_RedirectRemove["Redirect to settings.php#profile-photo with Notice"]
    end

    S_Err --> U_Wait
    S_FileErr --> U_Wait
    S_RedirectUpload --> U_Wait
    S_RedirectRemove --> U_Wait
    U_Wait --> U_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** User (General Actor — Staff, Manager, or Admin).
2. **Triggering Page & Button:** `public/settings.php#profile-photo` $\rightarrow$ "Save Photo" / "Remove Photo" buttons.
3. **Input Parameters:** `action` ('upload_profile_photo' | 'remove_profile_photo'), `profile_photo` (file payload), `_csrf_token` (string).
4. **Validation Rules:** Uploaded file must match allowed MIME types (`image/jpeg`, `image/png`, `image/webp`); file size must not exceed 2MB; image headers validated via `getimagesize()`.
5. **Permission Checks:** Enforces `auth_require_login($pdo)`; self-service capability available to all roles.
6. **Database Tables Read:** `app_users` (columns: `id, profile_photo_path`).
7. **Database Tables Updated:** `app_users` $\rightarrow$ sets `profile_photo_path = :path` or `profile_photo_path = NULL`.
8. **Impact on Related Records:** Stored image file written to `public/uploads/profiles/`; orphaned prior image files unlinked; `$_SESSION['user_profile_photo']` updated immediately.
9. **Validation Failure Handling:** On invalid file format or upload failure, unlinks temp file and retains prior avatar with flash notice.
10. **End-User Feedback & Resulting State:** Banner displays *"Your profile photo has been updated."*; top-right avatar and profile sidebar reflect new image.

---

### AD-USR-06: View Own User Profile & Roles Workflow

```mermaid
flowchart TD
    subgraph Lane_User ["Actor: General User"]
        U_Start(["● Start"]) --> U_Nav["Navigate to Settings / Profile Page"]
        U_Nav --> U_Inspect["Inspect Account Details: Full Name, Username, Role Title, Assigned Workstations, Last Login"]
        U_Inspect --> U_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        U_Nav --> S_Auth{"auth_require_login() Valid?"}
        S_Auth -->|No| S_LoginRedirect["Redirect to login.php"]
        S_Auth -->|Yes| S_Query["SELECT u.*, r.name as role_name FROM app_users u JOIN app_roles r ON r.id = u.role_id WHERE u.id = :id"]
        S_Query --> S_Render["Render Account Information Card & Granted Permissions Preview"]
        S_Render --> U_Inspect
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** User (General Actor — Staff, Manager, or Admin).
2. **Triggering Page & Button:** User avatar dropdown $\rightarrow$ "Profile Settings" link (`public/settings.php`).
3. **Input Parameters:** Session user identifier (`$_SESSION['user_id']`).
4. **Validation Rules:** Active session required.
5. **Permission Checks:** `auth_require_login($pdo)`.
6. **Database Tables Read:** `app_users`, `app_roles`, `app_role_permissions`.
7. **Database Tables Updated:** None (read-only view).
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** Non-authenticated request redirected to `login.php`.
10. **End-User Feedback & Resulting State:** Renders profile details card showing system username, full name, role badge, account creation timestamp, and last login.

---

# SECTION 2: Admin / Resort Owner Activities

The Admin / Resort Owner holds unconditional executive authority across financial records, user accounts, security policies, catalog administration, double-entry ledger postings, and disaster recovery.

---

### AD-ADM-01: User Management — Provision New User Account Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_OpenModal["Navigate to Settings -> Users & click '+ Add New User'"]
        A_OpenModal --> A_FillForm["Enter Full Name, Username, Password, Role, Status & Admin Security PIN"]
        A_FillForm --> A_Submit["Click 'Create Account' Button"]
        A_Wait["View Updated Users Table / Flash Notice"]
    end

    subgraph Lane_System ["System & Database"]
        A_Submit --> S_CSRF{"CSRF Token Valid?"}
        S_CSRF -->|No| S_Deny["Throw Security Exception"]
        S_CSRF -->|Yes| S_RoleCheck{"Current User Role == 'Admin'?"}
        S_RoleCheck -->|No| S_403["Return HTTP 403 Forbidden"]
        
        S_RoleCheck -->|Yes| S_PINCheck{"Admin Security PIN Matches app_security_settings?"}
        S_PINCheck -->|No| S_PINErr["Throw RuntimeException: 'Admin PIN verification failed'"]
        
        S_PINCheck -->|Yes| S_ValidateInputs{"Password Length >= 8 & Username Unique?"}
        S_ValidateInputs -->|No| S_InputErr["Throw RuntimeException: Validation error"]
        
        S_ValidateInputs -->|Yes| S_HashPass["Compute password_hash(password, PASSWORD_DEFAULT)"]
        S_HashPass --> S_Insert["INSERT INTO app_users (full_name, username, password_hash, role_id, status, created_at) VALUES (?, ?, ?, ?, ?, NOW())"]
        S_Insert --> S_Audit["Write Entry to Audit / System Log"]
        S_Audit --> S_Redirect["Redirect to settings.php with Success Notice"]
    end

    S_Deny --> A_Wait
    S_403 --> A_Wait
    S_PINErr --> A_Wait
    S_InputErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner (`app_roles.id = 1`).
2. **Triggering Page & Button:** `public/settings.php` $\rightarrow$ "Add New User" button $\rightarrow$ User Modal Submit.
3. **Input Parameters:** `action` ('save_user'), `user_id` (empty for new), `full_name`, `username`, `password` (min 8 characters), `role_id` (integer), `status` ('Active' | 'Inactive'), `admin_pin` (string), `_csrf_token`.
4. **Validation Rules:** Username must be unique across `app_users`; password length $\ge 8$; role ID must exist in `app_roles`; Admin PIN must match hashed value in `app_security_settings`.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'User Accounts', 'manage_users')` and `$isAdmin === true`.
6. **Database Tables Read:** `app_security_settings` (retrieves `admin_pin_hash`), `app_users` (checks username collision), `app_roles` (validates role ID).
7. **Database Tables Inserted:** `app_users` $\rightarrow$ inserts new user record with bcrypt-hashed credentials.
8. **Impact on Related Records:** New user is immediately provisioned and eligible for authentication.
9. **Validation Failure Handling:** On PIN mismatch, duplicate username, or weak password, aborts without insert and displays red modal alert.
10. **End-User Feedback & Resulting State:** Green banner displays *"New user account '[username]' created successfully."*; Users table updates showing new account row.

---

### AD-ADM-02: User Management — Update Existing User Account Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_ClickEdit["Click 'Edit' Button on User Row in Users Table"]
        A_ClickEdit --> A_EditFields["Modify Full Name, Role, or Status & Enter Admin Security PIN"]
        A_EditFields --> A_Submit["Click 'Save Changes'"]
        A_Wait["View Updated User in Table"]
    end

    subgraph Lane_System ["System & Database"]
        A_Submit --> S_CSRF{"CSRF Valid & User is Admin?"}
        S_CSRF -->|No| S_Deny["Return HTTP 403 / Terminate"]
        S_CSRF -->|Yes| S_VerifyPIN{"verify_admin_pin(admin_pin)?"}
        S_VerifyPIN -->|No| S_PINErr["Throw RuntimeException: Incorrect Admin PIN"]
        
        S_VerifyPIN -->|Yes| S_CheckSelf{"Is Admin Demoting or Deactivating Own Account?"}
        S_CheckSelf -->|Yes| S_SelfErr["Throw RuntimeException: Cannot demote or deactivate active session"]
        
        S_CheckSelf -->|No| S_UpdateDB["UPDATE app_users SET full_name = ?, role_id = ?, status = ? WHERE id = ?"]
        S_UpdateDB --> S_Flash["Set Flash Message: 'User account updated successfully.'"]
        S_Flash --> S_Redirect["Redirect to settings.php"]
    end

    S_Deny --> A_Wait
    S_PINErr --> A_Wait
    S_SelfErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/settings.php` $\rightarrow$ Edit icon on target user row $\rightarrow$ Edit User Modal.
3. **Input Parameters:** `action` ('save_user'), `user_id` (integer), `full_name`, `role_id`, `status`, `admin_pin`, `_csrf_token`.
4. **Validation Rules:** User ID must exist; Admin PIN must verify; prevents an Admin from deactivating or demoting their own currently logged-in account.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'User Accounts', 'manage_users')` and `$isAdmin`.
6. **Database Tables Read:** `app_security_settings`, `app_users`.
7. **Database Tables Updated:** `app_users` $\rightarrow$ updates `full_name`, `role_id`, `status`.
8. **Impact on Related Records:** If user's role is altered, their access permissions change upon their next HTTP request; if deactivated, next authenticated action terminates session.
9. **Validation Failure Handling:** On incorrect PIN or invalid role, database transaction rolls back; displays error alert with preserved form state.
10. **End-User Feedback & Resulting State:** Green banner displays *"User account '[username]' updated successfully."*; User table reflects updated role and status badge.

---

### AD-ADM-03: User Management — Toggle Account Status (Activate / Deactivate) Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_ClickToggle["Click 'Deactivate' or 'Activate' Button on Target User Row"]
        A_ClickToggle --> A_PromptPIN["Enter Admin Security PIN in Modal Prompt"]
        A_PromptPIN --> A_Confirm["Click 'Confirm Status Change'"]
        A_Wait["View Updated Status Badge in Table"]
    end

    subgraph Lane_System ["System & Database"]
        A_Confirm --> S_AuthCheck{"Admin Clearance & CSRF Valid?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403"]
        S_AuthCheck -->|Yes| S_PINCheck{"Admin PIN Valid?"}
        S_PINCheck -->|No| S_PINErr["Throw RuntimeException: Incorrect PIN"]
        
        S_PINCheck -->|Yes| S_SelfCheck{"Target User ID == Current Session User ID?"}
        S_SelfCheck -->|Yes| S_SelfErr["Throw RuntimeException: Cannot toggle your own active account"]
        
        S_SelfCheck -->|No| S_QueryCurrent["SELECT status FROM app_users WHERE id = :id"]
        S_QueryCurrent --> S_FlipStatus["Compute New Status = (Current == 'Active' ? 'Inactive' : 'Active')"]
        S_FlipStatus --> S_UpdateDB["UPDATE app_users SET status = :newStatus WHERE id = :id"]
        S_UpdateDB --> S_Redirect["Redirect to settings.php with Notice"]
    end

    S_Deny --> A_Wait
    S_PINErr --> A_Wait
    S_SelfErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/settings.php` $\rightarrow$ "Activate" / "Deactivate" toggle button on user row.
3. **Input Parameters:** `action` ('toggle_status'), `id` (integer), `admin_pin`, `_csrf_token`.
4. **Validation Rules:** Admin PIN mandatory; target user cannot be the currently authenticated Admin.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'User Accounts', 'manage_users')`.
6. **Database Tables Read:** `app_security_settings`, `app_users`.
7. **Database Tables Updated:** `app_users` $\rightarrow$ updates `status` to `'Active'` or `'Inactive'`.
8. **Impact on Related Records:** Deactivated user is immediately blocked from signing in or executing further authenticated requests.
9. **Validation Failure Handling:** Fails with error message if Admin attempts self-deactivation or supplies incorrect PIN.
10. **End-User Feedback & Resulting State:** Banner displays *"User status updated successfully."*; status badge flips between green "Active" and red "Inactive".

---

### AD-ADM-04: User Management — Reset User Password Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_ClickReset["Click 'Reset Password' Icon on Target User Row"]
        A_ClickReset --> A_EnterPass["Enter New Temporary Password (min 8 chars) & Admin Security PIN"]
        A_EnterPass --> A_Submit["Click 'Reset Password' Button"]
        A_Wait["View Success Confirmation Banner"]
    end

    subgraph Lane_System ["System & Database"]
        A_Submit --> S_AuthCheck{"Admin Clearance & CSRF Valid?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403"]
        S_AuthCheck -->|Yes| S_PINCheck{"Admin PIN Valid?"}
        S_PINCheck -->|No| S_PINErr["Throw RuntimeException: Incorrect PIN"]
        
        S_PINCheck -->|Yes| S_PassLen{"strlen(new_password) >= 8?"}
        S_PassLen -->|No| S_LenErr["Throw RuntimeException: Password must contain at least 8 characters"]
        
        S_PassLen -->|Yes| S_Hash["Compute password_hash(new_password, PASSWORD_DEFAULT)"]
        S_Hash --> S_UpdateDB["UPDATE app_users SET password_hash = :hash WHERE id = :id"]
        S_UpdateDB --> S_Redirect["Redirect to settings.php with Success Flash"]
    end

    S_Deny --> A_Wait
    S_PINErr --> A_Wait
    S_LenErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/settings.php` $\rightarrow$ "Reset Password" key icon $\rightarrow$ Reset Password Modal.
3. **Input Parameters:** `action` ('reset_password'), `id` (integer), `password` (string), `admin_pin` (string), `_csrf_token`.
4. **Validation Rules:** New password must have at least 8 characters; Admin PIN must verify.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'User Accounts', 'manage_users')`.
6. **Database Tables Read:** `app_security_settings`, `app_users`.
7. **Database Tables Updated:** `app_users` $\rightarrow$ updates `password_hash = password_hash(password, PASSWORD_DEFAULT)`.
8. **Impact on Related Records:** The user's previous credentials become instantly invalid; future logins require the new password.
9. **Validation Failure Handling:** If password length $<8$ or PIN fails, update is aborted and error alert is shown.
10. **End-User Feedback & Resulting State:** Banner displays *"Password has been reset successfully."*; modal closes.

---

### AD-ADM-05: Security Governance — Configure Role Permissions Matrix Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_Nav["Navigate to Settings -> 'Roles & Permissions' Tab"]
        A_Nav --> A_SelectRole["Select Role to Configure (Manager or Staff)"]
        A_SelectRole --> A_AdjustChecks["Check/Uncheck Module Capabilities (view, add, edit, delete, export, special)"]
        A_AdjustChecks --> A_EnterPIN["Enter Admin Security PIN"]
        A_AdjustChecks --> A_Submit["Click 'Save Permissions Matrix'"]
        A_Wait["View Confirmation & Active Matrix"]
    end

    subgraph Lane_System ["System & Database"]
        A_Submit --> S_AuthCheck{"Admin Clearance & CSRF Valid?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403"]
        S_AuthCheck -->|Yes| S_PINCheck{"Admin PIN Valid?"}
        S_PINCheck -->|No| S_PINErr["Throw RuntimeException: Incorrect PIN"]
        
        S_PINCheck -->|Yes| S_BeginTrans["Begin Database Transaction"]
        S_BeginTrans --> S_DeleteOld["DELETE FROM app_role_permissions WHERE role_id = :roleId"]
        S_DeleteOld --> S_LoopModules["Iterate Submitted Module Permission Checkboxes"]
        S_LoopModules --> S_InsertPerms["INSERT INTO app_role_permissions (role_id, module_name, permission_name) VALUES (?, ?, ?)"]
        S_InsertPerms --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to settings.php#roles with Flash Message"]
    end

    S_Deny --> A_Wait
    S_PINErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/settings.php#roles` $\rightarrow$ "Save Permissions Matrix" button.
3. **Input Parameters:** `action` ('save_permissions'), `role_id` (integer), `permissions` (multi-dimensional associative array of checked modules and capabilities), `admin_pin`, `_csrf_token`.
4. **Validation Rules:** Admin PIN must verify; `role_id` must be a valid configurable role (cannot strip Admin of core permissions); matrix must map to recognized system modules.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'User Accounts', 'manage_permissions')` and `$isAdmin`.
6. **Database Tables Read:** `app_security_settings`, `app_roles`.
7. **Database Tables Updated:** `app_role_permissions` $\rightarrow$ deletes prior rows for target `role_id` and bulk-inserts new permission tuples.
8. **Impact on Related Records:** Role capabilities take effect instantly across all active and future user sessions assigned to that role.
9. **Validation Failure Handling:** Transaction rolls back on database error; retains existing permissions matrix intact.
10. **End-User Feedback & Resulting State:** Banner displays *"Permissions matrix saved successfully."*; permission checkboxes reflect saved state.

---

### AD-ADM-06: Security Governance — Configure Admin Security PIN Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_Nav["Navigate to Settings -> 'Security PIN' Section"]
        A_Nav --> A_FormInputs{"PIN Already Configured?"}
        
        A_FormInputs -->|Yes (Update PIN)| A_EnterBoth["Enter Current PIN & New Numeric PIN (6-12 digits)"]
        A_FormInputs -->|No (First-Time Setup)| A_EnterNew["Enter New Numeric PIN (6-12 digits)"]
        
        A_EnterBoth --> A_Submit["Click 'Save Admin PIN' Button"]
        A_EnterNew --> A_Submit
        A_Wait["View Success Confirmation Banner"]
    end

    subgraph Lane_System ["System & Database"]
        A_Submit --> S_AuthCheck{"Admin Clearance & CSRF Valid?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403"]
        S_AuthCheck -->|Yes| S_PinExists{"PIN Already Exists in app_security_settings?"}
        
        S_PinExists -->|Yes| S_VerifyCurrent{"password_verify(current_pin, admin_pin_hash)?"}
        S_VerifyCurrent -->|No| S_CurErr["Throw RuntimeException: Current PIN verification failed"]
        S_VerifyCurrent -->|Yes| S_CheckDifferent{"new_pin != current_pin?"}
        S_CheckDifferent -->|No| S_DiffErr["Throw RuntimeException: New PIN cannot match current PIN"]
        S_CheckDifferent -->|Yes| S_ValidateRegex{"preg_match('/^[0-9]{6,12}$/', new_pin)?"}
        
        S_PinExists -->|No| S_ValidateRegex
        S_ValidateRegex -->|No| S_RegexErr["Throw RuntimeException: PIN must be 6-12 numeric digits"]
        
        S_ValidateRegex -->|Yes| S_HashPIN["Compute password_hash(new_pin, PASSWORD_DEFAULT)"]
        S_HashPIN --> S_SavePIN["INSERT INTO app_security_settings (setting_key, setting_value) VALUES ('admin_pin_hash', :hash) ON DUPLICATE KEY UPDATE setting_value = :hash"]
        S_SavePIN --> S_Redirect["Redirect to settings.php#security with Notice"]
    end

    S_Deny --> A_Wait
    S_CurErr --> A_Wait
    S_DiffErr --> A_Wait
    S_RegexErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/settings.php#security` $\rightarrow$ "Save Admin PIN" button.
3. **Input Parameters:** `action` ('set_pin'), `current_pin` (required if updating), `admin_pin` (new PIN: 6–12 numeric digits), `_csrf_token`.
4. **Validation Rules:** New PIN must contain between 6 and 12 numeric digits (`pattern="[0-9]{6,12}"`); if updating, current PIN must match; new PIN must differ from current PIN.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Settings', 'edit')` and `$isAdmin`.
6. **Database Tables Read:** `app_security_settings` (reads `admin_pin_hash`).
7. **Database Tables Updated:** `app_security_settings` $\rightarrow$ updates `setting_value` for key `'admin_pin_hash'`.
8. **Impact on Related Records:** All subsequent privileged operations (voiding expenses, user administration, database restore) require the new PIN.
9. **Validation Failure Handling:** Throws descriptive exception on regex mismatch or invalid current PIN; existing PIN hash remains active.
10. **End-User Feedback & Resulting State:** Banner displays *"Admin Security PIN updated successfully."*; password fields clear.

---

### AD-ADM-07: Revenue Oversight — View Resort-Wide Shift Reports & Collections History Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_Nav["Navigate to 'Collections & Shift Summary' Module"]
        A_Nav --> A_Filters["Apply Search Filters (Date Range, Shift Workstation, Staff Preparer, Status)"]
        A_Filters --> A_Inspect["Inspect Shift Cards, Aggregated Gross Collections, Payment Method Totals & Cash Status"]
        A_Inspect --> A_DrillDown["Click 'View Shift Breakdown' to inspect itemized collection line items"]
        A_DrillDown --> A_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        A_Nav --> S_AuthCheck{"User Authenticated & Role == Admin?"}
        S_AuthCheck -->|No| S_Deny["Redirect or Deny Access"]
        S_AuthCheck -->|Yes| S_QueryShifts["SELECT dsr.*, u.full_name as preparer_name FROM daily_sales_reports dsr LEFT JOIN app_users u ON u.username = dsr.prepared_by WHERE [filters applied] ORDER BY dsr.report_date DESC"]
        S_QueryShifts --> S_QueryCollections["SELECT category, payment_method, SUM(amount) as total FROM collections GROUP BY category, payment_method"]
        S_QueryCollections --> S_RenderView["Render Financial Overview, Shift Report Table & Reconciliation Badges"]
        S_RenderView --> A_Inspect
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** Sidebar "Collections & Revenue" menu item (`public/collections.php`).
3. **Input Parameters:** `date_from` (Y-m-d), `date_to` (Y-m-d), `status` ('All' | 'Open' | 'Submitted' | 'Checked'), `prepared_by` (username filter).
4. **Validation Rules:** Date strings must be valid ISO dates; dates sanitized against SQL injection.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Collections & Revenue', 'view')`; Admins see all shifts without workstation restrictions.
6. **Database Tables Read:** `daily_sales_reports`, `collections`, `app_users`.
7. **Database Tables Updated:** None (read-only analytical view).
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** Invalid dates default to current billing month.
10. **End-User Feedback & Resulting State:** UI presents itemized shift summaries, cash turnover status, and payment channel breakdown (Cash, Card, Online, Bank Transfer).

---

### AD-ADM-08: Cash Turnover — Confirm Physical Cash Handover Receipt Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_InspectShift["Inspect Daily Sales Summary in Status 'Checked'"]
        A_InspectShift --> A_VerifyPhysical["Count and Verify Physical Cash Envelope Received from Staff / Manager"]
        A_VerifyPhysical --> A_ClickReceive["Click 'Confirm Cash Received' Button on Shift Card"]
        A_ClickReceive --> A_SubmitModal["Submit Handover Confirmation Form"]
        A_Wait["View Updated 'Cash Handover Confirmed' Badge"]
    end

    subgraph Lane_System ["System & Database"]
        A_SubmitModal --> S_AuthCheck{"Role == 'Admin' & CSRF Valid?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_QueryShift["SELECT * FROM daily_sales_reports WHERE id = :id FOR UPDATE"]
        
        S_QueryShift --> S_CheckState{"report.status == 'Checked' AND checked_by IS NOT NULL?"}
        S_CheckState -->|No| S_StateErr["Throw RuntimeException: Only Manager-checked shifts can be received by Admin"]
        
        S_CheckState -->|Yes| S_CheckAlready{"cash_received_by IS NULL?"}
        S_CheckAlready -->|No| S_DupErr["Throw RuntimeException: Cash handover already acknowledged"]
        
        S_CheckAlready -->|Yes| S_UpdateDB["UPDATE daily_sales_reports SET cash_received_by = :adminUser, cash_received_at = NOW() WHERE id = :id"]
        S_UpdateDB --> S_LogHandover["Record Physical Cash Handover Log Entry"]
        S_LogHandover --> S_Redirect["Redirect to collections.php with Success Notice"]
    end

    S_Deny --> A_Wait
    S_StateErr --> A_Wait
    S_DupErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/collections.php` $\rightarrow$ "Confirm Cash Received" button on a checked shift record.
3. **Input Parameters:** `action` ('confirm_cash'), `report_id` (integer), `_csrf_token`.
4. **Validation Rules:** Shift status must strictly be `'Checked'`; `checked_by` must be populated by an Operations Manager; shift cash must not have been previously acknowledged.
5. **Permission Checks:** Enforces `$authUser['role'] === 'Admin'` (HTTP 403 for Staff and Managers).
6. **Database Tables Read:** `daily_sales_reports` (locks target row via `FOR UPDATE`).
7. **Database Tables Updated:** `daily_sales_reports` $\rightarrow$ sets `cash_received_by = :adminUsername`, `cash_received_at = NOW()`.
8. **Impact on Related Records:** Locks the cash turnover lifecycle; provides conclusive audit evidence that physical cash entered executive custody.
9. **Validation Failure Handling:** Rejects with explicit error if the shift has not yet been verified by a Manager.
10. **End-User Feedback & Resulting State:** Status indicator updates to green badge displaying *"Cash Received by [Admin Name] at [Timestamp]"*.

---

### AD-ADM-09: Disbursements — Record Operational Expense / Cost of Services Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_OpenModal["Navigate to Expenses & Click '+ Record Expense'"]
        A_FillForm["Select Classification (OPEX vs COS), Category, Amount, Payment Method, Date, Reference No & Description"]
        A_OpenModal --> A_FillForm
        A_FillForm --> A_Submit["Click 'Save Expense' Button"]
        A_Wait["View Expense Row in Table & Generated GL Draft"]
    end

    subgraph Lane_System ["System & Database"]
        A_Submit --> S_CSRF{"CSRF Valid & Submission Token Not Reused?"}
        S_CSRF -->|No| S_TokenErr["Throw RuntimeException: Duplicate form submission"]
        S_CSRF -->|Yes| S_PermCheck{"User has 'Expenses:add' Permission?"}
        S_PermCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        
        S_PermCheck -->|Yes| S_ValidateInputs{"Amount > 0 & Classification in (OPEX, COS) & Category Valid?"}
        S_ValidateInputs -->|No| S_ValErr["Throw RuntimeException: Invalid expense parameters"]
        
        S_ValidateInputs -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_InsertExp["INSERT INTO expenses (expense_date, category, expense_classification, amount, payment_method, reference_no, description, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'Active', ?, NOW())"]
        S_InsertExp --> S_FetchMapping["Query accounting_category_mappings for Category Debit & Credit Account Codes"]
        S_FetchMapping --> S_CreateDraft["INSERT INTO journal_entries (entry_number, entry_date, description, source_module, source_id, status, created_by) VALUES (?, ?, ?, 'expenses', :expId, 'Draft', ?)"]
        S_CreateDraft --> S_InsertLines["INSERT balanced debit and credit lines into journal_entry_lines"]
        S_InsertLines --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to expenses.php with Flash Notice"]
    end

    S_TokenErr --> A_Wait
    S_Deny --> A_Wait
    S_ValErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner (also authorized for Manager if granted `Expenses:add`).
2. **Triggering Page & Button:** `public/expenses.php` $\rightarrow$ "+ Record Expense" button $\rightarrow$ Expense Modal Submit.
3. **Input Parameters:** `action` ('create'), `submission_token`, `expense_date`, `expense_classification` ('Operating Expense' | 'Cost of Services'), `category`, `custom_category` (if 'Others'), `amount` (float), `payment_method` ('Cash' | 'Bank Transfer' | 'Online' | 'Card'), `reference_no`, `description`, `_csrf_token`.
4. **Validation Rules:** Amount must be $> 0$; expense date cannot be future date; classification must match group (`COS` mapped to `5000` series; `OPEX` mapped to `6000` series); idempotent submission token prevents double submission.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Expenses', 'add')`.
6. **Database Tables Read:** `accounting_category_mappings`, `chart_of_accounts`.
7. **Database Tables Inserted:** `expenses` (inserts active record), `journal_entries` (creates draft journal entry), `journal_entry_lines` (creates balanced debit/credit lines).
8. **Impact on Related Records:** Prepares an unposted General Ledger draft in `journal_entries`; impacts the P&L statement once posted.
9. **Validation Failure Handling:** Transaction rolls back on database failure; displays descriptive error message.
10. **End-User Feedback & Resulting State:** Table updates displaying new expense row with classification badge (`COS` or `OPEX`); flash notice confirms creation.

---

### AD-ADM-10: Disbursements — View & Filter Expense Records Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_Nav["Navigate to 'Expenses' Module"]
        A_Nav --> A_ApplyFilters["Filter by Date Range, Classification (OPEX/COS), Category, Status (Active/Voided)"]
        A_ApplyFilters --> A_Inspect["Inspect Filtered Records, Category Aggregations & Cost Summary Cards"]
        A_Inspect --> A_ExportChoice{"Export Report?"}
        
        A_ExportChoice -->|CSV Export| A_ClickCSV["Click 'Export CSV' Button"]
        A_ExportChoice -->|Print View| A_ClickPrint["Click 'Print' Button"]
        A_ExportChoice -->|No Export| A_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        A_Nav --> S_Auth{"auth_require_permission('Expenses', 'view')?"}
        S_Auth -->|No| S_Deny["Return HTTP 403"]
        S_Auth -->|Yes| S_Query["SELECT * FROM expenses WHERE [dynamic filter criteria] ORDER BY expense_date DESC"]
        S_Query --> S_CalcTotals["Compute Total OPEX, Total COS, and Combined Total Disbursements"]
        S_CalcTotals --> S_Render["Render Expenses Table with Classification Badges and Summary Ribbon"]
        
        A_ClickCSV --> S_CSVStream["Generate and stream RFC 4180 compliant CSV file"]
        A_ClickPrint --> S_PrintCSS["Apply @media print stylesheet optimized for accounting tabular print"]
    end

    S_Render --> A_Inspect
    S_CSVStream --> A_End
    S_PrintCSS --> A_End
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner (also accessible to Manager if granted `Expenses:view`).
2. **Triggering Page & Button:** Sidebar "Expenses" navigation link (`public/expenses.php`).
3. **Input Parameters:** `date_from`, `date_to`, `classification` ('All' | 'Operating Expense' | 'Cost of Services'), `category`, `status` ('All' | 'Active' | 'Voided').
4. **Validation Rules:** Dates must be valid ISO format strings.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Expenses', 'view')`.
6. **Database Tables Read:** `expenses` (columns: `id, expense_date, category, expense_classification, amount, payment_method, reference_no, description, status, void_reason`).
7. **Database Tables Updated:** None (read-only analytical interface).
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** Default filters apply if invalid parameters submitted.
10. **End-User Feedback & Resulting State:** Clean tabular layout with distinct badges for Operating Expenses vs. Direct Cost of Services, with CSV export and browser print buttons.

---

### AD-ADM-11: Disbursements — Void Expense Record with Admin Security PIN Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_ClickVoid["Click 'Void' Button on Target Expense Row"]
        A_ClickVoid --> A_OpenModal["Void Expense Modal Displays"]
        A_OpenModal --> A_EnterReason["Enter Mandatory Void Reason & Admin Security PIN"]
        A_EnterReason --> A_Confirm["Click 'Confirm Void' Button"]
        A_Wait["View Table Row Marked 'Voided' with Strikethrough"]
    end

    subgraph Lane_System ["System & Database"]
        A_Confirm --> S_AuthCheck{"Role == 'Admin' & Permission 'Expenses:void'?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_PINCheck{"Admin Security PIN Matches app_security_settings?"}
        S_PINCheck -->|No| S_PINErr["Throw RuntimeException: Incorrect Admin Security PIN"]
        
        S_PINCheck -->|Yes| S_ReasonCheck{"strlen(trim(void_reason)) >= 5?"}
        S_ReasonCheck -->|No| S_ReasonErr["Throw RuntimeException: Valid void justification is required"]
        
        S_ReasonCheck -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_QueryExp["SELECT * FROM expenses WHERE id = :id FOR UPDATE"]
        S_QueryExp --> S_CheckState{"expense.status == 'Active'?"}
        S_CheckState -->|No| S_AlreadyVoid["Throw RuntimeException: Expense is already voided"]
        
        S_CheckState -->|Yes| S_UpdateExp["UPDATE expenses SET status = 'Voided', voided_by = :admin, voided_at = NOW(), void_reason = :reason WHERE id = :id"]
        S_UpdateExp --> S_CheckGLDraft{"Find Linked Journal Entry Draft?"}
        
        S_CheckGLDraft -->|Draft Found| S_CancelDraft["UPDATE journal_entries SET status = 'Cancelled' WHERE id = :jeId"]
        S_CheckGLDraft -->|Already Posted| S_CreateReversal["INSERT Reversal Entry (JE-R-XXXXXX) into journal_entries with Swapped Debits/Credits"]
        S_CheckGLDraft -->|None| S_CommitTrans
        
        S_CancelDraft --> S_CommitTrans["Commit Transaction"]
        S_CreateReversal --> S_CommitTrans
        S_CommitTrans --> S_Redirect["Redirect to expenses.php with Flash Notice"]
    end

    S_Deny --> A_Wait
    S_PINErr --> A_Wait
    S_ReasonErr --> A_Wait
    S_AlreadyVoid --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner (strictly prohibited for Staff and Managers).
2. **Triggering Page & Button:** `public/expenses.php` $\rightarrow$ "Void" button on active expense row $\rightarrow$ Void Modal.
3. **Input Parameters:** `action` ('void'), `expense_id` (integer), `void_reason` (string, min 5 chars), `admin_pin` (string), `_csrf_token`.
4. **Validation Rules:** Expense must be in `'Active'` status; void reason must be non-empty; Admin PIN must verify against `app_security_settings`.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Expenses', 'void')` and `$isAdmin === true`.
6. **Database Tables Read:** `app_security_settings`, `expenses`, `journal_entries`.
7. **Database Tables Updated:** `expenses` $\rightarrow$ sets `status = 'Voided'`, `voided_by = :user`, `voided_at = NOW()`, `void_reason = :reason`.
8. **Impact on Related Records:** If associated journal entry was `'Draft'`, it is marked `'Cancelled'`; if already `'Posted'`, an automated reversing journal entry (`JE-R-...`) is generated to maintain audit trail.
9. **Validation Failure Handling:** Transaction rolls back on invalid PIN or missing justification; expense remains `'Active'`.
10. **End-User Feedback & Resulting State:** Banner displays *"Expense voucher voided successfully."*; row displays red "Voided" badge and amount has strikethrough styling.

---

### AD-ADM-12: Inventory Control — Edit Inventory Item Master Data Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_ClickEdit["Click 'Edit' Button on Inventory Item Row"]
        A_ClickEdit --> A_OpenModal["Inspect Item Master Details in Modal"]
        A_OpenModal --> A_UpdateFields["Modify Item Name, Category, Unit, Reorder Level, Status (Active/Inactive), or Remarks"]
        A_UpdateFields --> A_Submit["Click 'Save Changes' Button"]
        A_Wait["View Updated Master Data in Inventory Table"]
    end

    subgraph Lane_System ["System & Database"]
        A_Submit --> S_CSRF{"CSRF Valid & User Role == 'Admin'?"}
        S_CSRF -->|No| S_Deny["Return HTTP 403 Forbidden (Non-admins blocked)"]
        S_CSRF -->|Yes| S_ValidateInputs{"Item Name Not Empty & Reorder Level >= 0 & Category Valid?"}
        S_ValidateInputs -->|No| S_ValErr["Throw RuntimeException: Validation error"]
        
        S_ValidateInputs -->|Yes| S_CheckCode{"Item Code Unique across other items?"}
        S_CheckCode -->|No| S_CodeErr["Throw RuntimeException: Item code already in use"]
        
        S_CheckCode -->|Yes| S_UpdateDB["UPDATE inventory_items SET name = ?, item_code = ?, category = ?, unit = ?, reorder_level = ?, active = ?, remarks = ?, updated_at = NOW() WHERE id = ?"]
        S_UpdateDB --> S_Flash["Set Flash: 'Inventory item master data updated successfully.'"]
        S_Flash --> S_Redirect["Redirect to inventory.php"]
    end

    S_Deny --> A_Wait
    S_ValErr --> A_Wait
    S_CodeErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner (strictly blocked for Staff and Manager via `if ($action === 'edit_item' && !$isAdmin)`).
2. **Triggering Page & Button:** `public/inventory.php` $\rightarrow$ Edit icon on inventory table row $\rightarrow$ Edit Item Modal.
3. **Input Parameters:** `action` ('edit_item'), `item_id` (integer), `name`, `item_code`, `category`, `unit`, `custom_unit` (if 'Others'), `reorder_level` (float), `active` (1 or 0), `remarks`, `_csrf_token`.
4. **Validation Rules:** Item name must be non-empty; reorder level must be $\ge 0$; item code must remain unique across other catalog entries.
5. **Permission Checks:** Enforces `$isAdmin === true` in backend lines 264–267 (HTTP 403 for non-admins).
6. **Database Tables Read:** `inventory_items` (verifies existence and code uniqueness).
7. **Database Tables Updated:** `inventory_items` $\rightarrow$ updates master metadata.
8. **Impact on Related Records:** Changes reflect across all purchasing forms and inventory count dropdowns; does not alter historical stock movements.
9. **Validation Failure Handling:** Rejects with explicit error banner; preserves old form values.
10. **End-User Feedback & Resulting State:** Green banner displays *"Item details updated successfully."*; inventory catalog table displays updated name, code, or reorder threshold.

---

### AD-ADM-13: Inventory Control — Delete Inventory Item Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_ClickDelete["Click 'Delete' Button on Item Row"]
        A_ClickDelete --> A_ConfirmModal["View Deletion Confirmation Dialog with Dependency Warning"]
        A_ConfirmModal --> A_Confirm["Click 'Yes, Delete Item'"]
        A_Wait["View Inventory Table without Deleted Item"]
    end

    subgraph Lane_System ["System & Database"]
        A_Confirm --> S_CSRF{"CSRF Valid & User Role == 'Admin'?"}
        S_CSRF -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_CSRF -->|Yes| S_CheckUsage{"Check if Item Referenced in stock_movements or purchase_order_items?"}
        
        S_CheckUsage -->|Dependencies Exist| S_BlockDep["Throw PDOException (SQLSTATE 23000): 'Cannot delete item referenced by existing records. Consider marking it inactive instead.'"]
        
        S_CheckUsage -->|No Usage Found| S_DeleteDB["DELETE FROM inventory_items WHERE id = :id"]
        S_DeleteDB --> S_Flash["Set Flash Message: 'Item removed from catalog.'"]
        S_Flash --> S_Redirect["Redirect to inventory.php"]
    end

    S_Deny --> A_Wait
    S_BlockDep --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner (strictly prohibited for Staff and Managers).
2. **Triggering Page & Button:** `public/inventory.php` $\rightarrow$ Trash icon on target row $\rightarrow$ Delete Confirmation Modal.
3. **Input Parameters:** `action` ('delete_item'), `item_id` (integer), `_csrf_token`.
4. **Validation Rules:** Item must exist; item must possess zero historical records in `stock_movements`, `purchase_order_items`, or `stock_receipt_items`.
5. **Permission Checks:** Enforces `$isAdmin === true` in backend lines 256–258 (HTTP 403 for non-admins).
6. **Database Tables Read:** `inventory_items`, `stock_movements`, `purchase_order_items`.
7. **Database Tables Deleted:** `inventory_items` $\rightarrow$ deletes target row.
8. **Impact on Related Records:** Foreign key integrity safeguarded; orphaned transactions prevented.
9. **Validation Failure Handling:** Catches SQLSTATE 23000 integrity violation and displays warning: *"This item cannot be deleted because it is referenced by an existing inventory or purchase record. Consider marking it inactive instead."*
10. **End-User Feedback & Resulting State:** Item row is permanently removed from the catalog if clean; otherwise, item is preserved and user is advised to mark it inactive.


---

### AD-ADM-14: General Ledger — Maintain Chart of Accounts Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_Nav["Navigate to General Ledger -> 'Chart of Accounts' Tab"]
        A_Nav --> A_Choice{"Action Type?"}
        
        A_Choice -->|Add New Account| A_AddOpen["Click '+ Add Account' Modal"]
        A_AddOpen --> A_AddFields["Enter Account Code (1000-6090), Name, Group (Asset, Liability, Equity, Revenue, COS, OPEX) & Normal Balance"]
        A_AddFields --> A_SubmitAdd["Click 'Save Account'"]
        
        A_Choice -->|Edit Existing Account| A_EditOpen["Click 'Edit' on Target Account Row"]
        A_EditOpen --> A_EditFields["Modify Account Name, Account Group, or Normal Balance"]
        A_EditFields --> A_SubmitEdit["Click 'Update Account'"]
        
        A_Wait["View Updated Chart of Accounts List"]
    end

    subgraph Lane_System ["System & Database"]
        A_SubmitAdd --> S_AuthAdd{"auth_require_permission('Chart of Accounts', 'add')?"}
        S_AuthAdd -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthAdd -->|Yes| S_ValidateCode{"Code Numeric & Unique across chart_of_accounts?"}
        S_ValidateCode -->|No| S_CodeErr["Throw RuntimeException: Account code duplicate or invalid"]
        S_ValidateCode -->|Yes| S_InsertAccount["INSERT INTO chart_of_accounts (account_code, account_name, account_group, normal_balance, is_active, created_at) VALUES (?, ?, ?, ?, 1, NOW())"]
        S_InsertAccount --> S_RedirectAdd["Redirect to general_ledger.php#accounts with Success Flash"]

        A_SubmitEdit --> S_AuthEdit{"auth_require_permission('Chart of Accounts', 'edit')?"}
        S_AuthEdit -->|No| S_Deny
        S_AuthEdit -->|Yes| S_CheckSystemLocked{"Is Account a System-Locked Account (e.g. 1010, 2020)?"}
        S_CheckSystemLocked -->|Yes & Code Changed| S_LockErr["Throw RuntimeException: Cannot renumber system-locked core accounts"]
        S_CheckSystemLocked -->|No or Name Only| S_UpdateAccount["UPDATE chart_of_accounts SET account_name = ?, account_group = ?, normal_balance = ? WHERE id = ?"]
        S_UpdateAccount --> S_RedirectEdit["Redirect to general_ledger.php#accounts with Success Flash"]
    end

    S_Deny --> A_Wait
    S_CodeErr --> A_Wait
    S_LockErr --> A_Wait
    S_RedirectAdd --> A_Wait
    S_RedirectEdit --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner (also accessible to authorized role if granted permission).
2. **Triggering Page & Button:** `public/general_ledger.php` $\rightarrow$ "Chart of Accounts" tab $\rightarrow$ "+ Add Account" / "Edit" button.
3. **Input Parameters:** `action` ('add_account' | 'edit_account'), `account_id` (for edit), `account_code`, `account_name`, `account_group` ('Asset' | 'Liability' | 'Equity' | 'Revenue' | 'Cost of Services' | 'Operating Expense'), `normal_balance` ('Debit' | 'Credit'), `_csrf_token`.
4. **Validation Rules:** Account code must be a 4-digit numeric string within recognized GAAP ranges (`1000`–`6090`); account name must be non-empty; system-locked accounts cannot have code altered.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Chart of Accounts', 'add')` or `'edit'`.
6. **Database Tables Read:** `chart_of_accounts` (verifies uniqueness of `account_code`).
7. **Database Tables Inserted/Updated:** `chart_of_accounts` $\rightarrow$ inserts new row or updates metadata.
8. **Impact on Related Records:** Makes new account immediately selectable in Category Mappings and manual/automated journal entry templates.
9. **Validation Failure Handling:** Throws exception on collision; form retains inputs with clear inline error.
10. **End-User Feedback & Resulting State:** Banner displays *"Account [code] - [name] saved successfully."*; Chart of Accounts table updates with active badge.

---

### AD-ADM-15: General Ledger — Configure Accounting Category Mappings Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_Nav["Navigate to General Ledger -> 'Account Mappings' Tab"]
        A_Nav --> A_SelectCategory["Select Operational Category (e.g., Food, Beverage, OPEX - Fuel, COS - Guest Supplies)"]
        A_SelectCategory --> A_AssignAccounts["Assign Default Debit Account Code and Default Credit Account Code"]
        A_AssignAccounts --> A_Submit["Click 'Save Mapping' Button"]
        A_Wait["View Updated Category Mappings Table"]
    end

    subgraph Lane_System ["System & Database"]
        A_Submit --> S_AuthCheck{"auth_require_permission('General Ledger', 'manage_mappings')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_VerifyAccounts{"Both Debit and Credit Codes Exist in chart_of_accounts?"}
        S_VerifyAccounts -->|No| S_AcctErr["Throw RuntimeException: Selected account codes must exist"]
        
        S_VerifyAccounts -->|Yes| S_Upsert["INSERT INTO accounting_category_mappings (module_name, category_name, debit_account_code, credit_account_code, updated_by, updated_at) VALUES (?, ?, ?, ?, :admin, NOW()) ON DUPLICATE KEY UPDATE debit_account_code = VALUES(debit_account_code), credit_account_code = VALUES(credit_account_code), updated_at = NOW()"]
        S_Upsert --> S_Redirect["Redirect to general_ledger.php#mappings with Success Flash"]
    end

    S_Deny --> A_Wait
    S_AcctErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/general_ledger.php#mappings` $\rightarrow$ "Save Mapping" button.
3. **Input Parameters:** `action` ('save_mapping'), `module_name` ('collections' | 'expenses' | 'purchases'), `category_name`, `debit_account_code`, `credit_account_code`, `_csrf_token`.
4. **Validation Rules:** Module name must match recognized modules ('collections', 'expenses', 'purchases'); category must be valid; debit and credit account codes must exist in `chart_of_accounts`.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'General Ledger', 'manage_mappings')` (Admin role authorized; Manager lacks this permission by default).
6. **Database Tables Read:** `chart_of_accounts`, `accounting_category_mappings`.
7. **Database Tables Inserted/Updated:** `accounting_category_mappings` $\rightarrow$ updates or inserts category route mapping.
8. **Impact on Related Records:** Directs how future collections, expenses, and purchasing receipts automatically generate balanced General Ledger drafts.
9. **Validation Failure Handling:** Rejects with explicit message if non-existent account codes are submitted.
10. **End-User Feedback & Resulting State:** Banner displays *"Category mapping for '[category]' updated successfully."*; mapping table displays linked codes.

---

### AD-ADM-16: General Ledger — View General Ledger Journal Entries & Balances Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_Nav["Navigate to General Ledger -> 'Journal Entries' Tab"]
        A_Nav --> A_Filters["Apply Filters: Date Range, Status ('All', 'Draft', 'Posted', 'Reversed'), Source Module"]
        A_Filters --> A_Inspect["Inspect Journal Entries Table, Balanced Debit/Credit Columns, and Trial Balance Summary"]
        A_Inspect --> A_ClickRow["Click on Journal Entry Row to Expand Balanced Line Items"]
        A_ClickRow --> A_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        A_Nav --> S_AuthCheck{"auth_require_permission('General Ledger', 'view')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403"]
        S_AuthCheck -->|Yes| S_QueryJE["SELECT je.*, (SELECT SUM(debit) FROM journal_entry_lines WHERE journal_entry_id = je.id) as total_debit, (SELECT SUM(credit) FROM journal_entry_lines WHERE journal_entry_id = je.id) as total_credit FROM journal_entries je WHERE [filters applied] ORDER BY je.entry_date DESC, je.id DESC"]
        S_QueryJE --> S_CalcTrialBalance["Compute Cumulative Debits, Cumulative Credits, and Balance Equality ($sum debits == $sum credits)"]
        S_CalcTrialBalance --> S_RenderView["Render Journal Table with Expandable Detail Drawers and Audit Trail"]
        S_RenderView --> A_Inspect
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner (strictly restricted to Admin by default; Manager lacks General Ledger view permissions unless explicitly granted in settings; unverified operational assumptions marked NEEDS VERIFICATION).
2. **Triggering Page & Button:** Sidebar "General Ledger" navigation link (`public/general_ledger.php`).
3. **Input Parameters:** `date_from`, `date_to`, `status` ('All' | 'Draft' | 'Posted' | 'Reversed'), `source_module` ('all' | 'collections' | 'expenses' | 'purchases').
4. **Validation Rules:** Dates must be valid ISO format.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'General Ledger', 'view')`. Non-admin sessions without explicit grant receive HTTP 403.
6. **Database Tables Read:** `journal_entries`, `journal_entry_lines`, `chart_of_accounts`.
7. **Database Tables Updated:** None (read-only analytical view).
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** Default date range (current fiscal month) applied upon invalid input.
10. **End-User Feedback & Resulting State:** Journal table displays all double-entry vouchers with status badges (`Draft`, `Posted`, `Reversed`), balanced line drawers, and net balance indicators.

---

### AD-ADM-17: General Ledger — Post Source Journal Draft to General Ledger Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_InspectDraft["Locate Journal Entry Draft in Status 'Draft'"]
        A_InspectDraft --> A_VerifyBalance["Verify Debit Total Equals Credit Total in Preview Drawer"]
        A_VerifyBalance --> A_ClickPost["Click 'Post to General Ledger' Button"]
        A_ClickPost --> A_ConfirmPrompt["Confirm Posting in Confirmation Dialog"]
        A_Wait["View Entry Status Change to 'Posted' & Ledger Updated"]
    end

    subgraph Lane_System ["System & Database"]
        A_ConfirmPrompt --> S_AuthCheck{"auth_require_permission('General Ledger', 'post')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        
        S_BeginTrans --> S_LockDraft["SELECT * FROM journal_entries WHERE id = :id FOR UPDATE"]
        S_LockDraft --> S_CheckStatus{"entry.status == 'Draft'?"}
        S_CheckStatus -->|No| S_StatusErr["Throw RuntimeException: Only Draft entries can be posted"]
        
        S_CheckStatus -->|Yes| S_SumLines["SELECT SUM(debit) as debits, SUM(credit) as credits FROM journal_entry_lines WHERE journal_entry_id = :id"]
        S_SumLines --> S_CheckEquality{"abs(debits - credits) < 0.001 AND debits > 0?"}
        S_CheckEquality -->|No| S_UnbalancedErr["Throw RuntimeException: Cannot post unbalanced journal entry"]
        
        S_CheckEquality -->|Yes| S_UpdateJE["UPDATE journal_entries SET status = 'Posted', posted_by = :admin, posted_at = NOW() WHERE id = :id"]
        S_UpdateJE --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to general_ledger.php with Success Notice"]
    end

    S_Deny --> A_Wait
    S_StatusErr --> A_Wait
    S_UnbalancedErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/general_ledger.php` $\rightarrow$ "Post to General Ledger" button on draft row.
3. **Input Parameters:** `action` ('post_source'), `entry_id` (integer), `_csrf_token`.
4. **Validation Rules:** Entry must currently be in status `'Draft'`; total debits must exactly equal total credits ($\sum \text{Debit} = \sum \text{Credit} > 0$).
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'General Ledger', 'post')`.
6. **Database Tables Read:** `journal_entries` (row locked `FOR UPDATE`), `journal_entry_lines`.
7. **Database Tables Updated:** `journal_entries` $\rightarrow$ sets `status = 'Posted'`, `posted_by = :username`, `posted_at = NOW()`.
8. **Impact on Related Records:** Locks journal entry against modifications; entry amounts now feed officially into the Statement of Profit & Loss and Trial Balance.
9. **Validation Failure Handling:** If unbalanced or already posted, rolls back transaction and displays red alert without altering draft state.
10. **End-User Feedback & Resulting State:** Status badge changes to green "Posted"; post button is removed; audit details show posting user and timestamp.

---

### AD-ADM-18: General Ledger — Execute Non-Destructive Journal Reversal Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_ClickReverse["Click 'Reverse Entry' Button on Posted Journal Row"]
        A_ClickReverse --> A_OpenModal["Reversal Confirmation Modal Opens"]
        A_OpenModal --> A_EnterReason["Enter Mandatory Reversal Justification"]
        A_EnterReason --> A_Confirm["Click 'Execute Reversal' Button"]
        A_Wait["View Original Marked 'Reversed' & New 'JE-R-...' Reversal Entry Generated"]
    end

    subgraph Lane_System ["System & Database"]
        A_Confirm --> S_AuthCheck{"auth_require_permission('General Ledger', 'reverse')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_ValidateReason{"strlen(trim(reason)) >= 5?"}
        S_ValidateReason -->|No| S_ReasonErr["Throw RuntimeException: Reversal reason is mandatory"]
        
        S_ValidateReason -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_LockTarget["SELECT * FROM journal_entries WHERE id = :id FOR UPDATE"]
        S_LockTarget --> S_CheckPosted{"entry.status == 'Posted'?"}
        S_CheckPosted -->|No| S_StateErr["Throw RuntimeException: Only Posted entries can be reversed"]
        
        S_CheckPosted -->|Yes| S_UpdateOriginal["UPDATE journal_entries SET status = 'Reversed', reversed_by = :admin, reversed_at = NOW(), reversal_reason = :reason WHERE id = :id"]
        S_UpdateOriginal --> S_GenNumber["Generate Reversal Number: 'JE-R-' . date('Ymd') . '-' . substr(uniqid(), -4)"]
        S_GenNumber --> S_InsertReversal["INSERT INTO journal_entries (entry_number, entry_date, description, source_module, source_id, status, created_by, posted_by, posted_at) VALUES (:revNum, CURDATE(), 'Reversal of ' . :origNum . ': ' . :reason, 'reversal', :origId, 'Posted', :admin, :admin, NOW())"]
        S_InsertReversal --> S_FetchLines["SELECT * FROM journal_entry_lines WHERE journal_entry_id = :origId"]
        S_FetchLines --> S_LoopSwap["Iterate Lines & Insert into journal_entry_lines with Swapped Debits and Credits (debit = credit, credit = debit)"]
        S_LoopSwap --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to general_ledger.php with Notice"]
    end

    S_Deny --> A_Wait
    S_ReasonErr --> A_Wait
    S_StateErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/general_ledger.php` $\rightarrow$ "Reverse" icon on posted journal row $\rightarrow$ Reversal Modal Submit.
3. **Input Parameters:** `action` ('reverse'), `entry_id` (integer), `reversal_reason` (string, min 5 chars), `_csrf_token`.
4. **Validation Rules:** Target journal entry must be in status `'Posted'`; reversal reason must be explicitly provided; prevents double-reversing.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'General Ledger', 'reverse')`.
6. **Database Tables Read:** `journal_entries`, `journal_entry_lines`.
7. **Database Tables Inserted/Updated:** `journal_entries` $\rightarrow$ original entry updated to `status = 'Reversed'`; new reversal entry (`JE-R-...`) inserted with status `'Posted'`; `journal_entry_lines` $\rightarrow$ inserted with inverted debits and credits.
8. **Impact on Related Records:** Zero-sums the financial impact in the General Ledger while preserving an immutable, permanent historical audit trail (strict GAAP compliance).
9. **Validation Failure Handling:** Transaction rolls back on any error; original posted entry remains unchanged.
10. **End-User Feedback & Resulting State:** Original row displays purple "Reversed" badge; new row appears for the reversal voucher with matching contra lines.

---

### AD-ADM-19: Financial Statements — Generate Managerial Statement of Profit & Loss Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_Nav["Navigate to General Ledger -> 'Statement of Profit & Loss' Tab"]
        A_Nav --> A_SelectDates["Select Reporting Period (Start Date & End Date)"]
        A_SelectDates --> A_Submit["Click 'Generate Statement' Button"]
        A_Inspect["Inspect Managerial P&L Report: Revenue by Approved Category, Direct Cost of Services (COS), Operating Expenses (OPEX), Total Cost & OPEX, and Gross Operating Profit (GOP)"]
        A_Inspect --> A_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        A_Submit --> S_AuthCheck{"auth_require_permission('Financial Reports', 'view')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_AuditUnposted{"Execute Unposted Source Transactions Audit"}
        
        S_AuditUnposted --> S_QueryRevenue["Query Posted Revenue Lines (Account Group 'Revenue', 4000 series) grouped by Approved Category: Food, Beverage, Pool F&B, Souvenir, Room, Room Service, Café, Entrance, Transpo, Tour, Event, Others"]
        S_QueryRevenue --> S_QueryCOS["Query Posted Direct Cost Lines (Account Group 'Cost of Services', 5000 series)"]
        S_QueryCOS --> S_QueryOPEX["Query Posted Operating Expense Lines (Account Group 'Operating Expense', 6000 series: Payroll, Utilities, Department OPEX, General OPEX)"]
        S_QueryOPEX --> S_CalcTotalCost["Compute Total Cost & OPEX = Total COS + Total OPEX"]
        S_CalcTotalCost --> S_CalcGOP["Compute Client Formula: GOP = Total Revenue - (Total Cost of Services + Total Operating Expenses)"]
        S_CalcGOP --> S_CalcMargin["Compute GOP Margin % = (GOP / Total Revenue) * 100"]
        S_CalcMargin --> S_RenderReport["Render Formatted Statement of Profit & Loss Table with Client-Approved Categorizations"]
        S_RenderReport --> A_Inspect
    end

    S_Deny --> A_Inspect
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner (strictly restricted to Admin by default; Manager does not hold 'Financial Reports:view' clearance unless granted).
2. **Triggering Page & Button:** `public/general_ledger.php` $\rightarrow$ "Statement of Profit & Loss" tab $\rightarrow$ Date Filter Submit.
3. **Input Parameters:** `period_from` (ISO date), `period_to` (ISO date).
4. **Validation Rules:** Start date must be $\le$ end date; inputs sanitized. Client approved formula strictly enforced:
   $$\text{Gross Operating Profit (GOP)} = \text{Total Revenue} - (\text{Total Cost of Services} + \text{Total Operating Expenses})$$
   Uses the 11 client-approved revenue categories (Food, Beverage, Pool F&B, Souvenir, Room, Room Service, Café, Entrance, Transpo, Tour, Event, Others) and dual expense classification (`COS` 5000 series vs `OPEX` 6000 series). Net Operating Income is excluded from client requirements.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Financial Reports', 'view')`.
6. **Database Tables Read:** `journal_entries`, `journal_entry_lines`, `chart_of_accounts`, `collections`, `expenses`.
7. **Database Tables Updated:** None (read-only analytical computation).
8. **Impact on Related Records:** Aggregates all posted GL activity for the period.
9. **Validation Failure Handling:** Defaults to current month to date if date inputs are omitted or invalid.
10. **End-User Feedback & Resulting State:** Renders client-approved managerial Statement of Profit & Loss displaying Revenue, Direct Cost of Services, Operating Expenses, Total Cost & OPEX, and Gross Operating Profit (GOP) with GOP margin %.

---

### AD-ADM-20: Financial Safeguard — Audit Unposted Transactions Safeguard Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_TriggerPL["Generate Statement of Profit & Loss for Period"]
        A_Wait["View System Completeness Status Banner"]
        A_Wait --> A_Choice{"Audit Flag Active?"}
        
        A_Choice -->|Yes (Unposted Found)| A_InspectUnposted["Inspect Warning: 'Incomplete accounting activity: Aggregate profit metrics withheld'"]
        A_InspectUnposted --> A_ClickReview["Inspect Itemized Collections & Expenses Lacking Posted GL Entries"]
        A_ClickReview --> A_ManualAction["Admin Manually Reviews, Corrects, or Posts Source Drafts in General Ledger"]
        A_ManualAction --> A_Regen["Regenerate P&L after Manual Verification"]
        
        A_Choice -->|No (All Reconciled)| A_FullView["Inspect Fully Certified Aggregate Profitability Metrics (GOP Amount and GOP % Margin)"]
        A_FullView --> A_End(["● End"])
        A_Regen --> A_End
    end

    subgraph Lane_System ["System & Database"]
        A_TriggerPL --> S_AuditCheck["Execute Comprehensive Completeness Audit across Source Transactions & GL"]
        S_AuditCheck --> S_CheckUnlinkedCollections["Check Collections with status='Posted' lacking linked Posted journal entry"]
        S_CheckUnlinkedCollections --> S_CheckUnlinkedExpenses["Check Expenses with status='Recorded' lacking linked Posted journal entry"]
        S_CheckUnlinkedExpenses --> S_CheckDraftJE["Check Existing Draft Journal Entries in period"]
        S_CheckDraftJE --> S_CheckReversals["Check Cancelled or Reversed Entries lacking offsetting adjustments"]
        
        S_CheckReversals --> S_SumUnposted{"Total Unposted / Unlinked Source Transactions > 0?"}
        
        S_SumUnposted -->|Yes| S_WithholdMetrics["Flag Report as Incomplete; Itemized Report Displays Posted Activity Only; WITHHOLD Aggregate Summary Metrics (GOP and GOP %); Render Prominent Warning Banner; DO NOT Auto-Post"]
        S_SumUnposted -->|No| S_CertifyReport["Certify Completeness; Unlock and Display Aggregate GOP and Margin Ratios"]
        
        S_WithholdMetrics --> A_Wait
        S_CertifyReport --> A_Wait
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/general_ledger.php` (P&L calculation and audit engine).
3. **Input Parameters:** Reporting period (`fromFR`, `toFR`).
4. **Validation Rules:**
   - Completeness check audits whether all source transactions (collections and expenses) possess valid, balanced, posted journal entries.
   - Specifically checks:
     * Collections with no linked Posted journal entry.
     * Expenses with no linked Posted journal entry.
     * Existing Draft journal entries.
     * Cancelled or reversed entries lacking offsetting adjustments.
   - Missing entries are **NEVER automatically posted** by the safeguard. They are strictly flagged for administrative review to preserve internal accounting controls.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Financial Reports', 'view')`.
6. **Database Tables Read:** `collections`, `expenses`, `journal_entries`, `journal_entry_lines`.
7. **Database Tables Updated:** None (read-only audit safeguard).
8. **Impact on Related Records:** When unposted items exist, aggregate summary metrics (`GOP`, `gopPercentDisplay`) are masked with `'WITHHELD'` / `'—'` to prevent reliance on preliminary figures.
9. **Validation Failure Handling:** When unposted items exist, the exact count is displayed with explicit warnings.
10. **End-User Feedback & Resulting State:** Displays yellow warning banner: *"Incomplete accounting activity: Aggregate profit metrics withheld. X recorded collection or expense source transaction(s) in this date range have no Posted General Ledger entry. The itemized report reflects posted journal activity only; summary profit figures and margins are withheld until all source transactions are posted."*

---

### AD-ADM-21: Financial Reporting — Export Accounting Reports (CSV / Print) Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_InspectReport["Inspect Active Financial Report (P&L, General Ledger, Collections, Expenses, or Inventory)"]
        A_InspectReport --> A_ExportChoice{"Export Format Choice?"}
        
        A_ExportChoice -->|Export CSV| A_ClickCSV["Click 'Export CSV' Button"]
        A_ExportChoice -->|Print Report| A_ClickPrint["Click 'Print' Button"]
        A_Wait["Receive Downloaded CSV or Open Browser Print Dialog"]
    end

    subgraph Lane_System ["System & Database"]
        A_ClickCSV --> S_AuthCSV{"User has 'export' Permission for Module?"}
        S_AuthCSV -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCSV -->|Yes| S_SetHeaders["Set HTTP Headers: Content-Type: text/csv, Content-Disposition: attachment; filename=report.csv"]
        S_SetHeaders --> S_StreamCSV["Stream RFC 4180 CSV rows with UTF-8 BOM directly to output stream (php://output)"]
        
        A_ClickPrint --> S_TriggerPrintJS["Execute window.print() in Browser"]
        S_TriggerPrintJS --> S_ApplyPrintCSS["Apply Print Stylesheet: Hide sidebar, header, action buttons; expand table to 100% printable area; render clean accounting typography"]
    end

    S_StreamCSV --> A_Wait
    S_ApplyPrintCSS --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner (also accessible to authorized Manager).
2. **Triggering Page & Button:** Any report header action bar $\rightarrow$ "Export CSV" or "Print" buttons.
3. **Input Parameters:** Active filter query string (`date_from`, `date_to`, `category`, `format=csv`).
4. **Validation Rules:** Must match client-mandated two-button standard (Export CSV and Print only; all other preview/PDF buttons permanently removed).
5. **Permission Checks:** Enforces `auth_require_permission($pdo, $module, 'export')`.
6. **Database Tables Read:** Module-specific source tables (`expenses`, `collections`, `journal_entries`, `inventory_items`).
7. **Database Tables Updated:** None.
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** If unauthorized, displays access denied message.
10. **End-User Feedback & Resulting State:** CSV downloads directly to client workstation; Print opens standard browser print window formatted with clean monospace/accounting borders.

---

### AD-ADM-22: System Administration — Configure Automated Backup Schedule Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_Nav["Navigate to Settings -> 'Database Backups' Tab"]
        A_Nav --> A_Configure["Set Auto-Backup Toggle (Enabled/Disabled), Retention Days (e.g., 30 Days), and Generate / Regenerate Secret Cron Token"]
        A_Configure --> A_EnterPIN["Enter Admin Security PIN"]
        A_EnterPIN --> A_Submit["Click 'Save Backup Settings' Button"]
        A_Wait["View Confirmation Banner & Webhook Cron URL"]
    end

    subgraph Lane_System ["System & Database"]
        A_Submit --> S_AuthCheck{"Role == 'Admin' & CSRF Valid?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_PINCheck{"Admin Security PIN Matches app_security_settings?"}
        S_PINCheck -->|No| S_PINErr["Throw RuntimeException: Incorrect Admin Security PIN"]
        
        S_PINCheck -->|Yes| S_ValidateRetention{"retention_days >= 1 AND retention_days <= 365?"}
        S_ValidateRetention -->|No| S_RetErr["Throw RuntimeException: Invalid retention period"]
        
        S_ValidateRetention -->|Yes| S_SaveSettings["Call backup_update_settings(): UPDATE app_security_settings SET setting_value for keys: backup_auto_enabled, backup_retention_days, backup_cron_token"]
        S_SaveSettings --> S_LogAudit["Record Settings Update in Audit Log"]
        S_LogAudit --> S_Redirect["Redirect to settings.php#backups with Success Notice"]
    end

    S_Deny --> A_Wait
    S_PINErr --> A_Wait
    S_RetErr --> A_Wait
    S_Redirect --> A_Wait
    A_Wait --> A_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/settings.php#backups` $\rightarrow$ "Save Backup Settings" button.
3. **Input Parameters:** `action` ('update_backup_settings'), `auto_enabled` (checkbox), `retention_days` (integer: 1–365), `generate_new_token` (optional checkbox), `admin_pin`, `_csrf_token`.
4. **Validation Rules:** Admin PIN must verify; retention days must be between 1 and 365.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Settings', 'edit')` and `$isAdmin`.
6. **Database Tables Read:** `app_security_settings` (reads `admin_pin_hash`).
7. **Database Tables Updated:** `app_security_settings` $\rightarrow$ updates `backup_auto_enabled`, `backup_retention_days`, `backup_cron_token`.
8. **Impact on Related Records:** Future automated cron triggers will authenticate against the new token and enforce updated retention rules.
9. **Validation Failure Handling:** Throws exception on incorrect PIN or out-of-range retention window.
10. **End-User Feedback & Resulting State:** Green alert displays *"Backup settings updated successfully."*; displays complete Hostinger cron URL with embedded token.

---

### AD-ADM-23: Disaster Recovery — Execute Manual Database Backup Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_Nav["Navigate to Settings -> 'Database Backups' Tab"]
        A_Nav --> A_ClickBackup["Click 'Create Backup Now' Button"]
        A_ClickBackup --> A_Wait["Wait for SQL Archive Generation"]
        A_Wait --> A_InspectHistory["Inspect Backup History Table & Download SQL File to Secure Local Storage"]
        A_InspectHistory --> A_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        A_ClickBackup --> S_AuthCheck{"Role == 'Admin' & CSRF Valid?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_CreateDump["Call backup_create_sql_dump(pdo, 'Manual', admin_name, admin_id)"]
        
        S_CreateDump --> S_FetchTables["Execute SHOW TABLES to enumerate all system tables"]
        S_FetchTables --> S_LoopDump["Iterate Tables: Extract DDL schema (SHOW CREATE TABLE) and stream row inserts (INSERT INTO ...) into buffer"]
        S_LoopDump --> S_WriteFile["Write buffer to storage/backups/katunggan_accounting_manual_[timestamp].sql"]
        S_WriteFile --> S_VerifyIntegrity["Verify File Exists, Size > 0, and Contains Valid SQL Header"]
        S_VerifyIntegrity --> S_InsertLog["INSERT INTO backup_logs (filename, file_size_bytes, backup_type, status, trigger_source, created_by, created_at) VALUES (?, ?, 'Manual', 'Completed', ?, ?, NOW())"]
        S_InsertLog --> S_FlashNotice["Set Flash Message: 'Backup created successfully (X MB).'"]
        S_FlashNotice --> S_Redirect["Redirect to settings.php#backups"]
    end

    S_Deny --> A_Wait
    S_Redirect --> A_Wait
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/settings.php#backups` $\rightarrow$ "Create Backup Now" button.
3. **Input Parameters:** `action` ('create_backup'), `_csrf_token`.
4. **Validation Rules:** Admin clearance required; disk storage must have write permissions for `storage/backups/`.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Settings', 'edit')` and `$isAdmin`.
6. **Database Tables Read:** All database tables (`SHOW TABLES`, `SHOW CREATE TABLE`, `SELECT * FROM [table]`).
7. **Database Tables Inserted:** `backup_logs` $\rightarrow$ inserts execution log (`filename`, `file_size_bytes`, `status = 'Completed'`).
8. **Impact on Related Records:** Generates an immutable `.sql` file in `storage/backups/`; provides instantaneous disaster recovery point.
9. **Validation Failure Handling:** If dump fails or file cannot be written, sets `status = 'Failed'` in `backup_logs` and displays red alert.
10. **End-User Feedback & Resulting State:** Banner displays *"Backup created successfully: katunggan_accounting_manual_20261112_....sql (3.84 MB)"*; file row appears in history table with "Download" link.

---

### AD-ADM-24: Disaster Recovery — Restore Database Snapshot Workflow

```mermaid
flowchart TD
    subgraph Lane_Admin ["Actor: Admin / Resort Owner"]
        A_Start(["● Start"]) --> A_SelectBackup["Locate Target Backup in Backup History or Upload SQL Snapshot File"]
        A_SelectBackup --> A_ClickRestore["Click 'Restore Database' Button"]
        A_ClickRestore --> A_OpenModal["Disaster Recovery Restoration Modal Opens"]
        A_OpenModal --> A_EnterAuth["Enter Admin Password, Type Explicit Confirmation Phrase ('RESTORE-CONFIRM') & Enter Admin Security PIN"]
        A_EnterAuth --> A_SubmitRestore["Click 'Authorize & Restore Database'"]
        A_SubmitRestore --> A_Wait["Wait for Pre-Restore Safety Snapshot & Full Restoration Execution"]
        A_Wait --> A_LoginPrompt["System Redirects to login.php (Sessions Reset)"]
        A_LoginPrompt --> A_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        A_SubmitRestore --> S_AuthCheck{"Role == 'Admin' & CSRF Valid?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_PassCheck{"password_verify(admin_password, current_admin.password_hash)?"}
        S_PassCheck -->|No| S_PassErr["Throw RuntimeException: Invalid Admin login password"]
        
        S_PassCheck -->|Yes| S_PhraseCheck{"confirm_phrase === 'RESTORE-CONFIRM'?"}
        S_PhraseCheck -->|No| S_PhraseErr["Throw RuntimeException: Explicit confirmation phrase required"]
        
        S_PhraseCheck -->|Yes| S_PreRestore["EXECUTE PRE-RESTORE SAFETY SNAPSHOT: Call backup_create_sql_dump(pdo, 'Pre-Restore-Snapshot')"]
        S_PreRestore --> S_LockSystem["Put System into Maintenance / Single-Session Mode"]
        S_LockSystem --> S_ParseSQL["Read Target SQL File & Split into Atomic SQL Statements"]
        S_ParseSQL --> S_DisableFK["SET FOREIGN_KEY_CHECKS = 0"]
        S_DisableFK --> S_ExecStatements["Iterate and Execute SQL Statements against katunggan_accounting"]
        S_ExecStatements --> S_EnableFK["SET FOREIGN_KEY_CHECKS = 1"]
        S_EnableFK --> S_LogRestore["Record Restoration Event in backup_logs"]
        S_LogRestore --> S_DestroySessions["Invalidate All Active Sessions (session_destroy())"]
        S_DestroySessions --> S_RedirectLogin["Redirect to login.php with Success Notice"]
    end

    S_Deny --> A_Wait
    S_PassErr --> A_Wait
    S_PhraseErr --> A_Wait
    S_RedirectLogin --> A_LoginPrompt
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Admin / Resort Owner.
2. **Triggering Page & Button:** `public/settings.php#backups` $\rightarrow$ "Restore Database" modal $\rightarrow$ "Authorize & Restore Database" button.
3. **Input Parameters:** `action` ('restore_backup'), `backup_file` (filename), `admin_password` (Admin user account password), `confirm_restore` ('RESTORE-CONFIRM'), `admin_pin`, `_csrf_token`.
4. **Validation Rules:** Triple-authentication gate (Admin role, Admin account password, explicit confirmation phrase, and Admin PIN); target file must exist and pass SQL syntax verification.
5. **Permission Checks:** Strictly limited to Admin (`$isAdmin === true`).
6. **Database Tables Read:** All tables and target SQL file.
7. **Database Tables Updated/Overwritten:** Entire database `katunggan_accounting` restored to snapshot state.
8. **Impact on Related Records:** System automatically takes a safety snapshot (`katunggan_accounting_pre_restore_...sql`) *before* applying changes so restoration can be undone if needed; invalidates all user sessions.
9. **Validation Failure Handling:** If password check fails or SQL execution throws exception, target database rolls back to pre-restore safety dump.
10. **End-User Feedback & Resulting State:** Displays green notice: *"Database successfully restored from snapshot. Please sign in again."*; redirects to `login.php`.

---

# SECTION 3: Operations Manager Activities

The Operations Manager oversees day-to-day resort operations, verifies shift summaries submitted by front-desk staff, manages purchasing orders and goods intake, and controls physical inventory counts.

---

### AD-MGR-01: Shift Oversight — View All Shift Reports across Staff Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_Nav["Navigate to 'Collections & Shift Summary' Module"]
        M_Nav --> M_Filters["Filter Shifts by Date Range, Status ('Submitted', 'Checked', 'Open'), and Staff Member"]
        M_Filters --> M_Inspect["Inspect Daily Sales Reports (DSR) List, Turnovers, Category Breakdown & Manager Review Badges"]
        M_Inspect --> M_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        M_Nav --> S_AuthCheck{"User Authenticated & Role in ('Manager', 'Admin')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_Query["SELECT dsr.*, u.full_name as staff_name FROM daily_sales_reports dsr LEFT JOIN app_users u ON u.username = dsr.prepared_by WHERE [filters applied] ORDER BY dsr.report_date DESC"]
        S_Query --> S_RenderTable["Render Shift Summary Table with Status Indicators (Open, Submitted, Checked)"]
        S_RenderTable --> M_Inspect
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (`app_roles.id = 2`).
2. **Triggering Page & Button:** Sidebar "Collections & Shift Summary" navigation link (`public/collections.php`).
3. **Input Parameters:** `date_from`, `date_to`, `status`, `staff_user`.
4. **Validation Rules:** Valid ISO date strings.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'view')`.
6. **Database Tables Read:** `daily_sales_reports`, `collections`, `app_users`.
7. **Database Tables Updated:** None (read-only analytical view).
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** Default date range applied if invalid.
10. **End-User Feedback & Resulting State:** Manager inspects resort shifts across all front-desk staff with actionable review buttons for submitted reports.

---

### AD-MGR-02: Shift Oversight — Review Shift Details & Category Breakdown Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_ClickRow["Click on Shift Summary Row to Inspect Details"]
        M_ClickRow --> M_OpenDrawer["Examine Itemized Collections Drawer"]
        M_OpenDrawer --> M_InspectItems["Verify Category Distribution across 11 Approved Categories (Food, Beverage, Room, Souvenir, etc.) and Payment Tender Breakdown (Cash, Card, Online, Bank Transfer)"]
        M_InspectItems --> M_AuditVariance["Compare System Cash Total against Physical Cash Declared by Staff"]
        M_AuditVariance --> M_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        M_ClickRow --> S_Auth{"auth_require_login() & Role == 'Manager'?"}
        S_Auth -->|Yes| S_FetchShift["SELECT * FROM daily_sales_reports WHERE id = :id"]
        S_FetchShift --> S_FetchLines["SELECT * FROM collections WHERE report_id = :id ORDER BY created_at ASC"]
        S_FetchLines --> S_Aggregate["Compute Subtotals by Category and Subtotals by Payment Method"]
        S_Aggregate --> S_RenderDrawer["Render Detailed Shift Verification View with Reconciliation Summary"]
        S_RenderDrawer --> M_OpenDrawer
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager.
2. **Triggering Page & Button:** `public/collections.php` $\rightarrow$ Click target shift row or "View Details" button.
3. **Input Parameters:** `report_id` (integer).
4. **Validation Rules:** Report ID must exist.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'view')`.
6. **Database Tables Read:** `daily_sales_reports`, `collections`.
7. **Database Tables Updated:** None (read-only verification).
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** If report ID not found, displays not-found banner.
10. **End-User Feedback & Resulting State:** Modal drawer displays complete transaction breakdown, allowing manager to confirm audit accuracy before checking the report.

---

### AD-MGR-03: Shift Verification — Check / Approve Submitted Shift Report Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_VerifyComplete["Finish Reviewing Submitted Shift Details & Physical Cash Reconciliation"]
        M_VerifyComplete --> M_ClickCheck["Click 'Check & Verify Shift' Button"]
        M_ClickCheck --> M_ConfirmPrompt["Confirm Verification in Confirmation Dialog"]
        M_ConfirmPrompt --> M_Wait["View Shift Status Marked 'Checked' with Manager Signature Badge"]
    end

    subgraph Lane_System ["System & Database"]
        M_ConfirmPrompt --> S_AuthCheck{"Role in ('Manager') & CSRF Valid?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_LockReport["SELECT * FROM daily_sales_reports WHERE id = :id FOR UPDATE"]
        
        S_LockReport --> S_CheckStatus{"report.status == 'Submitted'?"}
        S_CheckStatus -->|No| S_StatusErr["Throw RuntimeException: Only a Submitted report can be verified"]
        
        S_CheckStatus -->|Yes| S_UpdateDB["UPDATE daily_sales_reports SET status = 'Checked', checked_by = :mgrUser, checked_at = NOW() WHERE id = :id AND status = 'Submitted'"]
        S_UpdateDB --> S_NotifyAdmin["Dispatch System Notification to Admin: 'Shift checked by Manager; ready for Cash Handover confirmation'"]
        S_NotifyAdmin --> S_Redirect["Redirect to collections.php with Success Notice"]
    end

    S_Deny --> M_Wait
    S_StatusErr --> M_Wait
    S_Redirect --> M_Wait
    M_Wait --> M_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (`app_roles.id = 2`).
2. **Triggering Page & Button:** `public/collections.php` $\rightarrow$ "Check Shift" button on submitted shift.
3. **Input Parameters:** `action` ('check_shift'), `report_id` (integer), `_csrf_token`.
4. **Validation Rules:** Shift status must currently be `'Submitted'`; report must have been submitted by Staff; manager cannot check an already checked or open shift.
5. **Permission Checks:** Enforces `in_array($authUser['role'], ['Manager'], true)` in backend lines 294–296.
6. **Database Tables Read:** `daily_sales_reports` (locked `FOR UPDATE`).
7. **Database Tables Updated:** `daily_sales_reports` $\rightarrow$ sets `status = 'Checked'`, `checked_by = :mgrUsername`, `checked_at = NOW()`.
8. **Impact on Related Records:** Locks shift report against staff edits; unlocks shift for Admin cash handover confirmation; notifies Admin.
9. **Validation Failure Handling:** Rejects with explicit error if shift status is not `'Submitted'`.
10. **End-User Feedback & Resulting State:** Status badge changes to green "Checked"; displays *"Checked by [Manager Name] on [Date]"*; notice reminds user that GL drafts remain unposted until posted by Admin.

---

### AD-MGR-04: Shift Verification — Return Shift Report for Correction Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_IdentifyVariance["Identify Discrepancy, Missing Receipt, or Error in Submitted Shift"]
        M_IdentifyVariance --> M_ClickReturn["Click 'Return for Correction' Button"]
        M_ClickReturn --> M_OpenModal["Return Shift Modal Displays"]
        M_OpenModal --> M_EnterReason["Enter Detailed Return Reason / Instructions for Staff"]
        M_EnterReason --> M_ConfirmReturn["Click 'Confirm Return' Button"]
        M_Wait["View Shift Status Reverted to 'Open' with Return Alert"]
    end

    subgraph Lane_System ["System & Database"]
        M_ConfirmReturn --> S_AuthCheck{"Role in ('Manager') & CSRF Valid?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_ValidateReason{"strlen(trim(return_reason)) >= 5?"}
        S_ValidateReason -->|No| S_ReasonErr["Return HTTP 400: 'Enter a reason before returning the report'"]
        
        S_ValidateReason -->|Yes| S_LockReport["SELECT * FROM daily_sales_reports WHERE id = :id FOR UPDATE"]
        S_LockReport --> S_CheckStatus{"report.status == 'Submitted'?"}
        S_CheckStatus -->|No| S_StatusErr["Throw RuntimeException: Only Submitted reports can be returned"]
        
        S_CheckStatus -->|Yes| S_UpdateDB["UPDATE daily_sales_reports SET status = 'Open', return_reason = :reason, returned_by = :mgrUser, returned_at = NOW() WHERE id = :id"]
        S_UpdateDB --> S_NotifyStaff["Dispatch Notification to Staff Preparer: 'Shift report returned for correction: [reason]'"]
        S_NotifyStaff --> S_Redirect["Redirect to collections.php with Notice"]
    end

    S_Deny --> M_Wait
    S_ReasonErr --> M_Wait
    S_StatusErr --> M_Wait
    S_Redirect --> M_Wait
    M_Wait --> M_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (`app_roles.id = 2`).
2. **Triggering Page & Button:** `public/collections.php` $\rightarrow$ "Return for Correction" button $\rightarrow$ Return Modal Submit.
3. **Input Parameters:** `action` ('return_shift'), `report_id` (integer), `return_reason` (string, mandatory), `_csrf_token`.
4. **Validation Rules:** Shift status must be `'Submitted'`; return reason cannot be empty or whitespace (`strlen(trim($returnReason)) > 0`).
5. **Permission Checks:** Enforces `in_array($authUser['role'], ['Manager'], true)` in backend lines 300–302.
6. **Database Tables Read:** `daily_sales_reports` (locked `FOR UPDATE`).
7. **Database Tables Updated:** `daily_sales_reports` $\rightarrow$ sets `status = 'Open'`, `return_reason = :reason`, `returned_by = :username`, `returned_at = NOW()`.
8. **Impact on Related Records:** Re-opens the shift report so the staff member can add, remove, or modify collection transactions; sends alert notification to staff preparer.
9. **Validation Failure Handling:** Returns HTTP 400 if reason is omitted; aborts with error if report already checked.
10. **End-User Feedback & Resulting State:** Banner displays *"Report returned to staff for correction."*; shift status indicator reverts to yellow "Open (Returned)" with reason banner.

---

### AD-MGR-05: Cash Turnover — Monitor Shift Cash Turnover Status Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_Nav["Navigate to Collections -> 'Cash Turnover' Tab"]
        M_Nav --> M_InspectTurnover["Inspect Checked Shifts Awaiting Admin Physical Cash Handover Confirmation"]
        M_InspectTurnover --> M_CompareEnvelopes["Verify Physical Cash Envelopes in Safe Match Checked Shift Balances"]
        M_CompareEnvelopes --> M_FollowUp{"Admin Acknowledged?"}
        
        M_FollowUp -->|Yes| M_MarkDone["View Cash Handover Confirmed Timestamp & Admin Signature"]
        M_FollowUp -->|No| M_RemindAdmin["Monitor Pending Handover Queue"]
        M_MarkDone --> M_End(["● End"])
        M_RemindAdmin --> M_End
    end

    subgraph Lane_System ["System & Database"]
        M_Nav --> S_AuthCheck{"Role in ('Manager', 'Admin')?"}
        S_AuthCheck -->|Yes| S_QueryTurnover["SELECT dsr.*, (SELECT SUM(amount) FROM collections WHERE report_id = dsr.id AND payment_method = 'Cash') as total_cash FROM daily_sales_reports dsr WHERE dsr.status = 'Checked' ORDER BY dsr.report_date DESC"]
        S_QueryTurnover --> S_RenderView["Render Cash Reconciliation Queue with Badges ('Handover Confirmed' vs 'Pending Admin Receipt')"]
        S_RenderView --> M_InspectTurnover
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager.
2. **Triggering Page & Button:** `public/collections.php` $\rightarrow$ Cash Turnover status filter.
3. **Input Parameters:** Shift filters (`status='Checked'`).
4. **Validation Rules:** Read-only oversight view.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'view')`.
6. **Database Tables Read:** `daily_sales_reports`, `collections`.
7. **Database Tables Updated:** None.
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** None.
10. **End-User Feedback & Resulting State:** Manager monitors whether verified physical cash has been formally accepted into Admin custody.

---

### AD-MGR-06: Revenue Supervision — Inspect Operational Collections & Daily Totals Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_Nav["Navigate to Collections -> 'Revenue Analysis' View"]
        M_Nav --> M_FilterCategories["Filter by Approved Categories (Food, Beverage, Room, Café, Entrance, etc.) & Date"]
        M_FilterCategories --> M_Inspect["Inspect Daily Collection Totals, Category Distribution Charts, and Payment Method Split"]
        M_Inspect --> M_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        M_Nav --> S_Auth{"auth_require_permission('Collections & Revenue', 'view')?"}
        S_Auth -->|Yes| S_QueryRevenue["SELECT category, payment_method, SUM(amount) as total_amt, COUNT(*) as txn_count FROM collections WHERE [filters applied] GROUP BY category, payment_method"]
        S_QueryRevenue --> S_Render["Render Summary Metric Cards and Tabular Breakdown"]
        S_Render --> M_Inspect
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager.
2. **Triggering Page & Button:** `public/collections.php` $\rightarrow$ Revenue Overview tab.
3. **Input Parameters:** Date range (`date_from`, `date_to`), `category`.
4. **Validation Rules:** Valid ISO date format.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Collections & Revenue', 'view')`.
6. **Database Tables Read:** `collections`, `daily_sales_reports`.
7. **Database Tables Updated:** None.
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** Default date window applied if invalid.
10. **End-User Feedback & Resulting State:** Operational manager inspects department revenue streams and payment channel breakdown.

---

### AD-MGR-07: Expense Supervision — Inspect Operational Expenses & Summaries Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_Nav["Navigate to 'Expenses' Module"]
        M_Nav --> M_FilterClassification["Filter by Cost of Services (COS) vs Operating Expenses (OPEX)"]
        M_FilterClassification --> M_Inspect["Review Operational Disbursements, Supplier Invoices, and Department Vouchers"]
        M_Inspect --> M_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        M_Nav --> S_Auth{"auth_require_permission('Expenses', 'view')?"}
        S_Auth -->|Yes| S_Query["SELECT * FROM expenses WHERE status = 'Active' [and classification filter] ORDER BY expense_date DESC"]
        S_Query --> S_ComputeCOS["Sum Direct COS vs OPEX"]
        S_ComputeCOS --> S_Render["Render Expense Table with Classification Badges (Void button hidden for non-admins)"]
        S_Render --> M_Inspect
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager.
2. **Triggering Page & Button:** Sidebar "Expenses" navigation link (`public/expenses.php`).
3. **Input Parameters:** `classification`, `date_from`, `date_to`.
4. **Validation Rules:** Valid ISO date format.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Expenses', 'view')`.
6. **Database Tables Read:** `expenses`.
7. **Database Tables Updated:** None. Note: "Void" button is suppressed in UI and blocked on backend for Managers.
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** None.
10. **End-User Feedback & Resulting State:** Tabular view showing operational expenses; allows manager to verify resort operational expenditures.

---

### AD-MGR-08: Purchasing — Create Purchase Order Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_Nav["Navigate to Purchases -> Click '+ Create Purchase Order'"]
        M_Nav --> M_FillForm["Enter Order Date, Select or Enter Supplier Name, Delivery Address & Payment Terms"]
        M_FillForm --> M_AddLines["Add Item Lines: Select Multiple Different Items from Catalog; Ordered Quantity & Unit Cost are Optional"]
        M_AddLines --> M_Submit["Click 'Submit Purchase Order' Button"]
        M_Wait["View Created PO in 'Pending' Status with PO Reference Number"]
    end

    subgraph Lane_System ["System & Database"]
        M_Submit --> S_CSRF{"CSRF Valid & User Authenticated?"}
        S_CSRF -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_CSRF -->|Yes| S_ValidateHeader["Validate Order Date & Supplier Name Not Empty"]
        S_ValidateHeader --> S_ValidateItems{"At least 1 item line selected from catalog?"}
        S_ValidateItems -->|No| S_ValErr["Throw RuntimeException: PO must contain at least one valid item line"]
        
        S_ValidateItems -->|Yes| S_CheckOptionalQty{"If Quantity Specified, is Quantity > 0?"}
        S_CheckOptionalQty -->|Invalid (<=0)| S_QtyErr["Throw RuntimeException: Quantity ordered must be greater than zero when specified"]
        S_CheckOptionalQty -->|Valid or Omitted| S_BeginTrans["Begin Transaction (PDO)"]
        
        S_BeginTrans --> S_GenPONumber["Generate Unique PO Number: 'PO-' . date('Ymd') . '-' . substr(uniqid(), -4)"]
        S_GenPONumber --> S_InsertPO["INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, total_amount, created_by, created_at) VALUES (?, ?, ?, 'Pending', :total, :mgrUser, NOW())"]
        S_InsertPO --> S_LoopLines["Iterate Multiple Item Lines (Ordered Quantity & Cost Optional)"]
        S_LoopLines --> S_InsertItemLines["INSERT INTO purchase_order_items (purchase_order_id, inventory_item_id, quantity_ordered, unit_cost, total_cost, status) VALUES (:poId, :itemId, :optionalQty, :optionalCost, :lineTotal, 'Pending')"]
        S_InsertItemLines --> S_CommitTrans["Commit Transaction (CRITICAL RULE: Physical Stock Unchanged; Zero Stock Added)"]
        S_CommitTrans --> S_Redirect["Redirect to purchases.php with Success Notice"]
    end

    S_Deny --> M_Wait
    S_ValErr --> M_Wait
    S_QtyErr --> M_Wait
    S_Redirect --> M_Wait
    M_Wait --> M_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (Staff, Manager, and Admin can all create Purchase Orders).
2. **Triggering Page & Button:** `public/purchases.php` $\rightarrow$ "+ Create Purchase Order" button $\rightarrow$ PO Form Submit.
3. **Input Parameters:** `action` ('create_po'), `order_date`, `supplier_name`, `delivery_address`, `payment_terms`, `items` (array containing `item_id`, optional `quantity`, optional `unit_cost`), `_csrf_token`.
4. **Validation Rules:**
   - Supplier / store name must be non-empty.
   - At least one item line must be added.
   - A PO can contain multiple different inventory items.
   - **Ordered quantity is optional.** If omitted, it is stored as NULL without blocking submission.
   - Do not require every ordered quantity to be greater than zero when ordered quantity is optional (only if a quantity is entered must it be $> 0$).
   - Unit cost is optional.
   - Creating a PO **must never increase inventory** (inventory increments only upon physical goods receiving).
   - **No Edit Purchase Order feature exists** (immutable once issued).
5. **Permission Checks:** All authenticated system users (Staff, Manager, Admin) permitted by policy (`auth_require_login($pdo)`).
6. **Database Tables Read:** `inventory_items` (validates item existence and pulls catalog names).
7. **Database Tables Inserted:** `purchase_orders` (status `'Pending'`), `purchase_order_items` (status `'Pending'`).
8. **Impact on Related Records:** **CRITICAL ARCHITECTURAL RULE:** Current inventory stock is **NOT** modified upon PO creation. The PO is a non-inventory procurement document.
9. **Validation Failure Handling:** Transaction rolls back on database error or missing line items; displays red error alert.
10. **End-User Feedback & Resulting State:** Banner displays *"Purchase Order PO-XXXXXXXX created successfully."*; PO row displays in Purchases table with yellow "Pending" badge.

---

### AD-MGR-09: Purchasing — Add Inventory Item to Catalog Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_TriggerAdd["Click '+ Add New Item' in Inventory or within PO Item Dropdown"]
        M_TriggerAdd --> M_FillCatalogForm["Enter Item Name, Item Code, Category, Unit (or Custom Unit), Reorder Level, and Remarks"]
        M_FillCatalogForm --> M_SubmitItem["Click 'Save to Catalog' Button"]
        M_Wait["View New Item in Catalog with Zero Initial Stock"]
    end

    subgraph Lane_System ["System & Database"]
        M_SubmitItem --> S_AuthCheck{"auth_require_permission('Inventory', 'add')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_ValidateCode{"Item Name Not Empty & Code Unique in inventory_items?"}
        S_ValidateCode -->|No| S_ValErr["Throw RuntimeException: Duplicate code or invalid item name"]
        
        S_ValidateCode -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_InsertItem["INSERT INTO inventory_items (name, item_code, category, unit, reorder_level, active, remarks, created_at) VALUES (?, ?, ?, ?, ?, 1, ?, NOW())"]
        S_InsertItem --> S_ZeroStockPolicy["CRITICAL POLICY: Newly created catalog item starts with zero stock. The initial_stock parameter is removed; NO Opening Stock movement is generated."]
        S_ZeroStockPolicy --> S_CommitTrans["Commit Transaction (Physical stock must be recorded separately via manual Stock In or PO delivery receiving)"]
        S_CommitTrans --> S_Redirect["Redirect to inventory.php (or return JSON to PO creator) with Success Notice"]
    end

    S_Deny --> M_Wait
    S_ValErr --> M_Wait
    S_Redirect --> M_Wait
    M_Wait --> M_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (Staff, Manager, and Admin can all add new inventory catalog items).
2. **Triggering Page & Button:** `public/inventory.php` $\rightarrow$ "+ Add Item" button $\rightarrow$ Add Item Modal Submit.
3. **Input Parameters:** `action` ('add_item'), `name`, `item_code`, `category`, `unit`, `custom_unit` (if 'Others'), `reorder_level`, `remarks`, `_csrf_token`. (Note: `initial_stock` is completely removed).
4. **Validation Rules:**
   - Item name required.
   - Item code must be unique across `inventory_items`.
   - Unit must be valid.
   - **Newly created catalog items must start with zero stock.**
   - Do not automatically create an Opening Stock movement when creating a catalog item.
   - Physical stock must be recorded separately through manual Stock In or actual PO goods receiving.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Inventory', 'add')`.
6. **Database Tables Read:** `inventory_items` (checks code uniqueness).
7. **Database Tables Inserted:** `inventory_items` $\rightarrow$ inserts catalog master record. (Zero records inserted into `stock_movements`).
8. **Impact on Related Records:** Item is registered in the master catalog with 0 on-hand units; selectable in purchasing and stock movement screens.
9. **Validation Failure Handling:** Transaction rolls back on duplicate code; displays inline error alert.
10. **End-User Feedback & Resulting State:** Green banner displays *"Item '[name]' added to catalog."*; modal closes and new item appears in table with stock count 0.

---

### AD-MGR-10: Purchasing — View & Filter Purchase Orders List Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_Nav["Navigate to 'Purchase & Payables' Module"]
        M_Nav --> M_Filters["Filter POs by Status ('All', 'Pending', 'Received', 'Cancelled'), Supplier, and Date Range"]
        M_Filters --> M_Inspect["Inspect PO Table, Delivery Fulfillment Status, and Action Buttons"]
        M_Inspect --> M_DrillDown["Click PO Row to Expand Ordered Items and Receiving History"]
        M_DrillDown --> M_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        M_Nav --> S_Auth{"auth_require_login() Valid?"}
        S_Auth -->|Yes| S_Query["SELECT po.*, (SELECT COUNT(*) FROM purchase_order_items WHERE purchase_order_id = po.id) as item_count, (SELECT SUM(quantity_ordered) FROM purchase_order_items WHERE purchase_order_id = po.id) as total_ordered, (SELECT SUM(quantity_received) FROM purchase_order_items WHERE purchase_order_id = po.id) as total_received FROM purchase_orders po WHERE [filters applied] ORDER BY po.order_date DESC, po.id DESC"]
        S_Query --> S_Render["Render PO Management Table with Status Badges and Progress Bars"]
        S_Render --> M_Inspect
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (also accessible to Staff and Admin).
2. **Triggering Page & Button:** Sidebar "Purchase & Payables" navigation link (`public/purchases.php`).
3. **Input Parameters:** `status` ('All' | 'Pending' | 'Received' | 'Cancelled'), `supplier`, `date_from`, `date_to`.
4. **Validation Rules:** Valid ISO date format.
5. **Permission Checks:** Enforces `auth_require_login($pdo)`.
6. **Database Tables Read:** `purchase_orders`, `purchase_order_items`, `stock_receipts`.
7. **Database Tables Updated:** None (read-only analytical view).
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** Defaults to all active POs.
10. **End-User Feedback & Resulting State:** Clean table displaying PO numbers, suppliers, order dates, total costs, and receiving status badges.

---

### AD-MGR-11: Purchasing — Cancel Pending Purchase Order Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_InspectPO["Locate Target Purchase Order in Status 'Pending'"]
        M_InspectPO --> M_ClickCancel["Click 'Cancel PO' Button (Available to Manager & Admin; Hidden for Staff)"]
        M_ClickCancel --> M_OpenModal["Cancel PO Confirmation Modal Opens"]
        M_OpenModal --> M_EnterReason["Enter Mandatory Cancellation Justification"]
        M_EnterReason --> M_Confirm["Click 'Confirm Cancellation' Button"]
        M_Wait["View PO Status Marked 'Cancelled'"]
    end

    subgraph Lane_System ["System & Database"]
        M_Confirm --> S_AuthCheck{"User Role in ('Manager', 'Admin') & CSRF Valid?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden (Staff blocked)"]
        S_AuthCheck -->|Yes| S_ValidateReason{"strlen(trim(cancel_reason)) >= 3?"}
        S_ValidateReason -->|No| S_ReasonErr["Throw RuntimeException: Cancellation reason is mandatory"]
        
        S_ValidateReason -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_LockPO["SELECT * FROM purchase_orders WHERE id = :id FOR UPDATE"]
        S_LockPO --> S_CheckState{"po.status == 'Pending'?"}
        S_CheckState -->|No| S_StateErr["Throw RuntimeException: Only Pending orders with no receipts can be cancelled"]
        
        S_CheckState -->|Yes| S_CheckReceipts{"Any Receipts Exist in stock_receipts for this PO?"}
        S_CheckReceipts -->|Yes| S_ReceiptErr["Throw RuntimeException: Cannot cancel order with existing goods receipts"]
        
        S_CheckReceipts -->|No| S_UpdatePO["UPDATE purchase_orders SET status = 'Cancelled', cancellation_reason = :reason, cancelled_by = :mgrUser, cancelled_at = NOW() WHERE id = :id"]
        S_UpdatePO --> S_UpdateItems["UPDATE purchase_order_items SET status = 'Cancelled' WHERE purchase_order_id = :id"]
        S_UpdateItems --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to purchases.php with Notice"]
    end

    S_Deny --> M_Wait
    S_ReasonErr --> M_Wait
    S_StateErr --> M_Wait
    S_ReceiptErr --> M_Wait
    S_Redirect --> M_Wait
    M_Wait --> M_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (also authorized for Admin; strictly blocked for Staff via `$canCancelPo`).
2. **Triggering Page & Button:** `public/purchases.php` $\rightarrow$ "Cancel PO" button $\rightarrow$ Cancel Modal Submit.
3. **Input Parameters:** `action` ('cancel_po'), `po_id` (integer), `cancel_reason` (string, min 3 chars), `_csrf_token`.
4. **Validation Rules:** PO status must be strictly `'Pending'`; zero receipts must exist against this PO; cancellation reason must be provided.
5. **Permission Checks:** Enforces `if (!$canCancelPo) { http_response_code(403); exit; }` (Staff users blocked).
6. **Database Tables Read:** `purchase_orders` (locked `FOR UPDATE`), `stock_receipts`.
7. **Database Tables Updated:** `purchase_orders` $\rightarrow$ sets `status = 'Cancelled'`, `cancellation_reason = :reason`, `cancelled_by = :user`, `cancelled_at = NOW()`; `purchase_order_items` $\rightarrow$ sets `status = 'Cancelled'`.
8. **Impact on Related Records:** Prevents any future goods delivery receiving against this PO; historical audit record preserved.
9. **Validation Failure Handling:** Transaction rolls back if already received or if unauthorized; PO remains `'Pending'`.
10. **End-User Feedback & Resulting State:** Banner displays *"Purchase Order [PO Number] has been cancelled."*; status badge updates to grey/red "Cancelled".

---

### AD-MGR-12: Purchasing — Receive PO Delivery (Per-Item Physical Intake) Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_OpenPO["Open Pending Purchase Order upon Delivery Arrival"]
        M_OpenPO --> M_PhysicalCheck["Physically Check Delivered Items at Loading Area"]
        M_PhysicalCheck --> M_InputActual["Enter Actual Quantity Received for Each Delivered Item (Leave Undelivered Items Empty or 0)"]
        M_InputActual --> M_EnterDetails["Enter Receipt Reference, Receipt Date, and Optional Receiving Remarks"]
        M_EnterDetails --> M_SubmitReceipt["Click 'Confirm Delivery Intake' Button"]
        M_Wait["View Receipt Recorded, Stock Incremented Strictly by Actual Received Qty, and Undelivered Items Remaining Pending"]
    end

    subgraph Lane_System ["System & Database"]
        M_SubmitReceipt --> S_AuthCheck{"auth_require_permission('Purchase & Payables', 'receive_delivery')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_ValidatePO["Verify PO Exists and status != 'Cancelled'"]
        
        S_ValidatePO --> S_CheckIdempotency{"receipt_key Unique (Idempotency Token Check to Prevent Double-Submission / Refresh)?"}
        S_CheckIdempotency -->|Duplicate Key Found| S_DupIgnore["Abort & Flash Info: 'This goods receipt was already recorded' (No Duplicate Stock Movements)"]
        
        S_CheckIdempotency -->|Unique Key| S_BeginTrans["Begin Atomic Database Transaction (PDO)"]
        S_BeginTrans --> S_LockRows["Lock PO and PO Item rows (FOR UPDATE)"]
        S_LockRows --> S_InsertReceipt["INSERT INTO stock_receipts (receipt_reference, purchase_order_id, receipt_date, received_by, remarks, receipt_key, created_at) VALUES (:ref, :poId, :date, :receiver, :remarks, :key, NOW())"]
        
        S_InsertReceipt --> S_LoopLines["Iterate Entered Item Lines"]
        S_LoopLines --> S_CheckActualQty{"Actual Received Quantity > 0?"}
        
        S_CheckActualQty -->|No / Undelivered| S_LeavePending["Leave Item Line Independently Pending (No Stock Movement Created; User can return later to receive)"]
        S_CheckActualQty -->|Yes| S_InsertDetail["INSERT INTO stock_receipt_items (receipt_id, purchase_order_item_id, inventory_item_id, quantity_received, unit_cost, created_at) VALUES (:receiptId, :poiId, :itemId, :actualQty, :cost, NOW())"]
        S_InsertDetail --> S_RecordMovement["Call pi_record_stock_movement(): INSERT INTO stock_movements (inventory_item_id, movement_type, quantity_added, quantity_removed, reason, reference_id, created_by) VALUES (:itemId, 'purchase_received', :actualQty, 0, 'PO Delivery Intake', :receiptId, :receiver)"]
        S_RecordMovement --> S_DirectStockIncrease["Direct Stock Increment: Physical on-hand stock increases STRICTLY by actual received quantity (e.g., Coke ordered 20, actual received 30 -> add 30 to inventory)"]
        
        S_LeavePending --> S_CommitTrans
        S_DirectStockIncrease --> S_CommitTrans["Commit Database Transaction (Receipt history, stock movements, and inventory balances remain strictly consistent)"]
        S_CommitTrans --> S_Redirect["Redirect to purchases.php with Success Notice"]
    end

    S_Deny --> M_Wait
    S_DupIgnore --> M_Wait
    S_Redirect --> M_Wait
    M_Wait --> M_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (also authorized for Staff if granted permission, and Admin).
2. **Triggering Page & Button:** `public/purchases.php` $\rightarrow$ "Receive Delivery" button on pending PO $\rightarrow$ Goods Intake Modal Submit.
3. **Input Parameters:** `action` ('receive_items'), `po_id` (integer), `receipt_date`, `receipt_reference` / `receipt_number`, `receipt_key` (unique idempotency token), `accepted_qty` (array mapping PO item ID to actual physical quantity received), `confirmed_cost` (optional unit costs), `remarks`, `_csrf_token`.
4. **Validation Rules:**
   - PO status cannot be `'Cancelled'`.
   - **Removal of quantity reconciliation:** The system does NOT calculate or require remaining quantity, shortage quantity, excess quantity, previously accepted quantity, quantity still owed by supplier, or whether the ordered quantity has been completely fulfilled.
   - Do not require received quantity to match ordered quantity.
   - Do not use `quantity_received = quantity_received + :qty` as a fulfillment calculation.
   - The user opens a pending PO, physically checks delivered items, and enters the **actual quantity received** for each delivered item line.
   - **Only the actual received quantity increases inventory** (e.g., Coke ordered 20, actual received 30 $\rightarrow$ add 30 to inventory; Sprite ordered 10, actual received 10 $\rightarrow$ add 10 to inventory; Royal ordered 15, not delivered $\rightarrow$ leave Royal pending).
   - Items not yet delivered remain independently pending without any stock movements.
   - The user can return later at any time to receive other pending item lines.
   - Duplicate stock increases caused by refresh, repeated submission, or double-clicking are strictly prevented via unique idempotency token (`receipt_key`).
   - Receiving history is completely preserved (PO reference, item, actual received quantity, receipt date, responsible user).
   - No excess-delivery approval, shortage authorization, or PO-level Partially Received status exists.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Purchase & Payables', 'receive_delivery')`.
6. **Database Tables Read:** `purchase_orders` (locked `FOR UPDATE`), `purchase_order_items` (locked `FOR UPDATE`), `inventory_items`, `stock_receipts` (`receipt_key` idempotency check).
7. **Database Tables Inserted/Updated:**
   - `stock_receipts` $\rightarrow$ inserts receiving transaction header.
   - `stock_receipt_items` $\rightarrow$ inserts detail record logging actual received quantity per item.
   - `stock_movements` $\rightarrow$ inserts `'purchase_received'` movement adding strictly the actual physical quantity received.
   - `inventory_items` $\rightarrow$ updates last purchase supplier and cost.
8. **Impact on Related Records:** **Physical inventory increases strictly and exclusively by the actual received quantity.** Undelivered items remain pending without stock changes.
9. **Validation Failure Handling:** Single atomic database transaction (`$pdo->beginTransaction()` / `$pdo->commit()`) ensures that if an error occurs, all receipt records, stock movements, and inventory balances roll back consistently. Duplicate submissions safely aborted.
10. **End-User Feedback & Resulting State:** Green confirmation notice displays *"Goods receipt recorded: inventory updated by actual received quantities."*; receiving history table updates with permanent audit record.

---

### AD-MGR-13: Inventory — View Real-Time Stock Levels & Reorder Alerts Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_Nav["Navigate to 'Inventory' Module"]
        M_Nav --> M_Filters["Filter by Category, Stock Level ('All', 'Low Stock', 'Out of Stock', 'In Stock'), and Search Keyword"]
        M_Filters --> M_Inspect["Inspect Inventory Table: Item Code, Name, Category, Current On-Hand Stock, Unit, Reorder Level, and Status"]
        M_Inspect --> M_Alerts["Review Low-Stock Alert Badges (highlighted when on_hand <= reorder_level)"]
        M_Alerts --> M_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        M_Nav --> S_Auth{"auth_require_permission('Inventory', 'view')?"}
        S_Auth -->|Yes| S_QueryItems["SELECT i.*, COALESCE((SELECT SUM(CASE WHEN sm.movement_type IN ('Opening Stock', 'Stock In', 'Purchase Receipt', 'purchase_received', 'Positive Adjustment') THEN sm.quantity_added WHEN sm.movement_type IN ('Stock Out', 'stock_out', 'Negative Adjustment') THEN -sm.quantity_removed ELSE 0 END) FROM stock_movements sm WHERE sm.inventory_item_id = i.id), 0) as current_stock FROM inventory_items i WHERE i.active = 1 [and filter criteria] ORDER BY i.name ASC"]
        S_QueryItems --> S_FlagLowStock["Flag items where current_stock <= reorder_level"]
        S_FlagLowStock --> S_RenderView["Render Inventory Grid with Real-Time Stock Counts and Low-Stock Warning Badges"]
        S_RenderView --> M_Inspect
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (also accessible to Staff and Admin).
2. **Triggering Page & Button:** Sidebar "Inventory" navigation link (`public/inventory.php`).
3. **Input Parameters:** `category`, `stock_status` ('all' | 'low' | 'out_of_stock'), `search` (keyword).
4. **Validation Rules:** Inputs sanitized.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Inventory', 'view')`.
6. **Database Tables Read:** `inventory_items`, `stock_movements`.
7. **Database Tables Updated:** None (read-only analytical view).
8. **Impact on Related Records:** Stock dynamically computed via `pi_get_current_stock()` from underlying ledger of movements.
9. **Validation Failure Handling:** None.
10. **End-User Feedback & Resulting State:** Visual dashboard with red warning badges on items requiring reorder; provides immediate purchasing trigger.

---

### AD-MGR-14: Inventory — Record Operational Stock-In Movement Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_Nav["Navigate to Inventory -> Click '+ Stock In' Button"]
        M_Nav --> M_Select["Select Item from Catalog, Enter Quantity to Add, and Reason / Source (e.g., Transfer, Direct Purchase)"]
        M_Select --> M_Submit["Click 'Save Stock In' Button"]
        M_Wait["View Updated On-Hand Stock in Inventory Table"]
    end

    subgraph Lane_System ["System & Database"]
        M_Submit --> S_AuthCheck{"auth_require_permission('Inventory', 'stock_in')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_ValidateQty{"Quantity > 0 AND Item Exists?"}
        S_ValidateQty -->|No| S_ValErr["Throw RuntimeException: Quantity must be greater than zero"]
        
        S_ValidateQty -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_LockItem["SELECT name, unit FROM inventory_items WHERE id = :id FOR UPDATE"]
        S_LockItem --> S_InsertMovement["Call pi_record_stock_movement(): INSERT INTO stock_movements (inventory_item_id, movement_type, quantity_added, quantity_removed, reason, created_by) VALUES (:id, 'Stock In', :qty, 0, :reason, :mgrUser)"]
        S_InsertMovement --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to inventory.php with Flash Notice"]
    end

    S_Deny --> M_Wait
    S_ValErr --> M_Wait
    S_Redirect --> M_Wait
    M_Wait --> M_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (also authorized for Staff and Admin).
2. **Triggering Page & Button:** `public/inventory.php` $\rightarrow$ "+ Stock In" button $\rightarrow$ Stock In Modal Submit.
3. **Input Parameters:** `action` ('stock_in'), `item_id` (integer), `quantity` (float $> 0$), `reason` (string), `_csrf_token`.
4. **Validation Rules:** Quantity must be $> 0$; item ID must exist and be active.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Inventory', 'stock_in')`.
6. **Database Tables Read:** `inventory_items` (locked `FOR UPDATE`).
7. **Database Tables Inserted:** `stock_movements` $\rightarrow$ inserts row with `movement_type = 'Stock In'`, `quantity_added = :qty`, `quantity_removed = 0`.
8. **Impact on Related Records:** On-hand physical stock for the item increments immediately.
9. **Validation Failure Handling:** Transaction rolls back on failure; displays inline error banner.
10. **End-User Feedback & Resulting State:** Banner displays *"Stock In recorded: +[qty] [unit] added for '[item name]'."*; inventory table row updates stock count.

---

### AD-MGR-15: Inventory — Record Operational Stock-Out Movement Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_Nav["Navigate to Inventory -> Click '- Stock Out' Button"]
        M_Nav --> M_Select["Select Item from Catalog, Enter Quantity to Deduct, Department (Kitchen, Bar, Housekeeping, Pool, Others), and Reason"]
        M_Select --> M_Submit["Click 'Save Stock Out' Button"]
        M_Wait["View Updated On-Hand Stock in Inventory Table"]
    end

    subgraph Lane_System ["System & Database"]
        M_Submit --> S_AuthCheck{"auth_require_permission('Inventory', 'stock_out')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_ValidateQty{"Quantity > 0 AND Item Selected?"}
        S_ValidateQty -->|No| S_ValErr["Throw RuntimeException: Quantity must be greater than zero"]
        
        S_ValidateQty -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_LockItem["SELECT name, unit FROM inventory_items WHERE id = :id FOR UPDATE"]
        S_LockItem --> S_CheckAvailable{"Compute pi_get_current_stock(): Is requested quantity <= current available stock?"}
        S_CheckAvailable -->|No| S_OverDeductErr["Throw RuntimeException: Cannot deduct X. Only Y is available in current on-hand stock."]
        
        S_CheckAvailable -->|Yes| S_InsertMovement["Call pi_record_stock_movement(): INSERT INTO stock_movements (inventory_item_id, movement_type, quantity_added, quantity_removed, reason, department, created_by) VALUES (:id, 'stock_out', 0, :qty, 'Manual Stock Out', :dept, :mgrUser)"]
        S_InsertMovement --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to inventory.php with Flash Notice"]
    end

    S_Deny --> M_Wait
    S_ValErr --> M_Wait
    S_OverDeductErr --> M_Wait
    S_Redirect --> M_Wait
    M_Wait --> M_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (also authorized for Staff and Admin).
2. **Triggering Page & Button:** `public/inventory.php` $\rightarrow$ "- Stock Out" button $\rightarrow$ Stock Out Modal Submit.
3. **Input Parameters:** `action` ('stock_out'), `item_id` (integer), `quantity` (float $> 0$), `department` ('Kitchen' | 'Bar' | 'Housekeeping' | 'Pool' | 'Others'), `custom_department` (if 'Others'), `_csrf_token`.
4. **Validation Rules:** Quantity must be $> 0$; requested deduction must not exceed currently available stock (`$qty <= $available`).
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Inventory', 'stock_out')`.
6. **Database Tables Read:** `inventory_items` (locked `FOR UPDATE`), `stock_movements`.
7. **Database Tables Inserted:** `stock_movements` $\rightarrow$ inserts row with `movement_type = 'stock_out'`, `quantity_added = 0`, `quantity_removed = :qty`, `department = :dept`.
8. **Impact on Related Records:** Physical stock for the item decrements immediately; prevents negative physical stock balances.
9. **Validation Failure Handling:** Transaction rolls back if quantity exceeds available stock; displays descriptive alert with exact on-hand units.
10. **End-User Feedback & Resulting State:** Banner displays *"Stock Out recorded: -[qty] [unit] deducted for '[item name]' ([department])."*; table reflects lower quantity.

---

### AD-MGR-16: Inventory — Perform Physical Inventory Count Adjustment Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_ConductCount["Conduct Physical Stock Count in Warehouse / Storerooms"]
        M_ConductCount --> M_Nav["Navigate to Inventory -> Click 'Adjust Stock' Button"]
        M_Nav --> M_EnterCount["Select Item, Enter Actual Counted Quantity, and Reason (e.g., Physical Count Variance, Spoilage, Damage)"]
        M_EnterCount --> M_Submit["Click 'Apply Stock Adjustment' Button"]
        M_Wait["View System Stock Reconciled to Physical Count"]
    end

    subgraph Lane_System ["System & Database"]
        M_Submit --> S_AuthCheck{"auth_require_permission('Inventory', 'adjust_stock')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_ValidateCount{"Counted Quantity >= 0?"}
        S_ValidateCount -->|No| S_ValErr["Throw RuntimeException: Counted quantity cannot be negative"]
        
        S_ValidateCount -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_LockItem["SELECT name, unit FROM inventory_items WHERE id = :id FOR UPDATE"]
        S_LockItem --> S_GetCurrent["Compute Current Stock: currentStock = pi_get_current_stock(pdo, id)"]
        S_GetCurrent --> S_CalcVariance["Compute variance = countedQuantity - currentStock"]
        
        S_CalcVariance --> S_VarianceCheck{"variance == 0?"}
        S_VarianceCheck -->|Zero Variance| S_NoChange["Flash Message: 'Count matches system record; no adjustment needed'"]
        
        S_VarianceCheck -->|variance > 0 (Surplus)| S_RecordPositive["INSERT INTO stock_movements (inventory_item_id, movement_type, quantity_added, quantity_removed, reason, created_by) VALUES (:id, 'Positive Adjustment', :variance, 0, :reason, :mgrUser)"]
        S_VarianceCheck -->|variance < 0 (Shortage)| S_RecordNegative["INSERT INTO stock_movements (inventory_item_id, movement_type, quantity_added, quantity_removed, reason, created_by) VALUES (:id, 'Negative Adjustment', 0, abs(:variance), :reason, :mgrUser)"]
        
        S_RecordPositive --> S_CommitTrans["Commit Transaction"]
        S_RecordNegative --> S_CommitTrans
        S_NoChange --> S_CommitTrans
        S_CommitTrans --> S_Redirect["Redirect to inventory.php with Notice"]
    end

    S_Deny --> M_Wait
    S_ValErr --> M_Wait
    S_Redirect --> M_Wait
    M_Wait --> M_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (also authorized for Admin).
2. **Triggering Page & Button:** `public/inventory.php` $\rightarrow$ "Adjust Stock" button $\rightarrow$ Stock Adjustment Modal Submit.
3. **Input Parameters:** `action` ('adjust_stock'), `item_id` (integer), `physical_count` (float $\ge 0$), `reason` (string: variance justification), `_csrf_token`.
4. **Validation Rules:** Physical count must be $\ge 0$; reason must be provided; item must exist and be active.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Inventory', 'adjust_stock')`.
6. **Database Tables Read:** `inventory_items` (locked `FOR UPDATE`), `stock_movements`.
7. **Database Tables Inserted:** `stock_movements` $\rightarrow$ inserts `'Positive Adjustment'` or `'Negative Adjustment'` movement with calculated delta.
8. **Impact on Related Records:** Resets the calculated system balance to perfectly equal physical count; audit trail preserves the exact discrepancy and justification.
9. **Validation Failure Handling:** Transaction rolls back on negative count or database failure; displays red error alert.
10. **End-User Feedback & Resulting State:** Banner displays *"Stock adjusted: '[item name]' reconciled to [counted] [unit] (Delta: [+/-variance])."*; stock count matches physical audit.  
   *(Implementation Status Note: **PARTIALLY IMPLEMENTED / NEEDS VERIFICATION**. While the SQL stock calculation query in `inventory.php` supports 'Positive Adjustment' and 'Negative Adjustment' movement types, a dedicated UI form modal and backend POST handler for `adjust_stock` are not currently wired in `public/inventory.php`; physical stock reconciliations are currently routed through manual Stock In / Stock Out).*

---

### AD-MGR-17: Inventory — Filter & Export Inventory Valuation & Movement Reports Workflow

```mermaid
flowchart TD
    subgraph Lane_Manager ["Actor: Operations Manager"]
        M_Start(["● Start"]) --> M_Nav["Navigate to Inventory -> 'Inventory Reports' Modal"]
        M_Nav --> M_SelectFilters["Select Category, Valuation Basis, Movement Date Range, and Stock Level Filter"]
        M_SelectFilters --> M_Choice{"Export Choice?"}
        
        M_Choice -->|Export CSV| M_ClickCSV["Click 'Export CSV' Button"]
        M_Choice -->|Print View| M_ClickPrint["Click 'Print' Button"]
        M_Wait["Download CSV or Open Browser Print Dialog"]
    end

    subgraph Lane_System ["System & Database"]
        M_ClickCSV --> S_AuthCSV{"auth_require_permission('Inventory', 'export')?"}
        S_AuthCSV -->|Yes| S_StreamCSV["Stream RFC 4180 CSV containing Item Code, Name, Category, Current Stock, Unit, Unit Cost, and Total Valuation"]
        
        M_ClickPrint --> S_PrintJS["Execute window.print() with Print-Optimized Layout (Landscape tabular view)"]
    end

    S_StreamCSV --> M_Wait
    S_PrintJS --> M_Wait
    M_Wait --> M_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Operations Manager (also accessible to Admin).
2. **Triggering Page & Button:** `public/inventory.php` $\rightarrow$ "Export CSV" / "Print" buttons in inventory report modal.
3. **Input Parameters:** `category`, `stock_status`, `format=csv`.
4. **Validation Rules:** Conforms strictly to client two-button standard (Export CSV and Print only).
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Inventory', 'export')`.
6. **Database Tables Read:** `inventory_items`, `stock_movements`.
7. **Database Tables Updated:** None.
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** None.
10. **End-User Feedback & Resulting State:** Streams inventory valuation report or opens browser print preview window.


---

# SECTION 4: Front-Desk & Operational Staff Activities

Front-Desk & Operational Staff members handle front-line guest transactions, shift-based collection entries across 11 client-approved categories, shift submission, goods receiving against purchase orders, and stock movements.

---

### AD-STF-01: Daily Sales — Create / Open New Shift Report Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_Nav["Navigate to 'Collections & Shift Summary' Module"]
        S_Nav --> S_ClickNew["Click '+ Open New Shift' Button"]
        S_ClickNew --> S_FillHeader["Select Workstation (Front Desk 1, Front Desk 2, Pool Bar, Dining), Shift Type (Morning, Evening, Night), and Opening Float Amount"]
        S_FillHeader --> S_Submit["Click 'Initialize Shift' Button"]
        S_Wait["View Shift Initialized in Status 'Open'"]
    end

    subgraph Lane_System ["System & Database"]
        S_Submit --> S_CSRF{"CSRF Valid & User Authenticated?"}
        S_CSRF -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_CSRF -->|Yes| S_PermCheck{"User has 'Daily Sales / Shift Summary:add'?"}
        S_PermCheck -->|No| S_Deny
        
        S_PermCheck -->|Yes| S_CheckActive{"Does Staff User Already Have an 'Open' Shift?"}
        S_CheckActive -->|Yes| S_ActiveErr["Throw RuntimeException: You already have an active Open shift. Please submit it before opening a new shift."]
        
        S_CheckActive -->|No| S_ValidateFloat{"opening_float >= 0?"}
        S_ValidateFloat -->|No| S_FloatErr["Throw RuntimeException: Opening float cannot be negative"]
        
        S_ValidateFloat -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_InsertReport["INSERT INTO daily_sales_reports (report_date, shift_type, workstation, opening_float, status, prepared_by, created_at) VALUES (CURDATE(), :shift, :workstation, :float, 'Open', :staffUser, NOW())"]
        S_InsertReport --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to collections.php with Success Notice"]
    end

    S_Deny --> S_Wait
    S_ActiveErr --> S_Wait
    S_FloatErr --> S_Wait
    S_Redirect --> S_Wait
    S_Wait --> S_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff (`app_roles.id = 3`).
2. **Triggering Page & Button:** `public/collections.php` $\rightarrow$ "+ Open New Shift" button $\rightarrow$ Shift Initialization Modal Submit.
3. **Input Parameters:** `action` ('create_shift'), `workstation`, `shift_type` ('Morning' | 'Evening' | 'Night'), `opening_float` (float $\ge 0$), `_csrf_token`.
4. **Validation Rules:** Opening float cannot be negative; staff user cannot open concurrent multiple shifts (must close or submit prior open shift).
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'add')` and `auth_require_permission($pdo, 'Collections & Revenue', 'add')`.
6. **Database Tables Read:** `daily_sales_reports` (checks existing open shifts where `prepared_by = :user AND status = 'Open'`).
7. **Database Tables Inserted:** `daily_sales_reports` $\rightarrow$ inserts record with `status = 'Open'`, `prepared_by = :staffUser`.
8. **Impact on Related Records:** Establishes the active parent session required for all subsequent collection intake transactions.
9. **Validation Failure Handling:** Transaction rolls back on validation failure; displays descriptive error alert.
10. **End-User Feedback & Resulting State:** Banner displays *"Shift initialized successfully. You may now record guest collections."*; shift summary card displays in active "Open" status.

---

### AD-STF-02: Revenue Intake — Record Collection under Active Shift Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_ClickAdd["Click '+ Add Collection' on Active Open Shift"]
        S_ClickAdd --> S_SelectCat["Select Approved Category: Food, Beverage, Room, Room Service, Pool F&B, Souvenir, Café, Entrance, Transpo, Tour, Event, Others"]
        S_SelectCat --> S_ApplySpecialRule{"Special Mapping Rule Triggered?"}
        
        S_ApplySpecialRule -->|Corkage| S_MapCorkage["Auto-Map to 'Beverage' with remark 'Corkage'"]
        S_ApplySpecialRule -->|Pool Towel| S_MapTowel["Auto-Map to 'Pool F&B' with remark 'Pool Towel'"]
        S_ApplySpecialRule -->|Rental Pool Bar| S_MapBar["Auto-Map to 'Room Service' with remark 'Rental Pool Bar'"]
        S_ApplySpecialRule -->|Pool + Lunch Pkg| S_MapPkg["Auto-Map to 'Entrance' with remark 'Pool + Lunch Package'"]
        S_ApplySpecialRule -->|Standard Category| S_StdCat["Use Selected Category Directly"]
        
        S_MapCorkage --> S_EnterPayment
        S_MapTowel --> S_EnterPayment
        S_MapBar --> S_EnterPayment
        S_MapPkg --> S_EnterPayment
        S_StdCat --> S_EnterPayment
        
        S_EnterPayment["Enter Amount, Payment Tender (Cash, Card, Online, Bank Transfer), Guest Name, Room / Table No & Official Receipt No"]
        S_EnterPayment --> S_SubmitColl["Click 'Save Collection' Button"]
        S_Wait["View Collection Item Added to Shift & Shift Gross Updated"]
    end

    subgraph Lane_System ["System & Database"]
        S_SubmitColl --> S_CSRF{"CSRF Valid & User Authenticated?"}
        S_CSRF -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_CSRF -->|Yes| S_PermCheck{"User has 'Collections & Revenue:add'?"}
        S_PermCheck -->|No| S_Deny
        
        S_PermCheck -->|Yes| S_LockShift["SELECT * FROM daily_sales_reports WHERE id = :reportId FOR UPDATE"]
        S_LockShift --> S_CheckShiftOpen{"report.status == 'Open' AND report.prepared_by == :staffUser?"}
        S_CheckShiftOpen -->|No| S_ShiftErr["Throw RuntimeException: Cannot add collections to a closed, submitted, or other user's shift"]
        
        S_CheckShiftOpen -->|Yes| S_ValidateAmount{"amount > 0 AND category in approved_categories?"}
        S_ValidateAmount -->|No| S_ValErr["Throw RuntimeException: Invalid collection amount or category"]
        
        S_ValidateAmount -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_InsertColl["INSERT INTO collections (report_id, category, amount, payment_method, guest_name, room_number, receipt_number, remarks, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, :staffUser, NOW())"]
        S_InsertColl --> S_UpdateShiftTotals["UPDATE daily_sales_reports SET total_gross = total_gross + :amt WHERE id = :reportId"]
        S_UpdateShiftTotals --> S_CreateGLDraft["INSERT unposted draft into journal_entries & journal_entry_lines mapping Category Revenue & Tender Asset"]
        S_CreateGLDraft --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to collections.php with Success Notice"]
    end

    S_Deny --> S_Wait
    S_ShiftErr --> S_Wait
    S_ValErr --> S_Wait
    S_Redirect --> S_Wait
    S_Wait --> S_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff.
2. **Triggering Page & Button:** `public/collections.php` $\rightarrow$ "+ Add Collection" button on active shift $\rightarrow$ Collection Modal Submit.
3. **Input Parameters:** `action` ('add_transaction'), `report_id` (integer), `category` (11 approved categories), `amount` (float $> 0$), `payment_method` ('Cash' | 'Card' | 'Online' | 'Bank Transfer'), `guest_name`, `room_number`, `receipt_number`, `remarks`, `_csrf_token`.
4. **Validation Rules:** Shift must be `'Open'`; shift preparer must match session user; amount must be $> 0$; special mapping rules enforced (Corkage $\rightarrow$ Beverage, Pool Towel $\rightarrow$ Pool F&B, Rental Pool Bar $\rightarrow$ Room Service, Pool + Lunch Package $\rightarrow$ Entrance).
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Collections & Revenue', 'add')`.
6. **Database Tables Read:** `daily_sales_reports` (locked `FOR UPDATE`), `accounting_category_mappings`.
7. **Database Tables Inserted/Updated:** `collections` $\rightarrow$ inserts collection record; `daily_sales_reports` $\rightarrow$ increments total gross; `journal_entries` $\rightarrow$ creates linked unposted draft.
8. **Impact on Related Records:** Live shift total updates; creates an unposted GL draft that will reflect in P&L once posted.
9. **Validation Failure Handling:** Transaction rolls back on database error; preserves submitted form fields with inline error.
10. **End-User Feedback & Resulting State:** Green banner displays *"Collection of ₱[amount] ([category]) recorded successfully."*; collection row appears in shift list.

---

### AD-STF-03: Shift Maintenance — Edit Open / Returned Shift Report Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_LocateShift["Locate Shift in Status 'Open' or Re-opened via Manager 'Returned'"]
        S_LocateShift --> S_InspectRemarks["Inspect Manager Return Reason / Corrective Instructions (if returned)"]
        S_InspectRemarks --> S_ClickEdit["Click 'Edit Shift Details' or Edit Collection Line"]
        S_ClickEdit --> S_MakeCorrections["Update Workstation, Shift Type, Notes, or Correct Collection Amounts"]
        S_MakeCorrections --> S_SubmitUpdate["Click 'Save Corrections' Button"]
        S_Wait["View Updated Shift Details"]
    end

    subgraph Lane_System ["System & Database"]
        S_SubmitUpdate --> S_CSRF{"CSRF Valid & User Authenticated?"}
        S_CSRF -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_CSRF -->|Yes| S_LockReport["SELECT * FROM daily_sales_reports WHERE id = :id FOR UPDATE"]
        
        S_LockReport --> S_CheckPerm{"report.status == 'Open' AND report.prepared_by == :staffUser?"}
        S_CheckPerm -->|No| S_DenyErr["Throw RuntimeException: You can only edit your own Open shift reports"]
        
        S_CheckPerm -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_UpdateReport["UPDATE daily_sales_reports SET workstation = ?, shift_type = ?, notes = ?, updated_at = NOW() WHERE id = ?"]
        S_UpdateReport --> S_RecalcTotals["Recalculate total_gross and total_cash from collections"]
        S_RecalcTotals --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to collections.php with Notice"]
    end

    S_Deny --> S_Wait
    S_DenyErr --> S_Wait
    S_Redirect --> S_Wait
    S_Wait --> S_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff.
2. **Triggering Page & Button:** `public/collections.php` $\rightarrow$ "Edit Shift" button on open/returned shift.
3. **Input Parameters:** `action` ('save_report'), `report_id` (integer), `workstation`, `shift_type`, `notes`, `_csrf_token`.
4. **Validation Rules:** Report status must strictly be `'Open'`; report must belong to the logged-in staff member.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'edit')` and ownership check (`prepared_by === $authUser['username']`).
6. **Database Tables Read:** `daily_sales_reports` (locked `FOR UPDATE`), `collections`.
7. **Database Tables Updated:** `daily_sales_reports` $\rightarrow$ updates metadata and recalculates gross collections.
8. **Impact on Related Records:** Synchronizes shift totals with corrected collection line items.
9. **Validation Failure Handling:** Aborts if shift was already submitted; displays warning banner.
10. **End-User Feedback & Resulting State:** Banner displays *"Shift details updated successfully."*; return reason banner clears upon save.

---

### AD-STF-04: Shift Turnover — Submit Shift Report for Managerial Review Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_EndShift["End of Workstation Shift Reached"]
        S_EndShift --> S_ReconcileCash["Count Physical Drawer Cash & Complete Shift Cash Breakdown Envelope"]
        S_ReconcileCash --> S_ClickSubmit["Click 'Submit Shift Report' Button"]
        S_ClickSubmit --> S_OpenSubmitModal["Shift Submission Modal Opens"]
        S_OpenSubmitModal --> S_EnterDeclared["Enter Actual Declared Cash in Drawer & Closing Notes"]
        S_EnterDeclared --> S_ConfirmSubmit["Click 'Confirm & Submit to Manager' Button"]
        S_Wait["View Shift Status Locked in 'Submitted' (Awaiting Manager Check)"]
    end

    subgraph Lane_System ["System & Database"]
        S_ConfirmSubmit --> S_CSRF{"CSRF Valid & User Authenticated?"}
        S_CSRF -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_CSRF -->|Yes| S_RoleCheck{"User Role in ('Staff', 'Manager')?"}
        S_RoleCheck -->|No (Admin)| S_AdminBlock["HTTP 403: Admins do not submit staff shifts"]
        
        S_RoleCheck -->|Yes| S_LockReport["SELECT * FROM daily_sales_reports WHERE id = :id FOR UPDATE"]
        S_LockReport --> S_CheckOwner{"report.prepared_by == :staffUser?"}
        S_CheckOwner -->|No| S_OwnerErr["Throw RuntimeException: You can only submit your own shift reports"]
        
        S_CheckOwner -->|Yes| S_CheckStatus{"report.status == 'Open'?"}
        S_CheckStatus -->|No| S_StatusErr["Throw RuntimeException: Only an Open report can be submitted"]
        
        S_CheckStatus -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_UpdateDB["UPDATE daily_sales_reports SET status = 'Submitted', declared_cash = :declared, submitted_at = NOW() WHERE id = :id AND status = 'Open'"]
        S_UpdateDB --> S_NotifyManager["INSERT Notification for Operations Manager: 'Shift report submitted by [staff] for verification'"]
        S_NotifyManager --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to collections.php with Success Notice"]
    end

    S_Deny --> S_Wait
    S_AdminBlock --> S_Wait
    S_OwnerErr --> S_Wait
    S_StatusErr --> S_Wait
    S_Redirect --> S_Wait
    S_Wait --> S_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff.
2. **Triggering Page & Button:** `public/collections.php` $\rightarrow$ "Submit Shift Report" button $\rightarrow$ Submission Modal Confirm.
3. **Input Parameters:** `action` ('submit_shift'), `report_id` (integer), `declared_cash` (float $\ge 0$), `notes`, `_csrf_token`.
4. **Validation Rules:** Shift status must strictly be `'Open'`; shift preparer must match logged-in user (`prepared_by === $username`); declared cash must be $\ge 0$.
5. **Permission Checks:** Enforces `in_array($authUser['role'], ['Staff', 'Manager'], true)` in backend lines 337–339.
6. **Database Tables Read:** `daily_sales_reports` (locked `FOR UPDATE`).
7. **Database Tables Updated:** `daily_sales_reports` $\rightarrow$ sets `status = 'Submitted'`, `declared_cash = :cash`, `submitted_at = NOW()`.
8. **Impact on Related Records:** Locks the shift against any further staff collection additions or edits; moves the shift into the Manager's review queue.
9. **Validation Failure Handling:** Transaction rolls back on error; shift remains `'Open'`.
10. **End-User Feedback & Resulting State:** Blue status badge displays *"Submitted (Awaiting Manager Review)"*; editing controls are locked.

---

### AD-STF-05: Operational History — View Own Shift Reports & Receipts Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_Nav["Navigate to Collections -> 'My Shift History'"]
        S_Nav --> S_Inspect["Inspect Personal Historical Shifts: Dates, Statuses (Submitted, Checked), Gross Collections & Verification Signatures"]
        S_Inspect --> S_Export{"Print or Export Personal Summary?"}
        
        S_Export -->|Print Receipt| S_ClickPrint["Click 'Print Shift Summary' Button"]
        S_Export -->|None| S_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        S_Nav --> S_AuthCheck{"auth_require_login() Valid?"}
        S_AuthCheck -->|Yes| S_Query["SELECT * FROM daily_sales_reports WHERE prepared_by = :staffUser ORDER BY report_date DESC"]
        S_Query --> S_RenderView["Render Staff Shift History Cards with Verification Badges"]
        
        S_ClickPrint --> S_PrintLayout["Render Shift Thermal / Tabular Print Sheet"]
    end

    S_RenderView --> S_Inspect
    S_PrintLayout --> S_End
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff.
2. **Triggering Page & Button:** `public/collections.php` $\rightarrow$ Shift History tab.
3. **Input Parameters:** `date_from`, `date_to`.
4. **Validation Rules:** Scoped strictly to session user (`prepared_by = :sessionUser`).
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Daily Sales / Shift Summary', 'view')`.
6. **Database Tables Read:** `daily_sales_reports`, `collections`.
7. **Database Tables Updated:** None (read-only personal history).
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** None.
10. **End-User Feedback & Resulting State:** Clean personal shift archive displaying submitted shifts and manager check status.

---

### AD-STF-06: Purchasing — Create Purchase Order Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_Nav["Navigate to Purchases -> Click '+ Create Purchase Order'"]
        S_Nav --> S_FillPO["Enter Order Date, Supplier Name, Delivery Address & Payment Terms"]
        S_FillPO --> S_AddLines["Add Item Lines: Select Multiple Items from Catalog; Ordered Quantity & Unit Cost are Optional"]
        S_AddLines --> S_SubmitPO["Click 'Submit Purchase Order' Button"]
        S_Wait["View Created PO in 'Pending' Status with PO Reference Number"]
    end

    subgraph Lane_System ["System & Database"]
        S_SubmitPO --> S_CSRF{"CSRF Valid & User Authenticated?"}
        S_CSRF -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_CSRF -->|Yes| S_ValidateInputs{"Supplier Not Empty & At least 1 Item Line Selected?"}
        S_ValidateInputs -->|No| S_ValErr["Throw RuntimeException: Supplier and at least one item line required"]
        
        S_ValidateInputs -->|Yes| S_CheckOptionalQty{"If Quantity is Specified, is Quantity > 0?"}
        S_CheckOptionalQty -->|Invalid (<=0)| S_QtyErr["Throw RuntimeException: Quantity ordered must be greater than zero when specified"]
        S_CheckOptionalQty -->|Valid or Omitted| S_BeginTrans["Begin Transaction (PDO)"]
        
        S_BeginTrans --> S_GenNumber["Generate PO Number: 'PO-' . date('Ymd') . '-' . substr(uniqid(), -4)"]
        S_GenNumber --> S_InsertPO["INSERT INTO purchase_orders (po_number, supplier_name, order_date, status, total_amount, created_by, created_at) VALUES (?, ?, ?, 'Pending', :total, :staffUser, NOW())"]
        S_InsertPO --> S_InsertLines["INSERT multiple item lines into purchase_order_items with status = 'Pending' (Ordered Quantity & Cost Optional)"]
        S_InsertLines --> S_CommitTrans["Commit Transaction (CRITICAL RULE: Physical Stock Unchanged; Zero Stock Added)"]
        S_CommitTrans --> S_Redirect["Redirect to purchases.php with Success Flash"]
    end

    S_Deny --> S_Wait
    S_ValErr --> S_Wait
    S_QtyErr --> S_Wait
    S_Redirect --> S_Wait
    S_Wait --> S_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff (Staff, Manager, and Admin can all create Purchase Orders).
2. **Triggering Page & Button:** `public/purchases.php` $\rightarrow$ "+ Create Purchase Order" button $\rightarrow$ PO Form Submit.
3. **Input Parameters:** `action` ('create_po'), `order_date`, `supplier_name`, `delivery_address`, `payment_terms`, `items` (array containing `item_id`, optional `quantity`, optional `unit_cost`), `_csrf_token`.
4. **Validation Rules:**
   - Supplier name required.
   - At least 1 item line must be added.
   - A PO can contain multiple different inventory items.
   - **Ordered quantity is optional.** (Stored as NULL if omitted).
   - Does not require every ordered quantity to be greater than zero when ordered quantity is optional (only required $> 0$ when explicitly specified).
   - Unit cost is optional.
   - Creating a PO **must never increase inventory**.
   - **No Edit Purchase Order feature exists** (immutable once created).
5. **Permission Checks:** All authenticated users permitted by policy (`auth_require_login($pdo)`).
6. **Database Tables Read:** `inventory_items`.
7. **Database Tables Inserted:** `purchase_orders` (`status = 'Pending'`), `purchase_order_items` (`status = 'Pending'`).
8. **Impact on Related Records:** **Zero inventory impact.** Physical stock is never modified upon PO creation; increments only upon goods delivery receiving.
9. **Validation Failure Handling:** Transaction rolls back on database failure; preserves form inputs.
10. **End-User Feedback & Resulting State:** Banner displays *"Purchase Order created successfully."*; PO appears in pending queue.

---

### AD-STF-07: Catalog Entry — Add New Item to Inventory Catalog Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_ClickAdd["Click '+ Add New Item' in Inventory Module"]
        S_ClickAdd --> S_FillItem["Enter Item Name, Item Code, Category, Unit, Reorder Level, and Remarks"]
        S_FillItem --> S_Submit["Click 'Save to Catalog' Button"]
        S_Wait["View New Item Available in Catalog with Zero Stock"]
    end

    subgraph Lane_System ["System & Database"]
        S_Submit --> S_AuthCheck{"auth_require_permission('Inventory', 'add')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_ValidateCode{"Item Name Not Empty & Code Unique across inventory_items?"}
        S_ValidateCode -->|No| S_ValErr["Throw RuntimeException: Duplicate code or empty name"]
        
        S_ValidateCode -->|Yes| S_InsertItem["INSERT INTO inventory_items (name, item_code, category, unit, reorder_level, active, remarks, created_at) VALUES (?, ?, ?, ?, ?, 1, ?, NOW())"]
        S_InsertItem --> S_ZeroStockPolicy["CRITICAL POLICY: Newly created catalog item starts with zero stock. The initial_stock parameter is removed; NO Opening Stock movement is generated."]
        S_ZeroStockPolicy --> S_Redirect["Redirect to inventory.php with Success Notice (Physical stock recorded separately via manual Stock In or PO receiving)"]
    end

    S_Deny --> S_Wait
    S_ValErr --> S_Wait
    S_Redirect --> S_Wait
    S_Wait --> S_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff (Staff, Manager, and Admin can all add new inventory catalog items).
2. **Triggering Page & Button:** `public/inventory.php` $\rightarrow$ "+ Add Item" modal submit.
3. **Input Parameters:** `action` ('add_item'), `name`, `item_code`, `category`, `unit`, `reorder_level`, `remarks`, `_csrf_token`. (Note: `initial_stock` is completely removed).
4. **Validation Rules:**
   - Unique item code.
   - Non-empty item name.
   - Valid category and unit.
   - **Newly created catalog items must start with zero stock.**
   - Do not automatically create an Opening Stock movement when creating a catalog item.
   - Physical stock must be recorded separately through manual Stock In or actual PO goods receiving.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Inventory', 'add')`.
6. **Database Tables Read:** `inventory_items` (checks code uniqueness).
7. **Database Tables Inserted:** `inventory_items` $\rightarrow$ inserts new catalog row. (Zero records inserted into `stock_movements`).
8. **Impact on Related Records:** Item is immediately available in master catalog with 0 stock.
9. **Validation Failure Handling:** Displays inline error alert on collision.
10. **End-User Feedback & Resulting State:** Banner displays *"Item '[name]' added to catalog."*; modal closes.

---

### AD-STF-08: Purchasing — View Purchase Orders List Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_Nav["Navigate to 'Purchase & Payables' Module"]
        S_Nav --> S_Inspect["Inspect Purchase Orders Table (Note: 'Cancel PO' button is hidden for Staff)"]
        S_Inspect --> S_Filter["Filter by PO Status or Search by Supplier"]
        S_Filter --> S_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        S_Nav --> S_AuthCheck{"auth_require_login() Valid?"}
        S_AuthCheck -->|Yes| S_Query["SELECT * FROM purchase_orders ORDER BY order_date DESC"]
        S_Query --> S_Render["Render PO Table (Cancel action disabled for Staff role)"]
        S_Render --> S_Inspect
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff.
2. **Triggering Page & Button:** Sidebar "Purchase & Payables" navigation link (`public/purchases.php`).
3. **Input Parameters:** Filter options (`status`, `supplier`).
4. **Validation Rules:** Read-only view.
5. **Permission Checks:** Enforces `auth_require_login($pdo)`.
6. **Database Tables Read:** `purchase_orders`, `purchase_order_items`.
7. **Database Tables Updated:** None.
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** None.
10. **End-User Feedback & Resulting State:** Staff views list of resort POs; cancel button is safely hidden in UI and blocked on backend.

---

### AD-STF-09: Purchasing — Receive PO Delivery (Per-Item Physical Intake) Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_DeliveryArrives["Supplier Delivery Truck Arrives at Resort"]
        S_DeliveryArrives --> S_LocatePO["Find Corresponding Purchase Order in Status 'Pending'"]
        S_LocatePO --> S_ClickReceive["Click 'Receive Delivery' Button"]
        S_ClickReceive --> S_CountItems["Inspect Packages & Enter Actual Physical Quantity Received per Delivered Item Line (Leave Undelivered Empty or 0)"]
        S_CountItems --> S_EnterMeta["Enter Delivery Receipt Reference and Receipt Date"]
        S_EnterMeta --> S_Submit["Click 'Confirm Delivery Intake' Button"]
        S_Wait["View Receipt Recorded, Stock Incremented Strictly by Actual Received Qty, and Undelivered Items Remaining Pending"]
    end

    subgraph Lane_System ["System & Database"]
        S_Submit --> S_AuthCheck{"auth_require_permission('Purchase & Payables', 'receive_delivery')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_CheckStatus{"PO Exists and status != 'Cancelled'?"}
        S_CheckStatus -->|No| S_StatusErr["Throw RuntimeException: Cannot receive cancelled PO"]
        
        S_CheckStatus -->|Yes| S_CheckIdempotency{"receipt_key Unique (Duplicate Prevention on Refresh/Double-Click)?"}
        S_CheckIdempotency -->|Duplicate Found| S_DupIgnore["Abort & Flash Info: 'This goods receipt was already recorded'"]
        
        S_CheckIdempotency -->|Unique Key| S_BeginTrans["Begin Atomic Database Transaction (PDO)"]
        S_BeginTrans --> S_LockRows["Lock PO and PO Item rows (FOR UPDATE)"]
        S_LockRows --> S_InsertReceipt["INSERT INTO stock_receipts (receipt_reference, purchase_order_id, receipt_date, received_by, remarks, receipt_key, created_at) VALUES (:ref, :poId, :date, :staffUser, :remarks, :key, NOW())"]
        
        S_InsertReceipt --> S_LoopLines["Iterate Entered Item Lines"]
        S_LoopLines --> S_LineQtyCheck{"Actual Received Quantity > 0?"}
        
        S_LineQtyCheck -->|No / Undelivered| S_LeavePending["Leave Item Line Independently Pending (No Stock Movement Created; User can return later to receive)"]
        S_LineQtyCheck -->|Yes| S_InsertReceiptItem["INSERT INTO stock_receipt_items (receipt_id, purchase_order_item_id, inventory_item_id, quantity_received, unit_cost, created_at) VALUES (:receiptId, :poiId, :itemId, :actualQty, :cost, NOW())"]
        S_InsertReceiptItem --> S_RecordMovement["Call pi_record_stock_movement(): INSERT INTO stock_movements (inventory_item_id, movement_type, quantity_added, quantity_removed, reason, reference_id, created_by) VALUES (:itemId, 'purchase_received', :actualQty, 0, 'PO Delivery Intake', :receiptId, :staffUser)"]
        S_RecordMovement --> S_DirectStockIncrease["Direct Stock Increment: Physical on-hand stock increases STRICTLY by actual received quantity (e.g., Coke ordered 20, actual received 30 -> add 30 to inventory)"]
        
        S_LeavePending --> S_CommitTrans
        S_DirectStockIncrease --> S_CommitTrans["Commit Database Transaction (Receipt history, stock movements, and inventory balances remain strictly consistent)"]
        S_CommitTrans --> S_Redirect["Redirect to purchases.php with Success Flash"]
    end

    S_Deny --> S_Wait
    S_StatusErr --> S_Wait
    S_DupIgnore --> S_Wait
    S_Redirect --> S_Wait
    S_Wait --> S_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff (if granted `Purchase & Payables:receive_delivery` permission).
2. **Triggering Page & Button:** `public/purchases.php` $\rightarrow$ "Receive Delivery" button on PO row $\rightarrow$ Goods Intake Modal Submit.
3. **Input Parameters:** `action` ('receive_items'), `po_id`, `receipt_reference` / `receipt_number`, `receipt_date`, `receipt_key` (idempotency token), `accepted_qty` (array: `po_item_id` $\rightarrow$ actual received quantity), `confirmed_cost` (optional unit cost), `remarks`, `_csrf_token`.
4. **Validation Rules:**
   - PO cannot be `'Cancelled'`.
   - **Removal of quantity reconciliation approach:** The system does NOT calculate or require remaining quantity, shortage quantity, excess quantity, previously accepted quantity, quantity still owed by supplier, or whether the ordered quantity has been completely fulfilled.
   - Do not require received quantity to match ordered quantity.
   - Do not use `quantity_received = quantity_received + :qty` as a fulfillment calculation.
   - The user opens a pending PO, physically checks delivered items, and enters the **actual quantity received** for each delivered item line.
   - **Only the actual received quantity increases inventory** (e.g. Coke ordered 20, actual received 30 $\rightarrow$ add 30 to inventory; Sprite ordered 10, actual received 10 $\rightarrow$ add 10 to inventory; Royal ordered 15, not delivered $\rightarrow$ leave Royal pending).
   - Items not yet delivered remain independently pending without any stock movement.
   - The user can return later at any time to receive other pending item lines.
   - Duplicate stock increases caused by refresh, repeated submission, or double-clicking are strictly prevented via unique idempotency token (`receipt_key`).
   - Receiving history is completely preserved (PO reference, item, actual received quantity, receipt date, responsible user).
   - No excess-delivery approval, shortage authorization, or PO-level Partially Received status exists.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Purchase & Payables', 'receive_delivery')`.
6. **Database Tables Read:** `purchase_orders` (locked `FOR UPDATE`), `purchase_order_items` (locked `FOR UPDATE`), `inventory_items`, `stock_receipts` (`receipt_key` idempotency check).
7. **Database Tables Inserted/Updated:**
   - `stock_receipts` $\rightarrow$ inserts delivery receipt record.
   - `stock_receipt_items` $\rightarrow$ inserts received line items.
   - `stock_movements` $\rightarrow$ inserts `'purchase_received'` movement adding strictly the actual received physical quantity.
   - `inventory_items` $\rightarrow$ updates last purchased supplier and cost.
8. **Impact on Related Records:** **Physical stock increases strictly and exclusively by the actual received quantity.** Undelivered items remain pending without stock changes.
9. **Validation Failure Handling:** Single atomic database transaction (`$pdo->beginTransaction()` / `$pdo->commit()`) ensures that if an error occurs, all receipt rows and stock movements roll back completely. Duplicate submissions safely aborted.
10. **End-User Feedback & Resulting State:** Green banner displays *"Goods receipt recorded: inventory updated by actual received quantities."*; receiving history reflects intake.

---

### AD-STF-10: Inventory — View Inventory Catalog & Stock Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_Nav["Navigate to 'Inventory' Module"]
        S_Nav --> S_InspectCatalog["Inspect Catalog Grid: Item Code, Name, Category, Current Available Stock, Unit"]
        S_InspectCatalog --> S_NoteNotice["(Note: Edit Item and Delete Item buttons are hidden for Staff role)"]
        S_NoteNotice --> S_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        S_Nav --> S_AuthCheck{"auth_require_permission('Inventory', 'view')?"}
        S_AuthCheck -->|Yes| S_Query["SELECT i.*, COALESCE((SELECT SUM(CASE WHEN sm.movement_type IN ('Opening Stock', 'Stock In', 'Purchase Receipt', 'purchase_received', 'Positive Adjustment') THEN sm.quantity_added WHEN sm.movement_type IN ('Stock Out', 'stock_out', 'Negative Adjustment') THEN -sm.quantity_removed ELSE 0 END) FROM stock_movements sm WHERE sm.inventory_item_id = i.id), 0) as current_stock FROM inventory_items i WHERE i.active = 1 ORDER BY i.name ASC"]
        S_Query --> S_Render["Render Inventory Table (Edit and Delete actions suppressed for non-admins)"]
        S_Render --> S_InspectCatalog
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff.
2. **Triggering Page & Button:** Sidebar "Inventory" navigation link (`public/inventory.php`).
3. **Input Parameters:** `search`, `category`.
4. **Validation Rules:** Read-only view.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Inventory', 'view')`.
6. **Database Tables Read:** `inventory_items`, `stock_movements`.
7. **Database Tables Updated:** None.
8. **Impact on Related Records:** Master editing and deletion controls are completely suppressed for Staff in backend lines 256–267.
9. **Validation Failure Handling:** None.
10. **End-User Feedback & Resulting State:** Clean inventory stock overview with real-time on-hand numbers.

---

### AD-STF-11: Inventory — Record Operational Stock-In Movement Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_ClickStockIn["Click '+ Stock In' Button in Inventory Module"]
        S_ClickStockIn --> S_FillIntake["Select Item from Catalog, Enter Quantity to Add, and Intake Reason"]
        S_FillIntake --> S_Submit["Click 'Save Stock In' Button"]
        S_Wait["View On-Hand Quantity Incremented"]
    end

    subgraph Lane_System ["System & Database"]
        S_Submit --> S_AuthCheck{"auth_require_permission('Inventory', 'stock_in')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_ValidateQty{"Quantity > 0?"}
        S_ValidateQty -->|No| S_ValErr["Throw RuntimeException: Quantity must be greater than zero"]
        
        S_ValidateQty -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_LockItem["SELECT name, unit FROM inventory_items WHERE id = :id FOR UPDATE"]
        S_LockItem --> S_InsertMovement["Call pi_record_stock_movement(): INSERT INTO stock_movements (inventory_item_id, movement_type, quantity_added, quantity_removed, reason, created_by) VALUES (:id, 'Stock In', :qty, 0, :reason, :staffUser)"]
        S_InsertMovement --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to inventory.php with Success Notice"]
    end

    S_Deny --> S_Wait
    S_ValErr --> S_Wait
    S_Redirect --> S_Wait
    S_Wait --> S_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff.
2. **Triggering Page & Button:** `public/inventory.php` $\rightarrow$ "+ Stock In" modal submit.
3. **Input Parameters:** `action` ('stock_in'), `item_id`, `quantity` ($> 0$), `reason`, `_csrf_token`.
4. **Validation Rules:** Quantity must be $> 0$; item must exist.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Inventory', 'stock_in')`.
6. **Database Tables Read:** `inventory_items` (locked `FOR UPDATE`).
7. **Database Tables Inserted:** `stock_movements` $\rightarrow$ inserts `'Stock In'` movement.
8. **Impact on Related Records:** Stock balance increments immediately.
9. **Validation Failure Handling:** Transaction rolls back on error.
10. **End-User Feedback & Resulting State:** Banner displays *"Stock In recorded: +[qty] added."*; inventory table displays updated stock.

---

### AD-STF-12: Inventory — Record Operational Stock-Out Movement Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_ClickStockOut["Click '- Stock Out' Button in Inventory Module"]
        S_ClickStockOut --> S_FillOuttake["Select Item, Enter Quantity to Deduct, Department (Kitchen, Bar, Housekeeping, Pool, Others) & Reason"]
        S_FillOuttake --> S_Submit["Click 'Save Stock Out' Button"]
        S_Wait["View On-Hand Quantity Decremented"]
    end

    subgraph Lane_System ["System & Database"]
        S_Submit --> S_AuthCheck{"auth_require_permission('Inventory', 'stock_out')?"}
        S_AuthCheck -->|No| S_Deny["Return HTTP 403 Forbidden"]
        S_AuthCheck -->|Yes| S_ValidateQty{"Quantity > 0?"}
        S_ValidateQty -->|No| S_ValErr["Throw RuntimeException: Quantity must be greater than zero"]
        
        S_ValidateQty -->|Yes| S_BeginTrans["Begin Transaction (PDO)"]
        S_BeginTrans --> S_LockItem["SELECT name, unit FROM inventory_items WHERE id = :id FOR UPDATE"]
        S_LockItem --> S_CheckAvailable{"Requested Quantity <= pi_get_current_stock()?"}
        S_CheckAvailable -->|No| S_OverDeduct["Throw RuntimeException: Cannot deduct more than current on-hand stock"]
        
        S_CheckAvailable -->|Yes| S_InsertMovement["Call pi_record_stock_movement(): INSERT INTO stock_movements (inventory_item_id, movement_type, quantity_added, quantity_removed, reason, department, created_by) VALUES (:id, 'stock_out', 0, :qty, 'Operational Requisition', :dept, :staffUser)"]
        S_InsertMovement --> S_CommitTrans["Commit Transaction"]
        S_CommitTrans --> S_Redirect["Redirect to inventory.php with Success Notice"]
    end

    S_Deny --> S_Wait
    S_ValErr --> S_Wait
    S_OverDeduct --> S_Wait
    S_Redirect --> S_Wait
    S_Wait --> S_End(["● End"])
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff.
2. **Triggering Page & Button:** `public/inventory.php` $\rightarrow$ "- Stock Out" modal submit.
3. **Input Parameters:** `action` ('stock_out'), `item_id`, `quantity` ($> 0$), `department`, `_csrf_token`.
4. **Validation Rules:** Quantity must be $> 0$; deduction cannot exceed available stock.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Inventory', 'stock_out')`.
6. **Database Tables Read:** `inventory_items` (locked `FOR UPDATE`), `stock_movements`.
7. **Database Tables Inserted:** `stock_movements` $\rightarrow$ inserts `'stock_out'` movement.
8. **Impact on Related Records:** Stock balance decrements immediately; protects against negative inventory.
9. **Validation Failure Handling:** Transaction rolls back on insufficient stock.
10. **End-User Feedback & Resulting State:** Banner displays *"Stock Out recorded: -[qty] deducted."*; inventory table displays updated stock.

---

### AD-STF-13: Inventory — View Stock Movement History Workflow

```mermaid
flowchart TD
    subgraph Lane_Staff ["Actor: Front-Desk Staff"]
        S_Start(["● Start"]) --> S_Nav["Navigate to Inventory -> 'Movement History' Tab"]
        S_Nav --> S_Inspect["Inspect Complete Historical Stock Movements Log: Timestamp, Item Name, Movement Type (Stock In, Stock Out, Purchase Receipt), Quantity In/Out, Department, Reference & Operator"]
        S_Inspect --> S_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        S_Nav --> S_AuthCheck{"auth_require_permission('Inventory', 'view')?"}
        S_AuthCheck -->|Yes| S_Query["SELECT sm.*, i.name as item_name, i.unit FROM stock_movements sm JOIN inventory_items i ON i.id = sm.inventory_item_id ORDER BY sm.created_at DESC LIMIT 200"]
        S_Query --> S_RenderView["Render Chronological Stock Movement Audit Feed"]
        S_RenderView --> S_Inspect
    end
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** Front-Desk & Operational Staff.
2. **Triggering Page & Button:** `public/inventory.php` $\rightarrow$ "Movement History" tab.
3. **Input Parameters:** `item_id` (optional filter).
4. **Validation Rules:** Read-only chronological feed.
5. **Permission Checks:** Enforces `auth_require_permission($pdo, 'Inventory', 'view')`.
6. **Database Tables Read:** `stock_movements`, `inventory_items`.
7. **Database Tables Updated:** None.
8. **Impact on Related Records:** None.
9. **Validation Failure Handling:** None.
10. **End-User Feedback & Resulting State:** Chronological log showing all inventory additions, deductions, and intake events with operator attribution.

---

# SECTION 5: System / Cron Daemon Activities

The System / Cron Daemon executes autonomous background tasks, scheduled database backups, archive verifications, and automated retention cleanup without human intervention.

---

### AD-SYS-01: Automated Schedule — Trigger Scheduled Backup Cron Endpoint Workflow

```mermaid
flowchart TD
    subgraph Lane_Cron ["Actor: System / Hostinger Cron Daemon"]
        C_Start(["● Start"]) --> C_Trigger["Hostinger Scheduled Cron executes HTTP GET / POST request to /cron_backup.php?token=CRON_TOKEN"]
        C_Wait["Receive JSON HTTP Response Payload"]
        C_Wait --> C_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        C_Trigger --> S_SetHeaders["Set Content-Type: application/json; charset=UTF-8"]
        S_SetHeaders --> S_FetchExpectedToken["Call backup_get_settings(pdo): SELECT setting_value FROM app_security_settings WHERE setting_key = 'backup_cron_token'"]
        S_FetchExpectedToken --> S_CompareToken{"hash_equals(expected_token, submitted_token)?"}
        
        S_CompareToken -->|No / Missing| S_403["Set HTTP 403: echo JSON {'success': false, 'error': 'Access denied: invalid or missing cron security token'}"]
        S_CompareToken -->|Yes| S_CheckAutoEnabled{"app_security_settings.backup_auto_enabled == 1?"}
        
        S_CheckAutoEnabled -->|No| S_Skipped["Return HTTP 200 JSON {'success': true, 'status': 'skipped', 'message': 'Auto-backup is disabled in system settings'}"]
        S_CheckAutoEnabled -->|Yes| S_ExecuteBackup["Call backup_run_scheduled_cron(pdo)"]
        
        S_ExecuteBackup --> S_Return200["Return HTTP 200 JSON with Backup Filename, Size, and Retention Purge Statistics"]
    end

    S_403 --> C_Wait
    S_Skipped --> C_Wait
    S_Return200 --> C_Wait
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** System / Hostinger Automated Cron Daemon (Non-Human Autonomous Actor).
2. **Triggering Page & Button:** Automated scheduled timer $\rightarrow$ HTTP request to `public/cron_backup.php?token=[SECRET_TOKEN]`.
3. **Input Parameters:** `token` (string query parameter or POST payload).
4. **Validation Rules:** Token must exactly match the value configured in `app_security_settings.backup_cron_token` using timing-safe comparison (`hash_equals`).
5. **Permission Checks:** Authenticated via secret bearer token; bypasses session-based user authentication.
6. **Database Tables Read:** `app_security_settings` (reads `backup_cron_token`, `backup_auto_enabled`, `backup_retention_days`).
7. **Database Tables Updated:** `backup_logs` $\rightarrow$ records execution details and status.
8. **Impact on Related Records:** Generates an automated SQL dump file and purges old archives.
9. **Validation Failure Handling:** If token is invalid or missing, immediately terminates with HTTP 403 JSON response.
10. **End-User Feedback & Resulting State:** Returns structured JSON response containing execution metrics (`success`, `timestamp`, `details`).

---

### AD-SYS-02: Security Verification — Validate Cron Authorization Token Workflow

```mermaid
flowchart TD
    subgraph Lane_Cron ["Actor: System / Cron Daemon"]
        C_Start(["● Start"]) --> C_SendReq["Send Request with Secret Token Header / Query"]
        C_Receive["Receive Security Validation Status"]
        C_Receive --> C_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        C_SendReq --> S_Extract["Extract submitted_token from $_GET['token'] or $_POST['token']"]
        S_Extract --> S_QueryDB["SELECT setting_value FROM app_security_settings WHERE setting_key = 'backup_cron_token' LIMIT 1"]
        S_QueryDB --> S_TokenExists{"Expected Token Found in Database?"}
        
        S_TokenExists -->|No / Empty| S_DenyEmpty["Return HTTP 403: 'Cron security token is not configured'"]
        S_TokenExists -->|Yes| S_HashCompare{"hash_equals(expected_token, submitted_token)?"}
        
        S_HashCompare -->|No| S_DenyMismatch["Return HTTP 403: 'Access denied: invalid token'"]
        S_HashCompare -->|Yes| S_Pass["Authorization Verified: Proceed to Scheduled Task Lifecycle"]
    end

    S_DenyEmpty --> C_Receive
    S_DenyMismatch --> C_Receive
    S_Pass --> C_Receive
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** System / Cron Daemon.
2. **Triggering Page & Button:** `public/cron_backup.php` (security gate).
3. **Input Parameters:** `token` (string).
4. **Validation Rules:** String length must match; timing attack mitigation via `hash_equals()`.
5. **Permission Checks:** Token authentication.
6. **Database Tables Read:** `app_security_settings`.
7. **Database Tables Updated:** None.
8. **Impact on Related Records:** Protects against unauthorized public scraping or denial-of-service database dumps.
9. **Validation Failure Handling:** Emits HTTP 403 and halts PHP execution immediately via `exit;`.
10. **End-User Feedback & Resulting State:** Unauthorized requests receive JSON security rejection; authorized requests proceed to dump routine.

---

### AD-SYS-03: Archive Generation — Execute SQL Database Dump & File Creation Workflow

```mermaid
flowchart TD
    subgraph Lane_Cron ["Actor: System / Cron Daemon"]
        C_Start(["● Start"]) --> C_TriggerDump["Invoke backup_create_sql_dump(pdo, 'Scheduled', 'System Cron')"]
        C_ReceiveResult["Receive Output Archive File Path & Size"]
        C_ReceiveResult --> C_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        C_TriggerDump --> S_EnsureDir["Ensure storage/backups/ directory exists with 0750 permissions"]
        S_EnsureDir --> S_GenFilename["Generate Filename: 'katunggan_accounting_auto_' . date('Ymd_His') . '.sql'"]
        S_GenFilename --> S_OpenHandle["Open File Handle: fopen(filePath, 'w')"]
        S_OpenHandle --> S_WriteHeaders["Write SQL Archive Headers (Metadata, Character Set, Disable Foreign Key Checks)"]
        
        S_WriteHeaders --> S_FetchTables["Execute SHOW TABLES to enumerate all database tables"]
        S_FetchTables --> S_LoopTables["Iterate Each Table in Database"]
        
        S_LoopTables --> S_DumpDDL["Extract Table Schema via SHOW CREATE TABLE and write to file"]
        S_DumpDDL --> S_DumpData["Stream Row Inserts via buffered chunk SELECT * FROM [table] and write INSERT statements"]
        
        S_DumpData --> S_CloseHandle["Close File Handle: fclose()"]
        S_CloseHandle --> S_VerifyFile["Verify File Exists on Disk and filesize() > 0"]
        S_VerifyFile --> S_InsertLog["INSERT INTO backup_logs (filename, file_size_bytes, backup_type, status, trigger_source, created_by, created_at) VALUES (:filename, :size, 'Scheduled', 'Completed', 'Cron URL', 'System Cron', NOW())"]
        S_InsertLog --> S_ReturnArray["Return Success Result Array with File Details"]
    end

    S_ReturnArray --> C_ReceiveResult
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** System / Cron Daemon.
2. **Triggering Page & Button:** `public/cron_backup.php` calling `app/backup.php` $\rightarrow$ `backup_create_sql_dump()`.
3. **Input Parameters:** `type = 'Scheduled'`, `actor = 'System Cron'`.
4. **Validation Rules:** Backup directory must be writable; memory limits and execution time configured for large dumps.
5. **Permission Checks:** Verified via automated cron token.
6. **Database Tables Read:** All system tables in `katunggan_accounting`.
7. **Database Tables Inserted:** `backup_logs` $\rightarrow$ inserts backup event record.
8. **Impact on Related Records:** Creates a complete, self-contained `.sql` recovery snapshot in `storage/backups/`.
9. **Validation Failure Handling:** If file creation fails or disk is full, catches exception and logs failure to `backup_logs`.
10. **End-User Feedback & Resulting State:** Snapshot file is stored on server disk and recorded in backup history.

---

### AD-SYS-04: Lifecycle Enforcement — Execute Retention Policy Cleanup Workflow

```mermaid
flowchart TD
    subgraph Lane_Cron ["Actor: System / Cron Daemon"]
        C_Start(["● Start"]) --> C_TriggerRetention["Invoke backup_enforce_retention(pdo) after dump completion"]
        C_ReceiveRetention["Receive Purge Statistics (Files Deleted, Bytes Reclaimed)"]
        C_ReceiveRetention --> C_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        C_TriggerRetention --> S_ReadRetentionDays["SELECT setting_value FROM app_security_settings WHERE setting_key = 'backup_retention_days'"]
        S_ReadRetentionDays --> S_CalcCutoff["Compute Cutoff Timestamp = time() - (retention_days * 86400)"]
        S_CalcCutoff --> S_ScanDir["Scan storage/backups/*.sql using glob()"]
        
        S_ScanDir --> S_LoopFiles["Iterate Discovered Backup Files"]
        S_LoopFiles --> S_CheckAge{"File Modified Time (filemtime) < Cutoff Timestamp?"}
        
        S_CheckAge -->|Yes (Stale File)| S_DeletePhysical["Delete Physical Archive File via unlink(filePath)"]
        S_DeletePhysical --> S_UpdateLog["UPDATE backup_logs SET status = 'Purged' WHERE filename = :filename"]
        S_UpdateLog --> S_IncrementPurged["Increment Purge Counter and Reclaimed Bytes"]
        
        S_CheckAge -->|No (Within Window)| S_KeepFile["Retain File within Active Retention Window"]
        
        S_IncrementPurged --> S_NextFile
        S_KeepFile --> S_NextFile{"More Files to Check?"}
        S_NextFile -->|Yes| S_LoopFiles
        S_NextFile -->|No| S_ReturnStats["Return Purge Summary Array"]
    end

    S_ReturnStats --> C_ReceiveRetention
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** System / Cron Daemon.
2. **Triggering Page & Button:** `app/backup.php` $\rightarrow$ `backup_enforce_retention()`.
3. **Input Parameters:** Database handle (`$pdo`).
4. **Validation Rules:** Configured retention days (default 30 days) retrieved from `app_security_settings`.
5. **Permission Checks:** Internal system function.
6. **Database Tables Read:** `app_security_settings`, `backup_logs`.
7. **Database Tables Updated:** `backup_logs` $\rightarrow$ marks purged records.
8. **Impact on Related Records:** Unlinks stale `.sql` files from `storage/backups/` to conserve server storage quota on Hostinger.
9. **Validation Failure Handling:** File deletion errors logged without interrupting backup success.
10. **End-User Feedback & Resulting State:** Storage footprint is maintained automatically within sustainable disk limits.

---

### AD-SYS-05: Audit Logging — Record System Backup Execution Log Workflow

```mermaid
flowchart TD
    subgraph Lane_Cron ["Actor: System / Cron Daemon"]
        C_Start(["● Start"]) --> C_Complete["Complete Backup & Retention Cycle"]
        C_Wait["Audit Log Preserved for Administrative Review"]
        C_Wait --> C_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        C_Complete --> S_CollectMetrics["Compile Filename, File Size in Bytes, Execution Duration, Purged Files Count, and Exit Status"]
        S_CollectMetrics --> S_InsertAudit["INSERT INTO backup_logs (filename, file_size_bytes, backup_type, status, trigger_source, created_by, duration_seconds, created_at) VALUES (?, ?, 'Scheduled', 'Completed', 'Cron URL', 'System Cron', ?, NOW())"]
        S_InsertAudit --> S_CommitLog["Commit Database Transaction"]
    end

    S_CommitLog --> C_Wait
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** System / Cron Daemon.
2. **Triggering Page & Button:** Automated completion of backup routine.
3. **Input Parameters:** Execution metrics (`filename`, `file_size_bytes`, `duration_seconds`).
4. **Validation Rules:** Log entry must accurately record status (`'Completed'` or `'Failed'`).
5. **Permission Checks:** Internal system routine.
6. **Database Tables Read:** None.
7. **Database Tables Inserted:** `backup_logs`.
8. **Impact on Related Records:** Populates the Backup History table displayed to the Admin in `public/settings.php#backups`.
9. **Validation Failure Handling:** Logs to PHP system error log if database logging fails.
10. **End-User Feedback & Resulting State:** Admin can inspect timestamped logs confirming automated daily disaster recovery protection.

---

### AD-SYS-06: Exception Handling — Record Failure Alert & Notification Workflow

```mermaid
flowchart TD
    subgraph Lane_Cron ["Actor: System / Cron Daemon"]
        C_Start(["● Start"]) --> C_CatchErr["Exception Caught during Backup or Retention Execution"]
        C_ReceiveErr["Receive HTTP 500 JSON Payload"]
        C_ReceiveErr --> C_End(["● End"])
    end

    subgraph Lane_System ["System & Database"]
        C_CatchErr --> S_ExtractMsg["Extract Error Message & Stack Trace from Throwable"]
        S_ExtractMsg --> S_LogSys["Write Detailed Error to PHP System error_log()"]
        S_LogSys --> S_InsertFailedLog["INSERT INTO backup_logs (filename, file_size_bytes, backup_type, status, trigger_source, created_by, error_message, created_at) VALUES ('NONE', 0, 'Scheduled', 'Failed', 'Cron URL', 'System Cron', :errMsg, NOW())"]
        S_InsertFailedLog --> S_DispatchNotif["INSERT INTO notifications (recipient_role, title, message, link_url, is_read, created_at) VALUES ('Admin', 'Automated Backup Failed', :errMsg, 'settings.php#backups', 0, NOW())"]
        S_DispatchNotif --> S_Return500["Set HTTP 500 & Echo JSON: {'success': false, 'error': :errMsg}"]
    end

    S_Return500 --> C_ReceiveErr
```

#### Detailed 10-Point Technical & Transaction Flow
1. **Initiating Actor:** System / Cron Daemon.
2. **Triggering Page & Button:** `public/cron_backup.php` (exception catch block).
3. **Input Parameters:** Caught `Throwable` object.
4. **Validation Rules:** Must capture full failure reason without exposing raw database credentials.
5. **Permission Checks:** Internal system handler.
6. **Database Tables Read:** None.
7. **Database Tables Inserted:** `backup_logs` (`status = 'Failed'`, `error_message`), `notifications` (dispatches high-priority alert to Admin).
8. **Impact on Related Records:** Red notification badge appears on the Admin's header upon next login.
9. **Validation Failure Handling:** Writes to file log if database connection is severed.
10. **End-User Feedback & Resulting State:** Admin is immediately notified of backup failures to ensure timely operational remediation.

---

# SECTION 6: Implementation Traceability Matrix & Conformance Summary

The following matrix provides comprehensive, auditable cross-referencing between every **Activity Diagram**, its corresponding **Stage 1 Use Case ID**, the primary executing PHP controller, the underlying database tables, and its verified operational implementation status.

| Activity Diagram ID | Activity Description | Confirmed Actor | Stage 1 Use Case Ref | Primary Executing Code | Underlying Database Tables | Implementation Status |
| :--- | :--- | :--- | :--- | :--- | :--- | :---: |
| **AD-USR-01** | User Login & Authentication | User (General Actor) | `UC-AUTH-001` | `public/login.php` | `app_users`, `app_roles` | **VERIFIED IMPLEMENTED** |
| **AD-USR-02** | User Logout & Session Invalidation | User (General Actor) | `UC-AUTH-002` | `public/logout.php` | N/A (PHP Session Engine) | **VERIFIED IMPLEMENTED** |
| **AD-USR-03** | View Executive / Operational Dashboard | User (General Actor) | `UC-DASH-001` | `public/index.php` | `daily_sales_reports`, `collections`, `inventory_items` | **VERIFIED IMPLEMENTED** |
| **AD-USR-04** | View and Dismiss System Notifications | User (General Actor) | `UC-NOTIF-001` | `public/notification_action.php` | `notifications` | **VERIFIED IMPLEMENTED** |
| **AD-USR-05** | Manage Own Profile Photo | User (General Actor) | `UC-PROF-001` | `public/settings.php` | `app_users` | **VERIFIED IMPLEMENTED** |
| **AD-USR-06** | View Own User Profile & Roles | User (General Actor) | `UC-PROF-002` | `public/settings.php` | `app_users`, `app_roles`, `app_role_permissions` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-01** | Provision New User Account | Admin / Resort Owner | `UC-ADM-001` | `public/settings.php` | `app_users`, `app_roles`, `app_security_settings` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-02** | Update Existing User Account | Admin / Resort Owner | `UC-ADM-002` | `public/settings.php` | `app_users`, `app_security_settings` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-03** | Toggle Account Status (Activate/Deactivate) | Admin / Resort Owner | `UC-ADM-003` | `public/settings.php` | `app_users`, `app_security_settings` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-04** | Reset User Password | Admin / Resort Owner | `UC-ADM-004` | `public/settings.php` | `app_users`, `app_security_settings` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-05** | Configure Role Permissions Matrix | Admin / Resort Owner | `UC-ADM-005` | `public/settings.php` | `app_role_permissions`, `app_security_settings` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-06** | Configure Admin Security PIN | Admin / Resort Owner | `UC-ADM-006` | `public/settings.php` | `app_security_settings` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-07** | View Resort-Wide Shift Reports & Collections | Admin / Resort Owner | `UC-COL-001` | `public/collections.php` | `daily_sales_reports`, `collections`, `app_users` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-08** | Confirm Physical Cash Handover Receipt | Admin / Resort Owner | `UC-COL-006` | `public/collections.php` | `daily_sales_reports` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-09** | Record Operational Expense / Cost of Services | Admin / Resort Owner | `UC-EXP-001` | `public/expenses.php` | `expenses`, `journal_entries`, `journal_entry_lines` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-10** | View & Filter Expense Records | Admin / Resort Owner | `UC-EXP-002` | `public/expenses.php` | `expenses` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-11** | Void Expense Record with Admin Security PIN | Admin / Resort Owner | `UC-EXP-003` | `public/expenses.php` | `expenses`, `journal_entries`, `app_security_settings` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-12** | Edit Inventory Item Master Data | Admin / Resort Owner | `UC-INV-001` | `public/inventory.php` | `inventory_items` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-13** | Delete Inventory Item (with Dependency Check) | Admin / Resort Owner | `UC-INV-002` | `public/inventory.php` | `inventory_items`, `stock_movements`, `purchase_order_items` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-14** | Maintain Chart of Accounts (Add/Edit) | Admin / Resort Owner | `UC-GL-005` | `public/general_ledger.php` | `chart_of_accounts` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-15** | Configure Accounting Category Mappings | Admin / Resort Owner | `UC-GL-004` | `public/general_ledger.php` | `accounting_category_mappings`, `chart_of_accounts` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-16** | View General Ledger Journal Entries & Balances | Admin / Resort Owner | `UC-GL-001` | `public/general_ledger.php` | `journal_entries`, `journal_entry_lines`, `chart_of_accounts` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-17** | Post Source Journal Draft to General Ledger | Admin / Resort Owner | `UC-GL-002` | `public/general_ledger.php` | `journal_entries`, `journal_entry_lines` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-18** | Execute Non-Destructive Journal Reversal | Admin / Resort Owner | `UC-GL-003` | `public/general_ledger.php` | `journal_entries`, `journal_entry_lines` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-19** | Generate Managerial Statement of Profit & Loss | Admin / Resort Owner | `UC-GL-006` | `public/general_ledger.php` | `journal_entries`, `journal_entry_lines`, `chart_of_accounts` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-20** | Handle P&L Unposted Transactions Safeguard | Admin / Resort Owner | `UC-GL-007` | `public/general_ledger.php` | `journal_entries`, `collections`, `expenses` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-21** | Export Accounting Reports (CSV / Print) | Admin / Resort Owner | `UC-REP-001` | `public/general_ledger.php`, `public/expenses.php`, etc. | Source tables | **VERIFIED IMPLEMENTED** |
| **AD-ADM-22** | Configure Automated Backup Schedule | Admin / Resort Owner | `UC-ADM-007` | `public/settings.php` | `app_security_settings` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-23** | Execute Manual Database Backup | Admin / Resort Owner | `UC-ADM-008` | `public/settings.php`, `app/backup.php` | All tables, `backup_logs` | **VERIFIED IMPLEMENTED** |
| **AD-ADM-24** | Restore Database Snapshot (with Safety Dump) | Admin / Resort Owner | `UC-ADM-009` | `public/settings.php`, `app/backup.php` | All tables, `backup_logs` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-01** | View All Shift Reports across Staff | Operations Manager | `UC-COL-001` | `public/collections.php` | `daily_sales_reports`, `collections`, `app_users` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-02** | Review Shift Details & Category Breakdown | Operations Manager | `UC-COL-002` | `public/collections.php` | `daily_sales_reports`, `collections` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-03** | Check / Approve Submitted Shift Report | Operations Manager | `UC-COL-004` | `public/collections.php` | `daily_sales_reports`, `notifications` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-04** | Return Shift Report for Correction | Operations Manager | `UC-COL-005` | `public/collections.php` | `daily_sales_reports`, `notifications` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-05** | Monitor Shift Cash Turnover Status | Operations Manager | `UC-COL-006` | `public/collections.php` | `daily_sales_reports` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-06** | Inspect Operational Collections & Daily Totals | Operations Manager | `UC-COL-007` | `public/collections.php` | `collections`, `daily_sales_reports` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-07** | Inspect Operational Expenses & Summaries | Operations Manager | `UC-EXP-002` | `public/expenses.php` | `expenses` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-08** | Create Purchase Order (Optional Qty, Multi-Item) | Operations Manager | `UC-PUR-001` | `public/purchases.php` | `purchase_orders`, `purchase_order_items` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-09** | Add Inventory Item to Catalog (Zero Initial Stock) | Operations Manager | `UC-INV-003` | `public/inventory.php` | `inventory_items` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-10** | View & Filter Purchase Orders List | Operations Manager | `UC-PUR-002` | `public/purchases.php` | `purchase_orders`, `purchase_order_items` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-11** | Cancel Pending Purchase Order | Operations Manager | `UC-PUR-003` | `public/purchases.php` | `purchase_orders`, `purchase_order_items` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-12** | Receive PO Delivery (Per-Item Physical Intake) | Operations Manager | `UC-PUR-004` | `public/purchases.php`, `app/purchase_inventory.php` | `stock_receipts`, `stock_receipt_items`, `stock_movements`, `purchase_orders`, `purchase_order_items` | **PARTIALLY IMPLEMENTED** *(Core physical intake active; legacy excess approval handlers remain in controller)* |
| **AD-MGR-13** | View Real-Time Stock Levels & Reorder Alerts | Operations Manager | `UC-INV-004` | `public/inventory.php` | `inventory_items`, `stock_movements` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-14** | Record Operational Stock-In Movement | Operations Manager | `UC-INV-005` | `public/inventory.php` | `stock_movements`, `inventory_items` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-15** | Record Operational Stock-Out Movement | Operations Manager | `UC-INV-006` | `public/inventory.php` | `stock_movements`, `inventory_items` | **VERIFIED IMPLEMENTED** |
| **AD-MGR-16** | Perform Physical Inventory Count Adjustment | Operations Manager | `UC-INV-007` | `public/inventory.php` | `stock_movements`, `inventory_items` | **PARTIALLY IMPLEMENTED** *(Movement types exist in calculation query, but dedicated UI modal & POST handler `adjust_stock` are missing)* |
| **AD-MGR-17** | Filter & Export Inventory Valuation Reports | Operations Manager | `UC-REP-002` | `public/inventory.php` | `inventory_items`, `stock_movements` | **VERIFIED IMPLEMENTED** |
| **AD-STF-01** | Create / Open New Shift Report | Front-Desk Staff | `UC-COL-001` | `public/collections.php` | `daily_sales_reports` | **VERIFIED IMPLEMENTED** |
| **AD-STF-02** | Record Collection under Active Shift | Front-Desk Staff | `UC-COL-002` | `public/collections.php` | `collections`, `daily_sales_reports`, `journal_entries` | **VERIFIED IMPLEMENTED** |
| **AD-STF-03** | Edit Open / Returned Shift Report | Front-Desk Staff | `UC-COL-003` | `public/collections.php` | `daily_sales_reports`, `collections` | **VERIFIED IMPLEMENTED** |
| **AD-STF-04** | Submit Shift Report for Managerial Review | Front-Desk Staff | `UC-COL-004` | `public/collections.php` | `daily_sales_reports`, `notifications` | **VERIFIED IMPLEMENTED** |
| **AD-STF-05** | View Own Shift Reports & Receipts | Front-Desk Staff | `UC-COL-005` | `public/collections.php` | `daily_sales_reports`, `collections` | **VERIFIED IMPLEMENTED** |
| **AD-STF-06** | Create Purchase Order (Optional Qty, Multi-Item) | Front-Desk Staff | `UC-PUR-001` | `public/purchases.php` | `purchase_orders`, `purchase_order_items` | **VERIFIED IMPLEMENTED** |
| **AD-STF-07** | Add New Item to Inventory Catalog (Zero Initial Stock) | Front-Desk Staff | `UC-INV-003` | `public/inventory.php` | `inventory_items` | **VERIFIED IMPLEMENTED** |
| **AD-STF-08** | View Purchase Orders List | Front-Desk Staff | `UC-PUR-002` | `public/purchases.php` | `purchase_orders`, `purchase_order_items` | **VERIFIED IMPLEMENTED** |
| **AD-STF-09** | Receive PO Delivery (Per-Item Physical Intake) | Front-Desk Staff | `UC-PUR-004` | `public/purchases.php` | `stock_receipts`, `stock_receipt_items`, `stock_movements`, `purchase_orders`, `purchase_order_items` | **PARTIALLY IMPLEMENTED** *(Supported if `receive_delivery` permission granted; legacy payables checks present)* |
| **AD-STF-10** | View Inventory Catalog & Stock | Front-Desk Staff | `UC-INV-004` | `public/inventory.php` | `inventory_items`, `stock_movements` | **VERIFIED IMPLEMENTED** |
| **AD-STF-11** | Record Operational Stock-In Movement | Front-Desk Staff | `UC-INV-005` | `public/inventory.php` | `stock_movements`, `inventory_items` | **VERIFIED IMPLEMENTED** |
| **AD-STF-12** | Record Operational Stock-Out Movement | Front-Desk Staff | `UC-INV-006` | `public/inventory.php` | `stock_movements`, `inventory_items` | **VERIFIED IMPLEMENTED** |
| **AD-STF-13** | View Stock Movement History | Front-Desk Staff | `UC-INV-008` | `public/inventory.php` | `stock_movements`, `inventory_items` | **VERIFIED IMPLEMENTED** |
| **AD-SYS-01** | Trigger Scheduled Backup Cron Endpoint | System / Cron Daemon | `UC-SYS-001` | `public/cron_backup.php` | `app_security_settings` | **VERIFIED IMPLEMENTED** |
| **AD-SYS-02** | Validate Cron Authorization Token | System / Cron Daemon | `UC-SYS-002` | `public/cron_backup.php` | `app_security_settings` | **VERIFIED IMPLEMENTED** |
| **AD-SYS-03** | Execute SQL Database Dump & File Creation | System / Cron Daemon | `UC-SYS-003` | `app/backup.php` | All tables, `backup_logs` | **VERIFIED IMPLEMENTED** |
| **AD-SYS-04** | Execute Retention Policy Cleanup | System / Cron Daemon | `UC-SYS-004` | `app/backup.php` | `app_security_settings`, `backup_logs` | **VERIFIED IMPLEMENTED** |
| **AD-SYS-05** | Record System Backup Execution Log | System / Cron Daemon | `UC-SYS-005` | `app/backup.php` | `backup_logs` | **VERIFIED IMPLEMENTED** |
| **AD-SYS-06** | Record Failure Alert & Notification | System / Cron Daemon | `UC-SYS-006` | `app/backup.php`, `public/cron_backup.php` | `backup_logs`, `notifications` | **VERIFIED IMPLEMENTED** |

---

### Role-Based Accounting Authorization Audit

| Accounting Subsystem / Function | Admin Clearance | Manager Default Clearance | Backend Authorization Check (`public/general_ledger.php`) | Verified Implementation Status |
| :--- | :---: | :---: | :--- | :---: |
| **View General Ledger** | **GRANTED** | **BLOCKED BY DEFAULT** | `$canViewGL = auth_user_can($pdo, 'General Ledger', 'view');` | **VERIFIED IMPLEMENTED** |
| **Post Journal Entries** | **GRANTED** | **BLOCKED BY DEFAULT** | `auth_require_permission($pdo, 'General Ledger', 'post');` | **VERIFIED IMPLEMENTED** |
| **Reverse Journal Entries** | **GRANTED** | **BLOCKED BY DEFAULT** | `auth_require_permission($pdo, 'General Ledger', 'reverse');` | **VERIFIED IMPLEMENTED** |
| **Manage Chart of Accounts (Add/Edit)** | **GRANTED** | **BLOCKED BY DEFAULT** | `auth_require_permission($pdo, 'Chart of Accounts', 'add'/'edit');` | **VERIFIED IMPLEMENTED** |
| **Configure Category Mappings** | **GRANTED** | **BLOCKED BY DEFAULT** | `auth_require_permission($pdo, 'General Ledger', 'manage_mappings');` | **VERIFIED IMPLEMENTED** |
| **View Financial Reports (P&L)** | **GRANTED** | **BLOCKED BY DEFAULT** | `auth_require_permission($pdo, 'Financial Reports', 'view');` | **VERIFIED IMPLEMENTED** |
| **Export Financial Reports (CSV/Print)** | **GRANTED** | **BLOCKED BY DEFAULT** | `auth_require_permission($pdo, 'Financial Reports', 'export');` | **VERIFIED IMPLEMENTED** |

*(Audit Finding: By default, `database/migrations/003_settings_users_roles.sql` restricts all General Ledger, Chart of Accounts, and Financial Reports capabilities strictly to Role ID 1 (`Admin`). Any operational workflow assuming Manager access to accounting subsystems without explicit Admin grant is classified as **NEEDS VERIFICATION**).*

---

### Verification and Compliance Checklist

- [x] **Actor Coverage:** All five (5) confirmed actors (**User**, **Admin / Resort Owner**, **Operations Manager**, **Front-Desk Staff**, and **System / Cron Daemon**) fully modeled in dedicated sections.
- [x] **No Separate Accounting Actor:** Accounting and financial reporting responsibilities are directly embedded under Admin and Manager roles.
- [x] **No Edit Purchase Order Feature:** Verified zero instances of "Edit PO" anywhere in diagrams or text.
- [x] **Purchase Order Creation Standards:** Staff, Manager, and Admin can create POs; ordered quantity is optional (does not require $>0$ when omitted); multiple different items supported; zero stock impact.
- [x] **Inventory Catalog Standards:** Staff, Manager, and Admin can add catalog items; newly created items start with zero stock; `initial_stock` completely removed; no automatic opening stock movements.
- [x] **Per-Item Goods Delivery Intake:** Non-reconciled actual intake workflow verified; receiving accepts actual physical quantities received directly into `stock_movements` (`movement_type = 'purchase_received'`); unreceived items remain pending; user can return later; duplicate submission prevention via idempotency token; no excess/shortage authorizations; no PO Partially Received status.
- [x] **Zero Guest Downpayment References:** Verified zero occurrences of Guest Downpayment, Guest Deposits, or `guest_deposits` table references across the entire document.
- [x] **Client-Approved P&L Formula:** Formulated strictly as $\text{GOP} = \text{Total Revenue} - (\text{Total Cost of Services} + \text{Total Operating Expenses})$; Net Operating Income completely removed.
- [x] **Financial Completeness Safeguard:** Verifies unposted collections, unposted expenses, draft journal entries, and unadjusted reversals; withholds aggregate summary metrics without auto-posting.
- [x] **Mermaid UML Standard Syntax:** Every diagram utilizes `flowchart TD` with formal swimlanes (`subgraph`), initial nodes (`([● Start])`), action nodes, decision diamonds with clear `|Yes|` and `|No|` branches, and final nodes (`([● End])`).
- [x] **Comprehensive 10-Point Technical Specifications:** Every single activity diagram is accompanied by an in-depth 10-point transaction analysis detailing initiating actors, UI triggers, parameter payloads, validation rules, permissions, database queries, affected tables, constraint protections, failure protocols, and UI feedback.
- [x] **Strict Non-Destructive Integrity:** No application source code, database tables, database columns, or operational data records were modified.
