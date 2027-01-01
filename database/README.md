# Database

The application uses the MariaDB database `katunggan_accounting_production`.
The production connection deliberately rejects any other database name.

## Fresh installation

Import [`katunggan_accounting_production.sql`](./katunggan_accounting_production.sql)
into a new, empty MariaDB database. The export creates the database if needed,
creates the 33 application tables and their indexes/foreign keys, and seeds
reference data (roles, permissions, inventory categories, chart of accounts,
mappings, and settings).
It does not create user accounts or operational transactions.

Do not import the fresh-install export over an existing installation. Use the
application's initial setup flow to create the first administrator, then create
employee accounts from Settings.

The export is assembled from [`production_schema.sql`](./production_schema.sql)
and [`production_baseline_seed.sql`](./production_baseline_seed.sql); those two
files remain the maintained schema and seed components.

## Existing installations

Take and verify a database backup before applying any migration. Apply only a
migration that is missing from that installation. The active
[`migrations/029_daily_collection_register.sql`](./migrations/029_daily_collection_register.sql)
is for older databases that lack collection department attribution and the
date/control-number unique key; both are already present in the fresh-install
schema. [`migrations/032_bank_maya_gl_mappings.sql`](./migrations/032_bank_maya_gl_mappings.sql)
adds separate Security Bank and Maya asset mappings for expense and receipt
posting. The fresh-install schema and seed already include these accounts and
mappings. [`migrations/033_expense_payment_reference_scopes.sql`](./migrations/033_expense_payment_reference_scopes.sql)
stores Maya transaction references separately and scopes check-number uniqueness
to the bank and account number without changing existing expense rows.
[`migrations/034_receipt_payment_accounts.sql`](./migrations/034_receipt_payment_accounts.sql)
adds explicit paid receipt account storage and Security Bank/Maya purchase-payment
mappings without changing existing receipt history.
[`migrations/035_staff_shift_review_workflow.sql`](./migrations/035_staff_shift_review_workflow.sql)
normalizes legacy review labels and stores the canonical `Open`, `Submitted`,
`Checked`, and `Returned for Correction` shift states without changing
collection rows.
[`migrations/036_shift_verification_audit.sql`](./migrations/036_shift_verification_audit.sql)
stores the verifying user and timestamp separately from cash receipt and only
backfills historical verification where the old reviewer is a Manager.
[`migrations/037_canonical_shift_statuses.sql`](./migrations/037_canonical_shift_statuses.sql)
normalizes legacy review labels and removes them from the shift status enum.
Legacy cash receipt details remain in their dedicated columns; Admin visibility
is limited to reports with Manager verification records.
[`migrations/038_shift_creator_and_submission_history.sql`](./migrations/038_shift_creator_and_submission_history.sql)
records the creating account and latest submission time, backfills verified
Manager identities where possible, and grants Managers the permissions needed
to create, edit, and submit their own reports.
[`migrations/20261227_centralized_user_permissions.sql`](./migrations/20261227_centralized_user_permissions.sql)
adds explicit inherited/custom per-user permission modes, completes Manager
business permissions while withholding user deletion/deactivation, and updates
Kim's existing user-specific grants without changing any account credentials.
[`migrations/20261227_inventory_manager_delete_permission.sql`](./migrations/20261227_inventory_manager_delete_permission.sql)
grants the existing Inventory delete permission to the Manager role.
[`migrations/20261228_inventory_catalog_permission.sql`](./migrations/20261228_inventory_catalog_permission.sql)
separates inventory catalog maintenance from general item editing and grants it
to the Admin, Manager, and IT roles and Kim's existing custom Inventory access.
[`migrations/20261229_restrict_jaryl_and_posting_mappings.sql`](./migrations/20261229_restrict_jaryl_and_posting_mappings.sql)
limits Jaryl's custom access to Inventory and Purchase & Payables, and reserves
Posting Mappings for the designated IT Super Admin account(s).
[`migrations/20261230_staff_specific_roles.sql`](./migrations/20261230_staff_specific_roles.sql)
creates Receptionist, Encoder, and Pantry roles from the corresponding users'
current custom permission grants, assigns those users, and leaves their
per-user permission modes and grants unchanged.
[`migrations/039_tub_in_tub_revenue_category.sql`](./migrations/039_tub_in_tub_revenue_category.sql)
adds the initial Tub Collections category and maps it to the existing Other
Revenue account (4190); it does not add a chart account or change posted entries.
Existing installations that already applied migration 039 should also apply
`migrations/042_normalize_tub_revenue_category.sql` to normalize the legacy
"Tub in Tub" spelling in Collection mappings and source records to "Tub".
[`migrations/040_shift_report_category_control_numbers.sql`](./migrations/040_shift_report_category_control_numbers.sql)
adds per-category control numbers and report links to revenue items, backfilling
existing values from parent collection records.
[`migrations/041_collection_category_control_numbers.sql`](./migrations/041_collection_category_control_numbers.sql)
adds a manually entered control number to each new revenue-category row. It
backfills only the category row's transaction date from its existing parent
collection; historical category control numbers remain NULL and continue to
display the parent collection control number.

