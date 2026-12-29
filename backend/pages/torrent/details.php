<?php

use JH\Common\Config;
use JH\Common\MediaMetadata;
use JH\Common\Time;
use JH\DB\Dbexec;
use JH\Http;
use JH\Init\Init;
use JH\Language;
use JH\Misc\Misc;
use JH\Security\InputValidator;
use JH\Page\ViewCount;
use JH\Staff\Moderation\Report;
use JH\Theme\View;
use JH\Torrent\View as TorrentView;

$lang        = Language::service();
$site_config = Config::siteConfig();
$curuser     = Http::getSession('CURUSER');
$id          = Http::attribute('id');

// 1. Check permissions safely
if ($site_config['MEMBERSONLY']) {
    Init::loggedIn();
}

$viewTorrents = permission('torrents.view');
$editTorrents = permission('torrents.edit');
$modPanel    = permission('mod.panel');

if (!$viewTorrents) {
    Misc::showError($lang->trans('error', domain: 'error'), $lang->trans('no.view', domain: 'torrent'));
}

if (!InputValidator::isValidId($id)) {
    Misc::showError();
}

// 2. Fetch torrent data
$t = new TorrentView($id);

if (!$t->status) {
    Misc::showError();
}

$title = Http::attribute('title');
if ($title !== $t->titleUrl()) {
    Misc::showError();
}

// 3. Background peer update on page load
$refreshHours = (int) $site_config['tracker_refresh'];
if (!$t->deleted() && Time::diff($t->lastRefresh(), 'H') > $refreshHours) {
    \JH\Torrent\ScrapeQueue::requestScrape((int) $t->id(), $refreshHours * 3600);
}

// 4. Page views tracking
ViewCount::checkView('torrents', $id);

// 5. Fetch total comment count
$commcount = (int) (new Dbexec())->run(
    "SELECT COUNT(*) FROM comments WHERE torrent = ? AND rem = 'no'",
    [$id],
    "COUNT"
);

// 6. Comment pagination data
$c_pid = $t->id();
$c_pg  = '1';
$c_pgt = 't';
$c_tpg = (new \JH\Comment\CommentService())->pages((string) $c_pgt, (int) $c_pid, false);

// 7. Open reports moderation data
$o_rep = [];
if ($modPanel && $editTorrents) {
    $o_rep = (new Report())->getOpenReports($id, 'torrents');
}
$imdb = $t->imdb();
$mediaStatus = false;
$mediaInfo = false;
$ratingBar = null;
$seriesInfo = null;
if ($imdb !== null && $imdb !== '' && $imdb !== '0') {
    Http::releaseSessionLock();
    $metaMissKey = 'media_meta_miss_' . hash('xxh3', (string) $imdb);
    $metaCache = \JH\Init\Init::cache();
    if ($metaCache->get($metaMissKey) === false) {
        try {
            $metaClient = MediaMetadata::client();
            $mediaInfo = $metaClient->fetch(["i" => $imdb]);
            $ratingBar = $metaClient->ratingBar($mediaInfo['imdbRating'] ?? null);
            $mediaStatus = true;
            $mediaInfo += [
                'Title' => '', 'Year' => '', 'Genre' => '', 'Type' => '',
                'totalSeasons' => '', 'Director' => '', 'Production' => '',
                'Writer' => '', 'Released' => '', 'Language' => '',
                'Actors' => '', 'Plot' => '', 'imdbRating' => null,
                'Season' => '', 'Episode' => '',
            ];
            if (!empty($mediaInfo['seriesID'])) {
                try {
                    $seriesInfo = $metaClient->fetch(["i" => $mediaInfo['seriesID']]);
                } catch (\Throwable) {
                    $seriesInfo = null;
                }
            }
        } catch (\Throwable) {
            $mediaStatus = false;
            $mediaInfo = false;
            $ratingBar = null;
            try {
                $metaCache->set($metaMissKey, 1, 300);
            } catch (\Throwable) {
            }
        }
    }
}

