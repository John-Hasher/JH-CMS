<?php
declare(strict_types=1);

use JH\Http;
use JH\Language;
use JH\Page\Pagination;
use JH\Theme\View;
use JH\Torrent\BookmarkService;

$user = Http::getSession('CURUSER', []);
$userId = (int) ($user['id'] ?? 0);
$page = max(1, (int) Http::attribute('pg', 1));

$data = (new BookmarkService())->listForUser($userId, $page, 25);
$paginationHtml = '';
if ($data['totalPages'] > 1) {
    $pager = new Pagination();
    $pager->set($data['total'], 25, '/bookmarks/', $page);
    $paginationHtml = $pager->view();
}

Http::response(View::render('torrent/bookmarks.latte', [
    'title'          => Language::service()->trans('bookmarks', domain: 'common'),
    'items'          => $data['items'],
    'total'          => $data['total'],
    'page'           => $page,
    'totalPages'     => $data['totalPages'],
    'paginationHtml' => $paginationHtml,
]));
