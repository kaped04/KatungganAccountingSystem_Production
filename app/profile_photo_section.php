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

    <!-- Main Profile Card -->
    <div class="profile-card profile-summary-card">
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
                    <h2 class="profile-summary-name"><?= settings_h($profilePhotoName) ?></h2>
                    <div class="profile-summary-role"><?= settings_h($profilePhotoRole) ?></div>
                </div>
            </div>

            <div class="profile-summary-actions">
                <button type="button" class="btn btn-primary btn-sm profile-add-photo-btn" id="addProfilePhotoBtn" aria-expanded="false" aria-controls="photoEditDrawer">
                    <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/>
                        <circle cx="12" cy="13" r="4"/>
                    </svg>
                    <span><?= $profilePhotoUrl !== null ? 'Change Profile Photo' : 'Add Profile Photo' ?></span>
                </button>
            </div>
        </div>

        <!-- Inline Photo Edit Drawer -->
        <div class="profile-photo-drawer" id="photoEditDrawer" hidden>
            <div class="photo-drawer-inner">
                <form method="post" action="settings.php#profile-photo" enctype="multipart/form-data" id="profilePhotoForm" class="photo-drawer-form">
                    <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                    <input type="hidden" name="action" value="upload_profile_photo">
                    <input type="file" name="profile_photo" id="profilePhotoFile" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" required style="display: none;">

                    <div class="photo-drawer-controls">
                        <button type="button" class="btn btn-secondary btn-sm" id="browsePhotoBtn">
                            Choose New Photo
                        </button>
                        <span id="chosenFileName" class="photo-drawer-filename" style="display: none;"></span>
                        <button type="submit" class="btn btn-primary btn-sm" id="profilePhotoSubmit" style="display: none;">
                            Save Photo
                        </button>
                        <button type="button" class="btn btn-secondary btn-sm" id="cancelPhotoEditBtn">
                            Cancel
                        </button>
                    </div>
                    <div class="photo-drawer-hint">Accepted formats: JPG, PNG, WebP (Maximum 10 MB)</div>
                </form>

                <?php if ($profilePhotoUrl !== null): ?>
                    <form method="post" action="settings.php#profile-photo" class="photo-remove-form" onsubmit="return confirm('Remove your profile photo and restore the default profile icon?')">
                        <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
                        <input type="hidden" name="action" value="remove_profile_photo">
                        <button type="submit" class="btn-remove-photo">Remove current photo</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Personal Change Password Card -->
    <div class="profile-card profile-password-card" id="profile-password" style="margin-top: 24px;">
        <h3 class="profile-card-title" style="margin-bottom: 4px;">Change Password</h3>
        <p class="profile-card-desc" style="color: var(--muted); font-size: 13px; margin-bottom: 18px;">
            Update your account login password. Passwords must be at least 8 characters long.
        </p>

        <?php if (!empty($changePasswordNotice)): ?>
            <div class="settings-notice" role="status" style="margin-bottom: 16px; background: #f0fdf4; border-color: #bbf7d0; color: #166534;"><?= settings_h($changePasswordNotice) ?></div>
        <?php endif; ?>
        <?php if (!empty($changePasswordError)): ?>
            <div class="settings-notice settings-error" role="alert" style="margin-bottom: 16px;"><?= settings_h($changePasswordError) ?></div>
        <?php endif; ?>

        <form method="post" action="settings.php#profile-password" id="changePersonalPasswordForm">
            <input type="hidden" name="_csrf" value="<?= settings_h($csrf) ?>">
            <input type="hidden" name="action" value="change_personal_password">

            <div class="form-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px;">
                <div class="form-field">
                    <label for="currentPersonalPassword" style="display: block; font-size: 12.5px; font-weight: 600; color: #1e293b; margin-bottom: 6px;">Current Password <span style="color: var(--danger);">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" name="current_password" id="currentPersonalPassword" required autocomplete="current-password" placeholder="Enter current password" style="width: 100%; min-height: 38px; padding-right: 38px;">
                        <button type="button" class="password-toggle-btn js-toggle-pwd" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                </div>

                <div class="form-field">
                    <label for="newPersonalPassword" style="display: block; font-size: 12.5px; font-weight: 600; color: #1e293b; margin-bottom: 6px;">New Password <span style="color: var(--danger);">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" name="new_password" id="newPersonalPassword" required minlength="8" autocomplete="new-password" placeholder="At least 8 characters" style="width: 100%; min-height: 38px; padding-right: 38px;">
                        <button type="button" class="password-toggle-btn js-toggle-pwd" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                </div>

                <div class="form-field">
                    <label for="confirmPersonalPassword" style="display: block; font-size: 12.5px; font-weight: 600; color: #1e293b; margin-bottom: 6px;">Confirm New Password <span style="color: var(--danger);">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" name="confirm_password" id="confirmPersonalPassword" required minlength="8" autocomplete="new-password" placeholder="Confirm new password" style="width: 100%; min-height: 38px; padding-right: 38px;">
                        <button type="button" class="password-toggle-btn js-toggle-pwd" aria-label="Show password" title="Show password">
                            <svg class="eye-icon eye-show" aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="eye-icon eye-hide" aria-hidden="true" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display: none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
                        </button>
                    </div>
                </div>
            </div>

            <div style="margin-top: 18px; display: flex; justify-content: flex-end;">
                <button type="submit" class="btn btn-primary" style="font-weight: 600; min-height: 38px;">Update Password</button>
            </div>
        </form>
    </div>
</section>
<script src="js/profile-photo.js?v=20261110_02" defer></script>
