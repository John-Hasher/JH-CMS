<?php
declare(strict_types=1);

namespace JH\Community;

use JH\Common\Config;
use JH\Common\Time;
use JH\DB\Dbexec;
use JH\Log;
use JH\Page\ViewFormat;
use JH\User\Permissions;
use JH\User\User;

/**
 * Shoutbox service: settings, role-based access & moderation, mutes, and CRUD.
 */
final class ShoutboxService
{
    private Dbexec $db;
    private ?array $configOverride;
    /** @var (callable(array, string): bool)|null */
    private $permissionChecker;

    /**
     * @param (callable(array, string): bool)|null $permissionChecker
     */
    public function __construct(?Dbexec $db = null, ?array $configOverride = null, ?callable $permissionChecker = null)
    {
        $this->db = $db ?? new Dbexec(throwOnError: true);
        $this->configOverride = $configOverride;
        $this->permissionChecker = $permissionChecker;
    }

    /**
     * @return array{
     *   enabled: bool,
     *   guest_read: bool,
     *   limit: int,
     *   max_length: int,
     *   cooldown: int,
     *   refresh: int,
     *   allow_bbcode: bool,
     *   announcement: string
     * }
     */
    public function settings(): array
    {
        $cfg = $this->configOverride ?? Config::siteConfig();
        $refresh = (int) ($cfg['shoutbox_refresh'] ?? 15);
        if ($refresh !== 0) {
            $refresh = max(5, min(120, $refresh));
        }

        return [
            'enabled'      => (bool) ($cfg['SHOUTBOX'] ?? true),
            'guest_read'   => (bool) ($cfg['shoutbox_guest_read'] ?? false),
            'limit'        => max(5, min(100, (int) ($cfg['shoutbox_limit'] ?? 20))),
            'max_length'   => max(50, min(1000, (int) ($cfg['shoutbox_max_length'] ?? 300))),
            'cooldown'     => max(0, min(120, (int) ($cfg['shoutbox_cooldown'] ?? 5))),
            'refresh'      => $refresh,
            'allow_bbcode' => (bool) ($cfg['shoutbox_allow_bbcode'] ?? true),
            'announcement' => trim((string) ($cfg['shoutbox_announcement'] ?? '')),
        ];
    }

    private function now(): string
    {
        return $this->configOverride !== null ? date('Y-m-d H:i:s') : Time::datetimeNow();
    }

    private function logInfo(string $message, array $context = []): void
    {
        if ($this->configOverride !== null) {
            return;
        }
        try {
            Log::shared()->info('shoutbox', $message, $context);
        } catch (\Throwable) {
        }
    }

    public function isEnabled(): bool
    {
        return $this->settings()['enabled'];
    }

    private function can(array $user, string $permission): bool
    {
        if ($this->permissionChecker !== null) {
            return (bool) ($this->permissionChecker)($user, $permission);
        }
        return Permissions::can($user, $permission);
    }

    public function canView(array $user): bool
    {
        $s = $this->settings();
        if (!$s['enabled']) {
            return false;
        }
        if ((int) ($user['id'] ?? 0) <= 0) {
            return $s['guest_read'];
        }

        return $this->can($user, 'admin.full')
            || $this->can($user, 'shoutbox.view')
            || $this->can($user, 'shoutbox.post')
            || $this->can($user, 'shoutbox.moderate')
            || $this->can($user, 'staff.shoutbox.manage');
    }

    public function canPost(array $user): bool
    {
        if (!$this->isEnabled() || (int) ($user['id'] ?? 0) <= 0) {
            return false;
        }

        return $this->can($user, 'admin.full')
            || $this->can($user, 'shoutbox.post')
            || $this->can($user, 'shoutbox.moderate');
    }

    public function canModerate(array $user): bool
    {
        if ((int) ($user['id'] ?? 0) <= 0) {
            return false;
        }

        return $this->can($user, 'admin.full')
            || $this->can($user, 'shoutbox.moderate')
            || $this->can($user, 'staff.shoutbox.manage');
    }

