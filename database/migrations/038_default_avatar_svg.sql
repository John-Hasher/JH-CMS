UPDATE app_config_settings
SET setting_value = '"/static/images/default-avatar.svg"'
WHERE setting_key = 'de_avatar' AND setting_value LIKE '%da.jpg%';

UPDATE users
SET avatar = ''
WHERE avatar LIKE '%da.jpg%';
