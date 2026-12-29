<?php
declare(strict_types=1);

namespace JH\Page;

use JH\DB\Dbexec;

final class FaqVotes
{
    private Dbexec $db;

    public function __construct(?Dbexec $db = null)
    {
        $this->db = $db ?? new Dbexec(throwOnError: true);
    }

    /**
     * @return array{up: int, down: int, score: int, user_vote: int}
     */
    public function summary(int $faqId, int $userId = 0): array
    {
        if ($faqId < 1) {
            return ['up' => 0, 'down' => 0, 'score' => 0, 'user_vote' => 0];
        }

        $row = $this->db->run(
            'SELECT
                COALESCE(SUM(CASE WHEN vote = 1 THEN 1 ELSE 0 END), 0) AS up_count,
                COALESCE(SUM(CASE WHEN vote = -1 THEN 1 ELSE 0 END), 0) AS down_count
             FROM faq_votes
             WHERE faq_id = ?',
            [$faqId],
            'FETCH'
        );

        $up = \is_array($row) ? (int) ($row['up_count'] ?? 0) : 0;
        $down = \is_array($row) ? (int) ($row['down_count'] ?? 0) : 0;
        $userVote = 0;

        if ($userId > 0) {
            $uv = $this->db->run(
                'SELECT vote FROM faq_votes WHERE faq_id = ? AND user_id = ? LIMIT 1',
                [$faqId, $userId],
                'FETCH'
            );
            if (\is_array($uv)) {
                $val = (int) ($uv['vote'] ?? 0);
                $userVote = ($val === 1 || $val === -1) ? $val : 0;
            }
        }

        return [
            'up'        => $up,
            'down'      => $down,
            'score'     => $up - $down,
            'user_vote' => $userVote,
        ];
    }

    /**
     * @return array{status: string, message?: string, up?: int, down?: int, score?: int, user_vote?: int}
     */
    public function vote(int $faqId, int $userId, int $direction, ?string $reason = null): array
    {
        if ($userId < 1 || $faqId < 1 || !\in_array($direction, [-1, 1], true)) {
            return ['status' => '0', 'message' => 'Invalid vote request.'];
        }
        $cleanReason = ($direction === -1 && $reason !== null)
            ? mb_substr(trim($reason), 0, 255)
            : null;
        if ($cleanReason === '') {
            $cleanReason = null;
        }

        SitePages::ensure($this->db);
        $exists = $this->db->run(
            "SELECT p.id FROM guide_pages p
             JOIN guide_categories c ON c.id = p.category_id
             WHERE p.id = ? AND c.guide = 'faq' AND c.visible = 'yes' AND p.visible = 'yes'
             LIMIT 1",
            [$faqId],
            'FETCH'
        );
        if (!\is_array($exists)) {
            return ['status' => '0', 'message' => 'FAQ item not found.'];
        }

        if (!$this->db->begin()) {
            return ['status' => '0', 'message' => 'Could not record vote.'];
        }

        try {
            $existing = $this->db->run(
                'SELECT id, vote FROM faq_votes WHERE faq_id = ? AND user_id = ? FOR UPDATE',
                [$faqId, $userId],
                'FETCH'
            );

            if (\is_array($existing)) {
                $current = (int) ($existing['vote'] ?? 0);
                if ($current === $direction && $cleanReason === null) {
                    $this->db->run('DELETE FROM faq_votes WHERE id = ?', [(int) $existing['id']]);
                } else {
                    $this->db->run(
                        'UPDATE faq_votes SET vote = ?, reason = ?, updated_at = NOW() WHERE id = ?',
                        [$direction, $cleanReason, (int) $existing['id']]
                    );
                }
            } else {
                $this->db->run(
                    'INSERT INTO faq_votes (faq_id, user_id, vote, reason) VALUES (?, ?, ?, ?)',
                    [$faqId, $userId, $direction, $cleanReason]
                );
            }

            $this->db->commit();
        } catch (\Throwable) {
            $this->db->rollBack();
            return ['status' => '0', 'message' => 'Could not record vote.'];
        }

        SitePages::invalidateFaqCache();
        return ['status' => '1'] + $this->summary($faqId, $userId);
    }
}
