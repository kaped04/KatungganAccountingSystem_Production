<?php
$profilePhotoName = (string)($authUser['name'] ?? $_SESSION['user_name'] ?? '');
$profilePhotoRole = (string)($authUser['role'] ?? $_SESSION['user_role'] ?? 'User');
$profilePhotoUsername = (string)($authUser['username'] ?? $_SESSION['auth_username'] ?? '');
$profilePhotoInitials = profile_photo_initials($profilePhotoName);
$profilePhotoFilename = $authUser['profile_photo_path'] ?? $_SESSION['user_profile_photo'] ?? null;
$profilePhotoUrl = is_string($profilePhotoFilename) && $profilePhotoFilename !== '' ? profile_photo_url($profilePhotoFilename) : null;
?>
<section class="profile-page-section" id="profile-photo">
    <h2 class="profile-page-title">My Profile</h2>
    <?php if (!empty($profilePhotoError)): ?><div class="settings-notice settings-error" role="alert"><?= settings_h($profilePhotoError) ?></div><?php endif; ?>
    <?php if (!empty($profilePhotoNotice)): ?><div class="settings-notice" role="status"><?= settings_h($profilePhotoNotice) ?></div><?php endif; ?>

    <!-- 1. Profile Photo Section -->
    <div class="profile-card profile-summary-card" id="profile-photo-card">
        <div class="profile-section-header">
            <div>
                <h3 class="profile-card-title">Profile Photo</h3>
                <p class="profile-card-desc">Update your account's profile picture.</p>
            </div>
        </div>

        <div class="profile-photo-client-error settings-notice settings-error" id="profilePhotoClientError" role="alert" hidden></div>

        <div class="profile-summary-main">
            <div class="profile-summary-left">
                <div class="profile-avatar-wrapper" id="profilePhotoPreview" aria-label="Profile photo">
                    <?php if ($profilePhotoUrl !== null): ?>
                        <img src="<?= settings_h($profilePhotoUrl) ?>" alt="Profile photo" id="profilePhotoPreviewImage" class="profile-avatar-img">
                        <span class="profile-avatar-initials" id="profilePhotoPreviewInitials" hidden><?= settings_h($profilePhotoInitials) ?></span>
                    <?php else: ?>
                        <span class="profile-avatar-initials" id="profilePhotoPreviewInitials"><?= settings_h($profilePhotoInitials) ?></span>
                        <img src="" alt="" id="profilePhotoPreviewImage" class="profile-avatar-img" hidden>
                    <?php endif; ?>
                </div>

                <div class="profile-summary-info">
                    <h2 class="profile-summary-name" id="profileSummaryName"><?= settings_h($profilePhotoName) ?></h2>
                    <div class="profile-summary-role"><?= settings_h($profilePhotoRole) ?></div>
                    <?php if ($profilePhotoUrl !== null): ?>
                        <form method="post" action="settings.php#profile-photo" class="photo-remove-form" onsubmit="return confirm('Remove your profile photo and restore the default profile icon?')">
                            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                            <input type="hidden" name="action" value="remove_profile_photo">
                            <button type="submit" class="btn-remove-photo">Remove current photo</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <div class="profile-summary-actions">
                <button type="button" class="btn profile-primary-btn profile-choose-photo-btn" id="browsePhotoBtn">
                    <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                        <circle cx="12" cy="13" r="4"/>
                    </svg>
                    <span>Choose New Photo</span>
                </button>
            </div>
        </div>

        <form method="post" action="settings.php#profile-photo" enctype="multipart/form-data" id="profilePhotoForm" class="profile-photo-upload-area">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="upload_profile_photo">
            <input type="file" name="profile_photo" id="profilePhotoFile" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required hidden>

            <div class="profile-photo-selection-bar" id="profilePhotoSelectionBar" hidden>
                <div class="photo-file-info">
                    <span class="photo-file-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
                            <circle cx="8.5" cy="8.5" r="1.5"></circle>
                            <polyline points="21 15 16 10 5 21"></polyline>
                        </svg>
                    </span>
                    <div class="photo-file-meta">
                        <span id="chosenFileName" class="photo-drawer-filename"></span>
                        <span id="chosenFileSize" class="photo-drawer-filesize"></span>
                    </div>
                </div>
                <div class="photo-selection-actions">
                    <button type="button" class="btn btn-secondary profile-action-btn" id="cancelPhotoEditBtn">Cancel</button>
                    <button type="submit" class="btn profile-primary-btn profile-action-btn" id="profilePhotoSubmit">Save Photo</button>
                </div>
            </div>

            <div class="photo-drawer-hint">Accepted formats: JPG, JPEG, PNG, WebP &middot; Maximum file size: 10 MB</div>
        </form>
    </div>

    <!-- 2. Profile Information Section -->
    <div class="profile-card profile-info-card" id="profile-information">
        <div class="profile-section-header">
            <div>
                <h3 class="profile-card-title">Profile Information</h3>
                <p class="profile-card-desc">Manage your account name and username.</p>
            </div>
            <button type="button" class="btn btn-secondary profile-edit-info-btn" id="editProfileInfoBtn">
                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path>
                    <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path>
                </svg>
                <span>Edit Profile</span>
            </button>
        </div>

        <div class="settings-notice profile-inline-success" id="profileInfoSuccessNotice" role="status" hidden></div>
        <div class="settings-notice settings-error profile-inline-error" id="profileInfoErrorNotice" role="alert" hidden></div>

        <div class="profile-details-grid" id="profileInfoReadView">
            <div class="profile-field-item">
                <span class="profile-field-label">Full Name</span>
                <span class="profile-field-val" id="profileInfoNameDisplay"><?= settings_h($profilePhotoName) ?></span>
            </div>
            <div class="profile-field-item">
                <span class="profile-field-label">Username</span>
                <span class="profile-field-val" id="profileInfoUsernameDisplay"><?= settings_h($profilePhotoUsername) ?></span>
            </div>
        </div>

        <form id="profileInfoEditForm" class="profile-info-edit-form" novalidate autocomplete="off" hidden>
            <input type="hidden" id="profileInfoCsrf" value="<?= settings_h($csrf) ?>">
            <div class="profile-details-grid">
                <div class="profile-edit-field">
                    <label for="editProfileFullName">Full Name <span class="pwd-required">*</span></label>
                    <input type="text" id="editProfileFullName" name="full_name" required maxlength="160" value="<?= settings_h($profilePhotoName) ?>" placeholder="Enter your full name">
                </div>
                <div class="profile-edit-field">
                    <label for="editProfileUsername">Username <span class="pwd-required">*</span></label>
                    <input type="text" id="editProfileUsername" name="username" required minlength="3" maxlength="80" pattern="[A-Za-z0-9_.-]{3,80}" value="<?= settings_h($profilePhotoUsername) ?>" placeholder="3–80 letters, digits, ., -, _">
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

    <!-- 3. Personal Change Password Card -->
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
<script src="js/profile-photo.js?v=<?= filemtime(__DIR__ . '/../public/js/profile-photo.js') ?>" defer></script>
