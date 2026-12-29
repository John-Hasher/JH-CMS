<?php
declare(strict_types=1);

namespace JH\Staff\Panel;

use JH\DB\Dbexec;
use JH\Http;
use JH\Init\Init;
use JH\Log;
use JH\Routes\Load;
use JH\Theme\View;
use JH\User\Permissions;

/**
 * Front controller of the staff panel.
 *   /staff/                              home page: every section the user may open, grouped
 *   /staff/{section}/{action}/{id}/      a section
 * Sections are discovered from src/Sections/*Section.php, so adding one needs no registration.
 */
final class Panel
{
    public const BASE     = '/staffpanel/';
    public const ACCESS   = 'staff.panel';      // needed to open the panel at all
    public const CATEGORY = 'Staff panel';      // category shown in the role editor

    /** @var array<string, Section>|null */
    private static ?array $sections = null;

    public static function dispatch(?string $sectionKey, ?string $action, ?int $id): void
    {
        Init::loggedIn();

        $user = Http::getSession('CURUSER');
        if (!is_array($user)) {
            Load::error(404);                   // do not reveal that the panel exists
        }
        $isAdmin = Permissions::can($user, 'admin.full');
        $sections = self::visibleSections($user, $isAdmin);
        if (!$isAdmin && !Permissions::can($user, self::ACCESS) && $sections === []) {
            Load::error(404);                   // do not reveal that the panel exists
        }

        // S3: Enforce 2FA (TOTP or Passkey) for staff panel access when enabled
        $cfg = \JH\Common\Config::siteConfig();
        if (!empty($cfg['staff_require_2fa']) && !(new \JH\Auth\TwoFactor())->hasAnyFactor((int) ($user['id'] ?? 0))) {
            self::redirect('/accountsettings/?require_2fa=1#security');
        }

        $isHome = $sectionKey === null || $sectionKey === '';

        $section = null;
        if (!$isHome && $sectionKey !== 'toggle-maintenance') {
            $section = $sections[$sectionKey] ?? null;
            if ($section === null) {
                Load::error(404);
            }
        }

        $db  = new Dbexec(throwOnError: true);
        $ctx = new Context(
            user: $user,
            db: $db,
            method: (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            post: $_POST,
            query: $_GET,
            action: ($action !== null && $action !== '') ? $action : null,
            id: $id,
            baseUrl: $isHome ? self::BASE : self::BASE . $sectionKey . '/',
        );

        if ($isHome) {
            if ($ctx->isPost()) {
                self::redirect(self::BASE);     // nothing to submit on the home page
            }
            $result = Result::view('home.latte', [
                'groups'         => self::homeGroups($sections, $ctx),
                'username'       => (string) ($user['username'] ?? ''),
                'roleName'       => self::roleName($ctx),
                'quickStatus'    => self::homeQuickStatus(),
                'quickLinks'     => self::homeQuickLinks($sections),
                'metrics'        => self::homeMetrics($ctx),
                'canMaintenance' => $isAdmin || Permissions::can($user, 'staff.config.site'),
            ]);
            $pageTitle = \JH\Language::service()->trans('panel', [], 'staff');
        } elseif ($sectionKey === 'toggle-maintenance') {
            if (!$ctx->isPost()) {
                self::redirect(self::BASE);
            }
            if (!Csrf::valid($_POST[Csrf::KEY] ?? null)) {
                self::redirect(self::BASE, \JH\Language::service()->trans('panel.csrf.expired', [], 'staff'), 'danger');
            }
            if (!$isAdmin && !Permissions::can($user, 'staff.config.site')) {
                Load::error(404);
            }
            $nextOnline = empty(\JH\Common\Config::siteConfig()['SITE_ONLINE']);
            \JH\Common\Config::set($db, 'SITE_ONLINE', 'site', $nextOnline, $ctx->userId());
            Audit::log($ctx, 'site.maintenance', 'SITE_ONLINE', ['online' => $nextOnline]);
            self::redirect(
                self::BASE,
                $nextOnline ? 'Site is now ONLINE.' : 'Maintenance mode ENABLED (staff bypass active).',
                $nextOnline ? 'success' : 'warning'
            );
        } else {
            if ($ctx->isPost() && !Csrf::valid($_POST[Csrf::KEY] ?? null)) {
                self::redirect($ctx->baseUrl, \JH\Language::service()->trans('panel.csrf.expired', [], 'staff'), 'danger');
            }

            try {
                $result = $section->handle($ctx);
            } catch (\Throwable $e) {
                $db->rollBack();
                (new Log())->error('staff', 'Staff panel section failed', [
                    'section' => $sectionKey,
                    'action'  => $action,
                    'error'   => $e->getMessage(),
                ]);
                $result = Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('panel.section.failure', [], 'staff'), 'danger');
            }

            if ($result->kind === 'redirect') {
                self::redirect($result->target, $result->message, $result->type);
            }
            if ($result->kind === 'notfound') {
                Load::error(404);
            }
            if ($result->kind === 'download') {
                $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $result->target) ?: 'export.csv';
                Http::send(new \Symfony\Component\HttpFoundation\Response(
                    (string) ($result->data['content'] ?? ''),
                    200,
                    [
                        'Content-Type'           => (string) ($result->data['contentType'] ?? 'text/csv; charset=UTF-8'),
                        'Content-Disposition'    => 'attachment; filename="' . $safeName . '"',
                        'Cache-Control'          => 'private, no-store',
                        'X-Content-Type-Options' => 'nosniff',
                    ]
                ));
            }
            $pageTitle = \JH\Language::service()->trans('panel.title', ['%title%' => $section->title()], 'staff');
        }

