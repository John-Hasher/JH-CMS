<?php
declare(strict_types=1);

namespace JH\Comment;

use JH\Common\Config;
use JH\Common\Time;
use JH\DB\Dbexec;
use JH\Http;
use JH\Page\ViewFormat;
use JH\User\User;
use JH\User\Achievement;
use JH\User\Permissions;
use JH\User\Reputation;
use JH\User\UserStats;
use JH\Log;

final class CommentService
{
    private const array TYPES = [
        't' => ['name' => 'torrent', 'table' => 'torrents', 'column' => 'torrent', 'owner' => 'owner', 'edit' => 'torrents.edit', 'delete' => 'torrents.delete'],
        'n' => ['name' => 'news', 'table' => 'news', 'column' => 'news', 'owner' => 'userid', 'edit' => 'news.edit', 'delete' => 'news.delete'],
        'b' => ['name' => 'blog', 'table' => 'blog', 'column' => 'blog', 'owner' => 'pby', 'edit' => 'blog.edit', 'delete' => 'blog.edit'],
        'f' => ['name' => 'faq', 'table' => 'guide_pages', 'column' => 'faq', 'owner' => null, 'edit' => 'staff.faq.manage', 'delete' => 'staff.faq.manage'],
    ];

    private Dbexec $db;
    private array $user;

    public function __construct(?Dbexec $db = null, ?array $user = null)
    {
        $this->db = $db ?? new Dbexec(throwOnError: true);
        $sessionUser = Http::getSession('CURUSER');
        $this->user = $user ?? (\is_array($sessionUser) ? $sessionUser : []);
    }

    public function listComments(string $type, int $contentId, int|string $page = 1): array
    {
        $content = self::type($type);
        if ($content === null || $contentId < 1 || !$this->canViewContent($content['name'], $contentId)) return [];

        $limit = max(1, (int) (Config::siteConfig()['cmtlim'] ?? 5));
        $pagination = '';
        if ($page !== 'all') {
            $offset = (max(1, (int) $page) - 1) * $limit;
            $pagination = " LIMIT {$offset}, {$limit}";
        }
        $canRestore = $this->canStaffDelete($content['name']);
        $rows = $this->db->run(
            "SELECT c.id, c.pid, c.text, c.user, c.added, c.editon, c.editby, c.rem, c.remby, c.remon, c.rem_reason
             FROM comments c
             WHERE c.{$content['column']} = ? AND c.pid = 0 AND {$this->visibleParentClause('comments', 'c')}
             ORDER BY c.added DESC, c.id DESC{$pagination}",
            [$contentId], 'ALL'
        ) ?: [];
        $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
        $replyRows = $this->commentRepliesForParents($ids);
        $allIds = $ids;
        $userIds = [];
        foreach ($rows as $r) {
            if (($r['rem'] ?? 'no') === 'no') {
                $userIds[] = (int) $r['user'];
                if (!empty($r['editby'])) $userIds[] = (int) $r['editby'];
            } elseif ($canRestore && !empty($r['remby'])) {
                $userIds[] = (int) $r['remby'];
            }
        }
        foreach ($replyRows as $parentReplies) {
            foreach ($parentReplies as $reply) {
                $allIds[] = (int) $reply['id'];
                $userIds[] = (int) $reply['user'];
                if (!empty($reply['editby'])) $userIds[] = (int) $reply['editby'];
            }
        }
        User::preload($userIds);
        $ratingSummary = $this->ratingSummary('cmt_rating', 'c_id', 'user_id', $allIds);
        $uploader = $this->posterForContent($contentId, $type);
        if ($content['name'] === 'torrent' && $uploader) {
            $this->preloadDownloads((int) ($uploader['id'] ?? 0), $userIds);
        }
        $records = [];
        foreach ($rows as $row) {
            $commentId = (int) $row['id'];
            $children = [];
            foreach ($replyRows[$commentId] ?? [] as $reply) {
                $replyId = (int) $reply['id'];
                $replyVote = (int) ($this->user['id'] ?? 0) === (int) $reply['user'] ? 'c' : ($ratingSummary[$replyId]['vote'] ?? 0);
                $children[] = $this->pack($this->formatRow($reply, $content['name'], $uploader), 0, 0, [$ratingSummary[$replyId]['total'] ?? 0, $replyVote]);
            }
            if (($row['rem'] ?? 'no') === 'yes') {
                $records[] = $this->packDeletedParent($row, $children, $canRestore);
                continue;
            }
            $vote = (int) ($this->user['id'] ?? 0) === (int) $row['user'] ? 'c' : ($ratingSummary[$commentId]['vote'] ?? 0);
            $records[] = $this->pack($this->formatRow($row, $content['name'], $uploader), $children ?: '0', $children !== [] ? 1 : 0, [$ratingSummary[$commentId]['total'] ?? 0, $vote]);
        }
        return $records;
    }

    public function targetPage(string $type, int $contentId, int $commentId): ?int
    {
        $wall = $type === 'l';
        $content = $wall ? ['column' => 'user', 'name' => 'wall'] : self::type($type);
        if ($content === null || $contentId < 1 || $commentId < 1) return null;
        if (!$wall && !$this->canViewContent($content['name'], $contentId)) return null;
        $table = $wall ? 'userwall' : 'comments';
        $column = $content['column'];
        $row = $this->db->run(
            "SELECT id, pid, added FROM {$table} WHERE id = ? AND {$column} = ? AND rem = 'no'",
            [$commentId, $contentId], 'FETCH'
        );
        if (!is_array($row)) return null;
        if ((int) $row['pid'] !== 0) {
            $row = $this->db->run(
                "SELECT id, pid, added FROM {$table} WHERE id = ? AND {$column} = ?",
                [(int) $row['pid'], $contentId], 'FETCH'
            );
            if (!is_array($row) || (int) $row['pid'] !== 0) return null;
        }
        if ($row['added'] === null) {
            $order = '(c.added IS NOT NULL OR (c.added IS NULL AND c.id >= ?))';
            $params = [$contentId, (int) $row['id']];
        } else {
            $order = '(c.added > ? OR (c.added = ? AND c.id >= ?))';
            $params = [$contentId, $row['added'], $row['added'], (int) $row['id']];
        }
        $position = (int) $this->db->run(
            "SELECT COUNT(*) FROM {$table} c WHERE c.{$column} = ? AND c.pid = 0 AND {$this->visibleParentClause($table, 'c')} AND {$order}",
            $params, 'COUNT'
        );
        if ($position < 1) return null;
        $config = Config::siteConfig();
        $limit = max(1, (int) ($wall ? ($config['wall_lim'] ?? 7) : ($config['cmtlim'] ?? 5)));
        return (int) ceil($position / $limit);
    }

