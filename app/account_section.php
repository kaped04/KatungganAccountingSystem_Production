<?php
$accountName = (string)($authUser['name'] ?? $_SESSION['user_name'] ?? '');
$accountRole = (string)($authUser['role'] ?? $_SESSION['user_role'] ?? 'User');
$accountUsername = (string)($authUser['username'] ?? $_SESSION['auth_username'] ?? '');
$accountFirstName = preg_split('/\s+/u', trim($accountName), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '';
$accountInitial = $accountFirstName !== '' ? mb_strtoupper(mb_substr($accountFirstName, 0, 1, 'UTF-8'), 'UTF-8') : 'U';
$accountId = (int)($authUser['id'] ?? 0);
$accountRecord = null;
$accountActivity = [];
if ($accountId > 0) {
    $accountRecordStmt = $pdo->prepare("SELECT status, last_login, password_changed_at, locked_until,
        CASE WHEN locked_until IS NOT NULL AND locked_until > NOW() THEN 1 ELSE 0 END AS locked_now
        FROM app_users WHERE id = ? LIMIT 1");
    $accountRecordStmt->execute([$accountId]);
    $accountRecord = $accountRecordStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($accountRecord && empty($accountRecord['password_changed_at'])) {
        $passwordAuditStmt = $pdo->prepare("SELECT MAX(created_at) FROM audit_log
            WHERE entity = 'app_users' AND record_id = ?
              AND (action IN ('User Changed Personal Password', 'Temporary Password Updated', 'Admin Password Recovered via CLI')
                   OR action LIKE 'Password Reset by Admin%')");
        $passwordAuditStmt->execute([$accountId]);
        $accountRecord['password_changed_at'] = $passwordAuditStmt->fetchColumn() ?: null;
    }

    $activityStmt = $pdo->prepare("SELECT action, details, created_at FROM audit_log
        WHERE record_id = ? AND entity IN ('app_users', 'app_user_security_pins')
        ORDER BY created_at DESC, id DESC LIMIT 12");
    $activityStmt->execute([$accountId]);
    foreach ($activityStmt->fetchAll(PDO::FETCH_ASSOC) as $activityRow) {
        $action = (string)$activityRow['action'];
        $details = json_decode((string)($activityRow['details'] ?? ''), true);
        $descriptions = [];
        if (in_array($action, ['User Changed Personal Password', 'Temporary Password Updated'], true)) {
            $descriptions[] = 'Password changed';
        } elseif (str_starts_with($action, 'Password Reset by Admin')) {
            $descriptions[] = 'Password reset by an administrator';
        } elseif ($action === 'Admin Password Recovered via CLI') {
            $descriptions[] = 'Password recovered by an administrator';
        } elseif (in_array($action, ['User Updated Account Information', 'User Account Updated'], true)) {
            if (is_array($details)) {
                if (isset($details['old_username'], $details['new_username']) && $details['old_username'] !== $details['new_username']) {
                    $descriptions[] = 'Username changed';
                }
                if (isset($details['old_full_name'], $details['new_full_name']) && $details['old_full_name'] !== $details['new_full_name']) {
                    $descriptions[] = 'Full name updated';
                }
                if (!$descriptions && isset($details['old_role_id'], $details['new_role_id']) && $details['old_role_id'] !== $details['new_role_id']) {
                    $descriptions[] = 'Account role updated';
                }
            }
        } elseif ($action === 'User Account Status Changed') {
            $descriptions[] = 'Account status changed';
        } elseif (str_starts_with($action, 'User Account Unlocked')) {
            $descriptions[] = 'Account unlocked';
        } elseif (str_contains(strtolower($action), 'pin')) {
            $descriptions[] = 'Account security PIN updated';
        } elseif (str_starts_with($action, 'User Created:') || str_starts_with($action, 'Admin Account Created')) {
            $descriptions[] = 'Account created';
        }

        foreach ($descriptions as $description) {
            $accountActivity[] = [
                'description' => $description,
                'created_at' => (string)$activityRow['created_at'],
            ];
        }
    }
    $accountActivity = array_slice($accountActivity, 0, 8);
}
$accountStatus = !$accountRecord
    ? 'Unavailable'
    : (!empty($accountRecord['locked_now']) ? 'Locked' : (string)$accountRecord['status']);
$accountLastLogin = $accountRecord['last_login'] ?? null;
$accountPasswordChanged = $accountRecord['password_changed_at'] ?? null;
$accountCurrentSessionAt = $_SESSION['auth_login_at'] ?? null;
?>
<section class="profile-page-section" id="account-section">
    <h2 class="profile-page-title">Account</h2>

    <div class="profile-card profile-summary-card" id="account-summary">
        <div class="profile-summary-main">
            <div class="profile-summary-left">
                <div class="account-avatar" role="img" aria-label="Account avatar for <?= settings_h($accountName) ?>">
                    <span class="account-avatar-initial" id="accountAvatarInitial"><?= settings_h($accountInitial) ?></span>
                </div>
                <div class="profile-summary-info">
                    <h2 class="profile-summary-name" id="accountSummaryName"><?= settings_h($accountName) ?></h2>
                    <div class="profile-summary-role"><?= settings_h($accountRole) ?></div>
                </div>
            </div>
        </div>
    </div>

    <div class="profile-card account-security-card" id="account-security">
        <div class="profile-section-header">
            <div>
                <h3 class="profile-card-title">Account Security</h3>
                <p class="profile-card-desc">Recent sign-in, password, and account security information.</p>
            </div>
        </div>
        <div class="profile-details-grid account-security-grid">
            <div class="profile-field-item">
                <span class="profile-field-label">Last Login</span>
                <span class="profile-field-val"><?= $accountLastLogin ? settings_h(app_format_date((string)$accountLastLogin, $pdo, true)) : 'No successful login recorded' ?></span>
            </div>
            <div class="profile-field-item">
                <span class="profile-field-label">Password Last Changed</span>
                <span class="profile-field-val"><?= $accountPasswordChanged ? settings_h(app_format_date((string)$accountPasswordChanged, $pdo, true)) : 'No password change recorded' ?></span>
            </div>
            <div class="profile-field-item">
                <span class="profile-field-label">Account Status</span>
                <span class="profile-field-val"><?= settings_h($accountStatus) ?></span>
            </div>
            <div class="profile-field-item">
                <span class="profile-field-label">Current Session Started</span>
                <span class="profile-field-val"><?= $accountCurrentSessionAt ? settings_h(app_format_date((string)$accountCurrentSessionAt, $pdo, true)) : 'Sign in again to record this session start' ?></span>
            </div>
        </div>

        <div class="account-activity-list">
            <h4 class="profile-card-title">Recent Account Activity</h4>
            <?php if (!$accountActivity): ?>
                <p class="profile-card-desc account-activity-empty">No account activity has been recorded.</p>
            <?php else: ?>
                <?php foreach ($accountActivity as $activity): ?>
                    <div class="account-activity-row">
                        <span><?= settings_h($activity['description']) ?></span>
                        <time><?= settings_h(app_format_date($activity['created_at'], $pdo, true)) ?></time>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Account Information -->
    <div class="profile-card profile-info-card" id="account-information">
        <div class="profile-section-header">
            <div>
                <h3 class="profile-card-title">Account Information</h3>
                <p class="profile-card-desc">Manage your account name and username.</p>
            </div>
            <button type="button" class="btn btn-secondary profile-edit-info-btn" id="editProfileInfoBtn">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                    <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                </svg>
                <span>Edit Account</span>
            </button>
        </div>

        <div class="settings-notice profile-inline-success" id="profileInfoSuccessNotice" role="status" hidden></div>
        <div class="settings-notice settings-error profile-inline-error" id="profileInfoErrorNotice" role="alert" hidden></div>

        <div class="profile-details-grid" id="profileInfoReadView">
            <div class="profile-field-item">
                <span class="profile-field-label">Full Name</span>
                <span class="profile-field-val" id="profileInfoNameDisplay"><?= settings_h($accountName) ?></span>
            </div>
            <div class="profile-field-item">
                <span class="profile-field-label">Username</span>
                <span class="profile-field-val" id="profileInfoUsernameDisplay"><?= settings_h($accountUsername) ?></span>
            </div>
        </div>

        <form id="profileInfoEditForm" class="profile-info-edit-form" novalidate autocomplete="off" hidden>
            <input type="hidden" id="profileInfoCsrf" value="<?= settings_h($csrf) ?>">
            <div class="profile-details-grid">
                <div class="profile-edit-field">
                    <label for="editProfileFullName">Full Name <span class="pwd-required">*</span></label>
                    <input type="text" id="editProfileFullName" name="full_name" required maxlength="160" value="<?= settings_h($accountName) ?>" placeholder="Enter your full name">
                </div>
                <div class="profile-edit-field">
                    <label for="editProfileUsername">Username <span class="pwd-required">*</span></label>
                    <input type="text" id="editProfileUsername" name="username" required minlength="3" maxlength="80" pattern="[A-Za-z0-9_.-]{3,80}" value="<?= settings_h($accountUsername) ?>" placeholder="3–80 letters, digits, ., -, _">
                    <span class="profile-field-hint">Letters, digits, dots, dashes, or underscores (3–80 characters).</span>
                </div>
            </div>
            <div class="profile-edit-actions">
                <button type="button" class="btn btn-secondary profile-action-btn" id="cancelProfileInfoBtn">Cancel</button>
                <button type="submit" class="btn profile-primary-btn profile-action-btn pwd-submit-btn" id="saveProfileInfoBtn">
                    <span class="pwd-btn-spinner" aria-hidden="true" hidden></span>
                    <span class="pwd-btn-text">Save Changes</span>
                </button>
            </div>
        </form>
    </div>

    <!-- Personal Change Password Card -->
    <div class="profile-card profile-password-card" id="profile-password">
        <div class="profile-password-card-row">
            <div>
                <h3 class="profile-card-title">Change Password</h3>
                <p class="profile-card-desc">Update your account login password securely.</p>
            </div>
            <button type="button" class="btn profile-primary-btn profile-change-pwd-btn" id="openChangePasswordModalBtn" aria-haspopup="dialog" aria-controls="changePasswordModal">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                </svg>
                <span>Change Password</span>
            </button>
        </div>

        <div class="settings-notice profile-password-success" id="changePasswordSuccessNotice" role="status" <?= empty($changePasswordNotice) ? 'hidden' : '' ?>>
            <?= settings_h($changePasswordNotice ?? '') ?>
        </div>
    </div>

    <!-- Two-Step Change Password Modal -->
    <div class="pwd-modal-overlay" id="changePasswordModal" role="dialog" aria-modal="true" aria-labelledby="pwdModalTitle" hidden>
        <div class="pwd-modal-dialog" role="document">
            <button type="button" class="pwd-modal-close" id="closeChangePasswordModalBtn" aria-label="Close dialog">&times;</button>

            <div class="pwd-stepper" aria-label="Password change progress">
                <div class="pwd-step active" id="pwdStepIndicator1" aria-current="step">
                    <span class="pwd-step-num">1</span>
                    <span class="pwd-step-label">Verify Current Password</span>
                </div>
                <div class="pwd-step-connector" id="pwdStepConnector" aria-hidden="true"></div>
                <div class="pwd-step" id="pwdStepIndicator2">
                    <span class="pwd-step-num">2</span>
                    <span class="pwd-step-label">Create New Password</span>
                </div>
            </div>

            <input type="hidden" id="changePasswordCsrf" value="<?= settings_h($csrf) ?>">

            <!-- Step 1: Verify Current Password -->
            <form id="pwdStep1Form" novalidate autocomplete="off">
                <div class="pwd-modal-header">
                    <h2 id="pwdModalTitle">Verify Your Identity</h2>
                    <p>For your security, please enter your current password to continue.</p>
                </div>

                <div class="pwd-modal-error" id="pwdStep1Error" role="alert" hidden></div>

                <div class="pwd-form-field">
                    <label for="modalCurrentPassword">Current Password <span class="pwd-required">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" id="modalCurrentPassword" name="current_password" required autocomplete="current-password" placeholder="Enter your current password">
                        <button type="button" class="password-toggle-btn js-pwd-modal-toggle" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                </div>

                <div class="pwd-modal-actions">
                    <button type="button" class="btn btn-secondary" id="pwdStep1CancelBtn">Cancel</button>
                    <button type="submit" class="btn btn-primary pwd-submit-btn" id="pwdStep1ContinueBtn">
                        <span class="pwd-btn-spinner" aria-hidden="true" hidden></span>
                        <span class="pwd-btn-text">Continue</span>
                    </button>
                </div>
            </form>

            <!-- Step 2: Create New Password -->
            <form id="pwdStep2Form" novalidate autocomplete="off" hidden>
                <div class="pwd-modal-header">
                    <h2 id="pwdStep2Title">Create New Password</h2>
                    <p>Your current password has been verified. You can now create a new password.</p>
                </div>

                <div class="pwd-modal-error" id="pwdStep2Error" role="alert" hidden></div>

                <div class="pwd-form-field">
                    <label for="modalNewPassword">New Password <span class="pwd-required">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" id="modalNewPassword" name="new_password" required minlength="8" autocomplete="new-password" placeholder="At least 8 characters">
                        <button type="button" class="password-toggle-btn js-pwd-modal-toggle" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                    <span class="pwd-field-hint">Use at least 8 characters and avoid reusing your current password.</span>
                </div>

                <div class="pwd-form-field">
                    <label for="modalConfirmPassword">Confirm New Password <span class="pwd-required">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" id="modalConfirmPassword" name="confirm_password" required minlength="8" autocomplete="new-password" placeholder="Re-enter your new password">
                        <button type="button" class="password-toggle-btn js-pwd-modal-toggle" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                </div>

                <div class="pwd-modal-actions pwd-modal-actions-split">
                    <button type="button" class="btn btn-secondary" id="pwdStep2BackBtn">Back</button>
                    <div class="pwd-modal-actions-right">
                        <button type="button" class="btn btn-secondary" id="pwdStep2CancelBtn">Cancel</button>
                        <button type="submit" class="btn btn-primary pwd-submit-btn" id="pwdStep2SaveBtn">
                            <span class="pwd-btn-spinner" aria-hidden="true" hidden></span>
                            <span class="pwd-btn-text">Save New Password</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</section>
<script src="js/account.js?v=<?= filemtime(__DIR__ . '/../public/js/account.js') ?>" defer></script>
