<?php
declare(strict_types=1);

use Dotenv\Dotenv;
use JH\Cache\PhpFileCache;
use JH\Common\Config;
use JH\Log;

if (!defined('BASEPATH')) {
    define('BASEPATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
}
if (!defined('BACKEND')) {
    define('BACKEND', __DIR__);
}

require_once BACKEND . '/vendor/autoload.php';

// Load environment variables from DB.env (with OPcache PHP cache in cache/config/env.cache.php)
try {
    $envFile = __DIR__ . '/DB.env';
    $envCacheFile = BASEPATH . 'cache/config/env.cache.php';
    $envMtime = @filemtime($envFile);
    $envSize = @filesize($envFile);
    $loadedFromCache = false;

    if ($envMtime !== false && $envSize !== false && is_file($envCacheFile)) {
        $cachedEnv = @include $envCacheFile;
        if (
            \is_array($cachedEnv)
            && ($cachedEnv['mtime'] ?? null) === $envMtime
            && ($cachedEnv['size'] ?? null) === $envSize
            && \is_array($cachedEnv['vars'] ?? null)
        ) {
            foreach ($cachedEnv['vars'] as $envKey => $envVal) {
                if (\is_string($envKey) && \is_string($envVal) && !\array_key_exists($envKey, $_ENV) && !\array_key_exists($envKey, $_SERVER)) {
                    $_ENV[$envKey] = $envVal;
                    $_SERVER[$envKey] = $envVal;
                    if (getenv($envKey) === false) {
                        putenv("{$envKey}={$envVal}");
                    }
                }
            }
            $loadedFromCache = true;
        }
    }

    if (!$loadedFromCache) {
        $dbconfig = Dotenv::createImmutable(__DIR__, 'DB.env');
        $loadedVars = $dbconfig->safeLoad();
        if ($envMtime !== false && $envSize !== false && \is_array($loadedVars)) {
            PhpFileCache::write(
                $envCacheFile,
                ['mtime' => $envMtime, 'size' => $envSize, 'vars' => $loadedVars],
                'env_',
                0600
            );
        }
    }
} catch (Throwable $e) {
    error_log('[bootstrap] Configuration failed to load: ' . $e->getMessage());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Configuration failed to load\n");
        exit(1);
    }
    http_response_code(500);
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
    }
    exit('Configuration failed to load');
}

if (!defined('APP_DEBUG')) {
    $rawDebug = $_ENV['APP_DEBUG'] ?? (getenv('APP_DEBUG') !== false ? getenv('APP_DEBUG') : false);
    define('APP_DEBUG', filter_var($rawDebug, FILTER_VALIDATE_BOOL));
}

error_reporting(APP_DEBUG ? E_ALL : (E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED));
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('display_startup_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');

$site_config = Config::siteConfig();

if (APP_DEBUG && PHP_SAPI !== 'cli' && class_exists(\Tracy\Debugger::class)) {
    try {
        $tracyLogDir = BASEPATH . rtrim((string) ($site_config['LOG_LOC'] ?? 'exports/Logs/'), '/\\');
        if (!is_dir($tracyLogDir)) {
            @mkdir($tracyLogDir, 0755, true);
        }
        \Tracy\Debugger::enable(\Tracy\Debugger::Development, $tracyLogDir);
    } catch (Throwable) {
    }
} elseif (!APP_DEBUG && PHP_SAPI !== 'cli') {
    try {
        Log::shared()->registerErrorHandlers();
    } catch (Throwable) {
    }
}

$tz = trim((string) ($site_config['SITE_TZ'] ?? 'UTC'));
try {
    date_default_timezone_set($tz !== '' ? $tz : 'UTC');
} catch (Throwable) {
    date_default_timezone_set('UTC');
}
