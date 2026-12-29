<?php
declare(strict_types=1);

/**
 * CLI-only cache clear & optional pre-warm script.
 * Usage:
 *   php bin/cache_clear.php            # clear & warm caches
 *   php bin/cache_clear.php --no-warm  # clear only
 */

use JH\Common\Config;
use JH\Staff\Panel\Panel;
use JH\Theme\Functions;
use JH\Theme\Layout;
use Latte\Engine;
use Latte\Loaders\FileLoader;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$warm = !in_array('--no-warm', $argv ?? [], true);

$root = dirname(__DIR__);
$cacheDir = $root . '/cache';

$removed = 0;

$removeFile = static function (string $path) use (&$removed): void {
    if (is_file($path) && @unlink($path)) {
        $removed++;
    }
};

$removeDirContents = static function (string $dir) use (&$removed): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $entry) {
        if (!$entry instanceof SplFileInfo) {
            continue;
        }
        $path = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            @rmdir($path);
        } elseif (@unlink($path)) {
            $removed++;
        }
    }
};

// 1. Router caches
foreach (glob($cacheDir . '/router/routes.cache*') ?: [] as $file) {
    $removeFile($file);
}
$removeFile($cacheDir . '/router/staff_sections.php');

// 2. Config / env caches
$removeFile($cacheDir . '/config/site_config.php');
$removeFile($cacheDir . '/config/env.cache.php');

// 3. Compiled Latte templates
$removeDirContents($cacheDir . '/latte');

echo sprintf("Cleared %d cache file(s).\n", $removed);

if (!$warm) {
    exit(0);
}

// Bootstrap only after stale caches are removed so fresh config/routes are built
require $root . '/backend/bootstrap.php';

Config::reset();
Config::siteConfig();
echo "Warmed config cache.\n";

if (class_exists(Panel::class) && method_exists(Panel::class, 'sections')) {
    $sections = Panel::sections();
    echo sprintf("Warmed staff sections cache (%d sections).\n", count($sections));
}

$compiled = 0;
$viewDir = $root . '/view';
$latte = new Engine();
$latte->setCacheDirectory($cacheDir . '/latte');
$latte->setAutoRefresh(false);
$latte->setLoader(new FileLoader($viewDir));
(new Functions())->register($latte);
(new Layout(['offline.latte']))->register($latte);

if (is_dir($viewDir)) {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($viewDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $entry) {
        if (!$entry instanceof SplFileInfo || !$entry->isFile()) {
            continue;
        }
        if ($entry->getExtension() !== 'latte') {
            continue;
        }
        $rel = str_replace('\\', '/', substr($entry->getPathname(), strlen($viewDir) + 1));
        try {
            $latte->warmupCache($rel);
            $compiled++;
        } catch (Throwable $e) {
            fwrite(STDERR, sprintf("Latte warmup skipped %s: %s\n", $rel, $e->getMessage()));
        }
    }
}
echo sprintf("Warmed %d Latte template(s).\n", $compiled);
exit(0);
