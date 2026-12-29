<?php
declare(strict_types=1);

namespace JH\Report;

use JH\Common\Time;
use JH\Community\Forum;
use JH\DB\Dbexec;
use JH\Language;
use RuntimeException;
use Throwable;

final class ForumPost
{
    private Forum $forum;

    public function __construct(private Dbexec $db = new Dbexec(true), ?Forum $forum = null)
    {
        $this->forum = $forum ?? new Forum($db);
    }

    public function check(array $user, int $postId): array
    {
        $post = $this->forum->post($postId);
        $error = $this->validationError($user, $post);
        return ['status' => $error === null ? '0' : '1', 'response' => $error ?? 'success'];
    }

    public function submit(array $user, int $postId, string $reason): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 4 || mb_strlen($reason) > 150) {
            return ['status' => '0', 'response' => Language::service()->trans('reason.ack', domain: 'report')];
        }
        if (!$this->db->begin()) {
            throw new RuntimeException('Could not start forum report transaction');
        }
        try {
            $post = $this->db->run('SELECT id, topicid, userid FROM forum_posts WHERE id = ? FOR UPDATE', [$postId], 'FETCH');
            $error = $this->validationError($user, is_array($post) ? $post : null);
            if ($error !== null) {
                $this->db->rollBack();
                return ['status' => '0', 'response' => $error];
            }
            $id = $this->db->run(
                "INSERT INTO reports (addedby, votedfor, type, reason, addedon) VALUES (?, ?, 'forum_post', ?, ?)",
                [(int) $user['id'], $postId, $reason, Time::datetimeNow()],
                'ID'
            );
            if (!is_numeric($id) || (int) $id <= 0) {
                throw new RuntimeException('Could not insert forum post report');
            }
            $this->db->run(
                "INSERT INTO forum_post_report_state (id, reported) VALUES (?, 'yes')
                 ON DUPLICATE KEY UPDATE reported = 'yes'",
                [$postId]
            );
            $topic = $this->forum->topic((int) $post['topicid']);
            if (!$this->db->commit()) {
                throw new RuntimeException('Could not commit forum post report');
            }
            try {
                (new StaffNotifier($this->db))->notifyOnlineModerators(
                    'forum_post',
                    $postId,
                    (int) $user['id'],
                    $reason,
                    is_array($topic) ? $topic : null
                );
            } catch (Throwable) {
            }
            return ['status' => '1', 'response' => 'success'];
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }

    private function validationError(array $user, ?array $post): ?string
    {
        $lang = Language::service();
        $topic = $post ? $this->forum->topic((int) $post['topicid']) : null;
        if ((int) ($user['id'] ?? 0) <= 0 || !$topic || !$this->forum->canRead($topic, $user)) {
            return $lang->trans('item.not.found', domain: 'report');
        }
        if ((int) $post['userid'] === (int) $user['id']) {
            return $lang->trans('own.post', domain: 'report');
        }
        $existing = $this->db->run(
            "SELECT id FROM reports WHERE type = 'forum_post' AND votedfor = ? AND addedby = ? LIMIT 1",
            [(int) $post['id'], (int) $user['id']],
            'FETCH'
        );
        return is_array($existing) ? $lang->trans('report.excist', domain: 'report') : null;
    }
}