    public function update(array $post): string
    {
        return match ((string) ($post['t'] ?? '')) {
            'n' => $this->create($post),
            'e' => $this->edit($post),
            'd' => $this->delete($post),
            'r' => $this->restore($post),
            'v' => self::json($this->voterList((int) ($post['ci'] ?? 0))),
            default => 'Error: Unknown Task',
        };
    }

public function rate(int $commentId, string $action): array
{
    $userId = (int) ($this->user['id'] ?? 0);
    $comment = $this->db->run("SELECT user, torrent, news, blog, faq FROM comments WHERE id = ? AND rem = 'no'", [$commentId], 'FETCH');
    if ($userId < 1 || !\is_array($comment)) return ['status' => '0'];

    $ownerId = (int) $comment['user'];
    if ($ownerId === $userId) return ['status' => '0', 'message' => 'You cannot vote own post'];

    $now = Time::datetimeNow();
    $isChangeAction = \in_array($action, ['cl', 'cdl', 'rl', 'rdl'], true);
    $changed = false;
    $currentValue = 0;
    $newValue = 0;

    if (!$this->db->begin()) {
        return ['status' => '0', 'rt' => (string) $this->totalRating($commentId)];
    }
    try {
        // Lock the voter's row so concurrent clicks serialize and never double-apply reputation
        $existing = $this->db->run(
            'SELECT stat, date FROM cmt_rating WHERE c_id = ? AND user_id = ? FOR UPDATE',
            [$commentId, $userId],
            'FETCH'
        );
        $hasVote = \is_array($existing);
        $currentValue = $hasVote ? (int) $existing['stat'] : 0;
        $newValue = $currentValue;

        if ($hasVote && $isChangeAction) {
            $votedAt = strtotime((string) $existing['date']);
            if ($votedAt === false || (strtotime($now) - $votedAt) > 86400) {
                $this->db->rollBack();
                return [
                    'status'  => '0',
                    'message' => 'Vote can only be changed within 24 hours',
                    'rt'      => (string) $this->totalRating($commentId),
                ];
            }
        }

        if (($action === 'l' || $action === 'dl') && !$hasVote) {
            $newValue = $action === 'l' ? 1 : -1;
            $changed = $this->db->run(
                'INSERT INTO cmt_rating (user_id, c_id, stat, date) VALUES (?, ?, ?, ?)',
                [$userId, $commentId, $newValue, $now],
                'STATUS'
            );
        } elseif (($action === 'cl' || $action === 'cdl') && $hasVote) {
            $newValue = $action === 'cl' ? 1 : -1;
            if ($newValue !== $currentValue) {
                // date is NOT updated, so the 24h window stays anchored to the first vote
                $changed = $this->db->run(
                    'UPDATE cmt_rating SET stat = ? WHERE user_id = ? AND c_id = ?',
                    [$newValue, $userId, $commentId],
                    'STATUS'
                );
            }
        } elseif (($action === 'rl' || $action === 'rdl') && $hasVote) {
            $newValue = 0;
            $changed = $this->db->run(
                'DELETE FROM cmt_rating WHERE c_id = ? AND user_id = ?',
                [$commentId, $userId],
                'STATUS'
            );
        }
        $this->db->commit();
    } catch (\Throwable $e) {
        $this->db->rollBack();
        throw $e;
    }

    $reputationDelta = $newValue - $currentValue;
    if ($changed && $reputationDelta !== 0) {
        $this->recordVote($ownerId, $userId, 'comment', $commentId, $currentValue, $newValue);
    }

    return ['status' => $changed ? '1' : '0', 'rt' => (string) $this->totalRating($commentId)];
}

    /** Updates the vote counters and the owner's reputation; a failure here must never break voting. */
    private function recordVote(int $ownerId, int $voterId, string $source, int $itemId, int $old, int $new): void
    {
        try {
            UserStats::recordVote($ownerId, $voterId, $old, $new, 'comment');
        } catch (\Throwable $e) {
            (new Log())->error('reputation', 'Vote tracking failed', ['item' => $itemId, 'source' => $source, 'error' => $e->getMessage()]);
        }
    }

    public function userRating(int $commentId): string|int
    {
        $userId = (int) ($this->user['id'] ?? 0);
        if ($userId < 1) return 0;
        $row = $this->db->run('SELECT stat FROM cmt_rating WHERE c_id = ? AND user_id = ?', [$commentId, $userId], 'FETCH');
        return \is_array($row) && \in_array((string) $row['stat'], ['1', '-1'], true) ? (string) $row['stat'] : 0;
    }

    public function totalRating(int $commentId): string|int
    {
        $row = $this->db->run('SELECT SUM(stat) AS score FROM cmt_rating WHERE c_id = ?', [$commentId], 'FETCH');
        return is_array($row) && $row['score'] !== null ? $row['score'] : 0;
    }

