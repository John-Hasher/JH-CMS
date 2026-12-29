<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Markup;
use JH\Staff\Panel\Panel;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use PDO;

/**
 * Roles & permissions.
 *
 * Safety rules enforced here:
 *  - you can only grant permissions you hold yourself;
 *  - you can only edit or delete a role whose permissions you all hold;
 *  - you cannot remove your own access to the panel or to this section;
 *  - you cannot delete your own role, or a role that still has users.
 */
final class RolesSection extends Section
{
    public function key(): string
    {
        return 'roles';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('roles.title', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-shield-lock-fill';
    }

    public function order(): int
    {
        return 10;
    }

    public function permission(): string
    {
        return 'staff.roles.manage';
    }

    public function group(): string
    {
        return \JH\Language::service()->trans('group.access.control', [], 'staff');
    }

    public function description(): string
    {
        return \JH\Language::service()->trans('roles.description', [], 'staff');
    }

    public function summary(Context $ctx): ?string
    {
        $n = (int) $ctx->db->run('SELECT COUNT(*) FROM roles', null, 'COUNT');
        return \JH\Language::service()->trans($n === 1 ? 'roles.summary.one' : 'roles.summary.many', ['%count%' => $n], 'staff');
    }

    public function permissions(): array
    {
        return ['staff.roles.manage' => \JH\Language::service()->trans('roles.permission.label', [], 'staff')];
    }

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list' => $this->listRoles($ctx),
            'new'        => $ctx->isPost() ? $this->create($ctx) : $this->form($ctx, null),
            'edit'       => $ctx->isPost() ? $this->save($ctx) : $this->form($ctx, $ctx->id),
            'delete'     => $ctx->isPost() ? $this->delete($ctx) : Result::notFound(),
            default      => Result::notFound(),
        };
    }

    // ---- list ----

    private function listRoles(Context $ctx): Result
    {
        Panel::syncPermissions($ctx->db);        // pick up permissions declared by new sections

        $rows = $ctx->db->run(
            'SELECT r.id, r.name, r.prefix, r.suffix, r.staff_public, r.staff_sort,
                    (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS perm_count,
                    (SELECT COUNT(*) FROM users u WHERE u.class = r.id) AS user_count
               FROM roles r
              ORDER BY r.staff_sort DESC, r.id',
            null, 'ALL'
        ) ?: [];

        foreach ($rows as &$row) {
            $id = (int) $row['id'];
            $row['preview']    = Markup::decorate((string) $row['prefix'], (string) $row['name'], (string) $row['suffix']);
            $row['manageable'] = $ctx->canManageRole($id);
            $row['own']        = $id === $ctx->roleId();
            $row['deletable']  = $row['manageable'] && !$row['own'] && (int) $row['user_count'] === 0;
        }
        unset($row);

        return Result::view('sections/roles.latte', ['view' => 'list', 'roles' => $rows]);
    }

    // ---- create / edit form ----

    private function form(Context $ctx, ?int $roleId, array $old = [], array $errors = []): Result
    {
        $db    = $ctx->db;
        $isNew = $roleId === null;
        $role  = ['id' => null, 'name' => '', 'prefix' => '', 'suffix' => '</span>', 'staff_public' => 'no', 'staff_sort' => 0];
        $held  = [];

        if (!$isNew) {
            $row = $db->run('SELECT * FROM roles WHERE id = ?', [$roleId], 'FETCH');
            if (!is_array($row)) {
                return Result::notFound();
            }
            $role = $row;
            $held = $this->roleKeys($ctx, $roleId);
        } elseif (($copy = (int) $ctx->input('copy', 0)) > 0) {
            $held = $this->roleKeys($ctx, $copy);   // "start from" another role
        }

        // Re-rendering after a validation error: keep what was typed and ticked
        if ($old !== []) {
            $role = array_merge($role, array_intersect_key($old, array_flip(['name', 'prefix', 'suffix', 'staff_public', 'staff_sort'])));
            if (isset($old['perm_sent'])) {
                $held = is_array($old['perm'] ?? null) ? array_map('strval', $old['perm']) : [];
            }
        }

        $editable = $isNew || $ctx->canManageRole((int) $roleId);

        $groups = [];
        $perms  = $db->run('SELECT id, perm_key, label, category FROM permissions ORDER BY category, label', null, 'ALL') ?: [];
        foreach ($perms as $p) {
            $p['grantable'] = $ctx->can($p['perm_key']);
            $p['checked']   = in_array($p['perm_key'], $held, true) && ($p['grantable'] || !$isNew);
            $groups[$p['category']][] = $p;
        }

        return Result::view('sections/roles.latte', [
            'view'       => 'form',
            'role'       => $role,
            'isNew'      => $isNew,
            'editable'   => $editable,
            'isOwnRole'  => !$isNew && (int) $roleId === $ctx->roleId(),
            'groups'     => $groups,
            'errors'     => $errors,
            'copyRoles'  => $db->run('SELECT id, name FROM roles ORDER BY name', null, 'ALL') ?: [],
            'copyId'     => (int) $ctx->input('copy', 0),
        ]);
    }

    // ---- write actions ----

    private function create(Context $ctx): Result
    {
        [$fields, $errors] = $this->fields($ctx, null);
        if ($errors !== []) {
            return $this->form($ctx, null, $ctx->post, $errors);
        }
        $wanted = $this->wantedKeys($ctx);

        $db = $ctx->db;
        $db->begin();
        $db->run(
            'INSERT INTO roles (id, name, prefix, suffix, staff_public, staff_sort)
             SELECT COALESCE(MAX(id), 0) + 1, ?, ?, ?, ?, ? FROM roles',
            [$fields['name'], $fields['prefix'], $fields['suffix'], $fields['staff_public'], $fields['staff_sort']]
        );
        $newId = (int) $db->run('SELECT id FROM roles WHERE name = ?', [$fields['name']], 'COUNT');
        [$added] = $this->syncPermissions($ctx, $newId, $wanted);
        Audit::log($ctx, 'role.create', "role:{$newId} {$fields['name']}", ['fields' => $fields, 'permissions' => $added]);
        $db->commit();

        Panel::forgetRole($newId);
        return Result::redirect($ctx->baseUrl . "edit/{$newId}/", \JH\Language::service()->trans('role.created', [], 'staff'));
    }

    private function save(Context $ctx): Result
    {
        $id   = $ctx->id;
        $db   = $ctx->db;
        $role = $id ? $db->run('SELECT * FROM roles WHERE id = ?', [$id], 'FETCH') : false;
        if (!is_array($role)) {
            return Result::notFound();
        }
        if (!$ctx->canManageRole($id)) {
            return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('role.edit.denied', [], 'staff'), 'danger');
        }

        [$fields, $errors] = $this->fields($ctx, $id);
        $wanted = $this->wantedKeys($ctx);

        if ($id === $ctx->roleId() && array_diff(['staff.panel', 'staff.roles.manage'], $wanted) !== []) {
            $errors[] = \JH\Language::service()->trans('role.self.permission.lockout', [], 'staff');
        }
        if ($errors !== []) {
            return $this->form($ctx, $id, $ctx->post, $errors);
        }

        $db->begin();
        $db->run(
            'UPDATE roles SET name = ?, prefix = ?, suffix = ?, staff_public = ?, staff_sort = ? WHERE id = ?',
            [$fields['name'], $fields['prefix'], $fields['suffix'], $fields['staff_public'], $fields['staff_sort'], $id]
        );
        [$added, $removed] = $this->syncPermissions($ctx, $id, $wanted);
        Audit::log($ctx, 'role.update', "role:{$id} {$fields['name']}", [
            'before'  => array_intersect_key($role, $fields),
            'after'   => $fields,
            'added'   => $added,
            'removed' => $removed,
        ]);
        $db->commit();

        Panel::forgetRole($id);
        return Result::redirect($ctx->baseUrl . "edit/{$id}/", \JH\Language::service()->trans('role.saved', [], 'staff'));
    }

    private function delete(Context $ctx): Result
    {
        $id   = $ctx->id;
        $db   = $ctx->db;
        $role = $id ? $db->run('SELECT id, name FROM roles WHERE id = ?', [$id], 'FETCH') : false;
        if (!is_array($role)) {
            return Result::notFound();
        }

        if (!$ctx->canManageRole($id)) {
            return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('role.delete.denied', [], 'staff'), 'danger');
        }
        if ($id === $ctx->roleId()) {
            return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('role.delete.self', [], 'staff'), 'danger');
        }
        if ((int) $db->run('SELECT COUNT(*) FROM users WHERE class = ?', [$id], 'COUNT') > 0) {
            return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('role.delete.has.users', [], 'staff'), 'danger');
        }

        $db->begin();
        $db->run('DELETE FROM roles WHERE id = ?', [$id]);      // role_permissions rows go with it (ON DELETE CASCADE)
        Audit::log($ctx, 'role.delete', "role:{$id} {$role['name']}");
        $db->commit();

        Panel::forgetRole($id);
        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('role.deleted', [], 'staff'));
    }

    // ---- helpers ----

    /** @return array{0: array<string, mixed>, 1: list<string>} cleaned fields and validation errors */
    private function fields(Context $ctx, ?int $roleId): array
    {
        $f = [
            'name'         => $ctx->str('name'),
            'prefix'       => (string) $ctx->input('prefix', ''),
            'suffix'       => (string) $ctx->input('suffix', ''),
            'staff_public' => $ctx->input('staff_public') === 'yes' ? 'yes' : 'no',
            'staff_sort'   => (int) $ctx->input('staff_sort', 0),
        ];
        $e = [];

        $len = mb_strlen($f['name']);
        if ($len < 1 || $len > 50) {
            $e[] = \JH\Language::service()->trans('role.name.length', [], 'staff');
        } elseif ((int) $ctx->db->run('SELECT COUNT(*) FROM roles WHERE name = ? AND id <> ?', [$f['name'], $roleId ?? 0], 'COUNT') > 0) {
            $e[] = \JH\Language::service()->trans('role.name.duplicate', [], 'staff');
        }
        if (!Markup::valid($f['prefix']) || !Markup::valid($f['suffix'])) {
            $e[] = \JH\Language::service()->trans('role.markup.invalid', [], 'staff');
        }
        if ($f['staff_sort'] < 0 || $f['staff_sort'] > 255) {
            $e[] = \JH\Language::service()->trans('role.sort.invalid', [], 'staff');
        }

        return [$f, $e];
    }

    /** Permission keys ticked in the form, limited to what the actor holds. */
    private function wantedKeys(Context $ctx): array
    {
        $posted = $ctx->post['perm'] ?? [];
        if (!is_array($posted)) {
            return [];
        }
        $keys = array_unique(array_map('strval', $posted));
        return array_values(array_filter($keys, static fn (string $k): bool => $ctx->can($k)));
    }

    /** @return list<string> permission keys a role holds (fresh from the database) */
    private function roleKeys(Context $ctx, int $roleId): array
    {
        $keys = $ctx->db->run(
            'SELECT p.perm_key FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?',
            [$roleId], 'ALL', PDO::FETCH_COLUMN
        );
        return is_array($keys) ? $keys : [];
    }

    /** Makes the role hold exactly $wanted. @return array{0: list<string>, 1: list<string>} [added, removed] */
    private function syncPermissions(Context $ctx, int $roleId, array $wanted): array
    {
        $db  = $ctx->db;
        $ids = $db->run('SELECT perm_key, id FROM permissions', null, 'ALL', PDO::FETCH_KEY_PAIR) ?: [];

        $wanted  = array_values(array_filter($wanted, static fn (string $k): bool => isset($ids[$k])));
        $current = $this->roleKeys($ctx, $roleId);
        $add     = array_values(array_diff($wanted, $current));
        $remove  = array_values(array_diff($current, $wanted));

        if ($add !== []) {
            $addRows = [];
            foreach ($add as $key) {
                $addRows[] = [$roleId, (int) $ids[$key]];
            }
            $db->batchInsert('role_permissions', ['role_id', 'permission_id'], $addRows, ignore: true);
        }
        if ($remove !== []) {
            $removeIds = array_map(static fn (string $key): int => (int) $ids[$key], $remove);
            $marks = implode(',', array_fill(0, \count($removeIds), '?'));
            $db->run(
                "DELETE FROM role_permissions WHERE role_id = ? AND permission_id IN ({$marks})",
                [$roleId, ...$removeIds],
                'EXEC'
            );
        }
        return [$add, $remove];
    }
}
