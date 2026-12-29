<?php
/**
 * PHP OPcache preloading script for production (php.ini: opcache.preload=/path/to/backend/opcache_preload.php).
 * Pre-compiles hot application, routing, HTTP, and template engine classes into shared OPcache memory.
 */
declare(strict_types=1);

if (!function_exists('opcache_compile_file')) {
    return;
}

$base = __DIR__;
$composerDir = $base . '/vendor/composer';
if (is_file($composerDir . '/ClassLoader.php')) {
    require_once $composerDir . '/ClassLoader.php';
    $loader = new \Composer\Autoload\ClassLoader($base . '/vendor');
    if (is_file($composerDir . '/autoload_psr4.php')) {
        foreach (require $composerDir . '/autoload_psr4.php' as $prefix => $paths) {
            $loader->setPsr4($prefix, $paths);
        }
    }
    if (is_file($composerDir . '/autoload_classmap.php')) {
        $classMap = require $composerDir . '/autoload_classmap.php';
        if (is_array($classMap)) {
            $loader->addClassMap($classMap);
        }
    }
    $loader->register(false);
    class_exists(\Monolog\Handler\AbstractProcessingHandler::class);
}

$files = [
    $base . '/app/Http.php',
    $base . '/app/Language.php',
    $base . '/app/Log.php',
    $base . '/app/Common/Config.php',
    $base . '/app/Common/Time.php',
    $base . '/app/DB/Dbconn.php',
    $base . '/app/DB/Dbexec.php',
    $base . '/app/Cache/Cache.php',
    $base . '/app/Cache/PhpFileCache.php',
    $base . '/app/Cache/TaggedCache.php',
    $base . '/app/Init/Init.php',
    $base . '/app/Routes/Load.php',
    $base . '/app/Routes/BaseController.php',
    $base . '/app/Routes/Route.php',
    $base . '/app/Routes/RouteGroup.php',
    $base . '/app/Routes/RateLimit.php',
    $base . '/app/Routes/FeatureFlag.php',
    $base . '/app/Routes/RequireLogin.php',
    $base . '/app/Routes/RequirePermission.php',
    $base . '/app/Routes/VerifyAjaxCsrf.php',
    $base . '/app/Security/RateLimiter.php',
    $base . '/app/Security/ApiKeyService.php',
    $base . '/app/Security/BotDetector.php',
    $base . '/app/Security/Csrf.php',
    $base . '/app/Security/InputValidator.php',
    $base . '/app/Security/IpGuard.php',
    $base . '/app/Security/SecretBox.php',
    $base . '/app/Security/SessionGuard.php',
    $base . '/app/Security/SessionRegistry.php',
    $base . '/app/Auth/Auth.php',
    $base . '/app/Network/Network.php',
    $base . '/app/Misc/Misc.php',
    $base . '/app/User/AccountControl.php',
    $base . '/app/User/NotificationService.php',
    $base . '/app/Chat/Chat.php',
    $base . '/app/Common/MediaMetadata.php',
    $base . '/app/Theme/SiteGate.php',
    $base . '/app/Theme/Template.php',
    $base . '/app/Theme/View.php',
    $base . '/app/Theme/Globals.php',
    $base . '/app/Theme/Functions.php',
    $base . '/app/Theme/Layout.php',
    $base . '/app/User/User.php',
    $base . '/app/User/Permissions.php',
    $base . '/app/Torrent/Category.php',
    $base . '/app/Torrent/View.php',
    $base . '/app/Torrent/BookmarkService.php',
    $base . '/app/Torrent/ReleaseNameParser.php',
    $base . '/app/Search/Search.php',
    $base . '/app/Page/TorrentTable.php',
    $base . '/app/Page/ViewFormat.php',
    $base . '/app/Page/Pagination.php',
];

foreach ($files as $file) {
    if (is_file($file)) {
        try {
            require_once $file;
        } catch (\Throwable) {
        }
    }
}
