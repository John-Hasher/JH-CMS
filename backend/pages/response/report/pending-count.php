<?php
declare(strict_types=1);

use JH\Http;
use JH\Staff\Moderation\ModPanel;
use JH\Staff\Moderation\Report;

$headers = ['Cache-Control' => 'private, no-store'];
$user = Http::getSession('CURUSER');
if (!is_array($user) || (int) ($user['id'] ?? 0) <= 0) {
    Http::json(['error' => 'Authentication required'], 401, $headers);
}
if (!permission('mod.panel')) {
    Http::json(['error' => 'Forbidden'], 403, $headers);
}
Http::releaseSessionLock();

$types = ModPanel::permittedTypes();
$count = $types === [] ? 0 : (new Report())->countPending($types);
Http::json(['count' => $count], 200, $headers);
