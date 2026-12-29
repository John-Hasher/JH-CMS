<?php
declare(strict_types=1);

namespace JH\User;

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Log;

/**
 * Reputation points for user actions (blog post, comment, upload ...).
 *
 *   Reputation::award($userId, 'comment', $commentId);   // after saving a comment
 *   Reputation::revoke($userId, 'comment', $commentId);  // after deleting it
 *
 * Every award is stored in reputation_log, and users.reputation is the running total.
 * The unique key (user_id, action, ref_id) means one item can only ever be rewarded once,
 * so post -> delete -> repost can't be farmed.
 */
class Reputation
{
    private const string LOG_TABLE  = 'reputation_log';
    private const string ADJUSTMENT_TABLE = 'reputation_adjustments';
    private const string USER_TABLE = 'users';
    private const string USER_ID    = 'id';
    private const string USER_REP   = 'reps';

    /**
     * action => points, and an optional daily_cap (max points per user per day for that action).
     * Add new actions here only.
     */
    public const array RULES = [
        'blog_post'      => ['points' => 10, 'daily_cap' => 30],
        'comment'        => ['points' => 2,  'daily_cap' => 20],
        'torrent_upload' => ['points' => 5,  'daily_cap' => 50],
        'thread'         => ['points' => 3,  'daily_cap' => 15],
        'forum_reply'    => ['points' => 1,  'daily_cap' => 20],
        'received_like'  => ['points' => 1,  'daily_cap' => 25],
        'received_dislike' => ['points' => -1, 'daily_cap' => null],
    ];

    /** rule => user_stats counters that earn it (see syncFromStats) */
    public const array STAT_RULES = [
        'comment'          => ['comments'],
        'blog_post'        => ['blog_posts'],
        'torrent_upload'   => ['torrent_uploads'],
        'thread'           => ['forum_topics'],
        'forum_reply'      => ['forum_replies'],
        'received_like'    => ['upvotes_received', 'forum_upvotes_received'],
        'received_dislike' => ['downvotes_received', 'forum_downvotes_received'],
    ];

    /** Built-in rules added after the staff settings were first saved; used when the stored settings lack them. */
    private const array BUILTIN_RULES = ['forum_reply', 'received_like', 'received_dislike'];

    /** minimum reputation => title, highest first */
    public const array LEVELS = [
        1000 => 'Legend',
        500  => 'Veteran',
        200  => 'Trusted',
        50   => 'Regular',
        10   => 'Member',
        0    => 'Newcomer',
    ];

    public static function rules(): array
    {
        $configured = Config::siteConfig()['reputation_rules'] ?? self::RULES;
        if (!\is_array($configured)) {
            return self::RULES;
        }
        $configured += array_intersect_key(self::RULES, array_flip(self::BUILTIN_RULES));

        $rules = [];
        foreach ($configured as $action => $rule) {
            if (!\is_string($action) || preg_match('/^[a-z][a-z0-9_]{0,39}$/', $action) !== 1 || !\is_array($rule)) {
                continue;
            }
            $points = filter_var($rule['points'] ?? null, FILTER_VALIDATE_INT);
            $rawCap = $rule['daily_cap'] ?? null;
            $dailyCap = $rawCap === null || $rawCap === '' ? null : filter_var($rawCap, FILTER_VALIDATE_INT);
            if ($points === false || $points === 0 || $points < -100000 || $points > 100000 || ($dailyCap !== null && ($dailyCap === false || $dailyCap < 1))) {
                continue;
            }
            $rules[$action] = [
                'points' => $points,
                'daily_cap' => $dailyCap,
                'enabled' => ($rule['enabled'] ?? true) === true,
            ];
        }
        return $rules;
    }

    public static function levels(): array
    {
        $configured = Config::siteConfig()['reputation_levels'] ?? self::LEVELS;
        if (!\is_array($configured)) {
            return self::LEVELS;
        }
        $levels = [];
        foreach ($configured as $threshold => $title) {
            $threshold = filter_var($threshold, FILTER_VALIDATE_INT);
            $title = \is_string($title) ? trim($title) : '';
            if ($threshold !== false && $threshold >= 0 && $title !== '' && \mb_strlen($title) <= 40) {
                $levels[$threshold] = $title;
            }
        }
        if (!isset($levels[0])) {
            $levels[0] = 'Newcomer';
        }
        krsort($levels, SORT_NUMERIC);
        return $levels;
    }

