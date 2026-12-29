<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Http;

$user = Http::getSession('CURUSER', []);
if (!\is_array($user) || (int) ($user['id'] ?? 0) <= 0) {
    Http::json(['items' => []], 401, ['Cache-Control' => 'private, no-store']);
}
Http::releaseSessionLock();

$q = trim((string) Http::query('q', ''));
if ($q === '' || mb_strlen($q) > 32) {
    Http::json(['items' => []], 200, ['Cache-Control' => 'private, no-store']);
}

$like = addcslashes($q, '%_\\') . '%';
$rows = (new Dbexec(true))->run(
    "SELECT username, avatar
       FROM users
      WHERE enabled = 'yes' AND status = 'confirmed' AND deleted = 0
        AND username LIKE ?
      ORDER BY username ASC
      LIMIT 8",
    [$like],
    'ALL'
) ?: [];

$defaultAvatar = (string) (Config::siteConfig()['de_avatar'] ?? '/static/images/default-avatar.svg');
$items = [];
foreach ($rows as $row) {
    $avatar = trim((string) ($row['avatar'] ?? ''));
    $items[] = [
        'username' => (string) $row['username'],
        'avatar'   => $avatar !== '' ? $avatar : $defaultAvatar,
    ];
}

Http::json(['items' => $items], 200, ['Cache-Control' => 'private, max-age=30']);
