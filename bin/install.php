<?php
declare(strict_types=1);

/**
 * Guided CLI installer for JH CMS.
 *
 * Interactive usage:
 *   php bin/install.php
 *
 * Non-interactive usage:
 *   php bin/install.php --non-interactive \
 *     --db-host=127.0.0.1 --db-user=jh --db-pass=secret --db-name=jh \
 *     --site-name="JH CMS" --site-url="http://localhost:8080" \
 *     --torrents=yes --cache=disk --search-host=127.0.0.1 --search-port=9308 \
 *     --admin-user=admin --admin-email=admin@example.com --admin-pass=ChangeMe123!
 */

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Search\ContentSearch;
use JH\Search\Search;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = getopt('', [
    'non-interactive',
    'force-env',
    'force-schema',
    'db-host:',
    'db-user:',
    'db-pass:',
    'db-name:',
    'site-name:',
    'site-url:',
    'torrents:',
    'cache:',
    'redis-host:',
    'redis-port:',
    'search-host:',
    'search-port:',
    'admin-user:',
    'admin-email:',
    'admin-pass:',
    'help',
]);

if (isset($options['help'])) {
    echo <<<TEXT
JH CMS Guided CLI Installer

Usage:
  php bin/install.php [options]

Options:
  --non-interactive        Run without interactive prompts (uses flags/defaults)
  --force-env              Overwrite existing backend/DB.env
  --force-schema           Re-import database/schema.sql even if tables exist
  --db-host=HOST           Database host (default: 127.0.0.1)
  --db-user=USER           Database user (default: root)
  --db-pass=PASS           Database password (default: empty)
  --db-name=NAME           Database name (default: jh_cms)
  --site-name=NAME         Site title (default: JH CMS)
  --site-url=URL           Public base URL (default: http://localhost:8080)
  --torrents=yes|no        Enable BitTorrent module (default: yes)
  --cache=disk|redis       Cache driver (default: disk)
  --redis-host=HOST        Redis host (default: 127.0.0.1)
  --redis-port=PORT        Redis port (default: 6379)
  --search-host=HOST       Manticore Search host (default: 127.0.0.1)
  --search-port=PORT       Manticore Search HTTP port (default: 9308)
  --admin-user=USER        Initial admin username
  --admin-email=EMAIL      Initial admin email
  --admin-pass=PASS        Initial admin password (min 8 characters)
  --help                   Show this help message

TEXT;
    exit(0);
}

$nonInteractive = isset($options['non-interactive']);
$forceEnv = isset($options['force-env']);
$forceSchema = isset($options['force-schema']);

$root = dirname(__DIR__);
$envFile = $root . '/backend/DB.env';
$envCacheFile = $root . '/cache/config/env.cache.php';
$schemaFile = $root . '/database/schema.sql';

$say = static function (string $msg): void {
    echo $msg . "\n";
};

$fail = static function (string $msg): never {
    fwrite(STDERR, "[ERROR] {$msg}\n");
    exit(1);
};

$prompt = static function (string $label, string $default = '', bool $secret = false) use ($nonInteractive): string {
    if ($nonInteractive) {
        return $default;
    }
    $suffix = $default !== '' ? " [{$default}]" : '';
    echo "{$label}{$suffix}: ";
    if ($secret && PHP_OS_FAMILY !== 'Windows' && function_exists('shell_exec')) {
        $stty = trim((string) @shell_exec('stty -g'));
        @shell_exec('stty -echo');
        $line = fgets(STDIN);
        if ($stty !== '') {
            @shell_exec('stty ' . escapeshellarg($stty));
        }
        echo "\n";
    } else {
        $line = fgets(STDIN);
    }
    $val = trim((string) $line);
    return $val !== '' ? $val : $default;
};

$say('=== JH CMS Guided Installer ===');
$say('');

// 1. Environment checks
$say('[1/6] Checking PHP runtime & extensions...');
if (version_compare(PHP_VERSION, '8.5.0', '<')) {
    $fail('PHP 8.5.0 or higher is required (found ' . PHP_VERSION . ').');
}
$requiredExts = ['pdo_mysql', 'sodium', 'gd', 'mbstring', 'intl', 'openssl', 'fileinfo'];
$missingExts = [];
foreach ($requiredExts as $ext) {
    if (!extension_loaded($ext)) {
        $missingExts[] = $ext;
    }
}
if ($missingExts !== []) {
    $fail('Missing required PHP extension(s): ' . implode(', ', $missingExts));
}
foreach (['redis', 'zip'] as $optExt) {
    if (!extension_loaded($optExt)) {
        $say("  [warn] Optional extension '{$optExt}' is not loaded.");
    }
}

foreach (['cache/config', 'cache/router', 'cache/latte', 'cache/queries', 'exports/Logs', 'imports'] as $dir) {
    $full = $root . '/' . $dir;
    if (!is_dir($full) && !@mkdir($full, 0750, true) && !is_dir($full)) {
        $fail("Could not create writable directory: {$dir}");
    }
}
$say('  [ok] PHP ' . PHP_VERSION . ', required extensions, and directories ready.');
$say('');

// 2. Collect & write backend/DB.env
$say('[2/6] Configuring environment (backend/DB.env)...');
$writeEnv = !is_file($envFile) || $forceEnv;
if (is_file($envFile) && !$forceEnv && !$nonInteractive) {
    $ans = strtolower($prompt('backend/DB.env already exists. Overwrite?', 'no'));
    $writeEnv = in_array($ans, ['y', 'yes'], true);
}

$dbHost = (string) ($options['db-host'] ?? $prompt('Database host', '127.0.0.1'));
$dbUser = (string) ($options['db-user'] ?? $prompt('Database user', 'root'));
$dbPass = (string) ($options['db-pass'] ?? $prompt('Database password', '', true));
$dbName = (string) ($options['db-name'] ?? $prompt('Database name', 'jh_cms'));

$siteName = (string) ($options['site-name'] ?? $prompt('Site name', 'JH CMS'));
$siteUrl = rtrim((string) ($options['site-url'] ?? $prompt('Site URL', 'http://localhost:8080')), '/');
$torrentsRaw = strtolower((string) ($options['torrents'] ?? $prompt('Enable BitTorrent module? (yes/no)', 'yes')));
$torrentsEnabled = in_array($torrentsRaw, ['y', 'yes', '1', 'true'], true);

$cacheDriver = strtolower((string) ($options['cache'] ?? $prompt('Cache driver (disk/redis)', 'disk')));
if (!in_array($cacheDriver, ['disk', 'redis'], true)) {
    $cacheDriver = 'disk';
}
$redisHost = (string) ($options['redis-host'] ?? ($cacheDriver === 'redis' ? $prompt('Redis host', '127.0.0.1') : '127.0.0.1'));
$redisPort = (int) ($options['redis-port'] ?? ($cacheDriver === 'redis' ? $prompt('Redis port', '6379') : '6379'));

$searchHost = (string) ($options['search-host'] ?? $prompt('Manticore Search host', '127.0.0.1'));
$searchPort = (int) ($options['search-port'] ?? $prompt('Manticore Search HTTP port', '9308'));

if ($writeEnv) {
    $appKey = 'base64:' . base64_encode(random_bytes(32));
    $escapeEnv = static function (string $v): string {
        if ($v === '' || preg_match('/[\s#"\'\\\\]/', $v) === 1) {
            return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
        }
        return $v;
    };
    $envLines = [
        '# Generated by bin/install.php',
        'DB_HOST=' . $escapeEnv($dbHost),
        'DB_USER=' . $escapeEnv($dbUser),
        'DB_PASS=' . $escapeEnv($dbPass),
        'DB_NAME=' . $escapeEnv($dbName),
        'DB_EXT=mysql',
        'DB_CHARSET=utf8mb4',
        '',
        'APP_DEBUG=false',
        'APP_KEY=' . $appKey,
        '',
        '#TRUSTED_PROXIES=127.0.0.1,::1',
        '#TRUSTED_HOSTS=^localhost$,^127\\.0\\.0\\.1$',
        '',
    ];
    if (@file_put_contents($envFile, implode("\n", $envLines), LOCK_EX) === false) {
        $fail('Failed to write backend/DB.env');
    }
    @chmod($envFile, 0600);
    if (is_file($envCacheFile)) {
        @unlink($envCacheFile);
    }
    $say('  [ok] Wrote backend/DB.env with a new APP_KEY (mode 0600).');
} else {
    $say('  [ok] Keeping existing backend/DB.env.');
}
$say('');

// 3. Test DB connection & import schema
$say('[3/6] Connecting to database & checking schema...');
try {
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbName);
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    $fail('Database connection failed: ' . $e->getMessage());
}