// 8. Votes, bookmarks, related torrents, and (for the uploader and moderators) the list of downloaders
$engagement = new \JH\Torrent\Engagement();
$curuserId = (int) ($curuser['id'] ?? 0);
$votes = $engagement->votes((int) $id, $curuserId);
$canVote = $curuserId > 0 && !$t->deleted() && $t->uploaderId() !== $curuserId;
$canSeeDownloaders = (bool) $editTorrents;
$downloaders = $canSeeDownloaders ? $engagement->downloaders((int) $id, 100) : [];
$downloaderCount = $canSeeDownloaders ? $engagement->downloaderCount((int) $id) : 0;

$bookmarkSvc = new \JH\Torrent\BookmarkService();
$isBookmarked = ($curuserId > 0 && !$t->deleted()) ? $bookmarkSvc->isBookmarked($curuserId, (int) $id) : false;
$bookmarkCount = !$t->deleted() ? $bookmarkSvc->countForTorrent((int) $id) : 0;

$relatedTorrents = [];
if (!$t->deleted() && Config::featureEnabled('search_enabled')) {
    $cache = Init::cache();
    $relKey = "related_torrents_{$id}";
    $cachedRelated = $cache->get($relKey);
    if (is_array($cachedRelated)) {
        $relatedTorrents = $cachedRelated;
    } else {
        try {
            $relSearch = new \JH\Search\Search('', '', true);
            $rawRelated = $relSearch->checkConnection() ? $relSearch->related((int) $id, 8) : [];
            foreach ($rawRelated as $rh) {
                $rid = (int) ($rh['id'] ?? 0);
                $rname = (string) ($rh['name'] ?? '');
                if ($rid <= 0 || $rname === '') {
                    continue;
                }
                $relatedTorrents[] = [
                    'id'       => $rid,
                    'name'     => $rname,
                    'url'      => '/' . Misc::titleUrl($rname) . '-t' . $rid . '.html',
                    'size'     => TorrentView::mkSize((int) ($rh['size'] ?? 0)),
                    'seeders'  => (int) ($rh['seeders'] ?? 0),
                    'leechers' => (int) ($rh['leechers'] ?? 0),
                ];
            }
            $cache->set($relKey, $relatedTorrents, 900);
        } catch (\Throwable) {
            $relatedTorrents = [];
        }
    }
}

$userCollections = $curuserId > 0 ? (new \JH\Torrent\CollectionService())->listForUser($curuserId) : [];
$collectionCsrfToken = $curuserId > 0 ? (new \JH\Security\Csrf('torrent_collections_token'))->getToken() : '';
$healthSeries = (!$t->deleted() && \JH\Common\Config::featureEnabled('peer_health_history_enabled'))
    ? \JH\Torrent\TorrentHealth::series((int) $id, 30)
    : ['timestamps' => [], 'seeders' => [], 'leechers' => []];

// 9. Output rendered Latte template
$html = View::render('torrent/details.latte', [
    'votes'           => $votes,
    'canVote'         => $canVote,
    'canSeeDownloaders' => $canSeeDownloaders,
    'downloaders'     => $downloaders,
    'downloaderCount' => $downloaderCount,
    'isBookmarked'    => $isBookmarked,
    'bookmarkCount'   => $bookmarkCount,
    'userCollections' => $userCollections,
    'collectionCsrfToken' => $collectionCsrfToken,
    'relatedTorrents' => $relatedTorrents,
    'healthSeries'    => $healthSeries,
    't'            => $t,
    'commcount'    => $commcount,
    'editTorrents' => $editTorrents,
    'modPanel'     => $modPanel,
    'imdb'         => $imdb,
    'mediaStatus'  => $mediaStatus,
    'mediaInfo'    => $mediaInfo,
    'seriesInfo'   => $seriesInfo,
    'bar'          => $ratingBar,
    'c_pid'        => $c_pid,
    'c_pg'         => $c_pg,
    'c_pgt'        => $c_pgt,
    'c_tpg'        => $c_tpg,
    'o_rep'        => $o_rep,
]);
if (Http::isCacheableGuest()) {
    Http::cachedPublicResponse($html, 'text/html; charset=utf-8', 60);
}
Http::response($html);
