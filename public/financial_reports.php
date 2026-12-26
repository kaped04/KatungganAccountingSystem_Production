<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';

auth_require_login($pdo);
auth_require_permission($pdo, 'Financial Reports', 'view');

// Unified Accounting Section: Redirect to General Ledger page with Financial Reports tab
$params = $_GET;
$params['tab'] = 'financial-reports';
header('Location: general_ledger.php?' . http_build_query($params));
exit;
