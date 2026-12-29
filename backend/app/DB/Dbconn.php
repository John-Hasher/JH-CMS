<?php
declare(strict_types=1);

namespace JH\DB;

use Doctrine\DBAL\Connection as DBALConnection;
use Doctrine\DBAL\DriverManager;
use JH\Http;
use JH\Log;
use PDO;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class Dbconn
{
    private static ?PDO $pdo = null;
    private static ?DBALConnection $dbal = null;

    private const ALLOWED_DRIVERS = ['mysql'];

    private function __construct()
    {}

    public static function getConnection(): PDO
    {
        try {
            return self::$pdo ??= self::connect();
        } catch (RuntimeException) {
            $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
            $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
            $isJson = str_starts_with($uri, '/api/') || str_contains($accept, 'application/json');
            $body = $isJson ? '{"ok":false,"error":"Service temporarily unavailable."}' : 'Service temporarily unavailable.';
            $headers = $isJson
                ? ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']
                : ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'];
            try {
                Http::send(new Response($body, 503, $headers));
            } catch (\Throwable) {
                if (!headers_sent()) {
                    http_response_code(503);
                    foreach ($headers as $k => $v) {
                        header($k . ': ' . $v);
                    }
                }
                echo $body;
                exit(1);
            }
        }
    }

    /** Drops and re-establishes the PDO connection (used when MySQL closes an idle worker socket). */
    public static function reconnect(): PDO
    {
        if (self::$pdo !== null) {
            Dbexec::clearStatementCache(self::$pdo);
        }
        if (self::$dbal !== null) {
            try {
                self::$dbal->close();
            } catch (\Throwable) {
            }
        }
        self::$pdo = null;
        self::$dbal = null;
        return self::getConnection();
    }

    /** Shared Doctrine DBAL connection reused across Messenger transports (MailQueue + ScrapeQueue) and Dbexec. */
    public static function getDbalConnection(): DBALConnection
    {
        if (self::$dbal !== null) {
            return self::$dbal;
        }
        $env = static fn(string $k, ?string $d = null): ?string =>
            $_ENV[$k] ?? (getenv($k) !== false ? getenv($k) : $d);

        $ext  = $env('DB_EXT');
        $host = $env('DB_HOST');
        $user = $env('DB_USER');
        $db   = $env('DB_NAME');
        if (!\in_array($ext, self::ALLOWED_DRIVERS, true) || !$host || !$user || !$db) {
            Log::shared()->error('database', 'DB Connection Failed: missing or invalid environment parameters.');
            throw new RuntimeException('DB Connection Failed, check DB config');
        }

        return self::$dbal = DriverManager::getConnection([
            'driver'        => 'pdo_mysql',
            'host'          => $host,
            'port'          => (int) $env('DB_PORT', '3306'),
            'dbname'        => $db,
            'user'          => $user,
            'password'      => $env('DB_PASS'),
            'charset'       => $env('DB_CHARSET', 'utf8mb4'),
            'driverOptions' => [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_TIMEOUT            => 5,
            ],
        ]);
    }

    private static function connect(): PDO
    {
        try {
            $native = self::getDbalConnection()->getNativeConnection();
            if (!$native instanceof PDO) {
                throw new RuntimeException('Expected PDO native connection');
            }
            return $native;
        } catch (RuntimeException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::shared()->error('database', 'DB Connection Error: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'code' => $e->getCode(),
            ]);
            throw new RuntimeException('DB Failed', 0, $e);
        }
    }
}