    /**
     * Give points for one item. Returns the points awarded, or 0 when nothing was given
     * (unknown action, already rewarded, or the daily cap is reached).
     *
     * @param int $refId id of the blog/comment/torrent. Required, it is what prevents double awards.
     * @param int|null $fixedPoints give exactly this many points instead of using a rule (achievement rewards); no daily cap applies
     */
    public static function award(int $userId, string $action, int $refId, ?int $fixedPoints = null): int
    {
        $rule = $fixedPoints !== null
            ? ['points' => $fixedPoints, 'daily_cap' => null, 'enabled' => $fixedPoints !== 0]
            : (self::rules()[$action] ?? null);
        if ($rule === null) {
            try {
                (new Log())->warning('reputation', 'No reputation rule configured for award action', [
                    'action' => $action,
                    'user_id' => $userId,
                    'ref_id' => $refId,
                ]);
            } catch (\Throwable) {
            }
            return 0;
        }
        if (!$rule['enabled'] || $userId <= 0 || $refId <= 0) {
            return 0;
        }

        $points = $rule['points'];
        $db = new Dbexec(throwOnError: true);
        $db->begin();
        try {
            $user = $db->run('SELECT ' . self::USER_REP . ' FROM ' . self::USER_TABLE . ' WHERE id = ? FOR UPDATE', [$userId], 'FETCH');
            if (!\is_array($user)) {
                $db->rollBack();
                return 0;
            }
            $appliedPoints = $points < 0
                ? -min(abs($points), max(0, (int) $user[self::USER_REP]))
                : $points;
            if ($appliedPoints === 0) {
                $db->rollBack();
                return 0;
            }
            if ($rule['daily_cap'] !== null) {
                $today = (int) $db->run(
                    'SELECT COALESCE(SUM(points), 0) FROM ' . self::LOG_TABLE
                    . ' WHERE user_id = ? AND action = ? AND '
                    . ($points > 0 ? 'points > 0' : 'points < 0')
                    . ' AND created_at >= CURDATE()',
                    [$userId, $action],
                    'COUNT'
                );
                if (abs($today) + abs($appliedPoints) > $rule['daily_cap']) {
                    $db->rollBack();
                    return 0;
                }
            }
            if (!self::insertLog($db, $userId, $action, $refId, $appliedPoints)) {
                $db->rollBack();
                return 0;
            }
            $db->run('UPDATE ' . self::USER_TABLE . ' SET ' . self::USER_REP . ' = ' . self::USER_REP . ' + ? WHERE id = ?', [$appliedPoints, $userId]);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            self::logFailure('award', $userId, $action, $refId, $error);
            return 0;
        }
        Achievement::queue($userId);
        return $appliedPoints;
    }

    /**
     * Set the reputation effect of one voter's vote on one item: +received_like points for an upvote,
     * received_dislike points (negative) for a downvote, nothing for no vote. Safe to call again when the
     * vote changes: only the difference to what was previously applied is added to the owner.
     * Returns the change applied to the owner's reputation.
     *
     * @param string $source 'comment', 'wall', 'torrent' or 'forum'
     */
    public static function setVote(int $ownerId, int $voterId, string $source, int $refId, int $vote): int
    {
        if ($ownerId <= 0 || $voterId <= 0 || $ownerId === $voterId || $refId <= 0 || preg_match('/^[a-z]{1,12}$/', $source) !== 1) {
            return 0;
        }
        $rules = self::rules();
        $key = $vote > 0 ? 'received_like' : ($vote < 0 ? 'received_dislike' : null);
        $points = $key !== null && ($rules[$key]['enabled'] ?? false) ? (int) $rules[$key]['points'] : 0;
        $action = "vote:{$source}:{$voterId}";

        $db = new Dbexec(throwOnError: true);
        $db->begin();
        try {
            $user = $db->run('SELECT ' . self::USER_REP . ' FROM ' . self::USER_TABLE . ' WHERE id = ? FOR UPDATE', [$ownerId], 'FETCH');
            if (!\is_array($user)) {
                $db->rollBack();
                return 0;
            }
            $previous = $db->run(
                'SELECT points FROM ' . self::LOG_TABLE . ' WHERE user_id = ? AND action = ? AND ref_id = ? FOR UPDATE',
                [$ownerId, $action, $refId],
                'FETCH'
            );
            $old = \is_array($previous) ? (int) $previous['points'] : 0;
            $change = $points - $old;
            if ($change === 0) {
                $db->rollBack();
                return 0;
            }
            $change = max($change, -max(0, (int) $user[self::USER_REP]));
            $db->run(
                'INSERT INTO ' . self::LOG_TABLE . ' (user_id, action, ref_id, points, created_at) VALUES (?, ?, ?, ?, NOW())'
                . ' ON DUPLICATE KEY UPDATE points = VALUES(points), created_at = NOW()',
                [$ownerId, $action, $refId, $old + $change]
            );
            $db->run('UPDATE ' . self::USER_TABLE . ' SET ' . self::USER_REP . ' = ' . self::USER_REP . ' + ? WHERE id = ?', [$change, $ownerId]);
            $db->commit();
        } catch (\Throwable $error) {
            $db->rollBack();
            self::logFailure('vote', $ownerId, $action, $refId, $error);
            return 0;
        }
        Achievement::queue($ownerId);
        return $change;
    }

