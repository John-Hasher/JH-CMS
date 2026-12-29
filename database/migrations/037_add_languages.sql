INSERT INTO languages (uri, name, locale)
SELECT 'assets/lang/es', 'Español', 'es'
WHERE NOT EXISTS (SELECT 1 FROM languages WHERE locale = 'es');

INSERT INTO languages (uri, name, locale)
SELECT 'assets/lang/fr', 'Français', 'fr'
WHERE NOT EXISTS (SELECT 1 FROM languages WHERE locale = 'fr');

INSERT INTO languages (uri, name, locale)
SELECT 'assets/lang/de', 'Deutsch', 'de'
WHERE NOT EXISTS (SELECT 1 FROM languages WHERE locale = 'de');

INSERT INTO languages (uri, name, locale)
SELECT 'assets/lang/ar', 'العربية', 'ar'
WHERE NOT EXISTS (SELECT 1 FROM languages WHERE locale = 'ar');

INSERT INTO languages (uri, name, locale)
SELECT 'assets/lang/pt', 'Português', 'pt'
WHERE NOT EXISTS (SELECT 1 FROM languages WHERE locale = 'pt');

INSERT INTO languages (uri, name, locale)
SELECT 'assets/lang/ru', 'Русский', 'ru'
WHERE NOT EXISTS (SELECT 1 FROM languages WHERE locale = 'ru');

INSERT INTO languages (uri, name, locale)
SELECT 'assets/lang/zh', '中文', 'zh'
WHERE NOT EXISTS (SELECT 1 FROM languages WHERE locale = 'zh');

INSERT INTO languages (uri, name, locale)
SELECT 'assets/lang/ja', '日本語', 'ja'
WHERE NOT EXISTS (SELECT 1 FROM languages WHERE locale = 'ja');
