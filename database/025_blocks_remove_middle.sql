-- Replaces the single `middle` block position with middle_top and middle_bottom.
-- Works whether `position` is an ENUM or a VARCHAR. Existing middle blocks move to middle_bottom.
ALTER TABLE `blocks` MODIFY `position` varchar(20) NOT NULL DEFAULT 'right';
UPDATE `blocks` SET `position` = 'middle_bottom' WHERE `position` = 'middle';
