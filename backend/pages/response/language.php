<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Http;
use JH\Init\Init;
use JH\Language;
use JH\Security\Csrf;
use JH\User\User;

if (Http::method() !== 'POST') {
    Http::redirect('/home/', 303);
}

Init::checkOrigin();

$rawRedirect = str_replace(["\r", "\n"], '', (string) Http::post('redirect', '/home/'));
$redirect = preg_match('#^/(?![/\\\\])#', $rawRedirect) === 1 ? $rawRedirect : '/home/';

$hasSession = Http::isSessionStarted() || Http::hasSessionCookie();
$csrf = new Csrf('lang_token');
$postedToken = (string) Http::post('lang_token', '');
$tokenOk = $hasSession
    ? ($csrf->verifyRequest() || Http::verifyGuestActionToken('lang_token', $postedToken))
    : Http::verifyGuestActionToken('lang_token', $postedToken);

if (!$tokenOk) {
    if ($hasSession) {
        Http::flash('warning', Language::service()->trans('settings.csrf', [], 'account'));
    }
    Http::redirect($redirect, 303);
}

$langId = filter_var(Http::post('language_id'), FILTER_VALIDATE_INT);
if ($langId === false || $langId === null || $langId <= 0) {
    if ($hasSession) {
        Http::flash('warning', Language::service()->trans('language.invalid', [], 'common'));
    }
    Http::redirect($redirect, 303);
}

$db = new Dbexec(true);
$row = $db->run('SELECT id, name, locale FROM languages WHERE id = ? LIMIT 1', [$langId], 'FETCH');
if (!is_array($row) || trim((string) ($row['locale'] ?? '')) === '') {
    if ($hasSession) {
        Http::flash('warning', Language::service()->trans('language.invalid', [], 'common'));
    }
    Http::redirect($redirect, 303);
}

$locale = (string) $row['locale'];
$curuser = Http::getSession('CURUSER', []);
$uid = is_array($curuser) ? (int) ($curuser['id'] ?? 0) : 0;

if ($uid > 0) {
    $db->run('UPDATE users SET language = ? WHERE id = ?', [$langId, $uid], 'STATUS');
    $curuser['language'] = $langId;
    Http::setSession('CURUSER', $curuser);
    Http::setSession('urefresh', 0);
    User::invalidateCache($uid, (string) ($curuser['username'] ?? ''));
}

if ($uid > 0 || $hasSession) {
    Http::setSession('locale', $locale);
    Http::setSession('locale_lng', (string) $langId);
    $csrf->refreshToken();
    Http::flash('success', Language::service()->trans('language.saved', [], 'common'));
} else {
    Http::setEphemeral('locale', $locale);
    Http::setEphemeral('locale_lng', (string) $langId);
}
Http::setPreferenceCookie('site_lang', (string) $langId);

Language::resetInstance();
Language::jsBundlePath($locale);

Http::redirect($redirect, 303);
