<?php
declare(strict_types=1);

namespace JH\User;

use JH\DB\Dbexec;

final class Achievement
{
    public const array TASK_TYPES = [
        'torrent_uploads' => [
            'name' => 'Upload Torrents',
            'unit' => 'torrents',
            'placeholder' => '100',
        ],
        'post_likes' => [
            'name' => 'Likes Received on a Single Post/Comment',
            'unit' => 'likes',
            'placeholder' => '1000',
        ],
        'special_date_login' => [
            'name' => 'Login / Visit on Special Date (MM-DD)',
            'unit' => 'date (MM-DD)',
            'placeholder' => '12-25',
        ],
        'comment_count' => [
            'name' => 'Post Comments',
            'unit' => 'comments',
            'placeholder' => '50',
        ],
        'forum_topics' => [
            'name' => 'Create Forum Topics',
            'unit' => 'topics',
            'placeholder' => '10',
        ],
        'forum_replies' => [
            'name' => 'Post Forum Replies',
            'unit' => 'replies',
            'placeholder' => '25',
        ],
        'reputation_points' => [
            'name' => 'Reach Reputation Points',
            'unit' => 'points',
            'placeholder' => '500',
        ],
    ];

    /** Task types read from the user_stats counters: task type => [column, name, unit, example target]. */
    public const array STAT_TASK_TYPES = [
        'torrent_downloads' => ['torrent_downloads', 'Download Torrents', 'downloads', '100'],
        'blog_posts' => ['blog_posts', 'Publish Blog Posts', 'posts', '10'],
        'upvotes_received' => ['upvotes_received', 'Receive Upvotes', 'upvotes', '100'],
        'downvotes_received' => ['downvotes_received', 'Receive Downvotes', 'downvotes', '50'],
        'upvotes_given' => ['upvotes_given', 'Give Upvotes', 'upvotes', '100'],
        'downvotes_given' => ['downvotes_given', 'Give Downvotes', 'downvotes', '50'],
        'forum_upvotes_received' => ['forum_upvotes_received', 'Receive Forum Upvotes', 'upvotes', '100'],
        'forum_downvotes_received' => ['forum_downvotes_received', 'Receive Forum Downvotes', 'downvotes', '50'],
        'forum_upvotes_given' => ['forum_upvotes_given', 'Give Forum Upvotes', 'upvotes', '100'],
        'forum_downvotes_given' => ['forum_downvotes_given', 'Give Forum Downvotes', 'downvotes', '50'],
    ];

    public static function categories(?Dbexec $db = null): array
    {
        return ($db ?? new Dbexec(throwOnError: true))->run(
            'SELECT c.*,
                    (SELECT COUNT(*) FROM achievements a WHERE a.category_id = c.id) AS achievement_count
               FROM achievement_categories c ORDER BY c.sort_order, c.name, c.id',
            null,
            'ALL'
        ) ?: [];
    }

    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $taskTypesCache = [];

    public static function taskTypes(?Dbexec $db = null, bool $enabledOnly = false): array
    {
        $cacheKey = $enabledOnly ? 'enabled' : 'all';
        if (isset(self::$taskTypesCache[$cacheKey])) {
            return self::$taskTypesCache[$cacheKey];
        }
        $where = $enabledOnly ? ' WHERE enabled = 1' : '';
        try {
            $rows = ($db ?? new Dbexec(throwOnError: true))->run(
                'SELECT t.id, t.type_key, t.name, t.description, t.unit, t.tracking_mode, t.placeholder, t.enabled,
                        (SELECT COUNT(*) FROM achievement_tasks at WHERE at.task_type = t.type_key) AS task_count
                   FROM achievement_task_types t' . $where . ' ORDER BY t.name, t.id',
                null,
                'ALL'
            );
            if (is_array($rows) && $rows !== []) {
                $indexed = [];
                foreach ($rows as $row) {
                    $indexed[(string) $row['type_key']] = $row;
                }
                return self::$taskTypesCache[$cacheKey] = $indexed;
            }
        } catch (\Throwable) {
        }

        $result = [];
        foreach (self::TASK_TYPES as $key => $meta) {
            $result[$key] = [
                'id' => 0,
                'type_key' => $key,
                'name' => $meta['name'],
                'description' => '',
                'unit' => $meta['unit'],
                'tracking_mode' => $key === 'special_date_login' ? 'date' : 'builtin',
                'placeholder' => $meta['placeholder'],
                'enabled' => 1,
                'task_count' => 0,
            ];
        }
        return self::$taskTypesCache[$cacheKey] = $result;
    }

