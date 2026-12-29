<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use JH\User\Achievement;

final class AchievementsSection extends Section
{
    public function key(): string
    {
        return 'achievements';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('achievement.manage.title', [], 'staff');
    }

    public function permission(): string
    {
        return 'staff.achievements.manage';
    }

    public function group(): string
    {
        return \JH\Language::service()->trans('group.community', [], 'staff');
    }

    public function description(): string
    {
        return \JH\Language::service()->trans('achievement.manage.description', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-award-fill';
    }

    public function order(): int
    {
        return 45;
    }

    public function summary(Context $ctx): ?string
    {
        $count = (int) $ctx->db->run('SELECT COUNT(*) FROM achievements WHERE enabled = 1', null, 'COUNT');
        return \JH\Language::service()->trans('achievement.manage.summary', ['%count%' => $count], 'staff');
    }

    public function permissions(): array
    {
        return [$this->permission() => \JH\Language::service()->trans('achievement.manage.permission', [], 'staff')];
    }

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list' => $this->dashboard($ctx),
            'new-task' => $this->taskForm($ctx, null),
            'edit-task' => $this->taskForm($ctx, $ctx->id),
            'save-task' => $ctx->isPost() ? $this->saveTask($ctx) : Result::notFound(),
            'delete-task' => $ctx->isPost() ? $this->deleteTask($ctx) : Result::notFound(),
            'new-task-type' => $this->taskTypeForm($ctx, null),
            'edit-task-type' => $this->taskTypeForm($ctx, $ctx->id),
            'save-task-type' => $ctx->isPost() ? $this->saveTaskType($ctx) : Result::notFound(),
            'delete-task-type' => $ctx->isPost() ? $this->deleteTaskType($ctx) : Result::notFound(),
            'new-achievement' => $this->achievementForm($ctx, null),
            'edit-achievement' => $this->achievementForm($ctx, $ctx->id),
            'save-achievement' => $ctx->isPost() ? $this->saveAchievement($ctx) : Result::notFound(),
            'delete-achievement' => $ctx->isPost() ? $this->deleteAchievement($ctx) : Result::notFound(),
            'new-category' => $this->categoryForm($ctx, null),
            'edit-category' => $this->categoryForm($ctx, $ctx->id),
            'save-category' => $ctx->isPost() ? $this->saveCategory($ctx) : Result::notFound(),
            'delete-category' => $ctx->isPost() ? $this->deleteCategory($ctx) : Result::notFound(),
            default => Result::notFound(),
        };
    }

    private function dashboard(Context $ctx, ?string $message = null, string $messageType = 'success'): Result
    {
        return Result::view('sections/achievements.latte', [
            'mode' => 'list',
            'categories' => Achievement::categories($ctx->db),
            'tasks' => Achievement::tasks($ctx->db),
            'achievements' => Achievement::definitions($ctx->db),
            'taskTypes' => Achievement::taskTypes($ctx->db),
            'message' => $message,
            'messageType' => $messageType,
            'errors' => [],
        ]);
    }

    private function taskForm(Context $ctx, ?int $id, array $errors = [], ?array $submitted = null): Result
    {
        $task = [
            'id' => null,
            'task_key' => '',
            'name' => '',
            'description' => '',
            'task_type' => 'torrent_uploads',
            'target_value' => '100',
            'enabled' => 1,
        ];
        if ($id !== null) {
            $existing = Achievement::task($id, $ctx->db);
            if ($existing === null) {
                return Result::notFound();
            }
            $task = $existing;
        }
        if ($submitted !== null) {
            $task = array_merge($task, $submitted);
        }
        return Result::view('sections/achievements.latte', [
            'mode' => 'task-form',
            'task' => $task,
            'taskTypes' => Achievement::taskTypes($ctx->db, true),
            'errors' => $errors,
            'formAction' => $this->formAction($ctx, 'save-task', $id),
        ]);
    }

    private function saveTask(Context $ctx): Result
    {
        $id = $ctx->id;
        $key = strtolower(trim($ctx->str('task_key')));
        $name = trim($ctx->str('name'));
        $description = trim($ctx->str('description'));
        $type = $ctx->str('task_type');
        $target = trim($ctx->str('target_value'));
        $enabled = $ctx->str('enabled') === '1' ? 1 : 0;
        $errors = [];

        if (preg_match('/^[a-z][a-z0-9_-]{0,47}$/', $key) !== 1) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task.key', [], 'staff');
        }
        if ($name === '' || \mb_strlen($name) > 80) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task.name', [], 'staff');
        }
        if (\mb_strlen($description) > 500) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task.description', [], 'staff');
        }
        $availableTypes = Achievement::taskTypes($ctx->db, true);
        if (!isset($availableTypes[$type])) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task.type', [], 'staff');
        }
        if ($type === 'special_date_login') {
            if (!preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $target)) {
                $errors[] = \JH\Language::service()->trans('achievement.error.task.target_date', [], 'staff');
            }
        } else {
            $numVal = filter_var($target, FILTER_VALIDATE_INT);
            if ($numVal === false || $numVal < 1 || $numVal > 1000000000) {
                $errors[] = \JH\Language::service()->trans('achievement.error.task.target_number', [], 'staff');
            }
        }

        $duplicate = $ctx->db->run('SELECT id FROM achievement_tasks WHERE task_key = ? AND id <> ?', [$key, $id ?? 0], 'FETCH');
        if (\is_array($duplicate)) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task.duplicate', [], 'staff');
        }

        $submitted = [
            'task_key' => $key,
            'name' => $name,
            'description' => $description,
            'task_type' => $type,
            'target_value' => $target,
            'enabled' => $enabled,
        ];
        if ($errors !== []) {
            return $this->taskForm($ctx, $id, $errors, $submitted);
        }

        if ($id === null) {
            $ctx->db->run(
                'INSERT INTO achievement_tasks (task_key, name, description, task_type, target_value, enabled) VALUES (?, ?, ?, ?, ?, ?)',
                [$key, $name, $description, $type, $target, $enabled]
            );
            $id = (int) $ctx->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            Audit::log($ctx, 'achievement.task.create', 'achievement-task:' . $id . ' ' . $key, ['name' => $name, 'type' => $type, 'target' => $target]);
        } else {
            $ctx->db->run(
                'UPDATE achievement_tasks SET task_key = ?, name = ?, description = ?, task_type = ?, target_value = ?, enabled = ? WHERE id = ?',
                [$key, $name, $description, $type, $target, $enabled, $id]
            );
            Audit::log($ctx, 'achievement.task.update', 'achievement-task:' . $id . ' ' . $key, ['name' => $name, 'type' => $type, 'target' => $target, 'enabled' => $enabled]);
        }
        return $this->dashboard($ctx, \JH\Language::service()->trans('achievement.task.saved', [], 'staff'));
    }

    private function deleteTask(Context $ctx): Result
    {
        $id = $ctx->id;
        if ($id === null) {
            return Result::notFound();
        }
        $task = Achievement::task($id, $ctx->db);
        if ($task === null) {
            return Result::notFound();
        }
        $used = (int) $ctx->db->run('SELECT COUNT(*) FROM achievements WHERE task_id = ?', [$id], 'COUNT');
        if ($used > 0) {
            return $this->dashboard($ctx, \JH\Language::service()->trans('achievement.task.in_use', [], 'staff'), 'warning');
        }
        $ctx->db->run('DELETE FROM achievement_tasks WHERE id = ?', [$id]);
        Audit::log($ctx, 'achievement.task.delete', 'achievement-task:' . $id . ' ' . $task['task_key']);
        return $this->dashboard($ctx, \JH\Language::service()->trans('achievement.task.deleted', [], 'staff'));
    }

    private function categoryForm(Context $ctx, ?int $id, array $errors = [], ?array $submitted = null): Result
    {
        $category = ['id' => null, 'category_key' => '', 'name' => '', 'sort_order' => 0, 'enabled' => 1, 'reputation_points' => 0];
        if ($id !== null) {
            $existing = $ctx->db->run('SELECT * FROM achievement_categories WHERE id = ?', [$id], 'FETCH');
            if (!\is_array($existing)) {
                return Result::notFound();
            }
            $category = $existing + $category;
        }
        if ($submitted !== null) {
            $category = array_merge($category, $submitted);
        }
        return Result::view('sections/achievements.latte', [
            'mode' => 'category-form',
            'category' => $category,
            'errors' => $errors,
            'formAction' => $this->formAction($ctx, 'save-category', $id),
        ]);
    }

    private function saveCategory(Context $ctx): Result
    {
        $id = $ctx->id;
        $key = strtolower(trim($ctx->str('category_key')));
        $name = trim($ctx->str('name'));
        $sort = filter_var($ctx->str('sort_order'), FILTER_VALIDATE_INT);
        $enabled = $ctx->str('enabled') === '1' ? 1 : 0;
        $reward = filter_var($ctx->str('reputation_points') === '' ? '0' : $ctx->str('reputation_points'), FILTER_VALIDATE_INT);
        $errors = [];

        if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $key) !== 1) {
            $errors[] = \JH\Language::service()->trans('achievement.error.category.key', [], 'staff');
        }
        if ($name === '' || \mb_strlen($name) > 48) {
            $errors[] = \JH\Language::service()->trans('achievement.error.category.name', [], 'staff');
        }
        if ($sort === false || $sort < 0 || $sort > 65535) {
            $errors[] = \JH\Language::service()->trans('achievement.error.category.sort', [], 'staff');
        }
        if ($reward === false || $reward < 0 || $reward > 100000) {
            $errors[] = \JH\Language::service()->trans('achievement.error.category.reward', [], 'staff');
        }
        if ($errors !== []) {
            return $this->categoryForm($ctx, $id, $errors, compact('key', 'name', 'sort', 'enabled') + ['category_key' => $key, 'sort_order' => $sort === false ? '' : $sort, 'reputation_points' => $ctx->str('reputation_points')]);
        }

        $duplicate = $ctx->db->run('SELECT id FROM achievement_categories WHERE category_key = ? AND id <> ?', [$key, $id ?? 0], 'FETCH');
        if (\is_array($duplicate)) {
            return $this->categoryForm($ctx, $id, [\JH\Language::service()->trans('achievement.error.category.duplicate', [], 'staff')], [
                'category_key' => $key, 'name' => $name, 'sort_order' => $sort, 'enabled' => $enabled, 'reputation_points' => $reward,
            ]);
        }

        if ($id === null) {
            $ctx->db->run('INSERT INTO achievement_categories (category_key, name, sort_order, enabled, reputation_points) VALUES (?, ?, ?, ?, ?)', [$key, $name, $sort, $enabled, $reward]);
            $id = (int) $ctx->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            Audit::log($ctx, 'achievement.category.create', 'achievement-category:' . $id . ' ' . $key, ['name' => $name, 'reputation_points' => $reward]);
        } else {
            $ctx->db->run('UPDATE achievement_categories SET category_key = ?, name = ?, sort_order = ?, enabled = ?, reputation_points = ? WHERE id = ?', [$key, $name, $sort, $enabled, $reward, $id]);
            Audit::log($ctx, 'achievement.category.update', 'achievement-category:' . $id . ' ' . $key, ['name' => $name, 'reputation_points' => $reward]);
        }
        return $this->dashboard($ctx, \JH\Language::service()->trans('achievement.saved', [], 'staff'));
    }

    private function deleteCategory(Context $ctx): Result
    {
        $id = $ctx->id;
        if ($id === null) {
            return Result::notFound();
        }
        $category = $ctx->db->run('SELECT category_key, name FROM achievement_categories WHERE id = ?', [$id], 'FETCH');
        if (!\is_array($category)) {
            return Result::notFound();
        }
        $used = (int) $ctx->db->run('SELECT COUNT(*) FROM achievements WHERE category_id = ?', [$id], 'COUNT');
        if ($used > 0) {
            return $this->dashboard($ctx, \JH\Language::service()->trans('achievement.category.in_use', [], 'staff'), 'warning');
        }
        $ctx->db->run('DELETE FROM achievement_categories WHERE id = ?', [$id]);
        Audit::log($ctx, 'achievement.category.delete', 'achievement-category:' . $id . ' ' . $category['category_key']);
        return $this->dashboard($ctx, \JH\Language::service()->trans('achievement.deleted', [], 'staff'));
    }

    private function achievementForm(Context $ctx, ?int $id, array $errors = [], ?array $submitted = null): Result
    {
        $achievement = ['id' => null, 'category_id' => '', 'task_id' => '', 'name' => '', 'description' => '', 'enabled' => 1];
        if ($id !== null) {
            $existing = $ctx->db->run('SELECT id, category_id, task_id, name, description, enabled FROM achievements WHERE id = ?', [$id], 'FETCH');
            if (!\is_array($existing)) {
                return Result::notFound();
            }
            $achievement = $existing;
        }
        if ($submitted !== null) {
            $achievement = array_merge($achievement, $submitted);
        }
        return Result::view('sections/achievements.latte', [
            'mode' => 'achievement-form',
            'achievement' => $achievement,
            'categories' => Achievement::categories($ctx->db),
            'tasks' => Achievement::tasks($ctx->db),
            'errors' => $errors,
            'formAction' => $this->formAction($ctx, 'save-achievement', $id),
        ]);
    }

    private function saveAchievement(Context $ctx): Result
    {
        $id = $ctx->id;
        $categoryId = filter_var($ctx->str('category_id'), FILTER_VALIDATE_INT);
        $taskId = filter_var($ctx->str('task_id'), FILTER_VALIDATE_INT);
        $name = trim($ctx->str('name'));
        $description = trim($ctx->str('description'));
        $enabled = $ctx->str('enabled') === '1' ? 1 : 0;
        $errors = [];

        if ($categoryId === false || !\is_array($ctx->db->run('SELECT id FROM achievement_categories WHERE id = ? AND enabled = 1', [$categoryId], 'FETCH'))) {
            $errors[] = \JH\Language::service()->trans('achievement.error.category.required', [], 'staff');
        }
        if ($taskId === false || !\is_array($ctx->db->run('SELECT id FROM achievement_tasks WHERE id = ? AND enabled = 1', [$taskId], 'FETCH'))) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task.required', [], 'staff');
        }
        if ($name === '' || \mb_strlen($name) > 80) {
            $errors[] = \JH\Language::service()->trans('achievement.error.name', [], 'staff');
        }
        if (\mb_strlen($description) > 500) {
            $errors[] = \JH\Language::service()->trans('achievement.error.description', [], 'staff');
        }
        $submitted = [
            'category_id' => $categoryId === false ? '' : $categoryId,
            'task_id' => $taskId === false ? '' : $taskId,
            'name' => $name,
            'description' => $description,
            'enabled' => $enabled,
        ];
        if ($errors !== []) {
            return $this->achievementForm($ctx, $id, $errors, $submitted);
        }

        if ($id === null) {
            $ctx->db->run(
                'INSERT INTO achievements (category_id, task_id, name, description, enabled) VALUES (?, ?, ?, ?, ?)',
                [$categoryId, $taskId, $name, $description, $enabled]
            );
            $id = (int) $ctx->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            Audit::log($ctx, 'achievement.create', 'achievement:' . $id . ' ' . $name, ['task_id' => $taskId, 'category_id' => $categoryId]);
        } else {
            $ctx->db->run(
                'UPDATE achievements SET category_id = ?, task_id = ?, name = ?, description = ?, enabled = ? WHERE id = ?',
                [$categoryId, $taskId, $name, $description, $enabled, $id]
            );
            Audit::log($ctx, 'achievement.update', 'achievement:' . $id . ' ' . $name, ['task_id' => $taskId, 'category_id' => $categoryId, 'enabled' => $enabled]);
        }
        return $this->dashboard($ctx, \JH\Language::service()->trans('achievement.saved', [], 'staff'));
    }

    private function deleteAchievement(Context $ctx): Result
    {
        $id = $ctx->id;
        if ($id === null) {
            return Result::notFound();
        }
        $existing = $ctx->db->run('SELECT id, name FROM achievements WHERE id = ?', [$id], 'FETCH');
        if (!\is_array($existing)) {
            return Result::notFound();
        }
        $ctx->db->run('DELETE FROM user_achievements WHERE achievement_id = ?', [$id]);
        $ctx->db->run('DELETE FROM achievements WHERE id = ?', [$id]);
        Audit::log($ctx, 'achievement.delete', 'achievement:' . $id . ' ' . $existing['name']);
        return $this->dashboard($ctx, \JH\Language::service()->trans('achievement.deleted', [], 'staff'));
    }

    private function taskTypeForm(Context $ctx, ?int $id, array $errors = [], ?array $submitted = null): Result
    {
        $taskType = [
            'id' => null,
            'type_key' => '',
            'name' => '',
            'description' => '',
            'unit' => '',
            'tracking_mode' => 'counter',
            'placeholder' => '1',
            'enabled' => 1,
        ];
        if ($id !== null) {
            $existing = Achievement::taskType($id, $ctx->db);
            if ($existing === null) {
                return Result::notFound();
            }
            $taskType = $existing;
        }
        if ($submitted !== null) {
            $taskType = array_merge($taskType, $submitted);
        }
        return Result::view('sections/achievements.latte', [
            'mode' => 'task-type-form',
            'taskType' => $taskType,
            'trackingModes' => [
                'counter' => 'Counter (Tracked by custom/future module via Achievement::track)',
                'event' => 'Event Count (Count of events logged in achievement_events)',
                'builtin' => 'Built-in (System calculated)',
                'date' => 'Date Check (MM-DD on login/visit)',
            ],
            'errors' => $errors,
            'formAction' => $this->formAction($ctx, 'save-task-type', $id),
        ]);
    }

    private function saveTaskType(Context $ctx): Result
    {
        $id = $ctx->id;
        $key = strtolower(trim($ctx->str('type_key')));
        $name = trim($ctx->str('name'));
        $description = trim($ctx->str('description'));
        $unit = trim($ctx->str('unit'));
        $mode = $ctx->str('tracking_mode');
        $placeholder = trim($ctx->str('placeholder'));
        $enabled = $ctx->str('enabled') === '1' ? 1 : 0;
        $errors = [];

        if (preg_match('/^[a-z][a-z0-9_-]{0,47}$/', $key) !== 1) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task_type.key', [], 'staff');
        }
        if ($name === '' || \mb_strlen($name) > 80) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task_type.name', [], 'staff');
        }
        if (\mb_strlen($description) > 500) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task_type.description', [], 'staff');
        }
        if (!in_array($mode, ['counter', 'event', 'builtin', 'date'], true)) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task_type.mode', [], 'staff');
        }
        if (\mb_strlen($unit) > 32) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task_type.unit', [], 'staff');
        }
        if (\mb_strlen($placeholder) > 64) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task_type.placeholder', [], 'staff');
        }

        $duplicate = $ctx->db->run('SELECT id FROM achievement_task_types WHERE type_key = ? AND id <> ?', [$key, $id ?? 0], 'FETCH');
        if (\is_array($duplicate)) {
            $errors[] = \JH\Language::service()->trans('achievement.error.task_type.duplicate', [], 'staff');
        }

        $submitted = [
            'type_key' => $key,
            'name' => $name,
            'description' => $description,
            'unit' => $unit,
            'tracking_mode' => $mode,
            'placeholder' => $placeholder,
            'enabled' => $enabled,
        ];
        if ($errors !== []) {
            return $this->taskTypeForm($ctx, $id, $errors, $submitted);
        }

        if ($id === null) {
            $ctx->db->run(
                'INSERT INTO achievement_task_types (type_key, name, description, unit, tracking_mode, placeholder, enabled) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$key, $name, $description, $unit, $mode, $placeholder, $enabled]
            );
            $id = (int) $ctx->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            Audit::log($ctx, 'achievement.task_type.create', 'achievement-task-type:' . $id . ' ' . $key, ['name' => $name, 'mode' => $mode]);
        } else {
            $ctx->db->run(
                'UPDATE achievement_task_types SET type_key = ?, name = ?, description = ?, unit = ?, tracking_mode = ?, placeholder = ?, enabled = ? WHERE id = ?',
                [$key, $name, $description, $unit, $mode, $placeholder, $enabled, $id]
            );
            Audit::log($ctx, 'achievement.task_type.update', 'achievement-task-type:' . $id . ' ' . $key, ['name' => $name, 'mode' => $mode, 'enabled' => $enabled]);
        }
        return $this->dashboard($ctx, \JH\Language::service()->trans('achievement.task_type.saved', [], 'staff'));
    }

    private function deleteTaskType(Context $ctx): Result
    {
        $id = $ctx->id;
        if ($id === null) {
            return Result::notFound();
        }
        $taskType = Achievement::taskType($id, $ctx->db);
        if ($taskType === null) {
            return Result::notFound();
        }
        $key = (string) $taskType['type_key'];
        $used = (int) $ctx->db->run('SELECT COUNT(*) FROM achievement_tasks WHERE task_type = ?', [$key], 'COUNT');
        if ($used > 0) {
            return $this->dashboard($ctx, \JH\Language::service()->trans('achievement.task_type.in_use', [], 'staff'), 'warning');
        }
        $ctx->db->run('DELETE FROM achievement_task_types WHERE id = ?', [$id]);
        Audit::log($ctx, 'achievement.task_type.delete', 'achievement-task-type:' . $id . ' ' . $key);
        return $this->dashboard($ctx, \JH\Language::service()->trans('achievement.task_type.deleted', [], 'staff'));
    }

    private function formAction(Context $ctx, string $action, ?int $id): string
    {
        return rtrim($ctx->baseUrl, '/') . '/' . $action . ($id === null ? '' : '/' . $id) . '/';
    }
}
