<?php
declare(strict_types=1);
namespace JH\Chat;

use JH\Common\Config;
use JH\DB\Dbexec as DB;
use JH\Init\Init;
use JH\User\NotificationService;
use JH\User\Social;
use JH\User\User;
use JH\Common\Time;
use JH\Language;
use JH\Http;

class Chat
{

    public static function unreadCount(int $uid): int
    {
        if ($uid <= 0) {
            return 0;
        }
        $cache = Init::cache();
        $key = "unread_msg_{$uid}";
        $cached = $cache->get($key);
        if (is_int($cached) || is_numeric($cached)) {
            return (int) $cached;
        }
        $count = (int) (new DB())->run(
            "SELECT COUNT(id) FROM messages WHERE receiver = ? AND unread = 'yes' AND (rdel = 'no' OR rdel = 0)",
            [$uid],
            'COUNT'
        );
        $cache->set($key, $count, 300);
        return $count;
    }

    public static function invalidateUnreadCache(int $uid): void
    {
        if ($uid > 0) {
            Init::cache()->delete("unread_msg_{$uid}");
        }
    }

    /**
     * Structured recent conversation threads for the user, with batched preview & user preload.
     *
     * @return list<array<string, mixed>>
     */
    public static function conversations(int $uid, int $limit = 40): array
    {
        if ($uid <= 0) {
            return [];
        }

        $config = Config::siteConfig();
        $botAcc = (int) ($config['botacc'] ?? 0);
        $limit = max(1, min($limit, 100));
        $db = new DB();

        if ($botAcc > 0) {
            $sql = "SELECT
                        CASE
                            WHEN sender = ? THEN (CASE WHEN receiver = 0 THEN ? ELSE receiver END)
                            ELSE (CASE WHEN sender = 0 THEN ? ELSE sender END)
                        END AS partner_id,
                        MAX(id) AS last_id,
                        MAX(added) AS last_added,
                        SUM(CASE WHEN receiver = ? AND unread = 'yes' AND (rdel = 'no' OR rdel = 0) THEN 1 ELSE 0 END) AS unread_count
                    FROM messages
                    WHERE (sender = ? AND (sdel = 'no' OR sdel = 0))
                       OR (receiver = ? AND (rdel = 'no' OR rdel = 0))
                    GROUP BY partner_id
                    ORDER BY last_id DESC
                    LIMIT {$limit}";
            $params = [$uid, $botAcc, $botAcc, $uid, $uid, $uid];
        } else {
            $sql = "SELECT
                        CASE WHEN sender = ? THEN receiver ELSE sender END AS partner_id,
                        MAX(id) AS last_id,
                        MAX(added) AS last_added,
                        SUM(CASE WHEN receiver = ? AND unread = 'yes' AND (rdel = 'no' OR rdel = 0) THEN 1 ELSE 0 END) AS unread_count
                    FROM messages
                    WHERE (sender = ? AND (sdel = 'no' OR sdel = 0))
                       OR (receiver = ? AND (rdel = 'no' OR rdel = 0))
                    GROUP BY partner_id
                    ORDER BY last_id DESC
                    LIMIT {$limit}";
            $params = [$uid, $uid, $uid, $uid];
        }

        $rows = $db->run($sql, $params, 'ALL') ?: [];
        if ($rows === []) {
            return [];
        }

        $displayIds = [];
        $lastMsgIds = [];
        foreach ($rows as $row) {
            $pid = (int) ($row['partner_id'] ?? 0);
            $displayIds[] = ($pid === 0 && $botAcc > 0) ? $botAcc : $pid;
            $lid = (int) ($row['last_id'] ?? 0);
            if ($lid > 0) {
                $lastMsgIds[$lid] = true;
            }
        }
        User::preload($displayIds);

        $previews = [];
        if ($lastMsgIds !== []) {
            $ids = array_keys($lastMsgIds);
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $msgRows = $db->run("SELECT id, sender, msg FROM messages WHERE id IN ({$ph})", $ids, 'ALL') ?: [];
            foreach ($msgRows as $mr) {
                $raw = preg_replace('/\s+/u', ' ', trim(strip_tags((string) ($mr['msg'] ?? '')))) ?? '';
                $previews[(int) $mr['id']] = [
                    'mine' => (int) ($mr['sender'] ?? 0) === $uid,
                    'text' => mb_strlen($raw) > 72 ? mb_substr($raw, 0, 69) . '...' : $raw,
                ];
            }
        }

        $list = [];
        foreach ($rows as $row) {
            $pid = (int) ($row['partner_id'] ?? 0);
            $displayId = ($pid === 0 && $botAcc > 0) ? $botAcc : $pid;
            $chatUser = new User('id', $displayId);
            if (!$chatUser->status()) {
                continue;
            }
            $lid = (int) ($row['last_id'] ?? 0);
            $previewData = $previews[$lid] ?? ['mine' => false, 'text' => ''];
            $list[] = [
                'partnerId'       => $displayId,
                'username'        => $chatUser->name(),
                'displayNameHtml' => $chatUser->name(true),
                'avatar'          => $chatUser->avatar(),
                'onlineIcon'      => $chatUser->online(true),
                'onlineText'      => $chatUser->online(),
                'url'             => '/messages/' . rawurlencode($chatUser->name()) . '/',
                'lastAdded'       => (string) ($row['last_added'] ?? ''),
                'lastTimeHtml'    => Time::timeTag((string) ($row['last_added'] ?? '')),
                'unreadCount'     => (int) ($row['unread_count'] ?? 0),
                'isBot'           => $botAcc > 0 && $displayId === $botAcc,
                'previewMine'     => $previewData['mine'],
                'previewText'     => $previewData['text'],
            ];
        }

        return $list;
    }