    public static function taskType(string|int $keyOrId, ?Dbexec $db = null): ?array
    {
        $db ??= new Dbexec(throwOnError: true);
        if (is_int($keyOrId) || ctype_digit((string) $keyOrId)) {
            $row = $db->run('SELECT * FROM achievement_task_types WHERE id = ?', [(int) $keyOrId], 'FETCH');
        } else {
            $row = $db->run('SELECT * FROM achievement_task_types WHERE type_key = ?', [(string) $keyOrId], 'FETCH');
        }
        return is_array($row) ? $row : null;
    }

    public static function tasks(?Dbexec $db = null, bool $enabledOnly = false): array
    {
        $where = $enabledOnly ? ' WHERE t.enabled = 1' : '';
        return ($db ?? new Dbexec(throwOnError: true))->run(
            'SELECT t.id, t.task_key, t.name, t.description, t.task_type, t.target_value, t.enabled,
                    (SELECT COUNT(*) FROM achievements a WHERE a.task_id = t.id) AS achievement_count
               FROM achievement_tasks t' . $where . ' ORDER BY t.name, t.id',
            null,
            'ALL'
        ) ?: [];
    }

    public static function task(int $id, ?Dbexec $db = null): ?array
    {
        $row = ($db ?? new Dbexec(throwOnError: true))->run(
            'SELECT id, task_key, name, description, task_type, target_value, enabled FROM achievement_tasks WHERE id = ?',
            [$id],
            'FETCH'
        );
        return is_array($row) ? $row : null;
    }

    public static function definitions(?Dbexec $db = null, bool $enabledOnly = false): array
    {
        $where = $enabledOnly ? ' WHERE a.enabled = 1 AND c.enabled = 1 AND t.enabled = 1' : '';
        return ($db ?? new Dbexec(throwOnError: true))->run(
            'SELECT a.id, a.category_id, a.task_id, t.task_key, t.name AS task_name, t.task_type, t.target_value,
                    c.category_key, c.name AS category_name,
                    a.name, a.description, a.enabled
               FROM achievements a
               JOIN achievement_categories c ON c.id = a.category_id
               JOIN achievement_tasks t ON t.id = a.task_id'
            . $where . ' ORDER BY c.sort_order, c.name, a.name, a.id',
            null,
            'ALL'
        ) ?: [];
    }