    private function ratingSummary(string $table, string $idColumn, string $userColumn, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        if ($ids === []) return [];
        $sources = [
            'cmt_rating|c_id|user_id' => true,
            'wall_rating|cid|uid' => true,
        ];
        if (!isset($sources[$table . '|' . $idColumn . '|' . $userColumn])) {
            throw new \InvalidArgumentException('Unsupported rating source.');
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $summary = array_fill_keys($ids, ['total' => 0, 'vote' => 0]);
        $totals = $this->db->run("SELECT {$idColumn} AS comment_id, SUM(stat) AS score FROM {$table} WHERE {$idColumn} IN ({$placeholders}) GROUP BY {$idColumn}", $ids, 'ALL') ?: [];
        foreach ($totals as $row) $summary[(int) $row['comment_id']]['total'] = $row['score'] ?? 0;
        $userId = (int) ($this->user['id'] ?? 0);
        if ($userId > 0) {
            $votes = $this->db->run("SELECT {$idColumn} AS comment_id, stat FROM {$table} WHERE {$userColumn} = ? AND {$idColumn} IN ({$placeholders})", [$userId, ...$ids], 'ALL') ?: [];
            foreach ($votes as $row) $summary[(int) $row['comment_id']]['vote'] = in_array((string) $row['stat'], ['1', '-1'], true) ? (string) $row['stat'] : 0;
        }
        return $summary;
    }

    private function commentRepliesForParents(array $parentIds): array
    {
        return $this->repliesForParents('comments', $parentIds);
    }

    private function wallRepliesForParents(array $parentIds): array
    {
        return $this->repliesForParents('userwall', $parentIds);
    }

    private function repliesForParents(string $table, array $parentIds): array
    {
        if (!in_array($table, ['comments', 'userwall'], true)) throw new \InvalidArgumentException('Unsupported comment source.');
        $parentIds = array_values(array_unique(array_filter(array_map('intval', $parentIds), static fn(int $id): bool => $id > 0)));
        if ($parentIds === []) return [];
        $placeholders = implode(', ', array_fill(0, count($parentIds), '?'));
        $fields = $table === 'comments' ? 'id, pid, text, user, added, editon, editby' : 'id, pid, text, uby, user, added, editon, editby';
        $rows = $this->db->run("SELECT {$fields} FROM {$table} WHERE pid IN ({$placeholders}) AND rem = 'no' ORDER BY added DESC", $parentIds, 'ALL') ?: [];
        $grouped = [];
        foreach ($rows as $row) $grouped[(int) $row['pid']][] = $row;
        return $grouped;
    }

    public function userWallRating(int $commentId): string|int
    {
        $userId = (int) ($this->user['id'] ?? 0);
        if ($userId < 1) return 0;
        $row = $this->db->run('SELECT stat FROM wall_rating WHERE cid = ? AND uid = ?', [$commentId, $userId], 'FETCH');
        return is_array($row) && in_array((string) $row['stat'], ['1', '-1'], true) ? (string) $row['stat'] : 0;
    }

    public function totalUserWallRating(int $commentId): string|int
    {
        $row = $this->db->run('SELECT SUM(stat) AS score FROM wall_rating WHERE cid = ?', [$commentId], 'FETCH');
        return is_array($row) && $row['score'] !== null ? $row['score'] : 0;
    }

    public function voterList(int $commentId, bool $wall = false): array
    {
        if ($commentId < 1) return ['voters' => []];
        if ($wall) {
            $exists = $this->db->run("SELECT id FROM userwall WHERE id = ? AND rem = 'no'", [$commentId], 'FETCH');
            $rows = is_array($exists) ? $this->db->run(
                'SELECT u.username, r.stat FROM wall_rating r JOIN users u ON u.id = r.uid WHERE r.cid = ? ORDER BY r.date DESC, u.username',
                [$commentId], 'ALL'
            ) : [];
        } else {
            $row = $this->db->run("SELECT id, torrent, news, blog, faq FROM comments WHERE id = ? AND rem = 'no'", [$commentId], 'FETCH');
            $type = is_array($row) ? $this->typeForRow($row) : null;
            if ($type === null || !$this->canViewContent($type['name'], (int) $row[$type['column']])) {
                return ['voters' => []];
            }
            $rows = $this->db->run(
                'SELECT u.username, r.stat FROM cmt_rating r JOIN users u ON u.id = r.user_id WHERE r.c_id = ? ORDER BY r.date DESC, u.username',
                [$commentId], 'ALL'
            ) ?: [];
        }
        $voters = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $voters[] = ['username' => (string) $row['username'], 'vote' => (int) $row['stat']];
        }
        return ['voters' => $voters];
    }

/*
    public function rateUserWall(int $commentId, string $action): array
    {
        $userId = (int) ($this->user['id'] ?? 0);
        $comment = $this->db->run("SELECT uby FROM userwall WHERE id = ? AND rem = 'no'", [$commentId], 'FETCH');
        if ($userId < 1 || !is_array($comment)) return ['status' => '0'];
        $ownerId = (int) $comment['uby'];
        if ($ownerId === $userId) return ['status' => '0', 'message' => 'cannot vote your own post'];

        $current = (int) $this->userWallRating($commentId);
        $newValue = $current;
        $now = Time::datetimeNow();
        $changed = false;
        if ($action === 'l' && $current === 0) {
            $newValue = 1;
            $changed = $this->db->run('INSERT INTO wall_rating (uid, cid, stat, date) VALUES (?, ?, ?, ?)', [$userId, $commentId, 1, $now], 'STATUS');
        } elseif ($action === 'dl' && $current === 0) {
            $newValue = -1;
            $changed = $this->db->run('INSERT INTO wall_rating (uid, cid, stat, date) VALUES (?, ?, ?, ?)', [$userId, $commentId, -1, $now], 'STATUS');
        } elseif ($action === 'cl' || $action === 'cdl') {
            $newValue = $action === 'cl' ? 1 : -1;
            $changed = $this->db->run('UPDATE wall_rating SET stat = ?, date = ? WHERE uid = ? AND cid = ?', [$newValue, $now, $userId, $commentId], 'STATUS');
        } elseif ($action === 'rl' || $action === 'rdl') {
            $newValue = 0;
            $changed = $this->db->run('DELETE FROM wall_rating WHERE cid = ? AND uid = ?', [$commentId, $userId], 'STATUS');
        }

        $reputationDelta = $newValue - $current;
        if ($changed && $reputationDelta !== 0 && function_exists('arep')) {
            $operation = $reputationDelta < 0 ? '0' : '1';
            for ($step = 0; $step < abs($reputationDelta); $step++) {
                \arep($ownerId, 'vote', $operation);
            }
        }
        return ['status' => $changed ? '1' : '0', 'rt' => (string) $this->totalUserWallRating($commentId)];
    }
*/

public function rateUserWall(int $commentId, string $action): array
{
    $userId = (int) ($this->user['id'] ?? 0);
    $comment = $this->db->run("SELECT uby FROM userwall WHERE id = ? AND rem = 'no'", [$commentId], 'FETCH');

    if ($userId < 1 || !\is_array($comment)) return ['status' => '0'];

    $ownerId = (int) $comment['uby'];
    if ($ownerId === $userId) return ['status' => '0', 'message' => 'cannot vote your own post'];

    $now = Time::datetimeNow();
    if ($action === 'rl' || $action === 'rdl') {
        $newValue = 0;
    } else {
        $newValue = \in_array($action, ['l', 'cl'], true) ? 1 : -1;
    }

    $changed = false;
    $current = 0;
    if (!$this->db->begin()) {
        return ['status' => '0', 'rt' => (string) $this->totalUserWallRating($commentId)];
    }
    try {
        // Lock the voter's row so concurrent requests cannot race reputation changes
        $existing = $this->db->run(
            'SELECT stat, date FROM wall_rating WHERE cid = ? AND uid = ? FOR UPDATE',
            [$commentId, $userId],
            'FETCH'
        );
        $hasVote = \is_array($existing);
        $current = $hasVote ? (int) $existing['stat'] : 0;

        if ($newValue === $current) {
            $this->db->rollBack();
            return ['status' => '0', 'rt' => (string) $this->totalUserWallRating($commentId)];
        }

        if ($hasVote) {
            $votedAt = strtotime((string) $existing['date']);
            if ($votedAt === false || (strtotime($now) - $votedAt) > 86400) {
                $this->db->rollBack();
                return [
                    'status'  => '0',
                    'message' => 'vote can only be changed within 24 hours',
                    'rt'      => (string) $this->totalUserWallRating($commentId),
                ];
            }
        }

        if ($newValue === 0) {
            $changed = $this->db->run('DELETE FROM wall_rating WHERE cid = ? AND uid = ?', [$commentId, $userId], 'STATUS');
        } else {
            // Note: date is NOT updated on duplicate, so the 24h window stays anchored to the first vote
            $sql = 'INSERT INTO wall_rating (uid, cid, stat, date) VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE stat = VALUES(stat)';
            $changed = $this->db->run($sql, [$userId, $commentId, $newValue, $now], 'STATUS');
        }
        $this->db->commit();
    } catch (\Throwable $e) {
        $this->db->rollBack();
        throw $e;
    }

    // Reputation adjustment
    $reputationDelta = $newValue - $current;
    if ($changed && $reputationDelta !== 0) {
        $this->recordVote($ownerId, $userId, 'wall', $commentId, $current, $newValue);
    }

    return [
        'status' => $changed ? '1' : '0',
        'rt'     => (string) $this->totalUserWallRating($commentId),
    ];
}


    public function listUserWall(int $wallUserId, int|string $page = 1): array
    {
        if ($wallUserId < 1) return [];
        $limit = max(1, (int) (Config::siteConfig()['wall_lim'] ?? 7));
        $pagination = '';
        if ($page !== 'all') {
            $offset = (max(1, (int) $page) - 1) * $limit;
            $pagination = " LIMIT {$offset}, {$limit}";
        }
        $canRestore = permission('users.edit');
        $rows = $this->db->run(
            "SELECT c.id, c.pid, c.text, c.uby, c.user, c.added, c.editon, c.editby, c.rem, c.remby, c.rem_reason
             FROM userwall c
             WHERE c.user = ? AND c.pid = 0 AND {$this->visibleParentClause('userwall', 'c')}
             ORDER BY c.added DESC, c.id DESC{$pagination}",
            [$wallUserId], 'ALL'
        ) ?: [];
        $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
        $replyRows = $this->wallRepliesForParents($ids);
        $allIds = $ids;
        $userIds = [];
        foreach ($rows as $r) {
            if (($r['rem'] ?? 'no') === 'no') {
                $userIds[] = (int) $r['uby'];
                if (!empty($r['editby'])) $userIds[] = (int) $r['editby'];
            } elseif ($canRestore && !empty($r['remby'])) {
                $userIds[] = (int) $r['remby'];
            }
        }
        foreach ($replyRows as $parentReplies) {
            foreach ($parentReplies as $reply) {
                $allIds[] = (int) $reply['id'];
                $userIds[] = (int) $reply['uby'];
                if (!empty($reply['editby'])) $userIds[] = (int) $reply['editby'];
            }
        }
        User::preload($userIds);
        $ratingSummary = $this->ratingSummary('wall_rating', 'cid', 'uid', $allIds);
        $records = [];
        foreach ($rows as $row) {
            $commentId = (int) $row['id'];
            $children = [];
            foreach ($replyRows[$commentId] ?? [] as $reply) {
                $replyId = (int) $reply['id'];
                $replyVote = (int) ($this->user['id'] ?? 0) === (int) $reply['uby'] ? 'c' : ($ratingSummary[$replyId]['vote'] ?? 0);
                $children[] = $this->pack($this->formatWallRow($reply), 0, 0, [$ratingSummary[$replyId]['total'] ?? 0, $replyVote]);
            }
            if (($row['rem'] ?? 'no') === 'yes') {
                $records[] = $this->packDeletedParent($row, $children, $canRestore);
                continue;
            }
            $vote = (int) ($this->user['id'] ?? 0) === (int) $row['uby'] ? 'c' : ($ratingSummary[$commentId]['vote'] ?? 0);
            $records[] = $this->pack($this->formatWallRow($row), $children ?: '0', $children !== [] ? 1 : 0, [$ratingSummary[$commentId]['total'] ?? 0, $vote]);
        }
        return $records;
    }

