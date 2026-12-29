CREATE TABLE IF NOT EXISTS `achievement_categories` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `category_key` VARCHAR(32) NOT NULL,
    `name` VARCHAR(48) NOT NULL,
    `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_achievement_category_key` (`category_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `achievement_tasks` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `task_key` VARCHAR(48) NOT NULL,
    `name` VARCHAR(80) NOT NULL,
    `description` VARCHAR(500) NOT NULL DEFAULT '',
    `task_type` VARCHAR(32) NOT NULL,
    `target_value` VARCHAR(64) NOT NULL DEFAULT '1',
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_achievement_task_key` (`task_key`),
    KEY `idx_achievement_tasks_type` (`task_type`, `enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `achievements` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `category_id` INT UNSIGNED NOT NULL,
    `task_id` INT UNSIGNED NOT NULL,
    `name` VARCHAR(80) NOT NULL,
    `description` VARCHAR(500) NOT NULL,
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_achievements_task` (`task_id`, `enabled`),
    KEY `idx_achievements_category` (`category_id`, `enabled`),
    CONSTRAINT `fk_achievements_category` FOREIGN KEY (`category_id`) REFERENCES `achievement_categories` (`id`),
    CONSTRAINT `fk_achievements_task` FOREIGN KEY (`task_id`) REFERENCES `achievement_tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `achievement_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `event_key` VARCHAR(32) NOT NULL,
    `reference_id` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_achievement_user_event_ref` (`user_id`, `event_key`, `reference_id`),
    KEY `idx_achievement_event_count` (`user_id`, `event_key`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_achievements` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `achievement_id` INT UNSIGNED NOT NULL,
    `earned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_achievement` (`user_id`, `achievement_id`),
    KEY `idx_user_achievement_history` (`user_id`, `earned_at`, `id`),
    CONSTRAINT `fk_user_achievements_achievement` FOREIGN KEY (`achievement_id`) REFERENCES `achievements` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `achievement_categories` (`category_key`, `name`, `sort_order`) VALUES
    ('special', 'Special', 10),
    ('diamond', 'Diamond', 20),
    ('gold', 'Gold', 30),
    ('silver', 'Silver', 40),
    ('bronze', 'Bronze', 50),
    ('common', 'Common', 60);

INSERT IGNORE INTO `achievement_tasks` (`task_key`, `name`, `description`, `task_type`, `target_value`) VALUES
    ('uploads_100', 'Upload 100 Torrents', 'Upload at least 100 torrents to the tracker.', 'torrent_uploads', '100'),
    ('viral_post_1000', '1000 Likes on a Post', 'Receive at least 1000 likes on a comment or post.', 'post_likes', '1000'),
    ('christmas_login', 'Christmas Day Login', 'Log in or visit the site on Christmas Day (December 25).', 'special_date_login', '12-25'),
    ('comments_50', 'Post 50 Comments', 'Participate actively with at least 50 comments.', 'comment_count', '50');