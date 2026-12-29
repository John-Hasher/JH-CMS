<?php
declare(strict_types=1);

use JH\Http;
use JH\Init\Init;
use JH\User\FollowService;
use JH\User\User;

Init::loggedIn(true);
Init::verifyAjaxCsrf();

$curuser = Http::getSession('CURUSER', []);
$followerId = (int) ($curuser['id'] ?? 0);
$targetName = rawurldecode(trim((string) Http::attribute('name', '')));

if ($targetName === '') {
    Http::json(['status' => '0', 'error' => 'Invalid target user.'], 422);
}

$target = new User('name', $targetName);
if (!$target->status()) {
    Http::json(['status' => '0', 'error' => 'User not found.'], 404);
}

$targetId = (int) $target->id();
if ($followerId <= 0 || $targetId <= 0 || $followerId === $targetId) {
    Http::json(['status' => '0', 'error' => 'Invalid target user.'], 422);
}

$result = (new FollowService())->toggle(
    $followerId,
    $targetId,
    (string) ($curuser['username'] ?? 'Someone')
);

Http::json([
    'status'    => '1',
    'following' => $result['following'],
    'followers' => $result['followers'],
]);
