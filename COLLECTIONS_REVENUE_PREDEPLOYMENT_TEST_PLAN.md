# Collections & Revenue Predeployment Test Plan

Run this plan on a disposable staging database restored from a verified backup. Do not create, edit, or delete test transactions in production. Record the build/commit, database migration level, tester, role, test data IDs, result, and evidence for each case.

## Test setup

Create four test accounts with the deployed permission model: Staff, Manager, Business Admin, and a read-only user. Create a staging business date with an Opening report and a separate date with a Closing report. Use unique receipt numbers prefixed `QA-` and remove only these test records after evidence has been saved.

Use these known examples in the main flow:

- Receipt `QA-1001`: Food 900.00 (Cash 900.00), Room 7,999.00 (Card 7,999.00), Cafe 1,000.00 (Online 1,000.00), Tour 1,000.00 (Cash 500.00 + Online 500.00). Expected receipt total 10,899.00; Cash 1,400.00; Card 7,999.00; Online 1,500.00.
- Complimentary receipt `QA-1002`: one valid category with amount 0.00 and all allocations 0.00. Expected saved amount and payment total are both zero.
- Mixed receipt `QA-1003`: one category split across two allowed methods, then another category with a different method. Expected allocations equal each line amount and receipt totals equal the sum of lines.

For each write test, check both the UI and persisted rows: `collections`, `collection_revenue_items`, `collection_revenue_item_payments`, linked `guest_deposits` when applicable, shift totals, and the related General Ledger draft/posting state. Check totals to cents and check that failed saves leave no partial rows.

## A. Deployment and database readiness

| ID | Scenario | Expected result |
|---|---|---|
| DB-01 | Restore the backup to a disposable database and apply the missing Collections migrations in order. | Migration completes; constraints and indexes are present; application can load the page. |
| DB-02 | Confirm `collection_revenue_item_payments` exists and its FK references `collection_revenue_items.id` with cascade delete. | Table, unique `(revenue_item_id,payment_method)` key, method index, and FK are present. |
| DB-03 | Inspect allowed methods in `collections`, `collection_revenue_item_payments`, and guest deposit/refund method fields. | Collections has Cash/Card/Online/Multiple; allocations have Cash/Card/Online; guest deposit fields have no Bank Transfer. |
| DB-04 | Run the migration against a staging copy containing old Bank Transfer collections, allocations, deposits, and journal entries. | Old amounts are merged to Online, no records are dropped, and debit/credit values are unchanged. |
| DB-05 | Compare pre/post collection revenue, allocation total, guest deposit balance, refund totals, and GL debit/credit totals. | Each financial total is unchanged; Online increases by exactly the moved amount; no double count. |
| DB-06 | Attempt to insert `Bank Transfer` into each Collections-related payment method field after migration. | Database rejects it; UI and backend do not submit or render it as an allowed option. |
| DB-07 | Test migration against a disposable database that is missing prerequisite tables/columns. | Failure is visible and documented; no partial financial DML remains. Restore from verified backup for DDL-phase failures. |
| DB-08 | Open the app against the intended server database and inspect the database name/table presence. | Application and migration target the same database; no `collection_revenue_item_payments` missing-table error. |

## B. Access control and request protection

| ID | Scenario | Expected result |
|---|---|---|
| ACL-01 | Visit the page as an unauthenticated user. | Login is required; no data is exposed. |
| ACL-02 | Visit as read-only user with Collections view permission. | Page/report data is visible as allowed; create/edit/actions are unavailable or denied server-side. |
| ACL-03 | Visit as user without Collections or Shift Summary view permission. | Access is denied. |
| ACL-04 | Submit save/edit requests directly without add/edit permission. | Server rejects the request; no database changes. |
| ACL-05 | Staff submits their own Open shift. | Allowed only if configured permission grants submission. |
| ACL-06 | Staff submits another Staff member’s shift. | Rejected; report remains unchanged. |
| ACL-07 | Non-Manager tries check/return; non-Admin tries confirm cash. | Server returns forbidden; status and audit history remain unchanged. |
| ACL-08 | Authorized Manager checks/returns; Business Admin confirms cash. | Only the permitted state transition is accepted and audited. |
| ACL-09 | Attempt a write with missing/invalid CSRF token or stale session. | Request is rejected; no transaction is created. |
| ACL-10 | Change IDs in edit, receipt-selection, deposit, or refund requests to another user’s/invalid record. | Authorization and ownership checks prevent unauthorized reads/writes. |