    public function updateUserWall(array $post): string
    {
        $userId = (int) ($this->user['id'] ?? 0);
        $task = (string) ($post['t'] ?? '');
        if ($task === 'l') {
            $wallUserId = filter_var($post['cti'] ?? null, FILTER_VALIDATE_INT);
            if ($wallUserId === false || $wallUserId === null || $wallUserId < 1) return '';
            $target = $this->db->run('SELECT id, enabled, status, profile_hide_options FROM users WHERE id = ? LIMIT 1', [$wallUserId], 'FETCH');
            if (!is_array($target)) return '[]';
            $isOwner = $userId > 0 && $userId === $wallUserId;
            $canEditUsers = $userId > 0 && permission('users.edit');
            if (!$isOwner && !$canEditUsers) {
                if (($target['enabled'] ?? 'no') !== 'yes' || ($target['status'] ?? '') !== 'confirmed') return '[]';
                if (!permission('users.view')) return '[]';
                $hideOpts = \JH\User\ProfileVisibility::decode($target['profile_hide_options'] ?? null);
                if (\JH\User\ProfileVisibility::isTabHidden($hideOpts, 'wall')) return '[]';
            }
            if (array_key_exists('target', $post)) {
                $target = filter_var($post['target'], FILTER_VALIDATE_INT);
                $page = $target === false || $target === null ? null : $this->targetPage('l', $wallUserId, $target);
                return self::json($page === null ? ['error' => 'Post not found'] : ['page' => $page]);
            }
            $page = $post['pg'] ?? '1';
            if ($page !== 'all' && filter_var($page, FILTER_VALIDATE_INT) === false) $page = '1';
            return self::json($this->listUserWall($wallUserId, $page));
        }
        if ($task === 'v') {
            $id = filter_var($post['ci'] ?? null, FILTER_VALIDATE_INT);
            return self::json($this->voterList($id === false || $id === null ? 0 : $id, true));
        }
        if ($userId < 1){  return '';}
        if ($task === 'n' || $task === 'd' || $task === 'e' || $task === 'r'){ \JH\Init\Init::loggedIn(true);}

        if ($task === 'r') {
            if (!permission('users.edit')) {
                return self::json(['status' => '0', 'response' => 'Permission denied']);
            }
            $id = filter_var($post['ci'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $id === null || $id < 1) {
                return self::json(['status' => '0', 'response' => 'request failed']);
            }
            $restored = $this->db->run(
                "UPDATE userwall SET rem = 'no', remby = DEFAULT, rem_reason = DEFAULT WHERE id = ? AND rem = 'yes'",
                [$id],
                'STATUS'
            );
            if (!$restored) {
                return self::json(['status' => '0', 'response' => 'Comment not found or already restored']);
            }
            $row = $this->db->run("SELECT id, pid, text, uby, user, added, editon, editby FROM userwall WHERE id = ? AND rem = 'no'", [$id], 'FETCH');
            if (!is_array($row)) {
                return self::json(['status' => '0', 'response' => 'request failed']);
            }
            $vote = $userId === (int) $row['uby'] ? 'c' : $this->userWallVote($id);
            $packed = $this->pack($this->formatWallRow($row), 0, 0, [$this->wallRating($id), $vote]);
            return self::json(['status' => '1', 'response' => 'request completed', 'comment' => $packed]);
        }

        if ($task === 'n') {
            $wallUserId = filter_var($post['cti'] ?? null, FILTER_VALIDATE_INT);
            $text = trim(is_string($post['c'] ?? null) ? $post['c'] : '');
            $parentId = filter_var($post['pi'] ?? 0, FILTER_VALIDATE_INT);
            if ($wallUserId === false || $wallUserId === null || $wallUserId < 1 || $parentId === false || $parentId < 0 || mb_strlen($text) < 2 || mb_strlen($text) > 2000) return '';
            $target = $this->db->run("SELECT id FROM users WHERE id = ? AND enabled = 'yes' AND status = 'confirmed' LIMIT 1", [$wallUserId], 'FETCH');
            if (!is_array($target)) return '';
            if ($parentId > 0 && !is_array($this->db->run("SELECT id FROM userwall WHERE id = ? AND user = ? AND rem = 'no'", [$parentId, $wallUserId], 'FETCH'))) return '';
            $id = $this->db->run('INSERT INTO userwall (uby, user, added, text, pid) VALUES (?, ?, ?, ?, ?)', [$userId, $wallUserId, Time::datetimeNow(), $text, $parentId], 'ID');
            return $this->wallCommentJson((int) $id);
        }

        $id = filter_var($post['ci'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id === null || $id < 1) return '';
        $row = $this->db->run("SELECT id, pid, uby, text FROM userwall WHERE id = ? AND rem = 'no'", [$id], 'FETCH');
        if (!is_array($row)) return '';
        $canManage = (permission('users.edit') || (int) $row['uby'] === $userId);
        if (!$canManage) return $task === 'd' ? self::json(['status' => '0', 'response' => 'request failed']) : '';

        if ($task === 'd') {
            $reason = trim(is_string($post['c'] ?? null) ? $post['c'] : '');
            $reason = $reason === '' ? 'NO REASON STATED' : mb_substr($reason, 0, 120);
            $now = Time::datetimeNow();
            $this->db->run('UPDATE userwall SET rem = ?, remby = ?, rem_reason = ? WHERE id = ?', ['yes', $userId, $reason, $id]);
            $parentId = (int) ($row['pid'] ?? 0);
            $deleteReplies = ((string) ($post['dr'] ?? '0') === '1');
            if ($parentId === 0 && $deleteReplies && permission('users.edit')) {
                $this->db->run(
                    "UPDATE userwall SET rem = ?, remby = ?, rem_reason = ? WHERE pid = ? AND rem = 'no'",
                    ['yes', $userId, $reason, $id]
                );
            }
            $hasReplies = $parentId === 0 && $this->wallReplyCount($id) > 0;
            $parentRemoved = $parentId > 0 && $this->isEmptyDeletedParent('userwall', $parentId);
            $payload = [
                'status' => '1',
                'response' => 'request completed',
                'has_replies' => $hasReplies,
                'parent_id' => $parentId,
                'parent_removed' => $parentRemoved,
            ];
            if ($hasReplies && permission('users.edit')) {
                $payload['can_restore'] = true;
                $payload['rem_reason'] = $reason;
                $payload['remby'] = self::clean((string) ($this->user['username'] ?? 'Staff'));
                $payload['remon'] = self::clean(Time::dateTime($now));
            }
            return self::json($payload);
        }

        if ($task !== 'e') return 'No Response';
        if ((string) ($post['v'] ?? '0') === '1') return self::json(['id' => self::clean($id), 'content' => self::clean($row['text'])]);
        $text = trim(is_string($post['c'] ?? null) ? $post['c'] : '');
        if (mb_strlen($text) < 2 || mb_strlen($text) > 2000) return '';
        $this->db->run('UPDATE userwall SET text = ?, editon = ?, editby = ? WHERE id = ?', [$text, Time::datetimeNow(), $userId, $id]);
        //if (function_exists('write_log')) \write_log((string) ($this->user['username'] ?? '') . " has edited user wall post: ID:{$id}");
        $updated = $this->db->run('SELECT text, editon FROM userwall WHERE id = ?', [$id], 'FETCH');
        if (!is_array($updated)) return '';
        $editor = new User('i', $userId);
        $name = htmlspecialchars($editor->name(), ENT_QUOTES, 'UTF-8');
        return self::json([
            'id' => self::clean($id), 'content' => self::clean(ViewFormat::formatContent((string) $updated['text'])),
            'ebyn' => self::clean($editor->name(true)), 'ebys' => self::clean($editor->online(true)),
            'ebyp' => self::clean('/user/' . $name . '/'), 'eon' => self::clean(Time::dateTime((string) $updated['editon'])),
        ]);
    }

    public function wallRating(int $commentId): string|int
    {
        $row = $this->db->run('SELECT SUM(stat) AS score FROM wall_rating WHERE cid = ?', [$commentId], 'FETCH');
        return is_array($row) && $row['score'] !== null ? $row['score'] : 0;
    }

    public function userWallVote(int $commentId): string|int
    {
        $userId = (int) ($this->user['id'] ?? 0);
        if ($userId < 1) return 0;
        $row = $this->db->run('SELECT stat FROM wall_rating WHERE cid = ? AND uid = ?', [$commentId, $userId], 'FETCH');
        return is_array($row) && in_array((string) $row['stat'], ['1', '-1'], true) ? (string) $row['stat'] : 0;
    }

    public function formatWallRow(array $row): array
    {
        $authorId = (int) $row['uby'];
        $author = new User('i', $authorId);
        $isOwner = (int) ($this->user['id'] ?? 0) === $authorId;
        $canEdit = $isOwner || (permission('users.edit'));
        $canDelete = $isOwner || (permission('users.edit'));
        if (!empty($row['editon']) && !empty($row['editby'])) {
            $editor = new User('i', (int) $row['editby']);
            $editorName = $editor->link(); $editorStatus = $editor->online(); $editedAt = Time::dateTime((string) $row['editon']);
        } else {
            $editorName = $editorStatus = $editedAt = 0;
        }
        return [
            $row['id'], $row['pid'], ViewFormat::formatContent((string) $row['text']),
            $author->link() . ' ' . $author->rep(), $author->online(),
            [$canEdit ? '1' : '0', $canDelete ? '1' : '0', $row['id'], permission('users.edit') ? '1' : '0'],
            htmlspecialchars($author->avatar(), ENT_QUOTES, 'UTF-8'), '', Time::dateTime((string) $row['added']),
            $editorName, $editorStatus, $editedAt,
        ];
    }

    public function wallReplyCount(int $parentId): int
    {
        return (int) $this->db->run("SELECT COUNT(id) FROM userwall WHERE pid = ? AND rem = 'no'", [$parentId], 'COUNT');
    }

    public function wallReplies(int $parentId): array
    {
        $rows = $this->wallRepliesForParents([$parentId])[$parentId] ?? [];
        if ($rows !== []) {
            $userIds = [];
            foreach ($rows as $row) {
                $userIds[] = (int) $row['uby'];
                if (!empty($row['editby'])) $userIds[] = (int) $row['editby'];
            }
            User::preload($userIds);
        }
        $ratings = $this->ratingSummary('wall_rating', 'cid', 'uid', array_column($rows, 'id'));
        $records = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $vote = (int) ($this->user['id'] ?? 0) === (int) $row['uby'] ? 'c' : ($ratings[$id]['vote'] ?? 0);
            $records[] = $this->pack($this->formatWallRow($row), 0, 0, [$ratings[$id]['total'] ?? 0, $vote]);
        }
        return $records;
    }

    public function legacyWallReplies(int $parentId, int $check = 0): array|int|string
    {
        if ($check === 1) return $this->wallReplyCount($parentId) > 0 ? 1 : 'none';
        return $this->wallReplies($parentId);
    }

    public function wallCommentJson(int $commentId): string
    {
        $row = $this->db->run("SELECT id, pid, text, uby, user, added, editon, editby FROM userwall WHERE id = ? AND rem = 'no'", [$commentId], 'FETCH');
        if (!is_array($row)) return '';
        $vote = (int) ($this->user['id'] ?? 0) === (int) $row['uby'] ? 'c' : $this->userWallVote($commentId);
        return self::json([$this->pack($this->formatWallRow($row), 0, 0, [$this->wallRating($commentId), $vote])]);
    }

    public function formatRow(array $row, string $postType, array|false|null $uploader): array
    {
        $userId = (int) $row['user'];
        $author = new User('i', $userId);
        $username = $author->link() . ' ' . $author->rep();
        $avatar = htmlspecialchars($author->avatar(), ENT_QUOTES, 'UTF-8');
        $text = ViewFormat::formatContent((string) $row['text']);
        $added = Time::dateTime((string) $row['added']);
        $controls = [
            $this->canManage($userId, $postType, 'edit') ? '1' : '0',
            $this->canManage($userId, $postType, 'delete') ? '1' : '0',
            $row['id'],
            $this->canStaffDelete($postType) ? '1' : '0',
        ];

        if (!empty($row['editon']) && !empty($row['editby'])) {
            $editor = new User('i', (int) $row['editby']);
            $editorName = $editor->link();
            $editorStatus = $editor->online();
            $editedAt = Time::dateTime((string) $row['editon']);
        } else {
            $editorName = $editorStatus = $editedAt = 0;
        }

        $tag = '';
        $content = self::type($postType);
        if ($content !== null && $uploader) {
            $isOwner = (int) ($uploader[$content['owner']] ?? 0) === $userId;
            if (($content['name'] === 'news' && $isOwner)
                || ($content['name'] === 'torrent' && $isOwner && ($uploader['anon'] ?? 'yes') === 'no')) {
                $tag = '<span class="badge identupd rounded-pill bg-secondary"><strong><i class="bi bi-chevron-compact-up"></i>&nbsp;UPLOADER</strong></span>&nbsp;';
            } elseif ($content['name'] === 'blog' && $isOwner) {
                $tag = '<span class="badge identupd rounded-pill bg-secondary"><strong><i class="bi bi-postage"></i>&nbsp;AUTHOR</strong></span>&nbsp;';
            }
        }
        if ($content !== null && $content['name'] === 'torrent' && $uploader && $this->hasDownloaded((int) ($uploader['id'] ?? 0), $userId)) {
            $tag .= '<span class="fg-success" title="Downloaded this torrent"><i class="bi bi-cloud-arrow-down-fill"></i></span>&nbsp;';
        }
        return [$row['id'], $row['pid'], $text, $username, $author->online(), $controls, $avatar, $tag, $added, $editorName, $editorStatus, $editedAt];
    }

    /** @var array<string,bool> */
    private array $downloadedCache = [];

    private function preloadDownloads(int $torrentId, array $userIds): void
    {
        if ($torrentId < 1 || $userIds === []) return;
        $missing = [];
        foreach (array_unique(array_map('intval', $userIds)) as $uid) {
            if ($uid > 0 && !isset($this->downloadedCache[$torrentId . ':' . $uid])) {
                $missing[] = $uid;
                $this->downloadedCache[$torrentId . ':' . $uid] = false;
            }
        }
        if ($missing === []) return;
        try {
            $ph = implode(',', array_fill(0, count($missing), '?'));
            $rows = $this->db->run(
                "SELECT DISTINCT user_id FROM torrent_downloads WHERE torrent_id = ? AND user_id IN ({$ph})",
                [$torrentId, ...$missing],
                'ALL'
            ) ?: [];
            foreach ($rows as $row) {
                $uid = (int) ($row['user_id'] ?? 0);
                if ($uid > 0) {
                    $this->downloadedCache[$torrentId . ':' . $uid] = true;
                }
            }
        } catch (\Throwable) {
        }
    }

    private function hasDownloaded(int $torrentId, int $userId): bool
    {
        if ($torrentId < 1 || $userId < 1) return false;
        $key = $torrentId . ':' . $userId;
        if (!isset($this->downloadedCache[$key])) {
            try {
                $this->downloadedCache[$key] = (int) $this->db->run('SELECT COUNT(*) FROM torrent_downloads WHERE torrent_id = ? AND user_id = ?', [$torrentId, $userId], 'COUNT') > 0;
            } catch (\Throwable) {
                $this->downloadedCache[$key] = false;
            }
        }
        return $this->downloadedCache[$key];
    }

    public function pack(array $record, mixed $replies, mixed $hasReplies, mixed $ratings): array
    {
        $ratings = empty($ratings) ? [0, 0] : $ratings;
        return [
            'id' => self::clean($record[0] ?? ''), 'pid' => self::clean($record[1] ?? ''),
            'text' => self::clean($record[2] ?? ''), 'on' => self::clean($record[8] ?? ''),
            'username' => self::clean($record[3] ?? ''), 'status' => self::clean($record[4] ?? ''),
            'control' => self::clean($record[5] ?? []), 'userimage' => self::clean($record[6] ?? ''),
            'tag' => self::clean($record[7] ?? ''), 'cvote' => self::clean($ratings[0] ?? 0),
            'ivote' => self::clean($ratings[1] ?? 0), 'reply' => empty($hasReplies) ? 0 : $replies,
            'ebyn' => self::clean($record[9] ?? ''), 'ebys' => self::clean($record[10] ?? ''), 'eon' => self::clean($record[11] ?? ''),
        ];
    }

    public function replyCount(int $parentId): int
    {
        return (int) $this->db->run("SELECT COUNT(id) FROM comments WHERE pid = ? AND rem = 'no'", [$parentId], 'COUNT');
    }

    public function replies(int $parentId, array|false|null $uploader, string $postType): array
    {
        $rows = $this->commentRepliesForParents([$parentId])[$parentId] ?? [];
        if ($rows !== []) {
            $userIds = [];
            foreach ($rows as $row) {
                $userIds[] = (int) $row['user'];
                if (!empty($row['editby'])) $userIds[] = (int) $row['editby'];
            }
            User::preload($userIds);
            $content = self::type($postType);
            if ($content !== null && $content['name'] === 'torrent' && $uploader) {
                $this->preloadDownloads((int) ($uploader['id'] ?? 0), $userIds);
            }
        }
        $ratings = $this->ratingSummary('cmt_rating', 'c_id', 'user_id', array_column($rows, 'id'));
        $records = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $vote = (int) ($this->user['id'] ?? 0) === (int) $row['user'] ? 'c' : ($ratings[$id]['vote'] ?? 0);
            $records[] = $this->pack($this->formatRow($row, $postType, $uploader), 0, 0, [$ratings[$id]['total'] ?? 0, $vote]);
        }
        return $records;
    }