    /** Evaluates progress for a specific task for a user. */
    public static function evaluateTaskProgress(array $task, int $userId, ?Dbexec $db = null): array
    {
        $db ??= new Dbexec(throwOnError: true);
        $type = (string) ($task['task_type'] ?? '');
        $targetVal = trim((string) ($task['target_value'] ?? '1'));

        $current = 0;
        $target = 1;
        $completed = false;
        $progressLabel = '';

        switch ($type) {
            case 'torrent_uploads':
                $target = max(1, (int) $targetVal);
                $current = (int) $db->run("SELECT COUNT(*) FROM torrents WHERE owner = ? AND del = 'no'", [$userId], 'COUNT');
                $completed = $current >= $target;
                $progressLabel = "{$current} / {$target} torrents";
                break;
            case 'torrent_downloads':
                $target = max(1, (int) $targetVal);
                $current = (int) $db->run('SELECT torrent_downloads FROM user_stats WHERE user_id = ?', [$userId], 'COUNT');
                $completed = $current >= $target;
                $progressLabel = "{$current} / {$target} downloads";
                break;

            case 'post_likes':
                $target = max(1, (int) $targetVal);
                $cmtMax = (int) $db->run(
                    'SELECT COALESCE(MAX(cnt), 0) FROM (SELECT COUNT(*) AS cnt FROM cmt_rating r JOIN comments c ON c.id = r.c_id WHERE c.user = ? AND r.stat = 1 GROUP BY c.id) t',
                    [$userId],
                    'COUNT'
                );
                $wallMax = (int) $db->run(
                    'SELECT COALESCE(MAX(cnt), 0) FROM (SELECT COUNT(*) AS cnt FROM wall_rating r JOIN userwall w ON w.id = r.cid WHERE w.uby = ? AND r.stat = 1 GROUP BY w.id) t',
                    [$userId],
                    'COUNT'
                );
                $current = max($cmtMax, $wallMax);
                $completed = $current >= $target;
                $progressLabel = "{$current} / {$target} likes";
                break;

            case 'special_date_login':
                $target = 1;
                $eventKey = 'login_date_' . $targetVal;
                // If today is the special date, ensure event is recorded
                if (date('m-d') === $targetVal) {
                    $year = (int) date('Y');
                    $db->run(
                        'INSERT IGNORE INTO achievement_events (user_id, event_key, reference_id, created_at) VALUES (?, ?, ?, NOW())',
                        [$userId, $eventKey, $year]
                    );
                }
                $hasLoggedIn = (int) $db->run(
                    'SELECT COUNT(*) FROM achievement_events WHERE user_id = ? AND event_key = ?',
                    [$userId, $eventKey],
                    'COUNT'
                ) > 0;
                $current = $hasLoggedIn ? 1 : 0;
                $completed = $hasLoggedIn;
                $progressLabel = $completed ? 'Completed' : 'Login on ' . $targetVal;
                break;

            case 'comment_count':
                $target = max(1, (int) $targetVal);
                $current = (int) $db->run("SELECT COUNT(*) FROM comments WHERE user = ? AND rem = 'no'", [$userId], 'COUNT');
                $completed = $current >= $target;
                $progressLabel = "{$current} / {$target} comments";
                break;

            case 'forum_topics':
                $target = max(1, (int) $targetVal);
                $current = (int) $db->run('SELECT COUNT(*) FROM forum_topics WHERE userid = ?', [$userId], 'COUNT');
                $completed = $current >= $target;
                $progressLabel = "{$current} / {$target} topics";
                break;

            case 'forum_replies':
                $target = max(1, (int) $targetVal);
                $current = (int) $db->run('SELECT COUNT(*) FROM forum_posts WHERE userid = ?', [$userId], 'COUNT');
                $completed = $current >= $target;
                $progressLabel = "{$current} / {$target} replies";
                break;

            case 'reputation_points':
                $target = max(1, (int) $targetVal);
                $current = (int) $db->run('SELECT reps FROM users WHERE id = ?', [$userId], 'COUNT');
                $completed = $current >= $target;
                $progressLabel = "{$current} / {$target} points";
                break;

            default:
                $target = max(1, (int) $targetVal);
                if (isset(self::STAT_TASK_TYPES[$type])) {
                    [$column, , $statUnit] = self::STAT_TASK_TYPES[$type];
                    $current = (int) $db->run("SELECT {$column} FROM user_stats WHERE user_id = ?", [$userId], 'COUNT');
                    $completed = $current >= $target;
                    $progressLabel = "{$current} / {$target} {$statUnit}";
                    break;
                }
                $types = self::taskTypes($db);
                $meta = $types[$type] ?? null;
                $unit = $meta['unit'] ?? '';
                $mode = $meta['tracking_mode'] ?? 'counter';

                if ($mode === 'event') {
                    $current = (int) $db->run(
                        'SELECT COUNT(*) FROM achievement_events WHERE user_id = ? AND event_key = ?',
                        [$userId, $type],
                        'COUNT'
                    );
                } else {
                    $current = (int) $db->run(
                        'SELECT current_value FROM user_task_progress WHERE user_id = ? AND task_type = ?',
                        [$userId, $type],
                        'COUNT'
                    );
                }
                $completed = $current >= $target;
                $unitLabel = $unit !== '' ? ' ' . $unit : '';
                $progressLabel = "{$current} / {$target}{$unitLabel}";
                break;
        }

        $percent = $completed ? 100 : (int) min(100, round(($current / max(1, is_int($target) ? $target : 1)) * 100));

        return [
            'current' => $current,
            'target' => $target,
            'percent' => $percent,
            'completed' => $completed,
            'progress_label' => $progressLabel,
        ];
    }

