<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

final class TaskTypesSection extends Section
{
    public function key(): string
    {
        return 'task-types';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('achievement.task_types.title', [], 'staff');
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
        return \JH\Language::service()->trans('achievement.task_types.description', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-ui-checks-grid';
    }

    public function order(): int
    {
        return 46;
    }

    public function summary(Context $ctx): ?string
    {
        $count = (int) $ctx->db->run('SELECT COUNT(*) FROM achievement_task_types WHERE enabled = 1', null, 'COUNT');
        return $count . ' active types';
    }

    public function permissions(): array
    {
        return [$this->permission() => \JH\Language::service()->trans('achievement.manage.permission', [], 'staff')];
    }

    public function handle(Context $ctx): Result
    {
        $achievements = \JH\Staff\Panel\Panel::BASE . 'achievements/';
        return match ($ctx->action) {
            null, 'list' => Result::view('sections/task-types.latte', [
                'taskTypes' => \JH\User\Achievement::taskTypes($ctx->db),
                'achievementsBase' => $achievements,
            ]),
            'new' => Result::redirect($achievements . 'new-task-type/'),
            'edit' => Result::redirect($achievements . 'edit-task-type/' . ($ctx->id ?? 0) . '/'),
            default => Result::notFound(),
        };
    }
}
