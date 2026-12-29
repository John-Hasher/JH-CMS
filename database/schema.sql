-- Clean fresh-install database schema (MySQL 8.0+ / MariaDB 10.6+)
-- Generated from active schema; contains NO user, content, log, or secret data.
-- License: GNU AGPL-3.0-only

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Table: `achievement_categories`
DROP TABLE IF EXISTS `achievement_categories`;
CREATE TABLE `achievement_categories` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `category_key` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort_order` smallint unsigned NOT NULL DEFAULT '0',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `reputation_points` int unsigned NOT NULL DEFAULT '0',
  `style_class` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT 'common',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_achievement_category_key` (`category_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `achievement_events`
DROP TABLE IF EXISTS `achievement_events`;
CREATE TABLE `achievement_events` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `event_key` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reference_id` int unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_achievement_user_event_ref` (`user_id`,`event_key`,`reference_id`),
  KEY `idx_achievement_event_count` (`user_id`,`event_key`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `achievement_task_types`
DROP TABLE IF EXISTS `achievement_task_types`;
CREATE TABLE `achievement_task_types` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `type_key` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `unit` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `tracking_mode` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'counter',
  `placeholder` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '1',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_achievement_type_key` (`type_key`),
  KEY `idx_task_types_enabled` (`enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `achievement_tasks`
DROP TABLE IF EXISTS `achievement_tasks`;
CREATE TABLE `achievement_tasks` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `task_key` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `task_type` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `target_value` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '1',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_achievement_task_key` (`task_key`),
  KEY `idx_achievement_tasks_type` (`task_type`,`enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `achievements`
DROP TABLE IF EXISTS `achievements`;
CREATE TABLE `achievements` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `category_id` int unsigned NOT NULL,
  `task_id` int unsigned NOT NULL,
  `name` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_achievements_task` (`task_id`,`enabled`),
  KEY `idx_achievements_category` (`category_id`,`enabled`),
  CONSTRAINT `fk_achievements_category` FOREIGN KEY (`category_id`) REFERENCES `achievement_categories` (`id`),
  CONSTRAINT `fk_achievements_task` FOREIGN KEY (`task_id`) REFERENCES `achievement_tasks` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `api_key_requests`
DROP TABLE IF EXISTS `api_key_requests`;
CREATE TABLE `api_key_requests` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `app_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `scopes` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'search,torrents,bookmarks',
  `status` enum('pending','approved','rejected','revoked') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
  `reviewed_by` int unsigned DEFAULT NULL,
  `review_note` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_apireq_status` (`status`,`created_at`),
  KEY `idx_apireq_user` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `api_keys`
DROP TABLE IF EXISTS `api_keys`;
CREATE TABLE `api_keys` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `request_id` int unsigned DEFAULT NULL,
  `label` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `key_prefix` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `key_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `encrypted_secret` text COLLATE utf8mb4_unicode_ci,
  `scopes` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'search,torrents,bookmarks',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `last_used_at` datetime DEFAULT NULL,
  `last_used_ip` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `request_count` bigint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `key_hash` (`key_hash`),
  KEY `idx_apikeys_user` (`user_id`,`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `app_config_settings`
DROP TABLE IF EXISTS `app_config_settings`;
CREATE TABLE `app_config_settings` (
  `setting_key` varchar(128) COLLATE utf8mb4_bin NOT NULL,
  `setting_group` varchar(64) COLLATE utf8mb4_bin NOT NULL DEFAULT 'other',
  `setting_value` longtext COLLATE utf8mb4_bin NOT NULL COMMENT 'JSON-encoded configuration value',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `updated_by` int unsigned DEFAULT NULL,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `attachments`
DROP TABLE IF EXISTS `attachments`;
CREATE TABLE `attachments` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `entity_type` enum('blog','forum_post') COLLATE utf8mb4_unicode_ci NOT NULL,
  `entity_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `original_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `stored_name` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `file_size` bigint unsigned NOT NULL DEFAULT '0',
  `sha256` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `file_count` int unsigned NOT NULL DEFAULT '0',
  `downloads` int unsigned NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attachments_stored_name` (`stored_name`),
  KEY `idx_attachments_entity` (`entity_type`,`entity_id`),
  KEY `idx_attachments_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `auth`
DROP TABLE IF EXISTS `auth`;
CREATE TABLE `auth` (
  `id` int unsigned NOT NULL,
  `password` varchar(255) COLLATE utf8mb4_bin NOT NULL,
  `passkey` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  `token` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  `ptoken` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  `expiry` datetime DEFAULT NULL,
  `failed_logins` tinyint unsigned NOT NULL DEFAULT '0',
  `password_locked` tinyint(1) NOT NULL DEFAULT '0',
  `locked_until` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_users_id` FOREIGN KEY (`id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `bans`
DROP TABLE IF EXISTS `bans`;
CREATE TABLE `bans` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `added` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `addedby` int unsigned NOT NULL DEFAULT '0',
  `comment` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `first` varchar(39) COLLATE utf8mb4_bin DEFAULT NULL,
  `last` varchar(39) COLLATE utf8mb4_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `first_last` (`first`,`last`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `blocks`
DROP TABLE IF EXISTS `blocks`;
CREATE TABLE `blocks` (
  `id` int NOT NULL AUTO_INCREMENT,
  `named` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `name` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `position` varchar(20) COLLATE utf8mb4_bin NOT NULL DEFAULT 'right',
  `description` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `enabled` tinyint NOT NULL DEFAULT '0',
  `collapsible` tinyint(1) NOT NULL DEFAULT '1',
  `home_only` tinyint(1) NOT NULL DEFAULT '0',
  `roles` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  `sort` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_blocks_pos_enabled_sort` (`position`,`enabled`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `blog`
DROP TABLE IF EXISTS `blog`;
CREATE TABLE `blog` (
  `id` int NOT NULL AUTO_INCREMENT,
  `pby` int NOT NULL,
  `title` varchar(160) COLLATE utf8mb4_bin NOT NULL,
  `body` text COLLATE utf8mb4_bin NOT NULL,
  `status` enum('publish','hide') COLLATE utf8mb4_bin NOT NULL DEFAULT 'publish',
  `pon` datetime NOT NULL,
  `comments` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'yes',
  `editby` int DEFAULT NULL,
  `editon` datetime DEFAULT NULL,
  `del` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `views` int DEFAULT '0',
  `remby` int DEFAULT NULL,
  `remon` datetime DEFAULT NULL,
  `mca` text COLLATE utf8mb4_bin,
  `reported` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `onreview` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `reviewby` int DEFAULT NULL,
  `reviewon` datetime DEFAULT NULL,
  `reviewfon` datetime DEFAULT NULL,
  `blockreports` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `history` text COLLATE utf8mb4_bin,
  `news` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  PRIMARY KEY (`id`),
  KEY `idx_blog_status_del_news_pon` (`status`,`del`,`news`,`pon`),
  KEY `idx_blog_pby_status_del_pon` (`pby`,`status`,`del`,`pon`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `categories`
DROP TABLE IF EXISTS `categories`;
CREATE TABLE `categories` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(30) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `sort_index` int unsigned NOT NULL DEFAULT '0',
  `image` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `subcat` char(3) COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `parent_id` varchar(10) COLLATE utf8mb4_bin NOT NULL DEFAULT '0',
  `imdb` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `icon` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  `search_tags` text COLLATE utf8mb4_bin,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `censor`
DROP TABLE IF EXISTS `censor`;
CREATE TABLE `censor` (
  `word` varchar(25) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `censor` varchar(25) COLLATE utf8mb4_bin NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `cmt_rating`
DROP TABLE IF EXISTS `cmt_rating`;
CREATE TABLE `cmt_rating` (
  `user_id` int NOT NULL,
  `c_id` int NOT NULL,
  `stat` int NOT NULL,
  `date` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`c_id`),
  KEY `idx_cmt_rating_cid` (`c_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `comments`
DROP TABLE IF EXISTS `comments`;
CREATE TABLE `comments` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user` int unsigned NOT NULL DEFAULT '0',
  `torrent` int unsigned NOT NULL DEFAULT '0',
  `added` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `text` mediumtext COLLATE utf8mb4_bin NOT NULL,
  `news` int unsigned NOT NULL DEFAULT '0',
  `pid` int NOT NULL DEFAULT '0',
  `editon` datetime DEFAULT NULL,
  `editby` int DEFAULT NULL,
  `rem` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `remby` int DEFAULT NULL,
  `rem_reason` mediumtext COLLATE utf8mb4_bin,
  `blog` int DEFAULT '0',
  `remon` datetime DEFAULT NULL,
  `mca` mediumtext COLLATE utf8mb4_bin,
  `reported` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `onreview` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `reviewby` int DEFAULT NULL,
  `reviewon` datetime DEFAULT NULL,
  `reviewfon` datetime DEFAULT NULL,
  `blockreports` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `history` text COLLATE utf8mb4_bin,
  `faq` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `user` (`user`),
  KEY `idx_comments_torrent_list` (`torrent`,`pid`,`rem`,`added`),
  KEY `idx_comments_blog_list` (`blog`,`pid`,`rem`,`added`),
  KEY `idx_comments_torrent_rem` (`torrent`,`rem`),
  KEY `idx_comments_faq_list` (`faq`,`pid`,`rem`,`added`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `countries`
DROP TABLE IF EXISTS `countries`;
CREATE TABLE `countries` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(50) COLLATE utf8mb4_bin DEFAULT NULL,
  `flagpic` varchar(50) COLLATE utf8mb4_bin DEFAULT NULL,
  `domain` char(3) COLLATE utf8mb4_bin DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `email_blacklist`
DROP TABLE IF EXISTS `email_blacklist`;
CREATE TABLE `email_blacklist` (
  `id` int NOT NULL AUTO_INCREMENT,
  `value` varchar(255) COLLATE utf8mb4_bin NOT NULL,
  `type` enum('email','domain') COLLATE utf8mb4_bin NOT NULL,
  `added_on` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `added_by` int NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `value` (`value`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `email_change_requests`
DROP TABLE IF EXISTS `email_change_requests`;
CREATE TABLE `email_change_requests` (
  `user_id` int unsigned NOT NULL,
  `new_email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `email_verifications`
DROP TABLE IF EXISTS `email_verifications`;
CREATE TABLE `email_verifications` (
  `user_id` int unsigned NOT NULL,
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  KEY `idx_expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `faq_votes`
DROP TABLE IF EXISTS `faq_votes`;
CREATE TABLE `faq_votes` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `faq_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `vote` tinyint NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_faq_user` (`faq_id`,`user_id`),
  KEY `idx_faq_votes_faq` (`faq_id`,`vote`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `forum_forums`
DROP TABLE IF EXISTS `forum_forums`;
CREATE TABLE `forum_forums` (
  `sort` tinyint unsigned NOT NULL DEFAULT '0',
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `group_id` int unsigned NOT NULL DEFAULT '1',
  `name` varchar(60) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `slug` varchar(100) COLLATE utf8mb4_bin DEFAULT NULL,
  `description` varchar(200) COLLATE utf8mb4_bin DEFAULT NULL,
  `minclassread` tinyint unsigned NOT NULL DEFAULT '1',
  `minclasswrite` tinyint unsigned NOT NULL DEFAULT '1',
  `guest_read` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'yes',
  `allow_new_topics` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'yes',
  `category` tinyint NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_forum_forum_slug` (`slug`),
  KEY `idx_forum_group_sort` (`group_id`,`sort`),
  CONSTRAINT `fk_forum_forums_group` FOREIGN KEY (`group_id`) REFERENCES `forum_groups` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `forum_groups`
DROP TABLE IF EXISTS `forum_groups`;
CREATE TABLE `forum_groups` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(60) COLLATE utf8mb4_bin NOT NULL,
  `description` varchar(200) COLLATE utf8mb4_bin DEFAULT NULL,
  `minclassread` tinyint unsigned NOT NULL DEFAULT '1',
  `minclasswrite` tinyint unsigned NOT NULL DEFAULT '1',
  `guest_read` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'yes',
  `sort` smallint unsigned NOT NULL DEFAULT '0',
  `source_category` tinyint DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_forum_group_source_category` (`source_category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `forum_poll_options`
DROP TABLE IF EXISTS `forum_poll_options`;
CREATE TABLE `forum_poll_options` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `poll_id` int unsigned NOT NULL,
  `label` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort` tinyint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_poll_options_poll` (`poll_id`,`sort`),
  CONSTRAINT `fk_forum_poll_options_poll` FOREIGN KEY (`poll_id`) REFERENCES `forum_polls` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `forum_poll_votes`
DROP TABLE IF EXISTS `forum_poll_votes`;
CREATE TABLE `forum_poll_votes` (
  `poll_id` int unsigned NOT NULL,
  `option_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `voted_at` datetime NOT NULL,
  PRIMARY KEY (`poll_id`,`option_id`,`user_id`),
  KEY `idx_poll_votes_user` (`poll_id`,`user_id`),
  KEY `idx_poll_votes_option` (`option_id`),
  CONSTRAINT `fk_forum_poll_votes_option` FOREIGN KEY (`option_id`) REFERENCES `forum_poll_options` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_forum_poll_votes_poll` FOREIGN KEY (`poll_id`) REFERENCES `forum_polls` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `forum_polls`
DROP TABLE IF EXISTS `forum_polls`;
CREATE TABLE `forum_polls` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `post_id` int unsigned DEFAULT NULL,
  `question` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `multiple` tinyint(1) NOT NULL DEFAULT '0',
  `closes_at` datetime DEFAULT NULL,
  `closed` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_forum_polls_post` (`post_id`),
  KEY `idx_polls_created` (`created_at`),
  KEY `idx_polls_user` (`user_id`),
  CONSTRAINT `fk_forum_polls_post` FOREIGN KEY (`post_id`) REFERENCES `forum_posts` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `forum_post_report_state`
DROP TABLE IF EXISTS `forum_post_report_state`;
CREATE TABLE `forum_post_report_state` (
  `id` int unsigned NOT NULL,
  `reported` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `onreview` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `reviewby` int DEFAULT NULL,
  `reviewon` datetime DEFAULT NULL,
  `reviewfon` datetime DEFAULT NULL,
  `mca` mediumtext COLLATE utf8mb4_bin,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `forum_post_votes`
DROP TABLE IF EXISTS `forum_post_votes`;
CREATE TABLE `forum_post_votes` (
  `post_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `stat` tinyint NOT NULL,
  `voted_at` datetime NOT NULL,
  PRIMARY KEY (`post_id`,`user_id`),
  KEY `idx_forum_post_votes_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `forum_posts`
DROP TABLE IF EXISTS `forum_posts`;
CREATE TABLE `forum_posts` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `topicid` int unsigned NOT NULL DEFAULT '0',
  `userid` int unsigned NOT NULL DEFAULT '0',
  `added` datetime DEFAULT NULL,
  `body` longtext COLLATE utf8mb4_bin,
  `editedby` int unsigned NOT NULL DEFAULT '0',
  `editedat` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `userid` (`userid`),
  KEY `idx_forum_posts_topic_id` (`topicid`,`id`),
  FULLTEXT KEY `body` (`body`),
  FULLTEXT KEY `ft_forum_posts_body` (`body`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `forum_readposts`
DROP TABLE IF EXISTS `forum_readposts`;
CREATE TABLE `forum_readposts` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `userid` int unsigned NOT NULL DEFAULT '0',
  `topicid` int unsigned NOT NULL DEFAULT '0',
  `lastpostread` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `topicid` (`topicid`),
  KEY `idx_forum_readposts_user_topic` (`userid`,`topicid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `forum_topics`
DROP TABLE IF EXISTS `forum_topics`;
CREATE TABLE `forum_topics` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `userid` int unsigned NOT NULL DEFAULT '0',
  `subject` varchar(260) COLLATE utf8mb4_bin DEFAULT NULL,
  `locked` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `forumid` int unsigned NOT NULL DEFAULT '0',
  `minclassread` tinyint unsigned DEFAULT NULL,
  `minclasswrite` tinyint unsigned DEFAULT NULL,
  `guest_read` enum('inherit','yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'inherit',
  `lastpost` int unsigned NOT NULL DEFAULT '0',
  `moved` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `sticky` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `views` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `userid` (`userid`),
  KEY `subject` (`subject`),
  KEY `lastpost` (`lastpost`),
  KEY `idx_forum_topics_forum_sticky_lastpost` (`forumid`,`sticky`,`lastpost`),
  FULLTEXT KEY `ft_forum_topics_subject` (`subject`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `gallery_albums`
DROP TABLE IF EXISTS `gallery_albums`;
CREATE TABLE `gallery_albums` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `slug` varchar(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `visibility` enum('private','unlisted','public') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'private',
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_gallery_albums_slug` (`slug`),
  KEY `idx_gallery_albums_user` (`user_id`,`visibility`),
  CONSTRAINT `fk_gallery_albums_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `guests`
DROP TABLE IF EXISTS `guests`;
CREATE TABLE `guests` (
  `ip` varchar(45) COLLATE utf8mb4_bin NOT NULL,
  `last_activity` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`ip`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `guide_categories`
DROP TABLE IF EXISTS `guide_categories`;
CREATE TABLE `guide_categories` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `guide` enum('faq','rules') COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort` smallint unsigned NOT NULL DEFAULT '0',
  `visible` enum('yes','no') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'yes',
  PRIMARY KEY (`id`),
  KEY `guide_sort` (`guide`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `guide_pages`
DROP TABLE IF EXISTS `guide_pages`;
CREATE TABLE `guide_pages` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `category_id` int unsigned NOT NULL,
  `title` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `body` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `sort` smallint unsigned NOT NULL DEFAULT '0',
  `visible` enum('yes','no') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'yes',
  `updated_at` datetime DEFAULT NULL,
  `is_top` tinyint(1) NOT NULL DEFAULT '0',
  `views` int unsigned NOT NULL DEFAULT '0',
  `tags` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `category_sort` (`category_id`,`sort`),
  KEY `idx_guide_pages_top` (`is_top`,`sort`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `images`
DROP TABLE IF EXISTS `images`;
CREATE TABLE `images` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `album_id` int unsigned DEFAULT NULL,
  `filename` varchar(100) COLLATE utf8mb4_bin NOT NULL,
  `original_name` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  `path` varchar(255) COLLATE utf8mb4_bin NOT NULL,
  `thumb_path` varchar(255) COLLATE utf8mb4_bin NOT NULL,
  `file_size` int unsigned NOT NULL DEFAULT '0',
  `width` int unsigned NOT NULL DEFAULT '0',
  `height` int unsigned NOT NULL DEFAULT '0',
  `format` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `sha256` char(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `custom_title` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  `custom_caption` text COLLATE utf8mb4_bin,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `avatar` int DEFAULT '0',
  `is_spoiler` tinyint(1) NOT NULL DEFAULT '0',
  `mca` text CHARACTER SET utf8mb4 COLLATE utf8mb4_bin,
  `reported` enum('yes','no') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `onreview` enum('yes','no') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `reviewby` int DEFAULT NULL,
  `reviewon` datetime DEFAULT NULL,
  `reviewfon` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_images_filename` (`filename`),
  KEY `user_id` (`user_id`),
  KEY `idx_images_user_created` (`user_id`,`created_at`),
  KEY `idx_images_user_sha256` (`user_id`,`sha256`),
  KEY `idx_images_album` (`album_id`),
  CONSTRAINT `fk_images_album` FOREIGN KEY (`album_id`) REFERENCES `gallery_albums` (`id`) ON DELETE SET NULL,
  CONSTRAINT `images_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `languages`
DROP TABLE IF EXISTS `languages`;
CREATE TABLE `languages` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `uri` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `name` varchar(64) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `locale` varchar(20) COLLATE utf8mb4_bin NOT NULL DEFAULT 'en',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `messages`
DROP TABLE IF EXISTS `messages`;
CREATE TABLE `messages` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `sender` int unsigned NOT NULL DEFAULT '0',
  `receiver` int unsigned NOT NULL DEFAULT '0',
  `added` datetime DEFAULT NULL,
  `msg` mediumtext COLLATE utf8mb4_bin,
  `unread` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'yes',
  `poster` bigint unsigned NOT NULL DEFAULT '0',
  `subject` mediumtext COLLATE utf8mb4_bin NOT NULL,
  `location` enum('in','out','both','draft','template') COLLATE utf8mb4_bin NOT NULL DEFAULT 'in',
  `sdel` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `rdel` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  PRIMARY KEY (`id`),
  KEY `idx_messages_recv_unread_rdel` (`receiver`,`unread`,`rdel`),
  KEY `idx_messages_sender_sdel_added` (`sender`,`sdel`,`added`),
  KEY `idx_messages_pair_id` (`sender`,`receiver`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `messenger_messages`
DROP TABLE IF EXISTS `messenger_messages`;
CREATE TABLE `messenger_messages` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `body` longtext COLLATE utf8mb4_bin NOT NULL,
  `headers` longtext COLLATE utf8mb4_bin NOT NULL,
  `queue_name` varchar(190) COLLATE utf8mb4_bin NOT NULL,
  `created_at` datetime NOT NULL,
  `available_at` datetime NOT NULL,
  `delivered_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750` (`queue_name`,`available_at`,`delivered_at`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `modpanel_alerts`
DROP TABLE IF EXISTS `modpanel_alerts`;
CREATE TABLE `modpanel_alerts` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `message` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `level` enum('info','warning','danger','success') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'info',
  `pinned` tinyint(1) NOT NULL DEFAULT '0',
  `active` tinyint(1) NOT NULL DEFAULT '1',
  `expires_at` datetime DEFAULT NULL,
  `created_by` int unsigned NOT NULL DEFAULT '0',
  `updated_by` int unsigned NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_modpanel_alerts_active` (`active`,`pinned`,`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `modpanel_context`
DROP TABLE IF EXISTS `modpanel_context`;
CREATE TABLE `modpanel_context` (
  `id` tinyint unsigned NOT NULL,
  `title` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Moderation Guidelines & Context',
  `body` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `updated_by` int unsigned NOT NULL DEFAULT '0',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `news`
DROP TABLE IF EXISTS `news`;
CREATE TABLE `news` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `userid` int NOT NULL DEFAULT '0',
  `added` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `title` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `body` mediumtext COLLATE utf8mb4_bin NOT NULL,
  PRIMARY KEY (`id`),
  KEY `added` (`added`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `notifications`
DROP TABLE IF EXISTS `notifications`;
CREATE TABLE `notifications` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `type` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'general',
  `title` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL,
  `body` varchar(400) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `url` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '/',
  `is_read` tinyint(1) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notif_user_read` (`user_id`,`is_read`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `permissions`
DROP TABLE IF EXISTS `permissions`;
CREATE TABLE `permissions` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `perm_key` varchar(64) COLLATE utf8mb4_bin NOT NULL,
  `label` varchar(100) COLLATE utf8mb4_bin NOT NULL,
  `category` varchar(32) COLLATE utf8mb4_bin NOT NULL,
  `legacy_column` varchar(64) COLLATE utf8mb4_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_permissions_key` (`perm_key`),
  UNIQUE KEY `uq_permissions_legacy` (`legacy_column`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `pkauth`
DROP TABLE IF EXISTS `pkauth`;
CREATE TABLE `pkauth` (
  `id` int NOT NULL AUTO_INCREMENT,
  `userid` int NOT NULL,
  `credential_id` varbinary(1024) NOT NULL,
  `public_key` text COLLATE utf8mb4_bin NOT NULL,
  `counter` int NOT NULL DEFAULT '0',
  `device_name` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `last_used_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_pkauth_userid` (`userid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `push_subscriptions`
DROP TABLE IF EXISTS `push_subscriptions`;
CREATE TABLE `push_subscriptions` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `endpoint` varchar(512) COLLATE utf8mb4_unicode_ci NOT NULL,
  `endpoint_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `p256dh` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `auth` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_push_endpoint_hash` (`endpoint_hash`),
  KEY `idx_push_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `reports`
DROP TABLE IF EXISTS `reports`;
CREATE TABLE `reports` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `addedby` int unsigned NOT NULL DEFAULT '0',
  `votedfor` int unsigned NOT NULL DEFAULT '0',
  `type` enum('torrents','users','forum','comments','userwall','other','blog','forum_post','images') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'torrents',
  `reason` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `dealtwith` tinyint(1) NOT NULL DEFAULT '0',
  `remark` mediumtext COLLATE utf8mb4_bin,
  `addedon` datetime NOT NULL,
  `reviewby` int DEFAULT NULL,
  `reviewon` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_reports_type_open_target` (`type`,`dealtwith`,`votedfor`,`addedon`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `reputation_adjustments`
DROP TABLE IF EXISTS `reputation_adjustments`;
CREATE TABLE `reputation_adjustments` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `moderator_id` int unsigned NOT NULL,
  `points_removed` int unsigned NOT NULL,
  `reason` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_reputation_adjustment_user` (`user_id`,`id`),
  KEY `idx_reputation_adjustment_moderator` (`moderator_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `reputation_log`
DROP TABLE IF EXISTS `reputation_log`;
CREATE TABLE `reputation_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `action` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ref_id` int unsigned NOT NULL,
  `points` int NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_award` (`user_id`,`action`,`ref_id`),
  KEY `idx_user_day` (`user_id`,`action`,`created_at`),
  KEY `idx_reputation_history` (`user_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `role_permissions`
DROP TABLE IF EXISTS `role_permissions`;
CREATE TABLE `role_permissions` (
  `role_id` int unsigned NOT NULL,
  `permission_id` int unsigned NOT NULL,
  PRIMARY KEY (`role_id`,`permission_id`),
  KEY `idx_rp_permission` (`permission_id`),
  CONSTRAINT `fk_rp_perm` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `roles`
DROP TABLE IF EXISTS `roles`;
CREATE TABLE `roles` (
  `id` int unsigned NOT NULL,
  `name` varchar(50) COLLATE utf8mb4_bin NOT NULL,
  `prefix` mediumtext COLLATE utf8mb4_bin,
  `suffix` mediumtext COLLATE utf8mb4_bin NOT NULL,
  `staff_public` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `staff_sort` tinyint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `saved_searches`
DROP TABLE IF EXISTS `saved_searches`;
CREATE TABLE `saved_searches` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `query` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `filters` json DEFAULT NULL,
  `last_run` int unsigned NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`),
  KEY `idx_last_run` (`last_run`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `search`
DROP TABLE IF EXISTS `search`;
CREATE TABLE `search` (
  `query` varchar(120) COLLATE utf8mb4_bin NOT NULL,
  `entry` datetime NOT NULL,
  `last` datetime NOT NULL,
  `hit` int unsigned NOT NULL DEFAULT '1',
  `ID` int NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`ID`),
  UNIQUE KEY `uq_query` (`query`),
  KEY `idx_last` (`last`),
  KEY `idx_hit_last` (`hit`,`last`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `search_logs`
DROP TABLE IF EXISTS `search_logs`;
CREATE TABLE `search_logs` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `query` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `results_count` int unsigned NOT NULL DEFAULT '0',
  `searched_at` datetime NOT NULL,
  `user_hash` varchar(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_query` (`query`),
  KEY `idx_searched_at` (`searched_at`),
  KEY `idx_search_logs_date_count` (`searched_at`,`results_count`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `search_queue`
DROP TABLE IF EXISTS `search_queue`;
CREATE TABLE `search_queue` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `torrent_id` int unsigned NOT NULL,
  `action` enum('add','update','delete') COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_torrent` (`torrent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `search_tag_overrides`
DROP TABLE IF EXISTS `search_tag_overrides`;
CREATE TABLE `search_tag_overrides` (
  `tag_key` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `hidden` tinyint(1) NOT NULL DEFAULT '0',
  `pinned` tinyint(1) NOT NULL DEFAULT '0',
  `style` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'auto',
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`tag_key`),
  KEY `idx_hidden_pinned` (`hidden`,`pinned`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `shoutbox`
DROP TABLE IF EXISTS `shoutbox`;
CREATE TABLE `shoutbox` (
  `msgid` int unsigned NOT NULL AUTO_INCREMENT,
  `user` varchar(50) COLLATE utf8mb4_bin NOT NULL DEFAULT '0',
  `message` mediumtext COLLATE utf8mb4_bin,
  `date` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `userid` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`msgid`),
  KEY `idx_shoutbox_date` (`date`),
  KEY `idx_shoutbox_userid` (`userid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `shoutbox_mutes`
DROP TABLE IF EXISTS `shoutbox_mutes`;
CREATE TABLE `shoutbox_mutes` (
  `user_id` int unsigned NOT NULL,
  `muted_by` int unsigned NOT NULL DEFAULT '0',
  `reason` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `expires_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  KEY `idx_shoutbox_mutes_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `site_pages`
DROP TABLE IF EXISTS `site_pages`;
CREATE TABLE `site_pages` (
  `slug` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `body` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `updated_by` int unsigned DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `social`
DROP TABLE IF EXISTS `social`;
CREATE TABLE `social` (
  `id` int NOT NULL AUTO_INCREMENT,
  `ru` int NOT NULL,
  `au` int NOT NULL,
  `ron` datetime NOT NULL,
  `status` enum('pending','no','yes') COLLATE utf8mb4_bin DEFAULT 'pending',
  `aon` datetime NOT NULL,
  `rem` enum('no','yes') COLLATE utf8mb4_bin DEFAULT 'no',
  `remon` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_social_ru_status_rem` (`ru`,`status`,`rem`),
  KEY `idx_social_au_status_rem` (`au`,`status`,`rem`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `staff_audit`
DROP TABLE IF EXISTS `staff_audit`;
CREATE TABLE `staff_audit` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `actor_id` int unsigned NOT NULL,
  `actor_name` varchar(64) COLLATE utf8mb4_bin NOT NULL,
  `action` varchar(48) COLLATE utf8mb4_bin NOT NULL,
  `target` varchar(96) COLLATE utf8mb4_bin NOT NULL,
  `details` mediumtext COLLATE utf8mb4_bin,
  `ip` varchar(45) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_created` (`created_at`),
  KEY `idx_audit_actor` (`actor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `staff_members`
DROP TABLE IF EXISTS `staff_members`;
CREATE TABLE `staff_members` (
  `user_id` int unsigned NOT NULL,
  `role_id` int unsigned NOT NULL,
  `sort` smallint unsigned NOT NULL DEFAULT '0',
  `note` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `added_at` datetime DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  KEY `role_sort` (`role_id`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `staff_role_info`
DROP TABLE IF EXISTS `staff_role_info`;
CREATE TABLE `staff_role_info` (
  `role_id` int unsigned NOT NULL,
  `description` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  PRIMARY KEY (`role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `torrent_bookmarks`
DROP TABLE IF EXISTS `torrent_bookmarks`;
CREATE TABLE `torrent_bookmarks` (
  `user_id` int unsigned NOT NULL,
  `torrent_id` int unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`torrent_id`),
  KEY `idx_bookmarks_user_created` (`user_id`,`created_at`),
  KEY `idx_bookmarks_torrent` (`torrent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `torrent_collection_items`
DROP TABLE IF EXISTS `torrent_collection_items`;
CREATE TABLE `torrent_collection_items` (
  `collection_id` int unsigned NOT NULL,
  `torrent_id` int unsigned NOT NULL,
  `sort_order` int unsigned NOT NULL DEFAULT '0',
  `note` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `added_at` datetime NOT NULL,
  PRIMARY KEY (`collection_id`,`torrent_id`),
  KEY `idx_tcol_items_sort` (`collection_id`,`sort_order`,`added_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `torrent_collections`
DROP TABLE IF EXISTS `torrent_collections`;
CREATE TABLE `torrent_collections` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `slug` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `title` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci,
  `visibility` enum('public','unlisted') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'public',
  `is_featured` tinyint(1) NOT NULL DEFAULT '0',
  `items_count` int unsigned NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`),
  KEY `idx_tcol_vis_upd` (`visibility`,`is_featured`,`updated_at`),
  KEY `idx_tcol_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `torrent_downloads`
DROP TABLE IF EXISTS `torrent_downloads`;
CREATE TABLE `torrent_downloads` (
  `torrent_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `downloads` int unsigned NOT NULL DEFAULT '1',
  `first_at` datetime NOT NULL,
  `last_at` datetime NOT NULL,
  PRIMARY KEY (`torrent_id`,`user_id`),
  KEY `idx_torrent_downloads_user` (`user_id`,`last_at`),
  KEY `idx_torrent_downloads_recent` (`torrent_id`,`last_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `torrent_health_history`
DROP TABLE IF EXISTS `torrent_health_history`;
CREATE TABLE `torrent_health_history` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `torrent_id` int unsigned NOT NULL,
  `seeders` int unsigned NOT NULL DEFAULT '0',
  `leechers` int unsigned NOT NULL DEFAULT '0',
  `recorded_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_thh_torrent_time` (`torrent_id`,`recorded_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `torrent_request_votes`
DROP TABLE IF EXISTS `torrent_request_votes`;
CREATE TABLE `torrent_request_votes` (
  `request_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`request_id`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `torrent_requests`
DROP TABLE IF EXISTS `torrent_requests`;
CREATE TABLE `torrent_requests` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `category_id` int unsigned NOT NULL DEFAULT '0',
  `title` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `imdb_id` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` enum('open','filled','closed') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'open',
  `filled_torrent_id` int unsigned DEFAULT NULL,
  `filled_by` int unsigned DEFAULT NULL,
  `filled_at` datetime DEFAULT NULL,
  `votes_count` int unsigned NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_treq_status_votes` (`status`,`votes_count`,`created_at`),
  KEY `idx_treq_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `torrent_votes`
DROP TABLE IF EXISTS `torrent_votes`;
CREATE TABLE `torrent_votes` (
  `torrent_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `stat` tinyint NOT NULL,
  `voted_at` datetime NOT NULL,
  PRIMARY KEY (`torrent_id`,`user_id`),
  KEY `idx_torrent_votes_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `torrents`
DROP TABLE IF EXISTS `torrents`;
CREATE TABLE `torrents` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `info_hash` varchar(40) COLLATE utf8mb4_bin DEFAULT NULL,
  `name` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `filename` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `save_as` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  `descr` mediumtext COLLATE utf8mb4_bin NOT NULL,
  `mediainfo` mediumtext COLLATE utf8mb4_bin,
  `category` int unsigned NOT NULL DEFAULT '0',
  `size` bigint unsigned NOT NULL DEFAULT '0',
  `added` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `type` enum('single','multi') COLLATE utf8mb4_bin NOT NULL DEFAULT 'single',
  `numfiles` int unsigned NOT NULL DEFAULT '0',
  `comments` int unsigned NOT NULL DEFAULT '0',
  `views` int unsigned NOT NULL DEFAULT '0',
  `hits` int unsigned NOT NULL DEFAULT '0',
  `leechers` int unsigned NOT NULL DEFAULT '0',
  `seeders` int unsigned NOT NULL DEFAULT '0',
  `last_action` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `visible` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'yes',
  `banned` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `owner` int unsigned NOT NULL DEFAULT '0',
  `anon` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `numratings` int unsigned NOT NULL DEFAULT '0',
  `ratingsum` int unsigned NOT NULL DEFAULT '0',
  `announce` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `external` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'yes',
  `torrentlang` int unsigned NOT NULL DEFAULT '1',
  `trackerurls` mediumtext COLLATE utf8mb4_bin,
  `fstruct` mediumtext COLLATE utf8mb4_bin,
  `dirname` mediumtext COLLATE utf8mb4_bin,
  `publish` enum('yes','no','deleted') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT 'yes',
  `imdb` varchar(12) COLLATE utf8mb4_bin NOT NULL DEFAULT '0',
  `mca` mediumtext COLLATE utf8mb4_bin,
  `onreview` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `reviewby` int DEFAULT NULL,
  `reviewon` datetime DEFAULT NULL,
  `reviewfon` datetime DEFAULT NULL,
  `reported` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `blockreports` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `history` text COLLATE utf8mb4_bin,
  `protocol` enum('v1','v2','hybrid') COLLATE utf8mb4_bin NOT NULL,
  `del` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `dmca` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `info_hash2` varchar(64) COLLATE utf8mb4_bin DEFAULT NULL,
  `info_hash2_announce` varchar(40) COLLATE utf8mb4_bin DEFAULT NULL,
  `del_on` datetime DEFAULT NULL,
  `del_by` int DEFAULT NULL,
  `del_reason` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  `del_action` enum('staff','uploader') COLLATE utf8mb4_bin DEFAULT NULL,
  `last_scrape_try` datetime DEFAULT NULL,
  `tags` json DEFAULT NULL,
  `featured_until` datetime DEFAULT NULL,
  `freeleech_until` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_info_hash` (`info_hash`),
  UNIQUE KEY `uq_info_hash2` (`info_hash2`),
  KEY `idx_scrape_try` (`last_scrape_try`),
  KEY `idx_torrents_browse_added` (`visible`,`banned`,`del`,`added`),
  KEY `idx_torrents_browse_cat_added` (`category`,`visible`,`banned`,`del`,`added`),
  KEY `idx_torrents_browse_seeders` (`visible`,`banned`,`del`,`seeders`,`leechers`),
  KEY `idx_torrents_owner_del_added` (`owner`,`del`,`added`),
  KEY `idx_torrents_scrape_queue` (`del`,`protocol`,`last_scrape_try`),
  KEY `idx_torrents_browse_vis` (`del`,`visible`,`category`,`seeders`,`added`),
  FULLTEXT KEY `name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `ucontrol`
DROP TABLE IF EXISTS `ucontrol`;
CREATE TABLE `ucontrol` (
  `uid` int NOT NULL,
  `rtext` mediumtext COLLATE utf8mb4_bin NOT NULL,
  `rdate` datetime NOT NULL,
  `rereq` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `amod` int DEFAULT NULL,
  `lmod` int DEFAULT NULL,
  `eligible` enum('yes','no','pending') COLLATE utf8mb4_bin DEFAULT 'pending',
  `isuploader` enum('yes','no') COLLATE utf8mb4_bin DEFAULT NULL,
  `modlog` mediumtext COLLATE utf8mb4_bin,
  `lact` datetime DEFAULT NULL,
  `rstatus` enum('no','on','yes') COLLATE utf8mb4_bin DEFAULT 'no',
  `id` int NOT NULL AUTO_INCREMENT,
  `rerdate` datetime DEFAULT NULL,
  `view` enum('no','yes') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `viewby` int DEFAULT NULL,
  `viewon` datetime DEFAULT NULL,
  `rereqd` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uid` (`uid`),
  KEY `idx_ucontrol_status_rdate_id` (`rstatus`,`rdate`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `user_achievements`
DROP TABLE IF EXISTS `user_achievements`;
CREATE TABLE `user_achievements` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `achievement_id` int unsigned NOT NULL,
  `earned_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_achievement` (`user_id`,`achievement_id`),
  KEY `idx_user_achievement_history` (`user_id`,`earned_at`,`id`),
  KEY `fk_user_achievements_achievement` (`achievement_id`),
  CONSTRAINT `fk_user_achievements_achievement` FOREIGN KEY (`achievement_id`) REFERENCES `achievements` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `user_bans`
DROP TABLE IF EXISTS `user_bans`;
CREATE TABLE `user_bans` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `reason` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `banned_by` int unsigned NOT NULL,
  `created_at` datetime NOT NULL,
  `ban_until` datetime DEFAULT NULL,
  `lifted_at` datetime DEFAULT NULL,
  `lifted_by` int unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `user_follows`
DROP TABLE IF EXISTS `user_follows`;
CREATE TABLE `user_follows` (
  `follower_id` int unsigned NOT NULL,
  `following_id` int unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`follower_id`,`following_id`),
  KEY `idx_user_follows_following` (`following_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `user_hidden_categories`
DROP TABLE IF EXISTS `user_hidden_categories`;
CREATE TABLE `user_hidden_categories` (
  `user_id` int unsigned NOT NULL,
  `category_id` int unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `user_notification_prefs`
DROP TABLE IF EXISTS `user_notification_prefs`;
CREATE TABLE `user_notification_prefs` (
  `user_id` int unsigned NOT NULL,
  `prefs` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `user_permissions`
DROP TABLE IF EXISTS `user_permissions`;
CREATE TABLE `user_permissions` (
  `user_id` int unsigned NOT NULL,
  `permission_id` int unsigned NOT NULL,
  `allowed` tinyint(1) NOT NULL,
  PRIMARY KEY (`user_id`,`permission_id`),
  KEY `fk_up_perm` (`permission_id`),
  CONSTRAINT `fk_up_perm` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `user_sessions`
DROP TABLE IF EXISTS `user_sessions`;
CREATE TABLE `user_sessions` (
  `sid_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` int unsigned NOT NULL,
  `session_id` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` int unsigned NOT NULL,
  `last_seen` int unsigned NOT NULL,
  PRIMARY KEY (`sid_hash`),
  KEY `idx_user_sessions_uid` (`user_id`),
  KEY `idx_user_sessions_seen` (`last_seen`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `user_settings`
DROP TABLE IF EXISTS `user_settings`;
CREATE TABLE `user_settings` (
  `user_id` int unsigned NOT NULL,
  `stylesheet` int DEFAULT '1',
  `langauage` int DEFAULT '1',
  `country` int DEFAULT NULL,
  `gender` enum('male','female','other') COLLATE utf8mb4_bin DEFAULT NULL,
  `title` varchar(20) COLLATE utf8mb4_bin DEFAULT NULL,
  `age` date DEFAULT NULL,
  `signature` varchar(220) COLLATE utf8mb4_bin DEFAULT NULL,
  `tz` varchar(120) COLLATE utf8mb4_bin DEFAULT 'UTC',
  `wall` enum('public','friends','off') COLLATE utf8mb4_bin DEFAULT 'public',
  `pm` enum('public','friends','off') COLLATE utf8mb4_bin DEFAULT 'public',
  `status` varchar(550) COLLATE utf8mb4_bin DEFAULT NULL,
  `status_updated` datetime DEFAULT NULL,
  `email_notifications` tinyint(1) DEFAULT '1',
  `blog_visible` enum('public','friends','off') COLLATE utf8mb4_bin DEFAULT 'public',
  `age_visible` enum('public','friends','off') COLLATE utf8mb4_bin DEFAULT 'public',
  `gender_visible` enum('public','friends','off') COLLATE utf8mb4_bin DEFAULT 'public',
  `country_visible` enum('public','friends','off') COLLATE utf8mb4_bin DEFAULT 'public',
  `status_visible` enum('public','friends','off') COLLATE utf8mb4_bin DEFAULT 'public',
  `wall_info_visible` enum('public','friends','off') COLLATE utf8mb4_bin DEFAULT 'public',
  `online_visible` enum('public','friends','off') COLLATE utf8mb4_bin DEFAULT 'public',
  `show_country` varchar(10) COLLATE utf8mb4_bin NOT NULL DEFAULT 'public',
  `show_birthday` varchar(10) COLLATE utf8mb4_bin NOT NULL DEFAULT 'public',
  `show_uploads` varchar(10) COLLATE utf8mb4_bin NOT NULL DEFAULT 'public',
  `show_friends` varchar(10) COLLATE utf8mb4_bin NOT NULL DEFAULT 'public',
  PRIMARY KEY (`user_id`),
  CONSTRAINT `user_settings_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `user_stats`
DROP TABLE IF EXISTS `user_stats`;
CREATE TABLE `user_stats` (
  `user_id` int unsigned NOT NULL,
  `comments` int unsigned NOT NULL DEFAULT '0',
  `blog_posts` int unsigned NOT NULL DEFAULT '0',
  `torrent_uploads` int unsigned NOT NULL DEFAULT '0',
  `torrent_downloads` int unsigned NOT NULL DEFAULT '0',
  `forum_topics` int unsigned NOT NULL DEFAULT '0',
  `forum_replies` int unsigned NOT NULL DEFAULT '0',
  `upvotes_received` int unsigned NOT NULL DEFAULT '0',
  `downvotes_received` int unsigned NOT NULL DEFAULT '0',
  `upvotes_given` int unsigned NOT NULL DEFAULT '0',
  `downvotes_given` int unsigned NOT NULL DEFAULT '0',
  `forum_upvotes_received` int unsigned NOT NULL DEFAULT '0',
  `forum_downvotes_received` int unsigned NOT NULL DEFAULT '0',
  `forum_upvotes_given` int unsigned NOT NULL DEFAULT '0',
  `forum_downvotes_given` int unsigned NOT NULL DEFAULT '0',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `user_task_progress`
DROP TABLE IF EXISTS `user_task_progress`;
CREATE TABLE `user_task_progress` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `task_type` varchar(48) COLLATE utf8mb4_unicode_ci NOT NULL,
  `current_value` bigint NOT NULL DEFAULT '0',
  `last_reference_id` int unsigned DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_task_progress` (`user_id`,`task_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `user_totp`
DROP TABLE IF EXISTS `user_totp`;
CREATE TABLE `user_totp` (
  `user_id` int unsigned NOT NULL,
  `secret` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT '0',
  `recovery_codes` text COLLATE utf8mb4_unicode_ci,
  `last_step` bigint unsigned NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `user_watch`
DROP TABLE IF EXISTS `user_watch`;
CREATE TABLE `user_watch` (
  `user_id` int unsigned NOT NULL,
  `added_by` int unsigned NOT NULL,
  `reason` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `user_watch_log`
DROP TABLE IF EXISTS `user_watch_log`;
CREATE TABLE `user_watch_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `method` varchar(8) COLLATE utf8mb4_unicode_ci NOT NULL,
  `path` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fields` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `ip` varchar(45) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `user_created` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: `users`
DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(40) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `email` varchar(80) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `status` enum('pending','confirmed','deleted') COLLATE utf8mb4_bin NOT NULL DEFAULT 'pending',
  `added` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `verified` datetime DEFAULT NULL,
  `last_login` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_access` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `privacy` enum('strong','normal','low') COLLATE utf8mb4_bin NOT NULL DEFAULT 'normal',
  `stylesheet` int DEFAULT '1',
  `language` varchar(20) COLLATE utf8mb4_bin NOT NULL DEFAULT '1',
  `info` mediumtext COLLATE utf8mb4_bin,
  `ip` varchar(39) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `class` int unsigned NOT NULL DEFAULT '1',
  `avatar` varchar(100) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `uploaded` bigint unsigned NOT NULL DEFAULT '0',
  `downloaded` bigint unsigned NOT NULL DEFAULT '0',
  `title` varchar(30) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `country` int unsigned NOT NULL DEFAULT '0',
  `notifs` varchar(100) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `enabled` varchar(10) COLLATE utf8mb4_bin NOT NULL DEFAULT 'yes',
  `mca` mediumtext COLLATE utf8mb4_bin,
  `gender` varchar(6) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT '',
  `age` date DEFAULT NULL,
  `warned` char(3) COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `signature` varchar(200) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `forumbanned` char(3) COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `commentpm` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'yes',
  `page` mediumtext COLLATE utf8mb4_bin,
  `tz` varchar(120) COLLATE utf8mb4_bin DEFAULT 'UTC',
  `hideshoutbox` enum('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `reps` int NOT NULL DEFAULT '0',
  `urem` enum('no','yes') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  `uremby` int DEFAULT NULL,
  `uremrea` mediumtext COLLATE utf8mb4_bin,
  `blog` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `reported` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `onreview` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `reviewby` int DEFAULT NULL,
  `reviewon` datetime DEFAULT NULL,
  `reviewfon` datetime DEFAULT NULL,
  `blockreports` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `last_browse` datetime DEFAULT NULL,
  `history` text COLLATE utf8mb4_bin,
  `acceptpms` enum('all','friends','staff') COLLATE utf8mb4_bin NOT NULL DEFAULT 'all',
  `profile_hide_options` text COLLATE utf8mb4_bin,
  `wall_status` varchar(550) COLLATE utf8mb4_bin DEFAULT NULL,
  `wall_status_update` datetime DEFAULT NULL,
  `reputation` int NOT NULL DEFAULT '0',
  `banned` tinyint(1) NOT NULL DEFAULT '0',
  `ban_reason` varchar(500) COLLATE utf8mb4_bin DEFAULT NULL,
  `ban_until` datetime DEFAULT NULL,
  `deleted` tinyint(1) NOT NULL DEFAULT '0',
  `deleted_at` datetime DEFAULT NULL,
  `delete_reason` varchar(500) COLLATE utf8mb4_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`),
  KEY `status_added` (`status`,`added`),
  KEY `ip` (`ip`),
  KEY `uploaded` (`uploaded`),
  KEY `downloaded` (`downloaded`),
  KEY `country` (`country`),
  KEY `fk_users_role` (`class`),
  KEY `idx_users_email` (`email`),
  KEY `idx_users_last_access` (`last_access`),
  CONSTRAINT `fk_users_role` FOREIGN KEY (`class`) REFERENCES `roles` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin PACK_KEYS=0;

-- Table: `userwall`
DROP TABLE IF EXISTS `userwall`;
CREATE TABLE `userwall` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user` int NOT NULL,
  `uby` int NOT NULL,
  `added` datetime NOT NULL,
  `text` mediumtext COLLATE utf8mb4_bin NOT NULL,
  `pid` int NOT NULL DEFAULT '0',
  `editon` datetime DEFAULT NULL,
  `editby` int DEFAULT NULL,
  `rem` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `remby` int DEFAULT NULL,
  `rem_reason` mediumtext COLLATE utf8mb4_bin,
  `mod_comment` mediumtext COLLATE utf8mb4_bin,
  `mcby` int DEFAULT NULL,
  `reported` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `onreview` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `reviewby` int DEFAULT NULL,
  `reviewon` datetime DEFAULT NULL,
  `reviewfon` datetime DEFAULT NULL,
  `blockreports` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'no',
  `history` text COLLATE utf8mb4_bin,
  PRIMARY KEY (`id`),
  KEY `idx_userwall_user_list` (`user`,`pid`,`rem`,`added`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `wall_rating`
DROP TABLE IF EXISTS `wall_rating`;
CREATE TABLE `wall_rating` (
  `uid` int NOT NULL,
  `cid` int NOT NULL,
  `stat` int NOT NULL,
  `date` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`uid`,`cid`),
  KEY `idx_wall_rating_cid` (`cid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- Table: `warnings`
DROP TABLE IF EXISTS `warnings`;
CREATE TABLE `warnings` (
  `id` int NOT NULL AUTO_INCREMENT,
  `userid` int NOT NULL DEFAULT '0',
  `reason` varchar(255) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `added` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expiry` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `warnedby` int NOT NULL DEFAULT '0',
  `type` varchar(10) COLLATE utf8mb4_bin NOT NULL DEFAULT '',
  `active` enum('yes','no') COLLATE utf8mb4_bin DEFAULT 'yes',
  PRIMARY KEY (`id`),
  KEY `idx_warnings_userid_active_expiry` (`userid`,`active`,`expiry`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------------
-- Default Reference Seed Data (non-personal structural rows only)
-- ---------------------------------------------------------------------------

-- Seed: `roles` (9 rows)
INSERT INTO `roles` (`id`, `name`, `prefix`, `suffix`, `staff_public`, `staff_sort`) VALUES
  (1, 'User', '<span style=\"color:#999999;\">', '</span>', 'no', 7),
  (2, 'Super User', '<span style=\"color:#ff9900;\">', '</span>', 'no', 6),
  (3, 'Uploader', '<span style=\"color:#999999;\">', '</span>', 'no', 5),
  (4, 'Verified Uploader', '<span style=\"color:#ecc113;\">', '</span>', 'no', 4),
  (5, 'Moderator', '<span style=\"color:#1a8cff;\">', '</span>', 'yes', 3),
  (6, 'Super Moderator', '<span style=\"color:#2eb82e;\">', '</span>', 'yes', 2),
  (7, 'Administrator', '<span style=\"color:#e62e00;\">', '</span>', 'yes', 1),
  (8, 'Guest', '<span style=\"color:#999999;\">', '</span>', 'no', 0),
  (9, 'Bot', '<span style=\"color:#ff66ff\">', '</span>', 'no', 0);

-- Seed: `permissions` (68 rows)
INSERT INTO `permissions` (`id`, `perm_key`, `label`, `category`, `legacy_column`) VALUES
  (1, 'torrents.view', 'View torrents', 'Torrents', 'view_torrents'),
  (2, 'torrents.edit', 'Edit torrents', 'Torrents', 'edit_torrents'),
  (3, 'torrents.delete', 'Delete torrents', 'Torrents', 'delete_torrents'),
  (4, 'torrents.upload', 'Upload torrents', 'Torrents', 'can_upload'),
  (5, 'torrents.download', 'Download torrents', 'Torrents', 'can_download'),
  (6, 'users.view', 'View users', 'Users', 'view_users'),
  (7, 'users.edit', 'Edit users', 'Users', 'edit_users'),
  (8, 'users.delete', 'Delete users', 'Users', 'delete_users'),
  (9, 'news.view', 'View news', 'News', 'view_news'),
  (10, 'news.edit', 'Edit news', 'News', 'edit_news'),
  (11, 'news.delete', 'Delete news', 'News', 'delete_news'),
  (12, 'news.publish', 'Publish news', 'News', 'publish_news'),
  (13, 'forum.view', 'View forum', 'Forum', 'view_forum'),
  (14, 'forum.edit', 'Edit forum', 'Forum', 'edit_forum'),
  (15, 'forum.delete', 'Delete forum', 'Forum', 'delete_forum'),
  (16, 'blog.view', 'View blogs', 'Blog', 'view_blog'),
  (17, 'blog.edit', 'Edit any blog', 'Blog', 'edit_blog'),
  (18, 'admin.panel', 'Access the admin control panel', 'Staff', 'control_panel'),
  (19, 'admin.full', 'Administrator', 'Staff', 'isadmin'),
  (20, 'mod.panel', 'Access the moderation panel', 'Staff', 'modpanel'),
  (21, 'uploads.control', 'Access uploader control', 'Staff', 'ucontrol'),
  (22, 'staff.page', 'Access the staff page', 'Staff', 'staff_page'),
  (23, 'staff.panel', 'Open the staff panel', 'Staff panel', NULL),
  (24, 'staff.roles.manage', 'Manage roles and their permissions', 'Staff panel', NULL),
  (25, 'staff.users.assign', 'Assign user roles and overrides', 'Staff panel', NULL),
  (26, 'staff.audit.view', 'View the staff audit log', 'Staff panel', NULL),
  (50, 'staff.announcements.manage', 'Manage announcements', 'Staff panel', NULL),
  (51, 'staff.announcements.delete', 'Delete announcements', 'Staff panel', NULL),
  (146, 'staff.config.site', 'Manage site configuration', 'Staff panel', NULL),
  (147, 'staff.config.access', 'Manage accounts and access configuration', 'Staff panel', NULL),
  (148, 'staff.config.torrents', 'Manage torrent and upload configuration', 'Staff panel', NULL),
  (149, 'staff.config.media', 'Manage media and layout configuration', 'Staff panel', NULL),
  (150, 'staff.config.features', 'Manage feature configuration', 'Staff panel', NULL),
  (151, 'staff.config.cache', 'Manage cache and search configuration', 'Staff panel', NULL),
  (152, 'staff.config.email', 'Manage email configuration', 'Staff panel', NULL),
  (193, 'staff.forums.manage', 'Manage forum groups, sections, topics, and access', 'Staff panel', NULL),
  (201, 'staff.config.community', 'Manage community settings', 'Staff panel', NULL),
  (229, 'staff.search.monitor', 'Access: Search monitoring', 'Staff panel', NULL),
  (379, 'userwall.edit', 'User Wall Moderation', 'Moderation Panel', NULL),
  (380, 'comments.edit', 'Comment Moderation', 'Moderation Panel', NULL),
  (469, 'staff.reputation.manage', 'Manage reputation rules and user adjustments', 'Staff panel', NULL),
  (477, 'staff.achievements.manage', 'Manage achievement categories and achievements', 'Staff panel', NULL),
  (544, 'staff.messenger.monitor', 'Access: Messenger monitoring', 'Staff panel', NULL),
  (585, 'staff.torrent-categories.manage', 'Manage torrent categories', 'Staff panel', NULL),
  (663, 'staff.logs.view', 'View application system logs', 'Staff panel', NULL),
  (712, 'staff.pages.manage', 'Edit site pages (about, terms, contact, privacy)', 'Staff panel', NULL),
  (713, 'staff.faq.manage', 'Manage the FAQ', 'Staff panel', NULL),
  (714, 'staff.rules.manage', 'Manage the rules', 'Staff panel', NULL),
  (754, 'gallery', 'Gallery', 'Gallery', NULL),
  (924, 'polls.create', 'Create polls', 'Features', NULL),
  (1036, 'staff.watchlist.manage', 'View and manage the user watch list', 'Staff panel', NULL),
  (1046, 'staff.config.search', 'Manage search service settings', 'Staff panel', NULL),
  (1047, 'staff.search.manage', 'Create, index, rebuild, and purge the search index', 'Staff panel', NULL),
  (1049, 'staff.blocks.manage', 'Manage page blocks', 'Staff panel', NULL),
  (1093, 'staff.gallery.moderate', 'Search and remove user gallery images', 'Staff panel', NULL),
  (1108, 'staff.languages.manage', 'Manage site languages and translation folders', 'Staff panel', NULL),
  (1112, 'staff.users.manage', 'Search and edit user accounts from the staff panel', 'Staff panel', NULL),
  (1218, 'staff.team.manage', 'Manage the public staff listing', 'Staff panel', NULL),
  (1267, 'staff.search.tags', 'Manage search tags block visibility, limits, and chip designs', 'Staff panel', NULL),
  (1268, 'staff.search.insights', 'View search analytics and zero-result insights', 'Staff panel', NULL),
  (1296, 'staff.server.info', 'View server environment and service diagnostics', 'Staff panel', NULL),
  (1482, 'staff.api.manage', 'Review API key requests and manage API keys', 'Staff panel', NULL),
  (2167, 'staff.censor.manage', 'Manage censored words and replacements', 'Staff panel', NULL),
  (3353, 'shoutbox.view', 'View shoutbox messages', 'Community', NULL),
  (3354, 'shoutbox.post', 'Post messages in the shoutbox', 'Community', NULL),
  (3355, 'shoutbox.moderate', 'Delete shouts, mute/unmute users, and purge shoutbox', 'Community', NULL),
  (3356, 'staff.shoutbox.manage', 'Manage shoutbox settings, messages, and muted users', 'Staff panel', NULL),
  (4021, 'mod.panel.control', 'Manage moderation panel alerts and context', 'Staff', NULL);

-- Seed: `role_permissions` (168 rows)
INSERT INTO `role_permissions` (`role_id`, `permission_id`) VALUES
  (1, 1),
  (2, 1),
  (3, 1),
  (4, 1),
  (5, 1),
  (6, 1),
  (7, 1),
  (8, 1),
  (9, 1),
  (5, 2),
  (6, 2),
  (7, 2),
  (6, 3),
  (7, 3),
  (3, 4),
  (4, 4),
  (5, 4),
  (6, 4),
  (7, 4),
  (1, 5),
  (2, 5),
  (3, 5),
  (4, 5),
  (5, 5),
  (6, 5),
  (7, 5),
  (8, 5),
  (1, 6),
  (2, 6),
  (3, 6),
  (4, 6),
  (5, 6),
  (6, 6),
  (7, 6),
  (8, 6),
  (9, 6),
  (6, 7),
  (7, 7),
  (6, 8),
  (7, 8),
  (1, 9),
  (2, 9),
  (3, 9),
  (4, 9),
  (5, 9),
  (6, 9),
  (7, 9),
  (8, 9),
  (9, 9),
  (5, 10),
  (6, 10),
  (7, 10),
  (6, 11),
  (7, 11),
  (7, 12),
  (1, 13),
  (2, 13),
  (3, 13),
  (4, 13),
  (5, 13),
  (6, 13),
  (7, 13),
  (8, 13),
  (9, 13),
  (5, 14),
  (6, 14),
  (7, 14),
  (5, 15),
  (6, 15),
  (7, 15),
  (1, 16),
  (2, 16),
  (3, 16),
  (4, 16),
  (5, 16),
  (6, 16),
  (7, 16),
  (8, 16),
  (9, 16),
  (5, 17),
  (6, 17),
  (7, 17),
  (7, 18),
  (7, 19),
  (5, 20),
  (6, 20),
  (7, 20),
  (5, 21),
  (6, 21),
  (7, 21),
  (4, 22),
  (5, 22),
  (6, 22),
  (7, 22),
  (7, 23),
  (7, 24),
  (7, 25),
  (7, 26),
  (7, 50),
  (7, 51);
INSERT INTO `role_permissions` (`role_id`, `permission_id`) VALUES
  (7, 146),
  (7, 147),
  (7, 148),
  (7, 149),
  (7, 150),
  (7, 151),
  (7, 152),
  (7, 193),
  (7, 201),
  (7, 229),
  (5, 379),
  (6, 379),
  (7, 379),
  (5, 380),
  (6, 380),
  (7, 380),
  (7, 469),
  (7, 477),
  (7, 544),
  (7, 585),
  (7, 663),
  (7, 712),
  (7, 713),
  (7, 714),
  (2, 754),
  (3, 754),
  (4, 754),
  (5, 754),
  (6, 754),
  (7, 754),
  (6, 924),
  (7, 924),
  (7, 1036),
  (7, 1046),
  (7, 1047),
  (7, 1049),
  (7, 1093),
  (7, 1108),
  (7, 1112),
  (7, 1218),
  (7, 1267),
  (7, 1268),
  (7, 1296),
  (7, 1482),
  (7, 2167),
  (1, 3353),
  (2, 3353),
  (3, 3353),
  (4, 3353),
  (5, 3353),
  (6, 3353),
  (7, 3353),
  (8, 3353),
  (9, 3353),
  (1, 3354),
  (2, 3354),
  (3, 3354),
  (4, 3354),
  (5, 3354),
  (6, 3354),
  (7, 3354),
  (8, 3354),
  (9, 3354),
  (5, 3355),
  (6, 3355),
  (7, 3355),
  (7, 3356),
  (7, 4021);

-- Seed: `categories` (38 rows)
INSERT INTO `categories` (`id`, `name`, `sort_index`, `image`, `subcat`, `parent_id`, `imdb`, `icon`) VALUES
  (1, 'Audio', 1, '', 'no', '0', 'no', 'file-earmark-music'),
  (2, 'Video', 2, '', 'no', '0', 'yes', 'camera-video-fill'),
  (3, 'Applications', 3, '', 'no', '0', 'no', 'app'),
  (4, 'Games', 4, '', 'no', '0', 'no', 'controller'),
  (6, 'Other', 6, '', 'no', '0', 'no', 'file'),
  (7, 'Music', 1, '', 'yes', '1', 'no', 'music-note-beamed'),
  (8, 'Sound Clips', 2, '', 'yes', '1', 'no', 'disc'),
  (9, 'Audio Book', 3, '', 'yes', '1', 'no', 'music-note-list'),
  (10, 'Lossless', 4, '', 'yes', '1', 'no', 'soundwave'),
  (11, 'Other', 5, '', 'yes', '1', 'no', 'cassette'),
  (12, 'Movie', 1, '', 'yes', '2', 'yes', 'film'),
  (13, 'Movie HD', 2, '', 'yes', '2', 'yes', 'badge-hd-fill'),
  (14, 'Movie Clips', 3, '', 'yes', '2', 'yes', 'file-earmark-play-fill'),
  (15, 'Music Video', 4, '', 'yes', '2', 'yes', 'file-play-fill'),
  (16, 'TV Show', 5, '', 'yes', '2', 'yes', 'tv'),
  (17, 'TV Show HD', 6, '', 'yes', '2', 'yes', 'tv-fill'),
  (18, '3D', 7, '', 'yes', '2', 'yes', 'badge-3d-fill'),
  (19, 'Other', 8, '', 'yes', '2', 'yes', 'record-btn'),
  (20, 'Windows', 1, '', 'yes', '3', 'no', 'windows'),
  (21, 'Mac', 2, '', 'yes', '3', 'no', 'apple'),
  (22, 'UNIX', 3, '', 'yes', '3', 'no', 'tux'),
  (23, 'Handheld', 4, '', 'yes', '3', 'no', 'joystick'),
  (24, 'IOS / IPad OS', 5, '', 'yes', '3', 'no', 'phone'),
  (25, 'Android', 6, '', 'yes', '3', 'no', 'android'),
  (26, 'Other OS', 7, '', 'yes', '3', 'no', 'stickies'),
  (27, 'PC', 1, '', 'yes', '4', 'no', 'pc'),
  (28, 'Mac', 2, '', 'yes', '4', 'no', 'apple'),
  (29, 'PSx', 3, '', 'yes', '4', 'no', 'playstation'),
  (30, 'Xbox', 4, '', 'yes', '4', 'no', 'xbox'),
  (31, 'Wii', 5, '', 'yes', '4', 'no', 'controller'),
  (32, 'Handheld', 6, '', 'yes', '4', 'no', 'joystick'),
  (33, 'IOS / IPad OS', 7, '', 'yes', '4', 'no', 'phone'),
  (34, 'Android', 8, '', 'yes', '4', 'no', 'android'),
  (35, 'Other', 9, '', 'yes', '4', 'no', 'dice-6'),
  (42, 'E-book', 1, '', 'yes', '6', 'no', 'book'),
  (43, 'Comic', 2, '', 'yes', '6', 'no', 'book-fill'),
  (44, 'Picture', 3, '', 'yes', '6', 'no', 'image'),
  (45, 'Other', 4, '', 'yes', '6', 'no', 'archive');

-- Seed: `countries` (243 rows)
INSERT INTO `countries` (`id`, `name`, `flagpic`, `domain`) VALUES
  (1, 'Sweden', 'se', 'SE'),
  (2, 'United States of America', 'us', 'US'),
  (3, 'American Samoa', 'as', 'AS'),
  (4, 'Finland', 'fi', 'FI'),
  (5, 'Canada', 'ca', 'CA'),
  (6, 'France', 'fr', 'FR'),
  (7, 'Germany', 'de', 'DE'),
  (8, 'China', 'cn', 'CN'),
  (9, 'Italy', 'it', 'IT'),
  (10, 'Denmark', 'dk', 'DK'),
  (11, 'Norway', 'no', 'NO'),
  (12, 'United Kingdom', 'gb', 'GB'),
  (13, 'Ireland', 'ie', 'IE'),
  (14, 'Poland', 'pl', 'PL'),
  (15, 'Netherlands', 'nl', 'NL'),
  (16, 'Belgium', 'be', 'BE'),
  (17, 'Japan', 'jp', 'JP'),
  (18, 'Brazil', 'br', 'BR'),
  (19, 'Argentina', 'ar', 'AR'),
  (20, 'Australia', 'au', 'AU'),
  (21, 'New Zealand', 'nz', 'NZ'),
  (22, 'United Arab Emirates', 'ae', 'AE'),
  (23, 'Spain', 'es', 'ES'),
  (24, 'Portugal', 'pt', 'PT'),
  (25, 'Mexico', 'mx', 'MX'),
  (26, 'Singapore', 'sg', 'SG'),
  (27, 'Anguilla', 'ai', 'AI'),
  (28, 'Armenia', 'am', 'AM'),
  (29, 'South Africa', 'za', 'ZA'),
  (30, 'South Korea', 'kr', 'KR'),
  (31, 'Jamaica', 'jm', 'JM'),
  (32, 'Luxembourg', 'lu', 'LU'),
  (33, 'Hong Kong', 'hk', 'HK'),
  (34, 'Belize', 'bz', 'BZ'),
  (35, 'Algeria', 'dz', 'DZ'),
  (36, 'Angola', 'ao', 'AO'),
  (37, 'Austria', 'at', 'AT'),
  (38, 'Aruba', 'aw', 'AW'),
  (39, 'Samoa', 'ws', 'WS'),
  (40, 'Malaysia', 'my', 'MY'),
  (41, 'Dominican Republic', 'do', 'DO'),
  (42, 'Greece', 'gr', 'GR'),
  (43, 'Guatemala', 'gt', 'GT'),
  (44, 'Israel', 'il', 'IL'),
  (45, 'Pakistan', 'pk', 'PK'),
  (46, 'Czech Republic', 'cz', 'CZ'),
  (47, 'Montenegro', 'me', 'ME'),
  (48, 'Seychelles', 'sc', 'SC'),
  (49, 'Taiwan', 'tw', 'TW'),
  (50, 'Puerto Rico', 'pr', 'PR'),
  (51, 'Chile', 'cl', 'CL'),
  (52, 'Cuba', 'cu', 'CU'),
  (53, 'Congo', 'cg', 'CG'),
  (54, 'Afghanistan', 'af', 'AF'),
  (55, 'Turkey', 'tr', 'TR'),
  (56, 'Uzbekistan', 'uz', 'UZ'),
  (57, 'Switzerland', 'ch', 'CH'),
  (58, 'Kiribati', 'ki', 'KI'),
  (59, 'Philippines', 'ph', 'PH'),
  (60, 'Burkina Faso', 'bf', 'BF'),
  (61, 'Nigeria', 'ng', 'NG'),
  (62, 'Iceland', 'is', 'IS'),
  (63, 'Nauru', 'nr', 'NR'),
  (64, 'Slovenia', 'si', 'SI'),
  (65, 'Albania', 'al', 'AL'),
  (66, 'Turkmenistan', 'tm', 'TM'),
  (67, 'Bosnia and Herzegovina', 'ba', 'BA'),
  (68, 'Andorra', 'ad', 'AD'),
  (69, 'Lithuania', 'lt', 'LT'),
  (70, 'India', 'in', 'IN'),
  (72, 'Ukraine', 'ua', 'UA'),
  (73, 'Venezuela', 've', 'VE'),
  (74, 'Hungary', 'hu', 'HU'),
  (75, 'Romania', 'ro', 'RO'),
  (76, 'Vanuatu', 'vu', 'VU'),
  (77, 'Viet Nam', 'vn', 'VN'),
  (78, 'Trinidad & Tobago', 'tt', 'TT'),
  (79, 'Honduras', 'hn', 'HN'),
  (80, 'Kyrgyzstan', 'kg', 'KG'),
  (81, 'Ecuador', 'ec', 'EC'),
  (82, 'Bahamas', 'bs', 'BS'),
  (83, 'Peru', 'pe', 'PE'),
  (84, 'Cambodia', 'kh', 'KH'),
  (85, 'Barbados', 'bb', 'BB'),
  (86, 'Bangladesh', 'bd', 'BD'),
  (87, 'Laos', 'la', 'LA'),
  (88, 'Uruguay', 'uy', 'UY'),
  (89, 'Antigua Barbuda', 'ag', 'AG'),
  (90, 'Paraguay', 'py', 'PY'),
  (91, 'Antarctica', 'aq', 'AQ'),
  (92, 'Russian Federation', 'ru', 'RU'),
  (93, 'Thailand', 'th', 'TH'),
  (94, 'Senegal', 'sn', 'SN'),
  (95, 'Togo', 'tg', 'TG'),
  (96, 'North Korea', 'kp', 'KP'),
  (97, 'Croatia', 'hr', 'HR'),
  (98, 'Estonia', 'ee', 'EE'),
  (99, 'Colombia', 'co', 'CO'),
  (100, 'unknown', 'un', 'AA'),
  (101, 'Serbia', 'rs', 'RS');
INSERT INTO `countries` (`id`, `name`, `flagpic`, `domain`) VALUES
  (102, 'Aland Islands', 'ax', 'AX'),
  (103, 'Azerbaijan', 'az', 'AZ'),
  (104, 'Bulgaria', 'bg', 'BG'),
  (105, 'Bahrain', 'bh', 'BH'),
  (106, 'Burundi', 'bi', 'BI'),
  (107, 'Benin', 'bj', 'BJ'),
  (108, 'Bermuda', 'bm', 'BM'),
  (109, 'Brunei Darussalam', 'bn', 'BN'),
  (110, 'Bolivia', 'bo', 'BO'),
  (111, 'Bhutan', 'bt', 'BT'),
  (112, 'Bouvet Island', 'bv', 'BV'),
  (113, 'Botswana', 'bw', 'BW'),
  (114, 'Belarus', 'by', 'BY'),
  (115, 'Cocos (Keeling) Islands', 'cc', 'CC'),
  (116, 'Congo, the Democratic Republic of the', 'cd', 'CD'),
  (117, 'Central African Republic', 'cf', 'CF'),
  (118, 'Ivory Coast', 'ci', 'CI'),
  (119, 'Cook Islands', 'ck', 'CK'),
  (120, 'Cameroon', 'cm', 'CM'),
  (121, 'Costa Rica', 'cr', 'CR'),
  (122, 'Cape Verde', 'cv', 'CV'),
  (123, 'Christmas Island', 'cx', 'CX'),
  (124, 'Cyprus', 'cy', 'CY'),
  (125, 'Djibouti', 'dj', 'DJ'),
  (126, 'Dominica', 'dm', 'DM'),
  (127, 'Egypt', 'eg', 'EG'),
  (128, 'Western Sahara', 'eh', 'EH'),
  (129, 'Eritrea', 'er', 'ER'),
  (130, 'Ethiopia', 'et', 'ET'),
  (131, 'Fiji', 'fj', 'FJ'),
  (132, 'Falkland Islands (Malvinas)', 'fk', 'FK'),
  (133, 'Federated States of Micronesia', 'fm', 'FM'),
  (134, 'Faroe Islands', 'fo', 'FO'),
  (135, 'Gabon', 'ga', 'GA'),
  (136, 'Grenada', 'gd', 'GD'),
  (137, 'Georgia', 'ge', 'GE'),
  (138, 'French Guiana', 'gf', 'GF'),
  (139, 'Guernsey', 'gg', 'GG'),
  (140, 'Ghana', 'gh', 'GH'),
  (141, 'Gibraltar', 'gi', 'GI'),
  (142, 'Greenland', 'gl', 'GL'),
  (143, 'Gambia', 'gm', 'GM'),
  (144, 'Guinea', 'gn', 'GN'),
  (145, 'Guadeloupe', 'gp', 'GP'),
  (146, 'Equatorial Guinea', 'gq', 'GQ'),
  (147, 'South Georgia and the South Sandwich Islands', 'gs', 'GS'),
  (148, 'Guam', 'gu', 'GU'),
  (149, 'Guinea-Bissau', 'gw', 'GW'),
  (150, 'Guyana', 'gy', 'GY'),
  (151, 'Heard Island and McDonald Islands', 'hm', 'HM'),
  (152, 'Haiti', 'ht', 'HT'),
  (153, 'Indonesia', 'id', 'ID'),
  (154, 'Isle of Man', 'im', 'IM'),
  (155, 'British Indian Ocean Territory', 'io', 'IO'),
  (156, 'Jersey', 'je', 'JE'),
  (157, 'Jordan', 'jo', 'JO'),
  (158, 'Kenya', 'ke', 'KE'),
  (159, 'Comoros', 'km', 'KM'),
  (160, 'Saint Kitts and Nevis', 'kn', 'KN'),
  (161, 'Kuwait', 'kw', 'KW'),
  (162, 'Cayman Islands', 'ky', 'KY'),
  (163, 'Kazahstan', 'kz', 'KZ'),
  (164, 'Lebanon', 'lb', 'LB'),
  (165, 'Saint Lucia', 'lc', 'LC'),
  (166, 'Liechtenstein', 'li', 'LI'),
  (167, 'Sri Lanka', 'lk', 'LK'),
  (168, 'Liberia', 'lr', 'LR'),
  (169, 'Lesotho', 'ls', 'LS'),
  (170, 'Latvia', 'lv', 'LV'),
  (171, 'Libyan Arab Jamahiriya', 'ly', 'LY'),
  (172, 'Morocco', 'ma', 'MA'),
  (173, 'Monaco', 'mc', 'MC'),
  (174, 'Republic of Moldova', 'md', 'MD'),
  (175, 'Madagascar', 'mg', 'MG'),
  (176, 'Marshall Islands', 'mh', 'MH'),
  (177, 'North Macedonia', 'mk', 'MK'),
  (178, 'Mali', 'ml', 'ML'),
  (179, 'Myanmar', 'mm', 'MM'),
  (180, 'Mongolia', 'mn', 'MN'),
  (181, 'Macao', 'mo', 'MO'),
  (182, 'Northern Mariana Islands', 'mp', 'MP'),
  (183, 'Martinique', 'mq', 'MQ'),
  (184, 'Mauritania', 'mr', 'MR'),
  (185, 'Montserrat', 'ms', 'MS'),
  (186, 'Malta', 'mt', 'MT'),
  (187, 'Mauritius', 'mu', 'MU'),
  (188, 'Maldives', 'mv', 'MV'),
  (189, 'Malawi', 'mw', 'MW'),
  (190, 'Mozambique', 'mz', 'MZ'),
  (191, 'Namibia', 'na', 'NA'),
  (192, 'New Caledonia', 'nc', 'NC'),
  (193, 'Niger', 'ne', 'NE'),
  (194, 'Norfolk Island', 'nf', 'NF'),
  (195, 'Nicaragua', 'ni', 'NI'),
  (196, 'Nepal', 'np', 'NP'),
  (197, 'Niue', 'nu', 'NU'),
  (198, 'Oman', 'om', 'OM'),
  (199, 'Panama', 'pa', 'PA'),
  (200, 'French Polynesia', 'pf', 'PF'),
  (201, 'Papua New Guinea', 'pg', 'PG');
INSERT INTO `countries` (`id`, `name`, `flagpic`, `domain`) VALUES
  (202, 'Saint Pierre and Miquelon', 'pm', 'PM'),
  (203, 'Pitcairn', 'pn', 'PN'),
  (204, 'Palestinian Territory, Occupied', 'ps', 'PS'),
  (205, 'Palau', 'pw', 'PW'),
  (206, 'Qatar', 'qa', 'QA'),
  (207, 'Reunion', 're', 'RE'),
  (208, 'Rwanda', 'rw', 'RW'),
  (209, 'Saudi Arabia', 'sa', 'SA'),
  (210, 'Solomon Islands', 'sb', 'SB'),
  (211, 'Sudan', 'sd', 'SD'),
  (212, 'Saint Helena', 'sh', 'SH'),
  (213, 'Svalbard and Jan Mayen', 'sj', 'SJ'),
  (214, 'Slovakia', 'sk', 'SK'),
  (215, 'Sierra Leone', 'sl', 'SL'),
  (216, 'San Marino', 'sm', 'SM'),
  (217, 'Somalia', 'so', 'SO'),
  (218, 'Suriname', 'sr', 'SR'),
  (219, 'Sao Tome and Principe', 'st', 'ST'),
  (220, 'El Salvador', 'sv', 'SV'),
  (221, 'Syrian Arab Republic', 'sy', 'SY'),
  (222, 'Swaziland', 'sz', 'SZ'),
  (223, 'Turks and Caicos Islands', 'tc', 'TC'),
  (224, 'Chad', 'td', 'TD'),
  (225, 'French Southern Territories', 'tf', 'TF'),
  (226, 'Tajikistan', 'tj', 'TJ'),
  (227, 'Tokelau', 'tk', 'TK'),
  (228, 'Timor-Leste', 'tl', 'TL'),
  (229, 'Tunisia', 'tn', 'TN'),
  (230, 'Tonga', 'to', 'TO'),
  (231, 'Tuvalu', 'tv', 'TV'),
  (232, 'Tanzania, United Republic of', 'tz', 'TZ'),
  (233, 'Uganda', 'ug', 'UG'),
  (234, 'United States Minor Outlying Islands', 'um', 'UM'),
  (235, 'Holy See (Vatican City State)', 'va', 'VA'),
  (236, 'Saint Vincent and the Grenadines', 'vc', 'VC'),
  (237, 'Virgin Islands, British', 'vg', 'VG'),
  (238, 'Wallis and Futuna', 'wf', 'WF'),
  (239, 'Yemen', 'ye', 'YE'),
  (240, 'Mayotte', 'yt', 'YT'),
  (241, 'Zambia', 'zm', 'ZM'),
  (242, 'Zimbabwe', 'zw', 'ZW'),
  (243, 'Iraq', 'iq', 'IQ'),
  (244, 'Iran', 'ir', 'IR');

-- Seed: `languages` (9 rows)
INSERT INTO `languages` (`id`, `uri`, `name`, `locale`) VALUES
  (1, 'english.php', 'English', 'en'),
  (2, 'assets/lang/es', 'Español', 'es'),
  (3, 'assets/lang/fr', 'Français', 'fr'),
  (4, 'assets/lang/de', 'Deutsch', 'de'),
  (5, 'assets/lang/ar', 'العربية', 'ar'),
  (6, 'assets/lang/pt', 'Português', 'pt'),
  (7, 'assets/lang/ru', 'Русский', 'ru'),
  (8, 'assets/lang/zh', '中文', 'zh'),
  (9, 'assets/lang/ja', '日本語', 'ja');

-- Seed: `blocks` (18 rows)
INSERT INTO `blocks` (`id`, `named`, `name`, `position`, `description`, `enabled`, `collapsible`, `home_only`, `roles`, `sort`) VALUES
  (3, 'Main Navigation', 'navigate', 'right', 'Description here...', 0, 1, 0, NULL, 6),
  (6, 'latestuploads', 'latestuploads', 'right', 'Description here...', 0, 1, 0, NULL, 0),
  (9, 'usersonline', 'usersonline', 'middle_bottom', 'Description here...', 1, 1, 0, NULL, 1),
  (10, 'Main Category', 'maincats', 'right', 'Description here...', 0, 1, 0, NULL, 4),
  (11, 'simplesearch', 'simplesearch', 'right', 'Description here...', 0, 1, 0, NULL, 1),
  (14, 'mostactivetorrents', 'mostactivetorrents', 'left', 'Description here...', 0, 1, 0, NULL, 0),
  (16, 'newestmember', 'newestmember', 'left', 'Description here...', 0, 1, 0, NULL, 0),
  (17, 'polls', 'polls', 'right', 'Description here...', 0, 1, 0, NULL, 0),
  (18, 'seedwanted', 'seedwanted', 'left', 'Description here...', 0, 1, 0, NULL, 0),
  (20, 'Powered By', 'poweredby', 'right', 'Description here...', 0, 1, 0, NULL, 0),
  (21, '', 'latestnews', 'right', '', 1, 1, 0, NULL, 0),
  (22, '', 'newtopics', 'right', '', 1, 1, 0, NULL, 1),
  (23, '', 'latestblogs', 'right', '', 1, 1, 0, NULL, 2),
  (24, '', 'disclaimer', 'middle_bottom', '', 1, 0, 1, NULL, 0),
  (25, '', 'news', 'middle_top', '', 1, 0, 1, NULL, 2),
  (26, '', 'searchtags', 'middle_top', '', 1, 1, 1, NULL, 1),
  (27, 'Top Torrents by Category', 'categorytoptorrents', 'middle_top', 'Top seeded torrents per category with RSS and Atom feeds', 1, 0, 1, NULL, 3),
  (28, '', 'shoutbox', 'middle_top', '', 1, 1, 1, NULL, 1),
  (29, 'Following Feed', 'followingfeed', 'middle_top', 'Latest posts, uploads, and threads from users you follow', 1, 1, 1, NULL, 4);

-- Seed: `achievement_categories` (5 rows)
INSERT INTO `achievement_categories` (`id`, `category_key`, `name`, `sort_order`, `enabled`, `reputation_points`, `style_class`) VALUES
  (1, 'special', 'Special', 10, 1, 75, 'special'),
  (3, 'gold', 'Gold', 30, 1, 50, 'gold'),
  (4, 'silver', 'Silver', 40, 1, 25, 'silver'),
  (5, 'bronze', 'Bronze', 50, 1, 10, 'bronze'),
  (6, 'common', 'Common', 60, 1, 5, 'common');

-- Seed: `achievement_task_types` (22 rows)
INSERT INTO `achievement_task_types` (`id`, `type_key`, `name`, `description`, `unit`, `tracking_mode`, `placeholder`, `enabled`, `created_at`, `updated_at`) VALUES
  (1, 'torrent_uploads', 'Upload Torrents', 'Calculates torrents published by the user.', 'torrents', 'builtin', '100', 1, '2026-10-13 12:15:37', '2026-10-13 12:15:37'),
  (2, 'post_likes', 'Likes Received on a Single Post/Comment', 'Peak likes received on any single comment or wall post.', 'likes', 'builtin', '1000', 1, '2026-10-13 12:15:37', '2026-10-13 12:15:37'),
  (3, 'special_date_login', 'Login / Visit on Special Date (MM-DD)', 'Logs in or visits the site on a specific date like 12-25.', 'date (MM-DD)', 'date', '12-25', 1, '2026-10-13 12:15:37', '2026-10-13 12:15:37'),
  (4, 'comment_count', 'Post Comments', 'Total comments posted by the user.', 'comments', 'builtin', '50', 1, '2026-10-13 12:15:37', '2026-10-13 12:15:37'),
  (5, 'forum_topics', 'Create Forum Topics', 'Total forum topics started by the user.', 'topics', 'builtin', '10', 1, '2026-10-13 12:15:37', '2026-10-13 12:15:37'),
  (6, 'forum_replies', 'Post Forum Replies', 'Total forum replies posted by the user.', 'replies', 'builtin', '25', 1, '2026-10-13 12:15:37', '2026-10-13 12:15:37'),
  (7, 'reputation_points', 'Reach Reputation Points', 'User reputation points score.', 'points', 'builtin', '500', 1, '2026-10-13 12:15:37', '2026-10-13 12:15:37'),
  (8, 'custom_counter', 'Custom Module Counter', 'Tracked counter updated by custom or future modules.', 'times', 'counter', '10', 1, '2026-10-13 12:15:37', '2026-10-13 12:15:37'),
  (17, 'up_voter', 'Up Voter', 'Up votes performed by a user', 'up_voter', 'counter', '1', 1, '2026-10-13 15:04:24', '2026-10-13 15:04:24'),
  (18, 'down_voter', 'Down Voter', 'Down Votes done by a user', 'down_voter', 'counter', '1', 1, '2026-10-13 15:07:08', '2026-10-13 15:07:08'),
  (19, 'up_votes_earned', 'Up Votes Earned', 'if a user gets up votes from another user on his post/comment.', 'up_vote_earned', 'counter', '1', 1, '2026-10-17 20:17:50', '2026-10-17 20:23:29'),
  (20, 'down_votes_earned', 'Down Votes Earned', 'if a user gets down votes from another user on his post/comment.', 'down_vote_earned', 'counter', '1', 1, '2026-10-17 20:20:11', '2026-10-17 20:23:07'),
  (21, 'torrent_downloads', 'Download Torrents', 'Torrent files downloaded by the user.', 'downloads', 'builtin', '100', 1, '2026-12-03 03:34:31', '2026-12-03 03:34:31'),
  (22, 'blog_posts', 'Publish Blog Posts', 'Blog posts published by the user.', 'posts', 'builtin', '10', 1, '2026-12-03 03:34:31', '2026-12-03 03:34:31'),
  (23, 'upvotes_received', 'Receive Upvotes', 'Total upvotes received on comments and wall posts.', 'upvotes', 'builtin', '100', 1, '2026-12-03 03:34:31', '2026-12-03 03:34:31'),
  (24, 'downvotes_received', 'Receive Downvotes', 'Total downvotes received on comments and wall posts.', 'downvotes', 'builtin', '50', 1, '2026-12-03 03:34:31', '2026-12-03 03:34:31'),
  (25, 'upvotes_given', 'Give Upvotes', 'Upvotes given to other users\' comments and wall posts.', 'upvotes', 'builtin', '100', 1, '2026-12-03 03:34:31', '2026-12-03 03:34:31'),
  (26, 'downvotes_given', 'Give Downvotes', 'Downvotes given to other users\' comments and wall posts.', 'downvotes', 'builtin', '50', 1, '2026-12-03 03:34:31', '2026-12-03 03:34:31'),
  (27, 'forum_upvotes_received', 'Receive Forum Upvotes', 'Upvotes received on forum topics and replies.', 'upvotes', 'builtin', '100', 1, '2026-12-03 03:34:31', '2026-12-03 03:34:31'),
  (28, 'forum_downvotes_received', 'Receive Forum Downvotes', 'Downvotes received on forum topics and replies.', 'downvotes', 'builtin', '50', 1, '2026-12-03 03:34:31', '2026-12-03 03:34:31'),
  (29, 'forum_upvotes_given', 'Give Forum Upvotes', 'Upvotes given on forum topics and replies.', 'upvotes', 'builtin', '100', 1, '2026-12-03 03:34:31', '2026-12-03 03:34:31'),
  (30, 'forum_downvotes_given', 'Give Forum Downvotes', 'Downvotes given on forum topics and replies.', 'downvotes', 'builtin', '50', 1, '2026-12-03 03:34:31', '2026-12-03 03:34:31');

-- Seed: `achievement_tasks` (30 rows)
INSERT INTO `achievement_tasks` (`id`, `task_key`, `name`, `description`, `task_type`, `target_value`, `enabled`, `created_at`, `updated_at`) VALUES
  (1, 'uploads_100', 'Upload 100 Torrents', 'Upload at least 100 torrents to the tracker.', 'torrent_uploads', '100', 1, '2026-10-13 11:00:40', '2026-10-13 11:00:40'),
  (2, 'viral_post_1000', '1000 Likes on a Post', 'Receive at least 1000 likes on a comment or post.', 'up_votes_earned', '1000', 0, '2026-10-13 11:00:40', '2026-10-17 20:25:23'),
  (3, 'christmas_login', 'Christmas Day Login', 'Log in or visit the site on Christmas Day (December 25).', 'special_date_login', '12-25', 1, '2026-10-13 11:00:40', '2026-10-13 11:00:40'),
  (4, 'comments_50', 'Post 50 Comments', 'Participate actively with at least 50 comments.', 'comment_count', '50', 1, '2026-10-13 11:00:40', '2026-10-13 11:00:40'),
  (9, 'upload_1', 'Uploader', 'Uploaded first torrent', 'torrent_uploads', '1', 1, '2026-10-13 14:49:12', '2026-10-13 14:49:12'),
  (10, 'comment_1', 'Post one comment', 'Comment for the fisrt time', 'comment_count', '1', 1, '2026-10-14 12:44:27', '2026-10-14 12:44:27'),
  (11, 'vote_1', 'One Up Vote', 'recieved 1 up vote', 'post_likes', '1', 1, '2026-10-14 12:47:06', '2026-10-14 12:47:06'),
  (12, 'comments_10', 'Post 10 Comments', 'Post 10 comments.', 'comment_count', '10', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (13, 'comments_250', 'Post 250 Comments', 'Post 250 comments.', 'comment_count', '250', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (14, 'uploads_5', 'Upload 5 Torrents', 'Upload 5 torrents.', 'torrent_uploads', '5', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (15, 'uploads_25', 'Upload 25 Torrents', 'Upload 25 torrents.', 'torrent_uploads', '25', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (16, 'downloads_10', 'Download 10 Torrents', 'Download 10 torrents.', 'torrent_downloads', '10', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (17, 'downloads_100', 'Download 100 Torrents', 'Download 100 torrents.', 'torrent_downloads', '100', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (18, 'downloads_500', 'Download 500 Torrents', 'Download 500 torrents.', 'torrent_downloads', '500', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (19, 'blog_1', 'Publish 1 Blog Post', 'Publish your first blog post.', 'blog_posts', '1', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (20, 'blog_10', 'Publish 10 Blog Posts', 'Publish 10 blog posts.', 'blog_posts', '10', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (21, 'blog_50', 'Publish 50 Blog Posts', 'Publish 50 blog posts.', 'blog_posts', '50', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (22, 'topics_1', 'Start 1 Forum Topic', 'Start your first forum topic.', 'forum_topics', '1', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (23, 'topics_10', 'Start 10 Forum Topics', 'Start 10 forum topics.', 'forum_topics', '10', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (24, 'topics_50', 'Start 50 Forum Topics', 'Start 50 forum topics.', 'forum_topics', '50', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (25, 'replies_10', 'Post 10 Forum Replies', 'Post 10 forum replies.', 'forum_replies', '10', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (26, 'replies_50', 'Post 50 Forum Replies', 'Post 50 forum replies.', 'forum_replies', '50', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (27, 'replies_250', 'Post 250 Forum Replies', 'Post 250 forum replies.', 'forum_replies', '250', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (28, 'upvotes_10', 'Receive 10 Upvotes', 'Receive 10 upvotes on comments and wall posts.', 'upvotes_received', '10', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (29, 'upvotes_50', 'Receive 50 Upvotes', 'Receive 50 upvotes on comments and wall posts.', 'upvotes_received', '50', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (30, 'upvotes_250', 'Receive 250 Upvotes', 'Receive 250 upvotes on comments and wall posts.', 'upvotes_received', '250', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (31, 'forum_upvotes_10', 'Receive 10 Forum Upvotes', 'Receive 10 upvotes on forum posts.', 'forum_upvotes_received', '10', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (32, 'forum_upvotes_50', 'Receive 50 Forum Upvotes', 'Receive 50 upvotes on forum posts.', 'forum_upvotes_received', '50', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (33, 'forum_upvotes_250', 'Receive 250 Forum Upvotes', 'Receive 250 upvotes on forum posts.', 'forum_upvotes_received', '250', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (34, 'downvotes_25', 'Receive 25 Downvotes', 'Receive 25 downvotes on comments and wall posts.', 'downvotes_received', '25', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53');

-- Seed: `achievements` (28 rows)
INSERT INTO `achievements` (`id`, `category_id`, `task_id`, `name`, `description`, `enabled`, `created_at`, `updated_at`) VALUES
  (2, 6, 9, 'First Upload', 'User has uploaded his first torrent', 1, '2026-10-13 14:51:04', '2026-10-13 14:51:04'),
  (3, 5, 1, 'Releaser', 'Uploaded 100 torrents', 1, '2026-10-14 09:58:34', '2026-10-14 09:58:34'),
  (4, 6, 10, 'First Comment', 'Member has posted his first comment', 1, '2026-10-14 12:45:16', '2026-10-14 12:45:16'),
  (5, 6, 11, 'First Vote', 'Member has recieved his first up vote', 1, '2026-10-14 12:47:55', '2026-10-14 12:47:55'),
  (6, 5, 4, 'Peer', 'Post 50 comments', 1, '2026-10-16 09:41:44', '2026-10-16 09:41:44'),
  (7, 5, 12, 'Chatterbox', 'Post 10 comments.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (8, 3, 13, 'Voice of the Site', 'Post 250 comments.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (9, 5, 14, 'Contributor', 'Upload 5 torrents.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (10, 4, 15, 'Dedicated Uploader', 'Upload 25 torrents.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (11, 5, 16, 'Getting Started', 'Download 10 torrents.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (12, 4, 17, 'Collector', 'Download 100 torrents.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (13, 3, 18, 'Archivist', 'Download 500 torrents.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (14, 5, 19, 'First Post', 'Publish your first blog post.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (15, 4, 20, 'Blogger', 'Publish 10 blog posts.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (16, 3, 21, 'Columnist', 'Publish 50 blog posts.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (17, 5, 22, 'Conversation Starter', 'Start your first forum topic.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (18, 4, 23, 'Discussion Leader', 'Start 10 forum topics.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (19, 3, 24, 'Forum Pillar', 'Start 50 forum topics.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (20, 5, 25, 'Active Member', 'Post 10 forum replies.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (21, 4, 26, 'Forum Regular', 'Post 50 forum replies.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (22, 3, 27, 'Forum Veteran', 'Post 250 forum replies.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (23, 5, 28, 'Appreciated', 'Receive 10 upvotes on comments and wall posts.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (24, 4, 29, 'Well Liked', 'Receive 50 upvotes on comments and wall posts.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (25, 3, 30, 'Crowd Favourite', 'Receive 250 upvotes on comments and wall posts.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (26, 5, 31, 'Helpful Poster', 'Receive 10 upvotes on forum posts.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (27, 4, 32, 'Respected Voice', 'Receive 50 upvotes on forum posts.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (28, 3, 33, 'Community Leader', 'Receive 250 upvotes on forum posts.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53'),
  (29, 6, 34, 'Thick Skinned', 'Receive 25 downvotes on comments and wall posts.', 1, '2026-12-03 05:27:53', '2026-12-03 05:27:53');

SET FOREIGN_KEY_CHECKS = 1;
