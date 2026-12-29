<?php
declare(strict_types=1);

namespace JH\Common;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;

/**
 * Flysystem-backed storage abstraction over the site's imports/ subtrees.
 */
final class Storage
{
    /** @var array<string, FilesystemOperator> */
    private static array $disks = [];

    public static function imports(): FilesystemOperator
    {
        $cfg = Config::siteConfig();
        $root = rtrim(Config::folder(), '/\\') . '/' . trim((string) ($cfg['IMPORT_LOC'] ?? 'imports/'), '/\\');
        return self::local('imports', $root);
    }

    public static function torrents(): FilesystemOperator
    {
        $cfg = Config::siteConfig();
        $root = rtrim(Config::folder(), '/\\')
            . '/' . trim((string) ($cfg['IMPORT_LOC'] ?? 'imports/'), '/\\')
            . '/' . trim((string) ($cfg['TORRENT_LOC'] ?? 'torrent/'), '/\\');
        return self::local('torrents', $root);
    }

    public static function images(): FilesystemOperator
    {
        $cfg = Config::siteConfig();
        $root = rtrim(Config::folder(), '/\\')
            . '/' . trim((string) ($cfg['IMPORT_LOC'] ?? 'imports/'), '/\\')
            . '/' . trim((string) ($cfg['IMAGE_FOLD'] ?? 'images/'), '/\\');
        return self::local('images', $root);
    }

    public static function thumbnails(): FilesystemOperator
    {
        $cfg = Config::siteConfig();
        $root = rtrim(Config::folder(), '/\\')
            . '/' . trim((string) ($cfg['IMPORT_LOC'] ?? 'imports/'), '/\\')
            . '/' . trim((string) ($cfg['TMB_FOLD'] ?? 'thumbnails/'), '/\\');
        return self::local('thumbnails', $root);
    }

    private static function local(string $key, string $directory): FilesystemOperator
    {
        if (isset(self::$disks[$key])) {
            return self::$disks[$key];
        }
        if (!is_dir($directory)) {
            @mkdir($directory, 0750, true);
        }
        return self::$disks[$key] = new Filesystem(new LocalFilesystemAdapter($directory));
    }

    public static function reset(): void
    {
        self::$disks = [];
    }
}
