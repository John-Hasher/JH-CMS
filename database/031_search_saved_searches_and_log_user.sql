-- Search: tables used by JH\Search\Search that were missing or out of date.
-- Safe to run more than once.

-- Saved searches / alerts (Search::saveSearch, checkSavedSearches)
CREATE TABLE IF NOT EXISTS `saved_searches` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int unsigned NOT NULL,
  `query` varchar(255) NOT NULL,
  `filters` text NULL,
  `last_run` int unsigned NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`),
  KEY `idx_last_run` (`last_run`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Search::flushLogs() inserts user_hash; without the column every log write failed.
SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'search_logs' AND COLUMN_NAME = 'user_hash');
SET @ddl := IF(@has_col = 0,
               'ALTER TABLE `search_logs` ADD COLUMN `user_hash` varchar(16) NULL DEFAULT NULL AFTER `searched_at`',
               'SELECT 1');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
