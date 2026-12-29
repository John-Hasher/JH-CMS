<?php
declare(strict_types=1);
namespace JH\Network;

use InvalidArgumentException;
use RuntimeException;

final class Network
{
    private const MAX_IPV6 = '340282366920938463463374607431768211455'; // 2^128 - 1

    public static function isIPv6(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    public static function ipToLong6(string $ipv6): string
    {
        if (!self::isIPv6($ipv6)) {
            throw new InvalidArgumentException("Invalid IPv6 address: {$ipv6}");
        }

        $bin = inet_pton($ipv6);
        if ($bin === false || \strlen($bin) !== 16) {
            throw new InvalidArgumentException("Invalid IPv6 address: {$ipv6}");
        }

        if (function_exists('gmp_import')) {
            return gmp_strval(gmp_import($bin), 10);
        }

        $result = '0';
        for ($i = 0; $i < 16; $i++) {
            $result = bcadd(bcmul($result, '256'), (string) \ord($bin[$i]));
        }
        return $result;
    }

    public static function longToIp6(string $ipv6long): string
    {
        // Digits only (rejects negatives, decimals, empty), and within 128-bit range
        if (!ctype_digit($ipv6long)) {
            throw new InvalidArgumentException("Invalid numeric IPv6 value: {$ipv6long}");
        }
        $ipv6long = ltrim($ipv6long, '0') ?: '0';
        if (\strlen($ipv6long) > 39 || (\strlen($ipv6long) === 39 && strcmp($ipv6long, self::MAX_IPV6) > 0)) {
            throw new InvalidArgumentException("Value exceeds 128 bits: {$ipv6long}");
        }

        if (function_exists('gmp_export')) {
            $bin = str_pad(gmp_export(gmp_init($ipv6long, 10)), 16, "\0", STR_PAD_LEFT);
        } else {
            $value = $ipv6long;
            $bytes = [];
            for ($i = 0; $i < 16; $i++) {
                $bytes[] = \chr((int) bcmod($value, '256'));
                $value = bcdiv($value, '256', 0);
            }
            $bin = implode('', array_reverse($bytes));
        }

        $ip = inet_ntop($bin);
        if ($ip === false) {
            throw new RuntimeException("Conversion failed for: {$ipv6long}");
        }
        return $ip;
    }

    /**
     * Client IP, normalized: ::1 => 127.0.0.1, ::ffff:a.b.c.d => a.b.c.d.
     * Returns '' when unavailable (e.g. CLI).
     */
    public static function getIP(): string
    {
        $ip = \JH\Http::request()->getClientIp() ?? '';

        if ($ip === '::1') {
            return '127.0.0.1';
        }
        if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return substr($ip, 7);
        }
        return $ip;
    }
}
