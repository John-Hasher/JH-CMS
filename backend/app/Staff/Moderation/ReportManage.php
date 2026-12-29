<?php
declare(strict_types=1);

namespace JH\Staff\Moderation;

use JH\Http;
use JH\Common\Time;
use JH\Comment\CommentService;
use JH\Community\Forum;
use JH\DB\Dbexec;
use JH\Misc\Misc;
use RuntimeException;
use Throwable;
use function utf8_str;

class ReportManage extends Moderation
{
    /**
     * Whitelist of allowed database tables to prevent SQL Injection
     */

    public function __construct(?Dbexec $db = null)
    {
        parent::__construct($db);
    }

    /**
     * Process report management actions (fetch or update)
     */
    public function process(int $userId, string $action, int $itemId, string $type, array $extra = []): array
    {
        // Guard: Whitelist table validation
        if (!\in_array($type, self::ALLOWED_TYPES, true)) {
            return $this->formatResponse('0', \JH\Language::service()->trans('item.type.invalid', [], 'report'));
        }
        if ($type === 'forum_post') {
            $forum = new Forum($this->db);
            $topic = $forum->topicForPost($itemId);
            if (!$topic || !$forum->canRead($topic, Http::getSession('CURUSER', []))) {
                return $this->formatResponse('0', \JH\Language::service()->trans('item.not.found', [], 'report'));
            }
        }

        $locked = $type === 'forum_post' && $action === 'u';
        if ($locked && !$this->db->begin()) {
            throw new RuntimeException('Could not start forum moderation transaction');
        }
        try {
            $result = $this->processResource($userId, $action, $itemId, $type, $extra, $locked);
            if ($type === 'forum_post' && $action === 'f' && ($result['status'] ?? '0') !== '0') {
                $result['source_url'] = $forum->postUrl($topic, $itemId, true);
            }
            if ($locked && !$this->db->commit()) {
                throw new RuntimeException('Could not commit forum moderation transaction');
            }
            return $result;
        } catch (Throwable $exception) {
            if ($locked) $this->db->rollBack();
            throw $exception;
        }
    }

    private function processResource(int $userId, string $action, int $itemId, string $type, array $extra, bool $locked): array
    {
        $table = self::resourceTable($type);
        $res = $this->db->run(
            "SELECT onreview, reviewby, reviewon, reviewfon, reported FROM {$table} WHERE id = ?" . ($locked ? ' FOR UPDATE' : ''),
            [$itemId],
            "FETCH"
        );

        if (!$res) {
            return $this->handleDeletedResource($userId, $action, $itemId, $type, $extra);
        }
        if ($locked && $res['reported'] !== 'yes') {
            return $this->formatResponse('0', \JH\Language::service()->trans('item.not.found', [], 'report'));
        }

        $result = match ($action) {
            'f' => $this->fetchReportDetails($itemId, $type, $res),
            'u' => $this->updateReportDetails($userId, $itemId, $type, $res, $extra),
            default => $this->formatResponse('0', \JH\Language::service()->trans('invalid.action', [], 'report')),
        };
        if ($action === 'f' && in_array($type, ['forum_post', 'comments', 'userwall'], true) && isset($result['status']) && $result['status'] !== '0') {
            $column = $type === 'forum_post' ? 'body' : 'text';
            $contentTable = $type === 'forum_post' ? 'forum_posts' : $table;
            $item = $this->db->run("SELECT {$column} AS content FROM {$contentTable} WHERE id = ?", [$itemId], 'FETCH');
            if (!is_array($item)) {
                return $this->formatResponse('0', \JH\Language::service()->trans('item.not.found', [], 'report'));
            }
            $result['content'] = (string) ($item['content'] ?? '');
            if ($type !== 'forum_post') {
                $result['source_url'] = $this->commentSourceUrl($type, $itemId);
            }
        }
        if ($action === 'f' && $type === 'images' && isset($result['status']) && $result['status'] !== '0') {
            $img = $this->db->run('SELECT filename, custom_title, is_spoiler FROM images WHERE id = ?', [$itemId], 'FETCH');
            if (!is_array($img) || empty($img['filename'])) {
                return $this->formatResponse('0', \JH\Language::service()->trans('item.not.found', [], 'report'));
            }
            $encoded = rawurlencode((string) $img['filename']);
            $result['image_thumb'] = '/image/' . $encoded . '/thumb/';
            $result['image_url'] = '/image/' . $encoded . '/full/';
            $result['source_url'] = '/staffpanel/gallery-moderation/?q=' . $encoded;
        }
        return $result;
    }

