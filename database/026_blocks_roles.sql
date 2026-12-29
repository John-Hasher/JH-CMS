-- Per-role block visibility. NULL or empty = visible to everyone; otherwise a comma list of role ids (0 = guests).
ALTER TABLE `blocks` ADD COLUMN `roles` varchar(255) NULL DEFAULT NULL AFTER `enabled`;
