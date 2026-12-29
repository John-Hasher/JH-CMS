<?php
declare(strict_types=1);

namespace JH\Torrent;

use JH\Common\Config;
use JH\DB\Dbexec;

/**
 * Records throttled seeder/leecher snapshots for per-torrent health history charts.
 */
final class TorrentHealth
{
    private const int MIN_INTERVAL_SECONDS = 3300; // ~55 minutes

    public static function record(int $torrentId, int $seeders, int $leechers, ?Dbexec $db = null): bool
    {
        if ($torrentId < 1 || !Config::featureEnabled('peer_health_history_enabled')) {
            return false;
        }
        $db ??= new Dbexec();
        try {
            $recent = $db->run(
                'SELECT id FROM torrent_health_history
                  WHERE torrent_id = ? AND recorded_at >= NOW() - INTERVAL ? SECOND
                  LIMIT 1',
                [$torrentId, self::MIN_INTERVAL_SECONDS],
                'FETCH'
            );
            if (\is_array($recent)) {
                return false;
            }
            $db->run(
                'INSERT INTO torrent_health_history (torrent_id, seeders, leechers, recorded_at) VALUES (?, ?, ?, NOW())',
                [$torrentId, max(0, $seeders), max(0, $leechers)]
            );
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<int, array{seeders: int, leechers: int}> $updates keyed by torrent ID
     */
    public static function recordBatch(array $updates, ?Dbexec $db = null): int
    {
        if ($updates === [] || !Config::featureEnabled('peer_health_history_enabled')) {
            return 0;
        }
        $db ??= new Dbexec();
        $ids = array_values(array_filter(array_map('intval', array_keys($updates)), static fn(int $id): bool => $id > 0));
        if ($ids === []) {
            return 0;
        }

        try {
            $ph = implode(',', array_fill(0, \count($ids), '?'));
            $recentRows = $db->run(
                "SELECT DISTINCT torrent_id FROM torrent_health_history
                  WHERE torrent_id IN ({$ph}) AND recorded_at >= NOW() - INTERVAL ? SECOND",
                [...$ids, self::MIN_INTERVAL_SECONDS],
                'ALL'
            ) ?: [];
            $skip = [];
            foreach ($recentRows as $r) {
                $skip[(int) $r['torrent_id']] = true;
            }

            $toInsert = [];
            foreach ($updates as $tid => $counts) {
                $tid = (int) $tid;
                if ($tid > 0 && !isset($skip[$tid])) {
                    $toInsert[] = $tid;
                    $toInsert[] = max(0, (int) ($counts['seeders'] ?? 0));
                    $toInsert[] = max(0, (int) ($counts['leechers'] ?? 0));
                }
            }
            if ($toInsert === []) {
                return 0;
            }
            $rowCount = intdiv(\count($toInsert), 3);
            $valuesSql = implode(',', array_fill(0, $rowCount, '(?, ?, ?, NOW())'));
            $db->run(
                "INSERT INTO torrent_health_history (torrent_id, seeders, leechers, recorded_at) VALUES {$valuesSql}",
                $toInsert
            );
            return $rowCount;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return array{timestamps: list<int>, seeders: list<int>, leechers: list<int>}
     */
    public static function series(int $torrentId, int $days = 30, ?Dbexec $db = null): array
    {
        $empty = ['timestamps' => [], 'seeders' => [], 'leechers' => []];
        if ($torrentId < 1 || !Config::featureEnabled('peer_health_history_enabled')) {
            return $empty;
        }
        $days = max(1, min(365, $days));
        $db ??= new Dbexec();
        try {
            $rows = $db->run(
                'SELECT UNIX_TIMESTAMP(recorded_at) AS ts, seeders, leechers
                   FROM torrent_health_history
                  WHERE torrent_id = ? AND recorded_at >= NOW() - INTERVAL ? DAY
                  ORDER BY recorded_at ASC
                  LIMIT 720',
                [$torrentId, $days],
                'ALL'
            ) ?: [];
        } catch (\Throwable) {
            return $empty;
        }

        $out = $empty;
        foreach ($rows as $row) {
            $out['timestamps'][] = (int) ($row['ts'] ?? 0);
            $out['seeders'][] = (int) ($row['seeders'] ?? 0);
            $out['leechers'][] = (int) ($row['leechers'] ?? 0);
        }
        return $out;
    }
}
