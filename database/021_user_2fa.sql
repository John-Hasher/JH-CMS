-- Two-factor authentication (TOTP). recovery_codes holds a JSON list of sha256 hashes.
CREATE TABLE IF NOT EXISTS `user_totp` (
    `user_id` INT UNSIGNED NOT NULL,
    `secret` VARCHAR(64) NOT NULL,
    `enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `recovery_codes` TEXT NULL,
    `last_step` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
