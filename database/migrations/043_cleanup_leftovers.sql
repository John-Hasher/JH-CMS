-- Database leftover cleanup:
--   1. Drop 17 unused legacy tables (no longer referenced by active code)
--   2. Remove orphaned torrent comments, orphaned comment ratings, and orphaned PMs
--   3. Remove unused app_config_settings keys ('Reserved Username', 'rep')
--   4. Prune expired verification/change tokens and expired shoutbox mutes
-- Safe & idempotent across MySQL 8+ and MariaDB 10+.

SET @old_fk_checks = @@SESSION.foreign_key_checks;
SET SESSION foreign_key_checks = 0;

DROP TABLE IF EXISTS
    `forumcats`,
    `log`,
    `poll_options`,
    `poll_votes`,
    `pollanswers`,
    `polls`,
    `ratings`,
    `sqlerr`,
    `tags`,
    `teams`,
    `user_2fa`,
    `faq`,
    `groups`,
    `rules`,
    `stylesheets`,
    `tasks`,
    `torrentlang`;

SET SESSION foreign_key_checks = @old_fk_checks;

-- Delete torrent comments pointing to deleted/missing torrents
DELETE c FROM `comments` c
LEFT JOIN `torrents` t ON t.id = c.torrent
WHERE c.torrent > 0 AND t.id IS NULL;

-- Delete comment ratings whose parent comment no longer exists
DELETE r FROM `cmt_rating` r
LEFT JOIN `comments` c ON c.id = r.c_id
WHERE c.id IS NULL;

-- Delete PMs pointing to non-existent sender (excluding system sender 0) or receiver
DELETE m FROM `messages` m
LEFT JOIN `users` u1 ON u1.id = m.sender
LEFT JOIN `users` u2 ON u2.id = m.receiver
WHERE (m.sender > 0 AND u1.id IS NULL) OR u2.id IS NULL;

-- Remove unused legacy config keys
DELETE FROM `app_config_settings`
WHERE `setting_key` IN ('Reserved Username', 'rep');

-- Prune expired verification/change tokens and expired shoutbox mutes
DELETE FROM `email_verifications` WHERE `expires_at` < NOW();
DELETE FROM `email_change_requests` WHERE `expires_at` < NOW();
DELETE FROM `shoutbox_mutes` WHERE `expires_at` IS NOT NULL AND `expires_at` < NOW();
