<?php
declare(strict_types=1);

namespace JH\Security;

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Chat\Chat;
use JH\Push\PushQueue;
use JH\User\AccountControl;

/**
 * Manages member API key requests, staff review/approval/rejection, encrypted token storage,
 * and read-only JSON API bearer authentication.
 */
final class ApiKeyService
{
    public const array ALLOWED_SCOPES = ['search', 'torrents', 'bookmarks', 'blogs', 'community', 'faq'];

    /**
     * Returns API key scopes corresponding to currently enabled modules.
     *
     * @param array<string, mixed>|null $cfg
     * @return list<string>
     */
    public static function enabledScopes(?array $cfg = null): array
    {
        $cfg ??= Config::siteConfig();
        $torrents = (bool) ($cfg['torrents_enabled'] ?? true);
        $search = (bool) ($cfg['search_enabled'] ?? true);
        $blog = (bool) ($cfg['blog_enabled'] ?? true);
        $community = (bool) ($cfg['community_enabled'] ?? true)
            && (array_key_exists('FORUMS', $cfg) ? (bool) $cfg['FORUMS'] : true);

        $scopes = [];
        if ($torrents && $search) {
            $scopes[] = 'search';
        }
        if ($torrents) {
            $scopes[] = 'torrents';
            $scopes[] = 'bookmarks';
        }
        if ($blog) {
            $scopes[] = 'blogs';
        }
        if ($community) {
            $scopes[] = 'community';
        }
        $scopes[] = 'faq';

        return $scopes;
    }

    public function __construct(private Dbexec $db = new Dbexec(true))
    {
    }

