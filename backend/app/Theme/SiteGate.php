<?php
declare(strict_types=1);
namespace JH\Theme;

use JH\Common\Config;
use JH\Http;
use Symfony\Component\HttpFoundation\RedirectResponse;

final class SiteGate
{
    private const array PUBLIC_EXACT = [
        '/login',
        '/logout',
        '/register',
        '/ping',
        '/manifest.webmanifest',
        '/robots.txt',
        '/assets/smilies.css',
    ];

    private const array PUBLIC_PREFIXES = [
        '/login/',
        '/logout/',
        '/register/',
        '/account/verify/',
        '/account/recovery/',
        '/account/reset/',
        '/account/email-confirm/',
        '/auth/',
        '/captcha/',
        '/ping/',
        '/language/',
        '/csp-report/',
        '/api/v1',
    ];

    public static function check(): void
    {
        $cfg = Config::siteConfig();
        $user = Http::getSession('CURUSER', []);
        $uid = (int) ($user['id'] ?? 0);
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';

        if (empty($cfg['SITE_ONLINE'])) {
            $isStaff = $uid > 0 && permission('staff.panel');
            $onLogin = str_starts_with($path, '/login/');

            if ($isStaff || $onLogin) {
                return;   // staff see the site with a banner (below)
            }
            http_response_code(503);
            header('Retry-After: 3600');
            echo View::render('offline.latte', ['message' => stripslashes($cfg['OFFLINEMSG'] ?? '')]);
            exit;
        }

        if (!empty($cfg['MEMBERSONLY']) && $uid <= 0 && !self::isPublicPath($path)) {
            $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
            $isAjax = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
                || str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
                || $method !== 'GET';

            if ($isAjax) {
                Http::json(
                    ['status' => '0', 'error' => 'Login required', 'redirect' => '/login/'],
                    401,
                    ['Cache-Control' => 'no-store']
                );
            }

            $target = '/login/';
            if ($path !== '/' && $path !== '/home/' && preg_match('#^/(?![/\\\\])#', $uri)) {
                $target .= '?r=' . rawurlencode($uri);
            }
            Http::send(new RedirectResponse($target, 302, ['Cache-Control' => 'no-store']));
        }
    }

    private static function isPublicPath(string $path): bool
    {
        if (\in_array($path, self::PUBLIC_EXACT, true)) {
            return true;
        }
        foreach (self::PUBLIC_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }
}
