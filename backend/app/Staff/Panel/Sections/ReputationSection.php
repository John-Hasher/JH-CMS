<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use JH\User\Reputation;

final class ReputationSection extends Section
{
    public function key(): string
    {
        return 'reputation';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('reputation.manage.title', [], 'staff');
    }

    public function permission(): string
    {
        return 'staff.reputation.manage';
    }

    public function group(): string
    {
        return \JH\Language::service()->trans('group.community', [], 'staff');
    }

    public function description(): string
    {
        return \JH\Language::service()->trans('reputation.manage.description', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-star-fill';
    }

    public function order(): int
    {
        return 44;
    }

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list' => $this->dashboard($ctx),
            'save' => $ctx->isPost() ? $this->saveSettings($ctx) : Result::notFound(),
            'remove-points' => $ctx->isPost() ? $this->removePoints($ctx) : Result::notFound(),
            'save-rewards' => $ctx->isPost() ? $this->saveCategoryRewards($ctx) : Result::notFound(),
            default => Result::notFound(),
        };
    }

    public function permissions(): array
    {
        return [
            $this->permission() => \JH\Language::service()->trans('reputation.manage.permission', [], 'staff'),
        ];
    }

    private function dashboard(Context $ctx): Result
    {
        $config = Config::siteConfig();
        $rules = [];
        foreach (Reputation::rules() as $action => $rule) {
            $rules[] = [
                'action' => (string) $action,
                'points' => (string) ($rule['points'] ?? 0),
                'daily_cap' => isset($rule['daily_cap']) ? (string) $rule['daily_cap'] : '',
                'enabled' => ($rule['enabled'] ?? true) === true,
                'remove' => false,
            ] + $this->ruleMeta((string) $action);
        }
        for ($i = 0; $i < 3; $i++) {
            $rules[] = ['action' => '', 'points' => '', 'daily_cap' => '', 'enabled' => true, 'remove' => false];
        }
        $levels = [];
        foreach ($config['reputation_levels'] ?? Reputation::LEVELS as $threshold => $title) {
            $levels[] = ['threshold' => (string) $threshold, 'title' => (string) $title];
        }
        for ($i = 0; $i < 3; $i++) {
            $levels[] = ['threshold' => '', 'title' => ''];
        }
        return Result::view('sections/reputation.latte', [
            'categories' => $this->categoryRewards($ctx),
            'rules' => $rules,
            'levels' => $levels,
            'errors' => [],
            'submitted' => false,
        ]);
    }

    /** Achievement categories with their reputation reward (0 = no reward). */
    private function categoryRewards(Context $ctx): array
    {
        try {
            $rows = $ctx->db->run('SELECT id, name, reputation_points FROM achievement_categories ORDER BY sort_order, name', null, 'ALL');
        } catch (\Throwable) {
            return [];
        }
        return \is_array($rows) ? $rows : [];
    }

    /** Readable name and origin of a rule. */
    private function ruleMeta(string $action): array
    {
        $translator = \JH\Language::service();
        $key = 'reputation.action.' . $action;
        $label = $translator->trans($key, [], 'staff');
        return [
            'label' => $label === $key ? $action : $label,
            'known' => isset(Reputation::STAT_RULES[$action]),
        ];
    }

    private function saveCategoryRewards(Context $ctx): Result
    {
        $posted = $ctx->post['rewards'] ?? [];
        $known = [];
        foreach ($this->categoryRewards($ctx) as $row) {
            $known[(int) $row['id']] = (int) $row['reputation_points'];
        }
        $changes = [];
        foreach (\is_array($posted) ? $posted : [] as $id => $value) {
            $points = filter_var($value, FILTER_VALIDATE_INT);
            if (!isset($known[(int) $id]) || $points === false || $points < 0 || $points > 100000) {
                return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('reputation.award.invalid', [], 'staff'), 'danger');
            }
            if ($known[(int) $id] !== $points) {
                $changes[(int) $id] = $points;
            }
        }
        if ($changes === []) {
            return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('reputation.manage.no_changes', [], 'staff'));
        }
        $ctx->db->begin();
        foreach ($changes as $id => $points) {
            $ctx->db->run('UPDATE achievement_categories SET reputation_points = ? WHERE id = ?', [$points, $id], 'EXEC');
        }
        Audit::log($ctx, 'reputation.category_rewards.update', 'reputation', ['changes' => $changes]);
        $ctx->db->commit();
        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('reputation.manage.saved', [], 'staff'));
    }

    private function saveSettings(Context $ctx): Result
    {
        $postedRules = $ctx->post['rules'] ?? [];
        $postedLevels = $ctx->post['levels'] ?? [];
        $errors = [];
        $rules = [];
        $levels = [];

        if (!\is_array($postedRules) || !\is_array($postedLevels)) {
            return $this->formError($ctx, [], [], ['Invalid reputation settings submitted.']);
        }

        foreach ($postedRules as $row) {
            if (!\is_array($row)) {
                $errors[] = 'Each rule must be a row of fields.';
                continue;
            }
            if (($row['remove'] ?? '0') === '1') {
                continue;
            }
            $action = strtolower(trim((string) ($row['action'] ?? '')));
            $points = filter_var($row['points'] ?? null, FILTER_VALIDATE_INT);
            $rawCap = trim((string) ($row['daily_cap'] ?? ''));
            $cap = $rawCap === '' ? null : filter_var($rawCap, FILTER_VALIDATE_INT);
            if ($action === '' && ($points === false || $points === null) && $rawCap === '') {
                continue;
            }
            if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $action) !== 1) {
                $errors[] = 'Rule names must start with a letter and use only letters, digits, and underscores (maximum 40 characters).';
                continue;
            }
            if ($points === false || $points === 0 || $points < -100000 || $points > 100000) {
                $errors[] = "{$action}: points must be between -100000 and 100000, excluding 0.";
                continue;
            }
            if ($cap !== null && ($cap === false || $cap < 1 || $cap > 1000000)) {
                $errors[] = "{$action}: daily cap must be blank or between 1 and 1000000.";
                continue;
            }
            if (isset($rules[$action])) {
                $errors[] = "Duplicate rule name: {$action}.";
                continue;
            }
            $rules[$action] = [
                'points' => $points,
                'daily_cap' => $cap,
                'enabled' => ($row['enabled'] ?? '0') === '1',
            ];
        }

        foreach ($postedLevels as $row) {
            if (!\is_array($row)) {
                $errors[] = 'Each level must be a row of fields.';
                continue;
            }
            $rawThreshold = trim((string) ($row['threshold'] ?? ''));
            $title = trim((string) ($row['title'] ?? ''));
            if ($rawThreshold === '' && $title === '') {
                continue;
            }
            $threshold = filter_var($rawThreshold, FILTER_VALIDATE_INT);
            if ($threshold === false || $threshold < 0 || $threshold > 1000000000 || $title === '' || \mb_strlen($title) > 40) {
                $errors[] = 'Level thresholds must be non-negative integers with a title of 1 to 40 characters.';
                continue;
            }
            if (isset($levels[$threshold])) {
                $errors[] = "Duplicate level threshold: {$threshold}.";
                continue;
            }
            $levels[$threshold] = $title;
        }

        if (!isset($levels[0])) {
            $errors[] = 'A level with threshold 0 is required.';
        }
        if ($errors !== []) {
            return $this->formError($ctx, $postedRules, $postedLevels, $errors);
        }
        krsort($levels, SORT_NUMERIC);

        $config = Config::siteConfig();
        $changes = [
            'reputation_rules' => $rules,
            'reputation_levels' => $levels,
        ];
        $bind = [];
        $values = [];
        foreach ($changes as $key => $value) {
            if (($config[$key] ?? null) === $value) {
                continue;
            }
            $values[] = '(?, ?, ?, ?)';
            array_push(
                $bind,
                $key,
                'reputation',
                json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $ctx->userId()
            );
        }
        if ($values === []) {
            return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('reputation.manage.no_changes', [], 'staff'));
        }

        $ctx->db->begin();
        $ctx->db->run(
            'INSERT INTO app_config_settings (setting_key, setting_group, setting_value, updated_by) VALUES '
            . implode(', ', $values)
            . ' ON DUPLICATE KEY UPDATE setting_group = VALUES(setting_group), setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = CURRENT_TIMESTAMP',
            $bind
        );
        Audit::log($ctx, 'reputation.settings.update', 'reputation', ['keys' => array_keys($changes)]);
        $ctx->db->commit();

        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('reputation.manage.saved', [], 'staff'));
    }

    private function removePoints(Context $ctx): Result
    {
        $target = trim($ctx->str('user'));
        $points = filter_var($ctx->str('points'), FILTER_VALIDATE_INT);
        $reason = $ctx->str('reason');
        if ($target === '' || $points === false || $points < 1 || $reason === '' || \mb_strlen($reason) > 500) {
            return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('reputation.adjustment.invalid', [], 'staff'), 'danger');
        }

        $user = ctype_digit($target)
            ? $ctx->db->run('SELECT id, username FROM users WHERE id = ?', [(int) $target], 'FETCH')
            : $ctx->db->run('SELECT id, username FROM users WHERE username = ?', [$target], 'FETCH');
        if (!\is_array($user)) {
            return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('reputation.adjustment.user_missing', [], 'staff'), 'danger');
        }

        $removed = Reputation::removePoints((int) $user['id'], $ctx->userId(), $points, $reason);
        if ($removed <= 0) {
            return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('reputation.adjustment.no_points', [], 'staff'), 'danger');
        }
        Audit::log($ctx, 'reputation.points.remove', 'user:' . (int) $user['id'], ['points' => $removed, 'reason' => $reason]);
        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('reputation.adjustment.removed', ['%points%' => $removed, '%user%' => $user['username']], 'staff'));
    }

    private function formError(Context $ctx, array $rules, array $levels, array $errors): Result
    {
        $ruleRows = [];
        foreach ($rules as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $action = \is_string($row['action'] ?? null) ? $row['action'] : '';
            $ruleRows[] = [
                'action' => $action,
                'points' => \is_scalar($row['points'] ?? null) ? (string) $row['points'] : '',
                'daily_cap' => \is_scalar($row['daily_cap'] ?? null) ? (string) $row['daily_cap'] : '',
                'enabled' => ($row['enabled'] ?? '') === '1' || ($row['enabled'] ?? false) === true,
                'remove' => ($row['remove'] ?? '') === '1',
            ] + ($action === '' ? [] : $this->ruleMeta($action));
        }
        $levelRows = [];
        foreach ($levels as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $levelRows[] = [
                'threshold' => \is_scalar($row['threshold'] ?? null) ? (string) $row['threshold'] : '',
                'title' => \is_string($row['title'] ?? null) ? $row['title'] : '',
            ];
        }
        for ($i = 0; $i < 3; $i++) {
            $ruleRows[] = ['action' => '', 'points' => '', 'daily_cap' => '', 'enabled' => true, 'remove' => false];
            $levelRows[] = ['threshold' => '', 'title' => ''];
        }
        return Result::view('sections/reputation.latte', [
            'categories' => $this->categoryRewards($ctx),
            'rules' => $ruleRows,
            'levels' => $levelRows,
            'errors' => $errors,
            'submitted' => true,
        ]);
    }
}
