-- Per-block "show on the home page only" option. 0 = every page (default), 1 = /home/ only.
ALTER TABLE `blocks` ADD COLUMN `home_only` tinyint(1) NOT NULL DEFAULT 0 AFTER `collapsible`;