    /**
     * Backward-compatible HTML list rendering for legacy callers.
     */
    public static function listChat(): string
    {
        $lang = Language::service();
        $user = Http::getSession('CURUSER');
        $uid = (int) ($user['id'] ?? 0);
        $items = self::conversations($uid, 50);

        if ($items === []) {
            return "<li class=\"list-group-item text-center py-4 fg-2\">{$lang->trans('no.msg', domain: 'chat')}</li>";
        }

        $r = '';
        foreach ($items as $item) {
            $uns = $item['unreadCount'] > 0
                ? "<span class=\"badge theme-primary rounded-pill\">{$item['unreadCount']}</span>"
                : '';
            $safeAvatar = htmlspecialchars((string) $item['avatar'], ENT_QUOTES, 'UTF-8');
            $safeUrl = htmlspecialchars((string) $item['url'], ENT_QUOTES, 'UTF-8');
            $r .= "<li class=\"list-group-item list-group-item-action py-3\">
                <a href=\"{$safeUrl}\" class=\"text-decoration-none d-block\">
                    <div class=\"d-flex align-items-center gap-3\">
                        <div class=\"position-relative flex-shrink-0\">
                            <img src=\"{$safeAvatar}\" class=\"rounded-circle object-fit-cover\" style=\"width: 48px; height: 48px;\" alt=\"\" loading=\"lazy\" decoding=\"async\">
                            <span class=\"position-absolute bottom-0 end-0\">{$item['onlineIcon']}</span>
                        </div>
                        <div class=\"flex-grow-1 overflow-hidden\">
                            <div class=\"d-flex align-items-center justify-content-between mb-1\">
                                <span class=\"fw-bold text-truncate\">{$item['displayNameHtml']} {$uns}</span>
                                <small class=\"fg-2\">{$item['lastTimeHtml']}</small>
                            </div>
                            <p class=\"mb-0 fg-2 small text-truncate\">" . htmlspecialchars((string) $item['previewText'], ENT_QUOTES, 'UTF-8') . "</p>
                        </div>
                    </div>
                </a>
            </li>";
        }
        return $r;
    }