    private function commentSourceUrl(string $type, int $itemId): ?string
    {
        if ($type === 'userwall') {
            $row = $this->db->run(
                "SELECT w.user AS owner_id, u.username, u.enabled, u.status FROM userwall w JOIN users u ON u.id = w.user WHERE w.id = ? AND w.rem = 'no'",
                [$itemId], 'FETCH'
            );
            if (!is_array($row) || empty($row['username'])) return null;
            $commentType = 'l';
            $contentId = (int) $row['owner_id'];
            $userId = (int) (Http::getSession('CURUSER', [])['id'] ?? 0);
            if ((!permission('users.view') && $userId !== $contentId)
                || (($row['enabled'] === 'no' || $row['status'] === 'pending') && !permission('users.edit'))) return null;
            $url = '/user/' . rawurlencode((string) $row['username']) . '/';
        } else {
            $row = $this->db->run(
                "SELECT c.torrent, c.news, c.blog, c.faq, t.id AS torrent_id, t.name AS torrent_name, b.id AS blog_id, b.title AS blog_title, b.status AS blog_status, b.pby AS blog_owner
                 FROM comments c LEFT JOIN torrents t ON t.id = c.torrent LEFT JOIN blog b ON b.id = c.blog
                 WHERE c.id = ? AND c.rem = 'no'",
                [$itemId], 'FETCH'
            );
            if (!is_array($row)) return null;
            if ((int) ($row['faq'] ?? 0) > 0) {
                $commentType = 'f';
                $contentId = (int) $row['faq'];
                $url = '/faq/show/' . $contentId . '/';
            } elseif ((int) $row['torrent'] > 0 && !empty($row['torrent_id'])) {
                if (!permission('torrents.view')) return null;
                $commentType = 't';
                $contentId = (int) $row['torrent_id'];
                $url = '/' . urlencode(Misc::titleUrl((string) $row['torrent_name'])) . '-t' . $contentId . '.html';
            } elseif ((int) $row['torrent'] === 0 && (int) $row['news'] === 0 && (int) $row['blog'] > 0 && !empty($row['blog_id'])) {
                $userId = (int) (Http::getSession('CURUSER', [])['id'] ?? 0);
                if (!permission('blog.view') || ($row['blog_status'] === 'hide' && !permission('blog.edit') && $userId !== (int) $row['blog_owner'])) return null;
                $commentType = 'b';
                $contentId = (int) $row['blog_id'];
                $url = '/blog/' . urlencode(Misc::titleUrl((string) $row['blog_title'])) . '-b' . $contentId . '.html';
            } else {
                return null;
            }
        }
        if ((new CommentService($this->db))->targetPage($commentType, $contentId, $itemId) === null) return null;
        return $url . '?reported=1#cmt_' . $itemId;
    }

    /**
     * Handles fetching report info for an item ('f' action)
     */
    private function fetchReportDetails(int $itemId, string $type, array $res): array
    {
        $modComments = new ModComment($this->db)->renderComments($type, $itemId, true);

        // Case 1: Report is already closed/cleared
        if ($res['reported'] === 'no') {
            if (!empty($res['reviewfon'])) {
                $reviewerId = (int) ($res['reviewby'] ?? 0);
                $user = $reviewerId > 0 ? new \JH\User\User('id', $reviewerId) : null;
                $userLink = $user && $user->status() ? $user->link() : 'Unknown';
                $msg = \JH\Language::service()->trans('last.closed.by', [
                    '%user%' => $userLink,
                    '%date%' => Time::timeTag($res['reviewfon']),
                ], 'report');
            } else {
                $msg = \JH\Language::service()->trans('none.review.comments', [], 'report');
            }

            return [
                'status'  => utf8_str('c'),
                'message' => utf8_str($msg),
                'mc'      => utf8_str($modComments)
            ];
        }

        // Case 2: Open reports
        $otherReports = new Report(db: $this->db)->getOpenReports($itemId, $type);
        $count = $otherReports['count'] ?? 0;

        if ($count > 0) {
            $firstReport = $otherReports['data'][$count - 1]['o'] ?? '';
            $msg = \JH\Language::service()->trans('open.first.reported', ['%date%' => $firstReport], 'report');
        } else {
            $msg = \JH\Language::service()->trans('open', [], 'report');
        }

        if ($res['onreview'] === 'yes') {
            $user = new \JH\User\User('id',$res['reviewby']);
            $userLink = $user->link();
            $rfon = !empty($res['reviewfon'])
                ? \JH\Language::service()->trans('review.closed', ['%date%' => Time::timeTag($res['reviewfon'])], 'report')
                : '';

            $status = 'a';
            $msg .= \JH\Language::service()->trans('reviewed.by', [
                '%user%' => $userLink,
                '%date%' => Time::timeTag($res['reviewon']),
                '%closed%' => $rfon,
            ], 'report');
        } else {
            $status = 'o';
            $msg .= \JH\Language::service()->trans('review.unassigned', [], 'report');
        }

        return [
            'status'  => utf8_str($status),
            'message' => utf8_str($msg),
            'pr'      => $otherReports,
            'mc'      => utf8_str($modComments)
        ];
    }

