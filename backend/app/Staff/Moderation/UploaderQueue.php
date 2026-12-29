<?php
declare(strict_types=1);

namespace JH\Staff\Moderation;

use JH\DB\Dbexec;

final class UploaderQueue
{
    private const PAGE_SIZE = 10;

    public function __construct(private Dbexec $db)
    {
    }

    public function summary(): array
    {
        $row = $this->db->run(
            "SELECT SUM(rstatus IN ('no', 'on')) AS pending,
                    SUM(rstatus = 'yes') AS finished,
                    SUM(rstatus IN ('no', 'on') AND view = 'no') AS unviewed
               FROM ucontrol",
            null,
            'FETCH'
        );
        return [
            'pending' => (int) $row['pending'],
            'finished' => (int) $row['finished'],
            'unviewed' => (int) $row['unviewed'],
        ];
    }

    public function listing(string $mode, string $filter, string $query, int $page, int $userId): array
    {
        if (!in_array($mode, ['pending', 'finished'], true)
            || !in_array($filter, $mode === 'pending' ? ['all', 'unviewed', 'unattended', 'open', 'mine'] : ['all'], true)) {
            throw new \InvalidArgumentException('Invalid uploader queue filter');
        }

        $where = [$mode === 'finished' ? "r.rstatus = 'yes'" : "r.rstatus IN ('no', 'on')"];
        $params = [];
        switch ($filter) {
            case 'unviewed': $where[] = "r.view = 'no'"; break;
            case 'unattended': $where[] = "r.rstatus = 'no'"; break;
            case 'open': $where[] = "r.rstatus = 'on'"; break;
            case 'mine':
                $where[] = 'r.amod = ?';
                $params[] = $userId;
                break;
        }
        if ($query !== '') {
            $where[] = "u.username LIKE ? ESCAPE '='";
            $params[] = '%' . strtr($query, ['=' => '==', '%' => '=%', '_' => '=_']) . '%';
        }
        $from = ' FROM ucontrol r LEFT JOIN users u ON u.id = r.uid WHERE ' . implode(' AND ', $where);
        $total = (int) $this->db->run('SELECT COUNT(*)' . $from, $params, 'COUNT');
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = max(1, min($page, $pages));
        $offset = ($page - 1) * self::PAGE_SIZE;
        $rows = $this->db->run(
            'SELECT r.id, r.uid, r.rdate, r.lmod, r.lact, r.rstatus, r.view, r.viewby, r.viewon, r.rerdate'
            . $from . ' ORDER BY COALESCE(r.rerdate, r.rdate) DESC, r.id DESC LIMIT ' . self::PAGE_SIZE . " OFFSET {$offset}",
            $params,
            'ALL'
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }
}
