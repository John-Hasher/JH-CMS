<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Language;
use JH\Search\SearchTags;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use JH\User\Permissions;

/**
 * Staff controls for the Popular Search Tags block:
 * configure limit / min hits / ordering, hide or show individual tags,
 * pin tags to the top, and assign special chip designs.
 */
final class SearchTagsSection extends Section
{
    private const int PAGE_SIZE = 25;
    private const array FILTERS = ['all', 'visible', 'hidden', 'styled', 'pinned'];

    public function key(): string
    {
        return 'search-tags';
    }

    public function title(): string
    {
        return self::t('searchtags.title');
    }

    public function icon(): string
    {
        return 'bi-tags-fill';
    }

    public function order(): int
    {
        return 84;
    }

    public function permission(): string
    {
        return 'staff.search.tags';
    }

    public function canAccess(array $user): bool
    {
        return Permissions::can($user, 'staff.search.tags')
            || Permissions::can($user, 'staff.blocks.manage');
    }

    public function group(): string
    {
        return self::t('group.operations');
    }

    public function description(): string
    {
        return self::t('searchtags.description');
    }

    public function permissions(): array
    {
        return [$this->permission() => self::t('searchtags.permission')];
    }

    public function summary(Context $ctx): ?string
    {
        try {
            SearchTags::ensure($ctx->db);
            $settings    = SearchTags::settings();
            $hiddenCount = (int) $ctx->db->run(
                'SELECT COUNT(*) FROM search_tag_overrides WHERE hidden = 1',
                null,
                'COUNT'
            );
            return self::t('searchtags.summary', [
                '%limit%'  => $settings['limit'],
                '%hidden%' => $hiddenCount,
            ]);
        } catch (\Throwable) {
            return null;
        }
    }

    public function handle(Context $ctx): Result
    {
        SearchTags::ensure($ctx->db);

        return match ($ctx->action) {
            null, 'list' => $this->dashboard($ctx),
            'settings'   => $ctx->isPost() ? $this->saveSettings($ctx) : Result::notFound(),
            'add'        => $ctx->isPost() ? $this->addOverride($ctx) : Result::notFound(),
            'save'       => $ctx->isPost() ? $this->saveRows($ctx) : Result::notFound(),
            'reset'      => $ctx->isPost() ? $this->resetOverride($ctx) : Result::notFound(),
            default      => Result::notFound(),
        };
    }

