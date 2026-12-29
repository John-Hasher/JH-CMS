<?php
declare(strict_types=1);

namespace JH\Community;

use JH\DB\Dbexec;

/** Polls attached to a single forum post. */
final class Polls
{
    public const MIN_OPTIONS = 2;
    public const MAX_OPTIONS = 10;
    public const MAX_QUESTION = 200;
    public const MAX_OPTION = 120;

    private Dbexec $db;

    public function __construct(?Dbexec $db = null)
    {
        $this->db = $db ?? new Dbexec(throwOnError: true);
    }

    /**
     * @param list<string> $options
     * @return int|string the new poll id, or a lang key describing what is wrong
     */
    public function create(int $userId, int $postId, string $question, array $options, bool $multiple, string $closesAt = ''): int|string
    {
        $question = trim($question);
        if ($userId < 1 || $question === '' || mb_strlen($question) > self::MAX_QUESTION) {
            return 'error.question';
        }
        $post = $postId > 0
            ? $this->db->run('SELECT id, topicid FROM forum_posts WHERE id = ?', [$postId], 'FETCH')
            : false;
        if (!\is_array($post)) {
            return 'error.post';
        }
        $firstPostId = (int) $this->db->run(
            'SELECT id FROM forum_posts WHERE topicid = ? ORDER BY id ASC LIMIT 1',
            [(int) $post['topicid']],
            'COUNT'
        );
        if ($firstPostId !== $postId) {
            return 'error.post.first';
        }
        if ($this->findForPost($postId) !== null) {
            return 'error.post.poll';
        }

        $clean = [];
        foreach ($options as $option) {
            $option = trim(\is_string($option) ? $option : '');
            if ($option === '') {
                continue;
            }
            if (mb_strlen($option) > self::MAX_OPTION) {
                return 'error.option.length';
            }
            $clean[mb_strtolower($option)] ??= $option;
        }
        $clean = array_values($clean);
        if (\count($clean) < self::MIN_OPTIONS || \count($clean) > self::MAX_OPTIONS) {
            return 'error.options';
        }

        $closes = null;
        if (trim($closesAt) !== '') {
            $time = strtotime(str_replace('T', ' ', trim($closesAt)));
            if ($time === false || $time <= time()) {
                return 'error.closes';
            }
            $closes = date('Y-m-d H:i:s', $time);
        }

        $this->db->begin();
        try {
            $pollId = (int) $this->db->run(
                'INSERT INTO forum_polls (user_id, post_id, question, multiple, closes_at, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$userId, $postId, $question, $multiple ? 1 : 0, $closes, date('Y-m-d H:i:s')],
                'ID'
            );
            $optionRows = [];
            foreach ($clean as $sort => $label) {
                $optionRows[] = [$pollId, $label, $sort];
            }
            $this->db->batchInsert('forum_poll_options', ['poll_id', 'label', 'sort'], $optionRows);
            $this->db->commit();
            return $pollId;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * The poll with its options and vote counts.
     * @return array{id:int,user_id:int,post_id:?int,question:string,multiple:bool,closes_at:?string,closed:bool,open:bool,created_at:string,voters:int,total:int,options:list<array{id:int,label:string,votes:int,percent:int}>}|null
     */
    public function find(int $pollId): ?array
    {
        if ($pollId < 1) {
            return null;
        }
        $poll = $this->db->run('SELECT id, user_id, post_id, question, multiple, closes_at, closed, created_at FROM forum_polls WHERE id = ?', [$pollId], 'FETCH');
        if (!\is_array($poll)) {
            return null;
        }
        $rows = $this->db->run(
            'SELECT o.id, o.label, COUNT(v.user_id) AS votes
               FROM forum_poll_options o LEFT JOIN forum_poll_votes v ON v.option_id = o.id
              WHERE o.poll_id = ? GROUP BY o.id, o.label, o.sort ORDER BY o.sort ASC, o.id ASC',
            [$pollId],
            'ALL'
        );
        $voters = (int) $this->db->run('SELECT COUNT(DISTINCT user_id) FROM forum_poll_votes WHERE poll_id = ?', [$pollId], 'COUNT');

        $total = 0;
        foreach (\is_array($rows) ? $rows : [] as $row) {
            $total += (int) $row['votes'];
        }
        $options = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            $votes = (int) $row['votes'];
            $options[] = [
                'id' => (int) $row['id'],
                'label' => (string) $row['label'],
                'votes' => $votes,
                // Share of voters for multiple-choice polls, so that bars can reach 100% for every option.
                'percent' => $this->percent($votes, (bool) $poll['multiple'] ? $voters : $total),
            ];
        }
        $closesAt = $poll['closes_at'] !== null && $poll['closes_at'] !== '0000-00-00 00:00:00' ? (string) $poll['closes_at'] : null;

        return [
            'id' => (int) $poll['id'],
            'user_id' => (int) $poll['user_id'],
            'post_id' => $poll['post_id'] !== null ? (int) $poll['post_id'] : null,
            'question' => (string) $poll['question'],
            'multiple' => (bool) $poll['multiple'],
            'closes_at' => $closesAt,
            'closed' => (bool) $poll['closed'],
            'open' => !(bool) $poll['closed'] && ($closesAt === null || strtotime($closesAt) > time()),
            'created_at' => (string) $poll['created_at'],
            'voters' => $voters,
            'total' => $total,
            'options' => $options,
        ];
    }

    public function findForPost(int $postId): ?array
    {
        if ($postId < 1) {
            return null;
        }
        $row = $this->db->run('SELECT id FROM forum_polls WHERE post_id = ?', [$postId], 'FETCH');
        return \is_array($row) ? $this->find((int) $row['id']) : null;
    }

    /** @param list<int> $postIds @return array<int,int> post id => poll id */
    public function idsForPosts(array $postIds): array
    {
        $postIds = array_values(array_unique(array_filter(array_map('intval', $postIds), fn(int $id): bool => $id > 0)));
        if ($postIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, \count($postIds), '?'));
        $rows = $this->db->run(
            "SELECT post_id, id FROM forum_polls WHERE post_id IN ({$placeholders})",
            $postIds,
            'PAIRS'
        );
        $polls = [];
        foreach (\is_array($rows) ? $rows : [] as $postId => $pollId) {
            $polls[(int) $postId] = (int) $pollId;
        }
        return $polls;
    }

