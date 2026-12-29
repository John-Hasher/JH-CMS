<?php
declare(strict_types=1);

use JH\Cache\TaggedCache;
use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Feed\FeedResponder;
use JH\Feed\FeedXml;
use JH\Http;
use JH\Misc\Misc;
use JH\Search\Search;
use JH\Torrent\Category;
use JH\Torrent\View as TorrentView;

Http::releaseSessionLock();
$siteConfig = Config::siteConfig();
$allowBuilder = (bool) Http::attribute('allow_builder', false);
$attrPg = Http::attribute('pg', null);
$queryBag = Http::request()->query;
$hasExplicitFeedParams = $queryBag->has('feed') || $queryBag->has('xml') || $queryBag->has('page') || $queryBag->has('limit') || $queryBag->has('sort');
$extraHeaders = $allowBuilder ? ['Vary' => 'Accept'] : [];

if ($allowBuilder && $attrPg === null && !$hasExplicitFeedParams) {
    $acceptHeader = strtolower((string) Http::request()->headers->get('Accept', ''));
    $wantsXmlOnly = !str_contains($acceptHeader, 'text/html') && (
        str_contains($acceptHeader, 'application/rss+xml')
        || str_contains($acceptHeader, 'application/atom+xml')
        || str_contains($acceptHeader, 'application/xml')
        || str_contains($acceptHeader, 'text/xml')
    );
    if (!$wantsXmlOnly) {
        require __DIR__ . '/builder.php';
        return;
    }
}

if (!Config::featureEnabled('torrents_enabled')) {
    FeedResponder::plainError('Torrents are disabled.', 403);
}

$curuser = Http::getSession('CURUSER', []);
FeedResponder::guardMembersOnly($siteConfig, $curuser);

$req = FeedResponder::parseRequest();
$format = $req['format'];
$page = $req['page'];
$limit = $req['limit'];
$hasLimit = $req['hasLimit'];

$pcat = strtolower(trim((string) Http::attribute('pcat', '')));
$scat = strtolower(trim((string) Http::attribute('scat', '')));
$q = trim(rawurldecode((string) Http::attribute('q', '')));
$rawMode = Http::attribute('mode', null) ?? Http::query('sort', 'latest');
$mode = strtolower(trim((string) $rawMode)) === 'top' ? 'top' : 'latest';

