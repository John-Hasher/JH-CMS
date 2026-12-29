<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use JH\User\Permissions;

final class PermissionsSection extends Section
{
    public function key(): string
    {
        return 'permissions';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('permissions.title', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-key-fill';
    }

    public function order(): int
    {
        return 12;
    }

    public function permission(): string
    {
        return 'admin.full';
    }

    public function group(): string
    {
        return \JH\Language::service()->trans('group.access.control', [], 'staff');
    }

    public function description(): string
    {
        return \JH\Language::service()->trans('permissions.description', [], 'staff');
    }

    public function summary(Context $ctx): ?string
    {
        $count = (int) $ctx->db->run('SELECT COUNT(*) FROM permissions', null, 'COUNT');
        return \JH\Language::service()->trans($count === 1 ? 'permissions.summary.one' : 'permissions.summary.many', ['%count%' => $count], 'staff');
    }

    public function permissions(): array
    {
        return [];
    }

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list' => $this->listPermissions($ctx),
            'new' => $ctx->isPost() ? $this->create($ctx) : $this->form(null),
            'edit' => $ctx->isPost() ? $this->save($ctx) : $this->editForm($ctx),
            default => Result::notFound(),
        };
    }

    private function listPermissions(Context $ctx): Result
    {
        $rows = $ctx->db->run(
            'SELECT p.id, p.perm_key, p.label, p.category, p.legacy_column,
                    (SELECT COUNT(*) FROM role_permissions rp WHERE rp.permission_id = p.id) AS role_count,
                    (SELECT COUNT(*) FROM user_permissions up WHERE up.permission_id = p.id) AS user_override_count
               FROM permissions p
              ORDER BY p.category, p.label, p.perm_key',
            null,
            'ALL'
        ) ?: [];

        return Result::view('sections/permissions.latte', [
            'view' => 'list',
            'permissions' => $rows,
        ]);
    }

    private function editForm(Context $ctx): Result
    {
        $permission = $ctx->id === null
            ? false
            : $ctx->db->run('SELECT id, perm_key, label, category, legacy_column FROM permissions WHERE id = ?', [$ctx->id], 'FETCH');
        return is_array($permission) ? $this->form($permission) : Result::notFound();
    }

    private function create(Context $ctx): Result
    {
        [$fields, $errors] = $this->fields($ctx, null);
        if ($errors !== []) {
            return $this->form(null, $fields, $errors);
        }

        $ctx->db->begin();
        $ctx->db->run(
            'INSERT INTO permissions (perm_key, label, category, legacy_column) VALUES (?, ?, ?, ?)',
            [$fields['perm_key'], $fields['label'], $fields['category'], $fields['legacy_column']]
        );
        Audit::log($ctx, 'permission.create', 'permission:' . $fields['perm_key'], [
            'label' => $fields['label'],
            'category' => $fields['category'],
            'legacy_column' => $fields['legacy_column'],
        ]);
        $ctx->db->commit();
        Permissions::flushAll();

        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('permission.created', [], 'staff'));
    }

    private function save(Context $ctx): Result
    {
        $existing = $ctx->id === null
            ? false
            : $ctx->db->run('SELECT id, perm_key, label, category, legacy_column FROM permissions WHERE id = ?', [$ctx->id], 'FETCH');
        if (!is_array($existing)) {
            return Result::notFound();
        }

        [$fields, $errors] = $this->fields($ctx, $existing);
        if ($errors !== []) {
            return $this->form($existing, $fields, $errors);
        }

        $ctx->db->begin();
        $ctx->db->run(
            'UPDATE permissions SET label = ?, category = ?, legacy_column = ? WHERE id = ?',
            [$fields['label'], $fields['category'], $fields['legacy_column'], $existing['id']]
        );
        Audit::log($ctx, 'permission.update', 'permission:' . $existing['perm_key'], [
            'before' => [
                'label' => $existing['label'],
                'category' => $existing['category'],
                'legacy_column' => $existing['legacy_column'],
            ],
            'after' => [
                'label' => $fields['label'],
                'category' => $fields['category'],
                'legacy_column' => $fields['legacy_column'],
            ],
        ]);
        $ctx->db->commit();
        Permissions::flushAll();

        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('permission.updated', [], 'staff'));
    }

    private function form(?array $existing, array $submitted = [], array $errors = []): Result
    {
        $permission = [
            'id' => $existing['id'] ?? null,
            'perm_key' => $existing['perm_key'] ?? ($submitted['perm_key'] ?? ''),
            'label' => $submitted['label'] ?? ($existing['label'] ?? ''),
            'category' => $submitted['category'] ?? ($existing['category'] ?? 'General'),
            'legacy_column' => $submitted['legacy_column'] ?? ($existing['legacy_column'] ?? ''),
        ];

        return Result::view('sections/permissions.latte', [
            'view' => 'form',
            'permission' => $permission,
            'isNew' => $existing === null,
            'errors' => $errors,
        ]);
    }

    private function fields(Context $ctx, ?array $existing): array
    {
        $permissionKey = $existing === null ? $ctx->str('perm_key') : (string) $existing['perm_key'];
        $fields = [
            'perm_key' => $permissionKey,
            'label' => $ctx->str('label'),
            'category' => $ctx->str('category'),
            'legacy_column' => $ctx->str('legacy_column'),
        ];
        $errors = [];

        if ($existing === null && (preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/', $permissionKey) !== 1 || strlen($permissionKey) > 64)) {
            $errors[] = \JH\Language::service()->trans('permission.key.invalid', [], 'staff');
        } elseif ($existing === null && (int) $ctx->db->run('SELECT COUNT(*) FROM permissions WHERE perm_key = ?', [$permissionKey], 'COUNT') > 0) {
            $errors[] = \JH\Language::service()->trans('permission.key.duplicate', [], 'staff');
        }
        if ($fields['label'] === '' || mb_strlen($fields['label']) > 100) {
            $errors[] = \JH\Language::service()->trans('permission.label.invalid', [], 'staff');
        }
        if ($fields['category'] === '' || mb_strlen($fields['category']) > 32) {
            $errors[] = \JH\Language::service()->trans('permission.category.invalid', [], 'staff');
        }
        if ($fields['legacy_column'] !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $fields['legacy_column']) !== 1) {
            $errors[] = \JH\Language::service()->trans('permission.legacy.invalid', [], 'staff');
        }

        if ($fields['legacy_column'] !== '') {
            $legacyOwner = (int) $ctx->db->run(
                'SELECT COUNT(*) FROM permissions WHERE legacy_column = ? AND id <> ?',
                [$fields['legacy_column'], $existing['id'] ?? 0],
                'COUNT'
            );
            if ($legacyOwner > 0) {
                $errors[] = \JH\Language::service()->trans('permission.legacy.duplicate', [], 'staff');
            }
        }

        $fields['legacy_column'] = $fields['legacy_column'] === '' ? null : $fields['legacy_column'];
        return [$fields, $errors];
    }
}
