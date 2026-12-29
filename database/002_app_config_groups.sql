SET @add_group_column = IF(
    EXISTS (
        SELECT 1
          FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'app_config_settings'
           AND COLUMN_NAME = 'setting_group'
    ),
    'SELECT 1',
    'ALTER TABLE `app_config_settings` ADD COLUMN `setting_group` VARCHAR(64) NOT NULL DEFAULT ''other'' AFTER `setting_key`'
);
PREPARE add_group_column FROM @add_group_column;
EXECUTE add_group_column;
DEALLOCATE PREPARE add_group_column;

UPDATE `app_config_settings`
   SET `setting_group` = CASE
       WHEN `setting_key` IN (
           'ttversion', 'SITENAME', 'SITEEMAIL', 'SITEURL', 'URLNAME', 'description', 'locale',
           'SITE_TZ', 'SUBFOLDER', 'default_language', 'CHARSET', 'SITE_ONLINE', 'OFFLINEMSG',
           'SITENOTICEON', 'SITENOTICE'
       ) THEN 'site'
       WHEN `setting_key` IN (
           'botacc', 'captcha', 'captcha_turnstile_publickey', 'captcha_turnstile_secretkey',
           'captcha_hcaptcha_publickey', 'captcha_hcaptcha_secretkey', 'MEMBERSONLY',
           'MEMBERSONLY_WAIT', 'UPLOADERSONLY', 'INVITEONLY', 'ENABLEINVITES', 'new_user_rank',
           'CONFIRMEMAIL', 'ACONFIRM', 'maxusers', 'res_uname', 'min_uname', 'max_uname', 'GUESTS'
       ) THEN 'access'
       WHEN `setting_key` IN (
           'announce', 'announce_url', 'tracker_refresh', 'ALLOWEXTERNAL', 'ANONYMOUSUPLOAD',
           'UPLOADSCRAPE', 'max_torrent_size', 'TORRENT_V2', 'TORRENT_HYBRID', 'torrent_dir',
           'TORRENT_LOC', 'IMPORT_LOC', 'UPLOADRULES', 'insert_announce', 'max_trackers',
           'announce_list', 'dead_announce_list', 'insert_prefix_name', 'prefix_name', 'torrent_comment'
       ) THEN 'torrents'
       WHEN `setting_key` IN (
           'IMAGE_FOLD', 'TMB_FOLD', 'THEME_LOC', 'LOG_LOC', 'blocks_dir', 'image_max_filesize',
           'allowed_image_types', 'ALLOW_EXT_IMAGE', 'default_theme', 'LEFTNAV', 'RIGHTNAV',
           'MIDDLENAV', 'torrenttable_columns', 'torrenttable_expand', 'de_avatar'
       ) THEN 'media'
       WHEN `setting_key` IN (
           'FORUMS', 'FORUMS_GUESTREAD', 'OLD_CENSOR', 'WELCOMEPMON', 'WELCOMEPMMSG', 'SHOUTBOX',
           'NEWSON', 'DONATEON', 'DISCLAIMERON', 'insert_comment', 'cmtlim', 'wall_lim', 'sitol',
           'RESULT_BLOG', 'currency_symbol', 'rep'
       ) THEN 'features'
       WHEN `setting_key` IN (
           'record_guest', 'record_guest_type', 'cache_type', 'cache_memcached_host',
           'cache_memcached_port', 'cache_redis_host', 'cache_redis_port', 'cache_dir',
           'CACHE_PREFIX', 'CACHE_PREFIX_NAME', 'search_host', 'search_port', 'search_index'
       ) THEN 'cache'
       WHEN `setting_key` IN (
           'mail_type', 'mail_smtp_host', 'mail_smtp_port', 'mail_smtp_encryption', 'mail_smtp_auth',
           'mail_smtp_user', 'mail_smtp_pass'
       ) THEN 'email'
       ELSE 'other'
   END;