        Http::response(View::render('staff/panel.latte', [
            'title'           => $pageTitle,
            'isHome'          => $isHome,
            'homeUrl'         => self::BASE,
            'navGroups'       => self::navGroups($sections, $isHome ? '' : (string) $sectionKey),
            'flash'           => self::pullFlash(),
            'sectionTemplate' => $result->target,
            'base'            => $ctx->baseUrl,
            'csrfKey'         => Csrf::KEY,
            'csrfToken'       => Csrf::token(),
        ] + $result->data), 200, $sectionKey === 'system-logs' ? [
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ] : []);
    }

    // ---- navigation and home page ----

    /**
     * Sidebar entries grouped by heading. Group order follows the first section of each group.
     * @param array<string, Section> $sections
     * @return array<string, list<array{key: string, title: string, icon: string, url: string, active: bool}>>
     */
    private static function navGroups(array $sections, string $activeKey): array
    {
        $groups = [];
        foreach ($sections as $s) {
            $groups[$s->group()][] = [
                'key'    => $s->key(),
                'title'  => $s->title(),
                'icon'   => $s->icon(),
                'url'    => self::BASE . $s->key() . '/',
                'active' => $s->key() === $activeKey,
            ];
        }
        return $groups;
    }

    /**
     * Cards for the home page, grouped like the sidebar.
     * @param array<string, Section> $sections
     */
    private static function homeGroups(array $sections, Context $ctx): array
    {
        $cache = \JH\Init\Init::cache();
        $groups = [];
        foreach ($sections as $s) {
            $sumKey = 'staff_summary_v1_' . $s->key();
            $cached = $cache->get($sumKey);
            if ($cached !== false) {
                $summary = $cached === '' ? null : (string) $cached;
            } else {
                try {
                    $summary = $s->summary($ctx);
                } catch (\Throwable) {
                    $summary = null;                // a broken summary must never break the home page
                }
                try {
                    $cache->set($sumKey, $summary ?? '', 30);
                } catch (\Throwable) {
                }
            }
            $groups[$s->group()][] = [
                'key'         => $s->key(),
                'title'       => $s->title(),
                'icon'        => $s->icon(),
                'url'         => self::BASE . $s->key() . '/',
                'description' => $s->description(),
                'summary'     => $summary,
            ];
        }
        return $groups;
    }

    private static function roleName(Context $ctx): string
    {
        $row = $ctx->db->run('SELECT name FROM roles WHERE id = ?', [$ctx->roleId()], 'FETCH');
        return is_array($row) ? (string) $row['name'] : '';
    }

    /** @return array{pendingReports:int,queueDepth:int,workerOnline:bool,workerPaused:bool,diskFreePct:?float,diskFreeHuman:string} */
    private static function homeMetrics(Context $ctx): array
    {
        $cache = \JH\Init\Init::cache();
        $cached = $cache->get('staff_home_metrics_v1');
        if (\is_array($cached)) {
            return $cached;
        }

        $pendingReports = 0;
        try {
            $pendingReports = (int) $ctx->db->run("SELECT COUNT(*) FROM reports WHERE dealtwith = '0'", null, 'COUNT');
        } catch (\Throwable) {
        }

        $queueDepth = 0;
        try {
            $queueDepth += (int) $ctx->db->run('SELECT COUNT(*) FROM messenger_messages', null, 'COUNT');
        } catch (\Throwable) {
        }
        try {
            $queueDepth += (int) $ctx->db->run('SELECT COUNT(*) FROM search_queue', null, 'COUNT');
        } catch (\Throwable) {
        }

        $workerOnline = false;
        $workerPaused = false;
        try {
            $info = \JH\Torrent\ScrapeQueue::monitoringInfo();
            $workerOnline = !empty($info['workerOnline']);
            $workerPaused = \JH\Torrent\ScrapeQueue::isWorkerPaused();
        } catch (\Throwable) {
        }

        $root = rtrim(\JH\Common\Config::folder(), '/\\');
        $free = @disk_free_space($root);
        $total = @disk_total_space($root);
        $freePct = ($free !== false && $total !== false && $total > 0) ? round(($free / $total) * 100, 1) : null;
        $freeHuman = $free !== false ? \JH\Torrent\View::mkSize($free, 1) : 'N/A';

        $result = [
            'pendingReports' => $pendingReports,
            'queueDepth'     => $queueDepth,
            'workerOnline'   => $workerOnline,
            'workerPaused'   => $workerPaused,
            'diskFreePct'    => $freePct,
            'diskFreeHuman'  => $freeHuman,
        ];
        try {
            $cache->set('staff_home_metrics_v1', $result, 20);
        } catch (\Throwable) {
        }
        return $result;
    }

    /** @return array{siteOnline:bool,appDebug:bool,cacheType:string,cspEnforce:bool,secretBoxReady:bool} */
    private static function homeQuickStatus(): array
    {
        $cfg = \JH\Common\Config::siteConfig();
        $secretStatus = \JH\Security\SecretBox::status();
        return [
            'siteOnline' => (bool) ($cfg['SITE_ONLINE'] ?? true),
            'appDebug' => \defined('APP_DEBUG') && APP_DEBUG,
            'cacheType' => strtolower(trim((string) ($cfg['cache_type'] ?? 'disk'))),
            'cspEnforce' => (bool) ($cfg['csp_enforce'] ?? false),
            'secretBoxReady' => $secretStatus['configured'],
        ];
    }

    /**
     * @param array<string, Section> $sections
     * @return list<array{key:string,title:string,icon:string,url:string}>
     */
    private static function homeQuickLinks(array $sections): array
    {
        $links = [];
        foreach (['site-config', 'access-config', 'cache-config', 'server-info', 'audit'] as $key) {
            if (!isset($sections[$key])) {
                continue;
            }
            $s = $sections[$key];
            $links[] = [
                'key' => $key,
                'title' => $s->title(),
                'icon' => $s->icon(),
                'url' => self::BASE . $key . '/',
            ];
        }
        return $links;
    }

    // ---- sections ----

    /** @return array<string, Section> every section found on disk, ordered */
    public static function sections(): array
    {
        if (self::$sections !== null) {
            return self::$sections;
        }

        $sectionsDir = __DIR__ . '/Sections';
        $dirMtime = (int) @filemtime($sectionsDir);
        $cacheFile = rtrim(\JH\Common\Config::folder(), '/\\') . '/cache/router/staff_sections.php';
        $isDebug = \defined('APP_DEBUG') && APP_DEBUG;

        if (!$isDebug && is_file($cacheFile)) {
            $cached = @include $cacheFile;
            if (\is_array($cached) && ($cached['mtime'] ?? null) === $dirMtime && \is_array($cached['classes'] ?? null)) {
                $found = [];
                foreach ($cached['classes'] as $key => $class) {
                    if (\is_string($key) && \is_string($class) && class_exists($class) && is_subclass_of($class, Section::class)) {
                        $found[$key] = new $class();
                    }
                }
                if ($found !== []) {
                    return self::$sections = $found;
                }
            }
        }

        $found = [];
        foreach (glob($sectionsDir . '/*Section.php') ?: [] as $file) {
            require_once $file;                 // so a new section works even before the autoloader knows about it
            $class = __NAMESPACE__ . '\\Sections\\' . basename($file, '.php');
            if (!is_subclass_of($class, Section::class)) {
                continue;
            }
            $section = new $class();
            if (preg_match('/^[a-z0-9-]+$/', $section->key()) === 1) {
                $found[$section->key()] = $section;
            }
        }

        uasort($found, static fn (Section $a, Section $b): int => [$a->order(), $a->key()] <=> [$b->order(), $b->key()]);

        if (!$isDebug) {
            $classMap = [];
            foreach ($found as $key => $section) {
                $classMap[$key] = $section::class;
            }
            \JH\Cache\PhpFileCache::write($cacheFile, ['mtime' => $dirMtime, 'classes' => $classMap], 'stf_');
        }

        return self::$sections = $found;
    }

    /** @return array<string, Section> only the sections this user may open */
    private static function visibleSections(array $user, bool $isAdmin): array
    {
        return array_filter(
            self::sections(),
            static fn (Section $s): bool => $isAdmin || $s->canAccess($user)
        );
    }

    /** Makes sure every permission declared by a section exists, so it shows up in the role editor. */
    public static function syncPermissions(Dbexec $db): void
    {
        $rows = [];
        foreach (self::sections() as $section) {
            foreach ($section->permissions() as $key => $label) {
                $rows[] = [$key, $label, self::CATEGORY, null];
            }
        }
        $db->batchInsert('permissions', ['perm_key', 'label', 'category', 'legacy_column'], $rows, ignore: true);
    }

    // ---- cache invalidation used by the sections ----

    public static function forgetRole(int $roleId): void
    {
        Permissions::flush($roleId);
        self::cacheDelete("roles_{$roleId}");            // the role row cached by the User class
    }

    public static function forgetUser(int $userId, string $username = ''): void
    {
        Permissions::flush(null, $userId);
        \JH\User\User::invalidateCache($userId, $username);
        Init::invalidateAuthState($userId);
    }

    private static function cacheDelete(string $key): void
    {
        try {
            Init::cache()->delete($key);
        } catch (\Throwable) {
            // cache is only an optimisation
        }
    }

    // ---- flash messages and redirects ----

    private static function session(): \Symfony\Component\HttpFoundation\Session\Session
    {
        $session = Http::session();
        if (!$session->isStarted()) {
            $session->start();
        }
        return $session;
    }

    private static function redirect(string $url, ?string $message = null, string $type = 'success'): never
    {
        if ($message !== null && $message !== '') {
            $session = self::session();
            $flash = $session->get('staff_flash', []);
            if (!is_array($flash)) {
                $flash = [];
            }
            $flash[] = ['type' => $type, 'text' => $message];
            $session->set('staff_flash', $flash);
        }
        Http::send(new \Symfony\Component\HttpFoundation\RedirectResponse($url, 303));
    }

    /** @return list<array{type: string, text: string}> */
    private static function pullFlash(): array
    {
        $session = self::session();
        $flash = $session->get('staff_flash', []);
        $session->remove('staff_flash');
        return is_array($flash) ? $flash : [];
    }
}
