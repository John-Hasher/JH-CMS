<?php
declare(strict_types=1);

namespace JH\Community;

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Log;
use JH\User\Reputation;
use JH\User\UserStats;

/** Up/down votes on forum posts. The opening post of a topic is the topic itself. */
final class PostVotes
{
    private Dbexec $db;
    /** @var \Closure(int, array): bool decides whether the voter may read the topic */
    private \Closure $canRead;

    public function __construct(?Dbexec $db = null, ?\Closure $canRead = null)
    {
        $this->db = $db ?? new Dbexec(throwOnError: true);
        $this->canRead = $canRead ?? function (int $topicId, array $user): bool {
            $forum = new Forum($this->db);
            $topic = $forum->topic($topicId);
            return $forum->isEnabled() && $topic !== null && $forum->canRead($topic, $user);
        };
    }

    /**
     * Totals for a page of posts in one query.
     * @param list<int> $postIds
     * @return array<int, array{up:int,down:int,score:int,mine:int}>
     */
    public function summary(array $postIds, int $userId = 0): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds), fn(int $id): bool => $id > 0)));
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['up' => 0, 'down' => 0, 'score' => 0, 'mine' => 0];
        }
        if (!$ids) {
            return $out;
        }
        $rows = $this->db->run(
            'SELECT post_id, SUM(stat = 1) AS up, SUM(stat = -1) AS down,
                    COALESCE(SUM(CASE WHEN user_id = ? THEN stat ELSE 0 END), 0) AS mine
               FROM forum_post_votes WHERE post_id IN (' . implode(',', $ids) . ') GROUP BY post_id',
            [$userId],
            'ALL'
        );
        foreach (\is_array($rows) ? $rows : [] as $row) {
            $up = (int) $row['up'];
            $down = (int) $row['down'];
            $out[(int) $row['post_id']] = ['up' => $up, 'down' => $down, 'score' => $up - $down, 'mine' => (int) $row['mine']];
        }
        return $out;
    }

    /**
     * @param string $action 'up', 'down' or 'clear'. Voting the same way again also clears the vote.
     * @return array{status:string,message?:string,up?:int,down?:int,score?:int,mine?:int}
     */
    public function rate(int $postId, array $user, string $action): array
    {
        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1 || !\in_array($action, ['up', 'down', 'clear'], true)) {
            return ['status' => '0'];
        }
        $post = $this->db->run('SELECT id, topicid, userid FROM forum_posts WHERE id = ?', [$postId], 'FETCH');
        if (!\is_array($post) || !($this->canRead)((int) $post['topicid'], $user)) {
            return ['status' => '0'];
        }
        $ownerId = (int) $post['userid'];
        if ($ownerId === $userId) {
            return ['status' => '0', 'message' => 'You cannot vote on your own post'];
        }

        $requested = match ($action) {'up' => 1, 'down' => -1, default => 0};
        $current = 0;
        $new = 0;

        if (!$this->db->begin()) {
            return ['status' => '0'] + $this->summary([$postId], $userId)[$postId];
        }
        try {
            $row = $this->db->run(
                'SELECT stat FROM forum_post_votes WHERE post_id = ? AND user_id = ? FOR UPDATE',
                [$postId, $userId],
                'FETCH'
            );
            $current = \is_array($row) ? (int) $row['stat'] : 0;
            $new = $requested === $current ? 0 : $requested;

            if ($new !== $current) {
                if ($new === 0) {
                    $this->db->run('DELETE FROM forum_post_votes WHERE post_id = ? AND user_id = ?', [$postId, $userId]);
                } else {
                    $this->db->run(
                        'INSERT INTO forum_post_votes (post_id, user_id, stat, voted_at) VALUES (?, ?, ?, NOW())
                         ON DUPLICATE KEY UPDATE stat = VALUES(stat), voted_at = NOW()',
                        [$postId, $userId, $new]
                    );
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        if ($new !== $current) {
            try {
                UserStats::recordVote($ownerId, $userId, $current, $new, 'forum', $this->db);
            } catch (\Throwable $e) {
                (new Log())->error('reputation', 'Forum vote tracking failed', ['post' => $postId, 'error' => $e->getMessage()]);
            }
        }
        return ['status' => '1'] + $this->summary([$postId], $userId)[$postId];
    }
}
