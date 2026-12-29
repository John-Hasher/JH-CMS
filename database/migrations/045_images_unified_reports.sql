-- Unify gallery image reporting with the existing `reports` + `/modpanel/` workflow.

-- 1. Extend reports.type enum to include 'images'
ALTER TABLE `reports`
  MODIFY COLUMN `type` ENUM('torrents','users','forum','comments','userwall','other','blog','forum_post','images')
  CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'torrents';

-- 2. Add standard moderation columns to images (matching blog/torrents/comments)
ALTER TABLE `images`
  ADD COLUMN IF NOT EXISTS `mca` TEXT COLLATE utf8mb4_bin DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `reported` ENUM('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  ADD COLUMN IF NOT EXISTS `onreview` ENUM('yes','no') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
  ADD COLUMN IF NOT EXISTS `reviewby` INT DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `reviewon` DATETIME DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `reviewfon` DATETIME DEFAULT NULL;

-- 3. Migrate existing rows from gallery_reports (if present) into reports
INSERT INTO `reports` (`addedby`, `votedfor`, `type`, `reason`, `dealtwith`, `addedon`, `reviewby`, `reviewon`)
SELECT
  COALESCE(gr.`reporter_id`, 0),
  gr.`image_id`,
  'images',
  LEFT(gr.`reason`, 255),
  CASE WHEN gr.`status` = 'open' THEN 0 ELSE 1 END,
  COALESCE(gr.`created_at`, NOW()),
  gr.`reviewed_by`,
  gr.`reviewed_at`
FROM `gallery_reports` gr;

-- 4. Mark images with open migrated reports
UPDATE `images` i
INNER JOIN (
  SELECT DISTINCT `votedfor` FROM `reports` WHERE `type` = 'images' AND `dealtwith` = 0
) r ON r.`votedfor` = i.`id`
SET i.`reported` = 'yes';

-- 5. Drop legacy gallery_reports table
DROP TABLE IF EXISTS `gallery_reports`;