## C. Shift creation and lifecycle

| ID | Scenario | Expected result |
|---|---|---|
| SHIFT-01 | Create an Opening shift with valid business date and first receipt. | One Open report is created; receipt is linked; totals match. |
| SHIFT-02 | Create a Closing shift on another date. | Shift is saved as Closing and does not merge into Opening. |
| SHIFT-03 | Create another receipt for the same user/date/shift while report is Open. | Existing Open report is reused according to current flow; no duplicate shift header. |
| SHIFT-04 | Submit without a shift/date, with malformed date, or invalid shift value. | Inline/server validation rejects it; no report or receipt is saved. |
| SHIFT-05 | Submit a report with zero receipts, then with valid zero-value complimentary receipt. | Empty report is rejected; zero-value valid item is accepted. |
| SHIFT-06 | Submit Open report. | State becomes Submitted once; repeat submit is rejected. |
| SHIFT-07 | Manager checks Submitted report. | State becomes Checked; `checked_by` is recorded; duplicate check is rejected. |
| SHIFT-08 | Manager returns Submitted report with a reason. | State returns to Open; reason is preserved in remarks/audit trail; Staff is notified. |
| SHIFT-09 | Return report with empty reason. | Rejected; state unchanged. |
| SHIFT-10 | Admin confirms cash on Checked report. | State becomes Cash Received; saved handover amount equals posted cash sum only. |
| SHIFT-11 | Confirm cash before manager check, twice, or on wrong report ID. | Rejected; no duplicate transition/notification. |
| SHIFT-12 | Edit/add transaction after report is Submitted, Checked, or Cash Received. | Editing follows the page’s locked-state rules; no unauthorized mutation. |
| SHIFT-13 | Force two concurrent submissions/reviews in separate sessions. | Row lock/state checks permit one valid transition; no duplicate state side effects. |
| SHIFT-14 | Verify staff/manager/admin notifications and audit events for submit, check, return, confirm. | Correct recipients, action names, report IDs, and amounts; no secret/token leakage. |

## D. Receipt entry, control numbers, categories, and values

| ID | Scenario | Expected result |
|---|---|---|
| REC-01 | Save one receipt with a numeric control number. | Accepted and retained exactly. |
| REC-02 | Save with letters, leading zeros, hyphens (including `0001-391`), and safe punctuation in control number. | Accepted as one control number if it contains no prohibited separators/control characters and is at most 50 bytes. Leading zeros and hyphen are preserved. |
| REC-03 | Empty control number. | Rejected with control-number validation. |
| REC-04 | Control number longer than 50 bytes. | Rejected. Include multibyte characters to confirm the byte limit behavior. |
| REC-05 | Control number contains comma, semicolon, slash, ampersand, pipe, or whitespace. | Rejected as multiple/unsupported receipt input. |
| REC-06 | Enter a hyphenated numeric control such as `0001-391`. | Accepted and checked as one exact control number. This format is indistinguishable from a numeric range, so hyphen alone is not treated as a multi-receipt separator. |
| REC-07 | Control number contains a newline or other control character. | Rejected. |
| REC-08 | Reuse same control number on the same transaction date. | Duplicate is detected in browser and rejected by server; no duplicate save. |
| REC-09 | Reuse same control number on a different date. | Accepted if no other business rule prevents it; duplicate scope is date-specific. |
| REC-10 | Edit current receipt without changing its own control number. | Accepted; current collection ID is excluded from duplicate check. |
| REC-11 | Post tampered control number inconsistent with visible control input. | Rejected; no partial save. |
| REC-12 | Save receipt with one allowed category and with multiple categories. | Both accepted; itemized rows and receipt-level totals agree. |
| REC-13 | Add more than three categories. | Entries remain usable in the bounded scroll container; modal remains usable at common viewport sizes. |
| REC-14 | Submit a trailing blank category row. | Blank row is ignored. |
| REC-15 | Submit category without amount, or amount without category. | Rejected with the field-level/server validation; no save. |
| REC-16 | Select Others with valid description. | Accepted and description is preserved. |
| REC-17 | Select Others with empty description, >255 characters, or a case-insensitive standard category name. | Rejected. |
| REC-18 | Inject an unknown category directly in POST. | Rejected by server allowlist. |
| REC-19 | Enter remarks at 1,000 characters, then 1,001. | 1,000 accepted; 1,001 rejected. Rendered remarks remain escaped. |
| REC-20 | Send two receipt objects in one `save_report` POST. | Rejected: one physical receipt is saved at a time. |

