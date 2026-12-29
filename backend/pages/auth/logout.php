<?php
declare(strict_types=1);

use JH\Auth\Auth;
use JH\Http;

if (Http::method() !== 'POST') {
    Http::redirect('/home/');
}

$token = Http::post('_token', '');
if (!is_string($token) || $token === '' || Auth::authUser($token) <= 0) {
    Http::redirect('/home/');
}

Auth::logoutCookie();
Http::redirect('/login/');
