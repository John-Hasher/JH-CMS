<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use JH\User\Permissions;

final class ForumsSection extends Section
{
    private const string ACCESS = 'staff.forums.manage';

    public function key(): string
    { return 'forum-management'; }
    public function title(): string
    { return $this->trans('forum.manage.title'); }
    public function icon(): string
    { return 'bi-chat-square-text-fill'; }
    public function order(): int
    { return 35; }
    public function permission(): string
    { return self::ACCESS; }
    public function group(): string
    { return $this->trans('group.community'); }
    public function description(): string
    { return $this->trans('forum.manage.description'); }
    public function summary(Context $ctx): ?string
    {
        $count = (int) $ctx->db->run('SELECT COUNT(*) FROM forum_forums', null, 'COUNT');
        return $this->trans('forum.manage.summary', ['%count%' => $count]);
    }

    public function permissions(): array
    {
        return [
            self::ACCESS => $this->trans('forum.manage.permission'),
            'forum.edit' => $this->trans('forum.topic.permission.edit'),
            'forum.delete' => $this->trans('forum.topic.permission.delete'),
        ];
    }

    public function canAccess(array $user): bool
    {
        return Permissions::can($user, self::ACCESS)
            || Permissions::can($user, 'forum.edit')
            || Permissions::can($user, 'forum.delete');
    }

    public function handle(Context $ctx): Result
    {
        $manageActions = ['new-group', 'edit-group', 'save-group', 'delete-group', 'reorder-groups', 'new-section', 'edit-section', 'save-section', 'delete-section', 'reorder-sections'];
        if (in_array($ctx->action, $manageActions, true) && !$ctx->can(self::ACCESS)) {
            return Result::notFound();
        }

        return match ($ctx->action) {
            null, 'list' => $this->listing($ctx),
            'new-group' => $this->groupForm($ctx, null),
            'edit-group' => $this->groupForm($ctx, $ctx->id),
            'save-group' => $ctx->isPost() ? $this->saveGroup($ctx) : Result::notFound(),
            'delete-group' => $ctx->isPost() ? $this->deleteGroup($ctx) : Result::notFound(),
            'reorder-groups' => $ctx->isPost() ? $this->reorderTable($ctx, 'forum_groups', 'forum.group.reorder') : Result::notFound(),
            'new-section' => $this->sectionForm($ctx, null),
            'edit-section' => $this->sectionForm($ctx, $ctx->id),
            'save-section' => $ctx->isPost() ? $this->saveSection($ctx) : Result::notFound(),
            'delete-section' => $ctx->isPost() ? $this->deleteSection($ctx) : Result::notFound(),
            'reorder-sections' => $ctx->isPost() ? $this->reorderTable($ctx, 'forum_forums', 'forum.section.reorder') : Result::notFound(),
            'edit-topic' => $this->canEditTopics($ctx) ? $this->topicForm($ctx, $ctx->id) : Result::notFound(),
            'save-topic' => $ctx->isPost() && $this->canEditTopics($ctx) ? $this->saveTopic($ctx) : Result::notFound(),
            'delete-topic' => $ctx->isPost() && $this->canDeleteTopics($ctx) ? $this->deleteTopic($ctx) : Result::notFound(),
            default => Result::notFound(),
        };
    }

    private function reorderTable(Context $ctx, string $table, string $auditAction): Result
    {
        if (!in_array($table, ['forum_groups', 'forum_forums'], true)) {
            return Result::notFound();
        }
        $order = $ctx->post['order'] ?? null;
        if (!is_array($order) || $order === []) {
            return Result::redirect($ctx->baseUrl, $this->trans('reorder.invalid'), 'danger');
        }
        $updates = [];
        foreach ($order as $id => $sort) {
            $rowId = filter_var($id, FILTER_VALIDATE_INT);
            $s = filter_var($sort, FILTER_VALIDATE_INT);
            if ($rowId !== false && $rowId > 0 && $s !== false && $s >= 0 && $s <= 65535) {
                $updates[(int) $rowId] = (int) $s;
            }
        }
        if ($updates === []) {
            return Result::redirect($ctx->baseUrl, $this->trans('reorder.invalid'), 'danger');
        }
        $ctx->db->begin();
        foreach ($updates as $rowId => $s) {
            $ctx->db->run("UPDATE {$table} SET sort = ? WHERE id = ?", [$s, $rowId], 'EXEC');
        }
        Audit::log($ctx, $auditAction, $table, ['count' => count($updates)]);
        $ctx->db->commit();
        return Result::redirect($ctx->baseUrl, $this->trans('reorder.saved'));
    }

