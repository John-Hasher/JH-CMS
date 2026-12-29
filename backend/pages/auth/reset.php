<?php
use JH\Auth\Auth;
use JH\Auth\Register;
use JH\Http;
use JH\Misc\Misc;
use JH\Security\Csrf;
use JH\Theme\View;

$user = Http::getSession('CURUSER');
if (($user['id'] ?? 0) > 0) {
    Misc::showError();
}

$csrfKey = 'reset_password_token';
$csrf    = new Csrf($csrfKey);

if (Http::method() === 'POST') {
    $token    = (string) Http::post('token', '');
    $valToken = Auth::recoveryCheck($token);
    if (!$csrf->verifyRequest()) {
        Http::setSession('reset_error', lang()->trans('csrf.expiry', domain: 'common'));
        Http::redirect($token !== '' ? '/account/reset/' . urlencode($token) . '/' : '/account/reset/', 303);
    }
    if ($valToken['status'] === false) {
        Http::setSession('reset_submit', lang()->trans('reset.expiry', domain: 'auth'));
        Http::redirect('/account/reset/', 303);
    }
    $pass  = (string) Http::post('password', '');
    $npass = (string) Http::post('confirm_password', '');
    if ($pass !== $npass) {
        Http::setSession('reset_error', lang()->trans('check.pass', domain: 'auth'));
        Http::redirect('/account/reset/' . urlencode($token) . '/', 303);
    }
    $do = (new Register())->resetPassword($pass, $valToken['id']);
    if ($do) {
        $csrf->refreshToken();
        Http::setSession('reset_submit', lang()->trans('reset.success', domain: 'auth'));
        Http::redirect('/account/reset/', 303);
    }
    Http::setSession('reset_error', lang()->trans('reset.failed', domain: 'auth'));
    Http::redirect('/account/reset/' . urlencode($token) . '/', 303);
}

$submit = Http::getSession('reset_submit', false);
$error  = Http::getSession('reset_error', null);
Http::setSession('reset_submit', null);
Http::setSession('reset_error', null);

$token = (string) Http::attribute('ptkn', '');
if (!$submit) {
    $valToken = Auth::recoveryCheck($token);
    if ($valToken['status'] === false) {
        $submit = lang()->trans('reset.expiry', domain: 'auth');
    }
}

Http::response(View::render('auth/reset.latte', [
    'submit'     => $submit,
    'error'      => is_string($error) ? $error : null,
    'token'      => $token,
    'csrf_key'   => $csrfKey,
    'csrf_token' => $csrf->getToken(),
]));
