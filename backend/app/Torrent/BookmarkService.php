<?php
declare(strict_types=1);

namespace JH\Torrent;

use JH\DB\Dbexec;
use JH\User\User;

/**
 * Manages per-user torrent bookmarks / watchlists.
 * Degrades gracefully if torrent_bookmarks has not been migrated yet.
 */
final class BookmarkService
{
    public function __construct(private Dbexec $db = new Dbexec(true))
    {
    }

    public function isBookmarked(int $userId, int $torrentId): bool
    {
        if ($userId <= 0 || $torrentId <= 0) {
            return false;
        }
        try {
            $row = $this->db->run(
                'SELECT 1 FROM torrent_bookmarks WHERE user_id = ? AND torrent_id = ? LIMIT 1',
                [$userId, $torrentId],
                'FETCH'
            );
            return is_array($row) && $row !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    public function countForTorrent(int $torrentId): int
    {
        if ($torrentId <= 0) {
            return 0;
        }
        try {
            return (int) $this->db->run(
                'SELECT COUNT(*) FROM torrent_bookmarks WHERE torrent_id = ?',
                [$torrentId],
                'COUNT'
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return array{ok: bool, bookmarked: bool, count: int, error?: string}
     */
    public function toggle(int $userId, int $torrentId): array
    {
        if ($userId <= 0 || $torrentId <= 0) {
            return ['ok' => false, 'bookmarked' => false, 'count' => 0, 'error' => 'Invalid request.'];
        }

        try {
            $torrent = $this->db->run(
                "SELECT id, del FROM torrents WHERE id = ? LIMIT 1",
                [$torrentId],
                'FETCH'
            );
            if (!is_array($torrent) || ($torrent['del'] ?? 'no') === 'yes') {
                return ['ok' => false, 'bookmarked' => false, 'count' => 0, 'error' => 'Torrent not found.'];
            }

            $exists = $this->isBookmarked($userId, $torrentId);
            if ($exists) {
                $this->db->run(
                    'DELETE FROM torrent_bookmarks WHERE user_id = ? AND torrent_id = ?',
                    [$userId, $torrentId],
                    'STATUS'
                );
                $bookmarked = false;
            } else {
                $this->db->run(
                    'INSERT IGNORE INTO torrent_bookmarks (user_id, torrent_id, created_at) VALUES (?, ?, NOW())',
                    [$userId, $torrentId],
                    'STATUS'
                );
                $bookmarked = true;
            }

            return [
                'ok'         => true,
                'bookmarked' => $bookmarked,
                'count'      => $this->countForTorrent($torrentId),
            ];
        } catch (\Throwable) {
            return ['ok' => false, 'bookmarked' => false, 'count' => 0, 'error' => 'Bookmarks unavailable.'];
        }
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, totalPages: int}
     */
    public function listForUser(int $userId, int $page = 1, int $perPage = 25): array
    {
        if ($userId <= 0) {
            return ['items' => [], 'total' => 0, 'totalPages' => 0];
        }

        $page = max(1, $page);
        $perPage = max(1, min($perPage, 100));

        try {
            $total = (int) $this->db->run(
                "SELECT COUNT(*) FROM torrent_bookmarks b
                 JOIN torrents t ON t.id = b.torrent_id
                 WHERE b.user_id = ? AND t.del = 'no' AND t.banned = 'no'",
                [$userId],
                'COUNT'
            );
            if ($total === 0) {
                return ['items' => [], 'total' => 0, 'totalPages' => 0];
            }

            $totalPages = (int) ceil($total / $perPage);
            if ($page > $totalPages) {
                $page = $totalPages;
            }
            $offset = ($page - 1) * $perPage;

            $rows = $this->db->run(
                "SELECT t.*, b.created_at AS bookmarked_at
                 FROM torrent_bookmarks b
                 JOIN torrents t ON t.id = b.torrent_id
                 WHERE b.user_id = ? AND t.del = 'no' AND t.banned = 'no'
                 ORDER BY b.created_at DESC
                 LIMIT {$perPage} OFFSET {$offset}",
                [$userId],
                'ALL'
            ) ?: [];

            $ownerIds = array_values(array_filter(array_map(
                static fn(array $r): int => (int) ($r['owner'] ?? 0),
                $rows
            )));
            if ($ownerIds !== []) {
                User::preload($ownerIds);
            }

            $catHelper = new Category();
            $items = [];
            foreach ($rows as $row) {
                $tid = (int) ($row['id'] ?? 0);
                if ($tid <= 0) {
                    continue;
                }
                $view = new View($tid, $row, $catHelper);
                $items[] = [
                    'id'           => $tid,
                    'name'         => $view->rawName(),
                    'url'          => $view->url(),
                    'downloadUrl'  => '/torrent/download/t' . $tid . '/',
                    'magnet'       => $view->magnetUri(),
                    'icon'         => $view->icon(),
                    'category'     => $view->category(),
                    'uploader'     => $view->uploaderlink(),
                    'size'         => $view->size(),
                    'added'        => $view->added(),
                    'seeders'      => $view->seedCount(),
                    'leechers'     => $view->leechCount(),
                    'bookmarkedAt' => (string) ($row['bookmarked_at'] ?? ''),
                ];
            }

            return ['items' => $items, 'total' => $total, 'totalPages' => $totalPages];
        } catch (\Throwable) {
            return ['items' => [], 'total' => 0, 'totalPages' => 0];
        }
    }
}
