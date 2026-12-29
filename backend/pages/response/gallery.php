<?php

declare(strict_types=1);

use JH\Common\Config;
use JH\Gallery;
use JH\Http;

$action = (string) Http::attribute('action', '');
$curuser = Http::getSession('CURUSER', Config::guests());
$userId = (int) ($curuser['id'] ?? 0);
$headers = ['Cache-Control' => 'private, no-store'];

if ($userId <= 0) {
    Http::json(['success' => false, 'message' => 'Authentication required.'], 401, $headers);
}

$gallery = new Gallery(false);

switch ($action) {
    case 'list':
        if (!permission('gallery')) {
            Http::json(['success' => false, 'message' => 'Permission denied.'], 403, $headers);
        }
        Http::releaseSessionLock();
        $filters = [
            'q' => (string) Http::query('q', ''),
            'album_id' => (string) Http::query('album_id', ''),
            'format' => (string) Http::query('format', ''),
            'sort' => (string) Http::query('sort', 'newest'),
            'page' => (int) Http::query('page', 1),
            'per_page' => (int) Http::query('per_page', 18),
        ];
        $result = $gallery->listUserImages($filters);
        $result['albums'] = $gallery->getUserAlbums();
        $result['quota'] = $gallery->getUserQuota();
        Http::json(['success' => true, 'data' => $result], 200, $headers);

    case 'upload':
        if (!permission('gallery')) {
            Http::json(['success' => false, 'message' => 'Permission denied.'], 403, $headers);
        }
        $file = Http::file('image') ?? Http::file('image_file');
        if (!$file) {
            Http::json(['success' => false, 'message' => 'No image file provided.'], 422, $headers);
        }
        $options = [
            'title' => (string) Http::post('title', ''),
            'caption' => (string) Http::post('caption', ''),
            'album_id' => Http::post('album_id', '') !== '' ? (int) Http::post('album_id') : null,
            'is_spoiler' => Http::post('is_spoiler', '0') === '1',
        ];
        $res = $gallery->uploadImage($file, $options);
        if (empty($res['success'])) {
            Http::json(['success' => false, 'message' => (string) ($res['message'] ?? 'Upload failed.')], 422, $headers);
        }
        $res['quota'] = $gallery->getUserQuota();
        Http::json(['success' => true, 'data' => $res], 200, $headers);

    case 'transform':
        if (!permission('gallery')) {
            Http::json(['success' => false, 'message' => 'Permission denied.'], 403, $headers);
        }
        $imageId = (int) Http::post('image_id', 0);
        $op = (string) Http::post('op', '');
        $maxW = Http::post('max_width', '') !== '' ? (int) Http::post('max_width') : null;
        $maxH = Http::post('max_height', '') !== '' ? (int) Http::post('max_height') : null;
        $res = $gallery->transformImage($imageId, $op, $maxW, $maxH);
        if (empty($res['success'])) {
            Http::json(['success' => false, 'message' => (string) ($res['message'] ?? 'Transform failed.')], 422, $headers);
        }
        $res['quota'] = $gallery->getUserQuota();
        Http::json(['success' => true, 'data' => $res], 200, $headers);

    case 'avatar':
        if (!permission('gallery')) {
            Http::json(['success' => false, 'message' => 'Permission denied.'], 403, $headers);
        }
        $imageId = (int) Http::post('image_id', 0);
        $res = $gallery->setAsAvatar($imageId);
        if (empty($res['success'])) {
            Http::json(['success' => false, 'message' => (string) ($res['message'] ?? 'Failed to set avatar.')], 422, $headers);
        }
        Http::json(['success' => true, 'data' => $res], 200, $headers);

    case 'bulk':
        if (!permission('gallery')) {
            Http::json(['success' => false, 'message' => 'Permission denied.'], 403, $headers);
        }
        $op = (string) Http::post('op', '');
        $idsRaw = Http::post('ids', '');
        $ids = array_filter(array_map('intval', explode(',', (string) $idsRaw)));
        if ($ids === []) {
            $ids = array_filter(array_map('intval', Http::postArray('ids')));
        }

        if ($op === 'delete') {
            $count = $gallery->bulkDelete($ids);
            Http::json([
                'success' => true,
                'data' => [
                    'affected' => $count,
                    'message' => sprintf('Deleted %d image(s).', $count),
                    'quota' => $gallery->getUserQuota(),
                ],
            ], 200, $headers);
        } elseif ($op === 'move_album') {
            $albumId = Http::post('album_id', '') !== '' ? (int) Http::post('album_id') : null;
            $count = $gallery->bulkMoveToAlbum($ids, $albumId);
            Http::json([
                'success' => true,
                'data' => [
                    'affected' => $count,
                    'message' => sprintf('Updated %d image(s).', $count),
                ],
            ], 200, $headers);
        } else {
            Http::json(['success' => false, 'message' => 'Unsupported bulk operation.'], 422, $headers);
        }

    default:
        Http::json(['success' => false, 'message' => 'Unknown gallery action.'], 404, $headers);
}
