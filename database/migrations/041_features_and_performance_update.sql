-- Consolidated Production Update Migration
-- Features & Performance:
--   1. torrent_bookmarks (Torrent Bookmarks / Watchlist)
--   2. user_hidden_categories (Per-user hidden categories in browse/search)
--   3. push_subscriptions (Web Push / PWA VAPID endpoints)
--   4. saved_searches, search_logs, search_queue safety guards + idx_search_logs_date_count
--   5. app_config_settings defaults for RSS feeds and Web Push (VAPID)
--   6. permissions entry for staff.search.insights (+ inheritance from staff.search.monitor / staff.roles.manage)
-- Safe & idempotent across MySQL 8+ and MariaDB 10+.

SET @old_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,,', ','), ',,', ','));
SET @db = DATABASE();

-- ---------------------------------------------------------------------------
-- 1. Torrent Bookmarks / Watchlist
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `torrent_bookmarks` (
    `user_id` INT UNSIGNED NOT NULL,
    `torrent_id` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`, `torrent_id`),
    KEY `idx_bookmarks_user_created` (`user_id`, `created_at`),
    KEY `idx_bookmarks_torrent` (`torrent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. Per-User Hidden Categories (Browse & Search Filtering)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `user_hidden_categories` (
    `user_id` INT UNSIGNED NOT NULL,
    `category_id` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`, `category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. Web Push / PWA Subscriptions
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `push_subscriptions` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `endpoint` VARCHAR(512) NOT NULL,
    `endpoint_hash` CHAR(64) NOT NULL,
    `p256dh` VARCHAR(255) NOT NULL,
    `auth` VARCHAR(255) NOT NULL,
    `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_used_at` DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_push_endpoint_hash` (`endpoint_hash`),
    KEY `idx_push_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. Search Tables Safety Guards & Performance Index
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `saved_searches` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `query` VARCHAR(255) NOT NULL,
    `filters` TEXT NULL,
    `last_run` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_user` (`user_id`),
    KEY `idx_last_run` (`last_run`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `search_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `query` VARCHAR(255) NOT NULL,
    `results_count` INT NOT NULL DEFAULT 0,
    `searched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `user_hash` VARCHAR(16) NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_search_logs_date_count` (`searched_at`, `results_count`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `search_queue` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `torrent_id` INT UNSIGNED NOT NULL,
    `action` VARCHAR(16) NOT NULL DEFAULT 'update',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_search_queue_torrent` (`torrent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ensure search_logs.user_hash exists if search_logs pre-existed without it
SET @has_user_hash = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'search_logs' AND COLUMN_NAME = 'user_hash'
);
SET @sql = IF(
    @has_user_hash = 0,
    'ALTER TABLE `search_logs` ADD COLUMN `user_hash` VARCHAR(16) NULL DEFAULT NULL AFTER `searched_at`',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Ensure search_logs index exists for Staff Search Insights trending/zero-result queries
SET @has_sl_idx = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'search_logs' AND INDEX_NAME = 'idx_search_logs_date_count'
);
SET @sql = IF(
    @has_sl_idx = 0,
    'ALTER TABLE `search_logs` ADD INDEX `idx_search_logs_date_count` (`searched_at`, `results_count`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 5. Default Feature & Web Push Config Settings (JSON-encoded values)
-- ---------------------------------------------------------------------------
SET @has_cfg_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'app_config_settings'
);
SET @sql = IF(
    @has_cfg_tbl > 0,
    'INSERT IGNORE INTO `app_config_settings` (`setting_key`, `setting_group`, `setting_value`) VALUES
        (\'rss_enabled\', \'features\', \'true\'),
        (\'webpush_enabled\', \'features\', \'false\'),
        (\'webpush_vapid_subject\', \'features\', \'"mailto:admin@localhost"\'),
        (\'webpush_vapid_public_key\', \'features\', \'""\'),
        (\'webpush_vapid_private_key\', \'features\', \'""\')',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 6. Staff Search Insights Permission (auto-granted where staff.search.monitor or staff.roles.manage exists)
-- ---------------------------------------------------------------------------
SET @has_perm_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'permissions'
);
SET @sql = IF(
    @has_perm_tbl > 0,
    'INSERT IGNORE INTO `permissions` (`perm_key`, `label`, `category`, `legacy_column`) VALUES
        (\'staff.search.insights\', \'View search analytics and zero-result insights\', \'Staff panel\', NULL)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_role_perm_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'role_permissions'
);
SET @sql = IF(
    @has_perm_tbl > 0 AND @has_role_perm_tbl > 0,
    'INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
     SELECT DISTINCT rp.role_id, target.id
       FROM `role_permissions` rp
       JOIN `permissions` src ON src.id = rp.permission_id AND src.perm_key IN (\'staff.search.monitor\', \'staff.roles.manage\')
       JOIN `permissions` target ON target.perm_key = \'staff.search.insights\'',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_user_perm_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'user_permissions'
);
SET @sql = IF(
    @has_perm_tbl > 0 AND @has_user_perm_tbl > 0,
    'INSERT IGNORE INTO `user_permissions` (`user_id`, `permission_id`, `allowed`)
     SELECT DISTINCT up.user_id, target.id, up.allowed
       FROM `user_permissions` up
       JOIN `permissions` src ON src.id = up.permission_id AND src.perm_key = \'staff.search.monitor\'
       JOIN `permissions` target ON target.perm_key = \'staff.search.insights\'',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 7. Messages Conversation Index (pair + keyset id lookups for UNION ALL threads)
-- ---------------------------------------------------------------------------
SET @has_msg_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'messages'
);
SET @has_msg_idx = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'messages' AND INDEX_NAME = 'idx_messages_pair_id'
);
SET @sql = IF(
    @has_msg_tbl > 0 AND @has_msg_idx = 0,
    'ALTER TABLE `messages` ADD INDEX `idx_messages_pair_id` (`sender`, `receiver`, `id`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 8. Staff Server Info permission + Top Torrents by Category block
-- ---------------------------------------------------------------------------
SET @sql = IF(
    @has_perm_tbl > 0,
    'INSERT IGNORE INTO `permissions` (`perm_key`, `label`, `category`, `legacy_column`) VALUES
        (\'staff.server.info\', \'View server environment and service diagnostics\', \'Staff panel\', NULL)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    @has_perm_tbl > 0 AND @has_role_perm_tbl > 0,
    'INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
     SELECT DISTINCT rp.role_id, target.id
       FROM `role_permissions` rp
       JOIN `permissions` src ON src.id = rp.permission_id AND src.perm_key IN (\'staff.messenger.monitor\', \'staff.roles.manage\')
       JOIN `permissions` target ON target.perm_key = \'staff.server.info\'',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_blocks_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'blocks'
);
SET @sql = IF(
    @has_blocks_tbl > 0,
    'INSERT INTO `blocks` (`named`, `name`, `position`, `description`, `enabled`, `collapsible`, `home_only`, `roles`, `sort`)
     SELECT \'Top Torrents by Category\', \'categorytoptorrents\', \'middle_bottom\', \'Top seeded torrents per category with RSS and Atom feeds\', 1, 1, 1, NULL, 0
       FROM DUAL
      WHERE NOT EXISTS (SELECT 1 FROM `blocks` WHERE `name` = \'categorytoptorrents\')',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 9. MediaInfo / NFO column on torrents + library integration config keys
-- ---------------------------------------------------------------------------
SET @has_torrents_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'torrents'
);
SET @has_mediainfo_col = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'torrents' AND COLUMN_NAME = 'mediainfo'
);
SET @sql = IF(
    @has_torrents_tbl > 0 AND @has_mediainfo_col = 0,
    'ALTER TABLE `torrents` ADD COLUMN `mediainfo` MEDIUMTEXT NULL DEFAULT NULL AFTER `descr`',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    @has_cfg_tbl > 0,
    'INSERT IGNORE INTO `app_config_settings` (`setting_key`, `setting_group`, `setting_value`) VALUES
        (\'messenger_transport\', \'cache\', \'"auto"\'),
        (\'hibp_password_check\', \'access\', \'false\'),
        (\'geoip_mmdb_path\', \'access\', \'""\'),
        (\'sentry_dsn\', \'site\', \'""\')',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 10. Security hardening: CSP enforcement toggle & active user_sessions registry
-- ---------------------------------------------------------------------------
SET @sql = IF(
    @has_cfg_tbl > 0,
    'INSERT IGNORE INTO `app_config_settings` (`setting_key`, `setting_group`, `setting_value`) VALUES
        (\'csp_enforce\', \'access\', \'false\')',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `user_sessions` (
    `sid_hash` CHAR(64) NOT NULL PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `session_id` VARCHAR(128) NOT NULL,
    `ip` VARCHAR(45) NOT NULL DEFAULT '',
    `user_agent` VARCHAR(255) NOT NULL DEFAULT '',
    `created_at` INT UNSIGNED NOT NULL,
    `last_seen` INT UNSIGNED NOT NULL,
    INDEX `idx_user_sessions_uid` (`user_id`),
    INDEX `idx_user_sessions_seen` (`last_seen`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 11. Batched scrape queue index + TMDB/OMDb media provider selection
-- ---------------------------------------------------------------------------
SET @has_scrape_idx = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'torrents' AND INDEX_NAME = 'idx_torrents_scrape_queue'
);
SET @sql = IF(
    @has_torrents_tbl > 0 AND @has_scrape_idx = 0,
    'ALTER TABLE `torrents` ADD INDEX `idx_torrents_scrape_queue` (`del`, `protocol`, `last_scrape_try`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    @has_cfg_tbl > 0,
    'INSERT IGNORE INTO `app_config_settings` (`setting_key`, `setting_group`, `setting_value`) VALUES
        (\'media_provider\', \'site\', \'"omdb"\'),
        (\'tmdb_api_key\', \'site\', \'""\')',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 12. Performance indexes, Requests Board, Collections, JSON API Keys,
--     Signup Spam Guard, and Auto-Promotion Uploader Role
-- ---------------------------------------------------------------------------
SET @has_browse_idx = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'torrents' AND INDEX_NAME = 'idx_torrents_browse_vis'
);
SET @sql = IF(
    @has_torrents_tbl > 0 AND @has_browse_idx = 0,
    'ALTER TABLE `torrents` ADD INDEX `idx_torrents_browse_vis` (`del`, `visible`, `category`, `seeders`, `added`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_comments_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'comments'
);
SET @has_comments_idx = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'comments' AND INDEX_NAME = 'idx_comments_torrent_rem'
);
SET @sql = IF(
    @has_comments_tbl > 0 AND @has_comments_idx = 0,
    'ALTER TABLE `comments` ADD INDEX `idx_comments_torrent_rem` (`torrent`, `rem`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `torrent_requests` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `category_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `title` VARCHAR(200) NOT NULL,
    `imdb_id` VARCHAR(20) NULL DEFAULT NULL,
    `description` TEXT NOT NULL,
    `status` ENUM('open', 'filled', 'closed') NOT NULL DEFAULT 'open',
    `filled_torrent_id` INT UNSIGNED NULL DEFAULT NULL,
    `filled_by` INT UNSIGNED NULL DEFAULT NULL,
    `filled_at` DATETIME NULL DEFAULT NULL,
    `votes_count` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL,
    INDEX `idx_treq_status_votes` (`status`, `votes_count`, `created_at`),
    INDEX `idx_treq_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `torrent_request_votes` (
    `request_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`request_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `torrent_collections` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `slug` VARCHAR(120) NOT NULL UNIQUE,
    `title` VARCHAR(160) NOT NULL,
    `description` TEXT NULL DEFAULT NULL,
    `visibility` ENUM('public', 'unlisted') NOT NULL DEFAULT 'public',
    `is_featured` TINYINT(1) NOT NULL DEFAULT 0,
    `items_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    INDEX `idx_tcol_vis_upd` (`visibility`, `is_featured`, `updated_at`),
    INDEX `idx_tcol_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `torrent_collection_items` (
    `collection_id` INT UNSIGNED NOT NULL,
    `torrent_id` INT UNSIGNED NOT NULL,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    `note` VARCHAR(255) NULL DEFAULT NULL,
    `added_at` DATETIME NOT NULL,
    PRIMARY KEY (`collection_id`, `torrent_id`),
    INDEX `idx_tcol_items_sort` (`collection_id`, `sort_order`, `added_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_key_requests` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `app_name` VARCHAR(100) NOT NULL,
    `reason` TEXT NOT NULL,
    `scopes` VARCHAR(255) NOT NULL DEFAULT 'search,torrents,bookmarks',
    `status` ENUM('pending', 'approved', 'rejected', 'revoked') NOT NULL DEFAULT 'pending',
    `reviewed_by` INT UNSIGNED NULL DEFAULT NULL,
    `review_note` VARCHAR(500) NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL,
    `reviewed_at` DATETIME NULL DEFAULT NULL,
    INDEX `idx_apireq_status` (`status`, `created_at`),
    INDEX `idx_apireq_user` (`user_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_keys` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `request_id` INT UNSIGNED NULL DEFAULT NULL,
    `label` VARCHAR(100) NOT NULL,
    `key_prefix` VARCHAR(16) NOT NULL,
    `key_hash` CHAR(64) NOT NULL UNIQUE,
    `encrypted_secret` TEXT NULL DEFAULT NULL,
    `scopes` VARCHAR(255) NOT NULL DEFAULT 'search,torrents,bookmarks',
    `active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_used_at` DATETIME NULL DEFAULT NULL,
    `last_used_ip` VARCHAR(45) NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL,
    `revoked_at` DATETIME NULL DEFAULT NULL,
    INDEX `idx_apikeys_user` (`user_id`, `active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @sql = IF(
    @has_cfg_tbl > 0,
    'INSERT IGNORE INTO `app_config_settings` (`setting_key`, `setting_group`, `setting_value`) VALUES
        (\'api_enabled\', \'features\', \'true\'),
        (\'uploader_auto_promote\', \'torrents\', \'false\'),
        (\'uploader_role_id\', \'torrents\', \'0\'),
        (\'signup_spam_guard\', \'access\', \'true\'),
        (\'disposable_email_domains\', \'access\', \'""\')',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    @has_perm_tbl > 0,
    'INSERT IGNORE INTO `permissions` (`perm_key`, `label`, `category`, `legacy_column`) VALUES
        (\'staff.api.manage\', \'Review API key requests and manage API keys\', \'Staff panel\', NULL),
        (\'staff.censor.manage\', \'Manage censored words and replacements\', \'Staff panel\', NULL)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    @has_perm_tbl > 0 AND @has_role_perm_tbl > 0,
    'INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
     SELECT DISTINCT rp.role_id, target.id
       FROM `role_permissions` rp
       JOIN `permissions` src ON src.id = rp.permission_id AND src.perm_key IN (\'staff.users.assign\', \'staff.roles.manage\')
       JOIN `permissions` target ON target.perm_key IN (\'staff.api.manage\', \'staff.censor.manage\')',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_profile_hide := (
    SELECT COUNT(*)
      FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME = 'users'
       AND COLUMN_NAME = 'profile_hide_options'
);
SET @sql = IF(
    @has_profile_hide = 0,
    'ALTER TABLE `users` ADD COLUMN `profile_hide_options` TEXT NULL DEFAULT NULL AFTER `acceptpms`',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET SESSION sql_mode = @old_sql_mode;
