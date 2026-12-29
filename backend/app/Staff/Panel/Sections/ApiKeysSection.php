<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Common\CsvExporter;
use JH\Security\ApiKeyService;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

/**
 * Staff review panel for member JSON API key requests & active tokens.
 * Preserves full request history (pending, approved, rejected, revoked).
 */
final class ApiKeysSection extends Section
{
    public function key(): string
    {
        return 'api-keys';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('apikeys.title', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-key-fill';
    }

    public function order(): int
    {
        return 22;
    }

    public function permission(): string
    {
        return 'staff.api.manage';
    }

    public function group(): string
    {
        return \JH\Language::service()->trans('group.access.control', [], 'staff');
    }

    public function description(): string
    {
        return \JH\Language::service()->trans('apikeys.description', [], 'staff');
    }

    public function summary(Context $ctx): ?string
    {
        try {
            $n = (int) $ctx->db->run("SELECT COUNT(*) FROM api_key_requests WHERE status = 'pending'", null, 'COUNT');
            return $n === 1 ? '1 pending request' : "{$n} pending requests";
        } catch (\Throwable) {
            return null;
        }
    }

    public function permissions(): array
    {
        return ['staff.api.manage' => 'Review API key requests and manage API keys'];
    }

    public function handle(Context $ctx): Result
    {
        $service = new ApiKeyService($ctx->db);

        if ($ctx->isPost()) {
            if ($ctx->action === 'toggle-api') {
                $enabled = (($ctx->post['api_enabled'] ?? '0') === '1');
                Config::set($ctx->db, 'api_enabled', 'features', $enabled, (int) $ctx->user['id']);
                Audit::log($ctx, 'api.toggle', 'app_config_settings', ['api_enabled' => $enabled]);
                return Result::redirect(
                    $ctx->baseUrl,
                    $enabled ? 'JSON API enabled for all users.' : 'JSON API disabled for all users.',
                    'success'
                );
            }

            $reqId = (int) ($ctx->post['request_id'] ?? 0);
            $keyId = (int) ($ctx->post['key_id'] ?? 0);
            $note = trim((string) ($ctx->post['note'] ?? ''));

            if ($ctx->action === 'approve' && $reqId > 0) {
                $issued = $service->approveRequest($reqId, (int) $ctx->user['id'], $note);
                Audit::log($ctx, 'api_key.approve', (string) $reqId, ['prefix' => $issued['prefix'], 'note' => $note]);
                return Result::redirect($ctx->baseUrl, 'API key request approved and token issued.', 'success');
            }

            if ($ctx->action === 'reject' && $reqId > 0) {
                if ($service->rejectRequest($reqId, (int) $ctx->user['id'], $note)) {
                    Audit::log($ctx, 'api_key.reject', (string) $reqId, ['note' => $note]);
                    return Result::redirect($ctx->baseUrl, 'API key request rejected.', 'success');
                }
                return Result::redirect($ctx->baseUrl, 'Could not reject request.', 'warning');
            }

            if ($ctx->action === 'revoke' && $keyId > 0) {
                if ($service->revokeKey($keyId, (int) $ctx->user['id'], true, $note)) {
                    Audit::log($ctx, 'api_key.revoke', (string) $keyId, ['note' => $note]);
                    return Result::redirect($ctx->baseUrl, 'API key revoked.', 'success');
                }
                return Result::redirect($ctx->baseUrl, 'Could not revoke key.', 'warning');
            }

            return Result::redirect($ctx->baseUrl, 'Invalid action.', 'warning');
        }

        $status = (string) ($ctx->query['status'] ?? 'all');
        if (!\in_array($status, ['all', 'pending', 'approved', 'rejected', 'revoked'], true)) {
            $status = 'all';
        }
        $q = trim((string) ($ctx->query['q'] ?? ''));
        $page = max(1, (int) ($ctx->query['page'] ?? 1));

        if ($ctx->action === 'export') {
            $exportData = $service->listAllRequests($status === 'all' ? null : $status, $q, 1, 100);
            $csvRows = [];
            foreach ($exportData['rows'] as $r) {
                $csvRows[] = [
                    (string) ($r['id'] ?? ''),
                    (string) ($r['username'] ?? ('#' . ($r['user_id'] ?? ''))),
                    (string) ($r['app_name'] ?? ''),
                    (string) ($r['scopes'] ?? ''),
                    (string) ($r['status'] ?? ''),
                    (string) ($r['reviewer_name'] ?? ''),
                    (string) ($r['review_note'] ?? ''),
                    (string) ($r['created_at'] ?? ''),
                    (string) ($r['reviewed_at'] ?? ''),
                ];
            }
            $csv = CsvExporter::make(['ID', 'User', 'App', 'Scopes', 'Status', 'Reviewer', 'Note', 'Requested At', 'Reviewed At'], $csvRows);
            return Result::download($csv, 'api-key-requests-' . date('Ymd-His') . '.csv');
        }

        $data = $service->listAllRequests($status === 'all' ? null : $status, $q, $page, 25);

        return Result::view('sections/api-keys.latte', [
            'rows'       => $data['rows'],
            'counts'     => $data['counts'],
            'total'      => $data['total'],
            'page'       => $data['page'],
            'pages'      => $data['pages'],
            'status'     => $status,
            'q'          => $q,
            'apiEnabled' => (bool) (Config::siteConfig()['api_enabled'] ?? true),
        ]);
    }
}
