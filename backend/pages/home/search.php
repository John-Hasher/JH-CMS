<?php
use JH\Common\Config;
use JH\Common\Time;
use JH\DB\Dbexec;
use JH\Http;
use JH\Init\Init;
use JH\Misc\Misc;
use JH\Search\Query as Q;
use JH\Search\SearchTags;
use JH\Theme\View;
use JH\Torrent\Category;

$site_config = Config::siteConfig();
$CURUSER     = Http::getSession('CURUSER');
$loggedIn    = is_array($CURUSER) && ($CURUSER['id'] ?? 0) > 0;
$unreadmail  = 0;
$uimg        = '';

if ($loggedIn) {
    $unreadmail = \JH\Chat\Chat::unreadCount((int) $CURUSER['id']);
    $uimg       = !empty($CURUSER['avatar']) ? $CURUSER['avatar'] : $site_config['de_avatar'];
}

$tags        = Q::getRecent();
$categoryObj = new Category();
$cat         = $categoryObj->parentCats();

$cache  = Init::cache();
$bundle = $cache->get('home_landing_v1');

if (!is_array($bundle)) {
    $db = new Dbexec();

    $newsRow = null;
    try {
        $fetchedNews = $db->run(
            "SELECT id, title, pon FROM blog WHERE news = 'yes' AND status = 'publish' AND del = 'no' ORDER BY pon DESC LIMIT 1",
            null,
            'FETCH'
        );
        $newsRow = is_array($fetchedNews) ? $fetchedNews : null;
    } catch (\Throwable) {
        $newsRow = null;
    }

    $trendingTags = [];
    try {
        $trendingRaw = SearchTags::forBlock($db, $cache);
        foreach (array_slice($trendingRaw, 0, 8) as $row) {
            $q = trim((string) ($row['query'] ?? ''));
            if ($q === '') {
                continue;
            }
            $trendingTags[] = [
                'query' => $q,
                'icon'  => (string) ($row['icon'] ?? 'bi-hash'),
                'style' => (string) ($row['style'] ?? 'auto'),
            ];
        }
    } catch (\Throwable) {
        $trendingTags = [];
    }

    $catCounts = [];
    try {
        $countRows = $db->run(
            "SELECT COALESCE(NULLIF(c.parent_id, 0), t.category) AS main_category, COUNT(*) AS cnt
             FROM torrents t
             LEFT JOIN categories c ON t.category = c.id
             WHERE t.publish = 'yes' AND t.del = 'no' AND t.visible = 'yes' AND t.banned = 'no'
             GROUP BY main_category",
            null,
            'ALL'
        );
        foreach (is_array($countRows) ? $countRows : [] as $cr) {
            $cid = (int) ($cr['main_category'] ?? 0);
            if ($cid > 0) {
                $catCounts[$cid] = (int) ($cr['cnt'] ?? 0);
            }
        }
    } catch (\Throwable) {
        $catCounts = [];
    }

    $bundle = [
        'news'       => $newsRow,
        'trending'   => $trendingTags,
        'cat_counts' => $catCounts,
    ];
    $cache->set('home_landing_v1', $bundle, 300);
}

$catCounts  = is_array($bundle['cat_counts'] ?? null) ? $bundle['cat_counts'] : [];
$showCounts = empty($site_config['MEMBERSONLY']) || $loggedIn;

$list = [];
foreach ($cat as $c) {
    $cid     = (int) ($c['id'] ?? 0);
    $subRows = $categoryObj->subCats($cid);
    $subs    = [];
    foreach ($subRows as $sub) {
        $subName = trim((string) ($sub['name'] ?? ''));
        if ($subName !== '') {
            $subs[] = $subName;
            if (count($subs) >= 3) {
                break;
            }
        }
    }
    $list[] = [
        'slug'  => str_replace(' ', '', strtolower((string) $c['name'])),
        'icon'  => (string) $c['icon'],
        'name'  => (string) $c['name'],
        'count' => $showCounts ? (int) ($catCounts[$cid] ?? 0) : 0,
        'subs'  => $subs,
    ];
}

$latestNews = null;
$newsRow    = is_array($bundle['news'] ?? null) ? $bundle['news'] : null;
if ($newsRow !== null && !empty($newsRow['id'])) {
    $latestNews = [
        'id'    => (int) $newsRow['id'],
        'title' => (string) $newsRow['title'],
        'url'   => '/blog/' . Misc::titleUrl((string) $newsRow['title']) . '-b' . (int) $newsRow['id'] . '.html',
        'time'  => Time::timeTag($newsRow['pon']),
    ];
}

$trending = is_array($bundle['trending'] ?? null) ? $bundle['trending'] : [];

Http::response(View::render('home/search.latte', [
    'CURUSER'    => $CURUSER,
    'list'       => $list,
    'tags'       => $tags,
    'trending'   => $trending,
    'unread'     => $unreadmail,
    'unreadmail' => $unreadmail,
    'img'        => $uimg,
    'latestNews' => $latestNews,
]));
