CREATE TABLE IF NOT EXISTS `forum_forums` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(60) NOT NULL DEFAULT '',
    `description` VARCHAR(200) DEFAULT NULL,
    `minclassread` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `minclasswrite` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `guest_read` ENUM('yes', 'no') DEFAULT 'yes',
    `category` TINYINT NOT NULL DEFAULT 0,
    `sort` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_forum_category_sort` (`category`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forum_topics` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `userid` INT UNSIGNED NOT NULL DEFAULT 0,
    `subject` VARCHAR(40) DEFAULT NULL,
    `locked` ENUM('yes', 'no') NOT NULL DEFAULT 'no',
    `forumid` INT UNSIGNED NOT NULL DEFAULT 0,
    `lastpost` INT UNSIGNED NOT NULL DEFAULT 0,
    `moved` ENUM('yes', 'no') NOT NULL DEFAULT 'no',
    `sticky` ENUM('yes', 'no') NOT NULL DEFAULT 'no',
    `views` INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_forum_topics_userid` (`userid`),
    KEY `idx_forum_topics_subject` (`subject`),
    KEY `idx_forum_topics_forum_lastpost` (`forumid`, `lastpost`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forum_posts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `topicid` INT UNSIGNED NOT NULL DEFAULT 0,
    `userid` INT UNSIGNED NOT NULL DEFAULT 0,
    `added` DATETIME DEFAULT NULL,
    `body` LONGTEXT DEFAULT NULL,
    `editedby` INT UNSIGNED NOT NULL DEFAULT 0,
    `editedat` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_forum_posts_topic_id` (`topicid`, `id`),
    KEY `idx_forum_posts_userid` (`userid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forum_readposts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `userid` INT UNSIGNED NOT NULL,
    `topicid` INT UNSIGNED NOT NULL,
    `lastpostread` INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_forum_readposts_user_topic` (`userid`, `topicid`),
    KEY `idx_forum_readposts_topic` (`topicid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `forum_forums` (`name`, `description`, `minclassread`, `minclasswrite`, `guest_read`, `category`, `sort`)
SELECT 'General Discussion', 'Community conversations and announcements.', 1, 1, 'yes', 0, 0
 WHERE NOT EXISTS (SELECT 1 FROM `forum_forums`);