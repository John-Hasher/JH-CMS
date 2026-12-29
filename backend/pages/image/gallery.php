<?php

use JH\Gallery;
use JH\Http;
use JH\Init\Init;
use JH\Security\Csrf;
use JH\Theme\View;

Init::loggedIn();
if (!permission('gallery')) {
    Http::response(View::render('error/error.latte', [
        'title' => lang()->trans('gallery', domain: 'gallery'),
        'message' => lang()->trans('image.unauthorized', domain: 'gallery'),
    ]), 403);
}

$gallery = new Gallery(false);
$csrfKey = 'gallery_token';
$csrf = new Csrf($csrfKey);

$flash = Http::getSession('gallery_message');
Http::setSession('gallery_message', null);
$alertMessage = \is_array($flash) ? ($flash['text'] ?? '') : '';
$alertClass = \is_array($flash) ? ($flash['class'] ?? 'theme-info') : 'theme-info';

if (Http::method() === 'POST') {
    if (!$csrf->verifyRequest()) {
        $alertMessage = lang()->trans('csrf', domain: 'gallery');
        $alertClass = 'theme-danger';
    } else {
        $action = (string) Http::post('action', '');
        $redirectUrl = '/gallery/';

        if ($action === 'upload') {
            $file = Http::file('image_file');
            if (!$file) {
                Http::setSession('gallery_message', [
                    'text' => lang()->trans('no.image.selected', domain: 'gallery'),
                    'class' => 'theme-danger',
                ]);
                Http::redirect($redirectUrl, 303);
            }
            $options = array_filter([
                'title' => (string) Http::post('custom_title', ''),
                'caption' => (string) Http::post('custom_caption', ''),
                'album_id' => Http::post('album_id', '') !== '' ? (int) Http::post('album_id') : null,
                'is_spoiler' => Http::post('is_spoiler', '0') === '1',
            ], static fn ($v) => $v !== '' && $v !== null && $v !== false);

            $res = $options === [] ? $gallery->uploadImage($file) : $gallery->uploadImage($file, $options);
            Http::setSession('gallery_message', [
                'text' => (string) ($res['message'] ?? ''),
                'class' => !empty($res['success']) ? 'theme-success' : 'theme-danger',
            ]);
            Http::redirect($redirectUrl, 303);
        } elseif ($action === 'edit_metadata') {
            $imageId = (int) Http::post('image_id', 0);
            $title = (string) Http::post('custom_title', '');
            $caption = (string) Http::post('custom_caption', '');
            $rawAlbum = Http::post('album_id', null);
            $rawSpoiler = Http::post('is_spoiler', null);

            if ($rawAlbum === null && $rawSpoiler === null) {
                $res = $gallery->updateMetadata($imageId, $title, $caption);
            } else {
                $albumParam = ($rawAlbum !== null && $rawAlbum !== '') ? (int) $rawAlbum : ($rawAlbum === '' ? 0 : null);
                $spoilerParam = $rawSpoiler !== null ? ($rawSpoiler === '1') : null;
                $res = $gallery->updateMetadata($imageId, $title, $caption, $albumParam, $spoilerParam);
            }
            Http::setSession('gallery_message', [
                'text' => (string) ($res['message'] ?? ''),
                'class' => !empty($res['success']) ? 'theme-success' : 'theme-danger',
            ]);
            Http::redirect($redirectUrl, 303);
        } elseif ($action === 'delete') {
            $imageId = (int) Http::post('image_id', 0);
            $res = $gallery->deleteImage($imageId);
            Http::setSession('gallery_message', [
                'text' => (string) ($res['message'] ?? ''),
                'class' => !empty($res['success']) ? 'theme-success' : 'theme-danger',
            ]);
            Http::redirect($redirectUrl, 303);
        } elseif ($action === 'create_album' && method_exists($gallery, 'createAlbum')) { /** @phpstan-ignore function.alreadyNarrowedType */
            $name = (string) Http::post('album_name', '');
            $description = (string) Http::post('album_description', '');
            $visibility = (string) Http::post('album_visibility', 'private');
            $res = $gallery->createAlbum($name, $description, $visibility);
            Http::setSession('gallery_message', [
                'text' => (string) ($res['message'] ?? ''),
                'class' => !empty($res['success']) ? 'theme-success' : 'theme-danger',
            ]);
            Http::redirect($redirectUrl, 303);
        } elseif ($action === 'update_album' && method_exists($gallery, 'updateAlbum')) { /** @phpstan-ignore function.alreadyNarrowedType */
            $albumId = (int) Http::post('album_id', 0);
            $name = (string) Http::post('album_name', '');
            $description = (string) Http::post('album_description', '');
            $visibility = (string) Http::post('album_visibility', 'private');
            $ok = $gallery->updateAlbum($albumId, $name, $description, $visibility);
            Http::setSession('gallery_message', [
                'text' => $ok ? 'Album updated.' : 'Failed to update album.',
                'class' => $ok ? 'theme-success' : 'theme-danger',
            ]);
            Http::redirect($redirectUrl, 303);
        } elseif ($action === 'delete_album' && method_exists($gallery, 'deleteAlbum')) { /** @phpstan-ignore function.alreadyNarrowedType */
            $albumId = (int) Http::post('album_id', 0);
            $ok = $gallery->deleteAlbum($albumId);
            Http::setSession('gallery_message', [
                'text' => $ok ? 'Album deleted (images kept as uncategorized).' : 'Album not found.',
                'class' => $ok ? 'theme-success' : 'theme-danger',
            ]);
            Http::redirect($redirectUrl, 303);
        } else {
            Http::setSession('gallery_message', [
                'text' => lang()->trans('invalid.action', domain: 'gallery'),
                'class' => 'theme-danger',
            ]);
            Http::redirect($redirectUrl, 303);
        }
    }
}

