<?php
declare(strict_types=1);
namespace JH;

use JH\Common\Config;
use JH\Http;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Translation\Loader\PhpFileLoader;

class Language
{
    private const CACHE_TTL = 3600;

    private static ?Translator $instance = null;

    /** @var list<array{id:int,name:string,locale:string,uri:string}>|null */
    private static ?array $availableCache = null;

    private static bool $resolvingDefaultLocale = false;

    private static ?string $defaultLocaleCache = null;

    /* ------------------------------------------------------------------ *
     * Public API
     * ------------------------------------------------------------------ */

    private static function hasDatabaseConfig(): bool
    {
        return !empty($_ENV['DB_HOST']) || getenv('DB_HOST') !== false;
    }

    /**
     * Resolves the site's fallback locale code from `default_language`.
     */
    public static function defaultLocale(): string
    {
        if (self::$defaultLocaleCache !== null) {
            return self::$defaultLocaleCache;
        }
        if (self::$resolvingDefaultLocale) {
            return 'en';
        }
        self::$resolvingDefaultLocale = true;
        try {
            if (self::$availableCache === null && !self::hasDatabaseConfig()) {
                return self::$defaultLocaleCache = 'en';
            }
            $defaultId = (int) (Config::siteConfig()['default_language'] ?? 1);
            foreach (self::available() as $row) {
                if ($row['id'] === $defaultId) {
                    return self::$defaultLocaleCache = self::sanitizeLocale($row['locale']);
                }
            }
        } catch (\Throwable) {
        } finally {
            self::$resolvingDefaultLocale = false;
        }
        return self::$defaultLocaleCache = 'en';
    }

    /**
     * Single shared Symfony Translator. The active locale is re-applied on
     * every call so a session locale change is honoured even after the
     * instance has been built (long-running workers, mid-request switches).
     */
    public static function service(): Translator
    {
        $sessionLocale = Http::getSession('locale');
        if (self::$instance !== null) {
            $active = is_string($sessionLocale) && $sessionLocale !== ''
                ? self::sanitizeLocale($sessionLocale, self::defaultLocale())
                : self::defaultLocale();
            if (self::$instance->getLocale() !== $active) {
                self::$instance->setLocale($active);
            }
            return self::$instance;
        }

        $fallbackLocale = self::defaultLocale();
        $locale = is_string($sessionLocale) && $sessionLocale !== ''
            ? self::sanitizeLocale($sessionLocale, $fallbackLocale)
            : $fallbackLocale;

        return self::$instance = self::boot($locale, $fallbackLocale);
    }

    /**
     * Clears translator cache, JS bundles and cached language lists.
     */
    public static function clearCache(): void
    {
        self::resetInstance();

        $cacheDir = self::cacheDir();
        foreach (glob($cacheDir . '/*') ?: [] as $cacheFile) {
            if (is_file($cacheFile)) {
                if (\function_exists('opcache_invalidate') && str_ends_with($cacheFile, '.php')) {
                    @opcache_invalidate($cacheFile, true);
                }
                @unlink($cacheFile);
            }
        }

        $i18nDir = rtrim(Config::publicFolder(), '/\\') . '/static/js/i18n';
        foreach (glob($i18nDir . '/*.js') ?: [] as $bundleFile) {
            if (is_file($bundleFile)) {
                @unlink($bundleFile);
            }
        }

        try {
            $cache = \JH\Init\Init::cache();
            $cache->delete('language_map');
            $cache->delete('languages_list');
        } catch (\Throwable) {
            // cache backend unavailable: nothing more to clear
        }
    }

    public static function resetInstance(): void
    {
        self::$instance = null;
        self::$availableCache = null;
        self::$defaultLocaleCache = null;
    }

