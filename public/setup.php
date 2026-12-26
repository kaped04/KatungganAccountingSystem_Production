<?php

declare(strict_types=1);

/**
 * Katunggan Accounting Management System
 * One-Time Initial Administrator Setup
 *
 * Security Requirements:
 * 1. DISABLED BY DEFAULT: Direct web setup is disabled by default to prevent unauthorized account creation.
 * 2. PERMANENTLY LOCKED when an active Administrator account exists in app_users.
 * 3. Requires server-side authorization token (storage/SETUP_AUTHORIZED) if zero Admins exist.
 * 4. Self-destructs authorization file immediately upon successful setup completion.
 * 5. Requires server-side CSRF validation, password confirmation, and input validation.
 * 6. Automatically logs in the new Admin and redirects to index.php.
 */

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';

// Setup is an unauthenticated administrative bootstrap / locked status page.
// Clear any existing session identity so that visiting setup never retains a logged-in identity,
// and following "Go to Sign In" takes the user directly to a clean, normal login form without auto-login.
auth_clear_identity();

$setupAuthFile = dirname(__DIR__) . '/storage/SETUP_AUTHORIZED';
$tablesReady = false;
$adminExists = false;
$checkError = '';

try {
    // Check if required user and role tables exist
    $tableCheck = $pdo->query("SHOW TABLES LIKE 'app_users'")->fetchColumn();
    if ($tableCheck) {
        $tablesReady = true;
        $adminCount = (int)$pdo->query(
            "SELECT COUNT(*) FROM app_users u
             JOIN app_roles r ON r.id = u.role_id
             WHERE r.name = 'Admin' AND u.status = 'Active'"
        )->fetchColumn();

        if ($adminCount > 0) {
            $adminExists = true;
            // Active Admin exists: purge any bootstrap authorization file immediately
            if (file_exists($setupAuthFile)) {
                @unlink($setupAuthFile);
            }
        }
    }
} catch (Throwable $e) {
    error_log('Setup table check failed: ' . $e->getMessage());
    $checkError = 'Unable to verify database tables. Please check your configuration.';
}

$isSetupAuthorized = file_exists($setupAuthFile);
$expectedToken = '';
if ($isSetupAuthorized) {
    $expectedToken = trim((string)@file_get_contents($setupAuthFile));
}

// 1. If Admin already exists, permanently lock this page and return HTTP 403 Forbidden
if ($adminExists) {
    http_response_code(403);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        exit('Initial setup has already been completed. Account creation is disabled.');
    }
}

// 2. Disabled by default: if tables are not ready or setup is not explicitly authorized on the server
if (!$adminExists && !$isSetupAuthorized) {
    http_response_code(403);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        exit('Initial setup is disabled by default. To create an administrator account, use the server CLI tool (app/cli_admin_recovery.php) or authorize setup on the server.');
    }
}

$error = '';
$success = false;
$csrf = auth_csrf_token();