    /**
     * Make a user's reputation follow their activity counters (user_stats). For every rule listed in
     * STAT_RULES the user should hold one log row (action "stat:<rule>", ref_id = 1, 2, 3 ...) per counted
     * item: missing rows are added (a row hit by the daily cap or the zero floor is stored with 0 points),
     * surplus rows (counter went down) are removed and their points taken back. Log rows written by the
     * old per-item awards count as already given, so nobody is paid twice. Returns the net change.
     */
    public static function syncFromStats(int $userId, ?Dbexec $db = null): int
    {
        if ($userId <= 0) {
            return 0;
        }
        $started = false;
        try {
            $db ??= new Dbexec(throwOnError: true);
            $db->begin();
            $started = true;
            $user = $db->run('SELECT ' . self::USER_REP . ' FROM ' . self::USER_TABLE . ' WHERE id = ? FOR UPDATE', [$userId], 'FETCH');
            $stats = \is_array($user)
                ? $db->run('SELECT ' . implode(', ', UserStats::COLUMNS) . ' FROM user_stats WHERE user_id = ?', [$userId], 'FETCH')
                : null;
            if (!\is_array($stats)) {
                $db->rollBack();
                return 0;
            }
            $rep = (int) $user[self::USER_REP];
            $total = 0;
            $rules = self::rules();
            foreach (self::STAT_RULES as $action => $columns) {
                $rule = $rules[$action] ?? null;
                if ($rule === null || !$rule['enabled']) {
                    continue;
                }
                $count = 0;
                foreach ($columns as $column) {
                    $count += (int) ($stats[$column] ?? 0);
                }
                $logAction = 'stat:' . $action;
                $rows = $db->run(
                    'SELECT ref_id, points FROM ' . self::LOG_TABLE . ' WHERE user_id = ? AND action = ? ORDER BY ref_id DESC FOR UPDATE',
                    [$userId, $logAction],
                    'ALL'
                );
                $rows = \is_array($rows) ? $rows : [];
                $have = self::legacyCount($db, $userId, $action, $rule['points']) + \count($rows);
                if ($have < $count) {
                    $next = $rows === [] ? 0 : (int) $rows[0]['ref_id'];
                    $today = $rule['daily_cap'] === null ? 0 : (int) $db->run(
                        'SELECT COALESCE(SUM(ABS(points)), 0) FROM ' . self::LOG_TABLE . ' WHERE user_id = ? AND action = ? AND created_at >= CURDATE()',
                        [$userId, $logAction],
                        'COUNT'
                    );
                    for ($i = $have, $end = min($count, $have + 500); $i < $end; $i++) {
                        $points = $rule['points'] < 0 ? -min(abs($rule['points']), max(0, $rep + $total)) : $rule['points'];
                        if ($rule['daily_cap'] !== null && $today + abs($points) > $rule['daily_cap']) {
                            $points = 0;
                        }
                        if (self::insertLog($db, $userId, $logAction, ++$next, $points)) {
                            $today += abs($points);
                            $total += $points;
                        }
                    }
                } elseif ($have > $count) {
                    foreach (\array_slice($rows, 0, $have - $count) as $row) {
                        $db->run('DELETE FROM ' . self::LOG_TABLE . ' WHERE user_id = ? AND action = ? AND ref_id = ?', [$userId, $logAction, (int) $row['ref_id']]);
                        $total -= (int) $row['points'];
                    }
                }
            }
            $total = max($total, -$rep);
            if ($total !== 0) {
                $db->run('UPDATE ' . self::USER_TABLE . ' SET ' . self::USER_REP . ' = ' . self::USER_REP . ' + ? WHERE id = ?', [$total, $userId]);
            }
            $db->commit();
            return $total;
        } catch (\Throwable $error) {
            if ($started) {
                try {
                    $db->rollBack();
                } catch (\Throwable) {
                }
            }
            self::logFailure('stats sync', $userId, 'stat', 0, $error);
            return 0;
        }
    }

