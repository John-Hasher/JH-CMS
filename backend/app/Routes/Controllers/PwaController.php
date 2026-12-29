<?php
declare(strict_types=1);

namespace JH\Routes\Controllers;

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Http;
use JH\Init\Init;
use JH\Push\PushService;
use JH\Routes\BaseController;
use JH\Routes\RateLimit;
use JH\Routes\RequireLogin;
use JH\Routes\Route;
use JH\Routes\VerifyAjaxCsrf;

final class PwaController extends BaseController
{
    #[Route('GET', '/manifest.webmanifest', name: 'pwa.manifest')]
    public static function manifest(): void
    {
        Http::releaseSessionLock();
        $cfg = Config::siteConfig();
        $name = trim((string) ($cfg['SITENAME'] ?? 'JH CMS'));
        $desc = trim((string) ($cfg['description'] ?? $name));

        $manifest = [
            'name'             => $name,
            'short_name'       => mb_substr($name, 0, 24),
            'description'      => $desc,
            'start_url'        => '/home/',
            'scope'            => '/',
            'display'          => 'standalone',
            'background_color' => '#ffffff',
            'theme_color'      => '#0d6efd',
            'icons'            => [
                [
                    'src'   => '/static/images/logo.png',
                    'sizes' => '192x192',
                    'type'  => 'image/png',
                ],
                [
                    'src'   => '/static/images/logo.png',
                    'sizes' => '512x512',
                    'type'  => 'image/png',
                ],
            ],
        ];

        $json = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        Http::cachedPublicResponse((string) $json, 'application/manifest+json; charset=utf-8', 3600);
    }

    #[Route('GET', '/robots.txt', name: 'seo.robots')]
    public static function robots(): void
    {
        Http::releaseSessionLock();
        $siteUrl = rtrim((string) (Config::siteConfig()['SITEURL'] ?? ''), '/');
        $lines = [
            'User-agent: *',
            'Disallow: /staffpanel/',
            'Disallow: /modpanel/',
            'Disallow: /accountsettings/',
            'Disallow: /messages/',
            'Disallow: /api/',
            'Disallow: /gallery/api/',
            'Disallow: /login/',
            'Disallow: /register/',
        ];
        if ($siteUrl !== '') {
            $lines[] = '';
            $lines[] = 'Sitemap: ' . $siteUrl . '/sitemap.xml';
        }
        Http::cachedPublicResponse(implode("\n", $lines) . "\n", 'text/plain; charset=utf-8', 3600);
    }