### Accepted and rejected amount values

Test both category amount and each Cash/Card/Online allocation field. Apply equivalent boundary checks to receipt totals and any relevant guest-deposit/refund amount field.

| Input | Expected result for receipt category/payment allocation |
|---|---|
| `0`, `0.00` | Accepted; supports complimentary line. If line is zero, all its allocations must total zero. |
| `0.01`, `1`, `1.2`, `1.20`, `0001.20` | Accepted and normalized to two decimal places. |
| `9999999999.99` | Accepted at the stated per-value maximum, subject to total/database precision. |
| Empty for selected category | Rejected with “Please input amount.” Empty payment field normalizes to zero; it is not a missing category amount. |
| `-0.01`, `-1`, `+1` | Rejected. |
| `1.234`, `0.001` | Rejected: more than two decimal places. |
| `.50`, `1.`, `1,000.00`, `$1.00` | Rejected by server numeric format. |
| `1e2`, `NaN`, `Infinity`, alphabetic text | Rejected. |
| `10000000000.00` or larger | Rejected. |
| Category amount 100.00 with allocations summing 99.99 or 100.01 | Rejected; allocation must equal category amount to the cent. |
| Two categories whose sum exceeds allowed receipt/database capacity | Rejected without partial records. |

## E. Payment method behavior and calculations

| ID | Scenario | Expected result |
|---|---|---|
| PAY-01 | Inspect bulk payment options. | Cash, Card, Online, Mixed Payment appear; Bank Transfer does not. |
| PAY-02 | Inspect each individual category payment method dropdown. | Cash, Card, Online only; Mixed Payment and Bank Transfer do not appear. |
| PAY-03 | Choose Cash/Card/Online in bulk selector. | Every category allocation follows that method; individual method selectors are disabled; total payment fields update. |
| PAY-04 | Change from one specific bulk method to another. | Existing category allocations are reassigned to the new method without changing category or receipt totals. |
| PAY-05 | Choose Mixed Payment. | Individual category method controls enable; different categories can retain different allowed methods. |
| PAY-06 | Add category while specific bulk method selected. | New row inherits that selected method and its amount allocation behavior. |
| PAY-07 | Add category while Mixed Payment selected. | New row permits an individual allowed method and initializes allocations consistently. |
| PAY-08 | Edit an existing saved receipt with multiple allocations. | Saved allocations load accurately and remain intact when unchanged. |
| PAY-09 | Change category amount after payment allocation exists. | Allocation mismatch is surfaced; save stays blocked/rejected until allocations equal the new amount. |
| PAY-10 | Set individual allocation inputs to blanks/zero for a zero category. | Accepted as zero allocation; no fake payment is introduced. |
| PAY-11 | Attempt Bank Transfer via manipulated POST or stale browser data. | Server ignores/rejects it; it cannot be persisted. |
| PAY-12 | Save QA-1001 four-category example. | Receipt total 10,899.00; method totals Cash 1,400.00, Card 7,999.00, Online 1,500.00. No double count. |
| PAY-13 | Save complimentary QA-1002. | Receipt row exists at 0.00; payment totals remain 0.00; no amount reminder appears after successful entry of zero. |
| PAY-14 | Save mixed QA-1003, reopen edit, and save without changes. | Per-item methods, allocations, receipt totals, and GL draft values are unchanged. |
| PAY-15 | Edit Bank Transfer legacy receipt after migration. | It loads/reports as Online; final saved amount and transaction history remain unchanged. |
| PAY-16 | Verify summary bar and report totals after add/edit/delete-row actions. | Cash/Card/Online/grand totals recalculate immediately and equal saved values. |

## F. Receipt edit, row removal, and transaction integrity

