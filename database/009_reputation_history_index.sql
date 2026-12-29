ALTER TABLE `reputation_log`
    ADD INDEX `idx_reputation_history` (`user_id`, `id`);