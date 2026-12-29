<?php
declare(strict_types=1);

use JH\Http;
use JH\Init\Init;
use JH\Language;
use JH\Log;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\User\EmailChange;
use JH\User\User;

Init::loggedIn();
$currentUser = Http::getSession('CURUSER', []);
$userId = (int) ($currentUser['id'] ?? 0);
$lang = Language::service();
$token = (string) Http::attribute('etkn', '');
$csrf = new Csrf('email_confirm_token');

if ($token === '') {
    Http::flash('danger', $lang->trans('settings.email.link.invalid', [], 'account'));
    Http::redirect('/accountsettings/#security', 303);
}

if (Http::method() === 'POST') {
    if (!$csrf->verifyRequest()) {
        Http::flash('danger', $lang->trans('settings.csrf', [], 'account'));
        Http::redirect('/accountsettings/#security', 303);
    }
    try {
        (new EmailChange())->confirm($userId, $token);
        User::invalidateCache($userId, (string) ($currentUser['username'] ?? ''));
        Http::setSession('urefresh', 0);
        $csrf->refreshToken();
        Http::flash('success', $lang->trans('settings.email.changed', [], 'account'));
    } catch (InvalidArgumentException $e) {
        Http::flash('danger', $lang->trans($e->getMessage(), [], 'account'));
    } catch (Throwable $e) {
        (new Log())->error('account', 'Email change confirmation failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
        Http::flash('danger', $lang->trans('settings.error', [], 'account'));
    }
    Http::redirect('/accountsettings/#security', 303);
}

Http::response(View::render('account/email-confirm.latte', [
    'title' => $lang->trans('settings.email.change', [], 'account'),
    'token' => $token,
    'csrfKey' => 'email_confirm_token',
    'csrfToken' => $csrf->getToken(),
]));
