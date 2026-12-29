<?php
declare(strict_types=1);

namespace JH\Security;

use IPLib\Factory;
use IPLib\Range\Type as IpRangeType;

/**
 * IPv4/IPv6 CIDR matching and SSRF outbound URL protection backed by mlocati/ip-lib.
 */
final class IpGuard
{
    public static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, " \t\n\r\0\x0B[]");
        if ($ip === '') {
            return false;
        }
        $address = Factory::parseAddressString($ip);
        if ($address === null) {
            return false;
        }
        return $address->getRangeType() === IpRangeType::T_PUBLIC;
    }

    public static function inRange(string $ip, string $cidrOrRange): bool
    {
        $address = Factory::parseAddressString(trim($ip, " \t\n\r\0\x0B[]"));
        $range = Factory::parseRangeString(trim($cidrOrRange));
        if ($address === null || $range === null) {
            return false;
        }
        return $range->contains($address);
    }

    /**
     * Ensures a URL uses an allowed scheme and does not target localhost, private, loopback,
     * link-local, or cloud metadata IP addresses (both literal IPs and DNS-resolved records).
     *
     * @param list<string> $allowedSchemes
     */
    public static function isPublicUrl(string $url, array $allowedSchemes = ['https'], bool $resolveDns = true): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }
        $parts = parse_url($url);
        if (!\is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $allowed = array_map('strtolower', $allowedSchemes);
        if ($scheme === '' || !\in_array($scheme, $allowed, true)) {
            return false;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), " \t\n\r\0\x0B[]."));
        if ($host === '') {
            return false;
        }

        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            return false;
        }

        // Literal IPv4 / IPv6 host
        if (Factory::parseAddressString($host) !== null) {
            return self::isPublicIp($host);
        }

        if (!$resolveDns) {
            return true;
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (\is_array($records)) {
            foreach ($records as $rec) {
                $candidate = (string) ($rec['ip'] ?? $rec['ipv6'] ?? '');
                if ($candidate !== '') {
                    $ips[] = $candidate;
                }
            }
        }
        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (\is_array($fallback)) {
                $ips = $fallback;
            }
        }
        if ($ips === []) {
            return false;
        }

        foreach ($ips as $resolvedIp) {
            if (!self::isPublicIp($resolvedIp)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validates a URL against allowed schemes and resolves its A/AAAA records.
     * Returns null if the URL is invalid or any resolved IP is non-public.
     *
     * @param list<string> $allowedSchemes
     * @return array{host: string, ip: string, ips: list<string>}|null
     */
    public static function resolvePublicIps(string $url, array $allowedSchemes = ['https']): ?array
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (!\is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $allowed = array_map('strtolower', $allowedSchemes);
        if ($scheme === '' || !\in_array($scheme, $allowed, true)) {
            return null;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), " \t\n\r\0\x0B[]."));
        if (
            $host === ''
            || $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
        ) {
            return null;
        }

        if (Factory::parseAddressString($host) !== null) {
            return self::isPublicIp($host) ? ['host' => $host, 'ip' => $host, 'ips' => [$host]] : null;
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (\is_array($records)) {
            foreach ($records as $rec) {
                $candidate = (string) ($rec['ip'] ?? $rec['ipv6'] ?? '');
                if ($candidate !== '') {
                    $ips[] = $candidate;
                }
            }
        }
        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (\is_array($fallback)) {
                $ips = $fallback;
            }
        }
        if ($ips === []) {
            return null;
        }

        foreach ($ips as $resolvedIp) {
            if (!self::isPublicIp($resolvedIp)) {
                return null;
            }
        }

        return ['host' => $host, 'ip' => $ips[0], 'ips' => $ips];
    }
}
