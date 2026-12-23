# Project Test Folder Cleanup Report

**Date:** 2026-12-23  
**Project:** `C:\xampp\htdocs\KatungganAccountingSystem_Production`  
**Status:** Complete. All 27 test/diagnostic scripts were archived and verified before removal from the production project.

## Findings and decision

The only testing/debugging/experimental directory found outside Git metadata
was `tests/`. It contained 27 PHP scripts and no application pages or runtime
assets. No `test/`, `testing/`, `focs/`, debugging, fixture, mock, sandbox, or
experimental directory was found.

The scripts are regression tests, database diagnostics, or a PO-status sync
helper. They are not included by application pages, database setup, migrations,
or deployment scripts. Production references were limited to `README.md` and
`DEPLOYMENT.md`; those references have been updated. `app/backup.php` contains
a `test_snapshot_skipped` status string used by the backup workflow; it is
application logic, not a testing artifact, and remains untouched.

Many tests bootstrap `app/database.php`. The review found database writes and
deletes across the suite, and a helper that updates purchase-order statuses.
The parser test is database-independent and only creates temporary files, but
is still development test tooling. Because these scripts may be useful for
future maintenance, all are archived rather than permanently deleted. None
were executed.

## Backup made before cleanup

- Project ZIP:
  `C:\KatungganSecureBackups\project_test_cleanup_precleanup_20261223_233100\project_full_precleanup.zip`
- Size: 20,072,486 bytes
- SHA-256: `52ed758ff019326dfc9ffcefe4616a767bc2685b7562efc0f7513b2093bcad85`
- Inventory: 1,069 files, 279 directories, 22,129,840 uncompressed bytes,
  including `.git`.
- The ZIP opened successfully; CRC, inventory, and per-file SHA-256 checks
  passed before cleanup.
- The backup directory and ZIP have protected ACLs for the current Windows
  account, SYSTEM, and local Administrators. The ZIP is not encrypted.