if (!$adminExists && $tablesReady && $isSetupAuthorized && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    auth_verify_csrf();

    $bootstrapToken = trim((string)($_POST['setup_token'] ?? $_GET['token'] ?? ''));
    if ($expectedToken !== '' && !hash_equals($expectedToken, $bootstrapToken)) {
        $error = 'Invalid or missing server bootstrap token. Please verify the token generated on the server.';
    } else {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $passwordConfirm = (string)($_POST['password_confirm'] ?? '');
        $pin = trim((string)($_POST['pin'] ?? ''));
        $pinConfirm = trim((string)($_POST['pin_confirm'] ?? ''));

        if ($fullName === '' || mb_strlen($fullName) > 160) {
            $error = 'Please enter a valid administrator full name (max 160 characters).';
        } elseif ($username === '' || !preg_match('/^[a-zA-Z0-9_.-]{3,50}$/', $username)) {
            $error = 'Username must be between 3 and 50 characters (letters, numbers, underscores, dashes, dots).';
        } elseif (mb_strlen($password) < 8) {
            $error = 'Password must be at least 8 characters long.';
        } elseif ($password !== $passwordConfirm) {
            $error = 'Passwords do not match. Please verify both password fields.';
        } elseif ($pin === '' || !preg_match('/^[0-9]{4,8}$/', $pin)) {
            $error = 'Security PIN must be between 4 and 8 digits.';
        } elseif ($pin !== $pinConfirm) {
            $error = 'Security PINs do not match. Please verify both PIN fields.';
        } else {
            try {
                $pdo->beginTransaction();

                // Double check inside transaction to prevent race conditions
                $checkStmt = $pdo->query(
                    "SELECT COUNT(*) FROM app_users u
                     JOIN app_roles r ON r.id = u.role_id
                     WHERE r.name = 'Admin' AND u.status = 'Active' FOR UPDATE"
                );
                if ((int)$checkStmt->fetchColumn() > 0) {
                    $pdo->rollBack();
                    if (file_exists($setupAuthFile)) {
                        @unlink($setupAuthFile);
                    }
                    $adminExists = true;
                    $error = 'An Administrator account has already been initialized.';
                } else {
                    // Ensure Admin role exists
                    $roleStmt = $pdo->prepare("SELECT id FROM app_roles WHERE name = 'Admin' LIMIT 1");
                    $roleStmt->execute();
                    $roleId = $roleStmt->fetchColumn();

                    if (!$roleId) {
                        $insertRole = $pdo->prepare("INSERT INTO app_roles (name, is_system) VALUES ('Admin', 1)");
                        $insertRole->execute();
                        $roleId = (int)$pdo->lastInsertId();
                    } else {
                        $roleId = (int)$roleId;
                    }

                    // Hash password and PIN securely
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                    $pinHash = password_hash($pin, PASSWORD_DEFAULT);

                    // Insert the primary Administrator user
                    $insertUser = $pdo->prepare(
                        "INSERT INTO app_users (full_name, username, password_hash, role_id, status, created_at, last_login)
                         VALUES (?, ?, ?, ?, 'Active', NOW(), NOW())"
                    );
                    $insertUser->execute([$fullName, $username, $passwordHash, $roleId]);
                    $newUserId = (int)$pdo->lastInsertId();

                    // Save Admin security PIN
                    $savePin = $pdo->prepare(
                        "INSERT INTO app_security_settings (setting_key, setting_value)
                         VALUES ('admin_pin_hash', ?)
                         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
                    );
                    $savePin->execute([$pinHash]);

                    // Record in audit log if table exists
                    try {
                        $auditStmt = $pdo->prepare(
                            "INSERT INTO audit_log (user_id, actor, action, entity, record_id, details)
                             VALUES (?, ?, 'Initial Admin Setup', 'app_users', ?, ?)"
                        );
                        $auditStmt->execute([
                            $newUserId,
                            $fullName,
                            $newUserId,
                            json_encode(['username' => $username, 'role' => 'Admin'], JSON_UNESCAPED_UNICODE)
                        ]);
                    } catch (Throwable) {
                        // Non-critical audit table logging
                    }

                    $pdo->commit();

                    // Immediately destroy authorization token file to lock setup permanently
                    if (file_exists($setupAuthFile)) {
                        @unlink($setupAuthFile);
                    }

                    // Automatically log in the newly created administrator
                    session_regenerate_id(true);
                    $_SESSION['auth_user_id'] = $newUserId;
                    $_SESSION['auth_username'] = $username;
                    $_SESSION['user_id'] = $newUserId;
                    $_SESSION['user_name'] = $fullName;
                    $_SESSION['user_role'] = 'Admin';
                    $_SESSION['user_profile_photo'] = null;
                    $_SESSION['role_id'] = $roleId;
                    unset($_SESSION['expenses_previous_identity'], $_SESSION['pi_user_name'], $_SESSION['pi_user_role']);

                    $_SESSION['setup_success'] = 'Welcome! Your Katunggan Accounting System administrator account has been created successfully.';
                    header('Location: index.php');
                    exit;
                }
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Initial admin setup failed: ' . $ex->getMessage());
                $error = 'Setup could not be completed due to a server error. Please try again.';
            }
        }
    }
}

