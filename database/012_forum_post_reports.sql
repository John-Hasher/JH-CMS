ALTER TABLE `reports`
    MODIFY COLUMN `type` ENUM('torrents', 'users', 'forum', 'comments', 'userwall', 'other', 'blog', 'forum_post')
        COLLATE utf8mb4_bin NOT NULL DEFAULT 'torrents';

CREATE TABLE IF NOT EXISTS `forum_post_report_state` (
    `id` INT UNSIGNED NOT NULL,
    `reported` ENUM('yes', 'no') NOT NULL DEFAULT 'no',
    `onreview` ENUM('yes', 'no') NOT NULL DEFAULT 'no',
    `reviewby` INT DEFAULT NULL,
    `reviewon` DATETIME DEFAULT NULL,
    `reviewfon` DATETIME DEFAULT NULL,
    `mca` MEDIUMTEXT DEFAULT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
