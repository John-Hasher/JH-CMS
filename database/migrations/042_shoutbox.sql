-- Shoutbox Block, Staff Panel Controls, and Role-Based Moderation
-- Safe & idempotent across MySQL 8+ and MariaDB 10+.

SET @old_sql_mode = @@SESSION.sql_mode;
SET SESSION sql_mode = TRIM(BOTH ',' FROM REPLACE(REPLACE(REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', ''), ',,,', ','), ',,', ','));
SET @db = DATABASE();

-- ---------------------------------------------------------------------------
-- 1. Shoutbox messages table + indexes
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `shoutbox` (
    `msgid` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `userid` INT UNSIGNED NOT NULL DEFAULT 0,
    `user` VARCHAR(64) NOT NULL DEFAULT '',
    `message` TEXT NOT NULL,
    `date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_shoutbox_date` (`date`),
    KEY `idx_shoutbox_userid` (`userid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @has_sb_date_idx = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'shoutbox' AND INDEX_NAME = 'idx_shoutbox_date'
);
SET @sql = IF(
    @has_sb_date_idx = 0,
    'ALTER TABLE `shoutbox` ADD INDEX `idx_shoutbox_date` (`date`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_sb_user_idx = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'shoutbox' AND INDEX_NAME = 'idx_shoutbox_userid'
);
SET @sql = IF(
    @has_sb_user_idx = 0,
    'ALTER TABLE `shoutbox` ADD INDEX `idx_shoutbox_userid` (`userid`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 2. Shoutbox mutes table
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `shoutbox_mutes` (
    `user_id` INT UNSIGNED NOT NULL PRIMARY KEY,
    `muted_by` INT UNSIGNED NOT NULL DEFAULT 0,
    `reason` VARCHAR(255) NOT NULL DEFAULT '',
    `expires_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY `idx_shoutbox_mutes_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. Register shoutbox block if not already present
-- ---------------------------------------------------------------------------
SET @has_blocks_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'blocks'
);
SET @has_sb_block = IF(
    @has_blocks_tbl > 0,
    (SELECT COUNT(*) FROM `blocks` WHERE `name` = 'shoutbox'),
    1
);
SET @has_block_cols = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'blocks' AND COLUMN_NAME IN ('collapsible', 'home_only')
);
SET @sql = IF(
    @has_blocks_tbl > 0 AND @has_sb_block = 0 AND @has_block_cols = 2,
    'INSERT INTO `blocks` (`name`, `position`, `sort`, `enabled`, `collapsible`, `home_only`) VALUES (''shoutbox'', ''middle_top'', 1, 1, 1, 1)',
    IF(
        @has_blocks_tbl > 0 AND @has_sb_block = 0,
        'INSERT INTO `blocks` (`name`, `position`, `sort`, `enabled`) VALUES (''shoutbox'', ''middle_top'', 1, 1)',
        'SELECT 1'
    )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 4. Permissions & role seeding
-- ---------------------------------------------------------------------------
SET @has_perm_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'permissions'
);
SET @has_role_perm_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'role_permissions'
);

SET @sql = IF(
    @has_perm_tbl > 0,
    'INSERT IGNORE INTO `permissions` (`perm_key`, `label`, `category`, `legacy_column`) VALUES
        (''shoutbox.view'', ''View shoutbox messages'', ''Community'', NULL),
        (''shoutbox.post'', ''Post messages in the shoutbox'', ''Community'', NULL),
        (''shoutbox.moderate'', ''Delete shouts, mute/unmute users, and purge shoutbox'', ''Community'', NULL),
        (''staff.shoutbox.manage'', ''Manage shoutbox settings, messages, and muted users'', ''Staff panel'', NULL)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    @has_perm_tbl > 0 AND @has_role_perm_tbl > 0,
    'INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
     SELECT DISTINCT rp.role_id, target.id
       FROM `role_permissions` rp
       JOIN `permissions` src ON src.id = rp.permission_id AND src.perm_key IN (''forum.view'', ''comments.post'')
       JOIN `permissions` target ON target.perm_key IN (''shoutbox.view'', ''shoutbox.post'')',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    @has_perm_tbl > 0 AND @has_role_perm_tbl > 0,
    'INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
     SELECT DISTINCT rp.role_id, target.id
       FROM `role_permissions` rp
       JOIN `permissions` src ON src.id = rp.permission_id AND src.perm_key IN (''forum.delete'', ''users.edit'', ''admin.full'')
       JOIN `permissions` target ON target.perm_key = ''shoutbox.moderate''',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    @has_perm_tbl > 0 AND @has_role_perm_tbl > 0,
    'INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
     SELECT DISTINCT rp.role_id, target.id
       FROM `role_permissions` rp
       JOIN `permissions` src ON src.id = rp.permission_id AND src.perm_key IN (''staff.forums.manage'', ''staff.users.assign'', ''admin.full'')
       JOIN `permissions` target ON target.perm_key = ''staff.shoutbox.manage''',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 5. Default app_config_settings
-- ---------------------------------------------------------------------------
SET @has_cfg_tbl = (
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'app_config_settings'
);
SET @sql = IF(
    @has_cfg_tbl > 0,
    'INSERT IGNORE INTO `app_config_settings` (`setting_key`, `setting_group`, `setting_value`) VALUES
        (''SHOUTBOX'', ''community'', ''true''),
        (''shoutbox_guest_read'', ''community'', ''false''),
        (''shoutbox_limit'', ''community'', ''20''),
        (''shoutbox_max_length'', ''community'', ''300''),
        (''shoutbox_cooldown'', ''community'', ''5''),
        (''shoutbox_refresh'', ''community'', ''15''),
        (''shoutbox_allow_bbcode'', ''community'', ''true''),
        (''shoutbox_announcement'', ''community'', ''""'')',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET SESSION sql_mode = @old_sql_mode;
