-- Profile visibility levels: public, friends, private.
-- The account settings page also adds these columns automatically on first save if they are missing.
ALTER TABLE user_settings
    ADD COLUMN show_country VARCHAR(10) NOT NULL DEFAULT 'public',
    ADD COLUMN show_birthday VARCHAR(10) NOT NULL DEFAULT 'public',
    ADD COLUMN show_uploads VARCHAR(10) NOT NULL DEFAULT 'public',
    ADD COLUMN show_friends VARCHAR(10) NOT NULL DEFAULT 'public';
