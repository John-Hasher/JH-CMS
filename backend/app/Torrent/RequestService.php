<?php
declare(strict_types=1);

namespace JH\Torrent;

use JH\DB\Dbexec;
use JH\Chat\Chat;
use JH\Push\PushQueue;
use JH\User\User;

/**
 * Manages member torrent requests, upvoting, and request fulfillment notifications.
 */
final class RequestService
{
    public function __construct(private Dbexec $db = new Dbexec(true))
    {
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function list(string $status = 'open', int $categoryId = 0, string $q = '', string $sort = 'votes', int $page = 1, int $perPage = 20, int $viewerId = 0): array
    {
        $where = ['1 = 1'];
        $params = [];

        if (\in_array($status, ['open', 'filled', 'closed'], true)) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        if ($categoryId > 0) {
            $where[] = 'r.category_id = ?';
            $params[] = $categoryId;
        }
        if ($q !== '') {
            $where[] = 'r.title LIKE ? ESCAPE "="';
            $params[] = '%' . strtr($q, ['=' => '==', '%' => '=%', '_' => '=_']) . '%';
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) $this->db->run("SELECT COUNT(*) FROM torrent_requests r WHERE {$whereSql}", $params, 'COUNT');
        $perPage = max(1, min(50, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * $perPage;

        $orderBy = $sort === 'newest'
            ? 'r.created_at DESC, r.id DESC'
            : 'r.votes_count DESC, r.created_at DESC, r.id DESC';

        $rows = $this->db->run(
            "SELECT r.*, u.username, c.name AS category_name, t.name AS filled_torrent_name
               FROM torrent_requests r
               LEFT JOIN users u ON u.id = r.user_id
               LEFT JOIN categories c ON c.id = r.category_id
               LEFT JOIN torrents t ON t.id = r.filled_torrent_id
              WHERE {$whereSql}
              ORDER BY {$orderBy}
              LIMIT {$perPage} OFFSET {$offset}",
            $params,
            'ALL'
        ) ?: [];

        $votedMap = [];
        if ($viewerId > 0 && $rows !== []) {
            $ids = array_map(static fn(array $r): int => (int) $r['id'], $rows);
            $in = implode(',', array_fill(0, \count($ids), '?'));
            $votedRows = $this->db->run(
                "SELECT request_id FROM torrent_request_votes WHERE user_id = ? AND request_id IN ({$in})",
                [$viewerId, ...$ids],
                'ALL'
            ) ?: [];
            foreach ($votedRows as $vr) {
                $votedMap[(int) $vr['request_id']] = true;
            }
        }

        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['user_id'] = (int) $r['user_id'];
            $r['votes_count'] = (int) $r['votes_count'];
            $r['has_voted'] = isset($votedMap[$r['id']]);
        }
        unset($r);

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    public function get(int $id, int $viewerId = 0): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = $this->db->run(
            'SELECT r.*, u.username, c.name AS category_name, t.name AS filled_torrent_name, fu.username AS filled_by_name
               FROM torrent_requests r
               LEFT JOIN users u ON u.id = r.user_id
               LEFT JOIN categories c ON c.id = r.category_id
               LEFT JOIN torrents t ON t.id = r.filled_torrent_id
               LEFT JOIN users fu ON fu.id = r.filled_by
              WHERE r.id = ? LIMIT 1',
            [$id],
            'FETCH'
        );
        if (!\is_array($row)) {
            return null;
        }
        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['votes_count'] = (int) $row['votes_count'];
        $row['has_voted'] = $viewerId > 0 && \is_array($this->db->run(
            'SELECT 1 FROM torrent_request_votes WHERE request_id = ? AND user_id = ? LIMIT 1',
            [$id, $viewerId],
            'FETCH'
        ));
        return $row;
    }

    public function create(int $userId, int $categoryId, string $title, ?string $imdbId, string $description): int
    {
        $title = trim($title);
        $description = trim($description);
        if ($userId <= 0 || mb_strlen($title) < 3 || mb_strlen($title) > 200 || mb_strlen($description) < 10) {
            throw new \InvalidArgumentException('Provide a title (3-200 chars) and description (10+ chars).');
        }
        $formattedImdb = \JH\Common\ImdbId::toExternal($imdbId);
        $cleanImdb = $formattedImdb !== '' ? $formattedImdb : null;

        if (!$this->db->begin()) {
            throw new \RuntimeException('Could not start request transaction.');
        }
        try {
            $id = (int) $this->db->run(
                'INSERT INTO torrent_requests (user_id, category_id, title, imdb_id, description, status, votes_count, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, 1, NOW())',
                [$userId, max(0, $categoryId), $title, $cleanImdb, $description, 'open'],
                'ID'
            );
            $this->db->run(
                'INSERT IGNORE INTO torrent_request_votes (request_id, user_id, created_at) VALUES (?, ?, NOW())',
                [$id, $userId],
                'STATUS'
            );
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * @return array{voted: bool, votes: int}
     */
    public function toggleVote(int $requestId, int $userId): array
    {
        if ($requestId <= 0 || $userId <= 0) {
            throw new \InvalidArgumentException('Invalid request or user.');
        }
        if (!$this->db->begin()) {
            throw new \RuntimeException('Could not start vote transaction.');
        }
        try {
            $req = $this->db->run('SELECT id, status FROM torrent_requests WHERE id = ? FOR UPDATE', [$requestId], 'FETCH');
            if (!\is_array($req) || ($req['status'] ?? '') !== 'open') {
                throw new \InvalidArgumentException('Only open requests can be voted on.');
            }
            $exists = \is_array($this->db->run(
                'SELECT 1 FROM torrent_request_votes WHERE request_id = ? AND user_id = ? LIMIT 1',
                [$requestId, $userId],
                'FETCH'
            ));
            if ($exists) {
                $this->db->run('DELETE FROM torrent_request_votes WHERE request_id = ? AND user_id = ?', [$requestId, $userId], 'STATUS');
                $voted = false;
            } else {
                $this->db->run('INSERT INTO torrent_request_votes (request_id, user_id, created_at) VALUES (?, ?, NOW())', [$requestId, $userId], 'STATUS');
                $voted = true;
            }
            $count = (int) $this->db->run('SELECT COUNT(*) FROM torrent_request_votes WHERE request_id = ?', [$requestId], 'COUNT');
            $this->db->run('UPDATE torrent_requests SET votes_count = ? WHERE id = ?', [$count, $requestId], 'STATUS');
            $this->db->commit();
            return ['voted' => $voted, 'votes' => $count];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function fill(int $requestId, int $fillerId, int $torrentId): bool
    {
        if ($requestId <= 0 || $fillerId <= 0 || $torrentId <= 0) {
            return false;
        }
        $torrent = $this->db->run(
            "SELECT id, name FROM torrents WHERE id = ? AND del = 'no' LIMIT 1",
            [$torrentId],
            'FETCH'
        );
        if (!\is_array($torrent)) {
            return false;
        }

        if (!$this->db->begin()) {
            return false;
        }
        try {
            $req = $this->db->run('SELECT id, user_id, title, status FROM torrent_requests WHERE id = ? FOR UPDATE', [$requestId], 'FETCH');
            if (!\is_array($req) || ($req['status'] ?? '') !== 'open') {
                $this->db->rollBack();
                return false;
            }
            $this->db->run(
                "UPDATE torrent_requests
                    SET status = 'filled', filled_torrent_id = ?, filled_by = ?, filled_at = NOW()
                  WHERE id = ?",
                [$torrentId, $fillerId, $requestId],
                'STATUS'
            );
            $voterRows = $this->db->run('SELECT user_id FROM torrent_request_votes WHERE request_id = ?', [$requestId], 'ALL') ?: [];
            $this->db->commit();
        } catch (\Throwable) {
            $this->db->rollBack();
            return false;
        }

        $notifyIds = [(int) $req['user_id'] => true];
        foreach ($voterRows as $vr) {
            $uid = (int) ($vr['user_id'] ?? 0);
            if ($uid > 0) {
                $notifyIds[$uid] = true;
            }
        }
        unset($notifyIds[$fillerId]);

        $torrentUrl = '/' . rawurlencode(preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string) $torrent['name']) ?: 'torrent') . "-t{$torrentId}.html";
        $reqUrl = "/requests/{$requestId}/";
        $msg = "Your requested torrent \"{$req['title']}\" has been filled with: [torrent={$torrentId}] ({$reqUrl})";

        foreach (array_keys($notifyIds) as $uid) {
            try {
                Chat::sendPMWithId(0, $uid, $msg);
                PushQueue::sendToUser($uid, 'Torrent Request Filled', (string) $req['title'], $torrentUrl, 'req-fill-' . $requestId);
            } catch (\Throwable) {
            }
        }

        return true;
    }

    public function delete(int $requestId, int $actorId, bool $isStaff): bool
    {
        if ($requestId <= 0 || $actorId <= 0) {
            return false;
        }
        $req = $this->db->run('SELECT user_id FROM torrent_requests WHERE id = ? LIMIT 1', [$requestId], 'FETCH');
        if (!\is_array($req)) {
            return false;
        }
        if (!$isStaff && (int) $req['user_id'] !== $actorId) {
            return false;
        }
        $this->db->run('DELETE FROM torrent_request_votes WHERE request_id = ?', [$requestId], 'STATUS');
        return (bool) $this->db->run('DELETE FROM torrent_requests WHERE id = ?', [$requestId], 'STATUS');
    }
}