    private function listing(Context $ctx): Result
    {
        $canManageForums = $ctx->can(self::ACCESS);
        $canEditTopics = $this->canEditTopics($ctx);
        $canDeleteTopics = $this->canDeleteTopics($ctx);
        if ($canManageForums) {
            (new \JH\Community\Forum($ctx->db))->ensureSlugs();
        }
        $search = $ctx->input('q', '');
        $search = is_string($search) ? trim($search) : '';
        $groups = $canManageForums ? ($ctx->db->run(
            'SELECT g.id, g.name, g.description, g.minclassread, g.minclasswrite, g.guest_read, g.sort,
                    (SELECT COUNT(*) FROM forum_forums f WHERE f.group_id = g.id) AS section_count
               FROM forum_groups g ORDER BY g.sort, g.name, g.id', null, 'ALL'
        ) ?: []) : [];
        $sections = $canManageForums ? ($ctx->db->run(
            'SELECT f.id, f.name, f.slug, f.description, f.minclassread, f.minclasswrite, f.guest_read, f.sort,
                    g.id AS group_id, g.name AS group_name,
                    (SELECT COUNT(*) FROM forum_topics t WHERE t.forumid = f.id) AS topic_count
               FROM forum_forums f JOIN forum_groups g ON g.id = f.group_id
              ORDER BY g.sort, g.name, f.sort, f.name', null, 'ALL'
        ) ?: []) : [];
        $topics = $ctx->db->run(
            'SELECT t.id, t.subject, t.locked, t.sticky, t.minclassread, t.minclasswrite, t.guest_read,
                    f.name AS forum_name, f.slug AS forum_slug
               FROM forum_topics t JOIN forum_forums f ON f.id = t.forumid
              WHERE (? = \'\' OR t.subject LIKE ? OR CAST(t.id AS CHAR) = ?)
              ORDER BY t.id DESC LIMIT 50', [$search, '%' . $search . '%', $search], 'ALL'
        ) ?: [];
        return Result::view('sections/community-forums.latte', [
            'mode' => 'list',
            'groups' => $groups,
            'sections' => $sections,
            'topics' => $topics,
            'topicSearch' => $search,
            'canManageForums' => $canManageForums,
            'canEditTopics' => $canEditTopics,
            'canDeleteTopics' => $canDeleteTopics,
        ]);
    }

    private function canEditTopics(Context $ctx): bool
    {
        return $ctx->can(self::ACCESS) || $ctx->can('forum.edit');
    }

    private function canDeleteTopics(Context $ctx): bool
    {
        return $ctx->can(self::ACCESS) || $ctx->can('forum.delete');
    }

    private function groupForm(Context $ctx, ?int $id, array $errors = []): Result
    {
        $group = ['id' => null, 'name' => '', 'description' => '', 'minclassread' => 1, 'minclasswrite' => 1, 'guest_read' => 'yes', 'sort' => 0];
        if ($id !== null) {
            $row = $ctx->db->run('SELECT * FROM forum_groups WHERE id = ?', [$id], 'FETCH');
            if (!is_array($row)) return Result::notFound();
            $group = $row;
        }
        if ($ctx->isPost()) $group = array_merge($group, array_intersect_key($ctx->post, array_flip(['name', 'description', 'minclassread', 'minclasswrite', 'guest_read', 'sort'])));
        return Result::view('sections/community-forums.latte', [
            'mode' => 'group-form', 'formAction' => $this->formAction($ctx, 'save-group', $id),
            'group' => $group, 'roles' => $this->roles($ctx), 'errors' => $errors,
        ]);
    }

    private function saveGroup(Context $ctx): Result
    {
        $id = $ctx->id;
        $name = $ctx->str('name');
        $description = $ctx->str('description');
        $read = $this->roleValue($ctx, 'minclassread');
        $write = $this->roleValue($ctx, 'minclasswrite');
        $guest = $ctx->str('guest_read');
        $sort = filter_var($ctx->str('sort'), FILTER_VALIDATE_INT);
        $errors = [];
        if ($name === '' || mb_strlen($name) > 60) $errors[] = $this->trans('forum.error.name');
        if (mb_strlen($description) > 200) $errors[] = $this->trans('forum.error.description');
        if ($read === null || $write === null) $errors[] = $this->trans('forum.error.role');
        if (!in_array($guest, ['yes', 'no'], true)) $errors[] = $this->trans('forum.error.access');
        if ($sort === false || $sort < 0 || $sort > 65535) $errors[] = $this->trans('forum.error.sort');
        if ($errors !== []) return $this->groupForm($ctx, $id, $errors);

        $values = [$name, $description === '' ? null : $description, $read, $write, $guest, $sort];
        if ($id === null) {
            $ctx->db->run('INSERT INTO forum_groups (name, description, minclassread, minclasswrite, guest_read, sort) VALUES (?, ?, ?, ?, ?, ?)', $values);
            $id = (int) $ctx->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            Audit::log($ctx, 'forum.group.create', "forum-group:{$id} {$name}");
        } else {
            if (!is_array($ctx->db->run('SELECT id FROM forum_groups WHERE id = ?', [$id], 'FETCH'))) return Result::notFound();
            $ctx->db->run('UPDATE forum_groups SET name = ?, description = ?, minclassread = ?, minclasswrite = ?, guest_read = ?, sort = ? WHERE id = ?', [...$values, $id]);
            Audit::log($ctx, 'forum.group.update', "forum-group:{$id} {$name}");
            \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->syncGroupThreads($id));
        }
        return Result::redirect($ctx->baseUrl, $this->trans('forum.saved'));
    }