[`migrations/043_remove_supplier_payment_short_close_guest_refund.sql`](./migrations/043_remove_supplier_payment_short_close_guest_refund.sql)
archives supplier payment, short-close metadata, and guest refund fields in the
audit log before removing those feature-specific structures and permissions.
Receipt payment fields remain part of the receiving workflow.
[`migrations/044_persistent_login_rate_limits.sql`](./migrations/044_persistent_login_rate_limits.sql)
adds hashed, server-side login throttle state for unknown usernames and source
IP addresses. Apply it to existing installations before deploying the updated
login page.
[`migrations/045_remove_profile_photo_support.sql`](./migrations/045_remove_profile_photo_support.sql)
removes the unused `app_users.profile_photo_path` column after profile-photo
upload and display support has been removed. It does not change user rows or
other account fields.
[`migrations/046_allow_duplicate_collection_control_numbers.sql`](./migrations/046_allow_duplicate_collection_control_numbers.sql)
allows control numbers to repeat across collections and revenue category rows
while retaining their existing lookup indexes.
[`migrations/047_expense_bank_check_uniqueness.sql`](./migrations/047_expense_bank_check_uniqueness.sql)
enforces check-number uniqueness for each bank, including historical voided
records, without including the optional bank-account field in the uniqueness
scope. Review existing duplicate bank/check pairs before applying it; it
preserves all rows and will fail safely if historical duplicates need review.
[`migrations/048_rename_tour_revenue_category.sql`](./migrations/048_rename_tour_revenue_category.sql)
renames the existing Tour Collection mapping and historical category labels to
Transpo and Tour, and aligns the Café mapping label with existing collection
records, preserving mapped accounts and transaction identities.
[`migrations/20261231_account_security_metadata.sql`](./migrations/20261231_account_security_metadata.sql)
adds a nullable password-change timestamp for future account password changes
and resets. Existing timestamps remain NULL unless the Account section can
derive a real event time from the existing audit log.
[`migrations/20261231_notification_lifecycle_read_at.sql`](./migrations/20261231_notification_lifecycle_read_at.sql)
adds the nullable read timestamp and retention index used by notification
lifecycle cleanup. Existing notifications are preserved; legacy read rows keep
a NULL read timestamp because their actual read time cannot be inferred safely.
[`migrations/20270101_inventory_categories.sql`](./migrations/20270101_inventory_categories.sql)
creates the inventory category lookup when it is missing, adds missing standard
categories without overwriting existing mappings, and preserves historical item
categories as inactive lookup rows. It is repeat-safe and does not modify items.
[`migrations/050_receptionist_shift_report_permissions.sql`](./migrations/050_receptionist_shift_report_permissions.sql)
restores the Receptionist role's Shift Reports `view`, `add`, and `edit` grants
after the role-scope migration. It does not grant `submit`, `check`, or `return`.
[`migrations/051_it_super_admin_dashboard_view_permissions.sql`](./migrations/051_it_super_admin_dashboard_view_permissions.sql)
grants the existing IT Super Admin role only the read permissions required by
the Admin dashboard's current data sections; it does not copy action grants.
[`migrations/052_chart_account_visibility_scope.sql`](./migrations/052_chart_account_visibility_scope.sql)
adds a database-backed Chart of Accounts visibility scope and marks liability
accounts through their existing Guest Deposit and GRNI mapping relationships.
It preserves account rows, balances, mappings, and journal history while making
those accounts visible only to the designated IT Super Admin in the account
catalog. The fresh-install schema and seed include the same scope.
[`migrations/054_retire_obsolete_role_permissions.sql`](./migrations/054_retire_obsolete_role_permissions.sql)
removes only retired role-permission assignments and narrows the existing
permission enum to supported keys. It does not delete roles, users, audit rows,
accounting mappings, or operational history. Apply it only after a verified
backup; it has not been executed as part of this source update.

One-off legacy migration and account-seeding files are not part of the current
fresh-install or production deployment workflow. Do not run archived seeders
or migrations without reviewing their purpose and the target database first.

The fresh-install export includes the protected-account and per-user PIN tables,
inventory category lookup, the eight supported role records, and current role
grants. Its schema and seed components must be kept synchronized whenever a
versioned migration changes required tables or baseline role permissions.

## Backups and access

Use the Settings backup feature or the CLI backup runner. Backups are stored
outside the web root when possible. The `database/` directory is denied direct
web access; configure Apache's document root to the project's `public/`
directory as well.