The test files were copied under
`C:\KatungganSecureBackups\project_test_cleanup_precleanup_20261223_233100\archived_testing_files\tests\`,
preserving each filename. Every copy was verified by size and SHA-256 before
the source file was removed. The empty `tests/` directory was then removed.

## Test files archived from the production project

| Original project file | Archived file | Bytes | SHA-256 | Assessment |
|---|---|---:|---|---|
| `tests/inspect_stock_out_accounts.php` | `archived_testing_files/tests/inspect_stock_out_accounts.php` | 196 | `40a0b13fb563595b66b9f0b06580f164abb3ee77bf204b1fb7a5c3d452eb5369` | Read-only database diagnostic; not called by the application. |
| `tests/run_authentication_tests.php` | `archived_testing_files/tests/run_authentication_tests.php` | 32,952 | `2fc0c6b806c631b5536afeb1ea358529e76cd0947b1d374642d85d6b0a4ea1c7` | Authentication test suite; inserts, updates, and deletes user rows. |
| `tests/sync_po_statuses.php` | `archived_testing_files/tests/sync_po_statuses.php` | 770 | `21e2b6c3ee0f2e831973e54988b511ec4632b533f55eb1717ba0b8f7a7edc8a4` | Maintenance/sync helper that updates open purchase-order statuses. |
| `tests/test_additional_requirements.php` | `archived_testing_files/tests/test_additional_requirements.php` | 10,970 | `92fc23e52917046e30f1ebd263590952c0de0a6fada4739b7e6edc2fc2a32b0e` | Database-backed feature regression tests; creates test transactions. |
| `tests/test_allow_any_received_quantity.php` | `archived_testing_files/tests/test_allow_any_received_quantity.php` | 27,343 | `e156f135f6c3f7a06e67709e05ed39c715944bdf79e29b33b7465f39ee39f7b8` | Database-backed PO receiving workflow tests. |
| `tests/test_auto_stock_out_gl.php` | `archived_testing_files/tests/test_auto_stock_out_gl.php` | 4,837 | `46f5e74bdeaa126e318c12bc7dc1da09aed3f70c505e8545ab9b7cad3692de03` | Database-backed stock-out and General Ledger tests. |
| `tests/test_cost_status_removal.php` | `archived_testing_files/tests/test_cost_status_removal.php` | 8,605 | `9cd990e68807cfb030ffaaa0fad9b8c3cbbfdbc3d0223bd614fa91f45b242e46` | Database-backed receipt-cost workflow tests. |
| `tests/test_daily_collection_register.php` | `archived_testing_files/tests/test_daily_collection_register.php` | 15,090 | `e20ba9ca44f114ce7d5d77d60119c56ec95af4db515fb32373cda76bea4a36ca` | Database-backed daily collection register tests. |
| `tests/test_delete_inventory_item.php` | `archived_testing_files/tests/test_delete_inventory_item.php` | 7,355 | `60cddd45402f6b24d2ebd5bcba739b1f2cbf863c1506188c801284dec0f7018a` | Database-backed item deletion/permission tests; inserts and deletes records. |
| `tests/test_direct_payment_and_accounting.php` | `archived_testing_files/tests/test_direct_payment_and_accounting.php` | 37,900 | `c585889735b9e6b56291d88196eb6975e86e665b47c7cf6b0374cc8a69402a95` | Database-backed purchasing, invoice, payment, and accounting tests. |
| `tests/test_disable_received_po_items.php` | `archived_testing_files/tests/test_disable_received_po_items.php` | 18,642 | `588ae1111674e2eac266826178af95fcdc5413fcd6e53fe66dad2d77b70c10ab` | Database-backed receiving and PO-item tests. |
| `tests/test_historical_stock_out_posting.php` | `archived_testing_files/tests/test_historical_stock_out_posting.php` | 1,149 | `70a80564c37c13f973040ea6a9b64d76a3c0b2fdbb5809ea74921c154396637c` | Stock-out posting regression test; includes the production database bootstrap. |
| `tests/test_inventory_bulk_removal.php` | `archived_testing_files/tests/test_inventory_bulk_removal.php` | 2,638 | `e3e24946f97049e5224eeda598c96fa4aa8ea09eedfae6d4b4387b0d16d5bc30` | Database-backed inventory deletion tests. |
| `tests/test_inventory_import_parsers.php` | `archived_testing_files/tests/test_inventory_import_parsers.php` | 3,851 | `62350b9d5a423e34d1b6daa2a7195deff373b9c37838c6d8265f6fe8434f788a` | Database-independent CSV/XLSX parser test; creates and removes temporary files. |
| `tests/test_inventory_permissions_and_corrections.php` | `archived_testing_files/tests/test_inventory_permissions_and_corrections.php` | 16,113 | `95abe0eca2e85eacd6e078f20a8d37f35f6452e758b1ed3c9e044d0592d9240f` | Database-backed inventory permission/correction tests; creates and mutates records. |
| `tests/test_modules_pagination.php` | `archived_testing_files/tests/test_modules_pagination.php` | 10,221 | `e4ac1dffaaa3c4e34fe73d7abe4d191187f4c058f33a5a4c935e74ea15b909c4` | Pagination regression tests; bootstraps the production database connection. |
| `tests/test_password_recovery_workflow.php` | `archived_testing_files/tests/test_password_recovery_workflow.php` | 4,334 | `b8b1c908649fdec02f3b93f120407b7f96eafc70e1c55cfb34091db5587dce28` | Password recovery workflow tests; uses database/authentication code. |
| `tests/test_po_required_purchasing.php` | `archived_testing_files/tests/test_po_required_purchasing.php` | 34,392 | `ab95e391381e89913c1a0e38938f0ac208025493ead61043dc2cfac9f030e467` | Database-backed purchasing tests; inserts and deletes purchasing/ledger data. |
| `tests/test_po_status_and_total_cost.php` | `archived_testing_files/tests/test_po_status_and_total_cost.php` | 12,546 | `9ee6c05a8c40c41320fcf6f620d50bc3e2159aa8703a0d076f177063b55f028d` | Database-backed PO status and cost tests. |
| `tests/test_receive_item_status_and_ui.php` | `archived_testing_files/tests/test_receive_item_status_and_ui.php` | 17,323 | `bfc7637af768bbf1d39d9563b0c8c2ba538eccd0bbed45c6e60bcc75ff522793` | Receiving workflow/UI regression tests with database access. |
| `tests/test_receiving_and_history.php` | `archived_testing_files/tests/test_receiving_and_history.php` | 11,186 | `b338e0965d745e97ccc94928e7c261f89286d8062646dad37a6b21e6195cb44b` | Database-backed receiving and history tests. |
| `tests/test_setup_security.php` | `archived_testing_files/tests/test_setup_security.php` | 12,393 | `69c73667fc03f5a88fbbb3e70f435a2c05483e1641e56034d50e3e8dcc6963fe` | Setup/security regression tests; bootstraps application database/auth code. |
| `tests/test_shift_review_permissions.php` | `archived_testing_files/tests/test_shift_review_permissions.php` | 1,784 | `572fb39f2a59f4bf5f89fdb2a595f291c1e88ecac362277a29a1f8aff54bf8b8` | Database-backed shift-review permission test. |
| `tests/test_signin_link_behavior.php` | `archived_testing_files/tests/test_signin_link_behavior.php` | 6,704 | `45dd8f9bd997e9bec9a576253570fe22c60caf5d341cb9b1ebffb6c9defe7d1c` | Sign-in link regression test; includes application database/auth bootstrap. |
| `tests/test_stock_out_gl_resolution.php` | `archived_testing_files/tests/test_stock_out_gl_resolution.php` | 8,384 | `50b58a6be88fdcf0dee2d24ef7cc75ef8fffd3c5dc529c80f9b7d9c9e5e4a60d` | Database-backed stock-out/GL resolution tests. |
| `tests/test_task5_purchasing_workflow.php` | `archived_testing_files/tests/test_task5_purchasing_workflow.php` | 52,681 | `d5f55126ce5e8bc95ec938560f2fb29df750cdd1aa75702dae47319398640752` | Database-backed purchasing workflow suite; inserts, updates, and deletes records. |
| `tests/test_user_permission_overrides.php` | `archived_testing_files/tests/test_user_permission_overrides.php` | 3,876 | `2f92147808d301bb0bac647b6017ca05a85e8ceec83f69c00e7aa20bbc03794f` | Database-backed per-user permission override tests. |

## Production references and retained files

- No PHP page, application service, cron job, SQL file, migration, or setup
  script includes or invokes any file under `tests/`.
- The production application, SQL exports, schema, seeds, migration, backup
  scripts, recovery tool, CSS, JavaScript, images, and storage folders remain.
- `README.md`, `DEPLOYMENT.md`, and the prior project cleanup report were
  updated to explain that the suite is external and must not be run against
  production.
- No other testing/debugging/experimental directory or loose test-named file
  was found. The application backup status string `test_snapshot_skipped` is
  retained because it belongs to live backup logic.

## Database and safety

No database connection, query, test, migration, seeder, DDL, or data write was
run. The production database was not modified. No PHP application code, UI,
CSS, JavaScript, or application functionality was changed. The only source
folder removed is the test-only `tests/` directory, and all 27 files are
preserved externally.

The archive is not encrypted. Its ACL is restricted to the current Windows
account, SYSTEM, and local Administrators; verify these permissions before
copying the archive elsewhere.

## Verification

- PHP syntax: **PASS** — `php -l` passed for 37 remaining PHP files; no code
  was executed.
- PHP includes: **PASS** — all 110 literal production `__DIR__` include paths
  resolve to existing files.
- Local page and CSS assets: **PASS** — all 69 checked `href`, `src`, and CSS
  `url()` references resolve.
- Documentation links: **PASS** — all 15 local Markdown links resolve.
- Required deployment, application, SQL, and storage files: **PASS** — all 20
  checked paths remain; no `test/`, `tests/`, `testing/`, or `focs/` folder
  remains in the project.
- Archive: **PASS** — all 27 archived copies match the report's byte counts
  and SHA-256 values; original paths and the source directory are absent.
- Production database: no database commands were issued; no schema or data
  changes were performed.

No browser workflow, database-backed test, fresh staging import, or
end-to-end integration test was performed. These static checks do not
establish full application functionality or deployment readiness.
