<?php
declare(strict_types=1);

use JH\Http;
use JH\Init\Init;
use JH\Language;
use JH\Chat\Chat;
use JH\Chat\View as ChatView;
use JH\Misc\Misc;
use JH\Security\Csrf;
use JH\Theme\View;

Init::loggedIn();

// 1. Validate target user
$tUser = Http::attribute('cu');
if (!isset($tUser)) {
    Misc::showError();
}
$u = Init::activeUser();
$targetUserId = trim((string) $tUser);

$chat = new ChatView($targetUserId);
if (!$chat->status() || $u->id() === (int) $chat->to) {
    Misc::showError();
}

$lang = Language::service();
$partnerUsername = $chat->toObj->name();
$threadUrl = '/messages/' . rawurlencode($partnerUsername) . '/';

// 2. JSON keyset fetch (?before=ID or ?after=ID) for Load Older & live polling
if (Http::method() === 'GET' && Http::query('format') === 'json') {
    Http::releaseSessionLock();
    $before = Http::query('before');
    $after = Http::query('after');
    $beforeId = is_numeric($before) && (int) $before > 0 ? (int) $before : null;
    $afterId = is_numeric($after) && (int) $after > 0 ? (int) $after : null;
    $data = $chat->messages(40, $beforeId, $afterId);
    Http::json([
        'ok'       => true,
        'messages' => $data['messages'],
        'hasMore'  => $data['hasMore'],
        'oldestId' => $data['oldestId'],
        'newestId' => $data['newestId'],
    ]);
}

$csrfKey = 'chat_csrf';
$csrf = new Csrf($csrfKey, 'HTTP_X_CSRF_TOKEN');
$acceptsJson = Http::isAjax() || str_contains(strtolower((string) Http::request()->headers->get('Accept', '')), 'application/json');

// 3. Handle message submission (AJAX JSON or PRG HTML form)
if (Http::method() === 'POST') {
    $rawBody = Http::request()->getContent();
    $jsonBody = is_string($rawBody) && str_starts_with(ltrim($rawBody), '{') ? json_decode($rawBody, true) : null;
    $submittedMsg = is_array($jsonBody)
        ? trim((string) ($jsonBody['msg'] ?? ''))
        : trim((string) Http::post('msg', ''));
    $csrfProvided = is_array($jsonBody)
        ? (string) ($jsonBody[$csrfKey] ?? '')
        : null;

    $csrfOk = $csrfProvided !== null
        ? $csrf->validateToken($csrfProvided) || $csrf->verifyRequest()
        : $csrf->verifyRequest();

    if (!$csrfOk) {
        if ($acceptsJson) {
            Http::json(['ok' => false, 'error' => $lang->trans('csrf.expiry', [], 'common')], 403);
        }
        Http::flash('danger', $lang->trans('send.failed', [], 'chat'));
        Http::redirect($threadUrl, 303);
    }

    $blockReason = $chat->blockReason();
    if ($blockReason === 'friends_only' || $blockReason === 'staff_only') {
        $errKey = $blockReason === 'friends_only' ? 'privacy.friends.only' : 'privacy.staff.only';
        $errMsg = $lang->trans($errKey, [], 'chat');
        if ($acceptsJson) {
            Http::json(['ok' => false, 'error' => $errMsg], 403);
        }
        Http::flash('warning', $errMsg);
        Http::redirect($threadUrl, 303);
    }

    $sent = $chat->sendMessage($submittedMsg);
    if ($sent === null) {
        if ($acceptsJson) {
            Http::json(['ok' => false, 'error' => $lang->trans('send.failed', [], 'chat')], 400);
        }
        Http::flash('danger', $lang->trans('send.failed', [], 'chat'));
        Http::redirect($threadUrl, 303);
    }

    $csrf->refreshToken();
    if ($acceptsJson) {
        Http::json([
            'ok'        => true,
            'message'   => $sent,
            'csrfToken' => $csrf->getToken(),
        ]);
    }
    Http::redirect($threadUrl, 303);
}

// 4. Load initial keyset thread & sidebar conversations
$thread = $chat->messages(40);
$conversations = Chat::conversations((int) $u->id(), 25);

Http::response(View::render('chat/view.latte', [
    'title'             => $lang->trans('msg', [], 'common') . ' - ' . $partnerUsername,
    'threadUrl'         => $threadUrl,
    'partnerId'         => (int) $chat->to,
    'partnerUsername'   => $partnerUsername,
    'userName'          => $chat->toObj->name(true),
    'partnerAvatar'     => $chat->toObj->avatar(),
    'partnerProfileUrl' => '/user/' . rawurlencode($partnerUsername) . '/',
    'onlineIcon'        => $chat->toObj->online(true),
    'onlineText'        => $chat->toObj->online(),
    'isBot'             => $chat->isBot(),
    'isDeleted'         => $chat->isDeleted(),
    'canMessage'        => $chat->canSendMessage(),
    'messageBlockReason' => $chat->blockReason(),
    'messages'          => $thread['messages'],
    'hasMore'           => $thread['hasMore'],
    'oldestId'          => $thread['oldestId'],
    'newestId'          => $thread['newestId'],
    'conversations'     => $conversations,
    'csrfKey'           => $csrfKey,
    'csrfToken'         => $csrf->getToken(),
]));
