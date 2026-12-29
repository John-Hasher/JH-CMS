<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\CsvExporter;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Panel;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use PDO;

/**
 * Assign a user's role and per-user permission overrides.
 *
 * Safety rules enforced here:
 *  - you cannot change your own role or overrides;
 *  - you can only edit a user whose effective permissions (role + overrides) you all hold;
 *  - you can only assign a role whose permissions you all hold;
 *  - you can only grant or revoke an override for a permission you hold yourself.
 */
final class UsersSection extends Section
{
    private const PAGE_SIZE = 25;

    public function key(): string
    {
        return 'users';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('users.title', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-people-fill';
    }

    public function order(): int
    {
        return 20;
    }

    public function permission(): string
    {
        return 'staff.users.assign';
    }

    public function group(): string
    {
        return \JH\Language::service()->trans('group.access.control', [], 'staff');
    }

    public function description(): string
    {
        return \JH\Language::service()->trans('users.description', [], 'staff');
    }

    public function summary(Context $ctx): ?string
    {
        $n = (int) $ctx->db->run('SELECT COUNT(DISTINCT user_id) FROM user_permissions', null, 'COUNT');
        return \JH\Language::service()->trans($n === 1 ? 'users.summary.one' : 'users.summary.many', ['%count%' => $n], 'staff');
    }

    public function permissions(): array
    {
        return ['staff.users.assign' => \JH\Language::service()->trans('users.permission.label', [], 'staff')];
    }

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list' => $this->search($ctx),
            'export'     => $this->exportCsv($ctx),
            'edit'       => $ctx->isPost() ? $this->save($ctx) : $this->form($ctx),
            default      => Result::notFound(),
        };
    }

    private function exportCsv(Context $ctx): Result
    {
        $q = trim((string) ($ctx->query['q'] ?? ''));
        $where = '1 = 1';
        $params = [];
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            if (preg_match('/^#?(\d+)$/', $q, $m)) {
                $where = '(u.id = ? OR u.username LIKE ?)';
                $params = [(int) $m[1], $like];
            } else {
                $where = '(u.username LIKE ? OR u.email LIKE ?)';
                $params = [$like, $like];
            }
        }
        $orderBy = $q !== '' ? 'u.username ASC, u.id ASC' : 'u.id DESC';
        $rows = $ctx->db->run(
            "SELECT u.id, u.username, r.name AS role_name, u.status, u.enabled, u.banned, u.deleted
               FROM users u LEFT JOIN roles r ON r.id = u.class
              WHERE {$where}
              ORDER BY {$orderBy}
              LIMIT 5000",
            $params ?: null,
            'ALL'
        );
        $csvRows = [];
        foreach (is_array($rows) ? $rows : [] as $u) {
            $csvRows[] = [
                (string) ($u['id'] ?? ''),
                (string) ($u['username'] ?? ''),
                (string) ($u['role_name'] ?? ('#' . ($u['class'] ?? ''))),
                (string) ($u['status'] ?? ''),
                (string) ($u['enabled'] ?? 'yes'),
                (int) ($u['banned'] ?? 0) === 1 ? 'yes' : 'no',
                (int) ($u['deleted'] ?? 0) === 1 ? 'yes' : 'no',
            ];
        }
        $csv = CsvExporter::make(['ID', 'Username', 'Role', 'Status', 'Enabled', 'Banned', 'Deleted'], $csvRows);
        return Result::download($csv, 'users-' . date('Ymd-His') . '.csv');
    }

    // ---- search ----

    private function search(Context $ctx): Result
    {
        $q    = trim((string) ($ctx->query['q'] ?? ''));
        $page = max(1, (int) ($ctx->query['page'] ?? 1));

        $where  = '1 = 1';
        $params = [];
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            if (preg_match('/^#?(\d+)$/', $q, $m)) {
                $where  = '(u.id = ? OR u.username LIKE ?)';
                $params = [(int) $m[1], $like];
            } else {
                $where  = '(u.username LIKE ? OR u.email LIKE ?)';
                $params = [$like, $like];
            }
        }

        $total      = (int) $ctx->db->run("SELECT COUNT(*) FROM users u WHERE {$where}", $params ?: null, 'COUNT');
        $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page       = min($page, $totalPages);
        $offset     = ($page - 1) * self::PAGE_SIZE;
        $orderBy    = $q !== '' ? 'u.username ASC, u.id ASC' : 'u.id DESC';

        $rows = $ctx->db->run(
            "SELECT u.id, u.username, u.class, u.status, u.enabled, u.banned, u.deleted, r.name AS role_name
               FROM users u LEFT JOIN roles r ON r.id = u.class
              WHERE {$where}
              ORDER BY {$orderBy}
              LIMIT " . self::PAGE_SIZE . ' OFFSET ' . $offset,
            $params ?: null,
            'ALL'
        );

        return Result::view('sections/users.latte', [
            'view'           => 'list',
            'q'              => $q,
            'users'          => is_array($rows) ? $rows : [],
            'me'             => $ctx->userId(),
            'page'           => $page,
            'totalPages'     => $totalPages,
            'total'          => $total,
            'canEditAccount' => $this->canOpenAccountEditor($ctx),
            'accountBase'    => Panel::BASE . 'user-accounts/',
        ]);
    }

    // ---- edit form ----

    private function form(Context $ctx, array $errors = []): Result
    {
        $target = $this->target($ctx);
        if ($target === null) {
            return Result::notFound();
        }

        $db      = $ctx->db;
        $userId  = (int) $target['id'];
        $roleId  = (int) $target['class'];
        $isSelf  = $userId === $ctx->userId();
        $effective = $this->effectiveKeys($ctx, $userId, $roleId);
        $manageable = $effective !== null && $ctx->canAll($effective);
        $editable   = !$isSelf && $manageable;

        $roleKeys = array_flip($this->roleKeys($ctx, $roleId));
        $overrides = $db->run(
            'SELECT p.perm_key, up.allowed FROM user_permissions up JOIN permissions p ON p.id = up.permission_id WHERE up.user_id = ?',
            [$userId], 'ALL', PDO::FETCH_KEY_PAIR
        ) ?: [];

        $groups = [];
        $perms  = $db->run('SELECT id, perm_key, label, category FROM permissions ORDER BY category, label', null, 'ALL') ?: [];
        foreach ($perms as $p) {
            $key = $p['perm_key'];
            $p['inherited']  = isset($roleKeys[$key]);
            $p['state']      = array_key_exists($key, $overrides) ? (int) $overrides[$key] : null;   // null = inherit
            $p['changeable'] = $ctx->can($key);
            $groups[$p['category']][] = $p;
        }

        return Result::view('sections/users.latte', [
            'view'           => 'form',
            'target'         => $target,
            'isSelf'         => $isSelf,
            'manageable'     => $manageable,
            'editable'       => $editable,
            'roles'          => $this->assignableRoles($ctx),
            'groups'         => $groups,
            'errors'         => $errors,
            'canEditAccount' => $this->canOpenAccountEditor($ctx),
            'accountEditUrl' => Panel::BASE . "user-accounts/edit/{$userId}/",
        ]);
    }

    private function canOpenAccountEditor(Context $ctx): bool
    {
        return $ctx->can('staff.users.manage') || $ctx->can('users.edit') || $ctx->can('users.delete');
    }

    // ---- save ----

    private function save(Context $ctx): Result
    {
        $target = $this->target($ctx);
        if ($target === null) {
            return Result::notFound();
        }

        $db      = $ctx->db;
        $userId  = (int) $target['id'];
        $oldRole = (int) $target['class'];
        $url     = $ctx->baseUrl . "edit/{$userId}/";

        if ($userId === $ctx->userId()) {
            return Result::redirect($url, \JH\Language::service()->trans('user.self.edit.denied', [], 'staff'), 'danger');
        }
        $effective = $this->effectiveKeys($ctx, $userId, $oldRole);
        if ($effective === null || !$ctx->canAll($effective)) {
            return Result::redirect($url, \JH\Language::service()->trans('user.edit.denied', [], 'staff'), 'danger');
        }

        // Role: must be one the actor may assign
        $newRole = (int) $ctx->input('role', 0);
        $assignable = array_map(static fn (array $r): int => (int) $r['id'], $this->assignableRoles($ctx));
        if (!in_array($newRole, $assignable, true)) {
            return Result::redirect($url, \JH\Language::service()->trans('user.role.assign.denied', [], 'staff'), 'danger');
        }

        // Overrides: only for permissions the actor holds. Others are left untouched.
        $posted = is_array($ctx->post['ovr'] ?? null) ? $ctx->post['ovr'] : [];
        $ids    = $db->run('SELECT perm_key, id FROM permissions', null, 'ALL', PDO::FETCH_KEY_PAIR) ?: [];

        $touchable = [];          // perm key => permission id
        $desired   = [];          // perm key => 1 (grant) | 0 (revoke)
        foreach ($ids as $key => $permId) {
            if (!$ctx->can((string) $key)) {
                continue;
            }
            $touchable[(string) $key] = (int) $permId;
            $value = $posted[$key] ?? '';
            if ($value === '1' || $value === '0') {
                $desired[(string) $key] = (int) $value;
            }
        }

        $before = [];
        $rows = $db->run(
            'SELECT p.perm_key, up.allowed FROM user_permissions up JOIN permissions p ON p.id = up.permission_id WHERE up.user_id = ?',
            [$userId], 'ALL', PDO::FETCH_KEY_PAIR
        ) ?: [];
        foreach ($rows as $key => $allowed) {
            if (isset($touchable[$key])) {
                $before[$key] = (int) $allowed;
            }
        }

        $db->begin();
        $db->run('UPDATE users SET class = ? WHERE id = ?', [$newRole, $userId]);
        if ($touchable !== []) {
            $marks = implode(',', array_fill(0, count($touchable), '?'));
            $db->run(
                "DELETE FROM user_permissions WHERE user_id = ? AND permission_id IN ({$marks})",
                array_merge([$userId], array_values($touchable))
            );
        }
        $insertRows = [];
        foreach ($desired as $key => $allowed) {
            $insertRows[] = [$userId, $touchable[$key], $allowed];
        }
        $db->batchInsert('user_permissions', ['user_id', 'permission_id', 'allowed'], $insertRows);
        Audit::log($ctx, 'user.assign', "user:{$userId} {$target['username']}", [
            'role_before'      => $oldRole,
            'role_after'       => $newRole,
            'overrides_before' => $before,
            'overrides_after'  => $desired,
        ]);
        $db->commit();

        Panel::forgetUser($userId, (string) $target['username']);
        return Result::redirect($url, \JH\Language::service()->trans('user.updated', [], 'staff'));
    }

    // ---- helpers ----

    /** The user from /staff/users/edit/{id}/, or null */
    private function target(Context $ctx): ?array
    {
        if ($ctx->id === null) {
            return null;
        }
        $row = $ctx->db->run('SELECT id, username, class, status FROM users WHERE id = ?', [$ctx->id], 'FETCH');
        return is_array($row) ? $row : null;
    }

    /** @return list<string>|null role permissions plus granted overrides minus revoked ones; null if a query failed */
    private function effectiveKeys(Context $ctx, int $userId, int $roleId): ?array
    {
        $role = $ctx->db->run(
            'SELECT p.perm_key FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?',
            [$roleId], 'ALL', PDO::FETCH_COLUMN
        );
        $ovr = $ctx->db->run(
            'SELECT p.perm_key, up.allowed FROM user_permissions up JOIN permissions p ON p.id = up.permission_id WHERE up.user_id = ?',
            [$userId], 'ALL', PDO::FETCH_KEY_PAIR
        );
        if (!is_array($role) || !is_array($ovr)) {
            return null;
        }

        $set = array_fill_keys($role, true);
        foreach ($ovr as $key => $allowed) {
            if ((int) $allowed === 1) {
                $set[$key] = true;
            } else {
                unset($set[$key]);
            }
        }
        return array_map('strval', array_keys($set));
    }

    /** @return list<string> */
    private function roleKeys(Context $ctx, int $roleId): array
    {
        $keys = $ctx->db->run(
            'SELECT p.perm_key FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?',
            [$roleId], 'ALL', PDO::FETCH_COLUMN
        );
        return is_array($keys) ? $keys : [];
    }

    /** @return list<array{id: int|string, name: string}> roles the actor may hand out */
    private function assignableRoles(Context $ctx): array
    {
        $roles = $ctx->db->run('SELECT id, name FROM roles ORDER BY staff_sort DESC, name', null, 'ALL') ?: [];
        return array_values(array_filter($roles, static fn (array $r): bool => $ctx->canManageRole((int) $r['id'])));
    }
}
