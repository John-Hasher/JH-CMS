<?php
declare(strict_types=1);

namespace JH\Security;

use JH\Common\Config;
use JH\Init\Init;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\CacheStorage;

/**
 * Sliding-window rate limiter powered by symfony/rate-limiter.
 * Uses RedisAdapter when Redis is online and falls back to FilesystemAdapter,
 * failing open on storage errors so transient outages never lock out visitors.
 */
final class RateLimiter
{
    private static ?CacheStorage $storage = null;

    private static function storage(): CacheStorage
    {
        if (self::$storage !== null) {
            return self::$storage;
        }
        try {
            $redis = Init::cache()->redisObj();
            if ($redis instanceof \Redis) {
                return self::$storage = new CacheStorage(new RedisAdapter($redis, 'jh_rl', 3600));
            }
        } catch (\Throwable) {
        }
        $dir = rtrim(Config::folder(), '/\\') . '/cache';
        return self::$storage = new CacheStorage(new FilesystemAdapter('jh_rl', 3600, $dir));
    }

    /**
     * @return array{allowed:bool,remaining:int,retryAfter:int}
     */
    public static function hit(string $bucket, int $max, int $windowSeconds, string $identifier): array
    {
        $max = max(1, $max);
        $windowSeconds = max(1, $windowSeconds);

        try {
            $factory = new RateLimiterFactory([
                'id'       => 'jh_' . hash('xxh3', $bucket),
                'policy'   => 'sliding_window',
                'limit'    => $max,
                'interval' => $windowSeconds . ' seconds',
            ], self::storage());

            $limit = $factory->create(hash('sha256', $identifier))->consume(1);
            $retryAfter = $limit->isAccepted()
                ? 0
                : max(1, $limit->getRetryAfter()->getTimestamp() - time());

            return [
                'allowed'    => $limit->isAccepted(),
                'remaining'  => max(0, $limit->getRemainingTokens()),
                'retryAfter' => $retryAfter,
            ];
        } catch (\Throwable) {
            return ['allowed' => true, 'remaining' => $max, 'retryAfter' => 0];
        }
    }

    public static function resetStorage(): void
    {
        self::$storage = null;
    }
}
