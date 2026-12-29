<?php
declare(strict_types=1);
namespace JH\Torrent;

use Doctrine\DBAL\Connection as DBALConnection;
use JH\DB\Dbconn;
use JH\DB\Dbexec;
use JH\Log;
use JH\Messenger\TransportFactory;
use Monolog\Level;
use Monolog\Processor\PsrLogMessageProcessor;
use JH\Torrent\Message\ScrapeBatch;
use JH\Torrent\Message\ScrapeTorrent;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Symfony Messenger wired by hand (no full framework). The website uses it to dispatch,
 * and bin/messenger_worker.php uses it to consume.
 *
 * Written against Messenger 6.4 / 7.x. If a constructor signature differs in the version
 * you install, the error appears the first time you start the worker.
 */
class ScrapeQueue
{
    public const string TRANSPORT = 'scrape';

    private static ?TransportInterface $transport = null;
    private static ?DBALConnection $dbal = null;
    private static ?MessageBus $bus = null;
    private static ?ScrapeHandler $handler = null;
    private static ?Log $log = null;

    /** Dispatch right after the torrent row is saved. */
    public static function scrapeNewTorrent(int $torrentId, int $delaySeconds = 30): void
    {
        // The delay gives the uploader's client time to announce, and the DB time to commit.
        self::bus()->dispatch(new ScrapeTorrent($torrentId), [new DelayStamp($delaySeconds * 1000)]);
    }

    /**
     * Page-view trigger: queue a scrape only if nobody has tried this torrent in the last
     * $minIntervalSeconds. The check and the mark are ONE atomic UPDATE, so ten visitors
     * opening the page at the same moment queue a single job, and a torrent that no tracker
     * answers is still tried only once per interval (last_scrape_try is set on every try).
     *
     * Never throws: a broken queue must not break the page. Returns true when a job was queued.
     */
    public static function requestScrape(int $torrentId, int $minIntervalSeconds): bool
    {
        if ($torrentId <= 0) {
            return false;
        }

        try {
            $claimed = (new Dbexec())->run(
                "UPDATE torrents SET last_scrape_try = NOW()
                 WHERE id = ? AND del = 'no'
                   AND (last_scrape_try IS NULL OR last_scrape_try < NOW() - INTERVAL ? SECOND)",
                [$torrentId, max(60, $minIntervalSeconds)]
            )->rowCount() === 1;

            if (!$claimed) {
                return false;
            }

            self::bus()->dispatch(new ScrapeTorrent($torrentId));
            return true;
        } catch (\Throwable $e) {
            self::logger()->error('requestScrape failed', ['torrent_id' => $torrentId, 'error' => $e->getMessage()]);
            return false;
        }
    }

    public static function logger(): LoggerInterface
    {
        if (self::$log === null) {
            // Only log warnings/errors (retries, failures) so routine per-minute scheduler INFO ticks don't flood the log.
            self::$log = new Log(defaultLevel: Level::Warning);
            self::$log->get('messenger')->pushProcessor(new PsrLogMessageProcessor());
        }
        return self::$log->get('messenger');
    }

    public static function updateWorkerHeartbeat(): void
    {
        $heartbeat = json_encode(['pid' => getmypid(), 'time' => time()]);
        if ($heartbeat !== false) {
            @file_put_contents(self::heartbeatPath(), $heartbeat, LOCK_EX);
        }
    }

    public static function clearWorkerHeartbeat(): void
    {
        $path = self::heartbeatPath();
        $heartbeat = json_decode((string) @file_get_contents($path), true);
        if (is_array($heartbeat) && (int) ($heartbeat['pid'] ?? 0) === getmypid()) {
            @unlink($path);
        }
    }

    public static function monitoringInfo(): array
    {
        $heartbeat = json_decode((string) @file_get_contents(self::heartbeatPath()), true);
        $heartbeatTime = is_array($heartbeat) ? (int) ($heartbeat['time'] ?? 0) : 0;
        $info = [
            'workerOnline' => $heartbeatTime > 0 && time() - $heartbeatTime <= 30,
            'workerPid' => is_array($heartbeat) ? (int) ($heartbeat['pid'] ?? 0) : 0,
            'heartbeatTime' => $heartbeatTime,
            'driver' => TransportFactory::activeDriver(),
            'ready' => 0,
            'delayed' => 0,
            'reserved' => 0,
            'error' => null,
        ];

        try {
            $redisCounts = TransportFactory::redisStreamCounts([self::TRANSPORT]);
            $info['ready'] += (int) ($redisCounts[self::TRANSPORT] ?? 0);

            self::$dbal ??= Dbconn::getDbalConnection();
            $row = self::$dbal->fetchAssociative(
                'SELECT
                    SUM(CASE WHEN available_at <= UTC_TIMESTAMP()
                        AND (delivered_at IS NULL OR delivered_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3600 SECOND)) THEN 1 ELSE 0 END) AS ready_count,
                    SUM(CASE WHEN available_at > UTC_TIMESTAMP() THEN 1 ELSE 0 END) AS delayed_count,
                    SUM(CASE WHEN delivered_at IS NOT NULL
                        AND delivered_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3600 SECOND) THEN 1 ELSE 0 END) AS reserved_count
                 FROM messenger_messages
                 WHERE queue_name = ?',
                [self::TRANSPORT]
            );
            if (is_array($row)) {
                $info['ready'] += (int) ($row['ready_count'] ?? 0);
                $info['delayed'] = (int) ($row['delayed_count'] ?? 0);
                $info['reserved'] = (int) ($row['reserved_count'] ?? 0);
            }
        } catch (\Throwable $error) {
            if (TransportFactory::activeDriver() !== 'redis') {
                $info['error'] = $error->getMessage();
            }
        }

        return $info;
    }

    public static function handler(): ScrapeHandler
    {
        return self::$handler ??= new ScrapeHandler();
    }

    /** Queue storage: Redis Streams when active, with Doctrine DBAL fallback. */
    public static function transport(): TransportInterface
    {
        if (self::$transport !== null) {
            return self::$transport;
        }
        return self::$transport = TransportFactory::create(self::TRANSPORT, 3600);
    }

    public static function pauseFlagPath(): string
    {
        return dirname(__DIR__, 3) . '/cache/worker.pause';
    }

    public static function isWorkerPaused(): bool
    {
        return is_file(self::pauseFlagPath());
    }

    public static function setWorkerPaused(bool $paused): bool
    {
        $path = self::pauseFlagPath();
        if ($paused) {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            return @file_put_contents($path, gmdate('Y-m-d H:i:s') . " UTC\n", LOCK_EX) !== false;
        }
        return !is_file($path) || @unlink($path);
    }

    private static function heartbeatPath(): string
    {
        return dirname(__DIR__, 3) . '/cache/messenger_worker.status';
    }

    /** name => sender, used for sending and for retries. */
    public static function senders(): ServiceLocator
    {
        return new ServiceLocator([self::TRANSPORT => fn() => self::transport()]);
    }

    public static function bus(): MessageBus
    {
        return self::$bus ??= new MessageBus([
            // Dispatching from the website: the message is stored in the queue and stops here.
            new SendMessageMiddleware(new SendersLocator([
                ScrapeTorrent::class => [self::TRANSPORT],
                ScrapeBatch::class   => [self::TRANSPORT],
            ], self::senders())),

            // In the worker: the message came from the queue, so it is handled here.
            new HandleMessageMiddleware(new HandlersLocator([
                ScrapeTorrent::class => [self::handler()->onTorrent(...)],
                ScrapeBatch::class   => [self::handler()->onBatch(...)],
            ])),
        ]);
    }
}
