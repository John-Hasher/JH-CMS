<?php
declare(strict_types=1);

namespace JH\Search;

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Init\Init;

/**
 * Resolves, caches, and persists Staff Panel controls for the Popular Search Tags block:
 * display limit, minimum hit threshold, sort order, per-tag hide/pin flags, and custom chip styles.
 */
final class SearchTags
{
    public const array STYLES = [
        'auto', 'primary', 'info', 'success', 'warning', 'danger', 'fire', 'gold', 'neon', 'outline',
    ];

    public const array ORDERS = ['popular', 'recent', 'alpha'];

    public const string CACHE_KEY = 'searchtags_block_v2';
    public const int MAX_LIMIT = 100;
    public const int MAX_MIN_HITS = 1000;

    private static bool $ready = false;

    public static function ensure(Dbexec $db): void
    {
        if (self::$ready) {
            return;
        }
        $db->run(
            "CREATE TABLE IF NOT EXISTS `search_tag_overrides` (
                `tag_key` varchar(120) NOT NULL,
                `hidden` tinyint(1) NOT NULL DEFAULT 0,
                `pinned` tinyint(1) NOT NULL DEFAULT 0,
                `style` varchar(32) NOT NULL DEFAULT 'auto',
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`tag_key`),
                KEY `idx_hidden_pinned` (`hidden`, `pinned`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        self::$ready = true;
    }

    /** @return array{limit:int,min_hits:int,order:string} */
    public static function settings(): array
    {
        $cfg     = Config::siteConfig();
        $limit   = max(1, min(self::MAX_LIMIT, (int) ($cfg['search_tags_limit'] ?? 20)));
        $minHits = max(1, min(self::MAX_MIN_HITS, (int) ($cfg['search_tags_min_hits'] ?? 2)));
        $order   = (string) ($cfg['search_tags_order'] ?? 'popular');
        if (!\in_array($order, self::ORDERS, true)) {
            $order = 'popular';
        }

        return [
            'limit'    => $limit,
            'min_hits' => $minHits,
            'order'    => $order,
        ];
    }

    public static function saveSettings(Dbexec $db, int $limit, int $minHits, string $order): void
    {
        $limit   = max(1, min(self::MAX_LIMIT, $limit));
        $minHits = max(1, min(self::MAX_MIN_HITS, $minHits));
        if (!\in_array($order, self::ORDERS, true)) {
            $order = 'popular';
        }

        $pairs = [
            'search_tags_limit'    => $limit,
            'search_tags_min_hits' => $minHits,
            'search_tags_order'    => $order,
        ];

        $placeholders = implode(', ', array_fill(0, \count($pairs), '(?, ?, ?)'));
        $params = [];
        foreach ($pairs as $key => $val) {
            $params[] = $key;
            $params[] = 'other';
            $params[] = json_encode($val, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $db->run(
            "INSERT INTO app_config_settings (setting_key, setting_group, setting_value)
             VALUES {$placeholders}
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            $params,
            'EXEC'
        );

        Config::reset();
        self::clearCache();
    }

    public static function normalizeKey(string $raw): string
    {
        return mb_substr(mb_strtolower(trim($raw), 'UTF-8'), 0, 120);
    }

    public static function normalizeStyle(string $style): string
    {
        return \in_array($style, self::STYLES, true) ? $style : 'auto';
    }

    public static function styleIcon(string $style): string
    {
        return match ($style) {
            'fire'  => 'bi-fire',
            'gold'  => 'bi-star-fill',
            'neon'  => 'bi-lightning-charge-fill',
            default => 'bi-hash',
        };
    }

    public static function clearCache(): void
    {
        try {
            $cache = Init::cache();
            $cache->delete(self::CACHE_KEY);
            $cache->delete('searchtags_block_v1');
        } catch (\Throwable) {
        }
    }

    /**
     * Builds the ordered list of visible tag chips for the block and Staff Panel preview.
     *
     * @return list<array{query:string,hit:int,weight:int,style:string,pinned:bool,icon:string}>
     */
    public static function forBlock(Dbexec $db, ?object $cache = null, bool $bypassCache = false): array
    {
        self::ensure($db);
        $settings = self::settings();
        $limit    = $settings['limit'];
        $minHits  = $settings['min_hits'];
        $order    = $settings['order'];

        if (!$bypassCache && $cache !== null) {
            $cached = $cache->get(self::CACHE_KEY, 300);
            if (\is_array($cached)) {
                return $cached;
            }
        }

        $overrideRows = $db->run(
            'SELECT tag_key, hidden, pinned, style FROM search_tag_overrides ORDER BY tag_key ASC',
            null,
            'ALL'
        );
        $overrides = [];
        foreach (\is_array($overrideRows) ? $overrideRows : [] as $r) {
            $key = self::normalizeKey((string) ($r['tag_key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $overrides[$key] = [
                'tag_key' => (string) $r['tag_key'],
                'hidden'  => (int) ($r['hidden'] ?? 0) === 1,
                'pinned'  => (int) ($r['pinned'] ?? 0) === 1,
                'style'   => self::normalizeStyle((string) ($r['style'] ?? 'auto')),
            ];
        }

        $orderSql = match ($order) {
            'recent' => 'last DESC, hit DESC',
            'alpha'  => 'query ASC',
            default  => 'hit DESC, last DESC',
        };
        $fetchLimit = max($limit * 3, 100);
        $searchRows = $db->run(
            "SELECT query, hit FROM search WHERE hit >= ? ORDER BY {$orderSql} LIMIT {$fetchLimit}",
            [$minHits],
            'ALL'
        );

        // Fetch hit counts for any pinned tags that might be below $minHits or outside $fetchLimit
        $pinnedHits = [];
        $pinnedKeys = [];
        foreach ($overrides as $k => $ov) {
            if ($ov['pinned'] && !$ov['hidden']) {
                $pinnedKeys[] = $k;
            }
        }
        if ($pinnedKeys !== []) {
            $ph = implode(',', array_fill(0, \count($pinnedKeys), '?'));
            $extraRows = $db->run(
                "SELECT LOWER(query) AS k, query, hit FROM search
                  WHERE (LOWER(query) COLLATE utf8mb4_unicode_ci) IN ({$ph})",
                $pinnedKeys,
                'ALL'
            );
            foreach (\is_array($extraRows) ? $extraRows : [] as $er) {
                $ek = self::normalizeKey((string) ($er['k'] ?? ''));
                if ($ek !== '') {
                    $pinnedHits[$ek] = [
                        'query' => (string) $er['query'],
                        'hit'   => (int) ($er['hit'] ?? 0),
                    ];
                }
            }
        }

        $pinnedList   = [];
        $unpinnedList = [];
        $seen         = [];

        // First add pinned tags (respecting search hit counts if they exist in `search`)
        foreach ($overrides as $k => $ov) {
            if (!$ov['pinned'] || $ov['hidden']) {
                continue;
            }
            $seen[$k]     = true;
            $pinnedList[] = [
                'query'  => $pinnedHits[$k]['query'] ?? $ov['tag_key'],
                'hit'    => $pinnedHits[$k]['hit'] ?? 0,
                'style'  => $ov['style'],
                'pinned' => true,
            ];
        }

        // Next add search rows in configured order, excluding hidden and already-pinned entries
        foreach (\is_array($searchRows) ? $searchRows : [] as $row) {
            $query = trim((string) ($row['query'] ?? ''));
            if ($query === '') {
                continue;
            }
            $k = self::normalizeKey($query);
            if (isset($seen[$k])) {
                continue;
            }
            $ov = $overrides[$k] ?? null;
            if ($ov !== null && $ov['hidden']) {
                continue;
            }
            $seen[$k]       = true;
            $unpinnedList[] = [
                'query'  => $query,
                'hit'    => max(1, (int) ($row['hit'] ?? 1)),
                'style'  => $ov['style'] ?? 'auto',
                'pinned' => false,
            ];
        }

        $items = array_slice(array_merge($pinnedList, $unpinnedList), 0, $limit);
        if ($items === []) {
            if ($cache !== null) {
                $cache->set(self::CACHE_KEY, [], 300);
            }
            return [];
        }

        $maxHits = max(1, ...array_column($items, 'hit'));
        $result  = [];
        foreach ($items as $item) {
            $hit    = (int) $item['hit'];
            $style  = (string) $item['style'];
            $weight = $maxHits > 1 && $hit > 0
                ? 1 + (int) floor(4 * log($hit) / log($maxHits))
                : 1;

            $result[] = [
                'query'  => (string) $item['query'],
                'hit'    => $hit,
                'weight' => max(1, min(5, $weight)),
                'style'  => $style,
                'pinned' => (bool) $item['pinned'],
                'icon'   => self::styleIcon($style),
            ];
        }

        if ($cache !== null) {
            $cache->set(self::CACHE_KEY, $result, 300);
        }

        return $result;
    }
}
