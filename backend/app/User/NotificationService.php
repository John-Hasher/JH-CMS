<?php
declare(strict_types=1);

namespace JH\User;

use JH\DB\Dbexec;
use JH\Init\Init;
use JH\Push\PushQueue;
use JH\Push\PushService;

/**
 * In-site notification center with Redis-cached unread counts and optional Web Push dispatch.
 */
final class NotificationService
{
    private const int UNREAD_TTL = 60;
    private const int PREFS_TTL = 3600;
    private static bool $prefsSchemaChecked = false;

    /** @var array<string, string> */
    public const array PREF_TYPES = [
        'message'         => 'Private messages',
        'comment_reply'   => 'Comment replies',
        'mention'         => '@Mentions',
        'bookmark_update' => 'Bookmarked torrent updates',
        'follow'          => 'New followers',
        'follow_torrent'  => 'Uploads from followed users',
        'follow_blog'     => 'Blog posts from followed users',
        'mod_report'      => 'Moderation reports',
    ];

    public function __construct(private Dbexec $db = new Dbexec(true))
    {
    }

    public static function unreadCacheKey(int $userId): string
    {
        return 'notif_unread_' . $userId;
    }

    public static function recentCacheKey(int $userId): string
    {
        return 'notif_recent_' . $userId;
    }

    public static function prefsCacheKey(int $userId): string
    {
        return 'notif_prefs_' . $userId;
    }

    /**
     * @return array{toasts: bool, types: array<string, array{in_site: bool, push: bool}>}
     */
    public static function defaultPreferences(): array
    {
        $types = [];
        foreach (array_keys(self::PREF_TYPES) as $key) {
            $types[$key] = ['in_site' => true, 'push' => true];
        }
        return ['toasts' => true, 'types' => $types];
    }

    /**
     * @param array<string, mixed>|null $raw
     * @return array{toasts: bool, types: array<string, array{in_site: bool, push: bool}>}
     */
    public static function normalizePreferences(?array $raw): array
    {
        $defaults = self::defaultPreferences();
        if (!\is_array($raw)) {
            return $defaults;
        }
        if (array_key_exists('toasts', $raw)) {
            $defaults['toasts'] = (bool) $raw['toasts'];
        }
        $rawTypes = \is_array($raw['types'] ?? null) ? $raw['types'] : [];
        foreach (array_keys(self::PREF_TYPES) as $key) {
            if (\is_array($rawTypes[$key] ?? null)) {
                $defaults['types'][$key]['in_site'] = (bool) ($rawTypes[$key]['in_site'] ?? true);
                $defaults['types'][$key]['push'] = (bool) ($rawTypes[$key]['push'] ?? true);
            }
        }
        return $defaults;
    }

