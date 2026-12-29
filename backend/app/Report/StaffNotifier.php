<?php
declare(strict_types=1);

namespace JH\Report;

use JH\Common\Time;
use JH\Community\Forum;
use JH\DB\Dbexec;
use JH\Staff\Moderation\ModPanel;
use JH\User\NotificationService;
use JH\User\Permissions;
use JH\User\User;

/**
 * Sends in-site (and optional Web Push / SSE toast) notifications to online moderators
 * who can access the moderation panel and moderate the reported resource type.
 */
final class StaffNotifier
{
    private const int ONLINE_WINDOW_SECONDS = 900;
    private const int MAX_RECIPIENTS = 100;

    private NotificationService $notifications;

    public function __construct(
        private Dbexec $db = new Dbexec(true),
        ?NotificationService $notifications = null
    )
    {
        $this->notifications = $notifications ?? new NotificationService($this->db);
    }

    /**
     * @param array<string, mixed>|null $forumTopic
     */
    public function notifyOnlineModerators(
        string $type,
        int $resourceId,
        int $reporterId,
        string $reason,
        ?array $forumTopic = null
    ): int
    {
        if ($resourceId < 1) {
            return 0;
        }

        try {
            $typePerm = ModPanel::permissionFor($type);
            $cutoff = date('Y-m-d H:i:s', strtotime(Time::datetimeNow()) - self::ONLINE_WINDOW_SECONDS);

            $candidates = $this->db->run(
                "SELECT DISTINCT u.id, u.class
                   FROM users u
                   LEFT JOIN role_permissions rp ON rp.role_id = u.class
                   LEFT JOIN permissions p_role ON p_role.id = rp.permission_id AND p_role.perm_key = 'mod.panel'
                   LEFT JOIN user_permissions up ON up.user_id = u.id AND up.allowed = 1
                   LEFT JOIN permissions p_user ON p_user.id = up.permission_id AND p_user.perm_key = 'mod.panel'
                  WHERE u.enabled = 'yes'
                    AND u.status = 'confirmed'
                    AND u.last_access >= ?
                    AND (p_role.id IS NOT NULL OR p_user.id IS NOT NULL)
                  LIMIT " . self::MAX_RECIPIENTS,
                [$cutoff],
                'ALL'
            ) ?: [];

            if ($candidates === []) {
                return 0;
            }

            $reporterName = 'User #' . $reporterId;
            if ($reporterId > 0) {
                $reporter = new User('id', $reporterId);
                if ($reporter->status()) {
                    $reporterName = $reporter->name();
                }
            }

            $label = match ($type) {
                'torrents'            => 'torrent',
                'comments'            => 'comment',
                'userwall'            => 'user wall',
                'users'               => 'user',
                'blog'                => 'blog post',
                'images'              => 'image',
                'forum_post', 'forum' => 'forum post',
                default               => 'item',
            };

            $cleanReason = trim($reason);
            $reasonPreview = mb_strlen($cleanReason) > 140
                ? mb_substr($cleanReason, 0, 137) . '...'
                : $cleanReason;

            $title = "New {$label} report";
            $body = $reasonPreview !== '' ? "{$reporterName}: {$reasonPreview}" : "Reported by {$reporterName}";
            $url = '/modpanel/' . ($type === 'forum_post' ? 'forum' : $type) . '/';

            $forum = ($type === 'forum_post' && $forumTopic !== null) ? new Forum($this->db) : null;
            $sent = 0;

            foreach ($candidates as $row) {
                $staffId = (int) ($row['id'] ?? 0);
                if ($staffId < 1 || $staffId === $reporterId) {
                    continue;
                }
                if (!Permissions::can($row, 'mod.panel') || !Permissions::can($row, $typePerm)) {
                    continue;
                }
                if ($forum !== null && !$forum->canRead($forumTopic, $row)) {
                    continue;
                }

                $notifId = $this->notifications->notify($staffId, 'mod_report', $title, $body, $url, push: true);
                if ($notifId > 0) {
                    $sent++;
                }
            }

            return $sent;
        } catch (\Throwable) {
            return 0;
        }
    }
}
