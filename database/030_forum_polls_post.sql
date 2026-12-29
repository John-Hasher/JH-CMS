-- Attach each poll to the opening post of one forum topic. Existing poll tags on
-- replies are ignored, leaving only opening-post polls available.
SET @sql = IF(
    EXISTS(
        SELECT 1
          FROM `information_schema`.`COLUMNS`
         WHERE `TABLE_SCHEMA` = DATABASE()
           AND `TABLE_NAME` = 'forum_polls'
           AND `COLUMN_NAME` = 'post_id'
    ),
    'SELECT 1',
    'ALTER TABLE `forum_polls` ADD COLUMN `post_id` INT UNSIGNED NULL DEFAULT NULL AFTER `user_id`'
);
PREPARE `poll_migration_stmt` FROM @sql;
EXECUTE `poll_migration_stmt`;
DEALLOCATE PREPARE `poll_migration_stmt`;

SET @sql = IF(
    EXISTS(
        SELECT 1
          FROM `information_schema`.`STATISTICS`
         WHERE `TABLE_SCHEMA` = DATABASE()
           AND `TABLE_NAME` = 'forum_polls'
           AND `INDEX_NAME` = 'idx_forum_polls_post'
    ),
    'SELECT 1',
    'ALTER TABLE `forum_polls` ADD KEY `idx_forum_polls_post` (`post_id`)'
);
PREPARE `poll_migration_stmt` FROM @sql;
EXECUTE `poll_migration_stmt`;
DEALLOCATE PREPARE `poll_migration_stmt`;

UPDATE `forum_polls` AS polls
  JOIN `forum_posts` AS attached_post
    ON attached_post.`id` = polls.`post_id`
  JOIN `forum_posts` AS earlier_post
    ON earlier_post.`topicid` = attached_post.`topicid`
   AND earlier_post.`id` < attached_post.`id`
   SET polls.`post_id` = NULL
 WHERE earlier_post.`id` IS NOT NULL;

DROP TEMPORARY TABLE IF EXISTS `tmp_forum_poll_post_candidates`;
DROP TEMPORARY TABLE IF EXISTS `tmp_forum_poll_posts`;

CREATE TEMPORARY TABLE `tmp_forum_poll_post_candidates` (
    `poll_id` INT UNSIGNED NOT NULL,
    `post_id` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`poll_id`),
    KEY `idx_tmp_poll_post` (`post_id`)
) ENGINE=InnoDB;

INSERT INTO `tmp_forum_poll_post_candidates` (`poll_id`, `post_id`)
SELECT polls.`id`, MIN(posts.`id`)
  FROM `forum_polls` AS polls
  JOIN `forum_posts` AS posts
    ON (posts.`body` LIKE CONCAT('%[poll=', polls.`id`, ']%')
        OR posts.`body` LIKE CONCAT('%[poll:', polls.`id`, ']%'))
   AND posts.`id` = (
       SELECT MIN(opening_posts.`id`)
         FROM `forum_posts` AS opening_posts
        WHERE opening_posts.`topicid` = posts.`topicid`
   )
   AND NOT EXISTS (
       SELECT 1
         FROM `forum_polls` AS attached_poll
        WHERE attached_poll.`post_id` = posts.`id`
          AND attached_poll.`id` <> polls.`id`
   )
 GROUP BY polls.`id`;

CREATE TEMPORARY TABLE `tmp_forum_poll_posts` (
    `post_id` INT UNSIGNED NOT NULL,
    `poll_id` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`post_id`),
    KEY `idx_tmp_poll_id` (`poll_id`)
) ENGINE=InnoDB;

INSERT INTO `tmp_forum_poll_posts` (`post_id`, `poll_id`)
SELECT `post_id`, MIN(`poll_id`)
  FROM `tmp_forum_poll_post_candidates`
 GROUP BY `post_id`;

UPDATE `forum_polls` AS polls
  JOIN `tmp_forum_poll_posts` AS attached_poll
    ON attached_poll.`poll_id` = polls.`id`
   SET polls.`post_id` = attached_poll.`post_id`;

