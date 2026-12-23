# Guest Deposits Feature Review

**Date:** 2026-12-23  
**Project:** `C:\xampp\htdocs\KatungganAccountingSystem_Production`  
**Scope:** Read-only source/schema review. No database connection, data change, or application change was made.

## Executive summary

Guest Deposits is an implemented workflow inside **Collections & Revenue**, not a separate standalone page. It handles advance room payments, their liability classification, recognition when accommodation service is delivered, and controlled refund exceptions. It is integrated with collection records, General Ledger source entries, chart-of-account mappings, and dashboard revenue calculations.

The code contains no reservations table or foreign-key integration to a reservation system. It stores booking references and stay details directly on each deposit record.

**Recommendation for deployment next week: KEEP the feature and its data/accounting objects for now.** Removing it safely requires coordinated changes across Collections & Revenue, General Ledger, dashboard calculations, permissions, schema, and seed data. First confirm whether the resort accepts advance payments and resolve the caveats below. Static inspection confirms the workflow exists in code, but does not establish whether staff have used it in production.

## 1. Where it appears

- `public/guest_deposits.php` authenticates the user and redirects to `collections.php`; there is no independent Guest Deposits page.
- `public/collections.php` accepts Guest Deposit transactions, loads deposit records, displays deposit status on collection receipts, and provides the **Deposit & Refund** details modal.
- The modal is rendered in `public/collections.php` and populated/controlled by `public/js/collections.js`.
- Deposit entries can be created from both the category-row collection workflow and the single-revenue-category workflow.
- `app/purchase_inventory.php` contains a deposit-number generator that queries `guest_deposits`; static search found only its definition, not an application call site.

