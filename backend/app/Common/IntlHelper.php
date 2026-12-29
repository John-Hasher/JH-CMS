<?php
declare(strict_types=1);

namespace JH\Common;

use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Languages;

/**
 * Localized country, language, and currency formatting backed by symfony/intl.
 */
final class IntlHelper
{
    public static function countryName(string $alpha2, ?string $locale = null): ?string
    {
        $code = strtoupper(trim($alpha2));
        if ($code === '' || !Countries::exists($code)) {
            return null;
        }
        $loc = self::normalizeLocale($locale);
        try {
            return Countries::getName($code, $loc);
        } catch (\Throwable) {
            return Countries::getName($code, 'en');
        }
    }

    public static function languageName(string $code, ?string $locale = null): ?string
    {
        $clean = strtolower(trim(str_replace('_', '-', $code)));
        if ($clean === '') {
            return null;
        }
        $short = explode('-', $clean)[0];
        $loc = self::normalizeLocale($locale);
        try {
            if (Languages::exists($clean)) {
                return Languages::getName($clean, $loc);
            }
            if (Languages::exists($short)) {
                return Languages::getName($short, $loc);
            }
        } catch (\Throwable) {
            try {
                if (Languages::exists($short)) {
                    return Languages::getName($short, 'en');
                }
            } catch (\Throwable) {
            }
        }
        return null;
    }

    public static function currencySymbol(string $code, ?string $locale = null): string
    {
        $clean = strtoupper(trim($code));
        if ($clean === '' || !Currencies::exists($clean)) {
            return $clean;
        }
        $loc = self::normalizeLocale($locale);
        try {
            return Currencies::getSymbol($clean, $loc);
        } catch (\Throwable) {
            return Currencies::getSymbol($clean, 'en');
        }
    }

    private static function normalizeLocale(?string $locale): string
    {
        $raw = trim((string) ($locale ?? 'en'));
        if ($raw === '') {
            return 'en';
        }
        return preg_replace('/[^a-zA-Z_]/', '', str_replace('-', '_', $raw)) ?: 'en';
    }
}
