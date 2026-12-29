<?php
declare(strict_types=1);
namespace JH\Common;

use JH\DB\Dbexec;
use JH\Security\SecretBox;
use PHPMailer\PHPMailer\PHPMailer;

final class Config
{

private static ?array $resolvedSiteConfig = null;
private static bool $loadingSiteConfig = false;

public const array SETTING_GROUPS = [
    'site' => [
        'SITENAME', 'SITEEMAIL', 'SITEURL', 'URLNAME', 'description',
        'SITE_TZ', 'SUBFOLDER', 'default_language', 'CHARSET', 'SITE_ONLINE', 'OFFLINEMSG',
        'SITENOTICEON', 'SITENOTICE', 'media_provider', 'omdb_api_key', 'tmdb_api_key', 'omdb_cache_ttl', 'external_link_whitelist',
        'DISCLAIMERON', 'disclaimer_text', 'sentry_dsn',
    ],
    'access' => [
        'botacc', 'captcha', 'captcha_turnstile_publickey', 'captcha_turnstile_secretkey',
        'captcha_hcaptcha_publickey', 'captcha_hcaptcha_secretkey', 'login_max_attempts',
        'hibp_password_check', 'geoip_mmdb_path', 'csp_enforce', 'staff_require_2fa', 'audit_alert_webhook', 'audit_alert_email', 'clamav_enabled', 'clamav_socket', 'report_auto_hide_threshold', 'signup_spam_guard', 'disposable_email_domains', 'MEMBERSONLY',
        'UPLOADERSONLY', 'INVITEONLY', 'ENABLEINVITES', 'new_user_rank',
        'CONFIRMEMAIL', 'ACONFIRM', 'maxusers', 'res_uname', 'min_uname', 'max_uname', 'GUESTS',
    ],
    'torrents' => [
        'announce', 'announce_url', 'tracker_refresh', 'peer_health_enabled', 'peer_health_history_enabled', 'ALLOWEXTERNAL', 'ANONYMOUSUPLOAD',
        'UPLOADSCRAPE', 'torrent_downloads_enabled', 'uploader_auto_promote', 'uploader_role_id', 'max_torrent_size', 'TORRENT_V2', 'TORRENT_HYBRID', 'torrent_dir',
        'TORRENT_LOC', 'IMPORT_LOC', 'UPLOADRULES', 'insert_announce', 'max_trackers',
        'announce_list', 'dead_announce_list', 'insert_prefix_name', 'prefix_name', 'torrent_comment',
    ],
    'media' => [
        'IMAGE_FOLD', 'TMB_FOLD', 'THEME_LOC', 'LOG_LOC', 'blocks_dir', 'image_max_filesize',
        'allowed_image_types', 'ALLOW_EXT_IMAGE', 'default_theme', 'site_effect', 'site_effect_intensity', 'LEFTNAV', 'RIGHTNAV',
        'MIDDLENAV', 'torrenttable_columns', 'torrenttable_expand', 'de_avatar',
        'gallery_max_images_per_user', 'gallery_max_storage_mb', 'gallery_max_dimension',
        'gallery_auto_webp', 'gallery_allowed_formats',
    ],
    'community' => [
        'FORUMS', 'FORUMS_GUESTREAD', 'OLD_CENSOR', 'WELCOMEPMON', 'WELCOMEPMMSG',
        'SHOUTBOX', 'shoutbox_guest_read', 'shoutbox_limit', 'shoutbox_max_length',
        'shoutbox_cooldown', 'shoutbox_refresh', 'shoutbox_allow_bbcode', 'shoutbox_announcement',
        'NEWSON', 'DONATEON', 'forum_topics_per_page',
        'forum_replies_per_page', 'cmtlim', 'wall_lim',
        'RESULT_BLOG', 'currency_symbol', 'attachment_max_size_mb', 'attachment_max_per_post',
    ],
    'features' => [
        'torrents_enabled', 'community_enabled', 'blog_enabled', 'attachments_enabled',
        'comments_enabled', 'votes_enabled', 'search_enabled', 'registration_enabled',
        'rss_enabled', 'api_enabled', 'webpush_enabled', 'webpush_vapid_subject',
        'webpush_vapid_public_key', 'webpush_vapid_private_key',
        'insert_comment', 'sitol',
    ],
    'reputation' => [
        'reputation_rules', 'reputation_levels',
    ],
    'cache' => [
        'record_guest', 'record_guest_type', 'cache_type', 'messenger_transport', 'cache_memcached_host',
        'cache_memcached_port', 'cache_redis_host', 'cache_redis_port', 'cache_dir',
        'CACHE_PREFIX', 'CACHE_PREFIX_NAME',
    ],
    'search' => [
        'search_host', 'search_port', 'search_index',
    ],
    'email' => [
        'mail_type', 'mail_smtp_host', 'mail_smtp_port', 'mail_smtp_encryption', 'mail_smtp_auth',
        'mail_smtp_user', 'mail_smtp_pass',
    ],
];

public const string SITENAME = 'JH CMS';
public const string SITEURL = 'http://jh.test';

public const string SITE_TZ = 'UTC'; //UTC - 0
public const string SUBFOLDER = ''; //specify subfolder name if your files are not in the root folder ( should be like, '/sub_folder_name/'), if the files are in root folder just leave it blank.
//public $SDIR = getcwd();
public const array SITECONFIG = [
'ttversion' => '1.0',
'SITENAME' => 'JH CMS',
'SITEEMAIL' => 'admin1@localhost',
'SITEURL' => self::SITEURL,
'URLNAME' => 'localhost',
'description' => 'Open Indexing and Search Engine',
'media_provider' => 'omdb',
'omdb_api_key' => '',
'tmdb_api_key' => '',
'omdb_cache_ttl' => 86400,
'sentry_dsn' => '',
'IMPORT_LOC' => "imports/", //location of imports
'IMAGE_FOLD' => "images/", //location of images
'TMB_FOLD' => "thumbnails/", //location of thumbnails
'THEME_LOC' => "themes/", //location of theme files, should be FOLDER/
'LOG_LOC' => "exports/Logs/",
'TORRENT_LOC' => "torrent/",
'botacc' => 4,
'captcha' => "internal", // internal,turnstile,hcaptcha
'captcha_turnstile_publickey' => 'key', //your site key from cloudflare
'captcha_turnstile_secretkey' => 'key',
'captcha_hcaptcha_publickey' => 'KEY',
'captcha_hcaptcha_secretkey' => 'KEY',
'login_max_attempts' => 5, // max wrong password attempts before locking password login (0 = disabled)
'hibp_password_check' => false,
'geoip_mmdb_path' => '',
'uploader_auto_promote' => false,
        'uploader_role_id' => 0,
'csp_enforce' => true,
'staff_require_2fa' => false,
'audit_alert_webhook' => '',
'audit_alert_email' => '',
'clamav_enabled' => false,
'clamav_socket' => '/run/clamav/clamd.ctl',
'report_auto_hide_threshold' => 3,
'signup_spam_guard' => true,
'disposable_email_domains' => '',
'search_tags_limit' => 20,
'search_tags_min_hits' => 2,
'search_tags_order' => 'popular',
'default_language' => 1,
'default_theme' => 2,
'site_effect' => 'none',
'site_effect_intensity' => 'medium',
'CHARSET' => "UTF-8",
'record_guest' => true, //i recommend to use google analytics or similar since internal tracking can cause huge load on server.(if you have a lot of traffic)
'record_guest_type' => 'redis', // db/redis(recommended)(cache type should be redis else the guests will not be recorded and count will be 0)
"cache_type" => "redis", //disk, redis, memcahed
"messenger_transport" => "auto", //auto, redis, doctrine
"cache_memcached_host" => "127.0.0.1",
"cache_memcached_port" => 11211,
"cache_redis_host" => '127.0.0.1',
"cache_redis_port" => 6379,
'cache_dir' => 'cache/',
"CACHE_PREFIX" => false,
"CACHE_PREFIX_NAME"	=> "JH",
"announce" => false, //if you are running a open tracker change it to true and make changes on announce_url.
'announce_url' => self::SITEURL."/announce",
'tracker_refresh' => 2,//tracker refresh interval
'MEMBERSONLY' => false,
'ALLOWEXTERNAL' => true,
'UPLOADERSONLY' => false,
'INVITEONLY' => false,
'ENABLEINVITES' => false,
'new_user_rank' => 1, //new registered user group id
'CONFIRMEMAIL' => true,
'ACONFIRM' => false,
'ANONYMOUSUPLOAD' => true,
'UPLOADSCRAPE' => true,
'torrent_downloads_enabled' => true,
'peer_health_enabled' => true,
'peer_health_history_enabled' => true,
'FORUMS' => true,
'FORUMS_GUESTREAD' => true,
'forum_topics_per_page' => 20,
'forum_replies_per_page' => 20,
"OLD_CENSOR" => false,
'maxusers' => '10000000',
'currency_symbol' => '$',
'res_uname' => ['administator','admin'], //reserved usernames
'min_uname' => 3,
'max_uname' => 25,
'torrent_dir' => 'imports',
'blocks_dir' => '/blocks',
'image_max_filesize' => 5, //in MB
'gallery_max_images_per_user' => 100,
'gallery_max_storage_mb' => 100,
'gallery_max_dimension' => 2560,
'gallery_auto_webp' => false,
'gallery_allowed_formats' => 'jpg,jpeg,png,gif,webp,avif',
'allowed_image_types' => ["image/gif" => ".gif","image/pjpeg" => ".jpg","image/jpeg" => ".jpg","image/jpg" => ".jpg","image/png" => ".png","image/webp" => ".webp","image/avif" => ".avif"],
'SITE_ONLINE' => true,
'OFFLINEMSG' => self::SITENAME.' is on maintenance, will be up soon.',
'max_torrent_size' => 5600,
'TORRENT_V2' => false,// disabled due to compatibility with open trackers/ scrape will not work
'TORRENT_HYBRID' => true, //allowed as they provide both v1 hash (can be used to scrape) and v2 hash
'WELCOMEPMON' => true,
'WELCOMEPMMSG' => 'Thank you for registering. check out our FAQ and rules.',
'SITENOTICEON' => false,
'SITENOTICE' => "Welcome To ".self::SITENAME,
'external_link_whitelist' => '',
'DISCLAIMERON' => false,
'disclaimer_text' => 'This site does not host any files. All content is provided by its users, who are solely responsible for what they share.',
'UPLOADRULES' => 'V2 Torrents are disabled & make sure your torrents are well-seeded for at least 2-3 days',
'LEFTNAV' => false,
'RIGHTNAV' => true,
'MIDDLENAV' => true,
'SHOUTBOX' => true,
'shoutbox_guest_read' => false,
'shoutbox_limit' => 20,
'shoutbox_max_length' => 300,
'shoutbox_cooldown' => 5,
'shoutbox_refresh' => 15,
'shoutbox_allow_bbcode' => true,
'shoutbox_announcement' => '',
'NEWSON' => true,
'DONATEON' => false,
'torrenttable_columns' => 'name,category,uploader,comments,size,added,seeders,leechers',
"torrenttable_expand" => "",
"ALLOW_EXT_IMAGE" => false,
"mail_type" => "php", //smtp/php
"mail_smtp_host" => "localhost",
"mail_smtp_port" => "25",
"mail_smtp_encryption" => PHPMailer::ENCRYPTION_STARTTLS, //PHPMailer::ENCRYPTION_STARTTLS
"mail_smtp_auth" => false,
"mail_smtp_user" => "",
"mail_smtp_pass" => "",
"cmtlim" => '5',
"wall_lim" => '7',
'sitol' => "3600",
'de_avatar' => "/static/images/default-avatar.svg",
"search_host" => "127.0.0.1",
"search_port" => 9308,
"search_index" => 'tortable',
"insert_announce" => false,//true will replace all trackers with the list in the system
"max_trackers" => NULL,//maximum allowed trackers, if you don't want to set any limit use null
"announce_list" => [
    "udp://tracker.opentrackr.org:1337/announce",
    "udp://open.demonii.com:1337/announce",
    "udp://open.stealth.si:80/announce",
    "udp://explodie.org:6969/announce",
    "udp://tracker.torrent.eu.org:451"
], //should be nested else the client will fail
'dead_announce_list' => [
    'udp://tracker.leechers-paradise.org:6969/announce',
    'udp://tracker.coppersurfer.tk:6969/announce'
],
'torrents_enabled' => true,
'community_enabled' => true,
'blog_enabled' => true,
'attachments_enabled' => true,
'attachment_max_size_mb' => 15,
'attachment_max_per_post' => 3,
'comments_enabled' => true,
'votes_enabled' => true,
'search_enabled' => true,
'registration_enabled' => true,
'rss_enabled' => true,
'api_enabled' => true,
'webpush_enabled' => false,
'webpush_vapid_subject' => 'mailto:admin@localhost',
'webpush_vapid_public_key' => '',
'webpush_vapid_private_key' => '',
"insert_comment" => true,
'reputation_rules' => [
    'blog_post' => ['points' => 10, 'daily_cap' => 30, 'enabled' => true],
    'comment' => ['points' => 2, 'daily_cap' => 20, 'enabled' => true],
    'torrent_upload' => ['points' => 5, 'daily_cap' => 50, 'enabled' => true],
    'thread' => ['points' => 3, 'daily_cap' => 15, 'enabled' => true],
    'forum_reply' => ['points' => 1, 'daily_cap' => 20, 'enabled' => true],
    'received_like' => ['points' => 1, 'daily_cap' => 25, 'enabled' => true],
    'received_dislike' => ['points' => -1, 'daily_cap' => null, 'enabled' => true],
],
'reputation_levels' => [
    1000 => 'Legend',
    500 => 'Veteran',
    200 => 'Trusted',
    50 => 'Regular',
    10 => 'Member',
    0 => 'Newcomer',
],
"torrent_comment" => "Torrent downloaded from ".self::SITEURL,
"insert_prefix_name" => true,
"prefix_name" => "[JH CMS]",
"RESULT_BLOG" => 30,
];

public const array GUESTS = [
'id' => '0',
'username' => 'guest',
'status' => '',
'added' => '',
'last_login' => '',
'last_access' => '',
'privacy' => 'normal',
'stylesheet' => '2',
'language' => '1',
'info' => '',
'class' => '8',
'avatar' => "",
'uploaded' => '',
'downloaded' => '',
'title' => '',
'enabled' => 'no',
'modcomment' => 'guest',
'gender' => '',
'warned' => 'no',
'forumbanned' => 'no',
'commentpm' => 'no',
'page' => '',
'tz' => 'UTC',
'hideshoutbox' => 'yes',
'staff' => 'no',
'blog' => 'no'
];

public static function isSensitiveKey(string $key): bool
{
    return $key === 'omdb_api_key'
        || $key === 'tmdb_api_key'
        || preg_match('/secret|pass(?:word)?|token|private.?key|credential|smtp_user/i', $key) === 1;
}

private static function configCacheFile(): string
{
    return dirname(__DIR__, 3) . '/cache/config/site_config.php';
}

private static function decryptSensitive(array $config): array
{
    foreach ($config as $key => $value) {
        if (is_string($value) && SecretBox::isEncrypted($value)) {
            $config[$key] = SecretBox::decrypt($value);
        }
    }
    return $config;
}

public static function siteConfig()
{
    if (self::$resolvedSiteConfig !== null) {
        return self::$resolvedSiteConfig;
    }

    $defaults = self::defaultSiteConfig();
    $schema = hash('xxh3', implode('|', array_keys($defaults)));
    $cacheFile = self::configCacheFile();
    if (is_file($cacheFile)) {
        $cached = @include $cacheFile;
        if (is_array($cached) && ($cached['_schema'] ?? null) === $schema && is_array($cached['config'] ?? null)) {
            return self::$resolvedSiteConfig = self::decryptSensitive($cached['config']);
        }
    }

    if (self::$loadingSiteConfig) {
        return $defaults;
    }

    self::$loadingSiteConfig = true;
    try {
        $db = new Dbexec(throwOnError: true);
        $rows = $db->run('SELECT setting_key, setting_value FROM app_config_settings', null, 'PAIRS');
        if (!is_array($rows)) {
            return self::$resolvedSiteConfig = $defaults;
        }

        $storedKeys = [];
        foreach ($rows as $key => $rawValue) {
            $key = (string) $key;
            if (array_key_exists($key, $defaults)) {
                $storedKeys[$key] = true;
            }
        }

        $missing = array_diff_key($defaults, $storedKeys);
        if ($missing !== []) {
            $placeholders = implode(', ', array_fill(0, count($missing), '(?, ?, ?)'));
            $bind = [];
            foreach ($missing as $key => $value) {
                $bind[] = $key;
                $bind[] = self::settingGroup((string) $key);
                $bind[] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            $db->run(
                "INSERT IGNORE INTO app_config_settings (setting_key, setting_group, setting_value) VALUES {$placeholders}",
                $bind,
                'EXEC'
            );
            $rows = $db->run('SELECT setting_key, setting_value FROM app_config_settings', null, 'PAIRS');
        }

        $config = $defaults;
        foreach (is_array($rows) ? $rows : [] as $key => $rawValue) {
            $key = (string) $key;
            if (!array_key_exists($key, $defaults)) {
                continue;
            }
            try {
                $value = json_decode((string) $rawValue, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                continue;
            }
            if (self::validConfigValue($defaults[$key], $value)) {
                $config[$key] = $value;
            }
        }

        \JH\Cache\PhpFileCache::write($cacheFile, ['_schema' => $schema, 'config' => $config], 'cfg_', 0600);

        return self::$resolvedSiteConfig = self::decryptSensitive($config);
    } catch (\Throwable) {
        return self::$resolvedSiteConfig = $defaults;
    } finally {
        self::$loadingSiteConfig = false;
    }
}

public static function defaultSiteConfig(): array
{
    return self::SITECONFIG + [
        'SITE_TZ' => self::SITE_TZ,
        'SUBFOLDER' => self::SUBFOLDER,
        'GUESTS' => self::GUESTS,
    ];
}

public static function settingsInGroup(string $group): array
{
    return self::SETTING_GROUPS[$group] ?? [];
}

public static function settingGroup(string $key): string
{
    foreach (self::SETTING_GROUPS as $group => $keys) {
        if (in_array($key, $keys, true)) {
            return $group;
        }
    }
    return 'other';
}

private static function validConfigValue(mixed $default, mixed $value): bool
{
    if ($default === null) {
        return $value === null || is_int($value);
    }
    if (is_float($default)) {
        return is_float($value) || is_int($value);
    }
    return get_debug_type($default) === get_debug_type($value);
}

public static function folder(): string
{
    if (\defined('APP_ROOT') && \is_string(\APP_ROOT) && \APP_ROOT !== '') {
        return rtrim(\APP_ROOT, '/\\') . '/';
    }
    $envRoot = $_ENV['APP_ROOT'] ?? getenv('APP_ROOT');
    if (\is_string($envRoot) && $envRoot !== '' && is_dir($envRoot)) {
        return rtrim($envRoot, '/\\') . '/';
    }
    return rtrim(dirname(__DIR__, 3), '/\\') . '/';
}

public static function publicFolder(): string
{
    $root = '';
    if (\defined('PUBLIC_ROOT') && \is_string(\PUBLIC_ROOT) && \PUBLIC_ROOT !== '') {
        $root = rtrim(\PUBLIC_ROOT, '/\\');
    } else {
        $envPub = $_ENV['PUBLIC_ROOT'] ?? getenv('PUBLIC_ROOT');
        if (\is_string($envPub) && $envPub !== '' && is_dir($envPub)) {
            $root = rtrim($envPub, '/\\');
        }
    }
    if ($root === '') {
        $docRoot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
        if ($docRoot !== '' && is_dir($docRoot)) {
            $root = $docRoot;
        }
    }
    if ($root === '') {
        $appRoot = rtrim(self::folder(), '/\\');
        if (is_dir($appRoot . '/public_html')) {
            $root = $appRoot . '/public_html';
        } elseif (is_dir(dirname($appRoot) . '/public_html')) {
            $root = dirname($appRoot) . '/public_html';
        } else {
            $root = $appRoot;
        }
    }

    $subfolder = trim((string) (self::siteConfig()['SUBFOLDER'] ?? ''), '/\\');
    return $subfolder === '' ? $root . '/' : $root . '/' . $subfolder . '/';
}

public static function guests()
{
    return self::siteConfig()['GUESTS'];
}

public static function featureEnabled(string $key): bool
{
    return (bool) (self::siteConfig()[$key] ?? true);
}

/**
 * Persist a single setting to `app_config_settings` and reset the cached config snapshot.
 */
public static function set(\JH\DB\Dbexec $db, string $key, string $group, mixed $value, ?int $updatedBy = null): void
{
    $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $db->run(
        'INSERT INTO app_config_settings (setting_key, setting_group, setting_value, updated_by)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
             setting_group = VALUES(setting_group),
             setting_value = VALUES(setting_value),
             updated_by = VALUES(updated_by),
             updated_at = CURRENT_TIMESTAMP',
        [$key, $group, $encoded === false ? 'null' : $encoded, $updatedBy]
    );
    self::reset();
}

/** Clears the in-memory and OPcache file config snapshot so workers and requests pick up fresh settings. */
public static function reset(): void
{
    self::$resolvedSiteConfig = null;
    $cacheFile = self::configCacheFile();
    if (is_file($cacheFile)) {
        @unlink($cacheFile);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($cacheFile, true);
        }
    }
}

}
//die("You didn't edit your config correctly."); // You MUST remove this line
