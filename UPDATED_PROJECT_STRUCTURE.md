# Updated Project Structure

The tree below shows the maintained project structure after cleanup. Git
internals are not expanded in the listing and were not a cleanup target. The
external archive and pre-cleanup ZIP are outside this project.

```text
KatungganAccountingSystem_Production/
├── .git/                              # Git metadata; not expanded in this tree
├── .gitignore
├── README.md                          # Project overview and documentation entry point
├── DEPLOYMENT.md                      # Deployment, installation, backup, safety guidance
├── PROJECT_CLEANUP_REPORT.md
├── PROJECT_FILE_REMOVAL_LOG.md
├── PROJECT_TEST_DEBUG_SECOND_PASS_REPORT.md
├── PROJECT_TEST_FOLDER_CLEANUP_REPORT.md
├── UPDATED_PROJECT_STRUCTURE.md
├── app/
│   ├── .htaccess
│   ├── accounting_tabs.php
│   ├── auth.php
│   ├── backup.php
│   ├── cli_admin_recovery.php
│   ├── config.php
│   ├── config.local.php.example
│   ├── database.php
│   ├── general_ledger.php
│   ├── header.php
│   ├── inventory_catalog.php
│   ├── inventory_import.php
│   ├── notifications.php
│   ├── pagination.php
│   ├── permissions.php
│   ├── profile_photo_section.php
│   ├── profile_photos.php
│   ├── purchase_inventory.php
│   ├── revenue_categories.php
│   ├── sidebar.php
│   └── cron/
│       └── backup.php
├── database/
│   ├── .htaccess
│   ├── README.md
│   ├── katunggan_accounting_production.sql
│   ├── production_baseline_seed.sql
│   ├── production_schema.sql
│   ├── backups/                       # Empty ignored location for local SQL backups
│   └── migrations/
│       └── 029_daily_collection_register.sql
├── public/                            # Configure Apache document root here
│   ├── .htaccess
│   ├── change_password.php
│   ├── chart_of_accounts.php
│   ├── collections.php
│   ├── cron_backup.php
│   ├── expenses.php
│   ├── financial_reports.php
│   ├── general_ledger.php
│   ├── guest_deposits.php
│   ├── index.php
│   ├── inventory.php
│   ├── login.php
│   ├── logout.php
│   ├── notification_action.php
│   ├── profile_photo.php
│   ├── purchases.php
│   ├── reports.php
│   ├── settings.php
│   ├── setup.php
│   ├── asset/
│   │   └── logo/
│   │       └── logo.png
│   ├── css/
│   │   ├── accounting.css
│   │   ├── auth.css
│   │   ├── collections.css
│   │   ├── dashboard.css
│   │   ├── expenses.css
│   │   ├── inventory.css
│   │   ├── profile.css
│   │   ├── purchases.css
│   │   └── sidebar.css
│   ├── fonts/
│   │   ├── OFL.txt
│   │   ├── Poppins-Bold.ttf
│   │   ├── Poppins-Medium.ttf
│   │   ├── Poppins-Regular.ttf
│   │   └── Poppins-SemiBold.ttf
│   └── js/
│       ├── accounting_reports.js
│       ├── collections.js
│       ├── dashboard.js
│       ├── expenses.js
│       ├── header.js
│       ├── inventory.js
│       ├── plain_report_print.js
│       ├── profile-photo.js
│       ├── purchases.js
│       └── settings-tabs.js
└── storage/
│   ├── .htaccess
│   ├── backups/
│   │   └── .gitkeep
│   ├── invoices/
│   │   └── .gitkeep
│   └── profile_photos/
│       └── .gitkeep
```

Historical audits, implementation reports, and dated design specifications
were archived externally, preserving their project-relative paths. They are
listed with reasons and checksums in
[the file removal log](./PROJECT_FILE_REMOVAL_LOG.md).
The regression and diagnostic scripts are also archived outside the
production project; see
[the test-folder cleanup report](./PROJECT_TEST_FOLDER_CLEANUP_REPORT.md).
