<?php

use JH\Init\Init;
use JH\Http;
use JH\Misc\Misc;
use JH\Staff\Moderation\ModPanel;
use JH\Staff\Moderation\ReportManage;
use JH\Security\Csrf;

Init::loggedIn(true);

$csrf = new Csrf('report_manage_token', 'HTTP_X_CSRF_TOKEN');
if (!$csrf->verifyRequest()) {
    Http::json(['status' => '0', 'message' => lang()->trans('csrf.invalid', domain: 'report')], 403);
}

$CURUSER = Http::getSession('CURUSER');

// Guard 1: Mod Panel Permission Check
if (!permission('mod.panel')) {
    Misc::showError();
}

// Input extraction & validation
$action = Http::post('r', '');
$itemId = filter_input(INPUT_POST, 'i', FILTER_VALIDATE_INT);
$type   = Http::post('t', '');

// Guard 2: Parameter existence
if (!$action || !$itemId || (int) $itemId <= 0 || !$type) {
    Misc::showError();
}

if (!in_array($type, ['torrents', 'users', 'blog', 'comments', 'userwall', 'forum', 'forum_post', 'images'], true)
    || !permission('mod.panel')
    || !permission(ModPanel::permissionFor($type))) {
    Misc::showError();
}

if ($type === 'forum') {
    Http::json(['status' => '0', 'message' => lang()->trans('forum.unavailable', domain: 'report')], 409);
}

// Additional payload parameters for update action
$extraData = [
    'us' => Http::post('us', '0'),
    'ci' => Http::post('ci', '')
];

// Execute service layer
$service = new ReportManage();
$response = $service->process((int)$CURUSER['id'], $action, $itemId, $type, $extraData);

Http::json($response);
