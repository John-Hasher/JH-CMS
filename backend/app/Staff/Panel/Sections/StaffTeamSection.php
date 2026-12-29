<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Language;
use JH\Page\StaffTeam;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

/**
 * Manage the public staff listing (/staff/): add, edit, and remove members per public role
 * and edit each role's description. Display only; it does not change anyone's permissions.
 */
final class StaffTeamSection extends Section
{
    public function key(): string
    {
        return 'staff-team';
    }

    public function title(): string
    {
        return self::t('team.title');
    }

    public function permission(): string
    {
        return 'staff.team.manage';
    }

    public function group(): string
    {
        return self::t('group.community');
    }

    public function description(): string
    {
        return self::t('team.description');
    }

    public function icon(): string
    {
        return 'bi-people-fill';
    }

    public function order(): int
    {
        return 62;
    }

    public function permissions(): array
    {
        return [$this->permission() => self::t('team.permission')];
    }

    public function summary(Context $ctx): ?string
    {
        try {
            StaffTeam::ensure($ctx->db);
            return self::t('team.summary', ['%count%' => (int) $ctx->db->run('SELECT COUNT(*) FROM staff_members', null, 'COUNT')]);
        } catch (\Throwable) {
            return null;
        }
    }

    public function handle(Context $ctx): Result
    {
        StaffTeam::ensure($ctx->db);
        return match ($ctx->action) {
            null, 'list' => $this->dashboard($ctx),
            'add'        => $ctx->isPost() ? $this->add($ctx) : Result::notFound(),
            'save'       => $ctx->isPost() ? $this->save($ctx) : Result::notFound(),
            'remove'     => $ctx->isPost() ? $this->remove($ctx) : Result::notFound(),
            'sync'       => $ctx->isPost() ? $this->sync($ctx) : Result::notFound(),
            default      => Result::notFound(),
        };
    }

    private function dashboard(Context $ctx): Result
    {
        return Result::view('sections/staff-team.latte', [
            'columns' => StaffTeam::columns($ctx->db, true),
        ]);
    }

    /** @return array<int,true> ids of roles shown publicly */
    private function publicRoleIds(Context $ctx): array
    {
        $ids = $ctx->db->run("SELECT id FROM roles WHERE staff_public = 'yes'", null, 'ALL', \PDO::FETCH_COLUMN);
        return array_fill_keys(array_map('intval', \is_array($ids) ? $ids : []), true);
    }

    private function add(Context $ctx): Result
    {
        $username = $ctx->str('username');
        $roleId   = (int) ($ctx->post['role_id'] ?? 0);
        $note     = mb_substr($ctx->str('note'), 0, StaffTeam::NOTE_MAX);

        $user = $username === '' ? null : $ctx->db->run('SELECT id, username FROM users WHERE username = ? AND deleted = 0', [$username], 'FETCH');
        if (!\is_array($user)) {
            return Result::redirect($ctx->baseUrl, self::t('team.error.user'), 'danger');
        }
        if (!isset($this->publicRoleIds($ctx)[$roleId])) {
            return Result::redirect($ctx->baseUrl, self::t('team.error.role'), 'danger');
        }

        $ctx->db->run(
            'INSERT INTO staff_members (user_id, role_id, sort, note, added_at) VALUES (?, ?, 0, ?, NOW())
             ON DUPLICATE KEY UPDATE role_id = VALUES(role_id), note = VALUES(note)',
            [(int) $user['id'], $roleId, $note]
        );
        Audit::log($ctx, 'staff_team.add', "user:{$user['id']} {$user['username']}", ['role_id' => $roleId]);
        return Result::redirect($ctx->baseUrl, self::t('team.added', ['%name%' => (string) $user['username']]));
    }

    private function save(Context $ctx): Result
    {
        $public  = $this->publicRoleIds($ctx);
        $members = \is_array($ctx->post['members'] ?? null) ? $ctx->post['members'] : [];
        $roles   = \is_array($ctx->post['roles'] ?? null) ? $ctx->post['roles'] : [];

        $ctx->db->begin();
        foreach ($members as $userId => $row) {
            $userId = (int) $userId;
            if ($userId <= 0 || !\is_array($row)) {
                continue;
            }
            $roleId = (int) ($row['role_id'] ?? 0);
            if (!isset($public[$roleId])) {
                continue;
            }
            $sort = max(0, min(65535, (int) ($row['sort'] ?? 0)));
            $note = mb_substr(trim((string) ($row['note'] ?? '')), 0, StaffTeam::NOTE_MAX);
            $ctx->db->run('UPDATE staff_members SET role_id = ?, sort = ?, note = ? WHERE user_id = ?', [$roleId, $sort, $note, $userId]);
        }
        foreach ($roles as $roleId => $row) {
            $roleId = (int) $roleId;
            if (!isset($public[$roleId]) || !\is_array($row)) {
                continue;
            }
            $desc = mb_substr(trim((string) ($row['description'] ?? '')), 0, StaffTeam::DESCRIPTION_MAX);
            $ctx->db->run(
                'INSERT INTO staff_role_info (role_id, description) VALUES (?, ?) ON DUPLICATE KEY UPDATE description = VALUES(description)',
                [$roleId, $desc]
            );
        }
        Audit::log($ctx, 'staff_team.save', $this->key());
        $ctx->db->commit();
        return Result::redirect($ctx->baseUrl, self::t('team.saved'));
    }

    private function remove(Context $ctx): Result
    {
        $id = (int) ($ctx->id ?? 0);
        $ctx->db->run('DELETE FROM staff_members WHERE user_id = ?', [$id]);
        Audit::log($ctx, 'staff_team.remove', "user:{$id}");
        return Result::redirect($ctx->baseUrl, self::t('team.removed'));
    }

    /** Adds every user whose role is public and who is not listed yet. */
    private function sync(Context $ctx): Result
    {
        $ctx->db->run(
            "INSERT IGNORE INTO staff_members (user_id, role_id, sort, note, added_at)
             SELECT u.id, u.class, 0, '', NOW() FROM users u JOIN roles r ON r.id = u.class
              WHERE r.staff_public = 'yes' AND u.deleted = 0"
        );
        Audit::log($ctx, 'staff_team.sync', $this->key());
        return Result::redirect($ctx->baseUrl, self::t('team.synced'));
    }

    private static function t(string $key, array $params = []): string
    {
        return Language::service()->trans($key, $params, 'staff');
    }
}
