<?php
declare(strict_types=1);

use JH\Http;
use JH\Language;
use JH\Search\SavedSearchService;
use JH\Theme\View;

$user = Http::getSession('CURUSER', []);
$userId = (int) ($user['id'] ?? 0);
$items = (new SavedSearchService())->listForUser($userId);

Http::response(View::render('search/saved.latte', [
    'title' => Language::service()->trans('saved.searches', domain: 'common'),
    'items' => $items,
]));
