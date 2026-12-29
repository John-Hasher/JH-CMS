<?php
declare(strict_types=1);

namespace JH\Chat;

use JH\Common\Time as T;
use JH\DB\Dbexec;
use JH\Init\Init;
use JH\Language;
use JH\Page\ViewFormat as V;
use JH\User\User;

class View
{
    public bool $status;
    public object $user, $toObj, $DB, $lang;
    private array $config;
    public int $to = 0;
    /** @var array{allowed: bool, reason: ?string}|null */
    private ?array $messagePerm = null;

    public function __construct(string $name)
    {
        $this->config = \JH\Common\Config::siteConfig();
        $this->status = false;
        $this->DB = new Dbexec();
        $this->user = Init::activeUser();
        $this->lang = Language::service();
        $this->toObj = new User('name', $name);
        if ($this->toObj->status()) {
            $this->to = $this->toObj->id();
            $this->status = true;
        }
    }

    public function status(): bool
    {
        return $this->status;
    }

    public function isBot(): bool
    {
        return $this->to > 0 && $this->to === (int) ($this->config['botacc'] ?? 0);
    }

    public function isDeleted(): bool
    {
        return method_exists($this->toObj, 'isDeleted') && $this->toObj->isDeleted();
    }

    /**
     * @return array{allowed: bool, reason: ?string}
     */
    public function messagePermission(): array
    {
        return $this->messagePerm ??= Chat::canMessage((int) $this->user->id(), $this->to);
    }

    public function blockReason(): ?string
    {
        if ($this->isBot()) {
            return 'bot';
        }
        if ($this->isDeleted()) {
            return 'deleted';
        }
        $perm = $this->messagePermission();
        return $perm['allowed'] ? null : ($perm['reason'] ?? 'restricted');
    }

    public function canSendMessage(): bool
    {
        return $this->blockReason() === null;
    }