    /** Rewards the old per-item system gave for this rule; they count as already paid. */
    private static function legacyCount(Dbexec $db, int $userId, string $action, int $points): int
    {
        if ($action === 'received_like' || $action === 'received_dislike') {
            $sql = 'SELECT COUNT(*) FROM ' . self::LOG_TABLE . " WHERE user_id = ? AND action LIKE 'vote:%' AND points " . ($points > 0 ? '> 0' : '< 0');
            return (int) $db->run($sql, [$userId], 'COUNT');
        }
        return (int) $db->run('SELECT COUNT(*) FROM ' . self::LOG_TABLE . ' WHERE user_id = ? AND action = ? AND points <> 0', [$userId, $action], 'COUNT');
    }

    /**
     * Take back the points of an item (deleted or removed by a moderator).
     * Returns the points removed, or 0 if it was never rewarded or already revoked.
     */
    public static function revoke(int $userId, string $action, int $refId): int
    {
        if ($userId <= 0 || $refId <= 0 || preg_match('/^[a-z][a-z0-9_]{0,30}$/', $action) !== 1) {
            return 0;
        }
        $db = new Dbexec(throwOnError: true);
        $db->begin();
        try {
            $user = $db->run('SELECT ' . self::USER_REP . ' FROM ' . self::USER_TABLE . ' WHERE id = ? FOR UPDATE', [$userId], 'FETCH');
            if (!\is_array($user)) {
                $db->rollBack();
                return 0;
            }
            $given = $db->run(
                'SELECT points FROM ' . self::LOG_TABLE . ' WHERE user_id = ? AND action = ? AND ref_id = ? FOR UPDATE',
                [$userId, $action, $refId],
                'COUNT'
            );
            if ($given === false || (int) $given === 0) {
                $db->rollBack();
                return 0;
            }
            $change = -(int) $given;
            if ($change < 0) {
                $change = -min(abs($change), max(0, (int) $user[self::USER_REP]));
            }
            if ($change === 0 || !self::insertLog($db, $userId, 'revoke:' . $action, $refId, $change)) {
                $db->rollBack();
                return 0;
            }
            $db->run('UPDATE ' . self::USER_TABLE . ' SET ' . self::USER_REP . ' = ' . self::USER_REP . ' + ? WHERE id = ?', [$change, $userId]);
            $db->commit();
            return abs($change);
        } catch (\Throwable) {
            $db->rollBack();
            return 0;
        }
    }

    public static function removePoints(int $userId, int $moderatorId, int $points, string $reason): int
    {
        $reason = trim($reason);
        if ($userId <= 0 || $moderatorId <= 0 || $points <= 0 || $points > 1000000 || $reason === '' || \mb_strlen($reason) > 500) {
            return 0;
        }

        $db = new Dbexec(throwOnError: true);
        $db->begin();
        try {
            $user = $db->run('SELECT ' . self::USER_REP . ' FROM ' . self::USER_TABLE . ' WHERE id = ? FOR UPDATE', [$userId], 'FETCH');
            if (!\is_array($user)) {
                $db->rollBack();
                return 0;
            }
            $removed = min($points, max(0, (int) $user[self::USER_REP]));
            if ($removed === 0) {
                $db->rollBack();
                return 0;
            }

            $db->run(
                'INSERT INTO ' . self::ADJUSTMENT_TABLE . ' (user_id, moderator_id, points_removed, reason, created_at) VALUES (?, ?, ?, ?, NOW())',
                [$userId, $moderatorId, $removed, $reason]
            );
            $adjustmentId = (int) $db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            if ($adjustmentId <= 0 || !self::insertLog($db, $userId, 'staff_adjustment', $adjustmentId, -$removed)) {
                throw new \RuntimeException('Could not write reputation adjustment ledger.');
            }
            $db->run('UPDATE ' . self::USER_TABLE . ' SET ' . self::USER_REP . ' = ' . self::USER_REP . ' - ? WHERE id = ?', [$removed, $userId]);
            $db->commit();
            return $removed;
        } catch (\Throwable $error) {
            $db->rollBack();
            throw $error;
        }
    }

