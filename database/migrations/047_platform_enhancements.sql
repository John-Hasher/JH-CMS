-- Platform enhancements migration (047):
-- P1/F1: guide_pages.tags, faq_votes.reason
-- F2:    notifications table
-- F3:    torrents.featured_until, torrents.freeleech_until, torrent_health_history table
-- F7:    api_keys.request_count

-- 1. FAQ tags and downvote reason
ALTER TABLE `guide_pages`
  ADD COLUMN IF NOT EXISTS `tags` VARCHAR(255) NOT NULL DEFAULT '';

ALTER TABLE `faq_votes`
  ADD COLUMN IF NOT EXISTS `reason` VARCHAR(255) DEFAULT NULL;

-- 2. In-site notifications
CREATE TABLE IF NOT EXISTS `notifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `type` VARCHAR(40) NOT NULL DEFAULT 'general',
  `title` VARCHAR(160) NOT NULL,
  `body` VARCHAR(400) NOT NULL DEFAULT '',
  `url` VARCHAR(255) NOT NULL DEFAULT '/',
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notif_user_read` (`user_id`, `is_read`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Torrent featured / freeleech expiry & health history
ALTER TABLE `torrents`
  ADD COLUMN IF NOT EXISTS `featured_until` DATETIME DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `freeleech_until` DATETIME DEFAULT NULL;

CREATE TABLE IF NOT EXISTS `torrent_health_history` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `torrent_id` INT UNSIGNED NOT NULL,
  `seeders` INT UNSIGNED NOT NULL DEFAULT 0,
  `leechers` INT UNSIGNED NOT NULL DEFAULT 0,
  `recorded_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_thh_torrent_time` (`torrent_id`, `recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. API key request usage counter
ALTER TABLE `api_keys`
  ADD COLUMN IF NOT EXISTS `request_count` BIGINT UNSIGNED NOT NULL DEFAULT 0;

-- Remove redundant `locale` site setting (fallback locale is now derived from `default_language`)
DELETE FROM app_config_settings WHERE setting_key = 'locale';
