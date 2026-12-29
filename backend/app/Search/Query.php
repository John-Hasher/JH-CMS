<?php
declare(strict_types=1);
namespace JH\Search;

use JH\DB\Dbexec;
use JH\Common\Config;
use JH\Common\Time;
use JH\Http;

/**
 * Query for storing search tags and hits, recent search queries.
 *
 * ---------------------------------------------------------------------------
 * ONE-TIME DATABASE CHANGE (makes addTag() race-free and fast)
 * ---------------------------------------------------------------------------
 * 1) Merge existing case-variant duplicates:
 *      UPDATE search s
 *      JOIN (SELECT MIN(id) keep_id, SUM(hit) h, MAX(last) l FROM search
 *            GROUP BY LOWER(query) HAVING COUNT(*) > 1) d ON s.id = d.keep_id
 *      SET s.hit = d.h, s.last = d.l;
 *      DELETE s FROM search s
 *      JOIN (SELECT LOWER(query) q, MIN(id) keep_id FROM search
 *            GROUP BY LOWER(query) HAVING COUNT(*) > 1) d
 *        ON LOWER(s.query) = d.q AND s.id <> d.keep_id;
 *
 * 2) Add the indexes:
 *      ALTER TABLE search
 *        ADD UNIQUE KEY uq_query (query(191)),
 *        ADD KEY idx_last (last),
 *        ADD KEY idx_hit_last (hit, last);
 *    (Use a *_ci collation such as utf8mb4_unicode_ci so the unique key is case-insensitive.)
 * ---------------------------------------------------------------------------
 *
 * Optional config key: search_blocked_terms => ['word', 'another'] (queries containing
 * these are never stored as public tags).
 */
class Query
{

    /** Max length of a stored tag / recent search (characters). */
    private const MAX_LEN = 100;
    /** Recent searches kept per session. */
    private const MAX_RECENT = 10;
    /** A given session counts at most one hit per tag (remembers this many tags). */
    private const SEEN_LIMIT = 50;

    /* ======================================================================
     * Normalisation
     * ==================================================================== */

