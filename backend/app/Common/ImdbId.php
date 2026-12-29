<?php
declare(strict_types=1);

namespace JH\Common;

/**
 * Normalizes and formats IMDb identifiers while preserving leading zeroes (e.g. 0068646 / tt0068646).
 */
final class ImdbId
{
    /**
     * Extract digits from a raw IMDb input, returning '0' when invalid or all-zero.
     */
    public static function normalize(?string $raw, int $minLen = 1, int $maxLen = 12): string
    {
        $digits = preg_replace('/\D+/', '', trim((string) $raw)) ?? '';
        $len = \strlen($digits);
        if ($digits === '' || $len < $minLen || $len > $maxLen || (int) $digits <= 0) {
            return '0';
        }
        return $digits;
    }

    /**
     * Format a raw or stored IMDb value as 'tt<digits>', or '' when empty/invalid.
     */
    public static function toExternal(?string $raw, int $minLen = 1, int $maxLen = 12): string
    {
        $digits = self::normalize($raw, $minLen, $maxLen);
        return $digits !== '0' ? 'tt' . $digits : '';
    }
}
