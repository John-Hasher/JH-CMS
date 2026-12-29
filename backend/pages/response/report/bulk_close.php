<?php
declare(strict_types=1);

use JH\Http;
use JH\Init\Init;
use JH\Security\Csrf;
use JH\Staff\Moderation\ModPanel;
use JH\Staff\Moderation\Report;

Init::loggedIn(true);

if (Http::method() !== 'POST') {
    Http::json(['status' => '0', 'message' => 'Method not allowed'], 405);
}

$csrf = new Csrf('report_manage_token', 'HTTP_X_CSRF_TOKEN');
if (!$csrf->verifyRequest()) {
    Http::json(['status' => '0', 'message' => lang()->trans('csrf.invalid', domain: 'report')], 403);
}

$type = trim((string) Http::post('type', ''));
if (!\in_array($type, ['torrents', 'users', 'blog', 'comments', 'userwall', 'forum_post', 'images'], true)
    || !permission('mod.panel')
    || !permission(ModPanel::permissionFor($type))) {
    Http::json(['status' => '0', 'message' => 'Permission denied'], 403);
}

$rawIds = Http::post('ids', '');
$ids = array_values(array_unique(array_filter(
    array_map('intval', explode(',', (string) $rawIds)),
    static fn(int $id): bool => $id > 0
)));
if ($ids === []) {
    Http::json(['status' => '0', 'message' => 'No items selected'], 422);
}

$comment = mb_substr(trim((string) Http::post('comment', 'Bulk closed by moderator.')), 0, 1000);
$report = new Report();
$closed = 0;
foreach (array_slice($ids, 0, 100) as $id) {
    $report->updateReportStatus($id, $type, $comment, 'yes');
    $closed++;
}

Http::json(['status' => '1', 'closed' => $closed]);
