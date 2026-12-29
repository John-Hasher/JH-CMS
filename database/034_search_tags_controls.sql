-- Staff Panel controls for the Popular Search Tags block: hide/show, pin, and custom chip styles.
CREATE TABLE IF NOT EXISTS `search_tag_overrides` (
  `tag_key` varchar(120) NOT NULL,
  `hidden` tinyint(1) NOT NULL DEFAULT 0,
  `pinned` tinyint(1) NOT NULL DEFAULT 0,
  `style` varchar(32) NOT NULL DEFAULT 'auto',
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`tag_key`),
  KEY `idx_hidden_pinned` (`hidden`, `pinned`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