Relevant source: [guest_deposits.php](./public/guest_deposits.php#L7), [collections.php](./public/collections.php#L917), [collections.php](./public/collections.php#L1595), [collections.php](./public/collections.php#L1842), [collections.php](./public/collections.php#L2967), [collections.js](./public/js/collections.js#L2011).

## 2. What the table stores and how it relates to other data

`guest_deposits` stores:

- Deposit/control number and a free-text booking reference.
- Guest name, contact details, email, accommodation details, and check-in/check-out dates.
- Reservation total, required downpayment, amount received, payment date/method/reference.
- Deposit status, non-refundable/retained amounts, cancellation details, and service-earned details.
- Refund request, exception category, requested/approved/actual amounts, review details, payout details, and timestamps.
- Staff attribution, remarks, and record timestamps.

The table has indexes for deposit number, status, refund status, booking reference, dates, guest name, and `collection_id`. **It has no declared foreign key to `collections`**; the application links records by `collection_id` and/or matching deposit number/control number. There is also no reservation table or reservation foreign key in the inspected schema. Booking references and reservation information are captured as values on the deposit record rather than synchronized with a reservation workflow.

Schema source: [production_schema.sql](./database/production_schema.sql#L285).

## 3. Active workflow and accounting integration

### Collections

When staff record a collection as a Guest Deposit, the application writes a collection receipt and a corresponding `guest_deposits` record. The collection page also recognizes Guest Deposits selected as a room transaction type, retrieves the related deposit details, and exposes the lifecycle modal.

### Service delivery and revenue

When staff mark accommodation service as delivered, the workflow updates the deposit status/date and creates a General Ledger source draft. The GL builder debits the Guest Deposits liability and credits Room Revenue (account `4020`) for the earned amount. This keeps an advance payment from being treated as earned revenue before service is delivered.

The dashboard explicitly excludes Guest Deposit amounts from its revenue totals. This is evidence the feature changes reporting semantics, not just the displayed collection category.

Sources: [collections.php](./public/collections.php#L933), [general_ledger.php](./app/general_ledger.php#L832), [index.php](./public/index.php#L98).

### Refunds and cancellations

The workflow supports staff refund requests, management approval/rejection, and manager/admin payout recording. A disbursed refund creates a GL source draft that debits the deposit liability and credits the selected cash/bank account.

Ordinary cancellation is recorded as non-refundable and stores a retained amount. The cancellation branch itself does not create a GL draft; the `cancellation_revenue_confirmed` schema field also has no active application reference in the inspected PHP/JavaScript. Confirm the resort’s accounting policy for retained cancellation amounts before relying on this path.

Sources: [collections.php](./public/collections.php#L962), [collections.php](./public/collections.php#L992), [collections.php](./public/collections.php#L1076), [general_ledger.php](./app/general_ledger.php#L867).

## 4. Purpose of account `2020 – Guest Deposits`

The baseline seed defines account `2020` as a **Liability** account intended for guest advances awaiting accommodation service. Its mappings are used as follows:

| Event | Intended General Ledger treatment |
|---|---|
| Advance payment received | Debit cash/bank; credit account 2020 liability |
| Accommodation service delivered | Debit account 2020 liability; credit Room Revenue account 4020 |
| Refund paid | Debit account 2020 liability; credit cash/bank |

Account 2020 is therefore not an ordinary revenue account. It prevents a guest advance from prematurely increasing earned revenue. The General Ledger code also has fallback mappings to account 2020 for Guest Deposit collections and refunds.

Sources: [production_baseline_seed.sql](./database/production_baseline_seed.sql#L390), [production_baseline_seed.sql](./database/production_baseline_seed.sql#L417), [production_baseline_seed.sql](./database/production_baseline_seed.sql#L451), [general_ledger.php](./app/general_ledger.php#L132), [general_ledger.php](./app/general_ledger.php#L172).

**Deployment data caveat:** the seed assigns account 2020 an empty `report_group`, although the schema column is an enum that does not allow that value. The staging import verification recorded MariaDB warning 1265 and a blank value for this account. This should be reconciled in the deployment seed before relying on a fresh install; no file or database was changed during this review.

## 5. Effect of removing the feature

Removing the standalone route alone would have little effect because it already redirects. Removing the actual workflow would require coordinated changes, at minimum:

1. **Collections UI and server logic:** remove the Guest Deposit category/room subtype, deposit fields, lookup endpoint, insert/update behavior, list labels, lifecycle actions, and detail/refund modal from `public/collections.php`.
2. **Client behavior:** remove the details-modal, lifecycle-panel, status, and audit-trail logic from `public/js/collections.js`.
3. **General Ledger:** remove or replace the `guest_deposits` source type, source keys, module/prefix mappings, Guest Deposit collection classification, posting builder branches, and account fallbacks in `app/general_ledger.php`.
4. **Dashboard/reporting:** revisit the Guest Deposit exclusions in `public/index.php` and the treatment of existing liability and revenue entries in General Ledger and financial statements.
5. **Permissions and seed data:** remove or remap the Guest Deposits permission rows and approval checks without weakening Collections & Revenue refund authorization.
6. **Schema and database rollout:** remove the `guest_deposits` table only after reviewing existing rows and linked journal history; remove `Guest Deposit` from `collections.room_transaction_type` only after existing values are handled; remove feature-only mapping rows and decide what to do with account 2020.
7. **Historical accounting:** preserve posted journal lines and account history. `journal_entry_lines.account_id` references `chart_of_accounts`; deleting an account used by posted entries would break accounting history or be blocked by the foreign key. `journal_entries.source_table/source_id` are application references rather than a foreign key, so deleting the deposit table could also leave journal entries pointing to missing source records.
8. **Optional helper:** review the unused `gd_generate_deposit_number()` definition in `app/purchase_inventory.php`.

Account 2020 should not be removed merely because the workflow is removed. Its posted balances, journal-line use, and any external accounting/reporting reliance must be checked first. Account 4020 is also used for Room Revenue and should not be removed as a Guest Deposits cleanup.

## 6. Options

### KEEP

- Retains a clear record of advance payments, guest/booking details, stay dates, deposit balances, and payment references.
- Keeps advances classified as liabilities until accommodation service is delivered.
- Provides service-earned recognition, cancellation tracking, documented refund exceptions, manager review, and payout journal entries.
- Keeps collection receipts linked in the application to their supporting deposit details.
- Avoids a high-risk, cross-module change immediately before deployment.

Before using it operationally, confirm the resort’s deposit/refund policies and address the account 2020 seed value and the status-display inconsistency described below.

### REMOVE

- Could simplify the workflow if the resort never takes advance payments and has no outstanding deposit balances or refund obligations.
- Would require the code, permissions, schema, mappings, reports, and General Ledger changes listed above; removing only the page or table would leave broken or misleading paths.
- Would require a reviewed migration for existing production installations and preservation of any posted balances/history.
- Could change dashboard and financial statement results if deposits are accidentally reclassified as ordinary room revenue or account 2020 history is discarded.

Removal should be considered only after the resort confirms the business requirement and after production records, unearned liabilities, refund obligations, and posted journal entries have been reviewed.

## 7. Findings and limitations

- **Workflow implementation:** YES, present and actively wired into the current Collections & Revenue and General Ledger code.
- **Separate reservation-system integration:** NO evidence found. The application stores a booking reference and reservation details but does not link them to a reservations table.
- **Actual resort use / production row count:** NOT VERIFIED. This was a static source/schema review; neither production nor staging was queried for this report. The existence of the workflow in code does not prove staff use it or that production currently has deposit records.
- **Status-display inconsistency:** the schema and service-earned handler use status `Earned`, while the collection display and JavaScript style checks look for `Service Earned`. This can make a completed deposit display with the wrong status styling/label; it should be corrected or verified before staff rely on the status display.
- **Seed-data inconsistency:** account 2020 has a blank report group in the baseline seed, which caused the warning in the prior staging import.
- **No changes made:** no application files, SQL files, database objects, records, or configuration were modified.

## Recommendation

**KEEP for the deployment next week.** The lowest-risk option is to preserve the integrated workflow and account mapping while confirming whether the resort accepts deposits. Removing it now is not a simple page cleanup and could misstate liabilities/revenue or orphan historical journal-source references. Before enabling it for live operations, resolve the two concrete issues noted above and verify actual production deposit balances through an approved read-only review.
