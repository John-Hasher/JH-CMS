<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Community\ShoutboxService;
use JH\Init\Init;
use JH\Language;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

/**
 * Staff Panel section to configure Shoutbox settings, register/enable the block,
 * moderate shouts, and mute/unmute users.
 */
final class ShoutboxSection extends Section
{
    public function key(): string
    {
        return 'shoutbox';
    }

    public function title(): string
    {
        return 'Shoutbox';
    }

    public function icon(): string
    {
        return 'bi-chat-dots-fill';
    }

    public function order(): int
    {
        return 44;
    }

    public function permission(): string
    {
        return 'staff.shoutbox.manage';
    }

    public function group(): string
    {
        return Language::service()->trans('group.content', [], 'staff');
    }

    public function description(): string
    {
        return 'Configure shoutbox settings, moderate messages, and manage muted users.';
    }

    public function summary(Context $ctx): ?string
    {
        try {
            $count = (int) $ctx->db->run('SELECT COUNT(*) FROM shoutbox', null, 'COUNT');
            $mutes = (int) $ctx->db->run(
                'SELECT COUNT(*) FROM shoutbox_mutes WHERE expires_at IS NULL OR expires_at > NOW()',
                null,
                'COUNT'
            );
            $enabled = (bool) (Config::siteConfig()['SHOUTBOX'] ?? true);
            $state = $enabled ? 'Enabled' : 'Disabled';
            $base = $count === 1 ? "1 shout ({$state})" : "{$count} shouts ({$state})";
            return $mutes > 0 ? "{$base}, {$mutes} muted" : $base;
        } catch (\Throwable) {
            return null;
        }
    }

    public function permissions(): array
    {
        return [
            'staff.shoutbox.manage' => 'Manage shoutbox settings, messages, and muted users',
            'shoutbox.view'         => 'View shoutbox messages',
            'shoutbox.post'         => 'Post messages in the shoutbox',
            'shoutbox.moderate'     => 'Delete shouts, mute/unmute users, and purge shoutbox',
        ];
    }

    public function handle(Context $ctx): Result
    {
        $svc = new ShoutboxService($ctx->db);

        if ($ctx->isPost()) {
            return match ($ctx->action) {
                'settings'     => $this->saveSettings($ctx),
                'enable-block' => $this->enableBlock($ctx),
                'delete'       => $this->deleteShout($ctx, $svc),
                'purge'        => $this->purgeShouts($ctx, $svc),
                'prune'        => $this->pruneShouts($ctx, $svc),
                'mute'         => $this->muteUser($ctx, $svc),
                'unmute'       => $this->unmuteUser($ctx, $svc),
                default        => Result::redirect($ctx->baseUrl, 'Invalid action.', 'warning'),
            };
        }

        $q = trim((string) ($ctx->query['q'] ?? ''));
        $page = max(1, (int) ($ctx->query['page'] ?? 1));
        $listing = $svc->listMessages($ctx->user, 25, $page, $q);
        $mutes = $svc->listMutes(1, 50);

        $blockRow = null;
        try {
            $row = $ctx->db->run("SELECT id, position, enabled, home_only FROM blocks WHERE name = 'shoutbox' LIMIT 1", null, 'FETCH');
            if (\is_array($row)) {
                $blockRow = $row;
            }
        } catch (\Throwable) {
        }

        return Result::view('sections/shoutbox.latte', [
            'settings' => $svc->settings(),
            'blockRow' => $blockRow,
            'mutes'    => $mutes['rows'],
            'shouts'   => $listing['rows'],
            'total'    => $listing['total'],
            'page'     => $listing['page'],
            'pages'    => $listing['pages'],
            'q'        => $q,
        ]);
    }

    private function saveSettings(Context $ctx): Result
    {
        $enabled = ($ctx->post['shoutbox_enabled'] ?? '0') === '1';
        $guestRead = ($ctx->post['shoutbox_guest_read'] ?? '0') === '1';
        $allowBbcode = ($ctx->post['shoutbox_allow_bbcode'] ?? '0') === '1';
        $limit = max(5, min(100, (int) ($ctx->post['shoutbox_limit'] ?? 20)));
        $maxLength = max(50, min(1000, (int) ($ctx->post['shoutbox_max_length'] ?? 300)));
        $cooldown = max(0, min(120, (int) ($ctx->post['shoutbox_cooldown'] ?? 5)));
        $rawRefresh = (int) ($ctx->post['shoutbox_refresh'] ?? 15);
        $refresh = $rawRefresh === 0 ? 0 : max(5, min(120, $rawRefresh));
        $announcement = mb_substr(trim((string) ($ctx->post['shoutbox_announcement'] ?? '')), 0, 500);

        $actorId = $ctx->userId();
        $pairs = [
            'SHOUTBOX'              => $enabled,
            'shoutbox_guest_read'   => $guestRead,
            'shoutbox_allow_bbcode' => $allowBbcode,
            'shoutbox_limit'        => $limit,
            'shoutbox_max_length'   => $maxLength,
            'shoutbox_cooldown'     => $cooldown,
            'shoutbox_refresh'      => $refresh,
            'shoutbox_announcement' => $announcement,
        ];
        foreach ($pairs as $k => $v) {
            Config::set($ctx->db, $k, 'community', $v, $actorId);
        }
        Audit::log($ctx, 'shoutbox.settings', 'app_config_settings', $pairs);

        return Result::redirect($ctx->baseUrl, 'Shoutbox settings saved.');
    }

