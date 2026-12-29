<?php
declare(strict_types=1);

use JH\DB\Dbexec;
use JH\Http;
use JH\Init\Init;
use JH\Misc\Misc;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\Torrent\CollectionService;
use JH\User\Permissions;

$curuser = Http::getSession('CURUSER', []);
$userId = (int) ($curuser['id'] ?? 0);
$isStaff = $userId > 0 && (Permissions::can($curuser, 'torrents.edit') || Permissions::can($curuser, 'admin.full'));
$service = new CollectionService();
$csrf = new Csrf('torrent_collections_token');
$action = (string) Http::attribute('action', 'view');
$collectionId = (int) Http::attribute('id', 0);

if (Http::method() === 'POST' && in_array($action, ['add', 'remove', 'delete'], true)) {
    Init::loggedIn();
    $rawRedirect = str_replace(["\r", "\n"], '', (string) Http::post('redirect', '/collections/'));
    $redirect = preg_match('#^/(?![/\\\\])#', $rawRedirect) === 1 ? $rawRedirect : '/collections/';

    if (!$csrf->verifyRequest()) {
        Http::flash('warning', 'Session expired.');
        Http::redirect($redirect, 303);
    }

    if ($action === 'add') {
        $torrentId = (int) preg_replace('/\D+/', '', (string) Http::post('torrent_id', ''));
        $note = (string) Http::post('note', '');
        if ($service->addTorrent($collectionId, $userId, $torrentId, $note, $isStaff)) {
            Http::flash('success', 'Torrent added to collection.');
        } else {
            Http::flash('warning', 'Could not add torrent to collection.');
        }
        if ($redirect === '/collections/') {
            $slugRow = (new Dbexec(true))->run('SELECT slug FROM torrent_collections WHERE id = ?', [$collectionId], 'FETCH');
            if (is_array($slugRow) && !empty($slugRow['slug'])) {
                $redirect = '/collections/' . rawurlencode((string) $slugRow['slug']) . '/';
            }
        }
        Http::redirect($redirect, 303);
    }

    if ($action === 'remove') {
        $torrentId = (int) Http::post('torrent_id', 0);
        if ($service->removeTorrent($collectionId, $userId, $torrentId, $isStaff)) {
            Http::flash('success', 'Torrent removed from collection.');
        }
        Http::redirect($redirect, 303);
    }

    if ($action === 'delete') {
        if ($service->delete($collectionId, $userId, $isStaff)) {
            Http::flash('success', 'Collection deleted.');
            Http::redirect('/collections/', 303);
        }
        Http::flash('warning', 'Unable to delete collection.');
        Http::redirect($redirect, 303);
    }
}

$slug = (string) Http::attribute('slug', '');
$collection = $service->getBySlug($slug);
if ($collection === null) {
    Misc::showError(null, 'Collection not found.', false);
}

$canManage = $isStaff || ($userId > 0 && $userId === (int) $collection['user_id']);

Http::response(View::render('collections/show.latte', [
    'title'      => $collection['title'] . ' - Collection',
    'collection' => $collection,
    'canManage'  => $canManage,
    'csrfKey'    => 'torrent_collections_token',
    'csrfToken'  => $csrf->getToken(),
]));
