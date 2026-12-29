CREATE TABLE IF NOT EXISTS `app_config_settings` (
    `setting_key` VARCHAR(128) NOT NULL,
    `setting_group` VARCHAR(64) NOT NULL DEFAULT 'other',
    `setting_value` LONGTEXT NOT NULL COMMENT 'JSON-encoded configuration value',
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    `updated_by` INT UNSIGNED DEFAULT NULL,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
