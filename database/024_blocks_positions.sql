-- Adds the middle_top and middle_bottom block positions. Works whether `position` is an ENUM or a VARCHAR.
ALTER TABLE `blocks` MODIFY `position` varchar(20) NOT NULL DEFAULT 'right';
