<?php
declare(strict_types=1);
// GET /editor/  -> editor data for the JS editor (Textbox::jsData)

use JH\Http;
use Symfony\Component\HttpFoundation\Response;

if (!in_array(Http::method(), ['GET', 'HEAD'], true)) {
    Http::send(new Response('', 405, ['Allow' => 'GET, HEAD']));
}
Http::releaseSessionLock();

try {
    $json = json_encode(
        \JH\Common\Textbox::jsData(),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );
} catch (\Throwable $e) {
    // never let a browser cache a failure
    error_log('editor endpoint: ' . $e->getMessage());
    Http::send(new Response('{"error":"editor data unavailable"}', 500, [
        'Content-Type' => 'application/json; charset=utf-8',
        'Cache-Control' => 'no-store',
    ]));
}

$etag = '"' . hash('xxh3', $json) . '"';

// If a session was started earlier, PHP adds Pragma/Expires "no-cache" headers that fight the caching below
if (!headers_sent()) {
    header_remove('Pragma');
    header_remove('Expires');
}

// private: depends on the user's language.
// no-cache = "always revalidate with the ETag" (a tiny 304 when nothing changed). The ETag is a hash of the
// content, so a language change or a deploy is picked up immediately, which a fixed max-age cannot guarantee.
$headers = [
    'Content-Type' => 'application/json; charset=utf-8',
    'Cache-Control' => 'private, no-cache',
    'ETag' => $etag,
];

if (Http::etagMatches($etag)) {
    Http::send(new Response('', 304, $headers));
}

Http::send(new Response($json, 200, $headers));