$hasUsersTable = (bool) $pdo->query("SHOW TABLES LIKE 'users'")->fetchColumn();
if (!$hasUsersTable || $forceSchema) {
    if (!is_file($schemaFile)) {
        $fail('database/schema.sql not found.');
    }
    $sql = file_get_contents($schemaFile);
    if ($sql === false) {
        $fail('Could not read database/schema.sql');
    }
    $say('  Importing database/schema.sql...');
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0;');
    $pdo->exec($sql);
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1;');
    $say('  [ok] Schema imported.');
} else {
    $say('  [ok] Database schema already present (use --force-schema to re-import).');
}
$say('');

// 4. Bootstrap application & persist initial site settings
$say('[4/6] Saving initial site configuration...');
require_once $root . '/backend/bootstrap.php';

$db = new Dbexec(true);
if (!$hasUsersTable || $forceSchema) {
    $recorded = (new \JH\DB\Migrator(\JH\DB\Dbconn::getConnection(), $root . '/database/migrations'))->recordAllApplied();
    $say("  [ok] Recorded {$recorded} baseline migration(s) in schema_migrations.");
}
Config::set($db, 'SITENAME', 'general', $siteName);
Config::set($db, 'SITEURL', 'general', $siteUrl);
Config::set($db, 'torrents_enabled', 'features', $torrentsEnabled);
Config::set($db, 'cache_type', 'cache', $cacheDriver);
Config::set($db, 'redis_host', 'cache', $redisHost);
Config::set($db, 'redis_port', 'cache', $redisPort);
Config::set($db, 'search_host', 'search', $searchHost);
Config::set($db, 'search_port', 'search', $searchPort);
Config::reset();
$say('  [ok] Saved site settings to app_config_settings.');
$say('');

