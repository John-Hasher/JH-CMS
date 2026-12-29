-- Add failed password login counter and password lockout flag to `auth`.
-- Safe to run more than once.

SET @has_failed := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auth' AND COLUMN_NAME = 'failed_logins'
);
SET @ddl1 := IF(@has_failed = 0,
    'ALTER TABLE `auth` ADD COLUMN `failed_logins` TINYINT UNSIGNED NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE stmt1 FROM @ddl1;
EXECUTE stmt1;
DEALLOCATE PREPARE stmt1;

SET @has_locked := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auth' AND COLUMN_NAME = 'password_locked'
);
SET @ddl2 := IF(@has_locked = 0,
    'ALTER TABLE `auth` ADD COLUMN `password_locked` TINYINT(1) NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE stmt2 FROM @ddl2;
EXECUTE stmt2;
DEALLOCATE PREPARE stmt2;