    /** @return list<int> option ids this user voted for */
    public function choices(int $pollId, int $userId): array
    {
        if ($pollId < 1 || $userId < 1) {
            return [];
        }
        $ids = $this->db->run('SELECT option_id FROM forum_poll_votes WHERE poll_id = ? AND user_id = ?', [$pollId, $userId], 'ALL', \PDO::FETCH_COLUMN);
        return \is_array($ids) ? array_map('intval', $ids) : [];
    }

    /**
     * Casts a vote. Votes are final: a user can vote on a poll once.
     * @param list<int|string> $optionIds
     * @return string 'ok' or a lang key describing why the vote was refused
     */
    public function vote(int $pollId, int $userId, array $optionIds): string
    {
        $optionIds = array_values(array_unique(array_filter(array_map('intval', $optionIds), fn(int $id): bool => $id > 0)));
        if ($userId < 1) {
            return 'error.login';
        }
        $poll = $this->find($pollId);
        if ($poll === null) {
            return 'error.not.found';
        }
        if (!$poll['open']) {
            return 'error.closed';
        }
        $valid = array_column($poll['options'], 'id');
        if (!$optionIds || array_diff($optionIds, $valid) || (!$poll['multiple'] && \count($optionIds) !== 1)) {
            return 'error.choice';
        }

        $this->db->begin();
        try {
            // Locking the poll row makes two simultaneous submissions from one user take turns.
            $this->db->run('SELECT id FROM forum_polls WHERE id = ? FOR UPDATE', [$pollId], 'FETCH');
            if ($this->choices($pollId, $userId)) {
                $this->db->rollBack();
                return 'error.voted';
            }
            $votePh = implode(', ', array_fill(0, \count($optionIds), '(?, ?, ?, NOW())'));
            $voteParams = [];
            foreach ($optionIds as $optionId) {
                $voteParams[] = $pollId;
                $voteParams[] = $optionId;
                $voteParams[] = $userId;
            }
            $this->db->run(
                "INSERT INTO forum_poll_votes (poll_id, option_id, user_id, voted_at) VALUES {$votePh}",
                $voteParams,
                'EXEC'
            );
            $this->db->commit();
            return 'ok';
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function close(int $pollId): void
    {
        $this->db->run('UPDATE forum_polls SET closed = 1 WHERE id = ?', [$pollId]);
    }

    public function delete(int $pollId): void
    {
        $this->db->begin();
        try {
            $this->db->run('DELETE FROM forum_poll_votes WHERE poll_id = ?', [$pollId]);
            $this->db->run('DELETE FROM forum_poll_options WHERE poll_id = ?', [$pollId]);
            $this->db->run('DELETE FROM forum_polls WHERE id = ?', [$pollId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @return list<array{id:int,user_id:int,post_id:?int,username:string,question:string,created_at:string,closes_at:?string,closed:bool,voters:int}> */
    public function recent(int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->db->run(
            "SELECT p.id, p.user_id, p.post_id, COALESCE(u.username, '') AS username, p.question, p.created_at, p.closes_at, p.closed,
                    (SELECT COUNT(DISTINCT v.user_id)                     FROM forum_poll_votes v WHERE v.poll_id = p.id) AS voters
                                   FROM forum_polls p LEFT JOIN users u ON u.id = p.user_id
              ORDER BY p.id DESC LIMIT {$limit}",
            null,
            'ALL'
        );
        $list = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            $closesAt = $row['closes_at'] !== null && $row['closes_at'] !== '0000-00-00 00:00:00' ? (string) $row['closes_at'] : null;
            $list[] = [
                'id' => (int) $row['id'],
                'user_id' => (int) $row['user_id'],
                'post_id' => $row['post_id'] !== null ? (int) $row['post_id'] : null,
                'username' => (string) $row['username'],
                'question' => (string) $row['question'],
                'created_at' => (string) $row['created_at'],
                'closes_at' => $closesAt,
                'closed' => (bool) $row['closed'] || ($closesAt !== null && strtotime($closesAt) <= time()),
                'voters' => (int) $row['voters'],
            ];
        }
        return $list;
    }

    private function percent(int $votes, int $base): int
    {
        return $base > 0 ? (int) round($votes * 100 / $base) : 0;
    }
}
