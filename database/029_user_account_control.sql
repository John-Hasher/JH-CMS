-- Account control: bans (reason + duration), soft delete, and the user watch list.
ALTER TABLE `users`
  ADD COLUMN `banned` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN `ban_reason` varchar(500) NULL DEFAULT NULL,
  ADD COLUMN `ban_until` datetime NULL DEFAULT NULL,
  ADD COLUMN `deleted` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN `deleted_at` datetime NULL DEFAULT NULL,
  ADD COLUMN `delete_reason` varchar(500) NULL DEFAULT NULL;

-- Ban history. ban_until NULL = permanent.
CREATE TABLE IF NOT EXISTS `user_bans` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `reason` varchar(500) NOT NULL,
  `banned_by` int unsigned NOT NULL,
  `created_at` datetime NOT NULL,
  `ban_until` datetime NULL DEFAULT NULL,
  `lifted_at` datetime NULL DEFAULT NULL,
  `lifted_by` int unsigned NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `user_watch` (
  `user_id` int unsigned NOT NULL,
  `added_by` int unsigned NOT NULL,
  `reason` varchar(500) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Every request made by a watched user.
CREATE TABLE IF NOT EXISTS `user_watch_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `method` varchar(8) NOT NULL,
  `path` varchar(500) NOT NULL,
  `fields` varchar(500) NULL DEFAULT NULL,
  `ip` varchar(45) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `user_created` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
