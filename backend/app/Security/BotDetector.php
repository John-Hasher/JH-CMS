<?php
declare(strict_types=1);

namespace JH\Security;

use Jaybizzle\CrawlerDetect\CrawlerDetect;

/**
 * Memoized bot/crawler/scraper User-Agent detector backed by jaybizzle/crawler-detect.
 */
final class BotDetector
{
    private static ?CrawlerDetect $detector = null;

    /** @var array<string, bool> */
    private static array $memo = [];

    private const int MAX_MEMO = 256;

    public static function isBot(?string $userAgent = null): bool
    {
        if (\PHP_SAPI === 'cli' && $userAgent === null) {
            return false;
        }

        $ua = $userAgent ?? (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $ua = trim($ua);
        if ($ua === '') {
            return false;
        }

        if (\array_key_exists($ua, self::$memo)) {
            return self::$memo[$ua];
        }

        $isCrawler = (self::$detector ??= new CrawlerDetect())->isCrawler($ua);

        if (\count(self::$memo) >= self::MAX_MEMO) {
            array_shift(self::$memo);
        }
        return self::$memo[$ua] = $isCrawler;
    }
}
