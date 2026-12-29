<?php
declare(strict_types=1);

namespace JH\Staff\Panel;

use JH\Http;

/**
 * Synchronizer token for every staff panel POST form.
 * Stored in Http::session() so all session cookies and handlers are unified.
 */
final class Csrf
{
    public const KEY = '_staff_csrf';

    private static function session(): \Symfony\Component\HttpFoundation\Session\Session
    {
        $session = Http::session();
        if (!$session->isStarted()) {
            $session->start();
        }
        return $session;
    }

    public static function token(): string
    {
        $session = self::session();
        $token = $session->get('staff_csrf');
        if (!\is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $session->set('staff_csrf', $token);
        }
        return $token;
    }

    public static function valid(?string $given): bool
    {
        if (!\is_string($given) || $given === '') {
            return false;
        }
        $expected = self::session()->get('staff_csrf');
        return \is_string($expected) && $expected !== '' && hash_equals($expected, $given);
    }
}