    private function deleteGroup(Context $ctx): Result
    {
        $id = $ctx->id;
        $group = $id ? $ctx->db->run('SELECT id, name FROM forum_groups WHERE id = ?', [$id], 'FETCH') : false;
        if (!is_array($group)) return Result::notFound();
        if ((int) $ctx->db->run('SELECT COUNT(*) FROM forum_forums WHERE group_id = ?', [$id], 'COUNT') > 0) {
            return Result::redirect($ctx->baseUrl, $this->trans('forum.group.has.sections'), 'danger');
        }
        if ((int) $ctx->db->run('SELECT COUNT(*) FROM forum_groups', null, 'COUNT') <= 1) {
            return Result::redirect($ctx->baseUrl, $this->trans('forum.group.last'), 'danger');
        }
        $ctx->db->run('DELETE FROM forum_groups WHERE id = ?', [$id]);
        Audit::log($ctx, 'forum.group.delete', "forum-group:{$id} {$group['name']}");
        return Result::redirect($ctx->baseUrl, $this->trans('forum.deleted'));
    }

    private function sectionForm(Context $ctx, ?int $id, array $errors = []): Result
    {
        $section = ['id' => null, 'group_id' => '', 'name' => '', 'slug' => '', 'description' => '', 'minclassread' => 1, 'minclasswrite' => 1, 'guest_read' => 'yes', 'allow_new_topics' => 'yes', 'sort' => 0];
        if ($id !== null) {
            $row = $ctx->db->run('SELECT * FROM forum_forums WHERE id = ?', [$id], 'FETCH');
            if (!is_array($row)) return Result::notFound();
            $section = $row;
        }
        if ($ctx->isPost()) $section = array_merge($section, array_intersect_key($ctx->post, array_flip(['group_id', 'name', 'slug', 'description', 'minclassread', 'minclasswrite', 'guest_read', 'allow_new_topics', 'sort'])));
        return Result::view('sections/community-forums.latte', [
            'mode' => 'section-form', 'formAction' => $this->formAction($ctx, 'save-section', $id),
            'section' => $section, 'groups' => $this->groups($ctx), 'roles' => $this->roles($ctx), 'errors' => $errors,
        ]);
    }

