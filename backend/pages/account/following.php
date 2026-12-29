<?php
declare(strict_types=1);

use JH\Http;
use JH\Init\Init;
use JH\Theme\View;
use JH\User\FollowService;

Init::loggedIn();
$curuser = Http::getSession('CURUSER', []);
$uid = (int) ($curuser['id'] ?? 0);

$service = new FollowService();
$feed = $service->feed($uid, 40, 0);
$followingCount = $service->followingCount($uid);
$followerCount = $service->followerCount($uid);

Http::response(View::render('account/following.latte', [
    'title'          => 'Following Feed',
    'frame_caption'  => 'Following Feed',
    'items'          => $feed,
    'followingCount' => $followingCount,
    'followerCount'  => $followerCount,
]));
