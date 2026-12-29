-- UX, Notification Preferences & Passkey Last-Used Enhancements
-- Safe & idempotent across MySQL 8+ and MariaDB 10+.

SET @db = DATABASE();

CREATE TABLE IF NOT EXISTS `user_notification_prefs` (
    `user_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `prefs` TEXT NOT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @has_pk_last_used = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'pkauth' AND COLUMN_NAME = 'last_used_at'
);
SET @sql = IF(
    @has_pk_last_used = 0,
    'ALTER TABLE `pkauth` ADD COLUMN `last_used_at` DATETIME NULL DEFAULT NULL AFTER `updated_at`',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