// 5. Create initial Administrator account
$say('[5/6] Setting up Administrator account...');
$existingAdmins = (int) $db->run('SELECT COUNT(*) FROM users WHERE class = 7', null, 'COUNT');
$adminUser = trim((string) ($options['admin-user'] ?? ''));
$adminEmail = trim((string) ($options['admin-email'] ?? ''));
$adminPass = (string) ($options['admin-pass'] ?? '');

if ($existingAdmins === 0 || ($adminUser !== '' && $adminEmail !== '' && $adminPass !== '')) {
    if ($adminUser === '') {
        $adminUser = $prompt('Admin username', 'admin');
    }
    if ($adminEmail === '') {
        $adminEmail = $prompt('Admin email', 'admin@example.com');
    }
    if ($adminPass === '') {
        $adminPass = $prompt('Admin password (min 8 chars)', '', true);
    }

    if (mb_strlen($adminUser) < 3 || mb_strlen($adminUser) > 40) {
        $fail('Admin username must be between 3 and 40 characters.');
    }
    if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        $fail('Admin email is not valid.');
    }
    if (strlen($adminPass) < 8) {
        $fail('Admin password must be at least 8 characters.');
    }

    $taken = (int) $db->run('SELECT COUNT(*) FROM users WHERE username = ?', [$adminUser], 'COUNT');
    if ($taken > 0) {
        $say("  [skip] User '{$adminUser}' already exists.");
    } else {
        $now = gmdate('Y-m-d H:i:s');
        $uid = (int) $db->run(
            "INSERT INTO users (username, email, status, added, verified, last_access, stylesheet, language, class, ip)
             VALUES (?, ?, 'confirmed', ?, ?, ?, 1, '1', 7, '127.0.0.1')",
            [$adminUser, $adminEmail, $now, $now, $now],
            'ID'
        );
        if ($uid <= 0) {
            $fail('Failed to create administrator account.');
        }
        $hash = password_hash($adminPass, PASSWORD_ARGON2ID);
        $db->run('INSERT INTO auth (id, password, token) VALUES (?, ?, NULL)', [$uid, $hash]);
        $say("  [ok] Created Administrator user '{$adminUser}' (id={$uid}).");
    }
} else {
    $say("  [skip] Found {$existingAdmins} existing Administrator account(s).");
}
$say('');

// 6. Initialize Manticore Search indexes if reachable
$say('[6/6] Checking Manticore Search & warming caches...');
try {
    $search = new Search('', '', true);
    if ($search->checkConnection()) {
        $contentSearch = new ContentSearch($db);
        if ($contentSearch->checkConnection()) {
            if (!$contentSearch->tableExists()) {
                $contentSearch->createTable();
            }
            $indexed = $contentSearch->reindexAll();
            $say("  [ok] Manticore Search reachable; content index ready ({$indexed} doc(s)).");
        }
    } else {
        $say('  [warn] Manticore Search is not reachable at ' . $searchHost . ':' . $searchPort . ' (start it and reindex from Staff Panel).');
    }
} catch (Throwable $e) {
    $say('  [warn] Skipped Manticore initialization: ' . $e->getMessage());
}

$cacheClear = $root . '/bin/cache_clear.php';
if (is_file($cacheClear)) {
    passthru(escapeshellarg(PHP_BINARY) . ' -d display_startup_errors=0 ' . escapeshellarg($cacheClear));
}

$say('');
$say('=== Installation Complete ===');
$say('Site URL:      ' . $siteUrl);
$say('Worker cmd:    php bin/process.php');
$say('Next step:     Sign in and review Staff Panel -> Site Config & Security.');