    /**
     * @return array{user_id: int, muted_by: int, reason: string, expires_at: ?string, created_at: string}|null
     */
    public function activeMute(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $row = $this->db->run(
            'SELECT user_id, muted_by, reason, expires_at, created_at FROM shoutbox_mutes WHERE user_id = ? LIMIT 1',
            [$userId],
            'FETCH'
        );
        if (!\is_array($row)) {
            return null;
        }

        $expiresAt = $row['expires_at'] ?? null;
        if (\is_string($expiresAt) && $expiresAt !== '' && $expiresAt !== '0000-00-00 00:00:00') {
            $expTs = strtotime($expiresAt);
            if ($expTs !== false && $expTs <= time()) {
                $this->db->run('DELETE FROM shoutbox_mutes WHERE user_id = ?', [$userId], 'EXEC');
                return null;
            }
        } else {
            $expiresAt = null;
        }

        return [
            'user_id'    => (int) $row['user_id'],
            'muted_by'   => (int) ($row['muted_by'] ?? 0),
            'reason'     => (string) ($row['reason'] ?? ''),
            'expires_at' => $expiresAt,
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    public function muteUser(int $targetUserId, array $actor, ?int $minutes = null, string $reason = ''): array
    {
        if (!$this->canModerate($actor)) {
            return ['ok' => false, 'error' => 'Permission denied.'];
        }
        $actorId = (int) ($actor['id'] ?? 0);
        if ($targetUserId <= 0 || $targetUserId === $actorId) {
            return ['ok' => false, 'error' => 'Invalid target user.'];
        }

        $target = $this->db->run(
            'SELECT id, username, class FROM users WHERE id = ? LIMIT 1',
            [$targetUserId],
            'FETCH'
        );
        if (!\is_array($target)) {
            return ['ok' => false, 'error' => 'Target user not found.'];
        }
        if ($this->can($target, 'admin.full')) {
            return ['ok' => false, 'error' => 'Administrators cannot be muted.'];
        }

        $cleanReason = mb_substr(trim($reason), 0, 255);
        $expiresAt = ($minutes !== null && $minutes > 0)
            ? date('Y-m-d H:i:s', time() + ($minutes * 60))
            : null;
        $now = $this->now();

        $this->db->transaction(static function (Dbexec $tx) use ($targetUserId, $actorId, $cleanReason, $expiresAt, $now): void {
            $tx->run('DELETE FROM shoutbox_mutes WHERE user_id = ?', [$targetUserId], 'EXEC');
            $tx->run(
                'INSERT INTO shoutbox_mutes (user_id, muted_by, reason, expires_at, created_at) VALUES (?, ?, ?, ?, ?)',
                [$targetUserId, $actorId, $cleanReason, $expiresAt, $now],
                'EXEC'
            );
        });

        $this->logInfo('User muted in shoutbox', [
            'target_user_id' => $targetUserId,
            'muted_by'       => $actorId,
            'minutes'        => $minutes,
        ]);

        return ['ok' => true, 'error' => null];
    }

    public function unmuteUser(int $targetUserId, array $actor): bool
    {
        if (!$this->canModerate($actor) || $targetUserId <= 0) {
            return false;
        }
        $deleted = (bool) $this->db->run('DELETE FROM shoutbox_mutes WHERE user_id = ?', [$targetUserId], 'STATUS');
        if ($deleted) {
            $this->logInfo('User unmuted in shoutbox', [
                'target_user_id' => $targetUserId,
                'unmuted_by'     => (int) ($actor['id'] ?? 0),
            ]);
        }
        return $deleted;
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function listMutes(int $page = 1, int $perPage = 25): array
    {
        $now = $this->now();
        $this->db->run('DELETE FROM shoutbox_mutes WHERE expires_at IS NOT NULL AND expires_at <= ?', [$now], 'EXEC');

        $total = (int) $this->db->run('SELECT COUNT(*) FROM shoutbox_mutes', null, 'COUNT');
        $perPage = max(1, min(100, $perPage));
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * $perPage;

        $rows = $this->db->run(
            "SELECT m.user_id, m.muted_by, m.reason, m.expires_at, m.created_at,
                    u.username AS target_username, mu.username AS moderator_username
               FROM shoutbox_mutes m
               LEFT JOIN users u ON u.id = m.user_id
               LEFT JOIN users mu ON mu.id = m.muted_by
              ORDER BY m.created_at DESC
              LIMIT {$perPage} OFFSET {$offset}",
            null,
            'ALL'
        ) ?: [];

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    public function formatMessage(string $raw): string
    {
        if ($this->settings()['allow_bbcode'] && $this->configOverride === null) {
            return ViewFormat::formatContent($raw);
        }
        return nl2br(htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function listMessages(array $viewer, ?int $limit = null, int $page = 1, string $search = ''): array
    {
        $s = $this->settings();
        $perPage = $limit !== null ? max(1, min(100, $limit)) : $s['limit'];
        $search = mb_substr(trim($search), 0, 100);

        $where = '';
        $bind = [];
        if ($search !== '') {
            $needle = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where = " WHERE (user LIKE ? ESCAPE '!' OR message LIKE ? ESCAPE '!')";
            $bind = [$needle, $needle];
        }

        $total = (int) $this->db->run("SELECT COUNT(*) FROM shoutbox{$where}", $bind, 'COUNT');
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * $perPage;

        $rawRows = $this->db->run(
            "SELECT msgid, userid, user, message, date
               FROM shoutbox{$where}
              ORDER BY msgid DESC
              LIMIT {$perPage} OFFSET {$offset}",
            $bind,
            'ALL'
        ) ?: [];

        if ($this->configOverride === null && $rawRows !== []) {
            $userIds = array_values(array_filter(array_map(
                static fn(array $r): int => (int) ($r['userid'] ?? 0),
                $rawRows
            )));
            if ($userIds !== []) {
                User::preload($userIds);
            }
        }

        $viewerId = (int) ($viewer['id'] ?? 0);
        $isMod = $this->canModerate($viewer);
        $defaultAvatar = (string) (($this->configOverride ?? Config::siteConfig())['de_avatar'] ?? '/static/images/default-avatar.svg');

        $items = [];
        foreach ($rawRows as $r) {
            $msgId = (int) ($r['msgid'] ?? 0);
            $uid = (int) ($r['userid'] ?? 0);
            $uname = (string) ($r['user'] ?? '');
            $date = (string) ($r['date'] ?? '');

            if ($this->configOverride === null) {
                if ($uid > 0) {
                    $uObj = new User('id', $uid);
                    $userHtml = $uObj->status() ? $uObj->link() : htmlspecialchars($uname !== '' ? $uname : 'Unknown', ENT_QUOTES, 'UTF-8');
                    $avatar = $uObj->status() ? $uObj->avatar() : $defaultAvatar;
                } else {
                    $safeName = htmlspecialchars($uname !== '' ? $uname : 'Unknown', ENT_QUOTES, 'UTF-8');
                    $userHtml = '<strong>' . $safeName . '</strong>';
                    $avatar = $defaultAvatar;
                }
                $timeTag = $date !== '' ? Time::timeTag($date) : '';
            } else {
                $safeName = htmlspecialchars($uname !== '' ? $uname : 'Unknown', ENT_QUOTES, 'UTF-8');
                $userHtml = '<strong>' . $safeName . '</strong>';
                $avatar = $defaultAvatar;
                $timeTag = htmlspecialchars($date, ENT_QUOTES, 'UTF-8');
            }

            $items[] = [
                'id'           => $msgId,
                'user_id'      => $uid,
                'username'     => $uname,
                'user_html'    => $userHtml,
                'avatar'       => $avatar,
                'message_raw'  => (string) ($r['message'] ?? ''),
                'message_html' => $this->formatMessage((string) ($r['message'] ?? '')),
                'date'         => $date,
                'time_tag'     => $timeTag,
                'can_delete'   => $isMod || ($viewerId > 0 && $uid === $viewerId),
                'can_mute'     => $isMod && $uid > 0 && $uid !== $viewerId,
            ];
        }

        return ['rows' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /**
     * @return array{ok: bool, id: ?int, error: ?string}
     */
    public function postMessage(array $user, string $rawMessage): array
    {
        $s = $this->settings();
        if (!$s['enabled']) {
            return ['ok' => false, 'id' => null, 'error' => 'Shoutbox is currently disabled.'];
        }
        if (!$this->canPost($user)) {
            return ['ok' => false, 'id' => null, 'error' => 'You do not have permission to post in the shoutbox.'];
        }

        $uid = (int) ($user['id'] ?? 0);
        $username = (string) ($user['username'] ?? '');
        $mute = $this->activeMute($uid);
        if ($mute !== null) {
            $until = $mute['expires_at'] !== null ? (' until ' . $mute['expires_at']) : ' permanently';
            $reason = $mute['reason'] !== '' ? (' (' . $mute['reason'] . ')') : '';
            return ['ok' => false, 'id' => null, 'error' => 'You are muted from the shoutbox' . $until . $reason . '.'];
        }

        $message = trim($rawMessage);
        if ($message === '') {
            return ['ok' => false, 'id' => null, 'error' => 'Message cannot be empty.'];
        }
        if (mb_strlen($message, 'UTF-8') > $s['max_length']) {
            return ['ok' => false, 'id' => null, 'error' => "Message exceeds {$s['max_length']} characters."];
        }

        $isMod = $this->canModerate($user);
        if (!$isMod && $s['cooldown'] > 0) {
            $lastDate = $this->db->run(
                'SELECT date FROM shoutbox WHERE userid = ? ORDER BY msgid DESC LIMIT 1',
                [$uid],
                'COUNT'
            );
            if (\is_string($lastDate) && $lastDate !== '') {
                $elapsed = time() - (strtotime($lastDate) ?: 0);
                if ($elapsed >= 0 && $elapsed < $s['cooldown']) {
                    $wait = $s['cooldown'] - $elapsed;
                    return ['ok' => false, 'id' => null, 'error' => "Please wait {$wait}s before shouting again."];
                }
            }
        }

        $cutoff = date('Y-m-d H:i:s', time() - 30);
        $dupCount = (int) $this->db->run(
            'SELECT COUNT(*) FROM shoutbox WHERE userid = ? AND message = ? AND date >= ?',
            [$uid, $message, $cutoff],
            'COUNT'
        );
        if ($dupCount > 0) {
            return ['ok' => false, 'id' => null, 'error' => 'Duplicate message. Please wait a moment.'];
        }

        $newId = (int) $this->db->run(
            'INSERT INTO shoutbox (userid, user, message, date) VALUES (?, ?, ?, ?)',
            [$uid, $username, $message, $this->now()],
            'ID'
        );

        if ($newId > 0) {
            try {
                (new \JH\User\NotificationService($this->db))->notifyMentions(
                    $message,
                    $uid,
                    $username,
                    'in the shoutbox',
                    '/home/#shoutbox'
                );
            } catch (\Throwable) {
            }
        }

        return ['ok' => true, 'id' => $newId, 'error' => null];
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    public function deleteMessage(int $msgId, array $actor): array
    {
        if ($msgId <= 0) {
            return ['ok' => false, 'error' => 'Invalid message ID.'];
        }
        $row = $this->db->run('SELECT msgid, userid, user FROM shoutbox WHERE msgid = ? LIMIT 1', [$msgId], 'FETCH');
        if (!\is_array($row)) {
            return ['ok' => false, 'error' => 'Message not found.'];
        }

        $actorId = (int) ($actor['id'] ?? 0);
        $isOwner = $actorId > 0 && (int) ($row['userid'] ?? 0) === $actorId;
        $isMod = $this->canModerate($actor);
        if (!$isOwner && !$isMod) {
            return ['ok' => false, 'error' => 'Permission denied.'];
        }

        $this->db->run('DELETE FROM shoutbox WHERE msgid = ?', [$msgId], 'EXEC');
        if ($isMod && !$isOwner) {
            $this->logInfo('Shout deleted by moderator', [
                'msgid'      => $msgId,
                'author'     => (string) ($row['user'] ?? ''),
                'deleted_by' => $actorId,
            ]);
        }

        return ['ok' => true, 'error' => null];
    }

    /**
     * @return array{ok: bool, deleted: int, error: ?string}
     */
    public function purgeMessages(array $actor, ?int $olderThanDays = null): array
    {
        if (!$this->canModerate($actor)) {
            return ['ok' => false, 'deleted' => 0, 'error' => 'Permission denied.'];
        }

        if ($olderThanDays !== null && $olderThanDays > 0) {
            $cutoff = date('Y-m-d H:i:s', time() - ($olderThanDays * 86400));
            $count = (int) $this->db->run('SELECT COUNT(*) FROM shoutbox WHERE date < ?', [$cutoff], 'COUNT');
            $this->db->run('DELETE FROM shoutbox WHERE date < ?', [$cutoff], 'EXEC');
        } else {
            $count = (int) $this->db->run('SELECT COUNT(*) FROM shoutbox', null, 'COUNT');
            $this->db->run('DELETE FROM shoutbox', null, 'EXEC');
        }

        $this->logInfo('Shoutbox purged by moderator', [
            'deleted'         => $count,
            'older_than_days' => $olderThanDays,
            'actor_id'        => (int) ($actor['id'] ?? 0),
        ]);

        return ['ok' => true, 'deleted' => $count, 'error' => null];
    }
}
