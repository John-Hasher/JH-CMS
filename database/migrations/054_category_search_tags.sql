ALTER TABLE `categories`
    ADD COLUMN `search_tags` TEXT COLLATE utf8mb4_bin NULL DEFAULT NULL AFTER `icon`;
