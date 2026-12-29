<?php
declare(strict_types=1);

use JH\Http;
use JH\Torrent\BookmarkService;

$user = Http::getSession('CURUSER', []);
$userId = (int) ($user['id'] ?? 0);

$payload = json_decode((string) Http::request()->getContent(), true);
if (!is_array($payload)) {
    $payload = Http::request()->request->all();
}
$torrentId = (int) ($payload['torrent_id'] ?? $payload['id'] ?? 0);

$res = (new BookmarkService())->toggle($userId, $torrentId);
Http::json($res, $res['ok'] ? 200 : 400);
