<?php
declare(strict_types=1);

use JH\Http;
use JH\Misc\Smilies;

Http::releaseSessionLock();

$items = [];
foreach (Smilies::ANIMATED as $code => $file) {
    $items[] = [
        'code' => (string) $code,
        'name' => str_replace('a-', '', (string) $code),
        'src'  => Smilies::ANIMATED_PATH . $file . '.' . Smilies::ANIMATED_EXT,
        'kind' => 'animated',
    ];
}
foreach (Smilies::SMILIES as $code => $name) {
    $items[] = [
        'code' => (string) $code,
        'name' => (string) $name,
        'src'  => '',
        'kind' => 'static',
    ];
}

$json = json_encode(['items' => $items], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{"items":[]}';
Http::cachedPublicResponse($json, 'application/json; charset=utf-8', 3600);