DROP TEMPORARY TABLE `tmp_forum_poll_posts`;
DROP TEMPORARY TABLE `tmp_forum_poll_post_candidates`;

SET @sql = IF(
    EXISTS(
        SELECT 1
          FROM `information_schema`.`STATISTICS`
         WHERE `TABLE_SCHEMA` = DATABASE()
           AND `TABLE_NAME` = 'forum_polls'
           AND `INDEX_NAME` = 'uq_forum_polls_post'
    ),
    'SELECT 1',
    'ALTER TABLE `forum_polls` ADD UNIQUE KEY `uq_forum_polls_post` (`post_id`)'
);
PREPARE `poll_migration_stmt` FROM @sql;
EXECUTE `poll_migration_stmt`;
DEALLOCATE PREPARE `poll_migration_stmt`;

SET @sql = IF(
    EXISTS(
        SELECT 1
          FROM `information_schema`.`REFERENTIAL_CONSTRAINTS`
         WHERE `CONSTRAINT_SCHEMA` = DATABASE()
           AND `TABLE_NAME` = 'forum_polls'
           AND `CONSTRAINT_NAME` = 'fk_forum_polls_post'
    ),
    'SELECT 1',
    'ALTER TABLE `forum_polls` ADD CONSTRAINT `fk_forum_polls_post` FOREIGN KEY (`post_id`) REFERENCES `forum_posts` (`id`) ON UPDATE CASCADE ON DELETE CASCADE'
);
PREPARE `poll_migration_stmt` FROM @sql;
EXECUTE `poll_migration_stmt`;
DEALLOCATE PREPARE `poll_migration_stmt`;

SET @sql = IF(
    EXISTS(
        SELECT 1
          FROM `information_schema`.`REFERENTIAL_CONSTRAINTS`
         WHERE `CONSTRAINT_SCHEMA` = DATABASE()
           AND `TABLE_NAME` = 'forum_poll_options'
           AND `CONSTRAINT_NAME` = 'fk_forum_poll_options_poll'
    ),
    'SELECT 1',
    'ALTER TABLE `forum_poll_options` ADD CONSTRAINT `fk_forum_poll_options_poll` FOREIGN KEY (`poll_id`) REFERENCES `forum_polls` (`id`) ON UPDATE CASCADE ON DELETE CASCADE'
);
PREPARE `poll_migration_stmt` FROM @sql;
EXECUTE `poll_migration_stmt`;
DEALLOCATE PREPARE `poll_migration_stmt`;

SET @sql = IF(
    EXISTS(
        SELECT 1
          FROM `information_schema`.`REFERENTIAL_CONSTRAINTS`
         WHERE `CONSTRAINT_SCHEMA` = DATABASE()
           AND `TABLE_NAME` = 'forum_poll_votes'
           AND `CONSTRAINT_NAME` = 'fk_forum_poll_votes_poll'
    ),
    'SELECT 1',
    'ALTER TABLE `forum_poll_votes` ADD CONSTRAINT `fk_forum_poll_votes_poll` FOREIGN KEY (`poll_id`) REFERENCES `forum_polls` (`id`) ON UPDATE CASCADE ON DELETE CASCADE'
);
PREPARE `poll_migration_stmt` FROM @sql;
EXECUTE `poll_migration_stmt`;
DEALLOCATE PREPARE `poll_migration_stmt`;

SET @sql = IF(
    EXISTS(
        SELECT 1
          FROM `information_schema`.`REFERENTIAL_CONSTRAINTS`
         WHERE `CONSTRAINT_SCHEMA` = DATABASE()
           AND `TABLE_NAME` = 'forum_poll_votes'
           AND `CONSTRAINT_NAME` = 'fk_forum_poll_votes_option'
    ),
    'SELECT 1',
    'ALTER TABLE `forum_poll_votes` ADD CONSTRAINT `fk_forum_poll_votes_option` FOREIGN KEY (`option_id`) REFERENCES `forum_poll_options` (`id`) ON UPDATE CASCADE ON DELETE CASCADE'
);
PREPARE `poll_migration_stmt` FROM @sql;
EXECUTE `poll_migration_stmt`;
DEALLOCATE PREPARE `poll_migration_stmt`;