// --------------------------------------------------------------------------
// Locked State: Clean, minimal, professional UI when Admin already exists
// --------------------------------------------------------------------------
if ($adminExists):
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Setup Locked | Katunggan Accounting</title>
    <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">
    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background-color: #f8fafc;
            color: #1e293b;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        .locked-card {
            background-color: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 44px 38px 36px;
            max-width: 500px;
            width: 100%;
            box-shadow: 0 10px 25px -5px rgba(8, 48, 107, 0.05), 0 4px 10px -2px rgba(0, 0, 0, 0.03);
        }
        .lock-icon-container {
            width: 54px;
            height: 54px;
            border-radius: 12px;
            background-color: #eef4fc;
            border: 1px solid rgba(8, 48, 107, 0.12);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 20px;
        }
        .lock-icon {
            width: 26px;
            height: 26px;
        }
        .locked-title {
            color: #08306B;
            font-size: 26px;
            font-weight: 700;
            margin-bottom: 14px;
            letter-spacing: -0.3px;
            line-height: 1.25;
        }
        .locked-desc {
            color: #334155;
            font-size: 15px;
            line-height: 1.65;
            margin-bottom: 28px;
        }
        .btn-signin {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background-color: #08306B;
            color: #ffffff;
            font-size: 15px;
            font-weight: 600;
            text-decoration: none;
            padding: 12px 24px;
            border-radius: 8px;
            box-shadow: 0 4px 12px rgba(8, 48, 107, 0.18);
            transition: background-color 0.15s ease, box-shadow 0.15s ease, transform 0.1s ease;
        }
        .btn-signin:hover {
            background-color: #0d3f8a;
            color: #ffffff;
            box-shadow: 0 6px 16px rgba(8, 48, 107, 0.25);
            transform: translateY(-1px);
        }
        .btn-signin:active {
            transform: translateY(0);
        }
        .btn-signin:focus-visible {
            outline: 2px solid #08306B;
            outline-offset: 3px;
        }
        .btn-arrow {
            transition: transform 0.15s ease;
        }
        .btn-signin:hover .btn-arrow {
            transform: translateX(3px);
        }
        .locked-footer {
            margin-top: 36px;
            padding-top: 18px;
            border-top: 1px solid #e2e8f0;
            color: #64748b;
            font-size: 13px;
            line-height: 1.4;
        }
    </style>
</head>
<body>
    <main class="locked-card">
        <div class="lock-icon-container">
            <svg class="lock-icon" viewBox="0 0 24 24" fill="none" stroke="#08306B" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
            </svg>
        </div>
        <h1 class="locked-title" id="setup-title">Setup Locked</h1>
        <p class="locked-desc">The primary administrator account is already configured. For system security, initial setup is permanently locked. Account creation via this endpoint is completely disabled.</p>
        <a href="login.php" class="btn-signin">
            <span>Go to Sign In</span>
            <svg class="btn-arrow" viewBox="0 0 20 20" fill="currentColor" width="18" height="18" aria-hidden="true">
                <path fill-rule="evenodd" d="M10.293 3.293a1 1 0 011.414 0l6 6a1 1 0 010 1.414l-6 6a1 1 0 01-1.414-1.414L14.586 11H3a1 1 0 110-2h11.586l-4.293-4.293a1 1 0 010-1.414z" clip-rule="evenodd" />
            </svg>
        </a>
        <p class="locked-footer">Katunggan Cove Resort · Accounting Management System</p>
    </main>
</body>
</html>
<?php
return;
endif;
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Initial System Setup | Katunggan Accounting</title>
    <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">
    <link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>">
    <link rel="stylesheet" href="css/collections.css">
    <link rel="stylesheet" href="css/auth.css">
