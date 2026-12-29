<?php
declare(strict_types=1);

namespace JH\Network;

use JH\Common\Config;
use MaxMind\Db\Reader;

/**
 * Local offline GeoIP / ASN lookup powered by MaxMind MMDB files (zero external HTTP calls).
 */
final class GeoIp
{
    private static ?Reader $reader = null;
    private static bool $resolved = false;
    private static ?string $resolvedPath = null;
    /** @var array<string, ?array{iso: string, country: string, city: ?string, asn: ?string}> */
    private static array $memo = [];

    public static function resolveDatabasePath(): ?string
    {
        if (self::$resolved) {
            return self::$resolvedPath;
        }
        self::$resolved = true;

        $cfg = Config::siteConfig();
        $root = rtrim(Config::folder(), '/\\');
        $configured = trim((string) ($cfg['geoip_mmdb_path'] ?? ''));
        $importDir = $root . '/' . trim((string) ($cfg['IMPORT_LOC'] ?? 'imports/'), '/\\');

        $candidates = [];
        if ($configured !== '') {
            $candidates[] = preg_match('~^(?:[A-Za-z]:[/\\\\]|/)~', $configured) === 1
                ? $configured
                : $root . '/' . ltrim($configured, '/\\');
        }
        $candidates[] = $importDir . '/GeoLite2-City.mmdb';
        $candidates[] = $importDir . '/GeoLite2-Country.mmdb';
        $candidates[] = $importDir . '/dbip-country-lite.mmdb';

        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return self::$resolvedPath = $path;
            }
        }
        return self::$resolvedPath = null;
    }

    /**
     * @return array{available: bool, path: ?string, type: ?string}
     */
    public static function status(): array
    {
        $path = self::resolveDatabasePath();
        if ($path === null) {
            return ['available' => false, 'path' => null, 'type' => null];
        }
        try {
            $r = self::reader();
            $meta = $r !== null ? $r->metadata() : null;
            return [
                'available' => $r !== null,
                'path'      => $path,
                'type'      => $meta !== null ? $meta->databaseType : basename($path),
            ];
        } catch (\Throwable) {
            return ['available' => false, 'path' => $path, 'type' => null];
        }
    }

    /**
     * @return array{iso: string, country: string, city: ?string, asn: ?string}|null
     */
    public static function lookup(string $ip): ?array
    {
        $ip = trim($ip);
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }
        if (array_key_exists($ip, self::$memo)) {
            return self::$memo[$ip];
        }

        $reader = self::reader();
        if ($reader === null) {
            return self::$memo[$ip] = null;
        }

        try {
            $record = $reader->get($ip);
            if (!\is_array($record)) {
                return self::$memo[$ip] = null;
            }
            $iso = strtolower((string) ($record['country']['iso_code'] ?? ($record['registered_country']['iso_code'] ?? '')));
            $country = (string) ($record['country']['names']['en'] ?? ($record['registered_country']['names']['en'] ?? strtoupper($iso)));
            if ($iso !== '' && class_exists(\JH\Common\IntlHelper::class)) {
                $activeLocale = \JH\Language::service()->getLocale();
                $localized = \JH\Common\IntlHelper::countryName($iso, $activeLocale);
                if ($localized !== null && $localized !== '') {
                    $country = $localized;
                }
            }
            $city = isset($record['city']['names']['en']) ? (string) $record['city']['names']['en'] : null;
            $asn = isset($record['autonomous_system_number'])
                ? 'AS' . $record['autonomous_system_number'] . (!empty($record['autonomous_system_organization']) ? ' ' . $record['autonomous_system_organization'] : '')
                : null;

            if ($iso === '' && $country === '' && $asn === null) {
                return self::$memo[$ip] = null;
            }

            return self::$memo[$ip] = [
                'iso'     => $iso,
                'country' => $country,
                'city'    => $city,
                'asn'     => $asn,
            ];
        } catch (\Throwable) {
            return self::$memo[$ip] = null;
        }
    }

    public static function flagHtml(string $ip): string
    {
        $info = self::lookup($ip);
        if ($info === null || $info['iso'] === '' || preg_match('/^[a-z]{2}$/', $info['iso']) !== 1) {
            return '';
        }
        $title = htmlspecialchars(
            trim($info['country'] . ($info['city'] ? ' (' . $info['city'] . ')' : '')),
            ENT_QUOTES,
            'UTF-8'
        );
        return '<span class="flag-icon flag-icon-' . $info['iso'] . ' me-1" title="' . $title . '" aria-label="' . $title . '"></span>';
    }

    private static function reader(): ?Reader
    {
        if (self::$reader !== null) {
            return self::$reader;
        }
        $path = self::resolveDatabasePath();
        if ($path === null) {
            return null;
        }
        try {
            return self::$reader = new Reader($path);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function reset(): void
    {
        if (self::$reader !== null) {
            try {
                self::$reader->close();
            } catch (\Throwable) {
            }
        }
        self::$reader = null;
        self::$resolved = false;
        self::$resolvedPath = null;
        self::$memo = [];
    }
}
