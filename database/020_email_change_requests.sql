-- Pending email address changes. The link to confirm one is sent to the CURRENT address of the account.
CREATE TABLE IF NOT EXISTS `email_change_requests` (
    `user_id` INT UNSIGNED NOT NULL,
    `new_email` VARCHAR(255) NOT NULL,
    `token_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `created_at` DATETIME NOT NULL,
    PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
