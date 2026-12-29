<?php
use JH\Http;
use JH\Auth\Auth as AU;
use JH\Common\Config;
use JH\Init\Init;
use JH\Security\Csrf;

Init::loggedIn();

Init::checkOrigin();

// 2. Validate CSRF Token from the incoming 'X-CSRF-Token' header
$csrf = new Csrf('auth_token', 'HTTP_X_CSRF_TOKEN');
if (!$csrf->verifyRequest()) {
    Http::json(["error" => lang()->trans('csrf.expiry', domain: 'common')], 403);
    exit;
}

$action = Http::attribute('sel');

if ($action === "create") {
    if (Http::method() !== 'POST') {
        Http::json(["error" => lang()->trans('method.not.allowed', domain: 'error')], 405);
        exit;
    }
    // Read JSON payload using Http wrapper
    $input = json_decode(Http::request()->getContent(), true);
    $do = AU::passkeyCreate($input);

    // Rotate token on successful passkey registration to prevent reuse
    if (isset($do['status']) && $do['status'] === true) {
        $csrf->refreshToken();
    }

    Http::json($do);
} elseif ($action === "register") {
    if (Http::query('action') !== "start") {
        Http::json(["error" => lang()->trans('request.invalid', domain: 'auth')], 400);
        exit;
    }
    $do = AU::passkeyRegister();
    Http::json($do);
} else {
    Http::response(lang()->trans('response.missing', domain: 'auth'), 400);
}
