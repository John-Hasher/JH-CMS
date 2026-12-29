<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Init\Init;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use JH\Torrent\Category;

final class TorrentCategoriesSection extends Section
{
    private const string ACCESS = 'staff.torrent-categories.manage';

    public function key(): string
    { return 'torrent-categories'; }
    public function title(): string
    { return $this->trans('torrent.categories.title'); }
    public function permission(): string
    { return self::ACCESS; }
    public function group(): string
    { return $this->trans('group.configuration'); }
    public function description(): string
    { return $this->trans('torrent.categories.description'); }
    public function icon(): string
    { return 'bi-collection-fill'; }
    public function order(): int
    { return 68; }

    public function summary(Context $ctx): ?string
    {
        $count = (int) $ctx->db->run('SELECT COUNT(*) FROM categories', null, 'COUNT');
        return $this->trans('torrent.categories.summary', ['%count%' => $count]);
    }

    public function permissions(): array
    {
        return [self::ACCESS => $this->trans('torrent.categories.permission')];
    }

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list' => $this->listing($ctx),
            'new' => $this->categoryForm($ctx, null),
            'edit' => $this->categoryForm($ctx, $ctx->id),
            'save' => $ctx->isPost() ? $this->saveCategory($ctx) : Result::notFound(),
            'reorder' => $ctx->isPost() ? $this->reorder($ctx) : Result::notFound(),
            'delete' => $ctx->isPost() ? $this->deleteCategory($ctx) : $this->deleteForm($ctx),
            default => Result::notFound(),
        };
    }

    private function reorder(Context $ctx): Result
    {
        $order = $ctx->post['order'] ?? null;
        if (!\is_array($order) || $order === []) {
            return Result::redirect($ctx->baseUrl, $this->trans('reorder.invalid'), 'danger');
        }
        $updates = [];
        foreach ($order as $id => $sort) {
            $cid = filter_var($id, FILTER_VALIDATE_INT);
            $s = filter_var($sort, FILTER_VALIDATE_INT);
            if ($cid !== false && $cid > 0 && $s !== false && $s >= 0 && $s <= 65535) {
                $updates[(int) $cid] = (int) $s;
            }
        }
        if ($updates === []) {
            return Result::redirect($ctx->baseUrl, $this->trans('reorder.invalid'), 'danger');
        }
        $ctx->db->begin();
        foreach ($updates as $cid => $s) {
            $ctx->db->run('UPDATE categories SET sort_index = ? WHERE id = ?', [$s, $cid], 'EXEC');
        }
        Audit::log($ctx, 'torrent.category.reorder', 'categories', ['count' => count($updates)]);
        $ctx->db->commit();
        $this->invalidateCategoryCache($ctx, array_keys($updates));
        return Result::redirect($ctx->baseUrl, $this->trans('reorder.saved'));
    }

    private function listing(Context $ctx): Result
    {
        $categories = $ctx->db->run(
            'SELECT c.id, c.name, c.parent_id, c.icon, c.search_tags, c.subcat, c.imdb, c.sort_index,
                    p.name AS parent_name,
                    COALESCE(cc.cnt, 0) AS child_count,
                    COALESCE(tc.cnt, 0) AS torrent_count
               FROM categories c
               LEFT JOIN categories p ON p.id = c.parent_id
               LEFT JOIN (SELECT parent_id, COUNT(*) AS cnt FROM categories GROUP BY parent_id) cc ON cc.parent_id = c.id
               LEFT JOIN (SELECT category, COUNT(*) AS cnt FROM torrents GROUP BY category) tc ON tc.category = c.id
              ORDER BY c.parent_id, c.sort_index, c.name, c.id',
            null,
            'ALL'
        ) ?: [];

        foreach ($categories as &$row) {
            $row['search_tag_list'] = Category::parseSearchTags(isset($row['search_tags']) ? (string) $row['search_tags'] : null);
        }
        unset($row);

        return Result::view('sections/torrent-categories.latte', [
            'mode' => 'list',
            'categories' => $categories,
        ]);
    }

    private function categoryForm(Context $ctx, ?int $id, array $errors = [], ?array $submitted = null): Result
    {
        $category = [
            'id' => null,
            'name' => '',
            'parent_id' => 0,
            'icon' => 'folder-fill',
            'search_tags' => '',
            'subcat' => 'no',
            'imdb' => 'no',
            'sort_index' => 0,
        ];

        if ($id !== null) {
            $existing = $ctx->db->run(
                'SELECT id, name, parent_id, icon, search_tags, subcat, imdb, sort_index FROM categories WHERE id = ?',
                [$id],
                'FETCH'
            );
            if (!is_array($existing)) return Result::notFound();
            $category = $existing;
        }
        if ($submitted !== null) $category = array_merge($category, $submitted);

        $parents = $ctx->db->run(
            'SELECT id, name FROM categories WHERE parent_id = 0 ORDER BY sort_index, name, id',
            null,
            'ALL'
        ) ?: [];

        return Result::view('sections/torrent-categories.latte', [
            'mode' => 'form',
            'category' => $category,
            'parents' => $parents,
            'errors' => $errors,
            'formAction' => $this->formAction($ctx, 'save', $id),
        ]);
    }

    private function saveCategory(Context $ctx): Result
    {
        $id = $ctx->id;
        if ($id !== null && !is_array($ctx->db->run('SELECT id FROM categories WHERE id = ?', [$id], 'FETCH'))) {
            return Result::notFound();
        }

        $name = $ctx->str('name');
        $parentRaw = $ctx->str('parent_id');
        $parentId = filter_var($parentRaw, FILTER_VALIDATE_INT);
        $icon = $ctx->str('icon') ?: 'folder-fill';
        $rawSearchTags = $ctx->str('search_tags');
        $subcat = $ctx->str('subcat');
        $imdb = $ctx->str('imdb');
        $sortRaw = $ctx->str('sort_index');
        $sort = filter_var($sortRaw, FILTER_VALIDATE_INT);
        $errors = [];

        if (mb_strlen($rawSearchTags, 'UTF-8') > 1000) {
            $errors[] = 'Search tags must be 1,000 characters or fewer.';
        }
        $searchTags = Category::normalizeSearchTags($rawSearchTags);

        if ($name === '' || mb_strlen($name) > 80) {
            $errors[] = $this->trans('torrent.category.error.name');
        }
        if ($parentId === false || $parentId < 0) {
            $errors[] = $this->trans('torrent.category.error.parent');
        } elseif ($parentId > 0) {
            $parent = $ctx->db->run('SELECT id, parent_id FROM categories WHERE id = ?', [$parentId], 'FETCH');
            if (!is_array($parent) || (int) $parent['parent_id'] !== 0 || $parentId === $id) {
                $errors[] = $this->trans('torrent.category.error.parent');
            }
            if ($id !== null && (int) $ctx->db->run('SELECT COUNT(*) FROM categories WHERE parent_id = ?', [$id], 'COUNT') > 0) {
                $errors[] = $this->trans('torrent.category.error.parent.with.children');
            }
        }
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $icon) !== 1 || mb_strlen($icon) > 48) {
            $errors[] = $this->trans('torrent.category.error.icon');
        }
        if (!in_array($subcat, ['yes', 'no'], true) || !in_array($imdb, ['yes', 'no'], true)) {
            $errors[] = $this->trans('torrent.category.error.flags');
        }
        if ($sort === false || $sort < 0 || $sort > 65535) {
            $errors[] = $this->trans('torrent.category.error.sort');
        }
        if ($parentId !== false && $parentId >= 0 && $name !== '' && mb_strlen($name) <= 80) {
            $duplicate = $ctx->db->run(
                'SELECT id FROM categories WHERE name = ? AND parent_id = ? AND id <> ? LIMIT 1',
                [$name, $parentId, $id ?? 0],
                'FETCH'
            );
            if (is_array($duplicate)) $errors[] = $this->trans('torrent.category.error.duplicate');
        }

        $submitted = [
            'name' => $name,
            'parent_id' => $parentId === false ? $parentRaw : $parentId,
            'icon' => $icon,
            'search_tags' => $rawSearchTags,
            'subcat' => $subcat,
            'imdb' => $imdb,
            'sort_index' => $sort === false ? $sortRaw : $sort,
        ];
        if ($errors !== []) return $this->categoryForm($ctx, $id, $errors, $submitted);

        if ($id === null) {
            $id = (int) $ctx->db->run(
                'INSERT INTO categories (name, parent_id, sort_index, subcat, imdb, icon, search_tags) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$name, $parentId, $sort, $subcat, $imdb, $icon, $searchTags],
                'ID'
            );
            Audit::log($ctx, 'torrent.category.create', "category:{$id} {$name}", [
                'parent_id' => $parentId,
                'icon' => $icon,
                'search_tags' => $searchTags,
                'subcat' => $subcat,
                'imdb' => $imdb,
                'sort_index' => $sort,
            ]);
        } else {
            $ctx->db->run(
                'UPDATE categories SET name = ?, parent_id = ?, sort_index = ?, subcat = ?, imdb = ?, icon = ?, search_tags = ? WHERE id = ?',
                [$name, $parentId, $sort, $subcat, $imdb, $icon, $searchTags, $id]
            );
            Audit::log($ctx, 'torrent.category.update', "category:{$id} {$name}", [
                'parent_id' => $parentId,
                'icon' => $icon,
                'search_tags' => $searchTags,
                'subcat' => $subcat,
                'imdb' => $imdb,
                'sort_index' => $sort,
            ]);
        }

        $this->invalidateCategoryCache($ctx, [$id]);
        return Result::redirect($ctx->baseUrl, $this->trans('torrent.category.saved'));
    }

    private function deleteForm(Context $ctx, array $errors = [], ?string $selectedTarget = null): Result
    {
        $id = $ctx->id;
        $category = $id === null ? false : $ctx->db->run(
            'SELECT id, name, parent_id FROM categories WHERE id = ?', [$id], 'FETCH'
        );
        if (!is_array($category)) return Result::notFound();

        $targets = $ctx->db->run(
            'SELECT c.id, c.name, p.name AS parent_name
               FROM categories c
               LEFT JOIN categories p ON p.id = c.parent_id
              WHERE c.id <> ? AND c.parent_id <> 0
                AND NOT EXISTS (SELECT 1 FROM categories child WHERE child.parent_id = c.id)
              ORDER BY p.sort_index, p.name, c.sort_index, c.name, c.id',
            [$id],
            'ALL'
        ) ?: [];

        return Result::view('sections/torrent-categories.latte', [
            'mode' => 'delete',
            'category' => $category,
            'childCount' => (int) $ctx->db->run('SELECT COUNT(*) FROM categories WHERE parent_id = ?', [$id], 'COUNT'),
            'torrentCount' => (int) $ctx->db->run('SELECT COUNT(*) FROM torrents WHERE category = ?', [$id], 'COUNT'),
            'targets' => $targets,
            'selectedTarget' => $selectedTarget,
            'errors' => $errors,
            'formAction' => $this->formAction($ctx, 'delete', $id),
        ]);
    }

    private function deleteCategory(Context $ctx): Result
    {
        $id = $ctx->id;
        if ($id === null) return Result::notFound();
        $category = $ctx->db->run('SELECT id, name FROM categories WHERE id = ?', [$id], 'FETCH');
        if (!is_array($category)) return Result::notFound();

        $childCount = (int) $ctx->db->run('SELECT COUNT(*) FROM categories WHERE parent_id = ?', [$id], 'COUNT');
        if ($childCount > 0) {
            return $this->deleteForm($ctx, [$this->trans('torrent.category.error.children')]);
        }
        if ((int) $ctx->db->run('SELECT COUNT(*) FROM categories', null, 'COUNT') <= 1) {
            return $this->deleteForm($ctx, [$this->trans('torrent.category.error.last')]);
        }

        $torrentCount = (int) $ctx->db->run('SELECT COUNT(*) FROM torrents WHERE category = ?', [$id], 'COUNT');
        $targetId = null;
        if ($torrentCount > 0) {
            $targetId = filter_var($ctx->str('target_id'), FILTER_VALIDATE_INT);
            if ($targetId === false || $targetId === null || $targetId < 1) {
                return $this->deleteForm($ctx, [$this->trans('torrent.category.error.target.required')], $ctx->str('target_id'));
            }
            $target = $ctx->db->run(
                'SELECT c.id FROM categories c
                  WHERE c.id = ? AND c.id <> ? AND c.parent_id <> 0
                    AND NOT EXISTS (SELECT 1 FROM categories child WHERE child.parent_id = c.id)',
                [$targetId, $id],
                'FETCH'
            );
            if (!is_array($target)) {
                return $this->deleteForm($ctx, [$this->trans('torrent.category.error.target.invalid')], (string) $targetId);
            }
        }

        $ctx->db->begin();
        if ($torrentCount > 0) {
            $ctx->db->run('UPDATE torrents SET category = ? WHERE category = ?', [$targetId, $id]);
        }
        $ctx->db->run('DELETE FROM categories WHERE id = ?', [$id]);
        Audit::log($ctx, 'torrent.category.delete', "category:{$id} {$category['name']}", [
            'moved_torrents' => $torrentCount,
            'target_category' => $targetId,
        ]);
        $ctx->db->commit();

        $this->invalidateCategoryCache($ctx, [$id]);
        return Result::redirect($ctx->baseUrl, $this->trans('torrent.category.deleted'));
    }

    private function invalidateCategoryCache(Context $ctx, array $extraIds = []): void
    {
        $cache = Init::cache();
        $rows = $ctx->db->run('SELECT id FROM categories', null, 'ALL') ?: [];
        $ids = array_map('intval', $extraIds);
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['id'])) $ids[] = (int) $row['id'];
        }
        $ids = array_unique($ids);
        foreach ($ids as $id) {
            $cache->delete('categories_' . $id);
            $cache->delete('categories_link_' . $id);
        }
        foreach (['categories', 'categories_link', 'nav_categories'] as $key) {
            $cache->delete($key);
        }
        Category::resetMemoryCache();
    }

    private function formAction(Context $ctx, string $action, ?int $id): string
    {
        return rtrim($ctx->baseUrl, '/') . '/' . $action . ($id === null ? '' : '/' . $id) . '/';
    }

    private function trans(string $key, array $parameters = []): string
    {
        return \JH\Language::service()->trans($key, $parameters, 'staff');
    }
}
