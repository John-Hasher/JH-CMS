<?php
declare(strict_types=1);

namespace JH\Torrent;

use JH\DB\Dbexec;

/**
 * Manages curated torrent collections / playlists.
 */
final class CollectionService
{
    public function __construct(private Dbexec $db = new Dbexec(true))
    {
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function listPublic(string $q = '', int $page = 1, int $perPage = 20): array
    {
        $where = ["c.visibility = 'public'"];
        $params = [];
        if ($q !== '') {
            $where[] = '(c.title LIKE ? ESCAPE "=" OR c.description LIKE ? ESCAPE "=")';
            $like = '%' . strtr($q, ['=' => '==', '%' => '=%', '_' => '=_']) . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $whereSql = implode(' AND ', $where);
        $total = (int) $this->db->run("SELECT COUNT(*) FROM torrent_collections c WHERE {$whereSql}", $params, 'COUNT');
        $perPage = max(1, min(50, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * $perPage;

        $rows = $this->db->run(
            "SELECT c.*, u.username
               FROM torrent_collections c
               LEFT JOIN users u ON u.id = c.user_id
              WHERE {$whereSql}
              ORDER BY c.is_featured DESC, c.updated_at DESC, c.id DESC
              LIMIT {$perPage} OFFSET {$offset}",
            $params,
            'ALL'
        ) ?: [];

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        return $this->db->run(
            'SELECT id, slug, title, visibility, items_count, updated_at
               FROM torrent_collections
              WHERE user_id = ?
              ORDER BY updated_at DESC, id DESC',
            [$userId],
            'ALL'
        ) ?: [];
    }

    public function getBySlug(string $slug): ?array
    {
        $slug = trim($slug);
        if ($slug === '') {
            return null;
        }
        $col = $this->db->run(
            'SELECT c.*, u.username
               FROM torrent_collections c
               LEFT JOIN users u ON u.id = c.user_id
              WHERE c.slug = ? LIMIT 1',
            [$slug],
            'FETCH'
        );
        if (!\is_array($col)) {
            return null;
        }
        $items = $this->db->run(
            "SELECT ci.sort_order, ci.note, ci.added_at,
                    t.id, t.name, t.size, t.seeders, t.leechers, t.added, cat.name AS category_name
               FROM torrent_collection_items ci
               JOIN torrents t ON t.id = ci.torrent_id AND t.del = 'no'
               LEFT JOIN categories cat ON cat.id = t.category
              WHERE ci.collection_id = ?
              ORDER BY ci.sort_order ASC, ci.added_at DESC",
            [(int) $col['id']],
            'ALL'
        ) ?: [];
        $col['id'] = (int) $col['id'];
        $col['user_id'] = (int) $col['user_id'];
        $col['items'] = $items;
        return $col;
    }

    /**
     * @return array{id: int, slug: string}
     */
    public function create(int $userId, string $title, string $description = '', string $visibility = 'public'): array
    {
        $title = trim($title);
        $description = trim($description);
        if ($userId <= 0 || mb_strlen($title) < 3 || mb_strlen($title) > 160) {
            throw new \InvalidArgumentException('Collection title must be between 3 and 160 characters.');
        }
        if (!\in_array($visibility, ['public', 'unlisted'], true)) {
            $visibility = 'public';
        }

        $baseSlug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $title) ?? '', '-'));
        if ($baseSlug === '') {
            $baseSlug = 'collection';
        }
        $slug = substr($baseSlug, 0, 96) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);

        $id = (int) $this->db->run(
            'INSERT INTO torrent_collections (user_id, slug, title, description, visibility, is_featured, items_count, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 0, 0, NOW(), NOW())',
            [$userId, $slug, $title, $description !== '' ? $description : null, $visibility],
            'ID'
        );

        return ['id' => $id, 'slug' => $slug];
    }

    public function addTorrent(int $collectionId, int $actorId, int $torrentId, string $note = '', bool $isStaff = false): bool
    {
        if ($collectionId <= 0 || $actorId <= 0 || $torrentId <= 0) {
            return false;
        }
        $col = $this->db->run('SELECT id, user_id FROM torrent_collections WHERE id = ? LIMIT 1', [$collectionId], 'FETCH');
        if (!\is_array($col) || (!$isStaff && (int) $col['user_id'] !== $actorId)) {
            return false;
        }
        $tor = $this->db->run("SELECT id FROM torrents WHERE id = ? AND del = 'no' LIMIT 1", [$torrentId], 'FETCH');
        if (!\is_array($tor)) {
            return false;
        }

        $noteClean = mb_substr(trim($note), 0, 255);
        $this->db->run(
            'INSERT INTO torrent_collection_items (collection_id, torrent_id, sort_order, note, added_at)
             VALUES (?, ?, 0, ?, NOW())
             ON DUPLICATE KEY UPDATE note = VALUES(note)',
            [$collectionId, $torrentId, $noteClean !== '' ? $noteClean : null],
            'STATUS'
        );
        $count = (int) $this->db->run('SELECT COUNT(*) FROM torrent_collection_items WHERE collection_id = ?', [$collectionId], 'COUNT');
        $this->db->run('UPDATE torrent_collections SET items_count = ?, updated_at = NOW() WHERE id = ?', [$count, $collectionId], 'STATUS');
        return true;
    }

    public function removeTorrent(int $collectionId, int $actorId, int $torrentId, bool $isStaff = false): bool
    {
        if ($collectionId <= 0 || $actorId <= 0 || $torrentId <= 0) {
            return false;
        }
        $col = $this->db->run('SELECT id, user_id FROM torrent_collections WHERE id = ? LIMIT 1', [$collectionId], 'FETCH');
        if (!\is_array($col) || (!$isStaff && (int) $col['user_id'] !== $actorId)) {
            return false;
        }
        $this->db->run('DELETE FROM torrent_collection_items WHERE collection_id = ? AND torrent_id = ?', [$collectionId, $torrentId], 'STATUS');
        $count = (int) $this->db->run('SELECT COUNT(*) FROM torrent_collection_items WHERE collection_id = ?', [$collectionId], 'COUNT');
        $this->db->run('UPDATE torrent_collections SET items_count = ?, updated_at = NOW() WHERE id = ?', [$count, $collectionId], 'STATUS');
        return true;
    }

    public function delete(int $collectionId, int $actorId, bool $isStaff = false): bool
    {
        if ($collectionId <= 0 || $actorId <= 0) {
            return false;
        }
        $col = $this->db->run('SELECT id, user_id FROM torrent_collections WHERE id = ? LIMIT 1', [$collectionId], 'FETCH');
        if (!\is_array($col) || (!$isStaff && (int) $col['user_id'] !== $actorId)) {
            return false;
        }
        $this->db->run('DELETE FROM torrent_collection_items WHERE collection_id = ?', [$collectionId], 'STATUS');
        return (bool) $this->db->run('DELETE FROM torrent_collections WHERE id = ?', [$collectionId], 'STATUS');
    }
}
