INSERT INTO `blocks` (`named`, `name`, `position`, `description`, `enabled`, `collapsible`, `home_only`, `roles`, `sort`)
SELECT 'Following Feed', 'followingfeed', 'middle_top', 'Latest posts, uploads, and threads from users you follow', 1, 1, 1, NULL, 4
WHERE NOT EXISTS (SELECT 1 FROM `blocks` WHERE `name` = 'followingfeed');