| ID | Scenario | Expected result |
|---|---|---|
| EDIT-01 | Open Edit on an authorized itemized shift transaction. | Correct receipt and categories load in the modal. |
| EDIT-02 | Change amount, category, payment split, and remarks, then save. | Persisted receipt/item/allocation data and report totals update exactly once. |
| EDIT-03 | Change a receipt from multiple categories to one and vice versa. | Stale item/allocation rows are replaced; no orphan allocations; totals remain balanced. |
| EDIT-04 | Save invalid edited values. | Existing saved receipt remains unchanged (transaction rolls back). |
| EDIT-05 | Delete one category row while retaining others. | Remaining items and allocations are correct; receipt total recomputes. |
| EDIT-06 | Remove the only category row or leave all rows blank. | Save is rejected; existing record is preserved. |
| EDIT-07 | Edit receipt containing Guest Deposit. | Linked deposit remains linked/updated once; no duplicate deposit is created. |
| EDIT-08 | Change Guest Deposit category away or remove it. | Confirm linked-deposit behavior is correct and no orphan/deleted financial history is produced. |
| EDIT-09 | Save twice quickly/double-click. | One logical transaction only; no duplicate child rows or journal drafts. |
| EDIT-10 | Induce DB error during item/allocation insertion. | Entire write rolls back, leaving original receipt/items/allocations intact. |
| EDIT-11 | Edit receipts with script tags/HTML in remarks or Others description. | Values are stored safely and rendered as text, not executable markup. |

## G. Revenue report, filters, PDF, and Excel

| ID | Scenario | Expected result |
|---|---|---|
| RPT-01 | Open Revenue Report section. | Table headers display with empty body; no records are loaded/generated; export actions are disabled until generation. |
| RPT-02 | Set start/end date and click Generate Report. | Records are limited to the selected inclusive range; the shown period matches filters. |
| RPT-03 | Use same start/end date, start only, end only, and no date bounds if supported. | Correct single-day, open-ended, and all-date results. |
| RPT-04 | Set start date later than end date or malformed date. | Validation blocks/clears invalid report; no stale report is mislabeled as the new period. |
| RPT-05 | Generate an empty period. | Empty state and zero totals appear; export availability matches product rule and does not export stale rows. |
| RPT-06 | Regenerate after changing dates or saving an edit. | Displayed report and exports use the latest selected range/saved data only. |
| RPT-07 | Inspect columns on screen and print. | Date, Control Number, Description, Cash, Card, Online, Total, Remarks; no Status column. |
| RPT-08 | Use item descriptions with long/multiple category labels and amounts. | Each category and amount stays together on one line within Description; no adjacent-column overflow. |
| RPT-09 | Use report dates around month/year boundaries and leap day. | PDF dates use MM/DD/YYYY; Excel date text/period uses the intended report date format; values are correct. |
| RPT-10 | Download PDF from compact export menu. | Correct period, rows, totals, fonts, column widths, portrait orientation; no generated timestamp; no Bank Transfer/Status column. |
| RPT-11 | Download Excel (.xlsx). | Workbook opens without repair warning; correct headers, rows, numeric cells, period, totals, formatting, and Online values. |
| RPT-12 | Compare screen, PDF, Excel, and source DB sums. | Cash/Card/Online/Total match exactly to cents, including migrated historical amounts. |
| RPT-13 | Click export before generation and test keyboard/escape/outside click on export menu. | Disabled before generation; menu opens/closes accessibly; no stale file is produced. |
| RPT-14 | Search exported HTML/XML/text content for “Bank Transfer”. | No generated Collections report contains the old payment method. |
| RPT-15 | Verify there is no separate CSV control if current UI offers PDF and Excel only. | Toolbar matches deployed scope and has no stale or duplicate export buttons. |

## H. Shift transaction detail and receipt selection

| ID | Scenario | Expected result |
|---|---|---|
| DET-01 | Open Shift Details for Opening and Closing reports. | Correct report and itemized transaction details display with compact readable rows. |
| DET-02 | Inspect Edit action alignment. | Edit is on the right of its corresponding row on the same line; no modal footer Close button; X closes modal. |
| DET-03 | Edit a single transaction from Shift Details and regenerate Revenue Report. | Only selected transaction changes; shift and report totals recalculate. |
| DET-04 | Load long category names, remarks, and narrow viewport. | Description content remains in its own column and page is usable without overlap. |
| DET-05 | Filter/select posted receipts by date, shift, and control number. | Returned rows and matching totals follow all filters. |
| DET-06 | Select several receipts, select all matching, clear selection, then change filters. | Selected IDs/totals update correctly; no hidden stale selection contributes. |
| DET-07 | Submit invalid shift/date/control filter values or IDs not visible to user. | Request is rejected/limited by server validation and visibility rules. |
| DET-08 | Simulate slow/out-of-order selection requests. | Older response does not overwrite newer filter results. |

