-- Per-block collapsing toggle. 1 = block can be collapsed (default), 0 = always expanded.
ALTER TABLE `blocks` ADD COLUMN `collapsible` tinyint(1) NOT NULL DEFAULT 1 AFTER `enabled`;