    /**
     * Handles updating report status or staff assignments ('u' action)
     */
    private function updateReportDetails(int $userId, int $itemId, string $type, array $res, array $extra): array
    {
        $closeAll = ($extra['us'] ?? '0') === 'yes' ? 'yes' : '0';
        $modComment = is_string($extra['ci'] ?? null) ? trim($extra['ci']) : '';
        if (mb_strlen($modComment) > 1000) {
            return $this->formatResponse('0', \JH\Language::service()->trans('moderator.comment.too.long', [], 'report'));
        }

        $report = new Report(db: $this->db);
        if ($res['onreview'] === 'no') {
            $report->updateReportStatus($itemId, $type, '');
            $msg = \JH\Language::service()->trans('moderator.assigned', [], 'report');
        } else {
            if ((int)$res['reviewby'] === $userId) {
                $report->updateReportStatus($itemId, $type, $modComment, $closeAll);
                $msg = \JH\Language::service()->trans('report.updated', [], 'report');
            } else {
                $report->updateReportStatus($itemId, $type, $modComment, $closeAll, '1');
                $msg = \JH\Language::service()->trans('moderator.changed', [], 'report');
            }
        }

        return [
            'status'  => utf8_str('1'),
            'message' => utf8_str($msg)
        ];
    }

    /**
     * Handle reports whose target item has already been deleted from its source table.
     */
    private function handleDeletedResource(int $userId, string $action, int $itemId, string $type, array $extra): array
    {
        if ($action === 'f') {
            $deletedNotice = '<div class="small ps-2 mb-1">Original item was deleted; moderator updates are unavailable.</div>';
            $otherReports = (new Report(db: $this->db))->getOpenReports($itemId, $type);
            if (($otherReports['status'] ?? '0') === '1' && (int) ($otherReports['count'] ?? 0) > 0) {
                return [
                    'status'  => utf8_str('a'),
                    'deleted' => true,
                    'message' => utf8_str('The reported item has already been deleted. Review the reports below and close them to clear the queue.'),
                    'pr'      => $otherReports,
                    'mc'      => utf8_str($deletedNotice),
                ];
            }

            $closed = $this->db->run(
                "SELECT reviewby, reviewon FROM reports WHERE votedfor = ? AND type = ? AND dealtwith = '1' ORDER BY reviewon DESC, id DESC LIMIT 1",
                [$itemId, $type],
                'FETCH'
            );
            if (is_array($closed)) {
                if (!empty($closed['reviewon'])) {
                    $reviewerId = (int) ($closed['reviewby'] ?? 0);
                    $reviewer = $reviewerId > 0 ? new \JH\User\User('id', $reviewerId) : null;
                    $reviewerLink = $reviewer && $reviewer->status() ? $reviewer->link() : 'Unknown';
                    $msg = \JH\Language::service()->trans('last.closed.by', [
                        '%user%' => $reviewerLink,
                        '%date%' => Time::timeTag((string) $closed['reviewon']),
                    ], 'report');
                } else {
                    $msg = 'Item was deleted and reports are closed.';
                }
                return [
                    'status'  => utf8_str('c'),
                    'deleted' => true,
                    'message' => utf8_str($msg),
                    'mc'      => utf8_str($deletedNotice),
                ];
            }

            return $this->formatResponse('0', \JH\Language::service()->trans('item.not.found', [], 'report'));
        }

        if ($action === 'u') {
            $closeAll = ($extra['us'] ?? '0') === 'yes' ? 'yes' : '0';
            if ($closeAll !== 'yes') {
                return $this->formatResponse('0', 'The reported item has been deleted. Check "Close all reports" to dismiss these reports.');
            }

            $openCount = (int) $this->db->run(
                "SELECT COUNT(*) FROM reports WHERE votedfor = ? AND type = ? AND dealtwith = '0'",
                [$itemId, $type],
                'COUNT'
            );
            if ($openCount <= 0) {
                return $this->formatResponse('0', \JH\Language::service()->trans('item.not.found', [], 'report'));
            }

            $this->db->run(
                "UPDATE reports SET dealtwith = '1', reviewby = ?, reviewon = ? WHERE votedfor = ? AND type = ? AND dealtwith = '0'",
                [$userId, Time::datetimeNow(), $itemId, $type]
            );

            return $this->formatResponse('1', \JH\Language::service()->trans('report.updated', [], 'report'));
        }

        return $this->formatResponse('0', \JH\Language::service()->trans('invalid.action', [], 'report'));
    }

    /**
     * Helper response formatter
     */
    private function formatResponse(string $status, string $message): array
    {
        return [
            'status'  => utf8_str($status),
            'message' => utf8_str($message)
        ];
    }
}