    public static function total(int $userId): int
    {
        return (int) self::run(
            "SELECT " . self::USER_REP . " FROM " . self::USER_TABLE . " WHERE " . self::USER_ID . " = ?",
            [$userId]
        )->fetchColumn();
    }

    /** Latest entries for a profile page. */
    public static function history(int $userId, int $limit = 20): array
    {
        return self::historyPage($userId, 1, $limit)['rows'];
    }

    public static function historyPage(int $userId, int $page = 1, int $perPage = 20): array
    {
        $perPage = max(1, min(100, $perPage));
        if ($userId <= 0) {
            return ['rows' => [], 'page' => 1, 'perPage' => $perPage, 'total' => 0, 'totalPages' => 1];
        }
        $total = max(0, (int) self::run('SELECT COUNT(*) FROM ' . self::LOG_TABLE . ' WHERE user_id = ?', [$userId])->fetchColumn());
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $totalPages);
        $offset = ($page - 1) * $perPage;
        $rows = self::run(
            "SELECT l.action, l.ref_id, l.points, l.created_at, a.reason, a.moderator_id
               FROM " . self::LOG_TABLE . " l
               LEFT JOIN " . self::ADJUSTMENT_TABLE . " a ON l.action = 'staff_adjustment' AND a.id = l.ref_id AND a.user_id = l.user_id
              WHERE l.user_id = ? ORDER BY l.id DESC LIMIT {$perPage} OFFSET {$offset}",
            [$userId]
        )->fetchAll(\PDO::FETCH_ASSOC);
        return ['rows' => $rows, 'page' => $page, 'perPage' => $perPage, 'total' => $total, 'totalPages' => $totalPages];
    }

    public static function level(int $reputation): string
    {
        foreach (self::levels() as $min => $title) {
            if ($reputation >= $min) {
                return $title;
            }
        }
        return 'Newcomer';
    }

    /** Repair tool: rebuild users.reputation from the log. */
    public static function recalculate(int $userId): int
    {
        $sum = (int) self::run(
            "SELECT COALESCE(SUM(points), 0) FROM " . self::LOG_TABLE . " WHERE user_id = ?",
            [$userId]
        )->fetchColumn();

        self::run(
            "UPDATE " . self::USER_TABLE . " SET " . self::USER_REP . " = ? WHERE " . self::USER_ID . " = ?",
            [$sum, $userId]
        );

        return $sum;
    }

    /* ---------------- internals ---------------- */

    /** A failed award used to vanish silently; keep a trace so "points not given" can be diagnosed. */
    private static function logFailure(string $operation, int $userId, string $action, int $refId, \Throwable $error): void
    {
        try {
            (new Log())->error('reputation', 'Reputation ' . $operation . ' failed', [
                'user_id' => $userId,
                'action' => $action,
                'ref_id' => $refId,
                'error' => $error->getMessage(),
            ]);
        } catch (\Throwable) {
        }
    }

    /** Insert a log row. False when the unique key says it already exists. */
    private static function insertLog(Dbexec $db, int $userId, string $action, int $refId, int $points): bool
    {
        return $db->run(
            "INSERT IGNORE INTO " . self::LOG_TABLE . " (user_id, action, ref_id, points, created_at)"
            . " VALUES (?, ?, ?, ?, NOW())",
            [$userId, $action, $refId, $points]
        )->rowCount() === 1;
    }

    /**
     * The only place that touches the database layer.
     * Assumes Dbexec::run($sql, array $params) returns a PDOStatement. Adjust here if yours differs.
     */
    private static function run(string $sql, array $params = []): \PDOStatement
    {
        return (new Dbexec())->run($sql, $params);
    }
}
