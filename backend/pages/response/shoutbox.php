<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Community\ShoutboxService;
use JH\DB\Dbexec;
use JH\Http;

$action = (string) Http::attribute('action', '');
$curuser = Http::getSession('CURUSER', Config::guests());
Http::releaseSessionLock();

$headers = ['Cache-Control' => 'private, no-store'];
$db = new Dbexec(true);
$svc = new ShoutboxService($db);
$settings = $svc->settings();

$audit = static function (string $act, string $target, array $details = []) use ($db, $curuser): void {
    try {
        $db->run(
            'INSERT INTO staff_audit (actor_id, actor_name, action, target, details, ip) VALUES (?, ?, ?, ?, ?, ?)',
            [
                (int) ($curuser['id'] ?? 0),
                mb_substr((string) ($curuser['username'] ?? ''), 0, 64),
                mb_substr($act, 0, 48),
                mb_substr($target, 0, 96),
                json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: null,
                substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            ],
            'EXEC'
        );
    } catch (\Throwable) {
    }
};

$payloadBase = static function () use ($svc, $curuser, $settings): array {
    $uid = (int) ($curuser['id'] ?? 0);
    $mute = $uid > 0 ? $svc->activeMute($uid) : null;
    $list = $svc->listMessages($curuser);

    return [
        'ok'           => true,
        'enabled'      => $settings['enabled'],
        'can_post'     => $svc->canPost($curuser) && $mute === null,
        'can_moderate' => $svc->canModerate($curuser),
        'muted'        => $mute !== null,
        'mute_info'    => $mute,
        'announcement' => $settings['announcement'],
        'refresh'      => $settings['refresh'],
        'max_length'   => $settings['max_length'],
        'items'        => $list['rows'],
    ];
};

if ($action === 'messages') {
    if (!$svc->canView($curuser)) {
        Http::json(['ok' => false, 'error' => 'Shoutbox is unavailable.'], 403, $headers);
    }
    Http::json($payloadBase(), 200, $headers);
}

if ($action === 'post') {
    $message = (string) Http::post('message', '');
    $res = $svc->postMessage($curuser, $message);
    if (!$res['ok']) {
        $status = str_contains((string) $res['error'], 'permission') || str_contains((string) $res['error'], 'muted')
            ? 403
            : 400;
        Http::json(['ok' => false, 'error' => $res['error']], $status, $headers);
    }
    $data = $payloadBase();
    $data['id'] = $res['id'];
    Http::json($data, 200, $headers);
}

if ($action === 'delete') {
    $id = (int) Http::post('id', 0);
    $res = $svc->deleteMessage($id, $curuser);
    if (!$res['ok']) {
        $status = $res['error'] === 'Permission denied.' ? 403 : 404;
        Http::json(['ok' => false, 'error' => $res['error']], $status, $headers);
    }
    if ($svc->canModerate($curuser)) {
        $audit('shoutbox.delete', 'shout:' . $id);
    }
    Http::json($payloadBase(), 200, $headers);
}

if ($action === 'mute') {
    $targetId = (int) Http::post('user_id', 0);
    $rawMin = trim((string) Http::post('minutes', ''));
    $minutes = ($rawMin !== '' && ctype_digit($rawMin) && (int) $rawMin > 0) ? (int) $rawMin : null;
    $reason = (string) Http::post('reason', '');
    $res = $svc->muteUser($targetId, $curuser, $minutes, $reason);
    if (!$res['ok']) {
        $status = $res['error'] === 'Permission denied.' ? 403 : 400;
        Http::json(['ok' => false, 'error' => $res['error']], $status, $headers);
    }
    $audit('shoutbox.mute', 'user:' . $targetId, ['minutes' => $minutes, 'reason' => $reason]);
    $data = $payloadBase();
    $data['message'] = 'User muted.';
    Http::json($data, 200, $headers);
}

if ($action === 'unmute') {
    if (!$svc->canModerate($curuser)) {
        Http::json(['ok' => false, 'error' => 'Permission denied.'], 403, $headers);
    }
    $targetId = (int) Http::post('user_id', 0);
    $svc->unmuteUser($targetId, $curuser);
    $audit('shoutbox.unmute', 'user:' . $targetId);
    $data = $payloadBase();
    $data['message'] = 'User unmuted.';
    Http::json($data, 200, $headers);
}

if ($action === 'purge') {
    $res = $svc->purgeMessages($curuser);
    if (!$res['ok']) {
        Http::json(['ok' => false, 'error' => $res['error']], 403, $headers);
    }
    $audit('shoutbox.purge', 'shoutbox', ['deleted' => $res['deleted']]);
    $data = $payloadBase();
    $data['deleted'] = $res['deleted'];
    $data['items'] = [];
    Http::json($data, 200, $headers);
}

Http::json(['ok' => false, 'error' => 'Not found.'], 404, $headers);
