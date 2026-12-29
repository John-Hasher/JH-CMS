CREATE TABLE IF NOT EXISTS `forum_groups` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(60) NOT NULL,
    `description` VARCHAR(200) DEFAULT NULL,
    `minclassread` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `minclasswrite` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `guest_read` ENUM('yes', 'no') NOT NULL DEFAULT 'yes',
    `sort` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `source_category` TINYINT NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_forum_group_source_category` (`source_category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `forum_groups` (`name`, `minclassread`, `minclasswrite`, `guest_read`, `sort`, `source_category`)
SELECT CONCAT('Category ', categories.`category`), 1, 1, 'yes', GREATEST(categories.`category`, 0), categories.`category`
  FROM (SELECT DISTINCT `category` FROM `forum_forums`) AS categories
 WHERE NOT EXISTS (
       SELECT 1 FROM `forum_groups` AS existing
        WHERE existing.`source_category` = categories.`category`
   );

INSERT INTO `forum_groups` (`name`, `minclassread`, `minclasswrite`, `guest_read`, `sort`)
SELECT 'General', 1, 1, 'yes', 0
 WHERE NOT EXISTS (SELECT 1 FROM `forum_groups`);

ALTER TABLE `forum_forums`
    ADD COLUMN `group_id` INT UNSIGNED NULL AFTER `id`,
    ADD COLUMN `slug` VARCHAR(100) NULL DEFAULT NULL AFTER `name`;

UPDATE `forum_forums` AS forums
  JOIN `forum_groups` AS groups_by_category
    ON groups_by_category.`source_category` = forums.`category`
   SET forums.`group_id` = groups_by_category.`id`;

UPDATE `forum_forums`
   SET `group_id` = (SELECT `id` FROM `forum_groups` ORDER BY `id` LIMIT 1)
 WHERE `group_id` IS NULL;

ALTER TABLE `forum_forums`
  MODIFY COLUMN `group_id` INT UNSIGNED NOT NULL DEFAULT 1,
    ADD UNIQUE KEY `uq_forum_forum_slug` (`slug`),
    ADD KEY `idx_forum_group_sort` (`group_id`, `sort`),
    ADD CONSTRAINT `fk_forum_forums_group`
        FOREIGN KEY (`group_id`) REFERENCES `forum_groups` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT;

ALTER TABLE `forum_topics`
    ADD COLUMN `minclassread` TINYINT UNSIGNED NULL DEFAULT NULL AFTER `forumid`,
    ADD COLUMN `minclasswrite` TINYINT UNSIGNED NULL DEFAULT NULL AFTER `minclassread`,
    ADD COLUMN `guest_read` ENUM('inherit', 'yes', 'no') NOT NULL DEFAULT 'inherit' AFTER `minclasswrite`;

INSERT IGNORE INTO `permissions` (`perm_key`, `label`, `category`, `legacy_column`)
VALUES ('staff.forums.manage', 'Manage forum groups, sections, topics, and access', 'Staff panel', NULL);

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
SELECT existing_grants.`role_id`, forum_permission.`id`
  FROM `role_permissions` AS existing_grants
  JOIN `permissions` AS manager_permission
    ON manager_permission.`id` = existing_grants.`permission_id`
   AND manager_permission.`perm_key` = 'staff.roles.manage'
 CROSS JOIN `permissions` AS forum_permission
 WHERE forum_permission.`perm_key` = 'staff.forums.manage';

INSERT IGNORE INTO `user_permissions` (`user_id`, `permission_id`, `allowed`)
SELECT existing_overrides.`user_id`, forum_permission.`id`, existing_overrides.`allowed`
  FROM `user_permissions` AS existing_overrides
  JOIN `permissions` AS manager_permission
    ON manager_permission.`id` = existing_overrides.`permission_id`
   AND manager_permission.`perm_key` = 'staff.roles.manage'
 CROSS JOIN `permissions` AS forum_permission
 WHERE forum_permission.`perm_key` = 'staff.forums.manage';