    private function dashboard(Context $ctx): Result
    {
        $q      = trim((string) ($ctx->query['q'] ?? ''));
        $filter = (string) ($ctx->query['filter'] ?? 'all');
        if (!\in_array($filter, self::FILTERS, true)) {
            $filter = 'all';
        }
        $page = max(1, (int) ($ctx->query['page'] ?? 1));

        $baseSql = "
            SELECT s.query AS display_tag,
                   (LOWER(s.query) COLLATE utf8mb4_unicode_ci) AS tag_key,
                   s.hit AS hit,
                   s.last AS last_seen,
                   COALESCE(o.hidden, 0) AS hidden,
                   COALESCE(o.pinned, 0) AS pinned,
                   COALESCE(o.style, 'auto') AS style,
                   CASE WHEN o.tag_key IS NOT NULL THEN 1 ELSE 0 END AS has_override
              FROM search s
              LEFT JOIN search_tag_overrides o
                ON o.tag_key = (LOWER(s.query) COLLATE utf8mb4_unicode_ci)
            UNION ALL
            SELECT o.tag_key AS display_tag,
                   o.tag_key AS tag_key,
                   0 AS hit,
                   NULL AS last_seen,
                   o.hidden AS hidden,
                   o.pinned AS pinned,
                   o.style AS style,
                   1 AS has_override
              FROM search_tag_overrides o
             WHERE NOT EXISTS (
                   SELECT 1 FROM search s
                    WHERE (LOWER(s.query) COLLATE utf8mb4_unicode_ci) = o.tag_key
             )
        ";

        $clauses = [];
        $params  = [];
        if ($q !== '') {
            $like      = '%' . addcslashes($q, '%_\\') . '%';
            $clauses[] = '(t.display_tag LIKE ? OR t.tag_key LIKE ?)';
            $params[]  = $like;
            $params[]  = $like;
        }

        match ($filter) {
            'visible' => $clauses[] = 't.hidden = 0',
            'hidden'  => $clauses[] = 't.hidden = 1',
            'styled'  => $clauses[] = "t.style != 'auto'",
            'pinned'  => $clauses[] = 't.pinned = 1',
            default   => null,
        };

        $where = $clauses !== [] ? 'WHERE ' . implode(' AND ', $clauses) : '';

        $total = (int) $ctx->db->run(
            "SELECT COUNT(*) FROM ({$baseSql}) AS t {$where}",
            $params ?: null,
            'COUNT'
        );

        $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page       = min($page, $totalPages);
        $offset     = ($page - 1) * self::PAGE_SIZE;

        $rows = $ctx->db->run(
            "SELECT t.display_tag, t.tag_key, t.hit, t.last_seen, t.hidden, t.pinned, t.style, t.has_override
               FROM ({$baseSql}) AS t
               {$where}
              ORDER BY t.pinned DESC, t.hidden ASC, t.hit DESC, t.tag_key ASC
              LIMIT " . self::PAGE_SIZE . ' OFFSET ' . $offset,
            $params ?: null,
            'ALL'
        );

        $items = [];
        foreach (\is_array($rows) ? $rows : [] as $r) {
            $style   = SearchTags::normalizeStyle((string) ($r['style'] ?? 'auto'));
            $items[] = [
                'display_tag'  => (string) $r['display_tag'],
                'tag_key'      => (string) $r['tag_key'],
                'hit'          => (int) ($r['hit'] ?? 0),
                'last_seen'    => (string) ($r['last_seen'] ?? ''),
                'hidden'       => (int) ($r['hidden'] ?? 0) === 1,
                'pinned'       => (int) ($r['pinned'] ?? 0) === 1,
                'style'        => $style,
                'icon'         => SearchTags::styleIcon($style),
                'has_override' => (int) ($r['has_override'] ?? 0) === 1,
            ];
        }

        return Result::view('sections/search-tags.latte', [
            'rows'       => $items,
            'preview'    => SearchTags::forBlock($ctx->db, null, true),
            'settings'   => SearchTags::settings(),
            'styles'     => SearchTags::STYLES,
            'orders'     => SearchTags::ORDERS,
            'filters'    => self::FILTERS,
            'q'          => $q,
            'filter'     => $filter,
            'page'       => $page,
            'total'      => $total,
            'totalPages' => $totalPages,
        ]);
    }

