CREATE TABLE IF NOT EXISTS `achievement_task_types` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `type_key` VARCHAR(48) NOT NULL,
    `name` VARCHAR(80) NOT NULL,
    `description` VARCHAR(500) NOT NULL DEFAULT '',
    `unit` VARCHAR(32) NOT NULL DEFAULT '',
    `tracking_mode` VARCHAR(32) NOT NULL DEFAULT 'counter',
    `placeholder` VARCHAR(64) NOT NULL DEFAULT '1',
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_achievement_type_key` (`type_key`),
    KEY `idx_task_types_enabled` (`enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_task_progress` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `task_type` VARCHAR(48) NOT NULL,
    `current_value` BIGINT NOT NULL DEFAULT 0,
    `last_reference_id` INT UNSIGNED DEFAULT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_user_task_progress` (`user_id`, `task_type`),
    KEY `idx_task_progress_user` (`user_id`, `task_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `achievement_task_types` (`type_key`, `name`, `description`, `unit`, `tracking_mode`, `placeholder`) VALUES
    ('torrent_uploads', 'Upload Torrents', 'Calculates torrents published by the user.', 'torrents', 'builtin', '100'),
    ('post_likes', 'Likes Received on a Single Post/Comment', 'Peak likes received on any single comment or wall post.', 'likes', 'builtin', '1000'),
    ('special_date_login', 'Login / Visit on Special Date (MM-DD)', 'Logs in or visits the site on a specific date like 12-25.', 'date (MM-DD)', 'date', '12-25'),
    ('comment_count', 'Post Comments', 'Total comments posted by the user.', 'comments', 'builtin', '50'),
    ('forum_topics', 'Create Forum Topics', 'Total forum topics started by the user.', 'topics', 'builtin', '10'),
    ('forum_replies', 'Post Forum Replies', 'Total forum replies posted by the user.', 'replies', 'builtin', '25'),
    ('reputation_points', 'Reach Reputation Points', 'User reputation points score.', 'points', 'builtin', '500'),
    ('custom_counter', 'Custom Module Counter', 'Tracked counter updated by custom or future modules.', 'times', 'counter', '10');
