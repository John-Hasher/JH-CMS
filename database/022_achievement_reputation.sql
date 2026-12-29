-- Reputation rewards for achievements + default count-based achievements.
-- Safe to re-run.

-- 1. Reputation reward per achievement category (granted once per earned achievement).
SET @has_reward := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'achievement_categories' AND COLUMN_NAME = 'reputation_points');

SET @sql := IF(@has_reward = 0,
    'ALTER TABLE `achievement_categories` ADD COLUMN `reputation_points` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `enabled`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Default rewards, only applied the first time the column is created.
SET @sql := IF(@has_reward = 0,
    'UPDATE `achievement_categories` SET `reputation_points` = CASE `category_key`
        WHEN ''special'' THEN 75 WHEN ''diamond'' THEN 100 WHEN ''gold'' THEN 50
        WHEN ''silver'' THEN 25 WHEN ''bronze'' THEN 10 WHEN ''common'' THEN 5 ELSE 0 END',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Default achievements for the activity counters (comments, uploads, downloads, blog posts,
--    forum topics/replies, upvotes and downvotes received).
DROP TEMPORARY TABLE IF EXISTS `tmp_achievement_seed`;
CREATE TEMPORARY TABLE `tmp_achievement_seed` (
    `task_key` VARCHAR(48) NOT NULL,
    `task_name` VARCHAR(80) NOT NULL,
    `task_type` VARCHAR(32) NOT NULL,
    `target_value` VARCHAR(64) NOT NULL,
    `category_key` VARCHAR(32) NOT NULL,
    `name` VARCHAR(80) NOT NULL,
    `description` VARCHAR(500) NOT NULL
) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `tmp_achievement_seed` VALUES
    ('comments_10',   'Post 10 Comments',   'comment_count',  '10',  'bronze', 'Chatterbox',         'Post 10 comments.'),
    ('comments_50',   'Post 50 Comments',   'comment_count',  '50',  'silver', 'Regular Commenter',  'Post 50 comments.'),
    ('comments_250',  'Post 250 Comments',  'comment_count',  '250', 'gold',   'Voice of the Site',  'Post 250 comments.'),
    ('uploads_5',     'Upload 5 Torrents',  'torrent_uploads','5',   'bronze', 'Contributor',        'Upload 5 torrents.'),
    ('uploads_25',    'Upload 25 Torrents', 'torrent_uploads','25',  'silver', 'Dedicated Uploader', 'Upload 25 torrents.'),
    ('uploads_100',   'Upload 100 Torrents','torrent_uploads','100', 'gold',   'Power Uploader',     'Upload 100 torrents.'),
    ('downloads_10',  'Download 10 Torrents',  'torrent_downloads','10',  'bronze', 'Getting Started', 'Download 10 torrents.'),
    ('downloads_100', 'Download 100 Torrents', 'torrent_downloads','100', 'silver', 'Collector',       'Download 100 torrents.'),
    ('downloads_500', 'Download 500 Torrents', 'torrent_downloads','500', 'gold',   'Archivist',       'Download 500 torrents.'),
    ('blog_1',        'Publish 1 Blog Post',   'blog_posts','1',  'bronze', 'First Post',  'Publish your first blog post.'),
    ('blog_10',       'Publish 10 Blog Posts', 'blog_posts','10', 'silver', 'Blogger',     'Publish 10 blog posts.'),
    ('blog_50',       'Publish 50 Blog Posts', 'blog_posts','50', 'gold',   'Columnist',   'Publish 50 blog posts.'),
    ('topics_1',      'Start 1 Forum Topic',   'forum_topics','1',  'bronze', 'Conversation Starter', 'Start your first forum topic.'),
    ('topics_10',     'Start 10 Forum Topics', 'forum_topics','10', 'silver', 'Discussion Leader',    'Start 10 forum topics.'),
    ('topics_50',     'Start 50 Forum Topics', 'forum_topics','50', 'gold',   'Forum Pillar',         'Start 50 forum topics.'),
    ('replies_10',    'Post 10 Forum Replies',  'forum_replies','10',  'bronze', 'Active Member',   'Post 10 forum replies.'),
    ('replies_50',    'Post 50 Forum Replies',  'forum_replies','50',  'silver', 'Forum Regular',   'Post 50 forum replies.'),
    ('replies_250',   'Post 250 Forum Replies', 'forum_replies','250', 'gold',   'Forum Veteran',   'Post 250 forum replies.'),
    ('upvotes_10',    'Receive 10 Upvotes',  'upvotes_received','10',  'bronze', 'Appreciated',     'Receive 10 upvotes on comments and wall posts.'),
    ('upvotes_50',    'Receive 50 Upvotes',  'upvotes_received','50',  'silver', 'Well Liked',      'Receive 50 upvotes on comments and wall posts.'),
    ('upvotes_250',   'Receive 250 Upvotes', 'upvotes_received','250', 'gold',   'Crowd Favourite', 'Receive 250 upvotes on comments and wall posts.'),
    ('forum_upvotes_10',  'Receive 10 Forum Upvotes',  'forum_upvotes_received','10',  'bronze', 'Helpful Poster',   'Receive 10 upvotes on forum posts.'),
    ('forum_upvotes_50',  'Receive 50 Forum Upvotes',  'forum_upvotes_received','50',  'silver', 'Respected Voice',  'Receive 50 upvotes on forum posts.'),
    ('forum_upvotes_250', 'Receive 250 Forum Upvotes', 'forum_upvotes_received','250', 'gold',   'Community Leader', 'Receive 250 upvotes on forum posts.'),
    ('downvotes_25',  'Receive 25 Downvotes', 'downvotes_received','25', 'common', 'Thick Skinned', 'Receive 25 downvotes on comments and wall posts.');

INSERT IGNORE INTO `achievement_tasks` (`task_key`, `name`, `description`, `task_type`, `target_value`)
SELECT s.`task_key`, s.`task_name`, s.`description`, s.`task_type`, s.`target_value`
  FROM `tmp_achievement_seed` s
 WHERE EXISTS (SELECT 1 FROM `achievement_task_types` tt WHERE tt.`type_key` = s.`task_type`);

INSERT INTO `achievements` (`category_id`, `task_id`, `name`, `description`)
SELECT c.`id`, t.`id`, s.`name`, s.`description`
  FROM `tmp_achievement_seed` s
  JOIN `achievement_tasks` t ON t.`task_key` = s.`task_key`
  JOIN `achievement_categories` c ON c.`category_key` = s.`category_key`
 WHERE NOT EXISTS (SELECT 1 FROM `achievements` a WHERE a.`task_id` = t.`id`);

DROP TEMPORARY TABLE `tmp_achievement_seed`;
