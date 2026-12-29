<?php
use JH\Http;
use JH\Auth\Auth as AU;
use JH\Security\Csrf;
use JH\Common\Config;
use JH\Language;
use JH\Log;
use JH\Network\Network;
use JH\Theme\View;

$site_config = Config::siteConfig();
$lang        = Language::service();
$curuser     = Http::getSession('CURUSER');
$csrfKey     = 'auth_token';
$csrf        = new Csrf($csrfKey, 'HTTP_X_CSRF_TOKEN');

$try      = (int) Http::getSession('login_try', 0);
$username = (string) Http::post('username', '');
$pass     = (string) Http::post('password', '');
$rp       = Http::query('r') ?: Http::post('r');

// Only internal paths are allowed as a return URL (prevents open redirect)
$rturl = '';
if (!empty($rp)) {
    $candidate = str_replace(["\r", "\n"], '', urldecode($rp));
    if (preg_match('#^/(?![/\\\\])#', $candidate)) {
        $rturl = $candidate;
    }
}

$alert = null;
$twofa = false;

if (Http::method() === 'POST') {
    $ok = false;

    if (!$csrf->verifyRequest()) {
        $msg = 'session expired. Please refresh the page and try again.';
    } elseif (Http::post('twofa_cancel') !== null && Http::post('twofa_cancel') !== '') {
        AU::cancelTwoFactor();
        $msg = $lang->trans('login.2fa.cancelled', [], 'auth');
    } elseif (Http::post('otp_code') !== null) {
        $auth = AU::completeTwoFactor((string) Http::post('otp_code', ''));
        $ok   = (bool) $auth['status'];
        $msg  = $auth['msg'];
        $twofa = !$ok && AU::twoFactorPending();
    } elseif ($username !== '' && $pass !== '') {
        $auth = AU::userLogin($username, $pass);
        $ok   = (bool) $auth['status'];
        $msg  = $auth['msg'];
        $twofa = !empty($auth['twofa']);
    } else {
        $msg = $lang->trans('no.empty.box', [], 'auth');
    }

    if ($ok) {
        $csrf->refreshToken();
        Http::setSession('login_try', 0);
        Http::redirect(rtrim((string) $site_config['SITEURL'], '/') . ($rturl !== '' ? $rturl : '/home/'));
    }

    if ($try > 3) {
        (new Log())->warning('auth', 'Multiple failed login attempts detected', [
            'username' => $username,
            'ip'       => Network::getIP(),
            'try'      => $try,
        ]);
    }
    if ($twofa && !empty($auth['twofa'])) {
        $alert = ['type' => 'info', 'text' => $msg];
    } else {
        Http::setSession('login_try', $try + 1);
        $alert = ['type' => 'warning', 'text' => $msg];
    }
}

if (Http::method() === 'GET' && ($curuser['id'] ?? 0) > 0) {
    Http::redirect(rtrim((string) $site_config['SITEURL'], '/') . '/home/');
}

Http::response(View::render('auth/login.latte', [
    'csrf_key'   => $csrfKey,
    'csrf_token' => $csrf->getToken(),
    'username'   => $username,
    'twofa'      => $twofa,
    'return_to'  => $rturl !== '' ? $rturl : null,
    'alert'      => $alert,
]));
