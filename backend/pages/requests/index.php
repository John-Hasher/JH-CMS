<?php
declare(strict_types=1);

use JH\Http;
use JH\Init\Init;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\Torrent\Category;
use JH\Torrent\RequestService;

$curuser = Http::getSession('CURUSER', []);
$userId = (int) ($curuser['id'] ?? 0);
$service = new RequestService();
$csrf = new Csrf('torrent_requests_token');
$alert = null;
$notice = null;

if (Http::method() === 'POST') {
    Init::loggedIn();
    if (!$csrf->verifyRequest()) {
        $alert = 'Session expired. Refresh the page and try again.';
    } else {
        $title = (string) Http::post('title', '');
        $categoryId = (int) Http::post('category_id', 0);
        $imdbId = (string) Http::post('imdb_id', '');
        $description = (string) Http::post('description', '');
        try {
            $newId = $service->create($userId, $categoryId, $title, $imdbId, $description);
            Http::flash('success', 'Torrent request posted.');
            Http::redirect("/requests/{$newId}/", 303);
        } catch (\Throwable $e) {
            $alert = $e->getMessage();
        }
    }
}

$status = (string) Http::query('status', 'open');
if (!in_array($status, ['open', 'filled', 'all'], true)) {
    $status = 'open';
}
$catFilter = max(0, (int) Http::query('cat', 0));
$q = trim((string) Http::query('q', ''));
$sort = Http::query('sort', 'votes') === 'newest' ? 'newest' : 'votes';
$page = max(1, (int) Http::query('page', 1));

$data = $service->list($status, $catFilter, $q, $sort, $page, 20, $userId);
$categories = (new Category())->parentCats();

Http::response(View::render('requests/index.latte', [
    'title'       => 'Torrent Requests',
    'rows'        => $data['rows'],
    'total'       => $data['total'],
    'page'        => $data['page'],
    'pages'       => $data['pages'],
    'status'      => $status,
    'catFilter'   => $catFilter,
    'q'           => $q,
    'sort'        => $sort,
    'categories'  => $categories,
    'loggedIn'    => $userId > 0,
    'csrfKey'     => 'torrent_requests_token',
    'csrfToken'   => $csrf->getToken(),
    'alert'       => $alert,
    'notice'      => $notice,
]));