    public function legacyReplies(int $parentId, array|false|null $uploader, string $postType, int $check = 0): array|int|string
    {
        if ($check === 1) return $this->replyCount($parentId) > 0 ? 1 : 'none';
        return $this->replies($parentId, $uploader, $postType);
    }

    public function posterForContent(int $contentId, string $type): array|false
    {
        $content = self::type($type);
        if ($content === null || empty($content['owner'])) return false;
        $extra = $content['name'] === 'torrent' ? ', id, anon' : '';
        $row = $this->db->run("SELECT {$content['owner']}{$extra} FROM {$content['table']} WHERE id = ?", [$contentId], 'FETCH');
        return is_array($row) ? $row : false;
    }

    public function commentType(int $commentId): array|string
    {
        $row = $this->db->run('SELECT blog, news, torrent, faq FROM comments WHERE id = ?', [$commentId], 'FETCH');
        if (!is_array($row)) return '';
        if ((int) ($row['blog'] ?? 0) > 0) return ['blog', (int) $row['blog']];
        if ((int) ($row['torrent'] ?? 0) > 0) return ['torrents', (int) $row['torrent']];
        if ((int) ($row['news'] ?? 0) > 0) return ['news', (int) $row['news']];
        if ((int) ($row['faq'] ?? 0) > 0) return ['faq', (int) $row['faq']];
        return '';
    }