$buildFeed = static function () use ($siteConfig, $format, $mode, $pcat, $scat, $q, $page, $limit, $hasLimit): array {
    $baseUrl = FeedXml::baseUrl($siteConfig);
    $siteName = (string) ($siteConfig['SITENAME'] ?? 'JH');
    $siteDesc = (string) ($siteConfig['description'] ?? $siteName);

    $feedTitle = $siteName;
    $feedLink = $baseUrl . '/';
    $catHelper = new Category();
    $filters = [];
    $parentSlug = '';
    $childSlug = '';

    if ($pcat !== '') {
        $pid = $catHelper->findLink($pcat);
        if ($pid === false) {
            FeedResponder::plainError('Category not found.', 404);
        }
        $pInfo = $catHelper->cat((int) $pid);
        $pName = (string) ($pInfo['name'] ?? '');
        $parentSlug = str_replace(' ', '', strtolower($pName));
        $feedTitle .= ' - ' . $pName;
        $feedLink = $baseUrl . '/category/' . rawurlencode($parentSlug) . '/';
        $filters['main_category'] = (int) $pid;

        if ($scat !== '') {
            $sid = $catHelper->findLink($scat, (int) $pid);
            if ($sid === false) {
                FeedResponder::plainError('Subcategory not found.', 404);
            }
            $sInfo = $catHelper->cat((int) $sid);
            $sName = (string) ($sInfo['name'] ?? '');
            $childSlug = str_replace(' ', '', strtolower($sName));
            $feedTitle .= ' / ' . $sName;
            $feedLink .= rawurlencode($childSlug) . '/';
            unset($filters['main_category']);
            $filters['category'] = (int) $sid;
        }
    }

    if ($q !== '') {
        $feedTitle .= ' - Search: ' . $q;
        $feedLink = $baseUrl . '/search/' . rawurlencode($q) . '/';
    }
    $feedTitle .= $mode === 'top' ? ' - Top' : ($pcat === '' && $q === '' ? ' - Recently Added' : '');
    if ($page > 1) {
        $feedTitle .= ' (Page ' . $page . ')';
    }

    $hits = [];
    $totalFound = 0;
    $search = new Search('', '', true);
    if ($search->checkConnection()) {
        $search->setPerPage($limit);
        $search->setPage($page);
        $search->sort($mode === 'top' ? ['seeders', 'leechers'] : ['added'], $mode === 'top' ? ['desc', 'desc'] : ['desc']);
        $totalFound = $search->feedTorrents($filters, $q);
        $hits = $search->hits();
    } elseif ($q === '') {
        try {
            $db = new Dbexec(true);
            $where = ["t.publish = 'yes'", "t.del = 'no'", "t.visible = 'yes'", "t.banned = 'no'"];
            $bind = [];
            if (isset($filters['category'])) {
                $where[] = 't.category = ?';
                $bind[] = (int) $filters['category'];
            } elseif (isset($filters['main_category'])) {
                $where[] = 'COALESCE(NULLIF(c.parent_id, 0), t.category) = ?';
                $bind[] = (int) $filters['main_category'];
            }
            $whereSql = implode(' AND ', $where);
            $totalFound = (int) $db->run(
                "SELECT COUNT(*) FROM torrents t LEFT JOIN categories c ON c.id = t.category WHERE {$whereSql}",
                $bind,
                'COUNT'
            );
            $offset = $limit * ($page - 1);
            $orderSql = $mode === 'top'
                ? 't.seeders DESC, t.leechers DESC, t.id DESC'
                : 't.added DESC, t.id DESC';
            $rows = $db->run(
                "SELECT t.id, t.name, t.size, t.seeders, t.leechers, t.category, UNIX_TIMESTAMP(t.added) AS added
                   FROM torrents t
                   LEFT JOIN categories c ON c.id = t.category
                  WHERE {$whereSql}
                  ORDER BY {$orderSql}
                  LIMIT {$limit} OFFSET {$offset}",
                $bind,
                'ALL'
            );
            $hits = is_array($rows) ? $rows : [];
        } catch (\Throwable) {
            FeedResponder::plainError('Search service unavailable.', 503);
        }
    } else {
        FeedResponder::plainError('Search service unavailable.', 503);
    }

    $protoPrefix = '/' . $format;
    if ($q !== '') {
        $feedBasePath = $protoPrefix . '/search/' . rawurlencode($q) . '/';
    } elseif ($parentSlug !== '') {
        $modeSeg = $mode === 'top' ? '/top/' : '/';
        $feedBasePath = $protoPrefix . $modeSeg . rawurlencode($parentSlug) . '/' . ($childSlug !== '' ? rawurlencode($childSlug) . '/' : '');
    } else {
        $feedBasePath = $protoPrefix . '/' . ($mode === 'top' ? 'top/' : 'latest/');
    }

    $limitQs = $hasLimit ? ('?limit=' . $limit) : '';
    $pageUrl = static fn(int $p): string => $baseUrl . ($p <= 1 ? $feedBasePath : ($feedBasePath . $p . '/')) . $limitQs;
    $paging = FeedResponder::paginate($page, $limit, $totalFound, $pageUrl);

    $items = [];
    foreach ($hits as $hit) {
        $tid = (int) ($hit['id'] ?? 0);
        $name = (string) ($hit['name'] ?? 'Torrent');
        $slug = Misc::titleUrl($name);
        $itemUrl = "{$baseUrl}/{$slug}-t{$tid}.html";
        $dlUrl = "{$baseUrl}/torrent/download/t{$tid}/";
        $size = (int) ($hit['size'] ?? 0);
        $catRow = $catHelper->cat((int) ($hit['category'] ?? 0));
        $catLabel = is_array($catRow) ? (string) ($catRow['name'] ?? '') : '';

        $items[] = [
            'title' => $name,
            'url' => $itemUrl,
            'guid' => $itemUrl,
            'publishedTs' => (int) ($hit['added'] ?? time()),
            'summary' => sprintf(
                'Category: %s | Size: %s | Seeders: %d | Leechers: %d',
                $catLabel !== '' ? $catLabel : 'General',
                TorrentView::mkSize($size),
                (int) ($hit['seeders'] ?? 0),
                (int) ($hit['leechers'] ?? 0)
            ),
            'category' => $catLabel,
            'enclosure' => [
                'url' => $dlUrl,
                'length' => $size,
                'type' => 'application/x-bittorrent',
            ],
        ];
    }

    return FeedXml::render([
        'title' => $feedTitle,
        'link' => $feedLink,
        'description' => $siteDesc,
        'selfUrl' => $paging['selfUrl'],
        'firstUrl' => $paging['firstUrl'],
        'prevUrl' => $paging['prevUrl'],
        'nextUrl' => $paging['nextUrl'],
        'lastUrl' => $paging['lastUrl'],
        'updatedTs' => !empty($hits[0]['added']) ? (int) $hits[0]['added'] : time(),
    ], $items, $format);
};

$isPublic = empty($siteConfig['MEMBERSONLY']);
if ($isPublic) {
    $cacheKey = 'feed_xml_' . $format . '_' . $mode . '_' . $pcat . '_' . $scat . '_q' . hash('xxh3', $q) . '_p' . $page . '_l' . $limit;
    $rendered = TaggedCache::remember($cacheKey, ['torrents.list'], 120, $buildFeed);
} else {
    $rendered = $buildFeed();
}

FeedResponder::sendXml($rendered['xml'], $rendered['contentType'], $isPublic, 180, $extraHeaders);
