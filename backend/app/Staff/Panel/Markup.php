<?php
declare(strict_types=1);

namespace JH\Staff\Panel;

/**
 * Role prefix/suffix are printed unescaped around usernames all over the site, so only a tiny,
 * safe subset of HTML is accepted: b, i, u, em, strong, small and span, where span may carry a
 * class or a simple colour/weight style. Anything else (scripts, links, event handlers, url(...)) is rejected.
 */
final class Markup
{
    private const TAG = '~</?(?:b|i|u|em|strong|small|span)'
        . '(?:\s+(?:class="[A-Za-z0-9_ -]{0,80}"'
        . '|style="(?:color|background-color|font-weight|font-style|text-shadow)\s*:\s*[#A-Za-z0-9(),.%\s-]{1,60};?"))*'
        . '\s*>~i';

    public static function valid(string $html): bool
    {
        if (strlen($html) > 500) {
            return false;
        }
        if (preg_match('/url\s*\(|expression\s*\(|javascript|&#|\\\\/i', $html)) {
            return false;
        }
        $rest = preg_replace(self::TAG, '', $html);
        return $rest !== null && !preg_match('/[<>]/', $rest);
    }

    /** prefix + escaped name + suffix when both are valid markup, otherwise just the escaped name */
    public static function decorate(string $prefix, string $name, string $suffix): string
    {
        $escaped = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        return self::valid($prefix) && self::valid($suffix) ? $prefix . $escaped . $suffix : $escaped;
    }
}
