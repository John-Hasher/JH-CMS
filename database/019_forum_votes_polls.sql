-- Up/down votes on forum topics and replies (the opening post is the topic).
CREATE TABLE IF NOT EXISTS `forum_post_votes` (
    `post_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `stat` TINYINT NOT NULL,
    `voted_at` DATETIME NOT NULL,
    PRIMARY KEY (`post_id`, `user_id`),
    KEY `idx_forum_post_votes_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Polls are created and voted on from /polls/. Migration 030 ties each poll to a forum post.
CREATE TABLE IF NOT EXISTS `forum_polls` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `question` VARCHAR(200) NOT NULL,
    `multiple` TINYINT(1) NOT NULL DEFAULT 0,
    `closes_at` DATETIME DEFAULT NULL,
    `closed` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_polls_created` (`created_at`),
    KEY `idx_polls_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forum_poll_options` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `poll_id` INT UNSIGNED NOT NULL,
    `label` VARCHAR(120) NOT NULL,
    `sort` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_poll_options_poll` (`poll_id`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forum_poll_votes` (
    `poll_id` INT UNSIGNED NOT NULL,
    `option_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `voted_at` DATETIME NOT NULL,
    PRIMARY KEY (`poll_id`, `option_id`, `user_id`),
    KEY `idx_poll_votes_user` (`poll_id`, `user_id`),
    KEY `idx_poll_votes_option` (`option_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who may create polls. Everyone logged in may vote.
INSERT IGNORE INTO `permissions` (`perm_key`, `label`, `category`, `legacy_column`)
VALUES ('polls.create', 'Create polls', 'Features', NULL);

-- Start with the roles and users that already manage forums.
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT existing_grants.`role_id`, poll_permission.`id`
  FROM `role_permissions` AS existing_grants
  JOIN `permissions` AS manager_permission
    ON manager_permission.`id` = existing_grants.`permission_id`
   AND manager_permission.`perm_key` = 'staff.forums.manage'
  CROSS JOIN `permissions` AS poll_permission
 WHERE poll_permission.`perm_key` = 'polls.create';

INSERT IGNORE INTO `user_permissions` (`user_id`, `permission_id`, `allowed`)
SELECT existing_overrides.`user_id`, poll_permission.`id`, existing_overrides.`allowed`
  FROM `user_permissions` AS existing_overrides
  JOIN `permissions` AS manager_permission
    ON manager_permission.`id` = existing_overrides.`permission_id`
   AND manager_permission.`perm_key` = 'staff.forums.manage'
  CROSS JOIN `permissions` AS poll_permission
 WHERE poll_permission.`perm_key` = 'polls.create';