    /**
     * Normalises text for storage/comparison: strips tags, keeps letters/digits from ANY
     * language (the old [a-zA-Z0-9] rule turned Arabic/Cyrillic/etc. searches into empty
     * strings), collapses whitespace, lowercases, caps the length.
     */
    public static function normalize(string $query): string
    {
        $query = strip_tags($query);
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($query, \Normalizer::FORM_KC);
            if ($n !== false) {
                $query = $n;
            }
        }
        $query = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $query) ?? '';
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
        return mb_substr(mb_strtolower($query, 'UTF-8'), 0, self::MAX_LEN);
    }

    private static function isBlocked(string $normalized): bool
    {
        $blocked = Config::siteConfig()['search_blocked_terms'] ?? [];
        if (!\is_array($blocked)) {
            return false;
        }
        foreach ($blocked as $term) {
            $term = mb_strtolower(trim((string)$term), 'UTF-8');
            if ($term !== '' && str_contains($normalized, $term)) {
                return true;
            }
        }
        return false;
    }

    /* ======================================================================
     * Search tags (stored in the `search` table)
     * ==================================================================== */

    /**
     * Stores / bumps a search tag. Call only for queries that returned results.
     *  - a single atomic upsert (no select-then-insert race)
     *  - a session counts at most one hit per tag, so refreshing can't inflate popularity
     *  - blocked terms and too-short queries are ignored
     * The input must already be decoded (the controller's decoded $q): no urldecode here,
     * which previously double-decoded values like "50%25".
     *
     * @return bool true when the tag was stored/updated
     */
    public static function addTag(string $query): bool
    {
        $tag = self::normalize($query);
        if (mb_strlen($tag) < 2 || self::isBlocked($tag)) {
            return false;
        }

        // One hit per session per tag
        $seen = Http::getSession('search_tag_seen', []);
        $seen = \is_array($seen) ? $seen : [];
        $key = hash('xxh3', $tag);
        if (\in_array($key, $seen, true)) {
            return false;
        }

        try {
            $now = Time::datetimeNow();
            (new Dbexec())->run(
                "INSERT INTO search (query, entry, last, hit) VALUES (?, ?, ?, 1)
                 ON DUPLICATE KEY UPDATE hit = hit + 1, last = ?",
                [$tag, $now, $now, $now],
                "COUNT"
            );
        } catch (\Throwable $e) {
            error_log('[Query::addTag] ' . $e->getMessage());
            return false;
        }

        $seen[] = $key;
        Http::setSession('search_tag_seen', \array_slice($seen, -self::SEEN_LIMIT));
        return true;
    }

    /**
     * Tags seen more than once.
     * @param string $order 'recent' (default, newest first) or 'popular' (most hits first)
     * @return string[]
     */
    public static function getTag(?int $limit = 10, string $order = 'recent', int $minHits = 2): array
    {
        $limit = max(1, min((int)($limit ?? 10), 100));
        $minHits = max(1, $minHits);
        $orderSql = $order === 'popular' ? 'hit DESC, last DESC' : 'last DESC';

        try {
            return (new Dbexec())->run(
                "SELECT query FROM search WHERE hit >= ? ORDER BY {$orderSql} LIMIT {$limit}",
                [$minHits]
            )->fetchAll(\PDO::FETCH_COLUMN) ?: [];
        } catch (\Throwable $e) {
            error_log('[Query::getTag] ' . $e->getMessage());
            return [];
        }
    }

    /** Most popular tags of all time. */
    public static function getPopular(int $limit = 10): array
    {
        return self::getTag($limit, 'popular');
    }

    /**
     * Tag cloud: [['query' => 'ubuntu', 'hit' => 120, 'weight' => 5], ...]
     * weight is 1..5 on a log scale, ready for CSS size classes.
     */
    public static function getTagCloud(int $limit = 30, int $minHits = 2): array
    {
        $limit = max(1, min($limit, 200));
        try {
            $rows = (new Dbexec())->run(
                "SELECT query, hit FROM search WHERE hit >= ? ORDER BY hit DESC, last DESC LIMIT {$limit}",
                [max(1, $minHits)]
            )->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('[Query::getTagCloud] ' . $e->getMessage());
            return [];
        }
        if (!$rows) {
            return [];
        }

        $max = (int)$rows[0]['hit'];
        foreach ($rows as &$r) {
            $hit = (int)$r['hit'];
            $r['hit'] = $hit;
            $r['weight'] = $max > 1 ? 1 + (int)floor(4 * log(max($hit, 1)) / log($max)) : 1;
        }
        unset($r);

        usort($rows, fn($a, $b) => strcmp($a['query'], $b['query'])); // alphabetical display
        return $rows;
    }

    /**
     * Prefix suggestions from stored tags, most popular first (cheap fallback/complement to
     * the Manticore autocomplete, no search server needed).
     * @return string[]
     */
    public static function suggest(string $prefix, int $limit = 8): array
    {
        $prefix = self::normalize($prefix);
        if (mb_strlen($prefix) < 2) {
            return [];
        }
        $limit = max(1, min($limit, 25));
        try {
            return (new Dbexec())->run(
                "SELECT query FROM search WHERE query LIKE ? ORDER BY hit DESC, last DESC LIMIT {$limit}",
                [addcslashes($prefix, '%_\\') . '%']
            )->fetchAll(\PDO::FETCH_COLUMN) ?: [];
        } catch (\Throwable $e) {
            error_log('[Query::suggest] ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Housekeeping (run from cron): deletes old tags that were hardly ever used.
     * @return int rows deleted
     */
    public static function prune(int $olderThanDays = 90, int $maxHits = 1): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - max(1, $olderThanDays) * 86400);
        try {
            return (int)(new Dbexec())->run(
                "DELETE FROM search WHERE last < ? AND hit <= ?",
                [$cutoff, max(1, $maxHits)],
                "COUNT"
            );
        } catch (\Throwable $e) {
            error_log('[Query::prune] ' . $e->getMessage());
            return 0;
        }
    }

    /** Moderation: remove a tag by id (spam / abusive entries). */
    public static function deleteTag(int $id): bool
    {
        try {
            return (int)(new Dbexec())->run("DELETE FROM search WHERE id = ?", [$id], "COUNT") > 0;
        } catch (\Throwable $e) {
            error_log('[Query::deleteTag] ' . $e->getMessage());
            return false;
        }
    }

    /* ======================================================================
     * Recent searches (per session)
     * ==================================================================== */

    /** Stored oldest => newest. Always returns a clean list of strings. */
    private static function recentList(): array
    {
        $rs = Http::getSession('recent_search', []);
        if (!\is_array($rs)) {
            return [];
        }
        $clean = [];
        foreach ($rs as $item) {
            if (\is_string($item) && trim($item) !== '') {
                $clean[] = mb_substr(trim(strip_tags($item)), 0, self::MAX_LEN);
            }
        }
        return array_values(array_unique($clean));
    }

    /**
     * Recent searches, newest first. Values are plain text: escape them when printing.
     * @return string[]
     */
    public static function getRecent(): array
    {
        return array_reverse(self::recentList());
    }

    public static function addRecent(string $query): void
    {
        $query = mb_substr(trim(strip_tags($query)), 0, self::MAX_LEN);
        if ($query === '') {
            return;
        }

        $rs = self::recentList();
        // Move to the front if it already exists (case-insensitive)
        $rs = array_values(array_filter($rs, fn($r) => mb_strtolower($r, 'UTF-8') !== mb_strtolower($query, 'UTF-8')));
        $rs[] = $query;

        Http::setSession('recent_search', \array_slice($rs, -self::MAX_RECENT));
    }

    /** Removes one entry from the user's recent searches. */
    public static function removeRecent(string $query): void
    {
        $needle = mb_strtolower(trim($query), 'UTF-8');
        $rs = array_values(array_filter(
            self::recentList(),
            fn($r) => mb_strtolower($r, 'UTF-8') !== $needle
        ));
        Http::setSession('recent_search', $rs);
    }

    /** Clears all recent searches ("clear history" button). */
    public static function clearRecent(): void
    {
        Http::setSession('recent_search', []);
    }
}
