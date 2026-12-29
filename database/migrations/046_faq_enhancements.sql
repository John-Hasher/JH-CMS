-- FAQ enhancements: Top Questions curation, view counter, up/down voting, and comments.

-- 1. Add is_top and views to guide_pages
ALTER TABLE `guide_pages`
  ADD COLUMN IF NOT EXISTS `is_top` TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS `views` INT UNSIGNED NOT NULL DEFAULT 0;

CREATE INDEX IF NOT EXISTS `idx_guide_pages_top` ON `guide_pages` (`is_top`, `sort`, `id`);

-- 2. Create faq_votes table
CREATE TABLE IF NOT EXISTS `faq_votes` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `faq_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `vote` TINYINT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_faq_user` (`faq_id`, `user_id`),
  KEY `idx_faq_votes_faq` (`faq_id`, `vote`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Add faq column to comments table (matches torrent/news/blog pattern)
-- Disable strict zero-date check temporarily for legacy comments.added default
SET @prev_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = REPLACE(REPLACE(@prev_sql_mode, 'NO_ZERO_DATE', ''), 'NO_ZERO_IN_DATE', '');

ALTER TABLE `comments`
  ADD COLUMN IF NOT EXISTS `faq` INT UNSIGNED NOT NULL DEFAULT 0;

CREATE INDEX IF NOT EXISTS `idx_comments_faq_list` ON `comments` (`faq`, `pid`, `rem`, `added`);

SET SESSION sql_mode = @prev_sql_mode;
