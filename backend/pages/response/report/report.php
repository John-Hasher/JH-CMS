<?php

use JH\Init\Init;
use JH\Http;
use JH\Report;
use JH\Security\Csrf;

if (Http::method() !== 'POST') {
    Http::json(['status' => '0', 'response' => lang()->trans('method.not.allowed', domain: 'error')], 405);
}

Init::loggedIn(true);

$CURUSER = Http::getSession('CURUSER');

// Guard: Authentication
if (empty($CURUSER['id']) || (int)$CURUSER['id'] <= 0) {
    Http::json(['status' => '0', 'response' => lang()->trans('unauthorized', domain: 'report')]);
}

// Extract inputs
$action       = Http::post('rq', '');
$resourceId   = filter_input(INPUT_POST, 'ri', FILTER_VALIDATE_INT);
$resourceType = Http::post('rt', '');
$userId       = (int)$CURUSER['id'];

// Guard: Input validation
if (!$action || !$resourceId || $resourceId <= 0 || !is_string($resourceType) || !$resourceType) {
    Http::json(['status' => '0', 'response' => lang()->trans('invalid.parameters', domain: 'report')]);
}

if ($resourceType === 'forum_post') {
    $csrf = new Csrf('community_token', 'HTTP_X_CSRF_TOKEN');
    if (!$csrf->verifyRequest()) {
        Http::json(['status' => $action === 'c' ? '1' : '0', 'response' => lang()->trans('csrf.invalid', domain: 'report')], 403);
    }
    $forumReport = new Report\ForumPost();
    $reason = Http::post('r', '');
    $result = match ($action) {
        'c' => $forumReport->check($CURUSER, $resourceId),
        'r' => is_string($reason)
            ? $forumReport->submit($CURUSER, $resourceId, $reason)
            : ['status' => '0', 'response' => lang()->trans('invalid.parameters', domain: 'report')],
        default => ['status' => '1', 'response' => lang()->trans('invalid.action', domain: 'report')],
    };
    Http::json($result);
}

Init::verifyAjaxCsrf();

// Route to corresponding action class
$result = match ($action) {
    'c' => (new Report\Check())->execute($userId, $resourceId, $resourceType),
    'r' => (new Report\Action())->execute($userId, $resourceId, $resourceType, Http::post('r', '')),
    default => ['status' => '0', 'response' => lang()->trans('invalid.action', domain: 'report')],
};

Http::json($result);
