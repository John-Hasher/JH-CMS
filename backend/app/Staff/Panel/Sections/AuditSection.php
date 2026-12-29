<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\CsvExporter;
use JH\Common\DiffRenderer;
use JH\Network\GeoIp;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

/** Read-only log of changes made through the staff panel. */
final class AuditSection extends Section
{
    private const PAGE_SIZE = 50;

    public function key(): string
    {
        return 'audit';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('audit.title', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-clock-history';
    }

    public function order(): int
    {
        return 90;
    }

    public function permission(): string
    {
        return 'staff.audit.view';
    }

    public function group(): string
    {
        return \JH\Language::service()->trans('group.logs', [], 'staff');
    }

    public function description(): string
    {
        return \JH\Language::service()->trans('audit.description', [], 'staff');
    }

    public function summary(Context $ctx): ?string
    {
        $n = (int) $ctx->db->run('SELECT COUNT(*) FROM staff_audit WHERE created_at >= NOW() - INTERVAL 1 DAY', null, 'COUNT');
        return \JH\Language::service()->trans($n === 1 ? 'audit.summary.one' : 'audit.summary.many', ['%count%' => $n], 'staff');
    }

    public function permissions(): array
    {
        return ['staff.audit.view' => \JH\Language::service()->trans('audit.permission.label', [], 'staff')];
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'export') {
            return $this->exportCsv($ctx);
        }
        if ($ctx->action !== null && $ctx->action !== 'list') {
            return Result::notFound();
        }

        $q    = trim((string) $ctx->input('q', ''));
        $page = max(1, (int) $ctx->input('page', 1));
        $off  = ($page - 1) * self::PAGE_SIZE;
        $lim  = self::PAGE_SIZE + 1;               // one extra row tells us whether there is a next page

        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $rows = $ctx->db->run(
                "SELECT id, actor_id, actor_name, action, target, details, ip, created_at
                   FROM staff_audit
                  WHERE actor_name LIKE ? OR action LIKE ? OR target LIKE ?
                  ORDER BY id DESC LIMIT {$lim} OFFSET {$off}",
                [$like, $like, $like], 'ALL'
            );
        } else {
            $rows = $ctx->db->run(
                "SELECT id, actor_id, actor_name, action, target, details, ip, created_at
                   FROM staff_audit ORDER BY id DESC LIMIT {$lim} OFFSET {$off}",
                null, 'ALL'
            );
        }
        $rows = is_array($rows) ? $rows : [];

        $hasNext = count($rows) > self::PAGE_SIZE;
        $rows    = array_slice($rows, 0, self::PAGE_SIZE);

        foreach ($rows as &$row) {
            $decoded = json_decode((string) $row['details'], true);
            $row['details_pretty'] = $decoded === null
                ? ''
                : json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $row['diff_html'] = DiffRenderer::fromAuditDetails($decoded);
            $row['geo_flag']  = GeoIp::flagHtml((string) ($row['ip'] ?? ''));
        }
        unset($row);

        return Result::view('sections/audit.latte', [
            'rows'    => $rows,
            'q'       => $q,
            'page'    => $page,
            'hasNext' => $hasNext,
        ]);
    }

    private function exportCsv(Context $ctx): Result
    {
        $q = trim((string) $ctx->input('q', ''));
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $rows = $ctx->db->run(
                'SELECT id, created_at, actor_name, action, target, ip, details
                   FROM staff_audit
                  WHERE actor_name LIKE ? OR action LIKE ? OR target LIKE ?
                  ORDER BY id DESC LIMIT 2000',
                [$like, $like, $like],
                'ALL'
            );
        } else {
            $rows = $ctx->db->run(
                'SELECT id, created_at, actor_name, action, target, ip, details
                   FROM staff_audit ORDER BY id DESC LIMIT 2000',
                null,
                'ALL'
            );
        }
        $rows = is_array($rows) ? $rows : [];
        $csvRows = [];
        foreach ($rows as $r) {
            $csvRows[] = [
                (string) ($r['id'] ?? ''),
                (string) ($r['created_at'] ?? ''),
                (string) ($r['actor_name'] ?? ''),
                (string) ($r['action'] ?? ''),
                (string) ($r['target'] ?? ''),
                (string) ($r['ip'] ?? ''),
                (string) ($r['details'] ?? ''),
            ];
        }

        $csv = CsvExporter::make(['ID', 'Time', 'Staff', 'Action', 'Target', 'IP', 'Details'], $csvRows);
        return Result::download($csv, 'staff-audit-' . date('Ymd-His') . '.csv');
    }
}