    /**
     * All languages from the `languages` table (cached for 1 hour).
     * @return list<array{id:int,name:string,locale:string,uri:string}>
     */
    public static function available(): array
    {
        if (self::$availableCache !== null) {
            return self::$availableCache;
        }
        if (!self::hasDatabaseConfig()) {
            return [];
        }
        try {
            $cache  = \JH\Init\Init::cache();
            $cached = $cache->get('languages_list');
            if (\is_array($cached) && $cached !== []) {
                return self::$availableCache = $cached;
            }

            $rows = (new \JH\DB\Dbexec())->run('SELECT id, name, locale, uri FROM languages ORDER BY id ASC', null, 'ALL');
            $out  = [];
            foreach (\is_array($rows) ? $rows : [] as $r) {
                $id     = (int) ($r['id'] ?? 0);
                $locale = trim((string) ($r['locale'] ?? ''));
                if ($id <= 0 || $locale === '') {
                    continue;
                }
                $out[] = [
                    'id'     => $id,
                    'name'   => (string) ($r['name'] ?? $locale),
                    'locale' => $locale,
                    'uri'    => (string) ($r['uri'] ?? ''),
                ];
            }
            if ($out !== []) {
                $cache->set('languages_list', $out, self::CACHE_TTL);
            }
            return self::$availableCache = $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Generates/refreshes /static/js/i18n/{locale}.js when missing or stale
     * and returns its web path.
     */
    public static function jsBundlePath(?string $locale = null): string
    {
        $raw        = trim((string) ($locale ?: self::service()->getLocale()));
        $safeLocale = preg_replace('/[^a-zA-Z0-9_-]/', '', $raw) ?: 'en';
        $root       = rtrim(Config::folder(), '/\\');
        $publicRoot = rtrim(Config::publicFolder(), '/\\');
        $rel        = '/static/js/i18n/' . $safeLocale . '.js';
        $full       = $publicRoot . $rel;

        // Production: an existing bundle is trusted until clearCache() runs.
        if (!self::isDebug() && is_file($full)) {
            return $rel;
        }

        $sources    = [$root . '/assets/lang/en/js.php', $root . '/assets/lang/' . $safeLocale . '/js.php'];
        $customDirs = self::customLanguageDirs();
        if (isset($customDirs[$safeLocale])) {
            $sources[] = rtrim($customDirs[$safeLocale], '/\\') . '/js.php';
        }

        if (self::isStale($full, $sources)) {
            $json = json_encode(
                self::jsCatalog($safeLocale),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
                | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
            );
            self::atomicWrite($full, 'window.jh_i18n = ' . $json . ";\n");
        }

        return $rel;
    }

    /**
     * Builds a locale's JS translation dictionary (falling back to the 'en'
     * value per key).
     * @return array<string,string>
     */
    public static function jsCatalog(?string $locale = null): array
    {
        $enFile   = rtrim(Config::folder(), '/\\') . '/assets/lang/en/js.php';
        $defaults = is_file($enFile) ? (require $enFile) : [];
        if (!is_array($defaults)) {
            return [];
        }

        $translator   = self::service();
        $targetLocale = $locale !== null && $locale !== '' ? $locale : $translator->getLocale();

        $catalog = [];
        foreach ($defaults as $key => $fallback) {
            $translated = $translator->trans((string) $key, [], 'js', $targetLocale);
            $catalog[(string) $key] = ($translated !== '' && $translated !== $key)
                ? $translated
                : (string) $fallback;
        }
        return $catalog;
    }

    /* ------------------------------------------------------------------ *
     * Internals
     * ------------------------------------------------------------------ */

    private static function boot(string $locale, string $fallbackLocale): Translator
    {
        $cacheDir = self::cacheDir();
        $isDebug  = self::isDebug();
        $manifest = self::loadManifest($cacheDir, $isDebug);

        $options = [];
        if ($isDebug) {
            // Vary Symfony's compiled-catalogue cache key by file mtimes.
            $revisions = [];
            foreach ($manifest as $entry) {
                $modified = @filemtime($entry['path']);
                if ($modified !== false) {
                    $revisions[$entry['path']] = $modified;
                }
            }
            if ($revisions !== []) {
                $options['translation_files'] = $revisions;
            }
        }

        $translator = new Translator($locale, null, $cacheDir, false, $options);
        $translator->setFallbackLocales([$fallbackLocale]);
        $translator->addLoader('php', new PhpFileLoader());
        foreach ($manifest as $entry) {
            if ($entry['locale'] !== $locale && $entry['locale'] !== $fallbackLocale) {
                continue;
            }
            $translator->addResource('php', $entry['path'], $entry['locale'], $entry['domain']);
        }
        return $translator;
    }

    /**
     * @return list<array{path:string,locale:string,domain:string}>
     */
    private static function loadManifest(string $cacheDir, bool $isDebug): array
    {
        $manifestFile = $cacheDir . '/_resources.manifest.php';

        if (!$isDebug && is_file($manifestFile)) {
            $loaded = @include $manifestFile;
            if (\is_array($loaded)) {
                return $loaded;
            }
        }

        $manifest = self::buildManifest(Config::folder() . 'assets/lang', self::customLanguageDirs());

        if (!$isDebug) {
            self::atomicWrite($manifestFile, "<?php\nreturn " . var_export($manifest, true) . ";\n");
        }
        return $manifest;
    }

    /**
     * Pure scan of translation files.
     *
     * @param array<string,string> $customDirs locale => absolute dir
     * @return list<array{path:string,locale:string,domain:string}>
     * @internal exposed for tests
     */
    public static function buildManifest(string $baseDir, array $customDirs = []): array
    {
        $manifest = [];

        $files = is_dir($baseDir) ? glob($baseDir . '/*/*.php') : [];
        if ($files === false) {
            throw new \RuntimeException('Could not list translation files.');
        }
        foreach ($files as $filePath) {
            $manifest[] = [
                'path'   => $filePath,
                'locale' => basename(\dirname($filePath)),
                'domain' => pathinfo($filePath, PATHINFO_FILENAME),
            ];
        }

        foreach ($customDirs as $locale => $absDir) {
            foreach (glob($absDir . '/*.php') ?: [] as $filePath) {
                $manifest[] = [
                    'path'   => $filePath,
                    'locale' => (string) $locale,
                    'domain' => pathinfo($filePath, PATHINFO_FILENAME),
                ];
            }
        }
        return $manifest;
    }

    /**
     * Returns [locale => absDir] for `languages` rows whose `uri` points to a
     * non-default folder under assets/lang/.
     * @return array<string,string>
     */
    private static function customLanguageDirs(): array
    {
        try {
            if (!self::hasDatabaseConfig()) {
                return [];
            }
            $cache = \JH\Init\Init::cache();
            $map   = $cache->get('language_map', self::CACHE_TTL);
            if (!is_array($map)) {
                $rows = (new \JH\DB\Dbexec())->run('SELECT locale, uri FROM languages', null, 'ALL');
                $map  = [];
                foreach (is_array($rows) ? $rows : [] as $r) {
                    $loc = trim((string) ($r['locale'] ?? ''));
                    $uri = self::normalizeLangUri($loc, (string) ($r['uri'] ?? ''));
                    if ($uri !== null) {
                        $map[$loc] = $uri;
                    }
                }
                $cache->set('language_map', $map, self::CACHE_TTL);
            }

            $root     = rtrim(Config::folder(), '/\\') . '/';
            $langRoot = realpath($root . 'assets/lang');
            if ($langRoot === false) {
                return [];
            }

            $dirs = [];
            foreach ($map as $loc => $rel) {
                $abs = realpath($root . $rel);
                // realpath() resolves symlinks / "..": must remain inside assets/lang
                if ($abs !== false && is_dir($abs) && str_starts_with($abs . DIRECTORY_SEPARATOR, $langRoot . DIRECTORY_SEPARATOR)) {
                    $dirs[(string) $loc] = $abs;
                }
            }
            return $dirs;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Normalises a `languages.uri` value. Returns null when it is empty, not
     * under assets/lang/, traverses upward, contains NUL bytes, or is just the
     * default folder for that locale.
     * @internal exposed for tests
     */
    public static function normalizeLangUri(string $locale, string $uri): ?string
    {
        if ($locale === '' || str_contains($uri, "\0")) {
            return null;
        }
        $uri = trim(str_replace('\\', '/', $uri), '/');
        if (
            !str_starts_with($uri, 'assets/lang/')
            || str_contains($uri, '..')
            || $uri === 'assets/lang/' . $locale
        ) {
            return null;
        }
        return $uri;
    }

    /**
     * Keeps only characters Symfony accepts in a locale; falls back when the
     * result would be empty.
     * @internal exposed for tests
     */
    public static function sanitizeLocale(string $locale, string $default = 'en'): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_@.\-]/', '', trim($locale)) ?? '';
        return $clean !== '' ? $clean : $default;
    }

    /**
     * True when $target is missing or older than any existing source file.
     * @param list<string> $sources
     * @internal exposed for tests
     */
    public static function isStale(string $target, array $sources): bool
    {
        $targetMtime = is_file($target) ? @filemtime($target) : false;
        if ($targetMtime === false) {
            return true;
        }
        foreach ($sources as $src) {
            $srcMtime = is_file($src) ? @filemtime($src) : false;
            if ($srcMtime !== false && $srcMtime > $targetMtime) {
                return true;
            }
        }
        return false;
    }

    /**
     * Writes via temp file + rename so readers never see a partial file, sets
     * readable permissions (tempnam() creates 0600) and invalidates opcache.
     * @internal exposed for tests
     */
    public static function atomicWrite(string $path, string $content, int $mode = 0644): bool
    {
        $dir = \dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = @tempnam($dir, 'jh_');
        if ($tmp === false) {
            return false;
        }
        if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
            @unlink($tmp);
            return false;
        }
        @chmod($tmp, $mode);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        if (\function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        return true;
    }

    /** Single definition of "debug", so every code path agrees. */
    private static function isDebug(): bool
    {
        return \defined('APP_DEBUG') && (bool) APP_DEBUG;
    }

    private static function cacheDir(): string
    {
        return Config::folder() . 'cache/trans';
    }
}