    public function owner(int $id, string $table = 'comments'): int|string|false
    {
        $owners = ['comments' => 'user', 'userwall' => 'uby'];
        if (!isset($owners[$table])) return false;
        $column = $owners[$table];
        $row = $this->db->run("SELECT {$column} FROM {$table} WHERE id = ?", [$id], 'FETCH');
        return is_array($row) ? $row[$column] : false;
    }

    public function pages(string $type, int $contentId, bool $wall = false): int
    {
        if ($contentId < 1) return 0;
        if ($wall) {
            $table = 'userwall'; $column = 'user'; $limit = max(1, (int) (Config::siteConfig()['wall_lim'] ?? 7));
        } else {
            $content = self::type($type);
            if ($content === null) return 0;
            $table = 'comments'; $column = $content['column']; $limit = max(1, (int) (Config::siteConfig()['cmtlim'] ?? 5));
        }
        $total = (int) $this->db->run(
            "SELECT COUNT(*) FROM {$table} c WHERE c.{$column} = ? AND c.pid = 0 AND {$this->visibleParentClause($table, 'c')}",
            [$contentId], 'COUNT'
        );
        return (int) ceil($total / $limit);
    }

    public function singleCommentJson(int $commentId): string
    {
        $row = $this->db->run("SELECT id, pid, text, user, added, editon, editby, torrent, news, blog, faq FROM comments WHERE id = ? AND rem = 'no'", [$commentId], 'FETCH');
        if (!is_array($row) || ($type = $this->typeForRow($row)) === null) return '[]';
        $uploader = $this->posterForContent((int) $row[$type['column']], $type['name']);
        $vote = (int) ($this->user['id'] ?? 0) === (int) $row['user'] ? 'c' : $this->userRating($commentId);
        return self::json([$this->pack($this->formatRow($row, $type['name'], $uploader), 0, 0, [$this->totalRating($commentId), $vote])]);
    }

    public function viewComment(int $commentId, string $requestedType): string
    {
        $row = $this->db->run("SELECT id, torrent, news, blog FROM comments WHERE id = ? AND rem = 'no'", [$commentId], 'FETCH');
        $type = is_array($row) ? $this->typeForRow($row) : null;
        $requested = self::type($requestedType);
        return $type !== null && $requested !== null && $type['name'] === $requested['name']
            ? $this->singleCommentJson($commentId)
            : '';
    }

