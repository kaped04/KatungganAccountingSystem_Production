-- Persist login attempt throttles for unknown usernames and source IPs.
CREATE TABLE IF NOT EXISTS `app_login_rate_limits` (
  `scope` enum('ip','username') NOT NULL,
  `identifier_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `failed_attempts` smallint unsigned NOT NULL DEFAULT 0,
  `window_started_at` datetime NOT NULL,
  `locked_until` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`scope`, `identifier_hash`),
  KEY `idx_app_login_rate_limits_expiry` (`locked_until`),
  KEY `idx_app_login_rate_limits_window` (`window_started_at`),
  KEY `idx_app_login_rate_limits_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pre-migration account counters had no timestamp. Reset only counters without
-- an active lock so their next failures start a clean 15-minute window.
UPDATE `app_users`
SET `failed_login_attempts` = 0
WHERE `locked_until` IS NULL OR `locked_until` <= NOW();
