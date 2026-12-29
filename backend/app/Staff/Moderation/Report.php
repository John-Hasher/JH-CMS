<?php
declare(strict_types=1);

namespace JH\Staff\Moderation;

use JH\Http;
use JH\Common\Time;
use JH\DB\Dbexec;

class Report extends Moderation
{
    private ModComment $modCommentService;

    public function __construct(?ModComment $modCommentService = null, ?Dbexec $db = null)
    {
        parent::__construct($db);
        $this->modCommentService = $modCommentService ?? new ModComment($this->db);
    }

    public function countPending(array $types): int
    {
        if ($types === []) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($types), '?'));
        $where = "r.dealtwith = '0' AND r.type IN ({$placeholders})";
        $params = $types;
        if (in_array('forum_post', $types, true)) {
            [$visibility, $bind] = ForumReportVisibility::condition(Http::getSession('CURUSER', []), $this->db);
            $where .= ' AND ' . $visibility;
            array_push($params, ...$bind);
        }
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM reports r WHERE {$where}",
            $params,
            'COUNT'
        );
    }

    /**
     * Distinct open reported items grouped by tab key ('forum_post' mapped to 'forum').
     *
     * @param list<string> $types
     * @return array<string, int>
     */
    public function countPendingByType(array $types): array
    {
        $valid = array_values(array_intersect($types, self::ALLOWED_TYPES));
        if ($valid === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, \count($valid), '?'));
        $where = "r.dealtwith = '0' AND r.type IN ({$placeholders})";
        $params = $valid;
        if (\in_array('forum_post', $valid, true)) {
            [$visibility, $bind] = ForumReportVisibility::condition(Http::getSession('CURUSER', []), $this->db);
            $where .= ' AND ' . $visibility;
            array_push($params, ...$bind);
        }

        $rows = $this->db->run(
            "SELECT r.type, COUNT(DISTINCT r.votedfor) AS cnt FROM reports r WHERE {$where} GROUP BY r.type",
            $params,
            'ALL'
        ) ?: [];

        $counts = [];
        foreach ($rows as $row) {
            $key = (string) ($row['type'] ?? '');
            if ($key === 'forum_post') {
                $key = 'forum';
            }
            $counts[$key] = ($counts[$key] ?? 0) + (int) ($row['cnt'] ?? 0);
        }
        return $counts;
    }

    /**
     * Retrieves open, unresolved reports for a specific item
     */
    public function getOpenReports(int $itemId, string $type): array
    {
        if (!\in_array($type, self::ALLOWED_TYPES, true)) {
            return ['status' => utf8_str('0')];
        }

        $stmt = $this->db->run(
            "SELECT addedby, reason, addedon
             FROM reports
             WHERE votedfor = ? AND type = ? AND dealtwith = '0'
             ORDER BY addedon DESC",
            [$itemId, $type]
        );

        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $count = \count($rows);
        if ($count === 0) {
            return ['status' => utf8_str('0')];
        }

        \JH\User\User::preload(array_column($rows, 'addedby'));

        $reports = [];
        foreach ($rows as $res) {
            $user = new \JH\User\User('id', $res['addedby']);
            $userLink = $user->link();

            $reports[] = [
                'r' => utf8_str($res['reason']),
                'b' => utf8_str($userLink),
                'o' => utf8_str(Time::timeTag($res['addedon']))
            ];
        }

        return [
            'status' => utf8_str('1'),
            'count'  => utf8_str((string)$count),
            'data'   => $reports
        ];
    }

    /**
     * Updates moderation status and handles report closure workflows
     */
    public function updateReportStatus(
        int $itemId,
        string $type,
        ?string $modComment = null,
        string $closeAll = '0',
        string $modChanged = ''
    ): void
    {
        if (!\in_array($type, self::ALLOWED_TYPES, true)) {
            return;
        }

        $userId = Http::getSession('CURUSER')['id'] ?? null;
        $now = Time::datetimeNow();
        $table = self::resourceTable($type);

        if ($modChanged === '1') {
            $this->db->run(
                "UPDATE {$table} SET reviewby = ?, onreview = 'yes', reviewon = ? WHERE id = ?",
                [$userId, $now, $itemId]
            );
            $this->safeAddComment($type, $itemId, "SYSTEM: MODERATOR CHANGED");
        }

        if ($closeAll === 'yes') {
            // Close resource report status
            $this->db->run(
                "UPDATE {$table} SET onreview = 'no', reported = 'no', reviewby = ?, reviewfon = ? WHERE id = ?",
                [$userId, $now, $itemId]
            );

            // Mark reports as dealt with
            $this->db->run(
                "UPDATE reports SET dealtwith = '1', reviewby = ?, reviewon = ? WHERE votedfor = ? AND type = ? AND dealtwith = '0'",
                [$userId, $now, $itemId, $type]
            );

            if (!empty($modComment)) {
                $this->safeAddComment($type, $itemId, $modComment);
            }
            $this->safeAddComment($type, $itemId, "SYSTEM: MODERATION COMPLETED");
        } else {
            if (!empty($modComment) && $closeAll === '0') {
                $this->safeAddComment($type, $itemId, $modComment);
            } else {
                $this->db->run(
                    "UPDATE {$table} SET reviewby = ?, onreview = 'yes', reviewon = ? WHERE id = ?",
                    [$userId, $now, $itemId]
                );
                $this->safeAddComment($type, $itemId, "SYSTEM: STARTED MODERATION");
            }
        }
    }

    private function safeAddComment(string $type, int $itemId, ?string $comment): void
    {
        try {
            $this->modCommentService->addComment($type, $itemId, $comment);
        } catch (\RuntimeException) {
            // Target item was already deleted; report closure still succeeded.
        }
    }
}
