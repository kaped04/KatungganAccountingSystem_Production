<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';

auth_require_login($pdo);
auth_require_permission($pdo, 'Financial Reports', 'view');

header('Location: general_ledger.php?tab=financial-reports');
exit;