<?php
declare(strict_types=1);

use JH\Common\Time;
use JH\DB\Dbexec;
use JH\Http;
use JH\Init\Init;
use JH\Torrent\Scrape;

if (Http::method() !== 'POST') {
    Http::json(['code' => '0', 'status' => 'Method not allowed'], 405);
}

Init::loggedIn(true);
Init::verifyAjaxCsrf();
Http::releaseSessionLock();

$id = filter_var(Http::post('iden'), FILTER_VALIDATE_INT);
if ($id === false || $id === null || $id < 1) {
    Http::json(['code' => utf8_str('0'), 'status' => utf8_str('no response')]);
}

$qry = (new Dbexec())->run(
    "SELECT id, protocol, info_hash, info_hash2_announce, trackerurls FROM torrents WHERE id = ? AND del = 'no'",
    [$id],
    'FETCH'
);

$do = false;
$seed = 0;
$leech = 0;

if (is_array($qry) && isset($qry['id'])) {
    $tracker = \JH\Misc\Misc::decodeStructured((string) ($qry['trackerurls'] ?? '')) ?? [];
    $ih = match ($qry['protocol']) {
        'v1' => (string) $qry['info_hash'],
        'v2' => (string) $qry['info_hash2_announce'],
        'hybrid' => (string) $qry['info_hash'],
        default => '',
    };
    $scrape = new Scrape();
    $do = $ih !== '' && $scrape->run($ih, $tracker, (int) $id);
    $seed = $scrape->seed;
    $leech = $scrape->leech;
}

if ($do) {
    Http::json([
        'code'   => utf8_str(1),
        'status' => utf8_str('success'),
        'sd'     => utf8_str($seed),
        'lh'     => utf8_str($leech),
        'time'   => utf8_str(Time::inIso()),
    ]);
}

Http::json([
    'code'   => utf8_str(0),
    'status' => utf8_str('something went wrong, try again later'),
]);
