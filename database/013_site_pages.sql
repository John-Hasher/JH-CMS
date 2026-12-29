-- Editable site pages and the FAQ / rules guides. JH\Page\SitePages::ensure() creates the same tables when missing.
CREATE TABLE IF NOT EXISTS `site_pages` (
    `slug` VARCHAR(32) NOT NULL,
    `title` VARCHAR(150) NOT NULL DEFAULT '',
    `body` MEDIUMTEXT NOT NULL,
    `updated_by` INT UNSIGNED DEFAULT NULL,
    `updated_at` DATETIME DEFAULT NULL,
    PRIMARY KEY (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `guide_categories` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `guide` ENUM('faq', 'rules') NOT NULL,
    `title` VARCHAR(120) NOT NULL,
    `sort` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `visible` ENUM('yes', 'no') NOT NULL DEFAULT 'yes',
    PRIMARY KEY (`id`),
    KEY `guide_sort` (`guide`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `guide_pages` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `category_id` INT UNSIGNED NOT NULL,
    `title` VARCHAR(200) NOT NULL,
    `body` MEDIUMTEXT NOT NULL,
    `sort` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `visible` ENUM('yes', 'no') NOT NULL DEFAULT 'yes',
    `updated_at` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `category_sort` (`category_id`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