/** @phpstan-ignore function.alreadyNarrowedType */
$hasQuery = method_exists(Http::class, 'query');
$filters = [
    'q' => $hasQuery ? (string) Http::query('q', '') : '',
    'album_id' => $hasQuery ? (string) Http::query('album_id', '') : '',
    'format' => $hasQuery ? (string) Http::query('format', '') : '',
    'sort' => $hasQuery ? (string) Http::query('sort', 'newest') : 'newest',
    'page' => $hasQuery ? max(1, (int) Http::query('page', 1)) : 1,
    'per_page' => 24,
];

/** @phpstan-ignore function.alreadyNarrowedType */
if (method_exists($gallery, 'listUserImages')) {
    $listing = $gallery->listUserImages($filters);
    $images = $listing['items'];
    $pagination = [
        'total' => $listing['total'],
        'page' => $listing['page'],
        'pages' => $listing['pages'],
        'per_page' => $listing['per_page'],
    ];
} else {
    $images = $gallery->getUserImages();
    $pagination = ['total' => count($images), 'page' => 1, 'pages' => 1, 'per_page' => 24];
}

/** @phpstan-ignore function.alreadyNarrowedType */
$albums = method_exists($gallery, 'getUserAlbums') ? $gallery->getUserAlbums() : [];
/** @phpstan-ignore function.alreadyNarrowedType */
$quota = method_exists($gallery, 'getUserQuota') ? $gallery->getUserQuota() : null;
/** @phpstan-ignore function.alreadyNarrowedType */
$gallerySettings = method_exists($gallery, 'settings')
    ? $gallery->settings()
    : ['allowed_formats' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'], 'max_file_mb' => 5];

$csrfToken = $csrf->getToken();

Http::response(View::render('image/gallery.latte', [
    'title' => lang()->trans('gallery', domain: 'gallery'),
    'images' => $images,
    'albums' => $albums,
    'quota' => $quota,
    'gallerySettings' => $gallerySettings,
    'filters' => $filters,
    'pagination' => $pagination,
    'alertMessage' => $alertMessage,
    'alertClass' => $alertClass,
    'csrfKey' => $csrfKey,
    'csrfToken' => $csrfToken,
]));
