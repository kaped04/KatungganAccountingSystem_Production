<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';

auth_require_login($pdo);

// Unified Accounting Section: Redirect to General Ledger page with Financial Reports tab
$params = $_GET;
$params['tab'] = 'financial-reports';
header('Location: general_ledger.php?' . http_build_query($params));
exit;
