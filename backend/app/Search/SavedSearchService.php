<?php
declare(strict_types=1);

namespace JH\Search;

use JH\DB\Dbexec;
use JH\Chat\Chat;
use JH\Push\PushQueue;

/**
 * Manages user saved searches and scheduled new-release alerts.
 */
final class SavedSearchService
{
    public function __construct(private Dbexec $db = new Dbexec(true))
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        try {
            $rows = $this->db->run(
                'SELECT id, query, filters, last_run, created_at
                 FROM saved_searches
                 WHERE user_id = ?
                 ORDER BY id DESC',
                [$userId],
                'ALL'
            ) ?: [];
            $out = [];
            foreach ($rows as $row) {
                $filters = json_decode((string) ($row['filters'] ?? ''), true);
                $filters = is_array($filters) ? $filters : [];
                $out[] = [
                    'id'         => (int) ($row['id'] ?? 0),
                    'query'      => (string) ($row['query'] ?? ''),
                    'filters'    => $filters,
                    'url'        => self::buildSearchUrl((string) ($row['query'] ?? ''), $filters),
                    'last_run'   => (int) ($row['last_run'] ?? 0),
                    'created_at' => (string) ($row['created_at'] ?? ''),
                ];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{ok: bool, id?: int, duplicate?: bool, error?: string}
     */
    public function create(int $userId, string $query, array $filters = [], int $maxPerUser = 25): array
    {
        $cleanQuery = mb_substr(trim($query), 0, 255);
        if ($userId <= 0 || $cleanQuery === '') {
            return ['ok' => false, 'error' => 'A search query is required to save a search.'];
        }

        try {
            $existingCount = (int) $this->db->run(
                'SELECT COUNT(*) FROM saved_searches WHERE user_id = ?',
                [$userId],
                'COUNT'
            );
            if ($existingCount >= $maxPerUser) {
                return ['ok' => false, 'error' => "Maximum of {$maxPerUser} saved searches reached."];
            }

            $encodedFilters = json_encode($filters, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $existing = $this->db->run(
                'SELECT id FROM saved_searches WHERE user_id = ? AND query = ? AND COALESCE(filters, "") = ? LIMIT 1',
                [$userId, $cleanQuery, $encodedFilters],
                'FETCH'
            );
            if (is_array($existing) && !empty($existing['id'])) {
                return ['ok' => true, 'id' => (int) $existing['id'], 'duplicate' => true];
            }

            $id = $this->db->run(
                'INSERT INTO saved_searches (user_id, query, filters, last_run, created_at) VALUES (?, ?, ?, ?, NOW())',
                [$userId, $cleanQuery, $encodedFilters, time()],
                'ID'
            );
            return ['ok' => true, 'id' => (int) $id];
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'Saved searches are currently unavailable.'];
        }
    }

    public function delete(int $userId, int $id): bool
    {
        if ($userId <= 0 || $id <= 0) {
            return false;
        }
        try {
            return (bool) $this->db->run(
                'DELETE FROM saved_searches WHERE id = ? AND user_id = ?',
                [$id, $userId],
                'STATUS'
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Evaluate saved searches in Manticore and send PM + Web Push notifications when matches appear.
     */
    public static function runAlerts(int $limit = 200): int
    {
        $search = new Search('', '', true);
        if (!$search->checkConnection()) {
            return 0;
        }

        return $search->checkSavedSearches(static function (array $row, array $hits, int $total): void {
            $uid = (int) ($row['user_id'] ?? 0);
            if ($uid <= 0 || $total <= 0) {
                return;
            }
            $query = trim((string) ($row['query'] ?? ''));
            $filters = json_decode((string) ($row['filters'] ?? ''), true);
            $filters = is_array($filters) ? $filters : [];
            $searchUrl = self::buildSearchUrl($query, $filters);

            $titles = [];
            foreach (array_slice($hits, 0, 3) as $h) {
                $t = trim((string) ($h['name'] ?? ''));
                if ($t !== '') {
                    $titles[] = '- ' . $t;
                }
            }
            $pmText = "Saved search alert for \"{$query}\": {$total} new match(es) found.\n"
                . ($titles !== [] ? implode("\n", $titles) . "\n" : '')
                . "View results: {$searchUrl}";
            Chat::sendPM(0, $uid, $pmText);

            $firstTitle = trim((string) ($hits[0]['name'] ?? $query));
            $pushBody = $total === 1
                ? $firstTitle
                : "{$total} new torrents matched \"{$query}\"";
            PushQueue::sendToUser($uid, 'Saved search alert', $pushBody, $searchUrl, 'saved-search-' . (int) ($row['id'] ?? 0));
        }, $limit);
    }

    /**
     * @param array<string, mixed> $filters
     */
    public static function buildSearchUrl(string $query, array $filters = []): string
    {
        $base = $query !== '' ? '/search/' . rawurlencode($query) . '/' : '/search/';
        $qs = [];
        foreach (['category_slug' => 'category', 'min_size' => 'min_size', 'max_size' => 'max_size', 'min_seeders' => 'min_seeders', 'hide_dead' => 'hide_dead', 'tag' => 'tag'] as $k => $param) {
            if (!empty($filters[$k])) {
                $qs[$param] = (string) $filters[$k];
            }
        }
        return $qs !== [] ? $base . '?' . http_build_query($qs) : $base;
    }
}
