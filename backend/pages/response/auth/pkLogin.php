<?php
use JH\Http;
use JH\Auth\Auth as AU;
use JH\Common\Config;
use JH\Security\Csrf;

if (Http::method() !== 'POST') {
    Http::json(["error" => lang()->trans('method.not.allowed', domain: 'error')], 405);
    exit;
}

\JH\Init\Init::checkOrigin();
$csrf = new Csrf('auth_token', 'HTTP_X_CSRF_TOKEN');
if (!$csrf->verifyRequest()) {
    Http::json(["error" => lang()->trans('csrf.expiry', domain: 'common')], 403);
    exit;
}

$curuser = Http::getSession('CURUSER');
if (isset($curuser['id']) && $curuser['id'] > 0) {
    $csrfState = Http::getSession('auth_token');
    AU::logoutCookie();
    Http::setSession('auth_token', $csrfState);
}

$input = json_decode(Http::request()->getContent(), true);
$action = Http::attribute('sel');

if ($action === "check") {
    $name = $input['username'] ?? null;
    if (!empty($name)) {
        $do = AU::passkeyLogin($name);
        $resp = ($do['status'] === false) ? ["error" => $do['msg']] : $do['msg'];
        Http::json($resp);
    } else {
        Http::json(["error" => lang()->trans('username.missing', domain: 'auth')], 400);
    }
} elseif ($action === "login") {
    if (!$input || !isset($input['response'])) {
        Http::json(["error" => lang()->trans('payload.invalid', domain: 'auth')], 400);
    } else {
        $do = AU::passkeyVerify($input);
        if ($do['status'] === false) {
            Http::json($do['msg'], 400);
        } else {
            $csrf->refreshToken();

            Http::json($do['msg']);
        }
    }
} else {
    Http::response(lang()->trans('action.invalid', domain: 'error'), 400);
}
