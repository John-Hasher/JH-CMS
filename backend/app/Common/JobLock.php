<?php
declare(strict_types=1);

namespace JH\Common;

use JH\Init\Init;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\RedisStore;

/**
 * Distributed non-blocking execution lock for scheduled and background worker tasks.
 * Uses RedisStore when Redis is online, falling back seamlessly to FlockStore.
 */
final class JobLock
{
    private static ?LockFactory $factory = null;

    public static function factory(): LockFactory
    {
        if (self::$factory !== null) {
            return self::$factory;
        }

        try {
            $redis = Init::cache()->redisObj();
            if ($redis instanceof \Redis) {
                return self::$factory = new LockFactory(new RedisStore($redis));
            }
        } catch (\Throwable) {
        }

        $lockDir = rtrim(Config::folder(), '/\\') . '/cache/locks';
        if (!is_dir($lockDir)) {
            @mkdir($lockDir, 0755, true);
        }
        return self::$factory = new LockFactory(new FlockStore($lockDir));
    }

    /**
     * Runs $callback only if no other worker holds $name. Returns null when skipped due to contention.
     *
     * @template TResult
     * @param callable():TResult $callback
     * @return TResult|null
     */
    public static function runExclusive(string $name, float $ttlSeconds, callable $callback): mixed
    {
        $lock = self::factory()->createLock('jh_' . $name, max(1.0, $ttlSeconds));
        if (!$lock->acquire(false)) {
            return null;
        }
        try {
            return $callback();
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
            }
        }
    }

    public static function reset(): void
    {
        self::$factory = null;
    }
}
