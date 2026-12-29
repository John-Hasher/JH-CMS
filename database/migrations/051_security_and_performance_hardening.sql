-- Migration 051: Security & Performance Hardening
-- 1. Widen user_totp.secret so XChaCha20-Poly1305 SecretBox ciphertexts (enc:v2:...) fit without truncation.
ALTER TABLE `user_totp`
    MODIFY COLUMN `secret` VARCHAR(255) NOT NULL;

-- 2. Add time-boxed exponential login lockout column to auth.
ALTER TABLE `auth`
    ADD COLUMN `locked_until` DATETIME NULL DEFAULT NULL;

-- 3. FULLTEXT indexes for forum topic subject and post body searches.
-- (On MySQL 8.4 with strict NO_ZERO_DATE, legacy forum_posts.editedat may require relaxing sql_mode for this ALTER.)
ALTER TABLE `forum_topics`
    ADD FULLTEXT INDEX `ft_forum_topics_subject` (`subject`);

ALTER TABLE `forum_posts`
    ADD FULLTEXT INDEX `ft_forum_posts_body` (`body`);
