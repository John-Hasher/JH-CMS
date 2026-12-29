<?php
declare(strict_types=1);

use JH\Http;
use JH\Init\Init;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\Torrent\CollectionService;

$curuser = Http::getSession('CURUSER', []);
$userId = (int) ($curuser['id'] ?? 0);
$service = new CollectionService();
$csrf = new Csrf('torrent_collections_token');
$alert = null;

if (Http::method() === 'POST') {
    Init::loggedIn();
    if (!$csrf->verifyRequest()) {
        $alert = 'Session expired. Refresh the page and try again.';
    } else {
        try {
            $created = $service->create(
                $userId,
                (string) Http::post('title', ''),
                (string) Http::post('description', ''),
                (string) Http::post('visibility', 'public')
            );
            Http::flash('success', 'Collection created.');
            Http::redirect('/collections/' . rawurlencode($created['slug']) . '/', 303);
        } catch (\Throwable $e) {
            $alert = $e->getMessage();
        }
    }
}

$q = trim((string) Http::query('q', ''));
$page = max(1, (int) Http::query('page', 1));
$data = $service->listPublic($q, $page, 20);
$myCollections = $userId > 0 ? $service->listForUser($userId) : [];

Http::response(View::render('collections/index.latte', [
    'title'         => 'Curated Collections',
    'rows'          => $data['rows'],
    'total'         => $data['total'],
    'page'          => $data['page'],
    'pages'         => $data['pages'],
    'q'             => $q,
    'myCollections' => $myCollections,
    'loggedIn'      => $userId > 0,
    'csrfKey'       => 'torrent_collections_token',
    'csrfToken'     => $csrf->getToken(),
    'alert'         => $alert,
]));
