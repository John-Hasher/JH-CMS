<?php

use JH\Common\Config;
use JH\Community\Forum;
use JH\Http;
use JH\Init\Init;
use JH\Misc\Misc;
use JH\Page\Pagination;
use JH\Theme\View;

$community = new Forum();
$user = Http::getSession('CURUSER', Config::GUESTS);

if (!$community->isEnabled()) {
    Misc::showError(lang()->trans('title', domain: 'community'), lang()->trans('disabled', domain: 'community'), false);
}
if (!$community->canVisit($user)) {
    if ((int) ($user['id'] ?? 0) <= 0) {
        Init::loggedIn();
    }
    Misc::showError(lang()->trans('title', domain: 'community'), lang()->trans('no.access.forum', domain: 'community'), false);
}

$page = max(1, (int) Http::attribute('communityPage', Http::query('page', 1)));
$query = Http::query('query', '');
$query = is_string($query) ? trim(mb_substr($query, 0, 100)) : '';
$listing = $query === ''
    ? $community->groups($user, $page)
    : $community->searchTopics($query, $page, $user);
$pagination = new Pagination();
$pagination->set($listing['total'], $query === '' ? Forum::PAGE_SIZE : $community->topicsPerPage(), '/community/', $listing['page']);
if ($query !== '') {
    $pagination->setUrlsuffix('?query=' . rawurlencode($query));
}

Http::response(View::render('community/home.latte', [
    'title' => lang()->trans('title', domain: 'community'),
    'groups' => $listing['groups'] ?? [],
    'query' => $query,
    'topics' => $listing['rows'] ?? [],
    'page' => $listing['page'],
    'totalPages' => $listing['totalPages'],
    'paginationHtml' => $pagination->view(),
]));