    private function enableBlock(Context $ctx): Result
    {
        $existing = $ctx->db->run("SELECT id FROM blocks WHERE name = 'shoutbox' LIMIT 1", null, 'FETCH');
        if (\is_array($existing)) {
            $ctx->db->run('UPDATE blocks SET enabled = 1 WHERE id = ?', [(int) $existing['id']], 'EXEC');
        } else {
            $ctx->db->run(
                "INSERT INTO blocks (name, position, sort, enabled, collapsible, home_only) VALUES ('shoutbox', 'middle_top', 1, 1, 1, 1)",
                null,
                'EXEC'
            );
        }

        $cache = Init::cache();
        foreach (BlocksSection::POSITIONS as $pos) {
            $cache->delete("blocks_v4_{$pos}");
        }
        Audit::log($ctx, 'shoutbox.block.enable', 'blocks', ['name' => 'shoutbox']);

        return Result::redirect($ctx->baseUrl, 'Shoutbox block enabled.');
    }

    private function deleteShout(Context $ctx, ShoutboxService $svc): Result
    {
        $id = $ctx->id ?? (int) ($ctx->post['msgid'] ?? 0);
        $res = $svc->deleteMessage($id, $ctx->user);
        if (!$res['ok']) {
            return Result::redirect($ctx->baseUrl, (string) ($res['error'] ?? 'Could not delete shout.'), 'danger');
        }
        Audit::log($ctx, 'shoutbox.delete', 'shout:' . $id);
        return Result::redirect($ctx->baseUrl, 'Shout deleted.');
    }

    private function purgeShouts(Context $ctx, ShoutboxService $svc): Result
    {
        $res = $svc->purgeMessages($ctx->user);
        if (!$res['ok']) {
            return Result::redirect($ctx->baseUrl, (string) ($res['error'] ?? 'Could not purge shoutbox.'), 'danger');
        }
        Audit::log($ctx, 'shoutbox.purge', 'shoutbox', ['deleted' => $res['deleted']]);
        return Result::redirect($ctx->baseUrl, "Purged {$res['deleted']} shout(s).");
    }

    private function pruneShouts(Context $ctx, ShoutboxService $svc): Result
    {
        $days = max(1, min(365, (int) ($ctx->post['days'] ?? 30)));
        $res = $svc->purgeMessages($ctx->user, $days);
        if (!$res['ok']) {
            return Result::redirect($ctx->baseUrl, (string) ($res['error'] ?? 'Could not prune shoutbox.'), 'danger');
        }
        Audit::log($ctx, 'shoutbox.prune', 'shoutbox', ['days' => $days, 'deleted' => $res['deleted']]);
        return Result::redirect($ctx->baseUrl, "Pruned {$res['deleted']} shout(s) older than {$days} day(s).");
    }

    private function muteUser(Context $ctx, ShoutboxService $svc): Result
    {
        $targetId = (int) ($ctx->post['user_id'] ?? 0);
        if ($targetId <= 0) {
            $username = trim((string) ($ctx->post['username'] ?? ''));
            if ($username !== '') {
                $row = $ctx->db->run('SELECT id FROM users WHERE username = ? LIMIT 1', [$username], 'FETCH');
                if (\is_array($row)) {
                    $targetId = (int) $row['id'];
                }
            }
        }
        $rawMin = trim((string) ($ctx->post['minutes'] ?? ''));
        $minutes = ($rawMin !== '' && ctype_digit($rawMin) && (int) $rawMin > 0) ? (int) $rawMin : null;
        $reason = (string) ($ctx->post['reason'] ?? '');

        $res = $svc->muteUser($targetId, $ctx->user, $minutes, $reason);
        if (!$res['ok']) {
            return Result::redirect($ctx->baseUrl, (string) ($res['error'] ?? 'Could not mute user.'), 'danger');
        }
        Audit::log($ctx, 'shoutbox.mute', 'user:' . $targetId, ['minutes' => $minutes, 'reason' => $reason]);
        return Result::redirect($ctx->baseUrl, 'User muted from shoutbox.');
    }

    private function unmuteUser(Context $ctx, ShoutboxService $svc): Result
    {
        $targetId = $ctx->id ?? (int) ($ctx->post['user_id'] ?? 0);
        if (!$svc->unmuteUser($targetId, $ctx->user)) {
            return Result::redirect($ctx->baseUrl, 'User mute not found.', 'warning');
        }
        Audit::log($ctx, 'shoutbox.unmute', 'user:' . $targetId);
        return Result::redirect($ctx->baseUrl, 'User unmuted.');
    }
}