    private function saveSettings(Context $ctx): Result
    {
        $limit   = filter_var($ctx->post['limit'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => SearchTags::MAX_LIMIT],
        ]);
        $minHits = filter_var($ctx->post['min_hits'] ?? null, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => SearchTags::MAX_MIN_HITS],
        ]);
        $order = $ctx->str('order');

        if ($limit === false || $minHits === false || !\in_array($order, SearchTags::ORDERS, true)) {
            return Result::redirect($ctx->baseUrl, self::t('searchtags.error.settings'), 'danger');
        }

        SearchTags::saveSettings($ctx->db, $limit, $minHits, $order);
        Audit::log($ctx, 'search_tags.settings', $this->key(), [
            'limit'    => $limit,
            'min_hits' => $minHits,
            'order'    => $order,
        ]);

        return Result::redirect($ctx->baseUrl, self::t('searchtags.settings.saved'));
    }

    private function addOverride(Context $ctx): Result
    {
        $tagKey = SearchTags::normalizeKey($ctx->str('tag'));
        if ($tagKey === '' || mb_strlen($tagKey) > 120) {
            return Result::redirect($ctx->baseUrl, self::t('searchtags.error.tag'), 'danger');
        }

        $hidden = ($ctx->post['hidden'] ?? '0') === '1' ? 1 : 0;
        $pinned = ($ctx->post['pinned'] ?? '0') === '1' ? 1 : 0;
        $style  = SearchTags::normalizeStyle($ctx->str('style'));

        if ($hidden === 0 && $pinned === 0 && $style === 'auto') {
            $ctx->db->run('DELETE FROM search_tag_overrides WHERE tag_key = ?', [$tagKey]);
        } else {
            $ctx->db->run(
                'INSERT INTO search_tag_overrides (tag_key, hidden, pinned, style, updated_at)
                 VALUES (?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE hidden = VALUES(hidden), pinned = VALUES(pinned), style = VALUES(style), updated_at = NOW()',
                [$tagKey, $hidden, $pinned, $style]
            );
        }

        SearchTags::clearCache();
        Audit::log($ctx, 'search_tags.override', $tagKey, [
            'hidden' => $hidden,
            'pinned' => $pinned,
            'style'  => $style,
        ]);

        return Result::redirect($ctx->baseUrl, self::t('searchtags.tag.saved', ['%tag%' => $tagKey]));
    }

    private function saveRows(Context $ctx): Result
    {
        $returnUrl = $this->returnUrl($ctx);
        $posted    = \is_array($ctx->post['rows'] ?? null) ? $ctx->post['rows'] : [];
        if ($posted === []) {
            return Result::redirect($returnUrl, self::t('searchtags.no.changes'), 'info');
        }

        $ctx->db->begin();
        $count = 0;
        foreach ($posted as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $tagKey = SearchTags::normalizeKey((string) ($row['tag_key'] ?? ''));
            if ($tagKey === '') {
                continue;
            }

            $hidden = ($row['visible'] ?? '0') === '1' ? 0 : 1;
            $pinned = ($row['pinned'] ?? '0') === '1' ? 1 : 0;
            $style  = SearchTags::normalizeStyle((string) ($row['style'] ?? 'auto'));

            if ($hidden === 0 && $pinned === 0 && $style === 'auto') {
                $ctx->db->run('DELETE FROM search_tag_overrides WHERE tag_key = ?', [$tagKey]);
            } else {
                $ctx->db->run(
                    'INSERT INTO search_tag_overrides (tag_key, hidden, pinned, style, updated_at)
                     VALUES (?, ?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE hidden = VALUES(hidden), pinned = VALUES(pinned), style = VALUES(style), updated_at = NOW()',
                    [$tagKey, $hidden, $pinned, $style]
                );
            }
            $count++;
        }
        Audit::log($ctx, 'search_tags.save', $this->key(), ['updated' => $count]);
        $ctx->db->commit();

        SearchTags::clearCache();
        return Result::redirect($returnUrl, self::t('searchtags.rows.saved'));
    }

    private function resetOverride(Context $ctx): Result
    {
        $returnUrl = $this->returnUrl($ctx);
        $tagKey    = SearchTags::normalizeKey($ctx->str('tag_key'));
        if ($tagKey !== '') {
            $ctx->db->run('DELETE FROM search_tag_overrides WHERE tag_key = ?', [$tagKey]);
            SearchTags::clearCache();
            Audit::log($ctx, 'search_tags.reset', $tagKey);
        }

        return Result::redirect($returnUrl, self::t('searchtags.tag.reset', ['%tag%' => $tagKey]));
    }

    private function returnUrl(Context $ctx): string
    {
        $q      = trim((string) ($ctx->post['q'] ?? ''));
        $filter = (string) ($ctx->post['filter'] ?? 'all');
        $page   = max(1, (int) ($ctx->post['page'] ?? 1));

        $qs = http_build_query(array_filter([
            'q'      => $q !== '' ? $q : null,
            'filter' => $filter !== '' && $filter !== 'all' ? $filter : null,
            'page'   => $page > 1 ? $page : null,
        ]));

        return $ctx->baseUrl . ($qs !== '' ? '?' . $qs : '');
    }

    private static function t(string $key, array $params = []): string
    {
        return Language::service()->trans($key, $params, 'staff');
    }
}
