-- Store the first read time so read notifications can be retained for seven days.
-- Existing notifications are preserved; their read time remains NULL because it
-- cannot be reconstructed safely from the creation timestamp.
ALTER TABLE `app_notifications`
  ADD COLUMN `read_at` timestamp NULL DEFAULT NULL AFTER `is_read`,
  ADD KEY `idx_notification_read_retention` (`is_read`,`read_at`);