    private function saveSection(Context $ctx): Result
    {
        $id = $ctx->id;
        $groupId = filter_var($ctx->str('group_id'), FILTER_VALIDATE_INT);
        $name = $ctx->str('name');
        $slug = self::slug($ctx->str('slug') ?: $name);
        $description = $ctx->str('description');
        $read = $this->roleValue($ctx, 'minclassread');
        $write = $this->roleValue($ctx, 'minclasswrite');
        $guest = $ctx->str('guest_read');
        $allowNewTopics = $ctx->str('allow_new_topics');
        $sort = filter_var($ctx->str('sort'), FILTER_VALIDATE_INT);
        $errors = [];
        if ($name === '' || mb_strlen($name) > 60) $errors[] = $this->trans('forum.error.name');
        if (mb_strlen($description) > 200) $errors[] = $this->trans('forum.error.description');
        if ($groupId === false || !is_array($ctx->db->run('SELECT id FROM forum_groups WHERE id = ?', [$groupId], 'FETCH'))) $errors[] = $this->trans('forum.error.group');
        if ($slug === '' || strlen($slug) > 100) $errors[] = $this->trans('forum.error.slug');
        elseif ((int) $ctx->db->run('SELECT COUNT(*) FROM forum_forums WHERE slug = ? AND id <> ?', [$slug, $id ?? 0], 'COUNT') > 0) $errors[] = $this->trans('forum.error.slug.duplicate');
        if ($read === null || $write === null) $errors[] = $this->trans('forum.error.role');
        if (!in_array($guest, ['yes', 'no'], true)) $errors[] = $this->trans('forum.error.access');
        if (!in_array($allowNewTopics, ['yes', 'no'], true)) $errors[] = $this->trans('forum.error.new.topics');
        if ($sort === false || $sort < 0 || $sort > 255) $errors[] = $this->trans('forum.error.sort');
        if ($errors !== []) return $this->sectionForm($ctx, $id, $errors);

        $values = [$groupId, $name, $slug, $description === '' ? null : $description, $read, $write, $guest, $allowNewTopics, $sort];
        if ($id === null) {
            $ctx->db->run('INSERT INTO forum_forums (group_id, name, slug, description, minclassread, minclasswrite, guest_read, allow_new_topics, category, sort) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?)', $values);
            $id = (int) $ctx->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            Audit::log($ctx, 'forum.section.create', "forum:{$id} {$name}");
        } else {
            if (!is_array($ctx->db->run('SELECT id FROM forum_forums WHERE id = ?', [$id], 'FETCH'))) return Result::notFound();
            $ctx->db->run('UPDATE forum_forums SET group_id = ?, name = ?, slug = ?, description = ?, minclassread = ?, minclasswrite = ?, guest_read = ?, allow_new_topics = ?, sort = ? WHERE id = ?', [...$values, $id]);
            Audit::log($ctx, 'forum.section.update', "forum:{$id} {$name}");
            \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->syncForumThreads($id));
        }
        return Result::redirect($ctx->baseUrl, $this->trans('forum.saved'));
    }

    private function deleteSection(Context $ctx): Result
    {
        $id = $ctx->id;
        $section = $id ? $ctx->db->run('SELECT id, name FROM forum_forums WHERE id = ?', [$id], 'FETCH') : false;
        if (!is_array($section)) return Result::notFound();
        if ((int) $ctx->db->run('SELECT COUNT(*) FROM forum_topics WHERE forumid = ?', [$id], 'COUNT') > 0) {
            return Result::redirect($ctx->baseUrl, $this->trans('forum.section.has.topics'), 'danger');
        }
        $ctx->db->run('DELETE FROM forum_forums WHERE id = ?', [$id]);
        Audit::log($ctx, 'forum.section.delete', "forum:{$id} {$section['name']}");
        return Result::redirect($ctx->baseUrl, $this->trans('forum.deleted'));
    }

    private function topicForm(Context $ctx, ?int $id, array $errors = []): Result
    {
        $topic = $id ? $ctx->db->run('SELECT * FROM forum_topics WHERE id = ?', [$id], 'FETCH') : false;
        if (!is_array($topic)) return Result::notFound();
        if ($ctx->isPost()) $topic = array_merge($topic, array_intersect_key($ctx->post, array_flip(['subject', 'forumid', 'locked', 'sticky', 'minclassread', 'minclasswrite', 'guest_read'])));
            if ($ctx->isPost()) {
                $topic = array_merge($topic, array_intersect_key($ctx->post, array_flip(['subject', 'forumid', 'locked', 'sticky', 'minclassread', 'minclasswrite', 'guest_read'])));
                foreach (['minclassread', 'minclasswrite'] as $key) {
                    if (($topic[$key] ?? null) === 'inherit' || ($topic[$key] ?? null) === '') $topic[$key] = null;
                }
            }
        return Result::view('sections/community-forums.latte', [
            'mode' => 'topic-form', 'formAction' => $this->formAction($ctx, 'save-topic', $id),
            'topic' => $topic, 'sections' => $this->sections($ctx), 'roles' => $this->roles($ctx), 'errors' => $errors,
        ]);
    }

    private function saveTopic(Context $ctx): Result
    {
        $id = $ctx->id;
        if (!$id || !is_array($ctx->db->run('SELECT id FROM forum_topics WHERE id = ?', [$id], 'FETCH'))) return Result::notFound();
        $subject = $ctx->str('subject');
        $forumId = filter_var($ctx->str('forumid'), FILTER_VALIDATE_INT);
        $locked = $ctx->str('locked');
        $sticky = $ctx->str('sticky');
        $read = $this->optionalRoleValue($ctx, 'minclassread');
        $write = $this->optionalRoleValue($ctx, 'minclasswrite');
        $guest = $ctx->str('guest_read');
        $errors = [];
        if ($subject === '' || mb_strlen($subject) > 260) $errors[] = $this->trans('forum.error.topic.title');
        if ($forumId === false || !is_array($ctx->db->run('SELECT id FROM forum_forums WHERE id = ?', [$forumId], 'FETCH'))) $errors[] = $this->trans('forum.error.section');
        if (!in_array($locked, ['yes', 'no'], true) || !in_array($sticky, ['yes', 'no'], true)) $errors[] = $this->trans('forum.error.topic.state');
        if ($read === false || $write === false) $errors[] = $this->trans('forum.error.role');
        if (!in_array($guest, ['inherit', 'yes', 'no'], true)) $errors[] = $this->trans('forum.error.access');
        if ($errors !== []) return $this->topicForm($ctx, $id, $errors);

        $ctx->db->run('UPDATE forum_topics SET subject = ?, forumid = ?, locked = ?, sticky = ?, minclassread = ?, minclasswrite = ?, guest_read = ? WHERE id = ?', [$subject, $forumId, $locked, $sticky, $read, $write, $guest, $id]);
        Audit::log($ctx, 'forum.topic.update', "topic:{$id} {$subject}");
        \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->syncThread($id));
        return Result::redirect($ctx->baseUrl, $this->trans('forum.saved'));
    }

    private function deleteTopic(Context $ctx): Result
    {
        $id = $ctx->id;
        $topic = $id ? $ctx->db->run('SELECT subject FROM forum_topics WHERE id = ?', [$id], 'FETCH') : false;
        if (!is_array($topic)) return Result::notFound();
        $ctx->db->begin();
        (new \JH\Attachment\AttachmentService($ctx->db))->deleteForForumTopic($id);
        $ctx->db->run('DELETE FROM forum_readposts WHERE topicid = ?', [$id]);
        $ctx->db->run('DELETE FROM forum_posts WHERE topicid = ?', [$id]);
        $ctx->db->run('DELETE FROM forum_topics WHERE id = ?', [$id]);
        Audit::log($ctx, 'forum.topic.delete', "topic:{$id} {$topic['subject']}");
        $ctx->db->commit();
        \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->delete(\JH\Search\ContentSearch::TYPE_THREAD, $id));
        return Result::redirect($ctx->baseUrl, $this->trans('forum.deleted'));
    }

    private function roles(Context $ctx): array
    {
        return $ctx->db->run('SELECT id, name FROM roles ORDER BY id', null, 'ALL') ?: [];
    }

    private function groups(Context $ctx): array
    {
        return $ctx->db->run('SELECT id, name FROM forum_groups ORDER BY sort, name, id', null, 'ALL') ?: [];
    }

    private function sections(Context $ctx): array
    {
        return $ctx->db->run('SELECT f.id, f.name, g.name AS group_name FROM forum_forums f JOIN forum_groups g ON g.id = f.group_id ORDER BY g.sort, g.name, f.sort, f.name', null, 'ALL') ?: [];
    }

    private function roleValue(Context $ctx, string $field): ?int
    {
        $value = filter_var($ctx->str($field), FILTER_VALIDATE_INT);
            if ($value === false || $value < 0 || $value > 255) return null;
        return is_array($ctx->db->run('SELECT id FROM roles WHERE id = ?', [$value], 'FETCH')) ? $value : null;
    }

    private function optionalRoleValue(Context $ctx, string $field): int|null|false
    {
        $raw = $ctx->str($field);
        if ($raw === '' || $raw === 'inherit') return null;
        $value = filter_var($raw, FILTER_VALIDATE_INT);
            if ($value === false || $value < 0 || $value > 255) return false;
        return is_array($ctx->db->run('SELECT id FROM roles WHERE id = ?', [$value], 'FETCH')) ? $value : false;
    }

    private function formAction(Context $ctx, string $action, ?int $id): string
    {
        return rtrim($ctx->baseUrl, '/') . '/' . $action . ($id === null ? '' : '/' . $id) . '/';
    }

    private static function slug(string $value): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        $slug = strtolower((string) ($ascii === false ? $value : $ascii));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        return preg_match('/^\d+$/', $slug) === 1 ? 'forum-' . $slug : $slug;
    }

    private function trans(string $key, array $parameters = []): string
    {
        return \JH\Language::service()->trans($key, $parameters, 'staff');
    }
}
