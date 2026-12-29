CREATE TABLE IF NOT EXISTS `user_stats` (
    `user_id` INT UNSIGNED NOT NULL,
    `comments` INT UNSIGNED NOT NULL DEFAULT 0,
    `blog_posts` INT UNSIGNED NOT NULL DEFAULT 0,
    `torrent_uploads` INT UNSIGNED NOT NULL DEFAULT 0,
    `torrent_downloads` INT UNSIGNED NOT NULL DEFAULT 0,
    `forum_topics` INT UNSIGNED NOT NULL DEFAULT 0,
    `forum_replies` INT UNSIGNED NOT NULL DEFAULT 0,
    `upvotes_received` INT UNSIGNED NOT NULL DEFAULT 0,
    `downvotes_received` INT UNSIGNED NOT NULL DEFAULT 0,
    `upvotes_given` INT UNSIGNED NOT NULL DEFAULT 0,
    `downvotes_given` INT UNSIGNED NOT NULL DEFAULT 0,
    `forum_upvotes_received` INT UNSIGNED NOT NULL DEFAULT 0,
    `forum_downvotes_received` INT UNSIGNED NOT NULL DEFAULT 0,
    `forum_upvotes_given` INT UNSIGNED NOT NULL DEFAULT 0,
    `forum_downvotes_given` INT UNSIGNED NOT NULL DEFAULT 0,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time backfill from existing data. Safe to re-run: existing rows are left untouched.
-- Comment and wall votes both count as upvotes/downvotes. Forum votes and downloads start at 0.
INSERT INTO `user_stats` (
    `user_id`, `comments`, `blog_posts`, `torrent_uploads`, `forum_topics`, `forum_replies`,
    `upvotes_received`, `downvotes_received`, `upvotes_given`, `downvotes_given`
)
SELECT
    u.`id`,
    (SELECT COUNT(*) FROM `comments` c WHERE c.`user` = u.`id` AND c.`rem` = 'no'),
    (SELECT COUNT(*) FROM `blog` b WHERE b.`pby` = u.`id` AND b.`del` = 'no'),
    (SELECT COUNT(*) FROM `torrents` t WHERE t.`owner` = u.`id` AND t.`del` = 'no'),
    (SELECT COUNT(*) FROM `forum_topics` ft WHERE ft.`userid` = u.`id`),
    GREATEST((SELECT COUNT(*) FROM `forum_posts` fp WHERE fp.`userid` = u.`id`)
           - (SELECT COUNT(*) FROM `forum_topics` ft2 WHERE ft2.`userid` = u.`id`), 0),
    (SELECT COUNT(*) FROM `cmt_rating` r JOIN `comments` c2 ON c2.`id` = r.`c_id` WHERE c2.`user` = u.`id` AND r.`stat` = 1)
      + (SELECT COUNT(*) FROM `wall_rating` wr JOIN `userwall` w ON w.`id` = wr.`cid` WHERE w.`uby` = u.`id` AND wr.`stat` = 1),
    (SELECT COUNT(*) FROM `cmt_rating` r2 JOIN `comments` c3 ON c3.`id` = r2.`c_id` WHERE c3.`user` = u.`id` AND r2.`stat` = -1)
      + (SELECT COUNT(*) FROM `wall_rating` wr2 JOIN `userwall` w2 ON w2.`id` = wr2.`cid` WHERE w2.`uby` = u.`id` AND wr2.`stat` = -1),
    (SELECT COUNT(*) FROM `cmt_rating` r3 WHERE r3.`user_id` = u.`id` AND r3.`stat` = 1)
      + (SELECT COUNT(*) FROM `wall_rating` wr3 WHERE wr3.`uid` = u.`id` AND wr3.`stat` = 1),
    (SELECT COUNT(*) FROM `cmt_rating` r4 WHERE r4.`user_id` = u.`id` AND r4.`stat` = -1)
      + (SELECT COUNT(*) FROM `wall_rating` wr4 WHERE wr4.`uid` = u.`id` AND wr4.`stat` = -1)
FROM `users` u
ON DUPLICATE KEY UPDATE `user_id` = `user_stats`.`user_id`;

-- Achievement task types that read the counters above.
INSERT IGNORE INTO `achievement_task_types` (`type_key`, `name`, `description`, `unit`, `tracking_mode`, `placeholder`) VALUES
    ('torrent_downloads', 'Download Torrents', 'Torrent files downloaded by the user.', 'downloads', 'builtin', '100'),
    ('blog_posts', 'Publish Blog Posts', 'Blog posts published by the user.', 'posts', 'builtin', '10'),
    ('upvotes_received', 'Receive Upvotes', 'Total upvotes received on comments and wall posts.', 'upvotes', 'builtin', '100'),
    ('downvotes_received', 'Receive Downvotes', 'Total downvotes received on comments and wall posts.', 'downvotes', 'builtin', '50'),
    ('upvotes_given', 'Give Upvotes', 'Upvotes given to other users'' comments and wall posts.', 'upvotes', 'builtin', '100'),
    ('downvotes_given', 'Give Downvotes', 'Downvotes given to other users'' comments and wall posts.', 'downvotes', 'builtin', '50'),
    ('forum_upvotes_received', 'Receive Forum Upvotes', 'Upvotes received on forum topics and replies.', 'upvotes', 'builtin', '100'),
    ('forum_downvotes_received', 'Receive Forum Downvotes', 'Downvotes received on forum topics and replies.', 'downvotes', 'builtin', '50'),
    ('forum_upvotes_given', 'Give Forum Upvotes', 'Upvotes given on forum topics and replies.', 'upvotes', 'builtin', '100'),
    ('forum_downvotes_given', 'Give Forum Downvotes', 'Downvotes given on forum topics and replies.', 'downvotes', 'builtin', '50');
