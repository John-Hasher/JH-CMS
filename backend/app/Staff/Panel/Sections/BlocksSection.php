<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Init\Init;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

/** Manages the `blocks` table: visibility, position, order, and registering block files found in assets/blocks/. */
final class BlocksSection extends Section
{
    public const array POSITIONS = ['left', 'middle_top', 'middle_bottom', 'right'];

    public function key(): string
    {
        return 'blocks';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('blocks.title', [], 'staff');
    }

    public function permission(): string
    {
        return 'staff.blocks.manage';
    }

    public function group(): string
    {
        return \JH\Language::service()->trans('group.configuration', [], 'staff');
    }

    public function description(): string
    {
        return \JH\Language::service()->trans('blocks.description', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-layout-sidebar-inset';
    }

    public function order(): int
    {
        return 77;
    }

    public function permissions(): array
    {
        return [$this->permission() => \JH\Language::service()->trans('blocks.permission', [], 'staff')];
    }

    public function summary(Context $ctx): ?string
    {
        try {
            return (int) $ctx->db->run('SELECT COUNT(*) FROM blocks WHERE enabled = 1', null, 'COUNT') . ' active blocks';
        } catch (\Throwable) {
            return null;
        }
    }

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list' => $this->dashboard($ctx),
            'save' => $ctx->isPost() ? $this->save($ctx) : Result::notFound(),
            'add' => $ctx->isPost() ? $this->add($ctx) : Result::notFound(),
            'delete' => $ctx->isPost() ? $this->delete($ctx) : Result::notFound(),
            default => Result::notFound(),
        };
    }

    /** @return list<string> block names (file names without _block.php) */
    public static function discover(string $dir): array
    {
        $names = [];
        foreach (glob(rtrim($dir, '/\\') . '/*_block.php') ?: [] as $file) {
            $name = substr(basename($file), 0, -strlen('_block.php'));
            if (preg_match('/^[A-Za-z0-9_\-]{1,60}$/', $name) === 1) {
                $names[] = $name;
            }
        }
        sort($names);
        return $names;
    }

    private function dir(): string
    {
        return Config::folder() . '/assets/blocks/';
    }

    private function rows(Context $ctx): array
    {
        $rows = $ctx->db->run('SELECT id, name, position, sort, enabled, roles, collapsible, home_only FROM blocks ORDER BY FIELD(position, \'left\', \'middle_top\', \'middle_bottom\', \'right\'), sort, name', null, 'ALL');
        return \is_array($rows) ? $rows : [];
    }

    /** @return array<int,string> role id => name, with 0 for guests */
    private function roleOptions(Context $ctx): array
    {
        $options = [0 => \JH\Language::service()->trans('blocks.guests', [], 'staff')];
        $rows = $ctx->db->run('SELECT id, name FROM roles ORDER BY id', null, 'ALL');
        foreach (\is_array($rows) ? $rows : [] as $row) {
            $options[(int) $row['id']] = (string) $row['name'];
        }
        return $options;
    }

    /** Normalised comma list of role ids, '' meaning visible to everyone. */
    private static function rolesValue(mixed $posted, array $valid): ?string
    {
        $ids = [];
        foreach (\is_array($posted) ? $posted : [] as $id) {
            $id = filter_var($id, FILTER_VALIDATE_INT);
            if ($id !== false && isset($valid[$id])) {
                $ids[$id] = $id;
            }
        }
        if ($ids === [] || \count($ids) === \count($valid)) {
            return null;
        }
        sort($ids);
        return implode(',', $ids);
    }

    private function dashboard(Context $ctx): Result
    {
        $dir = $this->dir();
        $files = self::discover($dir);
        $registered = [];
        $rows = [];
        foreach ($this->rows($ctx) as $row) {
            $registered[(string) $row['name']] = true;
            $rows[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'position' => (string) $row['position'],
                'sort' => (int) $row['sort'],
                'enabled' => (int) $row['enabled'] === 1,
                'collapsible' => (int) $row['collapsible'] === 1,
                'homeOnly' => (int) $row['home_only'] === 1,
                'roles' => $row['roles'] === null || $row['roles'] === '' ? [] : array_map('intval', explode(',', (string) $row['roles'])),
                'missing' => !is_file($dir . basename((string) $row['name']) . '_block.php'),
            ];
        }
        return Result::view('sections/blocks.latte', [
            'blocks' => $rows,
            'unregistered' => array_values(array_filter($files, static fn(string $n): bool => !isset($registered[$n]))),
            'positions' => self::POSITIONS,
            'roleOptions' => $this->roleOptions($ctx),
        ]);
    }

    private function save(Context $ctx): Result
    {
        $posted = $ctx->post['blocks'] ?? [];
        if (!\is_array($posted)) {
            return $this->fail($ctx);
        }
        $current = [];
        foreach ($this->rows($ctx) as $row) {
            $current[(int) $row['id']] = $row;
        }
        $changes = [];
        $validRoles = $this->roleOptions($ctx);
        foreach ($posted as $id => $data) {
            $id = (int) $id;
            if (!isset($current[$id]) || !\is_array($data)) {
                return $this->fail($ctx);
            }
            $position = (string) ($data['position'] ?? '');
            $sort = filter_var($data['sort'] ?? null, FILTER_VALIDATE_INT);
            if (!\in_array($position, self::POSITIONS, true) || $sort === false || $sort < 0 || $sort > 10000) {
                return $this->fail($ctx);
            }
            $enabled = ($data['enabled'] ?? '0') === '1' ? 1 : 0;
            $collapsible = ($data['collapsible'] ?? '1') === '1' ? 1 : 0;
            $homeOnly = ($data['home_only'] ?? '0') === '1' ? 1 : 0;
            $roles = self::rolesValue($data['roles'] ?? [], $validRoles);
            $old = $current[$id];
            $oldRoles = $old['roles'] === '' ? null : $old['roles'];
            if ($old['position'] !== $position || (int) $old['sort'] !== $sort || (int) $old['enabled'] !== $enabled || (int) $old['collapsible'] !== $collapsible || (int) $old['home_only'] !== $homeOnly || $oldRoles !== $roles) {
                $changes[$id] = ['position' => $position, 'sort' => $sort, 'enabled' => $enabled, 'collapsible' => $collapsible, 'home_only' => $homeOnly, 'roles' => $roles];
            }
        }
        if ($changes === []) {
            return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('blocks.no_changes', [], 'staff'));
        }
        $ctx->db->begin();
        foreach ($changes as $id => $c) {
            $ctx->db->run('UPDATE blocks SET position = ?, sort = ?, enabled = ?, collapsible = ?, home_only = ?, roles = ? WHERE id = ?', [$c['position'], $c['sort'], $c['enabled'], $c['collapsible'], $c['home_only'], $c['roles'], $id], 'EXEC');
        }
        Audit::log($ctx, 'blocks.update', $this->key(), ['changes' => $changes]);
        $ctx->db->commit();
        $this->clearCache();
        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('blocks.saved', [], 'staff'));
    }

    /** Registers block files found in assets/blocks/ that have no row yet. */
    private function add(Context $ctx): Result
    {
        $names = $ctx->post['names'] ?? [];
        $position = (string) ($ctx->post['position'] ?? 'right');
        if (!\is_array($names) || !\in_array($position, self::POSITIONS, true)) {
            return $this->fail($ctx);
        }
        $available = self::discover($this->dir());
        $existing = array_column($this->rows($ctx), 'name');
        $new = array_values(array_unique(array_filter(
            array_map('strval', $names),
            static fn(string $n): bool => \in_array($n, $available, true) && !\in_array($n, $existing, true)
        )));
        if ($new === []) {
            return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('blocks.no_changes', [], 'staff'));
        }
        $next = (int) $ctx->db->run('SELECT COALESCE(MAX(sort), 0) FROM blocks WHERE position = ?', [$position], 'COUNT');
        $insertRows = [];
        foreach ($new as $name) {
            $insertRows[] = [$name, $position, ++$next, 0];
        }
        $ctx->db->begin();
        $ctx->db->batchInsert('blocks', ['name', 'position', 'sort', 'enabled'], $insertRows);
        Audit::log($ctx, 'blocks.add', $this->key(), ['names' => $new, 'position' => $position]);
        $ctx->db->commit();
        $this->clearCache();
        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('blocks.added', [], 'staff'));
    }

    private function delete(Context $ctx): Result
    {
        $id = (int) ($ctx->id ?? 0);
        $row = $ctx->db->run('SELECT name FROM blocks WHERE id = ?', [$id], 'FETCH');
        if (!\is_array($row)) {
            return Result::notFound();
        }
        $ctx->db->begin();
        $ctx->db->run('DELETE FROM blocks WHERE id = ?', [$id]);
        Audit::log($ctx, 'blocks.delete', $this->key(), ['name' => $row['name']]);
        $ctx->db->commit();
        $this->clearCache();
        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('blocks.deleted', [], 'staff'));
    }

    private function fail(Context $ctx): Result
    {
        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('blocks.invalid', [], 'staff'), 'danger');
    }

    private function clearCache(): void
    {
        try {
            $cache = Init::cache();
            foreach (self::POSITIONS as $position) {
                $cache->delete('blocks_v4_' . $position);
            }
        } catch (\Throwable) {
        }
    }
}
