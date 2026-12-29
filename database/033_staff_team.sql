-- Public staff listing (/staff/): members per public role plus a role description.
CREATE TABLE IF NOT EXISTS `staff_members` (
  `user_id` int unsigned NOT NULL,
  `role_id` int unsigned NOT NULL,
  `sort` smallint unsigned NOT NULL DEFAULT 0,
  `note` varchar(200) NOT NULL DEFAULT '',
  `added_at` datetime DEFAULT NULL,
  PRIMARY KEY (`user_id`),
  KEY `role_sort` (`role_id`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff_role_info` (
  `role_id` int unsigned NOT NULL,
  `description` varchar(500) NOT NULL DEFAULT '',
  PRIMARY KEY (`role_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
