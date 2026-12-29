<?php
declare(strict_types=1);

/**
 * FrankenPHP Worker Mode entrypoint.
 * Keeps OPcache, Composer autoload, Config, Latte, and router warm across HTTP requests.
 * See docs/frankenphp.md for Caddyfile configuration.
 */

require __DIR__ . '/bootstrap.php';

use JH\Common\Config;
use JH\Routes\Load;

ignore_user_abort(true);

// Warm immutable/shared state once before handling requests
Config::site_config();
Load::$cacheFile = __DIR__ . '/../cache/router/routes.cache';
Load::$debug = APP_DEBUG;
Load::buildDispatcher();

$handler = static function (): void {
    $_SERVER['REQUEST_TIME_FLOAT'] ??= microtime(true);
    try {
        require __DIR__ . '/../index.php';
    } catch (\Throwable $e) {
        error_log('frankenphp worker: ' . $e->getMessage());
        if (!headers_sent()) {
            http_response_code(500);
        }
    } finally {
        \JH\Http::reset();
        \JH\Torrent\Category::resetMemoryCache();
    }
};

$maxRequests = (int) ($_ENV['MAX_REQUESTS'] ?? (getenv('MAX_REQUESTS') ?: 500));
for ($nbRequests = 0; !$maxRequests || $nbRequests < $maxRequests; ++$nbRequests) {
    $keepRunning = \frankenphp_handle_request($handler);
    gc_collect_cycles();
    if (!$keepRunning) {
        break;
    }
}