    private function canViewContent(string $typeName, int $contentId): bool
    {
        $actor = $this->user !== [] ? $this->user : Config::GUESTS;
        $uid = (int) ($actor['id'] ?? 0);
        if ($typeName === 'torrent') {
            if (!empty(Config::siteConfig()['MEMBERSONLY']) && $uid <= 0) {
                return false;
            }
            $row = $this->db->run('SELECT id, del FROM torrents WHERE id = ? LIMIT 1', [$contentId], 'FETCH');
            if (!is_array($row)) return false;
            return ($row['del'] ?? 'no') !== 'yes' || Permissions::can($actor, 'torrents.edit');
        }
        if ($typeName === 'blog') {
            if (!Permissions::can($actor, 'blog.view')) {
                return false;
            }
            $row = $this->db->run('SELECT id, pby, status, del FROM blog WHERE id = ? LIMIT 1', [$contentId], 'FETCH');
            if (!is_array($row) || ($row['del'] ?? 'no') === 'yes') return false;
            if (($row['status'] ?? 'publish') === 'hide') {
                return ($uid > 0 && $uid === (int) $row['pby']) || Permissions::can($actor, 'blog.edit');
            }
            return true;
        }
        if ($typeName === 'news') {
            $row = $this->db->run('SELECT id FROM news WHERE id = ? LIMIT 1', [$contentId], 'FETCH');
            return is_array($row);
        }
        if ($typeName === 'faq') {
            $row = $this->db->run(
                "SELECT p.id, p.visible, c.visible AS category_visible
                   FROM guide_pages p
                   JOIN guide_categories c ON c.id = p.category_id
                  WHERE p.id = ? AND c.guide = 'faq'
                  LIMIT 1",
                [$contentId],
                'FETCH'
            );
            if (!is_array($row)) return false;
            return (($row['visible'] ?? 'no') === 'yes' && ($row['category_visible'] ?? 'no') === 'yes')
                || Permissions::can($actor, 'staff.faq.manage');
        }
        return false;
    }

    public function blogCommentsAllowed(int $blogId): bool
    {
        $row = $this->db->run('SELECT comments, status, del FROM blog WHERE id = ?', [$blogId], 'FETCH');
        return is_array($row) && ($row['comments'] ?? 'no') !== 'no' && ($row['del'] ?? 'yes') !== 'yes' && ($row['status'] ?? 'publish') === 'publish';
    }

    private function create(array $post): string
    {
        $userId = (int) ($this->user['id'] ?? 0);
        $content = self::type((string) ($post['ct'] ?? ''));
        $contentId = filter_var($post['cti'] ?? null, FILTER_VALIDATE_INT);
        $text = trim(is_string($post['c'] ?? null) ? $post['c'] : '');
        $parentId = filter_var($post['pi'] ?? 0, FILTER_VALIDATE_INT);
        if ($userId < 1 || $content === null || $contentId === false || $contentId < 1 || $parentId === false || $parentId < 0) return '[]';
        if (mb_strlen($text) < 2 || mb_strlen($text) > 250) return '[]';
        if (!$this->canViewContent($content['name'], $contentId)) return '[]';
        if ($content['name'] === 'blog' && !$this->blogCommentsAllowed($contentId)) return '[]';
        if ($parentId > 0 && !is_array($this->db->run("SELECT id FROM comments WHERE id = ? AND {$content['column']} = ? AND rem = 'no'", [$parentId, $contentId], 'FETCH'))) return '[]';
        $id = (int) $this->db->run("INSERT INTO comments (user, {$content['column']}, added, text, pid) VALUES (?, ?, ?, ?, ?)", [$userId, $contentId, Time::datetimeNow(), $text, $parentId], 'ID');
        try {
            UserStats::increment($userId, 'comments');
        } catch (\Throwable $e) {
            (new Log())->error('reputation', 'Comment tracking failed', ['id' => $id, 'error' => $e->getMessage()]);
        }
        if ($content['name'] === 'faq') {
            \JH\Page\SitePages::invalidateFaqCache();
        }
        try {
            $notifUrl = match ($content['name']) {
                'faq'     => "/faq/show/{$contentId}/#cmt_{$id}",
                'blog'    => "/blog/{$contentId}/#cmt_{$id}",
                default   => "/home/#cmt_{$id}",
            };
            if ($content['name'] === 'torrent') {
                $tRow = $this->db->run('SELECT name FROM torrents WHERE id = ? LIMIT 1', [$contentId], 'FETCH');
                if (is_array($tRow) && !empty($tRow['name'])) {
                    $notifUrl = '/' . \JH\Misc\Misc::titleUrl((string) $tRow['name']) . "-t{$contentId}.html#cmt_{$id}";
                }
            } elseif ($content['name'] === 'blog') {
                $bRow = $this->db->run('SELECT title FROM blog WHERE id = ? LIMIT 1', [$contentId], 'FETCH');
                if (is_array($bRow) && !empty($bRow['title'])) {
                    $notifUrl = '/blog/' . \JH\Misc\Misc::titleUrl((string) $bRow['title']) . "-b{$contentId}.html#cmt_{$id}";
                }
            }
            $notif = new \JH\User\NotificationService($this->db);
            $actorName = (string) ($this->user['username'] ?? 'Someone');
            if ($parentId > 0) {
                $parentRow = $this->db->run('SELECT user FROM comments WHERE id = ? LIMIT 1', [$parentId], 'FETCH');
                $parentOwner = is_array($parentRow) ? (int) ($parentRow['user'] ?? 0) : 0;
                if ($parentOwner > 0 && $parentOwner !== $userId) {
                    $notif->notify(
                        $parentOwner,
                        'comment_reply',
                        "{$actorName} replied to your comment",
                        mb_substr($text, 0, 180),
                        $notifUrl
                    );
                }
            }
            $notif->notifyMentions($text, $userId, $actorName, 'in a comment', $notifUrl);
        } catch (\Throwable) {
        }
        return $this->singleCommentJson($id);
    }

