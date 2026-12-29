<?php
declare(strict_types=1);

namespace JH\Torrent;

use JH\DB\Dbexec;
use JH\Log;
use JH\User\Reputation;
use JH\User\UserStats;

/** Who downloaded a torrent, and up/down votes on torrent posts. */
final class Engagement
{
    private Dbexec $db;

    public function __construct(?Dbexec $db = null)
    {
        $this->db = $db ?? new Dbexec(throwOnError: true);
    }

    /** The log keeps one row per user and torrent with a download count; user_stats counts every download. */
    public function recordDownload(int $torrentId, int $userId): void
    {
        if ($torrentId < 1 || $userId < 1) {
            return;
        }
        $this->db->run(
            'INSERT INTO torrent_downloads (torrent_id, user_id, downloads, first_at, last_at) VALUES (?, ?, 1, NOW(), NOW())
             ON DUPLICATE KEY UPDATE downloads = downloads + 1, last_at = NOW()',
            [$torrentId, $userId]
        );
    }

    public function downloaderCount(int $torrentId): int
    {
        return (int) $this->db->run('SELECT COUNT(*) FROM torrent_downloads WHERE torrent_id = ?', [$torrentId], 'COUNT');
    }

    /** @return list<array{user_id:int,username:string,downloads:int,first_at:string,last_at:string}> */
    public function downloaders(int $torrentId, int $limit = 50, int $offset = 0): array
    {
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $rows = $this->db->run(
            "SELECT d.user_id, u.username, d.downloads, d.first_at, d.last_at
               FROM torrent_downloads d JOIN users u ON u.id = d.user_id
              WHERE d.torrent_id = ? ORDER BY d.last_at DESC LIMIT {$limit} OFFSET {$offset}",
            [$torrentId],
            'ALL'
        );
        return \is_array($rows) ? $rows : [];
    }

    /** @return array{up:int,down:int,score:int,mine:int} */
    public function votes(int $torrentId, int $userId = 0): array
    {
        $row = $this->db->run(
            'SELECT COALESCE(SUM(stat = 1), 0) AS up, COALESCE(SUM(stat = -1), 0) AS down FROM torrent_votes WHERE torrent_id = ?',
            [$torrentId],
            'FETCH'
        );
        $up = \is_array($row) ? (int) $row['up'] : 0;
        $down = \is_array($row) ? (int) $row['down'] : 0;
        $mine = 0;
        if ($userId > 0) {
            $vote = $this->db->run('SELECT stat FROM torrent_votes WHERE torrent_id = ? AND user_id = ?', [$torrentId, $userId], 'FETCH');
            $mine = \is_array($vote) ? (int) $vote['stat'] : 0;
        }
        return ['up' => $up, 'down' => $down, 'score' => $up - $down, 'mine' => $mine];
    }

    /**
     * @param string $action 'up', 'down' or 'clear'. Voting the same way again also clears the vote.
     * @return array{status:string,message?:string,up?:int,down?:int,score?:int,mine?:int}
     */
    public function rate(int $torrentId, int $userId, string $action): array
    {
        $torrent = $this->db->run("SELECT owner FROM torrents WHERE id = ? AND del = 'no'", [$torrentId], 'FETCH');
        if ($userId < 1 || !\is_array($torrent) || !\in_array($action, ['up', 'down', 'clear'], true)) {
            return ['status' => '0'];
        }
        $ownerId = (int) $torrent['owner'];
        if ($ownerId === $userId) {
            return ['status' => '0', 'message' => 'You cannot vote on your own torrent'];
        }

        $current = $this->votes($torrentId, $userId)['mine'];
        $requested = match ($action) {'up' => 1, 'down' => -1, default => 0};
        $new = $requested === $current ? 0 : $requested;

        if ($new !== $current) {
            if ($new === 0) {
                $this->db->run('DELETE FROM torrent_votes WHERE torrent_id = ? AND user_id = ?', [$torrentId, $userId]);
            } else {
                $this->db->run(
                    'INSERT INTO torrent_votes (torrent_id, user_id, stat, voted_at) VALUES (?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE stat = VALUES(stat), voted_at = NOW()',
                    [$torrentId, $userId, $new]
                );
            }
            try {
                UserStats::recordVote($ownerId, $userId, $current, $new, 'comment', $this->db);
            } catch (\Throwable $e) {
                (new Log())->error('reputation', 'Torrent vote tracking failed', ['torrent' => $torrentId, 'error' => $e->getMessage()]);
            }
        }
        return ['status' => '1'] + $this->votes($torrentId, $userId);
    }
}
