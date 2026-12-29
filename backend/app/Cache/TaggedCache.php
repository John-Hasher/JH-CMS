<?php
declare(strict_types=1);

namespace JH\Cache;

use JH\Common\Config;
use JH\Init\Init;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;
use Symfony\Component\Cache\Adapter\FilesystemTagAwareAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Tag-aware PSR-6 / Contract cache backed by Redis when available or FilesystemTagAwareAdapter.
 */
final class TaggedCache
{
    private static (TagAwareAdapterInterface&CacheInterface)|null $adapter = null;

    public static function adapter(): TagAwareAdapterInterface&CacheInterface
    {
        if (self::$adapter !== null) {
            return self::$adapter;
        }

        $cfg = Config::siteConfig();
        $ns = !empty($cfg['CACHE_PREFIX']) && !empty($cfg['CACHE_PREFIX_NAME'])
            ? preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $cfg['CACHE_PREFIX_NAME']) . '_tag'
            : 'jh_tag';

        try {
            $redis = Init::cache()->redisObj();
            if ($redis instanceof \Redis) {
                $l1 = new ArrayAdapter(defaultLifetime: 60, deepClone: false, maxItems: 256);
                $l2 = new RedisAdapter($redis, $ns, 3600);
                $tiers = [$l1];
                $apcuCliOk = PHP_SAPI !== 'cli' || filter_var(\ini_get('apc.enable_cli'), FILTER_VALIDATE_BOOL);
                if ($apcuCliOk && ApcuAdapter::isSupported()) {
                    $tiers[] = new ApcuAdapter($ns, 300);
                }
                $tiers[] = $l2;
                $tagsPool = new RedisAdapter($redis, $ns . '_tags', 0);
                return self::$adapter = new TagAwareAdapter(new ChainAdapter($tiers), $tagsPool);
            }
        } catch (\Throwable) {
        }

        $dir = rtrim(Config::folder(), '/\\') . '/cache/tagged';
        return self::$adapter = new FilesystemTagAwareAdapter($ns, 3600, $dir);
    }

    /**
     * @param list<string> $tags
     * @param callable():mixed $compute
     */
    public static function remember(string $key, array $tags, int $ttl, callable $compute): mixed
    {
        $safeKey = hash('xxh3', $key);
        $ttl = max(1, $ttl);
        try {
            return self::adapter()->get($safeKey, static function (ItemInterface $item) use ($tags, $ttl, $compute): mixed {
                $item->expiresAfter($ttl);
                if ($tags !== []) {
                    $item->tag(array_values(array_unique(array_filter($tags, static fn($t): bool => $t !== ''))));
                }
                return $compute();
            });
        } catch (\Throwable) {
            return $compute();
        }
    }

    /** @param list<string> $tags */
    public static function invalidateTags(array $tags): bool
    {
        $tags = array_values(array_unique(array_filter($tags, static fn($t): bool => $t !== '')));
        if ($tags === []) {
            return true;
        }
        try {
            return self::adapter()->invalidateTags($tags);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function clear(): bool
    {
        try {
            $ok = self::adapter()->clear();
            self::$adapter = null;
            return $ok;
        } catch (\Throwable) {
            self::$adapter = null;
            return false;
        }
    }

    public static function resetInstance(): void
    {
        self::$adapter = null;
    }
}
