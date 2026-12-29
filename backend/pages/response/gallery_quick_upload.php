<?php
declare(strict_types=1);

use JH\Gallery;
use JH\Http;
use JH\Init\Init;

Init::loggedIn(true);
Init::verifyAjaxCsrf();

if (!permission('gallery')) {
    Http::json(['status' => '0', 'error' => 'Gallery permission required.'], 403);
}

$file = Http::file('image_file');
if (!$file) {
    Http::json(['status' => '0', 'error' => 'No image file provided.'], 422);
}

$res = (new Gallery(false))->uploadImage($file);
if (empty($res['success']) || empty($res['image']['filename'])) {
    Http::json(['status' => '0', 'error' => (string) ($res['message'] ?? 'Image upload failed.')], 422);
}

$filename = (string) $res['image']['filename'];
Http::json([
    'status'    => '1',
    'filename'  => $filename,
    'bbcode'    => '[image=' . $filename . ']',
    'thumb_url' => (string) ($res['image']['thumb_url'] ?? ('/image/' . rawurlencode($filename) . '/thumb/')),
    'url'       => (string) ($res['image']['url'] ?? ('/image/' . rawurlencode($filename) . '/full/')),
    'duplicate' => !empty($res['duplicate']),
]);