    /**
     * Determine whether $fromId is allowed to send a PM to $toId under recipient message privacy settings.
     *
     * @return array{allowed: bool, reason: ?string}
     */
    public static function canMessage(int $fromId, int $toId): array
    {
        if ($toId <= 0) {
            return ['allowed' => false, 'reason' => 'not_found'];
        }

        $botId = (int) (Config::siteConfig()['botacc'] ?? 0);
        if ($fromId <= 0 || $fromId === $toId || ($botId > 0 && $fromId === $botId)) {
            return ['allowed' => true, 'reason' => null];
        }

        $toUser = new User('id', $toId);
        if (!$toUser->status()) {
            return ['allowed' => false, 'reason' => 'not_found'];
        }

        $acceptPms = $toUser->acceptPms();
        if ($acceptPms === 'all') {
            return ['allowed' => true, 'reason' => null];
        }

        $fromUser = new User('id', $fromId);
        $isStaff = $fromUser->status() && ($fromUser->can('staff.panel') || $fromUser->can('admin.full'));
        if ($isStaff) {
            return ['allowed' => true, 'reason' => null];
        }

        if ($acceptPms === 'friends') {
            return Social::areFriends($fromId, $toId)
                ? ['allowed' => true, 'reason' => null]
                : ['allowed' => false, 'reason' => 'friends_only'];
        }

        return ['allowed' => false, 'reason' => 'staff_only'];
    }

    /**
     * Insert a PM and return its row ID on success, or null on failure.
     */
    public static function sendPMWithId(int $from, int $to, string $msg): ?int
    {
        $msg = trim($msg);
        if ($from < 0 || $to <= 0 || $msg === '' || mb_strlen($msg) < 2) {
            return null;
        }
        if (!self::canMessage($from, $to)['allowed']) {
            return null;
        }

        $do = (new DB())->run(
            "INSERT INTO messages (sender, receiver, added, msg, unread, poster, sdel, rdel) VALUES (?, ?, ?, ?, 'yes', 0, 'no', 'no')",
            [$from, $to, Time::datetimeNow(), $msg],
            "ID"
        );
        if (is_numeric($do) && (int) $do > 0) {
            $id = (int) $do;
            self::invalidateUnreadCache($to);
            if ($to !== $from) {
                try {
                    if ($from > 0) {
                        $senderUser = new User('id', $from);
                        $senderName = $senderUser->status() ? $senderUser->name() : 'User #' . $from;
                        $threadUrl = $senderUser->status() ? '/messages/' . rawurlencode($senderUser->name()) . '/' : '/messages/';
                    } else {
                        $botId = (int) (Config::siteConfig()['botacc'] ?? 0);
                        $botUser = $botId > 0 ? new User('id', $botId) : null;
                        $senderName = ($botUser && $botUser->status())
                            ? $botUser->name()
                            : (string) (Config::siteConfig()['SITENAME'] ?? 'System');
                        $threadUrl = ($botUser && $botUser->status())
                            ? '/messages/' . rawurlencode($botUser->name()) . '/'
                            : '/messages/';
                    }
                    $preview = mb_strlen($msg) > 120 ? mb_substr($msg, 0, 117) . '...' : $msg;
                    (new NotificationService())->notify(
                        $to,
                        'message',
                        "New message from {$senderName}",
                        $preview,
                        $threadUrl,
                        push: true
                    );
                } catch (\Throwable) {
                }
            }
            return $id;
        }
        return null;
    }

    /**
     * sendPM method will send a PM to users.
     * @param int $from userid
     * @param int $to userid
     * @param string $msg the message
     * @return bool true for success and false for failure
     */
    public static function sendPM(int $from, int $to, string $msg): bool
    {
        return self::sendPMWithId($from, $to, $msg) !== null;
    }
}
