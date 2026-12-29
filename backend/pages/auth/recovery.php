<?php
use JH\Auth\Auth;
use JH\Auth\HVerify;
use JH\Common\Config;
use JH\Http;
use JH\Misc\Misc;
use JH\Security\Csrf;
use JH\Theme\View;

$user = Http::getSession('CURUSER');
if (($user['id'] ?? 0) > 0) {
    Misc::showError();
}

$site_config = Config::siteConfig();
$csrfKey     = 'recovery_token';
$csrf        = new Csrf($csrfKey);
$captcha     = new HVerify();

if (Http::method() === 'POST') {
    $email = trim((string) Http::post('email', ''));
    if (!$csrf->verifyRequest()) {
        Http::setSession('recovery_error', lang()->trans('csrf.expiry', domain: 'common'));
        Http::setSession('recovery_email', $email);
        Http::redirect('/account/recovery/', 303);
    }

    $captchaField = match ($site_config['captcha'] ?? '') {
        'turnstile' => 'cf-turnstile-response',
        'hcaptcha'  => 'h-captcha-response',
        default     => 'code',
    };
    if (!$captcha->verifyChallenge(Http::post($captchaField))) {
        Http::setSession('recovery_error', lang()->trans('verify.failed', domain: 'auth'));
        Http::setSession('recovery_email', $email);
        Http::redirect('/account/recovery/', 303);
    }

    Auth::recoveryPassword($email);
    $csrf->refreshToken();
    Http::setSession('recovery_submitted', true);
    Http::redirect('/account/recovery/', 303);
}

$submit = (bool) Http::getSession('recovery_submitted', false);
$error  = Http::getSession('recovery_error', null);
$email  = (string) Http::getSession('recovery_email', '');
Http::setSession('recovery_submitted', null);
Http::setSession('recovery_error', null);
Http::setSession('recovery_email', null);

Http::response(View::render('auth/recovery.latte', [
    'submit'     => $submit,
    'error'      => is_string($error) ? $error : null,
    'email'      => $email,
    'csrf_key'   => $csrfKey,
    'csrf_token' => $csrf->getToken(),
    'captcha'    => $captcha,
]));