    #[Route('GET', '/sitemap.xml', name: 'seo.sitemap')]
    public static function sitemap(): void
    {
        Http::releaseSessionLock();
        $cfg = Config::siteConfig();
        $siteUrl = rtrim((string) ($cfg['SITEURL'] ?? ''), '/');
        if ($siteUrl === '') {
            $scheme = Http::isSecureConnection() ? 'https' : 'http';
            $host = (string) Http::request()->getHost();
            $siteUrl = $scheme . '://' . $host;
        }

        $hasAnyRssModule = ($cfg['torrents_enabled'] ?? true)
            || ($cfg['blog_enabled'] ?? true)
            || (($cfg['community_enabled'] ?? true) && ($cfg['FORUMS'] ?? false));

        $urls = [
            ['loc' => $siteUrl . '/', 'changefreq' => 'daily', 'priority' => '1.0'],
            ['loc' => $siteUrl . '/home/', 'changefreq' => 'hourly', 'priority' => '0.9'],
        ];
        if (($cfg['rss_enabled'] ?? true) && $hasAnyRssModule) {
            $urls[] = ['loc' => $siteUrl . '/rss/', 'changefreq' => 'daily', 'priority' => '0.5'];
        }
        if ($cfg['api_enabled'] ?? true) {
            $urls[] = ['loc' => $siteUrl . '/api/', 'changefreq' => 'monthly', 'priority' => '0.4'];
        }
        if ($cfg['blog_enabled'] ?? true) {
            $urls[] = ['loc' => $siteUrl . '/blog/', 'changefreq' => 'daily', 'priority' => '0.7'];
        }
        if ($cfg['community_enabled'] ?? true) {
            $urls[] = ['loc' => $siteUrl . '/community/', 'changefreq' => 'daily', 'priority' => '0.7'];
        }
        if ($cfg['torrents_enabled'] ?? true) {
            $urls[] = ['loc' => $siteUrl . '/collections/', 'changefreq' => 'daily', 'priority' => '0.6'];
        }

        try {
            $db = new Dbexec(false);
            if ($cfg['torrents_enabled'] ?? true) {
                $torrents = $db->run(
                    "SELECT id, added FROM torrents WHERE visible = 'yes' ORDER BY id DESC LIMIT 50",
                    null,
                    'ALL'
                );
                if (\is_array($torrents)) {
                    foreach ($torrents as $t) {
                        $urls[] = [
                            'loc' => $siteUrl . '/torrent/' . (int) $t['id'] . '/',
                            'lastmod' => !empty($t['added']) ? gmdate('c', (int) strtotime((string) $t['added'])) : null,
                            'changefreq' => 'weekly',
                            'priority' => '0.6',
                        ];
                    }
                }
            }
            if ($cfg['blog_enabled'] ?? true) {
                $blogs = $db->run('SELECT id, added FROM blogs ORDER BY id DESC LIMIT 50', null, 'ALL');
                if (\is_array($blogs)) {
                    foreach ($blogs as $b) {
                        $urls[] = [
                            'loc' => $siteUrl . '/blog/b' . (int) $b['id'] . '/',
                            'lastmod' => !empty($b['added']) ? gmdate('c', (int) strtotime((string) $b['added'])) : null,
                            'changefreq' => 'weekly',
                            'priority' => '0.5',
                        ];
                    }
                }
            }
            if ($cfg['community_enabled'] ?? true) {
                $topics = $db->run(
                    'SELECT id, updated_at FROM forum_topics ORDER BY id DESC LIMIT 50',
                    null,
                    'ALL'
                );
                if (\is_array($topics)) {
                    foreach ($topics as $tp) {
                        $urls[] = [
                            'loc' => $siteUrl . '/community/topic/' . (int) $tp['id'] . '/',
                            'lastmod' => !empty($tp['updated_at']) ? gmdate('c', (int) strtotime((string) $tp['updated_at'])) : null,
                            'changefreq' => 'daily',
                            'priority' => '0.5',
                        ];
                    }
                }
            }
        } catch (\Throwable) {
            // Keep static core URLs even if an optional table query fails.
        }

        $xml = ['<?xml version="1.0" encoding="UTF-8"?>'];
        $xml[] = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach ($urls as $u) {
            $loc = htmlspecialchars($u['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $entry = '  <url><loc>' . $loc . '</loc>';
            if (!empty($u['lastmod'])) {
                $entry .= '<lastmod>' . htmlspecialchars((string) $u['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</lastmod>';
            }
            if (!empty($u['changefreq'])) {
                $entry .= '<changefreq>' . $u['changefreq'] . '</changefreq>';
            }
            if (!empty($u['priority'])) {
                $entry .= '<priority>' . $u['priority'] . '</priority>';
            }
            $entry .= '</url>';
            $xml[] = $entry;
        }
        $xml[] = '</urlset>';

        Http::cachedPublicResponse(implode("\n", $xml) . "\n", 'application/xml; charset=utf-8', 3600);
    }

    #[Route('GET', '/push/vapid-key/', name: 'push.vapid_key')]
    public static function vapidKey(): void
    {
        Http::releaseSessionLock();
        Http::json([
            'enabled'   => PushService::isEnabled(),
            'publicKey' => PushService::isEnabled() ? PushService::publicKey() : '',
        ]);
    }

    #[Route('POST', '/push/subscribe/', name: 'push.subscribe')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 20, window: 60, scope: 'user', ajax: true)]
    public static function subscribe(): void
    {
        $user = Http::getSession('CURUSER', []);
        $uid = (int) ($user['id'] ?? 0);
        if (!PushService::isEnabled()) {
            Http::json(['ok' => false, 'error' => 'Web Push is disabled on this site.'], 403);
        }

        $payload = json_decode((string) Http::request()->getContent(), true);
        if (!is_array($payload)) {
            $payload = Http::request()->request->all();
        }
        $endpoint = (string) ($payload['endpoint'] ?? '');
        $keys = is_array($payload['keys'] ?? null) ? $payload['keys'] : $payload;
        $p256dh = (string) ($keys['p256dh'] ?? '');
        $auth = (string) ($keys['auth'] ?? '');
        $ua = (string) Http::request()->headers->get('User-Agent', '');

        $svc = new PushService();
        $ok = $svc->subscribe($uid, $endpoint, $p256dh, $auth, $ua);
        if (!$ok) {
            Http::json(['ok' => false, 'error' => 'Invalid push subscription payload.'], 400);
        }
        Http::json(['ok' => true, 'count' => $svc->countForUser($uid)]);
    }

    #[Route('POST', '/push/unsubscribe/', name: 'push.unsubscribe')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 20, window: 60, scope: 'user', ajax: true)]
    public static function unsubscribe(): void
    {
        $user = Http::getSession('CURUSER', []);
        $uid = (int) ($user['id'] ?? 0);

        $payload = json_decode((string) Http::request()->getContent(), true);
        if (!is_array($payload)) {
            $payload = Http::request()->request->all();
        }
        $endpoint = (string) ($payload['endpoint'] ?? '');

        $svc = new PushService();
        $svc->unsubscribe($uid, $endpoint);
        Http::json(['ok' => true, 'count' => $svc->countForUser($uid)]);
    }

    #[Route('POST', '/push/test/', name: 'push.test')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 5, window: 60, scope: 'user', ajax: true)]
    public static function testPush(): void
    {
        $user = Http::getSession('CURUSER', []);
        $uid = (int) ($user['id'] ?? 0);
        if (!PushService::isEnabled()) {
            Http::json(['ok' => false, 'error' => 'Web Push is not enabled or VAPID keys are missing.'], 400);
        }

        $cfg = Config::siteConfig();
        $sent = (new PushService())->sendNow(
            $uid,
            (string) ($cfg['SITENAME'] ?? 'JH CMS'),
            'Test notification: browser push alerts are working.',
            '/accountsettings/#preferences',
            'push-test-' . $uid
        );
        Http::json(['ok' => $sent > 0, 'sent' => $sent]);
    }
}
