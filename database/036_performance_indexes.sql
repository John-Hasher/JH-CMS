-- Composite indexes for hot queries (messages, comments, userwall, reports).
-- Idempotent across MySQL 8+ and MariaDB 10+.

SET @old_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,,', ','), ',,', ','));
SET @db = DATABASE();

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'messages' AND index_name = 'idx_messages_recv_unread_rdel') = 0,
    'ALTER TABLE `messages` ADD INDEX `idx_messages_recv_unread_rdel` (`receiver`, `unread`, `rdel`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'messages' AND index_name = 'idx_messages_sender_sdel_added') = 0,
    'ALTER TABLE `messages` ADD INDEX `idx_messages_sender_sdel_added` (`sender`, `sdel`, `added`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'comments' AND index_name = 'idx_comments_torrent_list') = 0,
    'ALTER TABLE `comments` ADD INDEX `idx_comments_torrent_list` (`torrent`, `pid`, `rem`, `added`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'comments' AND index_name = 'idx_comments_blog_list') = 0,
    'ALTER TABLE `comments` ADD INDEX `idx_comments_blog_list` (`blog`, `pid`, `rem`, `added`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'userwall' AND index_name = 'idx_userwall_user_list') = 0,
    'ALTER TABLE `userwall` ADD INDEX `idx_userwall_user_list` (`user`, `pid`, `rem`, `added`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = @db AND table_name = 'reports' AND index_name = 'idx_reports_type_open_target') = 0,
    'ALTER TABLE `reports` ADD INDEX `idx_reports_type_open_target` (`type`, `dealtwith`, `votedfor`, `addedon`)',
    'SELECT 1'
);
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET SESSION sql_mode = @old_sql_mode;