    /**
     * Track progress for custom task types used by modules.
     * Increments or updates user_task_progress.
     */
    public static function track(
        int $userId,
        string $taskType,
        int $amount = 1,
        bool $incremental = true,
        ?int $referenceId = null
    ): int
    {
        if ($userId <= 0 || $taskType === '') {
            return 0;
        }
        $db = new Dbexec(throwOnError: true);
        if ($incremental) {
            $db->run(
                'INSERT INTO user_task_progress (user_id, task_type, current_value, last_reference_id, updated_at)
                 VALUES (?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE
                     current_value = current_value + VALUES(current_value),
                     last_reference_id = VALUES(last_reference_id),
                     updated_at = NOW()',
                [$userId, $taskType, $amount, $referenceId]
            );
        } else {
            $db->run(
                'INSERT INTO user_task_progress (user_id, task_type, current_value, last_reference_id, updated_at)
                 VALUES (?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE
                     current_value = VALUES(current_value),
                     last_reference_id = VALUES(last_reference_id),
                     updated_at = NOW()',
                [$userId, $taskType, $amount, $referenceId]
            );
        }
        return (int) $db->run(
            'SELECT current_value FROM user_task_progress WHERE user_id = ? AND task_type = ?',
            [$userId, $taskType],
            'COUNT'
        );
    }

    public static function increment(int $userId, string $taskType, int $amount = 1, ?int $referenceId = null): int
    {
        return self::track($userId, $taskType, $amount, true, $referenceId);
    }

    public static function setProgress(int $userId, string $taskType, int $value, ?int $referenceId = null): int
    {
        return self::track($userId, $taskType, $value, false, $referenceId);
    }

    public static function recordEvent(int $userId, string $eventKey, int $referenceId): bool
    {
        if ($userId <= 0 || $eventKey === '' || $referenceId <= 0) {
            return false;
        }
        $db = new Dbexec(throwOnError: true);
        return $db->run(
            'INSERT IGNORE INTO achievement_events (user_id, event_key, reference_id, created_at) VALUES (?, ?, ?, NOW())',
            [$userId, $eventKey, $referenceId]
        )->rowCount() === 1;
    }

    /** Directly grant an achievement to a user (by ID or exact name). */
    public static function grantToUser(int $userId, int|string $achievementIdOrName): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $db = new Dbexec(throwOnError: true);
        $achievementId = is_int($achievementIdOrName) || ctype_digit((string) $achievementIdOrName)
            ? (int) $achievementIdOrName
            : (int) $db->run('SELECT id FROM achievements WHERE name = ? LIMIT 1', [(string) $achievementIdOrName], 'COUNT');

        if ($achievementId <= 0) {
            return false;
        }
        return $db->run(
            'INSERT IGNORE INTO user_achievements (user_id, achievement_id, earned_at) VALUES (?, ?, NOW())',
            [$userId, $achievementId]
        )->rowCount() === 1;
    }

    /** Directly revoke an achievement from a user (by ID or exact name). */
    public static function revokeFromUser(int $userId, int|string $achievementIdOrName): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $db = new Dbexec(throwOnError: true);
        $achievementId = is_int($achievementIdOrName) || ctype_digit((string) $achievementIdOrName)
            ? (int) $achievementIdOrName
            : (int) $db->run('SELECT id FROM achievements WHERE name = ? LIMIT 1', [(string) $achievementIdOrName], 'COUNT');

        if ($achievementId <= 0) {
            return false;
        }
        return $db->run(
            'DELETE FROM user_achievements WHERE user_id = ? AND achievement_id = ?',
            [$userId, $achievementId]
        )->rowCount() > 0;
    }