    private function edit(array $post): string
    {
        $id = filter_var($post['ci'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) return '';
        $row = $this->db->run("SELECT id, user, text, torrent, news, blog, faq FROM comments WHERE id = ? AND rem = 'no'", [$id], 'FETCH');
        if (!is_array($row) || ($content = $this->typeForRow($row)) === null || !$this->canManage((int) $row['user'], $content['name'], 'edit')) return '';
        if ((string) ($post['v'] ?? '0') === '1') return self::json(['id' => self::clean($id), 'content' => self::clean($row['text'])]);

        $text = is_string($post['c'] ?? null) ? $post['c'] : '';
        $userId = (int) ($this->user['id'] ?? 0);
        $this->db->run('UPDATE comments SET text = ?, editon = ?, editby = ? WHERE id = ?', [$text, Time::datetimeNow(), $userId, $id]);
        if (function_exists('write_log')) \write_log((string) ($this->user['username'] ?? '') . " has edited comment: ID:{$id}");
        $updated = $this->db->run('SELECT text, editon FROM comments WHERE id = ?', [$id], 'FETCH');
        if (!is_array($updated)) return '';
        $editor = new User('i', $userId);
        $editorName = htmlspecialchars($editor->name(), ENT_QUOTES, 'UTF-8');
        return self::json([
            'id' => self::clean($id),
            'content' => self::clean(ViewFormat::formatContent((string) $updated['text'])),
            'ebyn' => self::clean($editor->name(true)),
            'ebys' => self::clean($editor->online(true)),
            'ebyp' => self::clean('/user/' . $editorName . '/'),
            'eon' => self::clean(Time::dateTime((string) $updated['editon'])),
        ]);
    }

    private function delete(array $post): string
    {
        $id = filter_var($post['ci'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) return self::json(['status' => '0', 'response' => 'request failed']);
        $row = $this->db->run("SELECT id, pid, user, torrent, news, blog, faq FROM comments WHERE id = ? AND rem = 'no'", [$id], 'FETCH');
        if (!is_array($row) || ($content = $this->typeForRow($row)) === null || !$this->canManage((int) $row['user'], $content['name'], 'delete')) {
            return self::json(['status' => '0', 'response' => 'request failed']);
        }
        $reason = trim(is_string($post['c'] ?? null) ? $post['c'] : '');
        $reason = $reason === '' ? 'NO REASON STATED' : mb_substr($reason, 0, 120);
        $now = Time::datetimeNow();
        $this->db->run('UPDATE comments SET rem = ?, remby = ?, remon = ?, rem_reason = ? WHERE id = ?', ['yes', (int) $this->user['id'], $now, $reason, $id]);
        $parentId = (int) ($row['pid'] ?? 0);
        $deleteReplies = ((string) ($post['dr'] ?? '0') === '1');
        $deletedReplyUsers = [];
        if ($parentId === 0 && $deleteReplies && $this->canStaffDelete($content['name'])) {
            $replyRows = $this->db->run("SELECT id, user FROM comments WHERE pid = ? AND rem = 'no'", [$id], 'ALL') ?: [];
            if ($replyRows !== []) {
                $this->db->run(
                    "UPDATE comments SET rem = ?, remby = ?, remon = ?, rem_reason = ? WHERE pid = ? AND rem = 'no'",
                    ['yes', (int) $this->user['id'], $now, $reason, $id]
                );
                foreach ($replyRows as $replyRow) {
                    $deletedReplyUsers[] = (int) ($replyRow['user'] ?? 0);
                }
            }
        }
        if ($content['name'] === 'faq') {
            \JH\Page\SitePages::invalidateFaqCache();
        }
        try {
            UserStats::increment((int) $row['user'], 'comments', -1);
            foreach ($deletedReplyUsers as $replyUserId) {
                if ($replyUserId > 0) {
                    UserStats::increment($replyUserId, 'comments', -1);
                }
            }
        } catch (\Throwable $e) {
            (new Log())->error('reputation', 'Comment revoke failed', ['id' => $id, 'error' => $e->getMessage()]);
        }
        $hasReplies = $parentId === 0 && $this->replyCount($id) > 0;
        $parentRemoved = $parentId > 0 && $this->isEmptyDeletedParent('comments', $parentId);
        $payload = [
            'status' => '1',
            'response' => 'request completed',
            'has_replies' => $hasReplies,
            'parent_id' => $parentId,
            'parent_removed' => $parentRemoved,
        ];
        if ($hasReplies && $this->canStaffDelete($content['name'])) {
            $payload['can_restore'] = true;
            $payload['rem_reason'] = $reason;
            $payload['remby'] = self::clean((string) ($this->user['username'] ?? 'Staff'));
            $payload['remon'] = self::clean(Time::dateTime($now));
        }
        return self::json($payload);
    }

    private function restore(array $post): string
    {
        $id = filter_var($post['ci'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            return self::json(['status' => '0', 'response' => 'request failed']);
        }
        $row = $this->db->run("SELECT id, pid, user, torrent, news, blog, faq FROM comments WHERE id = ? AND rem = 'yes'", [$id], 'FETCH');
        if (!is_array($row) || ($content = $this->typeForRow($row)) === null || !$this->canStaffDelete($content['name'])) {
            return self::json(['status' => '0', 'response' => 'Permission denied']);
        }
        $restored = $this->db->run(
            "UPDATE comments SET rem = 'no', remby = DEFAULT, remon = DEFAULT, rem_reason = DEFAULT WHERE id = ? AND rem = 'yes'",
            [$id],
            'STATUS'
        );
        if (!$restored) {
            return self::json(['status' => '0', 'response' => 'Comment not found or already restored']);
        }
        if ($content['name'] === 'faq') {
            \JH\Page\SitePages::invalidateFaqCache();
        }
        try {
            UserStats::increment((int) $row['user'], 'comments', 1);
        } catch (\Throwable $e) {
            (new Log())->error('reputation', 'Comment restore stat failed', ['id' => $id, 'error' => $e->getMessage()]);
        }
        $fresh = $this->db->run(
            "SELECT id, pid, text, user, added, editon, editby, torrent, news, blog, faq FROM comments WHERE id = ? AND rem = 'no'",
            [$id],
            'FETCH'
        );
        if (!is_array($fresh)) {
            return self::json(['status' => '0', 'response' => 'request failed']);
        }
        $uploader = $this->posterForContent((int) $fresh[$content['column']], $content['name']);
        $vote = (int) ($this->user['id'] ?? 0) === (int) $fresh['user'] ? 'c' : $this->userRating($id);
        $packed = $this->pack($this->formatRow($fresh, $content['name'], $uploader), 0, 0, [$this->totalRating($id), $vote]);
        return self::json(['status' => '1', 'response' => 'request completed', 'comment' => $packed]);
    }

    private function canStaffDelete(string $type): bool
    {
        if ((int) ($this->user['id'] ?? 0) < 1) return false;
        $content = self::type($type);
        if ($content === null) return false;
        $permission = $content['delete'] ?? '';
        return $permission !== '' && permission($permission);
    }

    private function visibleParentClause(string $table, string $alias = 'c'): string
    {
        return "({$alias}.rem = 'no' OR EXISTS (SELECT 1 FROM {$table} r WHERE r.pid = {$alias}.id AND r.rem = 'no'))";
    }

    private function isEmptyDeletedParent(string $table, int $parentId): bool
    {
        $parent = $this->db->run("SELECT rem FROM {$table} WHERE id = ? LIMIT 1", [$parentId], 'FETCH');
        if (!is_array($parent) || ($parent['rem'] ?? 'no') !== 'yes') {
            return false;
        }
        $remaining = $table === 'userwall' ? $this->wallReplyCount($parentId) : $this->replyCount($parentId);
        return $remaining === 0;
    }

    private function packDeletedParent(array $row, array $children, bool $canRestore = false): array
    {
        $packed = [
            'id' => self::clean($row['id'] ?? ''),
            'pid' => 0,
            'deleted' => true,
            'text' => '',
            'on' => self::clean(Time::dateTime((string) ($row['added'] ?? ''))),
            'username' => '',
            'status' => '',
            'control' => ['0', '0', self::clean($row['id'] ?? '')],
            'userimage' => '',
            'tag' => '',
            'cvote' => 0,
            'ivote' => 'c',
            'reply' => $children === [] ? 0 : $children,
            'ebyn' => 0,
            'ebys' => 0,
            'eon' => 0,
        ];
        if ($canRestore) {
            $remById = (int) ($row['remby'] ?? 0);
            $remByName = '';
            if ($remById > 0) {
                $remByName = (new User('i', $remById))->name();
            }
            $packed['can_restore'] = true;
            $packed['rem_reason'] = self::clean((string) ($row['rem_reason'] ?? ''));
            $packed['remby'] = self::clean($remByName);
            $packed['remon'] = !empty($row['remon']) ? self::clean(Time::dateTime((string) $row['remon'])) : '';
        }
        return $packed;
    }

    private function canManage(int $ownerId, string $type, string $action): bool
    {
        $userId = (int) ($this->user['id'] ?? 0);
        if ($userId < 1) return false;
        if ($userId === $ownerId) return true;
        $content = self::type($type);
        if ($content === null) return false;
        $permission = $content[$action] ?? '';
        return $permission !== '' && (permission($permission));
    }

    private function typeForRow(array $row): ?array
    {
        foreach (self::TYPES as $type) if ((int) ($row[$type['column']] ?? 0) > 0) return $type;
        return null;
    }

    private static function type(string $type): ?array
    {
        if (isset(self::TYPES[$type])) return self::TYPES[$type];
        foreach (self::TYPES as $content) {
            if ($content['name'] === $type || ($type === 'torrents' && $content['name'] === 'torrent')) return $content;
        }
        return null;
    }

    private static function clean(mixed $value): mixed
    {
        return function_exists('utf8_str') ? \utf8_str($value) : $value;
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'null';
    }
}
