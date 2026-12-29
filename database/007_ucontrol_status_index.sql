CREATE TABLE IF NOT EXISTS `ucontrol` (
    `uid` INT NOT NULL,
    `rtext` MEDIUMTEXT COLLATE utf8mb4_bin NOT NULL,
    `rdate` DATETIME NOT NULL,
    `rereq` ENUM('yes', 'no') COLLATE utf8mb4_bin DEFAULT 'no',
    `amod` INT DEFAULT NULL,
    `lmod` INT DEFAULT NULL,
    `eligible` ENUM('yes', 'no', 'pending') COLLATE utf8mb4_bin DEFAULT 'pending',
    `isuploader` ENUM('yes', 'no') COLLATE utf8mb4_bin DEFAULT NULL,
    `modlog` MEDIUMTEXT COLLATE utf8mb4_bin,
    `lact` DATETIME DEFAULT NULL,
    `rstatus` ENUM('no', 'on', 'yes') COLLATE utf8mb4_bin DEFAULT 'no',
    `id` INT NOT NULL AUTO_INCREMENT,
    `rerdate` DATETIME DEFAULT NULL,
    `view` ENUM('no', 'yes') COLLATE utf8mb4_bin NOT NULL DEFAULT 'no',
    `viewby` INT DEFAULT NULL,
    `viewon` DATETIME DEFAULT NULL,
    `rereqd` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uid` (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

ALTER TABLE `ucontrol`
    ADD INDEX `idx_ucontrol_status_rdate_id` (`rstatus`, `rdate`, `id`);