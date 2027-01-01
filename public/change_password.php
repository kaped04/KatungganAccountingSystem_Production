<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';

$authUser = auth_require_login($pdo);

// If user does not need to change password, redirect to their authorized landing page
if (empty($authUser['must_change_password'])) {
    header('Location: ' . (auth_default_landing_page($pdo) ?? 'settings.php#section-profile'));
    exit;
}

$error = '';
$csrf = auth_csrf_token();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    auth_verify_csrf();

    $currentPassword = (string)($_POST['current_password'] ?? '');
    $newPassword = (string)($_POST['new_password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');
    $userId = (int)$authUser['id'];

    if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
        $error = 'Please fill in all password fields.';
    } elseif (($passwordPolicyError = auth_password_policy_error($newPassword)) !== null) {
        $error = 'New ' . strtolower($passwordPolicyError);
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'New password and confirmation do not match.';
    } else {
        try {
            $stmt = $pdo->prepare('SELECT password_hash, username FROM app_users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row || !password_verify($currentPassword, (string)$row['password_hash'])) {
                $error = 'Current temporary password is incorrect. Please try again.';
            } elseif (password_verify($newPassword, (string)$row['password_hash'])) {
                $error = 'New password cannot be the same as your temporary password. Please choose a different password.';
            } else {
                $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
                $pdo->beginTransaction();
                $update = $pdo->prepare('UPDATE app_users SET password_hash = ?, password_changed_at = NOW(), must_change_password = 0, failed_login_attempts = 0 WHERE id = ? AND status = \'Active\'');
                $update->execute([$newHash, $userId]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('The password could not be updated. Please sign in and try again.');
                }
                pi_audit($pdo, 'Temporary Password Updated', 'app_users', $userId, [
                    'username' => $row['username'],
                ], $authUser['name'] . ' [' . $authUser['role'] . ']');
                $pdo->commit();

                $_SESSION['must_change_password'] = false;
                $_SESSION['auth_pwd_token'] = substr(hash('sha256', $newHash), 0, 16);

                $_SESSION['flash_notice'] = 'Password updated successfully. Welcome to ' . app_general_setting($pdo, 'system_name') . '.';
                header('Location: ' . (auth_default_landing_page($pdo) ?? 'settings.php#section-profile'));
                exit;
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Change password failed: ' . $e->getMessage());
            $error = 'An error occurred while updating your password. Please try again.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f5f8fd">
    <title><?= app_page_title($pdo, 'Set New Password') ?></title>
    <link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>">
    <link rel="stylesheet" href="css/collections.css?v=<?= filemtime(__DIR__ . '/css/collections.css') ?>">
    <link rel="stylesheet" href="css/auth.css?v=<?= filemtime(__DIR__ . '/css/auth.css') ?>">
    <style>
        html,
        body {
            min-height: 100%;
            background-color: var(--page-bg, #f5f8fd);
            color: var(--text, #334155);
            font-family: 'Poppins', -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
        }
        .change-pwd-container {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            background-color: var(--page-bg, #f5f8fd);
        }
        .change-pwd-card {
            width: 100%;
            max-width: 480px;
            background: #ffffff;
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.06);
            padding: 32px;
        }
        .change-pwd-brand {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
            width: fit-content;
            max-width: 100%;
            margin: 0 auto 24px;
            text-align: center;
        }
        .change-pwd-logo {
            width: 44px;
            height: 44px;
            object-fit: contain;
        }
        .change-pwd-brand-title {
            font-size: 18px;
            font-weight: 700;
            color: #0f172a;
            margin: 0;
            line-height: 1.2;
        }
        .change-pwd-brand-sub {
            font-size: 12px;
            color: #64748b;
            margin: 0;
        }
        .change-pwd-title {
            font-size: 20px;
            font-weight: 700;
            color: #0f172a;
            margin: 0 0 8px 0;
        }
        .change-pwd-desc {
            font-size: 13.5px;
            color: #475569;
            line-height: 1.5;
            margin: 0 0 20px 0;
        }
        .form-field {
            margin-bottom: 18px;
        }
        .form-field label {
            display: block;
            font-size: 13px;
            font-weight: 600;
            color: #1e293b;
            margin-bottom: 6px;
        }
        .password-field-wrapper {
            position: relative;
            display: flex;
            align-items: center;
        }
        .password-field-wrapper input {
            width: 100%;
            height: 42px;
            padding: 8px 42px 8px 12px;
            font-size: 14px;
            font-family: inherit;
            border: 1px solid var(--border);
            border-radius: 6px;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }
        .password-field-wrapper input:focus {
            border-color: #2563eb;
            outline: none;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
        }
        .password-toggle-btn {
            position: absolute;
            right: 10px;
            background: none;
            border: none;
            padding: 4px;
            cursor: pointer;
            color: #64748b;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .password-toggle-btn:hover {
            color: #0f172a;
        }
        .change-pwd-actions {
            margin-top: 24px;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .change-pwd-actions .btn {
            height: 42px;
            font-size: 14px;
            font-weight: 600;
            border-radius: 6px;
            justify-content: center;
        }
        .signout-form {
            text-align: center;
            margin-top: 8px;
        }
        .signout-btn {
            background: none;
            border: none;
            color: #64748b;
            font-size: 13px;
            cursor: pointer;
            text-decoration: underline;
        }
        .signout-btn:hover {
            color: #dc2626;
        }
    </style>
</head>
<body>
    <div class="change-pwd-container">
        <div class="change-pwd-card">
            <div class="change-pwd-brand">
                <img src="asset/logo/logo.png" alt="<?= htmlspecialchars(app_general_setting($pdo, 'business_name') !== '' ? app_general_setting($pdo, 'business_name') : 'Business logo', ENT_QUOTES, 'UTF-8') ?>" class="change-pwd-logo">
                <div>
                    <h1 class="change-pwd-brand-title"><?= htmlspecialchars(app_general_setting($pdo, 'business_name') !== '' ? app_general_setting($pdo, 'business_name') : 'General Settings Required', ENT_QUOTES, 'UTF-8') ?></h1>
                    <p class="change-pwd-brand-sub"><?= htmlspecialchars(app_general_setting($pdo, 'system_name') !== '' ? app_general_setting($pdo, 'system_name') : 'System branding is not configured', ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>

            <h2 class="change-pwd-title">Set Your New Password</h2>
            <p class="change-pwd-desc">
                Welcome, <strong><?= htmlspecialchars((string)$authUser['name'], ENT_QUOTES, 'UTF-8') ?></strong>!
                Your account was assigned a temporary password. Please create your personal password before accessing the system.
            </p>

            <?php if (!empty($error)): ?>
                <div class="settings-notice settings-error" role="alert" style="margin-bottom: 20px;"><span class="validation-note"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></span></div>
            <?php endif; ?>

            <form method="post" action="change_password.php" id="changePasswordForm">
                <input type="hidden" name="_auth_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">

                <div class="form-field">
                    <label for="currentPassword">Current Temporary Password <span style="color: #dc2626;">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" name="current_password" id="currentPassword" required autocomplete="current-password" placeholder="Enter temporary password">
                        <button type="button" class="password-toggle-btn js-toggle-pwd" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                </div>

                <div class="form-field">
                    <label for="newPassword">New Password <span style="color: #dc2626;">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" name="new_password" id="newPassword" required minlength="<?= AUTH_PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" placeholder="At least <?= AUTH_PASSWORD_MIN_LENGTH ?> characters">
                        <button type="button" class="password-toggle-btn js-toggle-pwd" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                </div>

                <div class="form-field">
                    <label for="confirmPassword">Confirm New Password <span style="color: #dc2626;">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" name="confirm_password" id="confirmPassword" required minlength="<?= AUTH_PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" placeholder="Confirm your new password">
                        <button type="button" class="password-toggle-btn js-toggle-pwd" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                </div>

                <div class="change-pwd-actions">
                    <button type="submit" class="btn btn-primary" id="updatePasswordBtn">Update Password</button>
                </div>
            </form>

            <form method="post" action="logout.php" class="signout-form">
                <input type="hidden" name="_auth_csrf" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="signout-btn">Cancel &amp; Sign Out</button>
            </form>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('.js-toggle-pwd').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    const wrapper = btn.closest('.password-field-wrapper');
                    const input = wrapper ? wrapper.querySelector('input') : null;
                    if (!input) return;

                    const isPass = input.getAttribute('type') === 'password';
                    input.setAttribute('type', isPass ? 'text' : 'password');
                    btn.setAttribute('aria-label', isPass ? 'Hide password' : 'Show password');
                    btn.setAttribute('title', isPass ? 'Hide password' : 'Show password');

                    const eyeShow = btn.querySelector('.eye-show');
                    const eyeHide = btn.querySelector('.eye-hide');
                    if (eyeShow && eyeHide) {
                        eyeShow.style.display = isPass ? 'none' : 'block';
                        eyeHide.style.display = isPass ? 'block' : 'none';
                    }
                });
            });
        });
    </script>
    <script src="js/system_messages.js?v=<?= filemtime(__DIR__ . '/js/system_messages.js') ?>"></script>
</body>
</html>
