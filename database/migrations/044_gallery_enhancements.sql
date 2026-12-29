-- 044: Gallery enhancements (albums, reports, image metadata/dedup/spoiler, quota & processing config)
-- Idempotent migration safe to re-run.

CREATE TABLE IF NOT EXISTS `gallery_albums` (
    `id` int unsigned NOT NULL AUTO_INCREMENT,
    `user_id` int unsigned NOT NULL,
    `slug` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
    `name` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
    `description` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `visibility` enum('private','unlisted','public') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'private',
    `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_gallery_albums_slug` (`slug`),
    KEY `idx_gallery_albums_user` (`user_id`, `visibility`),
    CONSTRAINT `fk_gallery_albums_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gallery_reports` (
    `id` int unsigned NOT NULL AUTO_INCREMENT,
    `image_id` int unsigned NOT NULL,
    `reporter_id` int unsigned NOT NULL,
    `reason` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
    `status` enum('open','resolved','dismissed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
    `reviewed_by` int unsigned DEFAULT NULL,
    `reviewed_at` timestamp NULL DEFAULT NULL,
    `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_gallery_reports_status` (`status`, `created_at`),
    KEY `idx_gallery_reports_image` (`image_id`),
    CONSTRAINT `fk_gallery_reports_image` FOREIGN KEY (`image_id`) REFERENCES `images` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_gallery_reports_reporter` FOREIGN KEY (`reporter_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @db = DATABASE();

SET @stmt = (
    SELECT IF(
        EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'images' AND COLUMN_NAME = 'album_id'),
        'SELECT 1',
        'ALTER TABLE `images` ADD COLUMN `album_id` int unsigned DEFAULT NULL AFTER `user_id`'
    )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
    SELECT IF(
        EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'images' AND COLUMN_NAME = 'file_size'),
        'SELECT 1',
        'ALTER TABLE `images` ADD COLUMN `file_size` int unsigned NOT NULL DEFAULT 0 AFTER `thumb_path`'
    )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
    SELECT IF(
        EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'images' AND COLUMN_NAME = 'width'),
        'SELECT 1',
        'ALTER TABLE `images` ADD COLUMN `width` int unsigned NOT NULL DEFAULT 0 AFTER `file_size`'
    )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
    SELECT IF(
        EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'images' AND COLUMN_NAME = 'height'),
        'SELECT 1',
        'ALTER TABLE `images` ADD COLUMN `height` int unsigned NOT NULL DEFAULT 0 AFTER `width`'
    )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
    SELECT IF(
        EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'images' AND COLUMN_NAME = 'format'),
        'SELECT 1',
        'ALTER TABLE `images` ADD COLUMN `format` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '''' AFTER `height`'
    )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
    SELECT IF(
        EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'images' AND COLUMN_NAME = 'sha256'),
        'SELECT 1',
        'ALTER TABLE `images` ADD COLUMN `sha256` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `format`'
    )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
    SELECT IF(
        EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'images' AND COLUMN_NAME = 'is_spoiler'),
        'SELECT 1',
        'ALTER TABLE `images` ADD COLUMN `is_spoiler` tinyint(1) NOT NULL DEFAULT 0 AFTER `avatar`'
    )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
    SELECT IF(
        EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'images' AND INDEX_NAME = 'idx_images_user_created'),
        'SELECT 1',
        'ALTER TABLE `images` ADD INDEX `idx_images_user_created` (`user_id`, `created_at`)'
    )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
    SELECT IF(
        EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'images' AND INDEX_NAME = 'idx_images_user_sha256'),
        'SELECT 1',
        'ALTER TABLE `images` ADD INDEX `idx_images_user_sha256` (`user_id`, `sha256`)'
    )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
    SELECT IF(
        EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'images' AND INDEX_NAME = 'idx_images_album'),
        'SELECT 1',
        'ALTER TABLE `images` ADD INDEX `idx_images_album` (`album_id`)'
    )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

SET @stmt = (
    SELECT IF(
        EXISTS(SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = @db AND TABLE_NAME = 'images' AND CONSTRAINT_NAME = 'fk_images_album'),
        'SELECT 1',
        'ALTER TABLE `images` ADD CONSTRAINT `fk_images_album` FOREIGN KEY (`album_id`) REFERENCES `gallery_albums` (`id`) ON DELETE SET NULL'
    )
);
PREPARE s FROM @stmt; EXECUTE s; DEALLOCATE PREPARE s;

INSERT IGNORE INTO `app_config_settings` (`setting_key`, `setting_group`, `setting_value`) VALUES
('gallery_max_images_per_user', 'media', '100'),
('gallery_max_storage_mb', 'media', '100'),
('gallery_max_dimension', 'media', '2560'),
('gallery_auto_webp', 'media', 'false'),
('gallery_allowed_formats', 'media', '"jpg,jpeg,png,gif,webp,avif"');