## I. Guest deposit and refund flows in Collections & Revenue

| ID | Scenario | Expected result |
|---|---|---|
| GD-01 | Save Guest Deposit collection using Cash, Card, Online, and Mixed receipt allocation. | Deposit is linked once; saved method is supported method; Online remains Online. |
| GD-02 | Open deposit details by collection/deposit/control number. | Correct record only; missing/invalid ID gives safe empty/error response. |
| GD-03 | Mark Active Deposit Service Earned with valid partial/full amount. | GL source draft/posting and deposit status/amount follow existing rules. |
| GD-04 | Submit zero, negative, over-balance, or malformed earned amount. | Existing fallback/max rules are verified explicitly; no amount above earnable balance. |
| GD-05 | Cancel Active Deposit with reason; attempt empty reason or repeat cancellation. | Valid cancellation retains amount under policy; invalid/repeat action is rejected. |
| GD-06 | Request refund with each allowed exception category, positive available amount, reason, and notes. | Status becomes Pending Review; audit fields and Manager/Admin notifications are correct. |
| GD-07 | Request 0, negative, above remaining deposit, invalid category, or blank reason. | Rejected; no pending request is written. |
| GD-08 | Manager/Admin approves within available balance. | Status becomes Approved and approved amount is recorded. |
| GD-09 | Approve 0, above balance, or approve non-pending request. | Rejected. |
| GD-10 | Reject request with notes; test blank notes. | With notes, status becomes Rejected and amount is zero; without notes, rejected action fails. |
| GD-11 | Disburse an approved refund using each supported payout method including Online. | Actual refund, remaining approved balance, method/reference, and GL source are correct. |
| GD-12 | Disburse before approval, 0, negative, or more than remaining approved amount. | Rejected; refund totals and GL unchanged. |
| GD-13 | Make partial then final refund payments. | Partial/full statuses and remaining balances are correct; no double payment. |
| GD-14 | Attempt Staff refund review/disbursement or unauthorized service-earned/cancel action. | Server denies according to role/permission; no state changes. |
| GD-15 | Verify deposit/refund reports and payment labels for historical Bank Transfer data. | Existing history is retained and classified Online; totals are not doubled. |

## J. Failure, resilience, and usability checks

| ID | Scenario | Expected result |
|---|---|---|
| SYS-01 | Disconnect DB or remove a required table only in disposable staging. | Safe user-facing failure; details only in server log; no silent success. Restore schema after test. |
| SYS-02 | Refresh after successful POST, use browser Back, or retry after timeout. | No duplicate receipt, allocation, notification, or refund payout. |
| SYS-03 | Open two tabs and edit same receipt/report concurrently. | Lock/state checks prevent lost updates or duplicate transactions; one user sees current result/error. |
| SYS-04 | Use keyboard only, screen reader labels, browser zoom, and mobile/narrow desktop width. | Controls are reachable/labeled; modal and table remain operable; errors are associated with fields. |
| SYS-05 | Verify currency display for zero, cents, thousands, and large values. | Consistent peso formatting; database arithmetic remains decimal/cents accurate. |
| SYS-06 | Check browser console, PHP error log, and network responses during all flows. | No uncaught JS/PHP errors, SQL leaks, warnings, malformed exports, or unexpected 4xx/5xx responses. |
| SYS-07 | Re-run all relevant flows after cache clear and on the deployment URL. | Correct JS/CSS assets load; no stale cached Bank Transfer dropdown or old schema error. |

## Final release gate

Do not deploy until all critical cases pass on the staging restore, migration backup/restore is demonstrated, and financial reconciliation matches. At minimum, attach evidence for: migration pre/post totals, method totals, role denial checks, receipt save/edit, shift state flow, Revenue Report generation, PDF/Excel contents, and a successful restore drill. Any discrepancy in amount, allocation, refund, journal balance, or permissions is a release blocker.
