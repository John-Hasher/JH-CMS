<?php
use JH\User\Social;
use JH\Http;
use JH\Language;
use JH\Log;
JH\Init\Init::loggedIn(true);
JH\Init\Init::verifyAjaxCsrf();

$r = filter_var(Http::post('r'), FILTER_VALIDATE_INT);
$a = Http::post('a') ?? '';
$p = Http::post('p') ?? '';
$lang = Language::service();
if (Http::method() !== 'POST' || $r === false || $r === null || $r <= 0) {
    Http::json(['success' => false, 'response' => $lang->trans('invalid.request', [], 'social')], 400);
}

try {
    $result = match ($a) {
        'r' => Social::sendRequest($r),
        'u' => Social::respondToRequest($r, (string) $p),
        'd' => Social::unfriend($r),
        default => ['success' => false, 'response' => $lang->trans('invalid.request', [], 'social')],
    };
    Http::json($result);
} catch (Throwable $e) {
    (new Log())->error('social', 'Social action failed', ['action' => $a, 'error' => $e->getMessage()]);
    Http::json(['success' => false, 'response' => $lang->trans('request.failed', [], 'social')], 500);
}