    /** Award all newly completed enabled achievements when the user views their profile. */
    public static function evaluateForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $db = null;
        $earned = [];
        try {
            $db = new Dbexec(throwOnError: true);
            $db->begin();
            if (!is_array($db->run('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId], 'FETCH'))) {
                $db->rollBack();
                return [];
            }

            // Get all enabled achievements with active tasks and categories
            $achievements = $db->run(
                'SELECT a.id, a.task_id, t.task_key, t.name AS task_name, t.task_type, t.target_value
                   FROM achievements a
                   JOIN achievement_tasks t ON t.id = a.task_id
                   JOIN achievement_categories c ON c.id = a.category_id
                  WHERE a.enabled = 1 AND t.enabled = 1 AND c.enabled = 1',
                null,
                'ALL'
            ) ?: [];

            // Group by task_id to evaluate progress once per task
            $taskMap = [];
            foreach ($achievements as $ach) {
                $tId = (int) $ach['task_id'];
                if (!isset($taskMap[$tId])) {
                    $taskMap[$tId] = [
                        'task' => [
                            'id' => $tId,
                            'task_type' => $ach['task_type'],
                            'target_value' => $ach['target_value'],
                        ],
                        'achievements' => [],
                    ];
                }
                $taskMap[$tId]['achievements'][] = (int) $ach['id'];
            }

            foreach ($taskMap as $item) {
                $progress = self::evaluateTaskProgress($item['task'], $userId, $db);
                if (!$progress['completed']) {
                    continue;
                }
                foreach ($item['achievements'] as $achievementId) {
                    if ($db->run(
                        'INSERT IGNORE INTO user_achievements (user_id, achievement_id, earned_at) VALUES (?, ?, NOW())',
                        [$userId, $achievementId]
                    )->rowCount() === 1) {
                        $earned[] = $achievementId;
                    }
                }
            }
            $db->commit();
        } catch (\Throwable $error) {
            $db?->rollBack();
            try {
                (new \JH\Log())->error('achievement', 'Could not evaluate profile achievements', [
                    'user_id' => $userId,
                    'error' => $error->getMessage(),
                ]);
            } catch (\Throwable) {
            }
            return [];
        }

        // Reputation uses its own transaction, so it must run after the achievements are committed.
        self::rewardReputation($userId, $earned);
        return $earned;
    }

    /** Grant each newly earned achievement's category reputation reward (once per achievement). */
    private static function rewardReputation(int $userId, array $achievementIds): void
    {
        if ($achievementIds === []) {
            return;
        }
        try {
            $ids = array_map('intval', $achievementIds);
            $rows = (new Dbexec(throwOnError: true))->run(
                'SELECT a.id, c.reputation_points
                   FROM achievements a JOIN achievement_categories c ON c.id = a.category_id
                  WHERE a.id IN (' . implode(',', $ids) . ')',
                null,
                'ALL'
            ) ?: [];
            foreach ($rows as $row) {
                $points = (int) $row['reputation_points'];
                if ($points > 0) {
                    Reputation::award($userId, 'achievement', (int) $row['id'], $points);
                }
            }
        } catch (\Throwable $error) {
            try {
                (new \JH\Log())->error('achievement', 'Could not grant achievement reputation', [
                    'user_id' => $userId,
                    'error' => $error->getMessage(),
                ]);
            } catch (\Throwable) {
            }
        }
    }

    /** null = on for web requests, off for CLI (tests, cron); set true/false to force. */
    public static ?bool $autoEvaluate = null;

    /** @var array<int,true> */
    private static array $queued = [];
    private static bool $flushRegistered = false;

    /**
     * Ask for a user's achievements to be checked once the current request is finished,
     * so awards happen right after the action instead of waiting for a profile visit.
     */
    public static function queue(int $userId): void
    {
        if ($userId <= 0 || !(self::$autoEvaluate ?? PHP_SAPI !== 'cli')) {
            return;
        }
        self::$queued[$userId] = true;
        if (!self::$flushRegistered) {
            self::$flushRegistered = true;
            register_shutdown_function([self::class, 'flushQueue']);
        }
    }

    public static function flushQueue(): void
    {
        if (\function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        $rounds = [];
        while (self::$queued !== []) {
            $userId = (int) array_key_first(self::$queued);
            unset(self::$queued[$userId]);
            // Rewards can raise reputation, which can unlock more achievements; stop runaway chains.
            if (($rounds[$userId] = ($rounds[$userId] ?? 0) + 1) > 3) {
                continue;
            }
            self::evaluateForUser($userId);
        }
    }

    /** Get progress of all tasks for a user to display tracking. */
    public static function trackedTasksForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $db = new Dbexec(throwOnError: true);
        $tasks = self::tasks($db, true);
        $byTaskId = [];
        $taskIds = array_values(array_unique(array_filter(array_map(static fn(array $t): int => (int) ($t['id'] ?? 0), $tasks), static fn(int $id): bool => $id > 0)));
        if ($taskIds !== []) {
            $ph = implode(',', array_fill(0, count($taskIds), '?'));
            $linkedRows = $db->run(
                "SELECT a.id, a.task_id, a.name, c.category_key, c.name AS category_name
                   FROM achievements a
                   JOIN achievement_categories c ON c.id = a.category_id
                  WHERE a.task_id IN ({$ph}) AND a.enabled = 1",
                $taskIds,
                'ALL'
            ) ?: [];
            foreach ($linkedRows as $lr) {
                $byTaskId[(int) $lr['task_id']][] = $lr;
            }
        }

        $result = [];
        foreach ($tasks as $task) {
            $progress = self::evaluateTaskProgress($task, $userId, $db);
            $linked = $byTaskId[(int) $task['id']] ?? [];
            $result[] = $task + $progress + ['achievements' => $linked];
        }
        return $result;
    }

public static function earnedForUser(int $userId, bool $onlyEnabled = true, ?Dbexec $db = null): array
{
    if ($userId <= 0) {
        return [];
    }

    $db ??= new Dbexec(throwOnError: true);

    $enabled = $onlyEnabled ? 'AND a.enabled = 1 AND c.enabled = 1 AND t.enabled = 1' : '';

    return $db->run(
        "SELECT a.id, a.name, a.description,
                t.task_key, t.name AS task_name, t.task_type, t.target_value,
                COALESCE(tt.unit, '') AS task_unit,
                c.category_key, c.name AS category_name, c.style_class, c.sort_order,
                ua.earned_at
           FROM user_achievements ua
           JOIN achievements a ON a.id = ua.achievement_id
           JOIN achievement_tasks t ON t.id = a.task_id
           JOIN achievement_categories c ON c.id = a.category_id
           LEFT JOIN achievement_task_types tt ON tt.type_key = t.task_type
          WHERE ua.user_id = ? {$enabled}
          ORDER BY c.sort_order, c.name, ua.earned_at DESC, a.name, a.id",
        [$userId],
        'ALL'
    ) ?: [];
}

public static function groupByCategory(array $rows): array
{
    $groups = [];

    foreach ($rows as $row) {
        $key = (string) $row['category_key'];

        $groups[$key] ??= [
            'category_key' => $key,
            'name'         => $row['category_name'],
            'style_class'  => $row['style_class'],
            'achievements' => [],
        ];
        $groups[$key]['achievements'][] = $row;
    }

    return $groups;
}

    /** Returns all available achievements with their earned user count and viewer status. */
    public static function allWithEarnedStats(int $currentUserId = 0, ?Dbexec $db = null): array
    {
        $db ??= new Dbexec(throwOnError: true);
        $userJoin = $currentUserId > 0
            ? 'LEFT JOIN user_achievements my_ua ON my_ua.achievement_id = a.id AND my_ua.user_id = ' . (int) $currentUserId
            : '';
        $userSelect = $currentUserId > 0
            ? ', (my_ua.id IS NOT NULL) AS is_earned, my_ua.earned_at'
            : ', 0 AS is_earned, NULL AS earned_at';

        $sql = "SELECT a.id, a.name, a.description,
                       c.category_key, c.name AS category_name, c.style_class, c.sort_order,
                       t.task_key, t.name AS task_name, t.task_type, t.target_value,
                       COALESCE(tt.unit, '') AS task_unit,
                       COUNT(DISTINCT ua.user_id) AS earned_count
                       {$userSelect}
                  FROM achievements a
                  JOIN achievement_categories c ON c.id = a.category_id
                  JOIN achievement_tasks t ON t.id = a.task_id
                  LEFT JOIN achievement_task_types tt ON tt.type_key = t.task_type
                  LEFT JOIN user_achievements ua ON ua.achievement_id = a.id
                  {$userJoin}
                 WHERE a.enabled = 1 AND c.enabled = 1 AND t.enabled = 1
                 GROUP BY a.id, a.name, a.description,
                          c.category_key, c.name, c.sort_order,
                          t.task_key, t.name, t.task_type, t.target_value, tt.unit
                          " . ($currentUserId > 0 ? ', my_ua.id, my_ua.earned_at' : '') . "
                 ORDER BY c.sort_order ASC, c.name ASC, a.name ASC";

        return $db->run($sql, null, 'ALL') ?: [];
    }
}
