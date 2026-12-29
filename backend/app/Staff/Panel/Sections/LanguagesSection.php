<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Init\Init;
use JH\Language;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

/**
 * View, add, edit, and remove site languages in the `languages` table,
 * inspect their translation folder locations on disk, and clear the translation cache.
 */
final class LanguagesSection extends Section
{
    private const string CACHE_KEY = 'language_map';

    public function key(): string
    {
        return 'languages';
    }

    public function title(): string
    {
        return self::t('languages.title');
    }

    public function permission(): string
    {
        return 'staff.languages.manage';
    }

    public function group(): string
    {
        return self::t('group.configuration');
    }

    public function description(): string
    {
        return self::t('languages.description');
    }

    public function icon(): string
    {
        return 'bi-translate';
    }

    public function order(): int
    {
        return 78;
    }

    public function permissions(): array
    {
        return [$this->permission() => self::t('languages.permission')];
    }

    public function summary(Context $ctx): ?string
    {
        try {
            $count = (int) $ctx->db->run('SELECT COUNT(*) FROM languages', null, 'COUNT');
            return self::t('languages.summary', ['%count%' => $count]);
        } catch (\Throwable) {
            return null;
        }
    }

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list' => $this->dashboard($ctx),
            'add'        => $ctx->isPost() ? $this->add($ctx) : Result::notFound(),
            'save'       => $ctx->isPost() ? $this->save($ctx) : Result::notFound(),
            'delete'     => $ctx->isPost() ? $this->delete($ctx) : Result::notFound(),
            'flush'      => $ctx->isPost() ? $this->flushCache($ctx) : Result::notFound(),
            default      => Result::notFound(),
        };
    }

    private function baseLangDir(): string
    {
        return rtrim(Config::folder(), '/\\') . '/assets/lang';
    }

    /**
     * Normalises a user-supplied folder location to a clean project-relative path (e.g. "assets/lang/fr").
     * Rejects path traversal ("..") or characters outside safe path segments.
     */
    public static function normalizeFolder(string $input, string $locale): ?string
    {
        $raw = trim(str_replace('\\', '/', $input), " \t\n\r\0\x0B/");
        if ($raw === '' || str_ends_with($raw, '.php')) {
            return 'assets/lang/' . $locale;
        }
        if (str_contains($raw, '..') || preg_match('#^[A-Za-z0-9_\-/]{1,200}$#', $raw) !== 1) {
            return null;
        }
        if (!str_contains($raw, '/')) {
            return 'assets/lang/' . $raw;
        }
        if (!str_starts_with($raw, 'assets/lang/')) {
            return null;
        }
        return $raw;
    }

    private static function validLocale(string $locale): bool
    {
        return preg_match('/^[a-z]{2,8}(?:_[A-Za-z0-9]{2,8})?$/', $locale) === 1;
    }

    /** @return list<array{folder:string,relPath:string,fileCount:int}> */
    private function discoverFolders(): array
    {
        $base = $this->baseLangDir();
        if (!is_dir($base)) {
            return [];
        }
        $out = [];
        foreach (glob($base . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            if (preg_match('/^[A-Za-z0-9_\-]{1,20}$/', $name) !== 1) {
                continue;
            }
            $files = glob($dir . '/*.php') ?: [];
            $out[] = [
                'folder'    => $name,
                'relPath'   => 'assets/lang/' . $name,
                'fileCount' => \count($files),
            ];
        }
        usort($out, static fn(array $a, array $b): int => strcmp($a['folder'], $b['folder']));
        return $out;
    }

    private function rows(Context $ctx): array
    {
        $rows = $ctx->db->run('SELECT id, name, locale, uri FROM languages ORDER BY id ASC', null, 'ALL');
        return \is_array($rows) ? $rows : [];
    }

    private function dashboard(Context $ctx): Result
    {
        $siteCfg       = Config::siteConfig();
        $defaultId     = (int) ($siteCfg['default_language'] ?? 1);
        $root          = rtrim(Config::folder(), '/\\') . '/';
        $baseDir       = $this->baseLangDir();

        $discovered = $this->discoverFolders();
        $registeredFolders = [];
        $languages = [];

        foreach ($this->rows($ctx) as $row) {
            $id     = (int) $row['id'];
            $locale = (string) $row['locale'];
            $rawUri = (string) ($row['uri'] ?? '');
            $folder = self::normalizeFolder($rawUri, $locale) ?? ('assets/lang/' . $locale);
            $absDir = $root . $folder;
            $exists = is_dir($absDir);
            $files  = $exists ? (glob($absDir . '/*.php') ?: []) : [];

            $registeredFolders[$folder] = true;
            $registeredFolders['assets/lang/' . $locale] = true;

            $languages[] = [
                'id'        => $id,
                'name'      => (string) $row['name'],
                'locale'    => $locale,
                'folder'    => $folder,
                'absPath'   => $absDir,
                'exists'    => $exists,
                'fileCount' => \count($files),
                'domains'   => array_map(static fn(string $f): string => pathinfo($f, PATHINFO_FILENAME), $files),
                'isDefault' => $id === $defaultId,
            ];
        }

        $unregistered = array_values(array_filter(
            $discovered,
            static fn(array $d): bool => !isset($registeredFolders[$d['relPath']])
        ));

        return Result::view('sections/languages.latte', [
            'baseDir'       => $baseDir,
            'baseWritable'  => is_dir($baseDir) && is_writable($baseDir),
            'languages'     => $languages,
            'unregistered'  => $unregistered,
            'defaultLocale' => $defaultLocale,
        ]);
    }

    private function add(Context $ctx): Result
    {
        $name   = trim((string) ($ctx->post['name'] ?? ''));
        $locale = trim((string) ($ctx->post['locale'] ?? ''));
        $rawUri = trim((string) ($ctx->post['folder'] ?? ''));
        $mkdir  = ($ctx->post['create_folder'] ?? '') === '1';

        if ($name === '' || mb_strlen($name) > 64 || !self::validLocale($locale)) {
            return Result::redirect($ctx->baseUrl, self::t('languages.invalid'), 'danger');
        }

        $folder = self::normalizeFolder($rawUri, $locale);
        if ($folder === null) {
            return Result::redirect($ctx->baseUrl, self::t('languages.invalid.folder'), 'danger');
        }

        $dup = $ctx->db->run('SELECT id FROM languages WHERE locale = ? OR LOWER(name) = LOWER(?) LIMIT 1', [$locale, $name], 'FETCH');
        if (\is_array($dup)) {
            return Result::redirect($ctx->baseUrl, self::t('languages.duplicate'), 'warning');
        }

        $absDir = rtrim(Config::folder(), '/\\') . '/' . $folder;
        if ($mkdir && !is_dir($absDir)) {
            @mkdir($absDir, 0755, true);
        }

        $ctx->db->run(
            'INSERT INTO languages (name, locale, uri) VALUES (?, ?, ?)',
            [$name, $locale, $folder]
        );

        self::invalidateCaches();
        Audit::log($ctx, 'languages.add', $this->key(), ['name' => $name, 'locale' => $locale, 'folder' => $folder]);

        return Result::redirect($ctx->baseUrl, self::t('languages.added', ['%name%' => $name]));
    }

    private function save(Context $ctx): Result
    {
        $posted = $ctx->post['languages'] ?? [];
        if (!\is_array($posted)) {
            return Result::redirect($ctx->baseUrl, self::t('languages.invalid'), 'danger');
        }

        $current = [];
        foreach ($this->rows($ctx) as $row) {
            $current[(int) $row['id']] = $row;
        }

        $updates = [];
        $seenLocales = [];
        foreach ($posted as $id => $data) {
            $id = (int) $id;
            if (!isset($current[$id]) || !\is_array($data)) {
                return Result::redirect($ctx->baseUrl, self::t('languages.invalid'), 'danger');
            }
            $name   = trim((string) ($data['name'] ?? ''));
            $locale = trim((string) ($data['locale'] ?? ''));
            $folder = self::normalizeFolder((string) ($data['folder'] ?? ''), $locale);

            if ($name === '' || mb_strlen($name) > 64 || !self::validLocale($locale) || $folder === null) {
                return Result::redirect($ctx->baseUrl, self::t('languages.invalid'), 'danger');
            }
            if (isset($seenLocales[$locale])) {
                return Result::redirect($ctx->baseUrl, self::t('languages.duplicate'), 'warning');
            }
            $seenLocales[$locale] = true;
            $updates[$id] = ['name' => $name, 'locale' => $locale, 'uri' => $folder];
        }

        $ctx->db->begin();
        foreach ($updates as $id => $u) {
            $ctx->db->run(
                'UPDATE languages SET name = ?, locale = ?, uri = ? WHERE id = ?',
                [$u['name'], $u['locale'], $u['uri'], $id]
            );
        }
        $ctx->db->commit();

        self::invalidateCaches();
        Audit::log($ctx, 'languages.save', $this->key(), ['count' => \count($updates)]);

        return Result::redirect($ctx->baseUrl, self::t('languages.saved'));
    }

    private function delete(Context $ctx): Result
    {
        $id = $ctx->id ?? 0;
        if ($id <= 0) {
            return Result::notFound();
        }
        $row = $ctx->db->run('SELECT id, name, locale FROM languages WHERE id = ?', [$id], 'FETCH');
        if (!\is_array($row)) {
            return Result::notFound();
        }

        $siteCfg       = Config::siteConfig();
        $defaultId     = (int) ($siteCfg['default_language'] ?? 1);
        if ($id === $defaultId) {
            return Result::redirect($ctx->baseUrl, self::t('languages.delete.default'), 'warning');
        }

        $ctx->db->run('DELETE FROM languages WHERE id = ?', [$id]);
        self::invalidateCaches();
        Audit::log($ctx, 'languages.delete', $this->key(), ['id' => $id, 'locale' => $row['locale']]);

        return Result::redirect($ctx->baseUrl, self::t('languages.deleted', ['%name%' => (string) $row['name']]));
    }

    private function flushCache(Context $ctx): Result
    {
        self::invalidateCaches();
        Audit::log($ctx, 'languages.flush_cache', $this->key(), []);
        return Result::redirect($ctx->baseUrl, self::t('languages.cache.cleared'));
    }

    private static function invalidateCaches(): void
    {
        try {
            Init::cache()->delete(self::CACHE_KEY);
        } catch (\Throwable) {
        }
        Language::clearCache();
    }

    private static function t(string $key, array $params = []): string
    {
        return Language::service()->trans($key, $params, 'staff');
    }
}
