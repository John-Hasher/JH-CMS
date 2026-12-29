<?php
declare(strict_types=1);

namespace JH\Network;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Shared Symfony HttpClient factory so outbound callers reuse TLS sessions and HTTP/2 connections.
 */
final class HttpClientFactory
{
    private static ?HttpClientInterface $shared = null;

    /**
     * @param array<string, mixed> $options Per-caller options applied via withOptions()
     */
    public static function get(array $options = []): HttpClientInterface
    {
        self::$shared ??= HttpClient::create([
            'verify_peer' => true,
            'verify_host' => true,
        ]);

        return $options === [] ? self::$shared : self::$shared->withOptions($options);
    }

    public static function set(?HttpClientInterface $client): void
    {
        self::$shared = $client;
    }

    public static function reset(): void
    {
        self::$shared = null;
    }
}
