CREATE TABLE IF NOT EXISTS `reputation_log` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `action` VARCHAR(40) NOT NULL,
    `ref_id` INT UNSIGNED NOT NULL,
    `points` INT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reputation_item` (`user_id`, `action`, `ref_id`),
    KEY `idx_reputation_daily_cap` (`user_id`, `action`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reputation_adjustments` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL,
    `moderator_id` INT UNSIGNED NOT NULL,
    `points_removed` INT UNSIGNED NOT NULL,
    `reason` VARCHAR(500) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_reputation_adjustment_user` (`user_id`, `id`),
    KEY `idx_reputation_adjustment_moderator` (`moderator_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;