-- Moderation Panel Alerts & Context + mod.panel.control permission
-- Safe & idempotent across MySQL 8+ and MariaDB 10+.

SET @db = DATABASE();

CREATE TABLE IF NOT EXISTS `modpanel_alerts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(160) NOT NULL DEFAULT '',
    `message` TEXT NOT NULL,
    `level` ENUM('info','warning','danger','success') NOT NULL DEFAULT 'info',
    `pinned` TINYINT(1) NOT NULL DEFAULT 0,
    `active` TINYINT(1) NOT NULL DEFAULT 1,
    `expires_at` DATETIME NULL DEFAULT NULL,
    `created_by` INT UNSIGNED NOT NULL DEFAULT 0,
    `updated_by` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_modpanel_alerts_active` (`active`, `pinned`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `modpanel_context` (
    `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    `title` VARCHAR(160) NOT NULL DEFAULT 'Moderation Guidelines & Context',
    `body` MEDIUMTEXT NOT NULL,
    `updated_by` INT UNSIGNED NOT NULL DEFAULT 0,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
        (''mod.panel.control'', ''Manage moderation panel alerts and context'', ''Staff'', NULL)',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF(
    @has_perm_tbl > 0 AND @has_role_perm_tbl > 0,
    'INSERT IGNORE INTO `role_permissions` (`role_id`, `permission_id`)
     SELECT DISTINCT rp.role_id, target.id
       FROM `role_permissions` rp
       JOIN `permissions` src ON src.id = rp.permission_id AND src.perm_key = ''admin.full''
       JOIN `permissions` target ON target.perm_key = ''mod.panel.control''',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