    /**
     * Keyset-paginated 1-to-1 conversation messages using UNION ALL over idx_messages_pair_id.
     * Only marks rows as read when unread incoming messages are actually present.
     *
     * @return array{messages: list<array<string, mixed>>, hasMore: bool, oldestId: int, newestId: int}
     */
    public function messages(int $limit = 40, ?int $beforeId = null, ?int $afterId = null): array
    {
        $u = (int) $this->user->id();
        if ($u <= 0 || $this->to <= 0) {
            return ['messages' => [], 'hasMore' => false, 'oldestId' => 0, 'newestId' => 0];
        }

        $limit = max(1, min($limit, 100));
        $isBotChat = $this->isBot();

        $cursorCond = '';
        $cursorBind = [];
        $orderDir = 'DESC';
        $fetchLimit = $limit + 1;

        if ($afterId !== null && $afterId > 0) {
            $cursorCond = ' AND id > ?';
            $cursorBind = [$afterId];
            $orderDir = 'ASC';
            $fetchLimit = $limit;
        } elseif ($beforeId !== null && $beforeId > 0) {
            $cursorCond = ' AND id < ?';
            $cursorBind = [$beforeId];
        }

        if ($isBotChat) {
            $sql = "(SELECT id, sender, msg, added, unread
                       FROM messages
                      WHERE sender = ? AND receiver IN (?, 0) AND (sdel = 'no' OR sdel = 0){$cursorCond})
                    UNION ALL
                    (SELECT id, sender, msg, added, unread
                       FROM messages
                      WHERE sender IN (?, 0) AND receiver = ? AND (rdel = 'no' OR rdel = 0){$cursorCond})
                    ORDER BY id {$orderDir}
                    LIMIT {$fetchLimit}";
            $params = array_merge([$u, $this->to], $cursorBind, [$this->to, $u], $cursorBind);
        } else {
            $sql = "(SELECT id, sender, msg, added, unread
                       FROM messages
                      WHERE sender = ? AND receiver = ? AND (sdel = 'no' OR sdel = 0){$cursorCond})
                    UNION ALL
                    (SELECT id, sender, msg, added, unread
                       FROM messages
                      WHERE sender = ? AND receiver = ? AND (rdel = 'no' OR rdel = 0){$cursorCond})
                    ORDER BY id {$orderDir}
                    LIMIT {$fetchLimit}";
            $params = array_merge([$u, $this->to], $cursorBind, [$this->to, $u], $cursorBind);
        }

        $rows = $this->DB->run($sql, $params, 'ALL') ?: [];

        $hasMore = false;
        if ($afterId === null || $afterId <= 0) {
            if (\count($rows) > $limit) {
                $hasMore = true;
                $rows = \array_slice($rows, 0, $limit);
            }
            $rows = array_reverse($rows);
        }

        $hasUnreadIncoming = false;
        foreach ($rows as $row) {
            if ((int) $row['sender'] !== $u && ($row['unread'] ?? 'no') === 'yes') {
                $hasUnreadIncoming = true;
                break;
            }
        }

        // Mark unread messages as read only when needed, avoiding redundant UPDATE locks
        if ($hasUnreadIncoming) {
            if ($isBotChat) {
                $this->DB->run(
                    "UPDATE messages SET `unread` = 'no' WHERE receiver = ? AND sender IN (?, 0) AND unread = 'yes'",
                    [$u, $this->to],
                    'STATUS'
                );
            } else {
                $this->DB->run(
                    "UPDATE messages SET `unread` = 'no' WHERE receiver = ? AND sender = ? AND unread = 'yes'",
                    [$u, $this->to],
                    'STATUS'
                );
            }
            Chat::invalidateUnreadCache($u);
            try {
                $partnerUrl = '/messages/' . rawurlencode($this->toObj->name()) . '/';
                $notifSvc = new \JH\User\NotificationService($this->DB);
                $notifSvc->markReadByUrl($u, 'message', $partnerUrl);
                if ($isBotChat) {
                    $notifSvc->markReadByUrl($u, 'message', '/messages/');
                }
            } catch (\Throwable) {
            }
        }

        $myAvatar = $this->user->avatar();
        $myNameHtml = $this->user->name(true);
        $toAvatar = $this->toObj->avatar();
        $toNameHtml = $this->toObj->name(true);

        $todayKey = date('Y-m-d');
        $yesterdayKey = date('Y-m-d', strtotime('-1 day'));
        $todayLabel = $this->lang->trans('today', [], 'chat');
        $yesterdayLabel = $this->lang->trans('yesterday', [], 'chat');

        $items = [];
        $prevMine = null;
        $prevTs = null;
        $prevDateKey = null;

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $mine = ((int) $row['sender'] === $u);
            $added = (string) ($row['added'] ?? '');
            $ts = strtotime($added) ?: time();
            $dateKey = date('Y-m-d', $ts);
            $dateLabel = $dateKey === $todayKey
                ? $todayLabel
                : ($dateKey === $yesterdayKey ? $yesterdayLabel : date('M j, Y', $ts));

            $grouped = ($prevMine === $mine)
                && ($prevDateKey === $dateKey)
                && ($prevTs !== null && ($ts - $prevTs) <= 300);

            $items[] = [
                'id'             => $id,
                'mine'           => $mine,
                'senderNameHtml' => $mine ? $myNameHtml : $toNameHtml,
                'avatar'         => $mine ? $myAvatar : $toAvatar,
                'html'           => V::formatMessage((string) ($row['msg'] ?? '')),
                'added'          => $added,
                'timeHtml'       => T::timeTag($added),
                'clock'          => date('H:i', $ts),
                'dateKey'        => $dateKey,
                'dateLabel'      => $dateLabel,
                'grouped'        => $grouped,
            ];

            $prevMine = $mine;
            $prevTs = $ts;
            $prevDateKey = $dateKey;
        }

        $oldestId = $items !== [] ? (int) $items[0]['id'] : 0;
        $newestId = $items !== [] ? (int) $items[\count($items) - 1]['id'] : 0;

        return [
            'messages' => $items,
            'hasMore'  => $hasMore,
            'oldestId' => $oldestId,
            'newestId' => $newestId,
        ];
    }

    /**
     * Legacy wrapper returning HTML string for any caller invoking viewChat().
     */
    public function viewChat(): string
    {
        $thread = $this->messages(40);
        $items = $thread['messages'];
        if ($items === []) {
            return "<p id=\"nmsg\">{$this->lang->trans('no.msg', domain: 'chat')}</p>";
        }

        $rt = "<div class=\"container p-3\"><ul class=\"list-unstyled\">";
        foreach ($items as $m) {
            $safeAvatar = htmlspecialchars((string) $m['avatar'], ENT_QUOTES, 'UTF-8');
            $avatarImg = "<img src=\"{$safeAvatar}\" alt=\"avatar\" class=\"rounded d-flex align-self-start ms-3 me-3\" height=\"48\" width=\"48\" loading=\"lazy\" decoding=\"async\">";
            $chatTo = $m['mine'] ? '' : $avatarImg;
            $chatFrom = $m['mine'] ? $avatarImg : '';
            $rt .= "<li class=\"d-flex justify-content-between mb-3\">
                {$chatTo}
                <div class=\"card w-100\">
                    <div class=\"card-header d-flex justify-content-between p-2\">
                        <span class=\"fw-bold\">{$m['senderNameHtml']}</span>
                        <span class=\"fg-2 small\">{$m['timeHtml']}</span>
                    </div>
                    <div class=\"card-body p-2\">{$m['html']}</div>
                </div>
                {$chatFrom}
            </li>";
        }
        return $rt . '</ul></div>';
    }

    /**
     * Send a new PM and return the formatted message payload for instant UI append, or null on failure.
     *
     * @return array<string, mixed>|null
     */
    public function sendMessage(string $msg): ?array
    {
        if (!$this->canSendMessage()) {
            return null;
        }
        $msg = trim($msg);
        $len = mb_strlen($msg);
        if ($msg === '' || $len < 2 || $len > 300) {
            return null;
        }

        $id = Chat::sendPMWithId((int) $this->user->id(), $this->to, $msg);
        if ($id === null) {
            return null;
        }

        $now = date('Y-m-d H:i:s');
        return [
            'id'             => $id,
            'mine'           => true,
            'senderNameHtml' => $this->user->name(true),
            'avatar'         => $this->user->avatar(),
            'html'           => V::formatMessage($msg),
            'added'          => $now,
            'timeHtml'       => T::timeTag($now),
            'clock'          => date('H:i'),
            'dateKey'        => date('Y-m-d'),
            'dateLabel'      => $this->lang->trans('today', [], 'chat'),
            'grouped'        => false,
        ];
    }

    public function newPM(string $msg): bool
    {
        return $this->sendMessage($msg) !== null;
    }
}