    /**
     * @param list<string> $scopes
     */
    public function submitRequest(int $userId, string $appName, string $reason, array $scopes = self::ALLOWED_SCOPES): int
    {
        $appName = trim($appName);
        $reason = trim($reason);
        if ($userId <= 0 || mb_strlen($appName) < 2 || mb_strlen($appName) > 100 || mb_strlen($reason) < 10) {
            throw new \InvalidArgumentException('settings.api.invalid_request');
        }

        $allowed = self::enabledScopes();
        $cleanScopes = array_values(array_intersect($allowed, array_map('trim', $scopes)));
        if ($cleanScopes === []) {
            $cleanScopes = $allowed;
        }

        $pendingCount = (int) $this->db->run(
            "SELECT COUNT(*) FROM api_key_requests WHERE user_id = ? AND status = 'pending'",
            [$userId],
            'COUNT'
        );
        if ($pendingCount >= 3) {
            throw new \InvalidArgumentException('settings.api.too_many_pending');
        }

        return (int) $this->db->run(
            "INSERT INTO api_key_requests (user_id, app_name, reason, scopes, status, created_at)
             VALUES (?, ?, ?, ?, 'pending', NOW())",
            [$userId, $appName, $reason, implode(',', $cleanScopes)],
            'ID'
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRequestsForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        return $this->db->run(
            'SELECT r.*, ru.username AS reviewer_name
               FROM api_key_requests r
               LEFT JOIN users ru ON ru.id = r.reviewed_by
              WHERE r.user_id = ?
              ORDER BY r.created_at DESC, r.id DESC',
            [$userId],
            'ALL'
        ) ?: [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listKeysForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $rows = $this->db->run(
            'SELECT id, request_id, label, key_prefix, encrypted_secret, scopes, active, request_count, last_used_at, last_used_ip, created_at, revoked_at
               FROM api_keys
              WHERE user_id = ?
              ORDER BY active DESC, created_at DESC, id DESC',
            [$userId],
            'ALL'
        ) ?: [];

        foreach ($rows as &$row) {
            $raw = '';
            $enc = (string) ($row['encrypted_secret'] ?? '');
            if ($enc !== '' && (int) ($row['active'] ?? 0) === 1) {
                try {
                    $raw = SecretBox::decrypt($enc);
                } catch (\Throwable) {
                    $raw = '';
                }
            }
            $row['token_value'] = $raw;
            unset($row['encrypted_secret']);
        }
        unset($row);

        return $rows;
    }

    /**
     * Returns all historical API key requests (pending, approved, rejected, revoked).
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, counts: array<string, int>}
     */
    public function listAllRequests(?string $status = null, string $q = '', int $page = 1, int $perPage = 25): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($status !== null && \in_array($status, ['pending', 'approved', 'rejected', 'revoked'], true)) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        if ($q !== '') {
            $like = '%' . strtr($q, ['=' => '==', '%' => '=%', '_' => '=_']) . '%';
            $where[] = '(u.username LIKE ? ESCAPE "=" OR r.app_name LIKE ? ESCAPE "=" OR r.reason LIKE ? ESCAPE "=")';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $whereSql = implode(' AND ', $where);
        $total = (int) $this->db->run(
            "SELECT COUNT(*) FROM api_key_requests r LEFT JOIN users u ON u.id = r.user_id WHERE {$whereSql}",
            $params,
            'COUNT'
        );
        $perPage = max(1, min(100, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * $perPage;

        $rows = $this->db->run(
            "SELECT r.*, u.username, ru.username AS reviewer_name,
                    k.id AS key_id, k.key_prefix, k.active AS key_active, k.request_count, k.last_used_at
               FROM api_key_requests r
               LEFT JOIN users u ON u.id = r.user_id
               LEFT JOIN users ru ON ru.id = r.reviewed_by
               LEFT JOIN api_keys k ON k.request_id = r.id
              WHERE {$whereSql}
              ORDER BY FIELD(r.status, 'pending', 'approved', 'rejected', 'revoked'), r.created_at DESC, r.id DESC
              LIMIT {$perPage} OFFSET {$offset}",
            $params,
            'ALL'
        ) ?: [];

        $countRows = $this->db->run(
            'SELECT status, COUNT(*) AS cnt FROM api_key_requests GROUP BY status',
            null,
            'ALL'
        ) ?: [];
        $counts = ['all' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0, 'revoked' => 0];
        foreach ($countRows as $cr) {
            $st = (string) ($cr['status'] ?? '');
            $c = (int) ($cr['cnt'] ?? 0);
            if (isset($counts[$st])) {
                $counts[$st] = $c;
            }
            $counts['all'] += $c;
        }

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'counts' => $counts];
    }

    /**
     * @return array{key_id: int, prefix: string}
     */
    public function approveRequest(int $requestId, int $staffId, string $note = ''): array
    {
        if ($requestId <= 0 || $staffId <= 0) {
            throw new \InvalidArgumentException('Invalid request or staff user.');
        }

        if (!$this->db->begin()) {
            throw new \RuntimeException('Could not start API approval transaction.');
        }
        try {
            $req = $this->db->run('SELECT id, user_id, app_name, scopes, status FROM api_key_requests WHERE id = ? FOR UPDATE', [$requestId], 'FETCH');
            if (!\is_array($req) || ($req['status'] ?? '') !== 'pending') {
                throw new \InvalidArgumentException('Only pending API key requests can be approved.');
            }

            $rawKey = 'jh_' . bin2hex(random_bytes(24));
            $prefix = substr($rawKey, 0, 11);
            $hash = hash('sha256', $rawKey);
            $encrypted = SecretBox::encrypt($rawKey);
            $cleanNote = mb_substr(trim($note), 0, 500);

            $this->db->run(
                "UPDATE api_key_requests
                    SET status = 'approved', reviewed_by = ?, review_note = ?, reviewed_at = NOW()
                  WHERE id = ?",
                [$staffId, $cleanNote !== '' ? $cleanNote : null, $requestId],
                'STATUS'
            );

            $keyId = (int) $this->db->run(
                'INSERT INTO api_keys (user_id, request_id, label, key_prefix, key_hash, encrypted_secret, scopes, active, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 1, NOW())',
                [(int) $req['user_id'], $requestId, (string) $req['app_name'], $prefix, $hash, $encrypted, (string) $req['scopes']],
                'ID'
            );

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $uid = (int) $req['user_id'];
        try {
            Chat::sendPMWithId(0, $uid, "Your API key request for \"{$req['app_name']}\" has been approved. View and copy your token in Account Settings -> Security.");
            PushQueue::sendToUser($uid, 'API Key Approved', (string) $req['app_name'], '/accountsettings/#security', 'api-approved-' . $requestId);
        } catch (\Throwable) {
        }

        return ['key_id' => $keyId, 'prefix' => $prefix];
    }

    public function rejectRequest(int $requestId, int $staffId, string $note = ''): bool
    {
        if ($requestId <= 0 || $staffId <= 0) {
            return false;
        }
        $req = $this->db->run('SELECT id, user_id, app_name, status FROM api_key_requests WHERE id = ? LIMIT 1', [$requestId], 'FETCH');
        if (!\is_array($req) || ($req['status'] ?? '') !== 'pending') {
            return false;
        }

        $cleanNote = mb_substr(trim($note), 0, 500);
        $ok = (bool) $this->db->run(
            "UPDATE api_key_requests
                SET status = 'rejected', reviewed_by = ?, review_note = ?, reviewed_at = NOW()
              WHERE id = ? AND status = 'pending'",
            [$staffId, $cleanNote !== '' ? $cleanNote : null, $requestId],
            'STATUS'
        );

        if ($ok) {
            $uid = (int) $req['user_id'];
            try {
                $reason = $cleanNote !== '' ? " Note: {$cleanNote}" : '';
                Chat::sendPMWithId(0, $uid, "Your API key request for \"{$req['app_name']}\" was rejected.{$reason}");
                PushQueue::sendToUser($uid, 'API Key Request Rejected', (string) $req['app_name'], '/accountsettings/#security', 'api-rejected-' . $requestId);
            } catch (\Throwable) {
            }
        }
        return $ok;
    }

    public function revokeKey(int $keyId, int $actorId, bool $isStaff, string $note = ''): bool
    {
        if ($keyId <= 0 || $actorId <= 0) {
            return false;
        }
        $row = $this->db->run('SELECT id, user_id, request_id, active FROM api_keys WHERE id = ? LIMIT 1', [$keyId], 'FETCH');
        if (!\is_array($row) || (!$isStaff && (int) $row['user_id'] !== $actorId)) {
            return false;
        }

        $this->db->run(
            'UPDATE api_keys SET active = 0, encrypted_secret = NULL, revoked_at = NOW() WHERE id = ?',
            [$keyId],
            'STATUS'
        );
        if (!empty($row['request_id'])) {
            $cleanNote = mb_substr(trim($note), 0, 500);
            $this->db->run(
                "UPDATE api_key_requests
                    SET status = 'revoked', reviewed_by = COALESCE(reviewed_by, ?), review_note = COALESCE(NULLIF(?, ''), review_note), reviewed_at = COALESCE(reviewed_at, NOW())
                  WHERE id = ?",
                [$actorId, $cleanNote, (int) $row['request_id']],
                'STATUS'
            );
        }
        return true;
    }

    /**
     * Authenticate a raw API key for a required scope.
     *
     * @return array{key_id: int, user_id: int, username: string, class: int, forumbanned: string, scopes: list<string>}|null
     */
    public function authenticate(string $rawKey, string $requiredScope, string $ip): ?array
    {
        $rawKey = trim($rawKey);
        if (!str_starts_with($rawKey, 'jh_') || \strlen($rawKey) < 20) {
            return null;
        }
        $hash = hash('sha256', $rawKey);
        $row = $this->db->run(
            "SELECT k.id AS key_id, k.user_id, k.scopes, u.username, u.class, u.forumbanned, u.enabled, u.status, u.deleted, u.banned, u.ban_until
               FROM api_keys k
               JOIN users u ON u.id = k.user_id
              WHERE k.key_hash = ? AND k.active = 1
              LIMIT 1",
            [$hash],
            'FETCH'
        );
        if (!\is_array($row)) {
            return null;
        }
        if (($row['enabled'] ?? 'no') !== 'yes' || ($row['status'] ?? '') !== 'confirmed'
            || (int) ($row['deleted'] ?? 0) === 1 || AccountControl::banActive($row)) {
            return null;
        }
        $scopes = array_values(array_filter(array_map('trim', explode(',', (string) ($row['scopes'] ?? '')))));
        if ($requiredScope !== '' && !\in_array($requiredScope, $scopes, true)) {
            return null;
        }

        try {
            $this->db->run(
                'UPDATE api_keys SET last_used_at = NOW(), last_used_ip = ?, request_count = request_count + 1 WHERE id = ?',
                [mb_substr($ip, 0, 45), (int) $row['key_id']],
                'STATUS'
            );
        } catch (\Throwable) {
        }

        return [
            'key_id'      => (int) $row['key_id'],
            'user_id'     => (int) $row['user_id'],
            'username'    => (string) $row['username'],
            'class'       => (int) ($row['class'] ?? 0),
            'forumbanned' => (string) ($row['forumbanned'] ?? 'no'),
            'scopes'      => $scopes,
        ];
    }
}
