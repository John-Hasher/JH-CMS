-- Performance indexes, composite primary keys, and redundant index cleanup.
-- Idempotent across MySQL 8+ and MariaDB 10+.

SET @old_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,,', ','), ',,', ','));
SET @db = DATABASE();

-- 1. images: unique index on filename for /image/{name}/{type}/ lookups and upload checks
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'images' AND index_name = 'uq_images_filename') = 0,
    'ALTER TABLE `images` ADD UNIQUE INDEX `uq_images_filename` (`filename`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2. forum_topics: forum listing (filter forumid, sort sticky, lastpost)
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'forum_topics' AND index_name = 'idx_forum_topics_forum_sticky_lastpost') = 0,
    'ALTER TABLE `forum_topics` ADD INDEX `idx_forum_topics_forum_sticky_lastpost` (`forumid`, `sticky`, `lastpost`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 3. forum_posts: topic thread pagination (filter topicid, sort id) & drop covered prefix `topicid`
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'forum_posts' AND index_name = 'idx_forum_posts_topic_id') = 0,
    'ALTER TABLE `forum_posts` ADD INDEX `idx_forum_posts_topic_id` (`topicid`, `id`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'forum_posts' AND index_name = 'topicid') > 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'forum_posts' AND index_name = 'idx_forum_posts_topic_id') > 0,
    'ALTER TABLE `forum_posts` DROP INDEX `topicid`',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 4. forum_readposts: real (userid, topicid) index & drop redundant `userid` index on `id`
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'forum_readposts' AND index_name = 'idx_forum_readposts_user_topic') = 0,
    'ALTER TABLE `forum_readposts` ADD INDEX `idx_forum_readposts_user_topic` (`userid`, `topicid`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'forum_readposts' AND index_name = 'userid') > 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'forum_readposts' AND index_name = 'PRIMARY') > 0,
    'ALTER TABLE `forum_readposts` DROP INDEX `userid`',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 5. social: friend & request status lookups from both directions
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'social' AND index_name = 'idx_social_ru_status_rem') = 0,
    'ALTER TABLE `social` ADD INDEX `idx_social_ru_status_rem` (`ru`, `status`, `rem`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'social' AND index_name = 'idx_social_au_status_rem') = 0,
    'ALTER TABLE `social` ADD INDEX `idx_social_au_status_rem` (`au`, `status`, `rem`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 6. cmt_rating: composite PK (user_id, c_id) + secondary index on c_id
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'cmt_rating' AND index_name = 'PRIMARY') = 0,
    'ALTER TABLE `cmt_rating` ADD PRIMARY KEY (`user_id`, `c_id`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'cmt_rating' AND index_name = 'idx_cmt_rating_cid') = 0,
    'ALTER TABLE `cmt_rating` ADD INDEX `idx_cmt_rating_cid` (`c_id`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 7. wall_rating: promote unique (uid, cid) to PRIMARY KEY + secondary index on cid
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'wall_rating' AND index_name = 'PRIMARY') = 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'wall_rating' AND index_name = 'unique_user_comment_vote') > 0,
    'ALTER TABLE `wall_rating` DROP INDEX `unique_user_comment_vote`, ADD PRIMARY KEY (`uid`, `cid`)',
    IF(
        (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'wall_rating' AND index_name = 'PRIMARY') = 0,
        'ALTER TABLE `wall_rating` ADD PRIMARY KEY (`uid`, `cid`)',
        'SELECT 1'
    )
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'wall_rating' AND index_name = 'idx_wall_rating_cid') = 0,
    'ALTER TABLE `wall_rating` ADD INDEX `idx_wall_rating_cid` (`cid`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 8. blog: homepage news, latest blogs, and author blog listings
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'blog' AND index_name = 'idx_blog_status_del_news_pon') = 0,
    'ALTER TABLE `blog` ADD INDEX `idx_blog_status_del_news_pon` (`status`, `del`, `news`, `pon`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'blog' AND index_name = 'idx_blog_pby_status_del_pon') = 0,
    'ALTER TABLE `blog` ADD INDEX `idx_blog_pby_status_del_pon` (`pby`, `status`, `del`, `pon`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 9. pkauth: user passkey lookups
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'pkauth' AND index_name = 'idx_pkauth_userid') = 0,
    'ALTER TABLE `pkauth` ADD INDEX `idx_pkauth_userid` (`userid`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 10. warnings: active warning checks per user
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'warnings' AND index_name = 'idx_warnings_userid_active_expiry') = 0,
    'ALTER TABLE `warnings` ADD INDEX `idx_warnings_userid_active_expiry` (`userid`, `active`, `expiry`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 11. users: email & online activity lookups
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'users' AND index_name = 'idx_users_email') = 0,
    'ALTER TABLE `users` ADD INDEX `idx_users_email` (`email`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'users' AND index_name = 'idx_users_last_access') = 0,
    'ALTER TABLE `users` ADD INDEX `idx_users_last_access` (`last_access`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 12. torrents: browse, category filter, seed/leech blocks, user uploads, and duplicate info_hash cleanup
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'idx_torrents_browse_added') = 0,
    'ALTER TABLE `torrents` ADD INDEX `idx_torrents_browse_added` (`visible`, `banned`, `del`, `added`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'idx_torrents_browse_cat_added') = 0,
    'ALTER TABLE `torrents` ADD INDEX `idx_torrents_browse_cat_added` (`category`, `visible`, `banned`, `del`, `added`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'idx_torrents_browse_seeders') = 0,
    'ALTER TABLE `torrents` ADD INDEX `idx_torrents_browse_seeders` (`visible`, `banned`, `del`, `seeders`, `leechers`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'idx_torrents_owner_del_added') = 0,
    'ALTER TABLE `torrents` ADD INDEX `idx_torrents_owner_del_added` (`owner`, `del`, `added`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'info_hash') > 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'uq_info_hash') > 0,
    'ALTER TABLE `torrents` DROP INDEX `info_hash`',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'category_visible') > 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'idx_torrents_browse_cat_added') > 0,
    'ALTER TABLE `torrents` DROP INDEX `category_visible`',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'owner') > 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'idx_torrents_owner_del_added') > 0,
    'ALTER TABLE `torrents` DROP INDEX `owner`',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'visible') > 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'torrents' AND index_name = 'idx_torrents_browse_added') > 0,
    'ALTER TABLE `torrents` DROP INDEX `visible`',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 13. blocks: cover position + enabled + sort and drop superseded (position, enabled)
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'blocks' AND index_name = 'idx_blocks_pos_enabled_sort') = 0,
    'ALTER TABLE `blocks` ADD INDEX `idx_blocks_pos_enabled_sort` (`position`, `enabled`, `sort`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'blocks' AND index_name = 'position_enabled') > 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'blocks' AND index_name = 'idx_blocks_pos_enabled_sort') > 0,
    'ALTER TABLE `blocks` DROP INDEX `position_enabled`',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 14. Drop remaining redundant single-column/prefix indexes covered by composites/uniques
SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'comments' AND index_name = 'torrent') > 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'comments' AND index_name = 'idx_comments_torrent_list') > 0,
    'ALTER TABLE `comments` DROP INDEX `torrent`',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'messages' AND index_name = 'receiver') > 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'messages' AND index_name = 'idx_messages_recv_unread_rdel') > 0,
    'ALTER TABLE `messages` DROP INDEX `receiver`',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'forum_polls' AND index_name = 'idx_forum_polls_post') > 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'forum_polls' AND index_name = 'uq_forum_polls_post') > 0,
    'ALTER TABLE `forum_polls` DROP INDEX `idx_forum_polls_post`',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'user_task_progress' AND index_name = 'idx_task_progress_user') > 0
    AND (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'user_task_progress' AND index_name = 'uq_user_task_progress') > 0,
    'ALTER TABLE `user_task_progress` DROP INDEX `idx_task_progress_user`',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET SESSION sql_mode = @old_sql_mode;
