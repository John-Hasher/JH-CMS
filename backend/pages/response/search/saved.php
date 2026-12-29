<?php
declare(strict_types=1);

use JH\Http;
use JH\Search\SavedSearchService;

$user = Http::getSession('CURUSER', []);
$userId = (int) ($user['id'] ?? 0);
$action = (string) Http::attribute('action', '');
$svc = new SavedSearchService();

if ($action === 'delete') {
    $id = (int) Http::attribute('id', 0);
    $deleted = $svc->delete($userId, $id);
    Http::json(['ok' => $deleted]);
}

if ($action === 'save') {
    $payload = json_decode((string) Http::request()->getContent(), true);
    if (!is_array($payload)) {
        $payload = Http::request()->request->all();
    }
    $query = trim((string) ($payload['query'] ?? ''));
    $filters = is_array($payload['filters'] ?? null) ? $payload['filters'] : [];
    $res = $svc->create($userId, $query, $filters);
    Http::json($res, $res['ok'] ? 200 : 400);
}

Http::json(['ok' => false, 'error' => 'Invalid action.'], 400);
