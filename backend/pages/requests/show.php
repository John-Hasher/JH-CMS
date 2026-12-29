<?php
declare(strict_types=1);

use JH\Http;
use JH\Init\Init;
use JH\Misc\Misc;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\Torrent\RequestService;
use JH\User\Permissions;

$id = (int) Http::attribute('id', 0);
$action = (string) Http::attribute('action', 'view');
$curuser = Http::getSession('CURUSER', []);
$userId = (int) ($curuser['id'] ?? 0);
$isStaff = $userId > 0 && (Permissions::can($curuser, 'torrents.edit') || Permissions::can($curuser, 'admin.full'));

$service = new RequestService();
$csrf = new Csrf('torrent_requests_token');

if ($action === 'vote' && Http::method() === 'POST') {
    Init::loggedIn(Http::isAjax());
    if (!$csrf->verifyRequest() && !Http::isAjax()) {
        Http::flash('warning', 'Session expired.');
        Http::redirect("/requests/{$id}/", 303);
    }
    if (Http::isAjax()) {
        Init::verifyAjaxCsrf();
    }
    try {
        $res = $service->toggleVote($id, $userId);
        if (Http::isAjax()) {
            Http::json(['status' => '1', 'voted' => $res['voted'], 'votes' => $res['votes']]);
        }
        Http::redirect("/requests/{$id}/", 303);
    } catch (\Throwable $e) {
        if (Http::isAjax()) {
            Http::json(['status' => '0', 'error' => $e->getMessage()], 400);
        }
        Http::flash('warning', $e->getMessage());
        Http::redirect("/requests/{$id}/", 303);
    }
}

if ($action === 'fill' && Http::method() === 'POST') {
    Init::loggedIn();
    if (!$csrf->verifyRequest()) {
        Http::flash('warning', 'Session expired.');
        Http::redirect("/requests/{$id}/", 303);
    }
    $torrentInput = trim((string) Http::post('torrent_id', ''));
    if (preg_match('/t(\d+)\.html/i', $torrentInput, $m)) {
        $torrentId = (int) $m[1];
    } else {
        $torrentId = (int) preg_replace('/\D+/', '', $torrentInput);
    }
    if ($service->fill($id, $userId, $torrentId)) {
        Http::flash('success', 'Request marked as filled and voters have been notified.');
    } else {
        Http::flash('warning', 'Could not fill request. Check that the torrent ID exists and the request is still open.');
    }
    Http::redirect("/requests/{$id}/", 303);
}

if ($action === 'delete' && Http::method() === 'POST') {
    Init::loggedIn();
    if (!$csrf->verifyRequest()) {
        Http::flash('warning', 'Session expired.');
        Http::redirect("/requests/{$id}/", 303);
    }
    if ($service->delete($id, $userId, $isStaff)) {
        Http::flash('success', 'Request deleted.');
        Http::redirect('/requests/', 303);
    }
    Http::flash('warning', 'Unable to delete request.');
    Http::redirect("/requests/{$id}/", 303);
}

$req = $service->get($id, $userId);
if ($req === null) {
    Misc::showError(null, 'Request not found.', false);
}

Http::response(View::render('requests/show.latte', [
    'title'     => $req['title'] . ' - Torrent Request',
    'req'       => $req,
    'loggedIn'  => $userId > 0,
    'canDelete' => $isStaff || ($userId > 0 && $userId === (int) $req['user_id']),
    'csrfKey'   => 'torrent_requests_token',
    'csrfToken' => $csrf->getToken(),
]));
