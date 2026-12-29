<?php

declare(strict_types=1);

use JH\Gallery;
use JH\Http;
use JH\Routes\Load;
use JH\Theme\View;

$slug = trim((string) Http::attribute('slug', ''));
if ($slug === '') {
    Load::error(404);
}

$curuser = Http::getSession('CURUSER');
$viewerId = (int) ($curuser['id'] ?? 0) ?: null;

$gallery = new Gallery(true);
$album = $gallery->getPublicAlbum($slug, $viewerId);

if (!$album) {
    Load::error(404);
}

Http::response(View::render('image/album.latte', [
    'title' => $album['name'] . ' - Gallery Album',
    'album' => $album,
    'isOwner' => $viewerId !== null && (int) $album['user_id'] === $viewerId,
]));
