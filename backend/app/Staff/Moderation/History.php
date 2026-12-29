<?php
declare(strict_types=1);

namespace JH\Staff\Moderation;

use JH\DB\Dbexec;
use JH\Http;

final class History
{
    private const PAGE_SIZE = 25;

    public function __construct(private Dbexec $db = new Dbexec(true))
    {
    }

    public function fetch(array $types, int $page): array
    {
        if ($types === []) {
            return ['rows' => [], 'page' => 1, 'pages' => 1, 'total' => 0];
        }

        $placeholders = implode(', ', array_fill(0, count($types), '?'));
        $where = "r.dealtwith = '1' AND r.type IN ({$placeholders})";
        $params = $types;
        if (in_array('forum_post', $types, true)) {
            [$visibility, $bind] = ForumReportVisibility::condition(Http::getSession('CURUSER', []), $this->db);
            $where .= ' AND ' . $visibility;
            array_push($params, ...$bind);
        }
        $total = (int) $this->db->run("SELECT COUNT(*) FROM reports r WHERE {$where}", $params, 'COUNT');
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * self::PAGE_SIZE;
        $rows = $this->db->run(
            "SELECT r.id, r.type, r.votedfor, r.reason, r.addedon, r.reviewon,
                    reporter.username AS reporter, reviewer.username AS reviewer
             FROM reports r
             LEFT JOIN users reporter ON reporter.id = r.addedby
             LEFT JOIN users reviewer ON reviewer.id = r.reviewby
             WHERE {$where}
             ORDER BY r.reviewon DESC, r.id DESC
             LIMIT " . self::PAGE_SIZE . " OFFSET {$offset}",
            $params,
            'ALL'
        );

        return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total];
    }
}
