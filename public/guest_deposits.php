<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';

auth_require_login($pdo);
auth_require_permission($pdo, 'Collections & Revenue', 'view');

// Standalone Guest Deposits has been unified into Collections & Revenue.
// Redirecting to Collections & Revenue page.
header('Location: collections.php');
exit;
