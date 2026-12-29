<?php
use JH\Http;
use JH\Common\Config;
use JH\Search\Search;
use JH\Page\TorrentTable;
use JH\Theme\View;

// Some legacy includes (shoutbox.php) still expect these names
$CURUSER     = Http::getSession('CURUSER', []);
$site_config = Config::siteConfig();
$loggedIn    = ($CURUSER['id'] ?? 0) > 0;

// Shoutbox: legacy script that prints HTML, so capture its output
$shoutbox = null;
/*
if ($loggedIn && !empty($site_config['SHOUTBOX']) && ($CURUSER['hideshoutbox'] ?? 'no') !== 'yes') {
    ob_start();
    include 'shoutbox.php';
    $shoutbox = ob_get_clean();
}
*/

// Latest torrents
$state = 'table';      // members_only | error | empty | table
$tableHtml = '';

if (!Config::featureEnabled('torrents_enabled')) {
    $state = 'empty';
} elseif (!empty($site_config['MEMBERSONLY']) && !$loggedIn) {
    $state = 'members_only';
} else {
    $locale = \JH\Language::service()->getLocale();
    $uid = (int) ($CURUSER['id'] ?? 0);
    $hc = $uid > 0 ? \JH\User\HiddenCategories::getRawIds($uid) : [];
    $hcKey = $hc !== [] ? '_' . hash('xxh3', implode(',', $hc)) : '';
    $cacheKey = "home_top25_{$locale}{$hcKey}";

    $cached = \JH\Cache\TaggedCache::remember($cacheKey, ['torrents.list'], 90, static function () use (&$state, &$tableHtml): ?array {
        $torrent = new Search();
        $found   = $torrent->topTorrents(25);
        if (!$torrent->checkStatus()) {
            return null;
        }
        if ($found > 0) {
            ob_start();
            new TorrentTable('torrentList', $torrent->result(), [null, null, null]);
            return ['state' => 'table', 'html' => (string) ob_get_clean()];
        }
        return ['state' => 'empty', 'html' => ''];
    });

    if (\is_array($cached)) {
        $state = $cached['state'];
        $tableHtml = $cached['html'];
    } else {
        $state = 'error';
    }
}

$html = View::render('home/home.latte', [
    'shoutbox'      => $shoutbox,
    'torrent_state' => $state,
    'torrent_table' => $tableHtml,
]);
if (Http::isCacheableGuest()) {
    Http::cachedPublicResponse($html, 'text/html; charset=utf-8', 30);
}
Http::response($html);
