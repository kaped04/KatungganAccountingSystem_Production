<?php

declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/notifications.php';

// auth_require_login() refreshes this from the active database account before
// authenticated pages render, so no additional header query is needed.
$sharedHeaderUserName = trim((string)($_SESSION['user_name'] ?? ''));
if ($sharedHeaderUserName === '') {
    foreach (['authUser', 'user', 'currentUser'] as $userVariable) {
        if (isset($$userVariable) && is_array($$userVariable) && !empty($$userVariable['name'])) {
            $sharedHeaderUserName = trim((string)$$userVariable['name']);
            break;
        }
    }
}
$sharedHeaderNameParts = preg_split('/\s+/u', $sharedHeaderUserName, -1, PREG_SPLIT_NO_EMPTY) ?: [];
$sharedHeaderInitials = $sharedHeaderNameParts
    ? mb_strtoupper(mb_substr($sharedHeaderNameParts[0], 0, 1) . (count($sharedHeaderNameParts) > 1 ? mb_substr($sharedHeaderNameParts[count($sharedHeaderNameParts) - 1], 0, 1) : ''), 'UTF-8')
    : 'U';
$sharedHeaderPhoto = $_SESSION['user_profile_photo'] ?? null;
$sharedHeaderPhotoValid = is_string($sharedHeaderPhoto) && (bool)preg_match('/\A[a-f0-9]{48}\.(?:jpg|png|webp)\z/', $sharedHeaderPhoto);
$sharedHeaderPhotoUrl = $sharedHeaderPhotoValid
    ? 'profile_photo.php?v=' . rawurlencode(substr(hash('sha256', $sharedHeaderPhoto), 0, 16))
    : null;

// Fetch notifications for the authenticated user
$headerUserRole = $_SESSION['user_role'] ?? null;
$headerUserId = (int)($_SESSION['user_id'] ?? 0);
$unreadNotifCount = 0;
$userNotifications = [];

if (isset($pdo) && $pdo instanceof PDO) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'mark_notifications_read') {
        notifications_mark_all_read($pdo, $headerUserRole, $headerUserId);
        $currentUrl = (string)($_SERVER['REQUEST_URI'] ?? 'index.php');
        header('Location: ' . $currentUrl);
        exit;
    }

    $unreadNotifCount = notifications_count_unread($pdo, $headerUserRole, $headerUserId);
    $userNotifications = notifications_get_for_user($pdo, $headerUserRole, $headerUserId, 15);
}
?>
<header class="shared-app-header" role="banner">
    <div class="shared-app-header-actions">
        <button type="button" class="sidebar-toggle" id="sidebarToggle" aria-label="Open navigation menu" aria-controls="appSidebar" aria-expanded="false">
            <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                <path d="M4 6h16M4 12h16M4 18h16"></path>
            </svg>
        </button>
        <div class="shared-notifications">
            <button type="button" class="shared-notifications-toggle" id="sharedNotificationsToggle" aria-label="Notifications" aria-expanded="false" aria-controls="sharedNotificationsPanel">
                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9" />
                    <path d="M10 21h4" />
                </svg>
                <?php if ($unreadNotifCount > 0): ?>
                    <span class="shared-notifications-badge"><?= $unreadNotifCount > 9 ? '9+' : $unreadNotifCount ?></span>
                <?php endif; ?>
            </button>
            <div class="shared-notifications-panel" id="sharedNotificationsPanel" role="status" hidden>
                <div class="shared-notifications-header">
                    <h3>Notifications (<?= $unreadNotifCount ?>)</h3>
                    <?php if ($unreadNotifCount > 0): ?>
                        <form method="post" action="notification_action.php" id="sharedMarkAllReadForm" style="margin: 0;">
                            <input type="hidden" name="_auth_csrf" value="<?= htmlspecialchars(auth_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="mark_all_read">
                            <input type="hidden" name="redirect" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? 'index.php', ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit" class="btn btn-secondary btn-sm" style="font-size: 11.5px; padding: 3px 10px; min-height: 26px;">Mark read</button>
                        </form>
                    <?php endif; ?>
                </div>
                <div class="shared-notifications-list">
                    <?php if (empty($userNotifications)): ?>
                        <p style="padding: 16px; margin: 0; color: #64748b; font-size: 13px; text-align: center;">No new notifications</p>
                    <?php else: ?>
                        <?php foreach ($userNotifications as $notif): ?>
                            <?php
                            $rawLink = (string)($notif['link_url'] ?? 'index.php');
                            $clickHref = 'notification_action.php?read_id=' . (int)$notif['id'] . '&redirect=' . rawurlencode($rawLink);
                            ?>
                            <a href="<?= htmlspecialchars($clickHref, ENT_QUOTES, 'UTF-8') ?>" class="notification-item <?= !(int)$notif['is_read'] ? 'unread' : '' ?>" data-notif-id="<?= (int)$notif['id'] ?>" data-redirect-url="<?= htmlspecialchars($rawLink, ENT_QUOTES, 'UTF-8') ?>">
                                <div class="notification-title"><?= htmlspecialchars($notif['title'], ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="notification-msg"><?= htmlspecialchars($notif['message'], ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="notification-time"><?= pi_datetime($notif['created_at']) ?></div>
                            </a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <a class="shared-user-profile" href="settings.php#profile-photo" aria-label="Manage profile for <?= htmlspecialchars($sharedHeaderUserName, ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($headerUserRole ?? 'User', ENT_QUOTES, 'UTF-8') ?>)">
            <div class="shared-user-info">
                <span class="shared-user-name"><?= htmlspecialchars($sharedHeaderUserName, ENT_QUOTES, 'UTF-8') ?></span>
                <span class="shared-user-role"><?= htmlspecialchars($headerUserRole ?? 'User', ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <span class="shared-profile-avatar">
                <?php if ($sharedHeaderPhotoUrl !== null): ?>
                    <img src="<?= htmlspecialchars($sharedHeaderPhotoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="" data-shared-profile-photo>
                    <span class="shared-profile-initials" data-shared-profile-initials hidden><?= htmlspecialchars($sharedHeaderInitials, ENT_QUOTES, 'UTF-8') ?></span>
                <?php else: ?>
                    <span class="shared-profile-initials" data-shared-profile-initials><?= htmlspecialchars($sharedHeaderInitials, ENT_QUOTES, 'UTF-8') ?></span>
                <?php endif; ?>
            </span>
        </a>
    </div>
</header>
<script src="js/header.js?v=20261223_01" defer></script>