</head>
<body class="auth-page">
    <main class="auth-shell">
        <section class="auth-card" aria-labelledby="setup-title">
            <!-- Left Branding Panel (50% Blue-Purple Full Height) -->
            <div class="auth-brand-panel">
                <div class="auth-brand-glow"></div>
                <div class="auth-brand-content">
                    <div class="auth-brand-logo-large">
                        <img src="asset/logo/logo.png" alt="Katunggan Cove Resort Logo">
                    </div>
                    <h1 class="auth-brand-title">Katunggan Cove Resort</h1>
                    <p class="auth-brand-subtitle">Accounting Management System</p>
                </div>
            </div>

            <!-- Right Setup Form Section (50% White Area) -->
            <div class="auth-form-panel">
                <div class="auth-form-inner">
                    <?php if (!$tablesReady): ?>
                        <div class="auth-heading">
                            <h1 class="page-title" id="setup-title">Database Setup Required</h1>
                            <p class="page-description">The database tables have not been created yet.</p>
                        </div>
                        <div class="notice notice-error" style="margin-bottom: 24px;">
                            Please import <code>database/katunggan_accounting_production.sql</code> into a new database in phpMyAdmin, then reload this page.
                        </div>
                        <a href="setup.php" class="btn btn-secondary auth-submit" style="display: block; text-align: center; text-decoration: none; padding: 12px;">Reload Setup</a>

                    <?php elseif (!$isSetupAuthorized): ?>
                        <div class="auth-heading">
                            <h1 class="page-title" id="setup-title">Initial Setup Disabled</h1>
                            <p class="page-description">Direct web setup is disabled for security protection.</p>
                        </div>
                        <div class="notice notice-error" style="margin-bottom: 24px;">
                            Administrator account creation is disabled by default. To bootstrap the initial administrator account, run the CLI recovery tool from the server console:
                            <br><br>
                            <code>php app/cli_admin_recovery.php</code>
                            <br><br>
                            or create an authorized bootstrap file at <code>storage/SETUP_AUTHORIZED</code>.
                        </div>
                        <a href="login.php" class="btn btn-primary auth-submit" style="display: block; text-align: center; text-decoration: none; padding: 12px;">Go to Sign In</a>

                    <?php else: ?>
                        <div class="auth-heading">
                            <h1 class="page-title" id="setup-title">Create Admin Account</h1>
                            <p class="page-description">Set up your primary administrator credentials.</p>
                        </div>

                        <!-- Error is presented via pop-up dialog rather than page text so user can fix it immediately -->

                        <form class="auth-form" method="post" action="setup.php" id="adminSetupForm" autocomplete="off">
                            <input type="hidden" name="_auth_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                            <?php if ($expectedToken !== ''): ?>
                                <div class="form-field">
                                    <label for="setup_token">Server Bootstrap Token</label>
                                    <input id="setup_token" name="setup_token" type="text" required autocomplete="off" value="<?= htmlspecialchars($_POST['setup_token'] ?? $_GET['token'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="Enter token from storage/SETUP_AUTHORIZED">
                                </div>
                            <?php endif; ?>

                            <div class="form-field">
                                <label for="full_name">Administrator Full Name</label>
                                <input id="full_name" name="full_name" type="text" required maxlength="160" value="<?= htmlspecialchars($_POST['full_name'] ?? 'System Administrator', ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. System Administrator">
                            </div>

                            <div class="form-field">
                                <label for="username">Admin Username</label>
                                <input id="username" name="username" type="text" required maxlength="50" autocomplete="off" value="<?= htmlspecialchars($_POST['username'] ?? 'admin', ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g. admin">
                            </div>

                            <div class="form-field">
                                <label for="password">Password (min 8 characters)</label>
                                <div class="password-field-wrapper">
                                    <input id="password" name="password" type="password" required autocomplete="new-password" placeholder="Create a strong password">
                                    <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password">
                                        <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                            <circle cx="12" cy="12" r="3"></circle>
                                        </svg>
                                        <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;">
                                            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                                            <line x1="1" y1="1" x2="23" y2="23"></line>
                                        </svg>
                                    </button>
                                </div>
                            </div>

                            <div class="form-field">
                                <label for="password_confirm">Confirm Password</label>
                                <div class="password-field-wrapper">
                                    <input id="password_confirm" name="password_confirm" type="password" required autocomplete="new-password" placeholder="Re-enter your password">
                                    <button type="button" class="password-toggle-btn" aria-label="Show password" title="Show password">
                                        <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                            <circle cx="12" cy="12" r="3"></circle>
                                        </svg>
                                        <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;">
                                            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                                            <line x1="1" y1="1" x2="23" y2="23"></line>
                                        </svg>
                                    </button>
                                </div>
                            </div>

                            <div class="form-field">
                                <label for="pin">Security PIN (4 to 8 digits)</label>
                                <div class="password-field-wrapper">
                                    <input id="pin" name="pin" type="password" inputmode="numeric" required pattern="[0-9]{4,8}" maxlength="8" autocomplete="off" placeholder="e.g. 1234 (used for security authorization)">
                                    <button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN">
                                        <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                            <circle cx="12" cy="12" r="3"></circle>
                                        </svg>
                                        <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;">
                                            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                                            <line x1="1" y1="1" x2="23" y2="23"></line>
                                        </svg>
                                    </button>
                                </div>
                            </div>

                            <div class="form-field">
                                <label for="pin_confirm">Confirm Security PIN</label>
                                <div class="password-field-wrapper">
                                    <input id="pin_confirm" name="pin_confirm" type="password" inputmode="numeric" required pattern="[0-9]{4,8}" maxlength="8" autocomplete="off" placeholder="Re-enter your security PIN">
                                    <button type="button" class="password-toggle-btn" aria-label="Show PIN" title="Show PIN">
                                        <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                            <circle cx="12" cy="12" r="3"></circle>
                                        </svg>
                                        <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;">
                                            <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                                            <line x1="1" y1="1" x2="23" y2="23"></line>
                                        </svg>
                                    </button>
                                </div>
                            </div>

                            <button class="btn btn-primary auth-submit" type="submit" style="margin-top: 10px;">Initialize &amp; Sign In</button>
                        </form>
                    <?php endif; ?>

                    <p class="auth-footer">Katunggan Cove Resort · Accounting Management System</p>
                </div>
            </div>
        </section>
    </main>

    <?php if (!$adminExists && $tablesReady && $isSetupAuthorized): ?>
    <!-- Pop-up Alert Modal (displayed when input such as Admin PIN or Password is invalid) -->
    <div class="auth-popup-overlay <?= $error !== '' ? 'show' : '' ?>" id="errorModal" role="dialog" aria-modal="true" aria-labelledby="errorModalTitle">
        <div class="auth-popup-dialog">
            <div class="auth-popup-icon">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"></path>
                </svg>
            </div>
            <h2 class="auth-popup-title" id="errorModalTitle">
                <?= (stripos($error, 'PIN') !== false) ? 'Security PIN Invalid' : ((stripos($error, 'Password') !== false) ? 'Password Error' : 'Setup Notice') ?>
            </h2>
            <p class="auth-popup-message" id="errorModalMessage"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
            <div class="auth-popup-actions">
                <button type="button" class="auth-popup-btn" id="errorModalBtn">
                    <?= (stripos($error, 'PIN') !== false) ? 'Change PIN' : ((stripos($error, 'Password') !== false) ? 'Change Password' : 'Fix Input') ?>
                </button>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            // Eye icon show/hide toggle for password and PIN fields
            document.querySelectorAll('.password-toggle-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    const wrapper = this.closest('.password-field-wrapper');
                    if (!wrapper) return;
                    const input = wrapper.querySelector('input');
                    if (!input) return;

                    const isPassword = input.getAttribute('type') === 'password';
                    input.setAttribute('type', isPassword ? 'text' : 'password');

                    const isPin = (input.id && input.id.includes('pin')) || (input.name && input.name.includes('pin'));
                    const term = isPin ? 'PIN' : 'password';
                    const label = isPassword ? ('Hide ' + term) : ('Show ' + term);
                    this.setAttribute('aria-label', label);
                    this.setAttribute('title', label);

                    const eyeShow = this.querySelector('.eye-show');
                    const eyeHide = this.querySelector('.eye-hide');
                    if (eyeShow && eyeHide) {
                        eyeShow.style.display = isPassword ? 'none' : 'block';
                        eyeHide.style.display = isPassword ? 'block' : 'none';
                    }
                });
            });

            // Pop-up modal handler for invalid PIN / password inputs
            const errorModal = document.getElementById('errorModal');
            const errorModalBtn = document.getElementById('errorModalBtn');
            const errorTitle = document.getElementById('errorModalTitle');
            const errorMessage = document.getElementById('errorModalMessage');

            function showModal(title, msg, targetInputId, actionLabel) {
                if (!errorModal) return;
                errorTitle.textContent = title;
                errorMessage.textContent = msg;
                errorModalBtn.textContent = actionLabel || 'Change Input';
                errorModalBtn.dataset.targetInput = targetInputId || '';
                errorModal.classList.add('show');
                errorModalBtn.focus();
            }

            function closeModalAndFocus() {
                if (!errorModal) return;
                errorModal.classList.remove('show');
                const targetId = errorModalBtn.dataset.targetInput;
                if (targetId) {
                    const el = document.getElementById(targetId);
                    if (el) {
                        el.focus();
                        if (typeof el.select === 'function') el.select();
                    }
                }
            }

            if (errorModalBtn) {
                errorModalBtn.addEventListener('click', closeModalAndFocus);
            }

            if (errorModal) {
                errorModal.addEventListener('click', function (e) {
                    if (e.target === errorModal) closeModalAndFocus();
                });
            }

            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && errorModal && errorModal.classList.contains('show')) {
                    closeModalAndFocus();
                }
            });

            // If server-side error occurred on page load, identify which input to focus on close
            <?php if ($error !== ''): ?>
                (function () {
                    const serverError = <?= json_encode($error) ?>;
                    let targetInput = 'pin';
                    if (serverError.includes('PINs do not match')) {
                        targetInput = 'pin_confirm';
                    } else if (serverError.includes('Security PIN')) {
                        targetInput = 'pin';
                    } else if (serverError.includes('Passwords do not match')) {
                        targetInput = 'password_confirm';
                    } else if (serverError.includes('Password')) {
                        targetInput = 'password';
                    } else if (serverError.includes('username')) {
                        targetInput = 'username';
                    }
                    if (errorModalBtn) {
                        errorModalBtn.dataset.targetInput = targetInput;
                    }
                })();
            <?php endif; ?>

            // Client-side pre-validation: popup instantly before submit so user can change input immediately
            const setupForm = document.getElementById('adminSetupForm');
            if (setupForm) {
                setupForm.addEventListener('submit', function (e) {
                    const pass = document.getElementById('password').value;
                    const passConf = document.getElementById('password_confirm').value;
                    const pin = document.getElementById('pin').value;
                    const pinConf = document.getElementById('pin_confirm').value;

                    if (pass.length < 8) {
                        e.preventDefault();
                        showModal('Password Error', 'Password must be at least 8 characters long.', 'password', 'Change Password');
                        return;
                    }
                    if (pass !== passConf) {
                        e.preventDefault();
                        showModal('Password Error', 'Passwords do not match. Please verify both password fields.', 'password_confirm', 'Change Password');
                        return;
                    }
                    if (!/^[0-9]{4,8}$/.test(pin)) {
                        e.preventDefault();
                        showModal('Security PIN Invalid', 'Security PIN must be between 4 and 8 digits.', 'pin', 'Change PIN');
                        return;
                    }
                    if (pin !== pinConf) {
                        e.preventDefault();
                        showModal('Security PIN Invalid', 'Security PINs do not match. Please verify both PIN fields.', 'pin_confirm', 'Change PIN');
                        return;
                    }
                });
            }
        });
    </script>
    <?php endif; ?>
</body>
</html>