    private function ensurePrefsSchema(): void
    {
        if (self::$prefsSchemaChecked) {
            return;
        }
        try {
            $this->db->run(
                'CREATE TABLE IF NOT EXISTS `user_notification_prefs` (
                    `user_id` INT UNSIGNED NOT NULL PRIMARY KEY,
                    `prefs` TEXT NOT NULL,
                    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (\Throwable) {
        }
        self::$prefsSchemaChecked = true;
    }

    /**
     * @return array{toasts: bool, types: array<string, array{in_site: bool, push: bool}>}
     */
    public function getPreferences(int $userId): array
    {
        if ($userId < 1) {
            return self::defaultPreferences();
        }
        $key = self::prefsCacheKey($userId);
        try {
            $cached = Init::cache()->get($key);
            if (\is_array($cached) && isset($cached['types'])) {
                return self::normalizePreferences($cached);
            }
        } catch (\Throwable) {
        }

        $this->ensurePrefsSchema();
        try {
            $row = $this->db->run(
                'SELECT prefs FROM user_notification_prefs WHERE user_id = ? LIMIT 1',
                [$userId],
                'FETCH'
            );
            $decoded = (\is_array($row) && \is_string($row['prefs'] ?? null))
                ? json_decode($row['prefs'], true)
                : null;
            $prefs = self::normalizePreferences(\is_array($decoded) ? $decoded : null);
        } catch (\Throwable) {
            $prefs = self::defaultPreferences();
        }

        try {
            Init::cache()->set($key, $prefs, self::PREFS_TTL);
        } catch (\Throwable) {
        }
        return $prefs;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{toasts: bool, types: array<string, array{in_site: bool, push: bool}>}
     */
    public function savePreferences(int $userId, array $input): array
    {
        if ($userId < 1) {
            return self::defaultPreferences();
        }
        $this->ensurePrefsSchema();
        $inSiteInput = \is_array($input['notif_in_site'] ?? null) ? $input['notif_in_site'] : [];
        $pushInput = \is_array($input['notif_push'] ?? null) ? $input['notif_push'] : [];
        $types = [];
        foreach (array_keys(self::PREF_TYPES) as $key) {
            $types[$key] = [
                'in_site' => !empty($inSiteInput[$key]),
                'push'    => !empty($pushInput[$key]),
            ];
        }
        $prefs = [
            'toasts' => !empty($input['notif_toasts']),
            'types'  => $types,
        ];
        $json = json_encode($prefs, JSON_UNESCAPED_SLASHES) ?: '{}';
        $this->db->run(
            'INSERT INTO user_notification_prefs (user_id, prefs, updated_at)
             VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE prefs = VALUES(prefs), updated_at = NOW()',
            [$userId, $json]
        );
        try {
            Init::cache()->reset(self::prefsCacheKey($userId));
        } catch (\Throwable) {
        }
        return $prefs;
    }

    /**
     * @return list<array{id: int, type: string, title: string, body: string, url: string, age: int}>
     */
    public function recentUnread(int $userId, int $limit = 3): array
    {
        if ($userId < 1) {
            return [];
        }
        $limit = max(1, min(10, $limit));
        $cacheKey = self::recentCacheKey($userId) . '_' . $limit;
        try {
            $cached = Init::cache()->get($cacheKey);
            if (\is_array($cached)) {
                $now = time();
                foreach ($cached as &$item) {
                    if (isset($item['created_ts'])) {
                        $item['age'] = max(0, $now - (int) $item['created_ts']);
                        unset($item['created_ts']);
                    }
                }
                unset($item);
                return $cached;
            }
        } catch (\Throwable) {
        }
        try {
            $rows = $this->db->run(
                "SELECT id, type, title, body, url, GREATEST(0, TIMESTAMPDIFF(SECOND, created_at, NOW())) AS age
                   FROM notifications
                  WHERE user_id = ? AND is_read = 0
                  ORDER BY id DESC
                  LIMIT {$limit}",
                [$userId],
                'ALL'
            ) ?: [];
            $out = [];
            $toCache = [];
            $now = time();
            foreach ($rows as $row) {
                $url = (string) ($row['url'] ?? '/');
                if ($url === '' || !str_starts_with($url, '/') || str_starts_with($url, '//')) {
                    $url = '/';
                }
                $age = max(0, (int) ($row['age'] ?? 0));
                $entry = [
                    'id'    => (int) ($row['id'] ?? 0),
                    'type'  => (string) ($row['type'] ?? 'general'),
                    'title' => (string) ($row['title'] ?? ''),
                    'body'  => (string) ($row['body'] ?? ''),
                    'url'   => $url,
                    'age'   => $age,
                ];
                $out[] = $entry;
                $entry['created_ts'] = $now - $age;
                $toCache[] = $entry;
            }
            try {
                Init::cache()->set($cacheKey, $toCache, 30);
            } catch (\Throwable) {
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    public function markReadByUrl(int $userId, string $type, string $url): int
    {
        if ($userId < 1 || $url === '') {
            return 0;
        }
        try {
            $stmt = $this->db->run(
                'UPDATE notifications SET is_read = 1 WHERE user_id = ? AND type = ? AND url = ? AND is_read = 0',
                [$userId, $type, $url]
            );
            $affected = $stmt instanceof \PDOStatement ? $stmt->rowCount() : 0;
            $this->clearUnreadCache($userId);
            return $affected;
        } catch (\Throwable) {
            return 0;
        }
    }

    public function notify(
        int $userId,
        string $type,
        string $title,
        string $body = '',
        string $url = '/',
        bool $push = true
    ): int
    {
        if ($userId < 1) {
            return 0;
        }
        $type = mb_substr(trim($type) ?: 'general', 0, 40);
        $title = mb_substr(trim($title), 0, 160);
        $body = mb_substr(trim($body), 0, 400);
        $url = mb_substr(trim($url) ?: '/', 0, 255);
        if ($url !== '' && !str_starts_with($url, '/')) {
            $url = '/';
        }
        if ($title === '') {
            return 0;
        }

        if (isset(self::PREF_TYPES[$type])) {
            $prefs = $this->getPreferences($userId);
            $typePref = $prefs['types'][$type] ?? ['in_site' => true, 'push' => true];
            if (empty($typePref['in_site'])) {
                return 0;
            }
            if (empty($typePref['push'])) {
                $push = false;
            }
        }

        try {
            $id = (int) $this->db->run(
                'INSERT INTO notifications (user_id, type, title, body, url, is_read, created_at)
                 VALUES (?, ?, ?, ?, ?, 0, NOW())',
                [$userId, $type, $title, $body, $url],
                'ID'
            );
            $this->clearUnreadCache($userId);

            if ($push && PushService::isEnabled()) {
                try {
                    PushQueue::sendToUser($userId, $title, $body, $url, $type . '-' . $id);
                } catch (\Throwable) {
                }
            }
            return $id;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Extract up to 5 unique @username mentions and notify matching users (excluding the actor).
     */
    public function notifyMentions(string $text, int $actorId, string $actorName, string $contextLabel, string $url): int
    {
        if (!str_contains($text, '@')) {
            return 0;
        }
        if (!preg_match_all('/(?<![A-Za-z0-9._-])@([A-Za-z0-9_.-]{2,32})/', $text, $matches)) {
            return 0;
        }
        $names = array_slice(array_values(array_unique(array_map('strtolower', $matches[1]))), 0, 5);
        if ($names === []) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, \count($names), '?'));
        try {
            $rows = $this->db->run(
                "SELECT id, username FROM users WHERE LOWER(username) IN ({$placeholders}) AND deleted = 0 AND banned = 0",
                $names,
                'ALL'
            ) ?: [];
        } catch (\Throwable) {
            return 0;
        }

        $sent = 0;
        $snippet = mb_substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 180);
        foreach ($rows as $row) {
            $uid = (int) ($row['id'] ?? 0);
            if ($uid < 1 || $uid === $actorId) {
                continue;
            }
            $id = $this->notify(
                $uid,
                'mention',
                "{$actorName} mentioned you {$contextLabel}",
                $snippet,
                $url
            );
            if ($id > 0) {
                $sent++;
            }
        }
        return $sent;
    }

    public function unreadCount(int $userId): int
    {
        if ($userId < 1) {
            return 0;
        }
        try {
            $cache = Init::cache();
            $cached = $cache->get(self::unreadCacheKey($userId));
            if (\is_int($cached) || (\is_string($cached) && ctype_digit($cached))) {
                return (int) $cached;
            }
        } catch (\Throwable) {
            $cache = null;
        }

        try {
            $count = (int) $this->db->run(
                'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0',
                [$userId],
                'COUNT'
            );
            if ($cache !== null) {
                try {
                    $cache->set(self::unreadCacheKey($userId), $count, self::UNREAD_TTL);
                } catch (\Throwable) {
                }
            }
            return $count;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForUser(int $userId, bool $unreadOnly = false, int $limit = 40, int $offset = 0): array
    {
        if ($userId < 1) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $where = $unreadOnly ? 'user_id = ? AND is_read = 0' : 'user_id = ?';

        try {
            return $this->db->run(
                "SELECT id, type, title, body, url, is_read, created_at
                   FROM notifications
                  WHERE {$where}
                  ORDER BY id DESC
                  LIMIT {$limit} OFFSET {$offset}",
                [$userId],
                'ALL'
            ) ?: [];
        } catch (\Throwable) {
            return [];
        }
    }

    public function markRead(int $userId, int $notificationId): bool
    {
        if ($userId < 1 || $notificationId < 1) {
            return false;
        }
        try {
            $stmt = $this->db->run(
                'UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ? AND is_read = 0',
                [$notificationId, $userId]
            );
            $this->clearUnreadCache($userId);
            return $stmt instanceof \PDOStatement && $stmt->rowCount() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    public function markAllRead(int $userId): int
    {
        if ($userId < 1) {
            return 0;
        }
        try {
            $stmt = $this->db->run(
                'UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0',
                [$userId]
            );
            $this->clearUnreadCache($userId);
            return $stmt instanceof \PDOStatement ? $stmt->rowCount() : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    public function clearUnreadCache(int $userId): void
    {
        try {
            $cache = Init::cache();
            $cache->delete(self::unreadCacheKey($userId));
            $cache->delete(self::recentCacheKey($userId) . '_3');
        } catch (\Throwable) {
        }
    }
}
