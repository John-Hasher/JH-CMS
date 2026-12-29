<?php
declare(strict_types=1);
namespace JH\Theme;

use Latte\Engine;
use JH\Init\Init;
use JH\Torrent\Category;
use JH\DB\Dbexec;
use JH\Language;
use JH\Http;
use function permission;

final class Functions
{
    /** @var array<string, string> */
    private static array $assetVersions = [];
    /** @var array<string, int|array{mtime: int, sri?: string}>|null */
    private static ?array $assetManifest = null;
    private static ?\JH\User\User $memoUser = null;
    private static ?int $memoUserId = null;
    private ?array $navCatsCache = null;
    private ?array $allCatsCache = null;
    /** @var array<int, int> */
    private array $unreadCache = [];

    /**
     * @return array<string, int|array{mtime: int, sri?: string}>
     */
    private static function loadAssetManifest(): array
    {
        if (self::$assetManifest !== null) {
            return self::$assetManifest;
        }
        $manifest = [];
        if (!\defined('APP_DEBUG') || !APP_DEBUG) {
            $manifestPath = rtrim(\JH\Common\Config::folder(), '/\\') . '/cache/config/assets_manifest.php';
            if (is_file($manifestPath)) {
                $loaded = @include $manifestPath;
                if (\is_array($loaded)) {
                    $manifest = $loaded;
                }
            }
        }
        return self::$assetManifest = $manifest;
    }

    public static function asset(string $path): string
    {
        $clean = '/' . ltrim(strtok($path, '?') ?: $path, '/');
        if (isset(self::$assetVersions[$clean])) {
            return self::$assetVersions[$clean];
        }
        $manifest = self::loadAssetManifest();
        if (isset($manifest[$clean])) {
            $entry = $manifest[$clean];
            $mtime = \is_array($entry) ? (int) $entry['mtime'] : (int) $entry;
            if ($mtime > 0) {
                return self::$assetVersions[$clean] = $clean . '?v=' . $mtime;
            }
        }
        $full = rtrim(\JH\Common\Config::publicFolder(), '/\\') . $clean;
        $mtime = @filemtime($full);
        return self::$assetVersions[$clean] = $mtime !== false ? ($clean . '?v=' . $mtime) : $clean;
    }

    public static function sri(string $path): string
    {
        $clean = '/' . ltrim(strtok($path, '?') ?: $path, '/');
        $manifest = self::loadAssetManifest();
        $entry = $manifest[$clean] ?? null;
        return \is_array($entry) ? (string) ($entry['sri'] ?? '') : '';
    }

    public static function manifestCount(): int
    {
        return \count(self::loadAssetManifest());
    }

    public function register(Engine $latte): void
    {
        $latte->addFunction('t', fn($key, $domain = 'common', $params = []) =>
            Language::service()->trans($key, $params, $domain)
        );
        $latte->addFunction('permission', fn($permission) =>
            permission($permission)
        );
        $latte->addFunction('timetag', fn($datetime) =>
            \JH\Common\Time::timeTag($datetime)
        );
        $userId = Http::getSession('CURUSER', null)['id'] ?? null;
        $latte->addFunction('userObj', static function () use ($userId): ?\JH\User\User {
            if ($userId === null) {
                return null;
            }
            $uid = (int) $userId;
            if (self::$memoUserId !== $uid || self::$memoUser === null) {
                self::$memoUserId = $uid;
                self::$memoUser = new \JH\User\User('id', $uid);
            }
            return self::$memoUser;
        });
        $latte->addFunction('nav_categories', fn() => $this->navCategories());
        $latte->addFunction('all_categories', fn() => $this->allCategories());
        $latte->addFunction('unread_messages', fn($uid) => $this->unreadMessages($uid));
        $latte->addFunction('load_blocks', fn($type) => $this->capture(fn() => Template::loadBlocks($type)));
        $latte->addFunction('footer_js', fn($inline) => $this->capture(fn() => Template::printJsScript($inline)));
        $latte->addFunction('page_time', fn() => number_format(microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'], 4));
        $latte->addFunction('asset', fn(string $path) => self::asset($path));
        $latte->addFunction('sri', fn(string $path) => self::sri($path));
        $latte->addFunction('i18n_js', fn(?string $locale = null) => self::asset(Language::jsBundlePath($locale)));
    }

    private function navCategories(): array
    {
        if ($this->navCatsCache !== null) {
            return $this->navCatsCache;
        }
        $cache = Init::cache();
        $cols  = $cache->get('nav_categories');

        if ($cols === false) {
            $cols = [[], []];
            foreach ((new Category())->parentCats() as $i => $c) {
                $cols[$i % 2][] = ['name' => $c['name'], 'icon' => $c['icon']];
            }
            $cache->set('nav_categories', $cols, 900);
        }

        return $this->navCatsCache = \is_array($cols) ? $cols : [[], []];
    }

    /**
     * Cached category hierarchy (parent categories + nested subcategories) for forms & filters.
     *
     * @return array<int, array{id: int, name: string, slug: string, icon: string, subs: array<int, array{id: int, name: string, slug: string, icon: string}>}>
     */
    private function allCategories(): array
    {
        if ($this->allCatsCache !== null) {
            return $this->allCatsCache;
        }
        $cache = Init::cache();
        $tree = $cache->get('all_categories_tree_v1');
        if (\is_array($tree)) {
            return $this->allCatsCache = $tree;
        }

        $cat = new Category();
        $tree = [];
        foreach ($cat->parentCats() as $p) {
            $pid = (int) ($p['id'] ?? 0);
            $pName = (string) ($p['name'] ?? '');
            $subs = [];
            foreach ($cat->subCats($pid) as $s) {
                $sName = (string) ($s['name'] ?? '');
                $subs[] = [
                    'id'   => (int) ($s['id'] ?? 0),
                    'name' => $sName,
                    'slug' => str_replace(' ', '', strtolower($sName)),
                    'icon' => (string) ($s['icon'] ?? 'tag'),
                ];
            }
            $tree[] = [
                'id'   => $pid,
                'name' => $pName,
                'slug' => str_replace(' ', '', strtolower($pName)),
                'icon' => (string) ($p['icon'] ?? 'folder'),
                'subs' => $subs,
            ];
        }
        $cache->set('all_categories_tree_v1', $tree, 900);
        return $this->allCatsCache = $tree;
    }

    private function unreadMessages(int $uid): int
    {
        return $this->unreadCache[$uid] ??= \JH\Chat\Chat::unreadCount($uid);
    }

    private function capture(callable $fn): string
    {
        ob_start();
        $fn();
        return ob_get_clean();
    }
}
