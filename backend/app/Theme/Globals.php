<?php
declare(strict_types=1);
namespace JH\Theme;

use JH\Common\Config;
use JH\Http;
use JH\Init\Init;

final class Globals
{
    public function get(): array
    {
        $request    = Http::request();
        $siteConfig = Config::siteConfig();
        $mode       = Http::getSession('CURUSER')['theme_mode'] ?? $request->cookies->get('theme_mode', 'light');
        $siteNoticeRaw  = !empty($siteConfig['SITENOTICEON']) ? trim((string) ($siteConfig['SITENOTICE'] ?? '')) : '';
        $siteNoticeHtml = null;
        if ($siteNoticeRaw !== '') {
            $noticeKey = 'site_notice_html_' . hash('xxh3', $siteNoticeRaw);
            $cache = Init::cache();
            $cachedNotice = $cache->get($noticeKey);
            if (\is_string($cachedNotice)) {
                $siteNoticeHtml = $cachedNotice;
            } else {
                $siteNoticeHtml = \JH\Page\ViewFormat::formatContent($siteNoticeRaw);
                try {
                    $cache->set($noticeKey, $siteNoticeHtml, 300);
                } catch (\Throwable) {
                }
            }
        }

        return [
            'site_config'         => $siteConfig,
            'site_notice'         => $siteNoticeHtml,
            'app_debug'           => \defined('APP_DEBUG') && APP_DEBUG,
            'inline_css'          => '',
            'can_staff_panel'     => \JH\User\Permissions::can(Http::getSession('CURUSER',Config::guests()), 'staff.panel'),
            'locale'              => Http::getSession('locale', 'en'),
            'available_languages' => \JH\Language::available(),
            'current_language_id' => (int) Http::getSession('locale_lng', (int) ($siteConfig['default_language'] ?? 1)),
            'lang_csrf_token'     => (Http::isSessionStarted() || Http::hasSessionCookie())
                ? (new \JH\Security\Csrf('lang_token'))->getToken()
                : Http::guestActionToken('lang_token'),
            'theme_mode'          => \in_array($mode, ['light', 'dark', 'auto'], true) ? $mode : 'light',
            'current_user'        => Http::getSession('CURUSER', []),
            'unread_notifications'=> (int) (Http::getSession('CURUSER', [])['id'] ?? 0) > 0
                ? (new \JH\User\NotificationService())->unreadCount((int) Http::getSession('CURUSER', [])['id'])
                : 0,
            'request_uri'         => $request->getRequestUri(),
            'search_query'        => (string) Http::query('query', ''),
            'jh_token'            => Init::getToken() ?: '',
            'right_sidebar_state' => $request->cookies->get('right_sidebar', 'expanded'),
            'app_flashes'         => (Http::isSessionStarted() || Http::hasSessionCookie())
                ? Http::session()->getFlashBag()->all()
                : [],
            'csp_nonce'           => Http::cspNonce(),
        ];
    }
}
