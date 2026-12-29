<?php
declare(strict_types=1);

namespace JH\Common;

/**
 * Factory selecting either OMDb or TMDB metadata client based on site configuration (`media_provider`).
 */
final class MediaMetadata
{
    public static function provider(?array $config = null): string
    {
        $config ??= Config::siteConfig();
        $selected = strtolower(trim((string) ($config['media_provider'] ?? 'omdb')));
        return $selected === 'tmdb' ? 'tmdb' : 'omdb';
    }

    public static function client(?array $config = null): Omdb|Tmdb
    {
        $config ??= Config::siteConfig();
        return self::provider($config) === 'tmdb'
            ? new Tmdb(config: $config)
            : new Omdb(config: $config);
    }
}
