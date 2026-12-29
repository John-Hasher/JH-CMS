ALTER TABLE `forum_forums`
    ADD COLUMN `allow_new_topics` ENUM('yes', 'no') NOT NULL DEFAULT 'yes' AFTER `guest_read`;