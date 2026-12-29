-- Block manager (Staff panel > Configuration > Blocks). Safe to run on an existing install.
CREATE TABLE IF NOT EXISTS `blocks` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(60) NOT NULL,
  `position` varchar(20) NOT NULL DEFAULT 'right',
  `sort` int NOT NULL DEFAULT 0,
  `enabled` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `position_enabled_sort` (`position`, `enabled`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
