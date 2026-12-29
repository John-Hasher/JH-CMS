<?php
declare(strict_types=1);

namespace JH\Common;

use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\String\UnicodeString;

/**
 * Unicode-safe slug generation and grapheme-aware truncation backed by symfony/string.
 */
final class TextHelper
{
    private static ?AsciiSlugger $slugger = null;

    public static function slug(string $text, string $locale = 'en', int $maxLength = 80, string $fallback = 'item'): string
    {
        $slugger = self::$slugger ??= new AsciiSlugger();
        $slug = (string) $slugger->slug($text, '-', $locale)->lower();
        $slug = trim((string) preg_replace('/-+/', '-', $slug), '-');

        if ($maxLength > 0 && \strlen($slug) > $maxLength) {
            $slug = trim(substr($slug, 0, $maxLength), '-');
        }

        return $slug !== '' ? $slug : $fallback;
    }

    public static function truncate(string $text, int $maxLength, string $ellipsis = '…'): string
    {
        if ($maxLength <= 0) {
            return '';
        }
        return (string) (new UnicodeString($text))->truncate($maxLength, $ellipsis, false);
    }
}
