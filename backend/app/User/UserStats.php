<?php
declare(strict_types=1);

namespace JH\User;

use JH\DB\Dbexec;

/**
 * Per-user activity counters (user_stats), used for profile stats and achievement tracking.
 *
 *   UserStats::increment($userId, 'comments');
 *   UserStats::recordVote($ownerId, $voterId, $oldVote, $newVote, 'comment');
 *   UserStats::forUser($userId);
 */
final class UserStats
{
    public const array COLUMNS = [
        'comments', 'blog_posts', 'torrent_uploads', 'torrent_downloads', 'forum_topics', 'forum_replies',
        'upvotes_received', 'downvotes_received', 'upvotes_given', 'downvotes_given',
        'forum_upvotes_received', 'forum_downvotes_received', 'forum_upvotes_given', 'forum_downvotes_given',
    ];

    public static function increment(int $userId, string $column, int $amount = 1): void
    {
        self::apply($userId, [$column => $amount]);
    }

    /** @param array<string,int> $deltas column => change (a counter never goes below 0) */
    public static function apply(int $userId, array $deltas, ?Dbexec $db = null): void
    {
        $deltas = array_filter($deltas, static fn ($delta, $column): bool => $delta !== 0 && \in_array($column, self::COLUMNS, true), ARRAY_FILTER_USE_BOTH);
        if ($userId <= 0 || $deltas === []) {
            return;
        }
        $columns = [];
        $inserts = [];
        $updates = [];
        $bind = [$userId];
        foreach ($deltas as $column => $delta) {
            $columns[] = "`{$column}`";
            $inserts[] = '?';
            $updates[] = "`{$column}` = GREATEST(CAST(`{$column}` AS SIGNED) + ?, 0)";
            $bind[] = max(0, (int) $delta);
        }
        foreach ($deltas as $delta) {
            $bind[] = (int) $delta;
        }
        ($db ?? new Dbexec(throwOnError: true))->run(
            'INSERT INTO user_stats (user_id, ' . implode(', ', $columns) . ') VALUES (?, ' . implode(', ', $inserts) . ')'
            . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates),
            $bind
        );
        $earning = array_merge(...array_values(Reputation::STAT_RULES));
        if (array_intersect(array_keys($deltas), $earning) !== []) {
            Reputation::syncFromStats($userId, $db);
        }
        Achievement::queue($userId);
    }

    /**
     * Keep
     * $source is 'comment' (comments and wall posts) or 'forum' (topics and replies).
     */
    public static function recordVote(int $ownerId, int $voterId, int $old, int $new, string $source = 'comment', ?Dbexec $db = null): void
    {
        $old = max(-1, min(1, $old));
        $new = max(-1, min(1, $new));
        if ($old === $new || $ownerId === $voterId || ($source !== 'comment' && $source !== 'forum')) {
            return;
        }
        $prefix = $source === 'forum' ? 'forum_' : '';
        $up = (int) ($new === 1) - (int) ($old === 1);
        $down = (int) ($new === -1) - (int) ($old === -1);
        self::apply($ownerId, [$prefix . 'upvotes_received' => $up, $prefix . 'downvotes_received' => $down], $db);
        self::apply($voterId, [$prefix . 'upvotes_given' => $up, $prefix . 'downvotes_given' => $down], $db);
    }

    public static function forUser(int $userId): array
    {
        $empty = array_fill_keys(self::COLUMNS, 0);
        if ($userId <= 0) {
            return $empty;
        }
        $row = (new Dbexec())->run('SELECT ' . implode(', ', self::COLUMNS) . ' FROM user_stats WHERE user_id = ?', [$userId], 'FETCH');
        return \is_array($row) ? array_map('intval', $row) + $empty : $empty;
    }
}
