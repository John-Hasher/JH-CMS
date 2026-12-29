CREATE TABLE IF NOT EXISTS `torrent_downloads` (
    `torrent_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `downloads` INT UNSIGNED NOT NULL DEFAULT 1,
    `first_at` DATETIME NOT NULL,
    `last_at` DATETIME NOT NULL,
    PRIMARY KEY (`torrent_id`, `user_id`),
    KEY `idx_torrent_downloads_user` (`user_id`, `last_at`),
    KEY `idx_torrent_downloads_recent` (`torrent_id`, `last_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `torrent_votes` (
    `torrent_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `stat` TINYINT NOT NULL,
    `voted_at` DATETIME NOT NULL,
    PRIMARY KEY (`torrent_id`, `user_id`),
    KEY `idx_torrent_votes_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
