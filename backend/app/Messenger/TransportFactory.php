<?php
declare(strict_types=1);

namespace JH\Messenger;

use JH\Common\Config;
use JH\DB\Dbconn;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as DoctrineConnection;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Bridge\Redis\Transport\Connection as RedisConnection;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransport;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Selects Symfony Redis Streams Messenger transport when Redis is enabled and online,
 * with automatic fallback to Doctrine DBAL transport when offline or explicitly configured.
 */
final class TransportFactory
{
    private static ?string $activeDriver = null;

    public static function create(string $queueName, int $redeliverTimeout = 3600): TransportInterface
    {
        $cfg = Config::siteConfig();
        $mode = strtolower(trim((string) ($cfg['messenger_transport'] ?? 'auto')));
        $useRedis = $mode === 'redis'
            || ($mode === 'auto' && strtolower(trim((string) ($cfg['cache_type'] ?? 'disk'))) === 'redis');

        if ($useRedis && \extension_loaded('redis')) {
            try {
                $prefix = !empty($cfg['CACHE_PREFIX']) && !empty($cfg['CACHE_PREFIX_NAME'])
                    ? trim((string) $cfg['CACHE_PREFIX_NAME']) . '_'
                    : 'jh_';
                $host = (string) ($cfg['cache_redis_host'] ?? '127.0.0.1');
                $port = (int) ($cfg['cache_redis_port'] ?? 6379);
                $pass = (string) ($cfg['cache_redis_pass'] ?? '');

                $conn = new RedisConnection([
                    'host'              => $host,
                    'port'              => $port,
                    'auth'              => $pass !== '' ? $pass : null,
                    'timeout'           => 0.5,
                    'read_timeout'      => 1.0,
                    'stream'            => $prefix . 'messenger_' . $queueName,
                    'group'             => 'jh_worker',
                    'consumer'          => 'w_' . (getmypid() ?: 1),
                    'auto_setup'        => true,
                    'delete_after_ack'  => true,
                    'redeliver_timeout' => $redeliverTimeout,
                    'lazy'              => false,
                ]);
                self::$activeDriver = 'redis';
                return new RedisTransport($conn, new SafeJsonSerializer());
            } catch (\Throwable) {
                // Fall through cleanly to Doctrine DBAL transport
            }
        }

        self::$activeDriver = 'doctrine';
        $dbal = Dbconn::getDbalConnection();
        $connection = new DoctrineConnection([
            'table_name'        => 'messenger_messages',
            'queue_name'        => $queueName,
            'redeliver_timeout' => $redeliverTimeout,
            'auto_setup'        => true,
        ], $dbal);

        return new DoctrineTransport($connection, new SafeJsonSerializer());
    }

    public static function activeDriver(): string
    {
        if (self::$activeDriver !== null) {
            return self::$activeDriver;
        }
        $cfg = Config::siteConfig();
        $mode = strtolower(trim((string) ($cfg['messenger_transport'] ?? 'auto')));
        if ($mode === 'doctrine' || !\extension_loaded('redis')) {
            return self::$activeDriver = 'doctrine';
        }
        if ($mode === 'redis' || strtolower(trim((string) ($cfg['cache_type'] ?? 'disk'))) === 'redis') {
            $redis = \JH\Init\Init::cache()->redisObj();
            if ($redis instanceof \Redis) {
                return self::$activeDriver = 'redis';
            }
        }
        return self::$activeDriver = 'doctrine';
    }

    /**
     * Collects pending message counts across Redis streams (if online) for each logical queue name.
     *
     * @param list<string> $queueNames
     * @return array<string, int>
     */
    public static function redisStreamCounts(array $queueNames): array
    {
        $counts = array_fill_keys($queueNames, 0);
        if (!\extension_loaded('redis')) {
            return $counts;
        }
        try {
            $redis = \JH\Init\Init::cache()->redisObj();
            if (!$redis instanceof \Redis) {
                return $counts;
            }
            $cfg = Config::siteConfig();
            $prefix = !empty($cfg['CACHE_PREFIX']) && !empty($cfg['CACHE_PREFIX_NAME'])
                ? trim((string) $cfg['CACHE_PREFIX_NAME']) . '_'
                : 'jh_';
            foreach ($queueNames as $name) {
                $stream = $prefix . 'messenger_' . $name;
                $len = @$redis->xLen($stream);
                if (\is_int($len) && $len > 0) {
                    $counts[$name] = $len;
                }
            }
        } catch (\Throwable) {
        }
        return $counts;
    }
}
