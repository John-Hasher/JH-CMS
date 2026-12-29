<?php
declare(strict_types=1);

use JH\Http;
use JH\Init\Init;
use JH\Language;
use JH\Chat\Chat;
use JH\Misc\Misc;
use JH\Theme\View;

Init::loggedIn();

$curuser = Http::getSession('CURUSER');
$uid = (int) ($curuser['id'] ?? 0);
if ($uid <= 0) {
    Misc::showError();
}

Http::response(View::render('chat/list.latte', [
    'title'         => Language::service()->trans('msg', domain: 'common'),
    'conversations' => Chat::conversations($uid, 50),
]));
