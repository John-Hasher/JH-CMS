<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Http;
use JH\Init\Init;
use JH\Misc\Misc;
use JH\Theme\View;
use JH\Torrent\Category;

$siteConfig = Config::siteConfig();
$curuser = Http::getSession('CURUSER', []);
if (!empty($siteConfig['MEMBERSONLY']) && (int) ($curuser['id'] ?? 0) <= 0) {
    Misc::showError(lang()->trans('notice', domain: 'common'), lang()->trans('browse.members.only', domain: 'common'), false);
}

$countsByCatId = [];
$cacheKey = 'browse_category_counts_v1';
try {
    $cache = Init::cache();
    $cached = $cache->get($cacheKey);
    if (\is_array($cached)) {
        $countsByCatId = $cached;
    } else {
        $rows = (new Dbexec())->run(
            "SELECT category, COUNT(*) AS cnt
               FROM torrents
              WHERE visible = 'yes'
                AND (del IS NULL OR del = 'no')
                AND (banned IS NULL OR banned = 'no')
              GROUP BY category",
            null,
            'ALL'
        ) ?: [];
        foreach ($rows as $row) {
            $cid = (int) ($row['category'] ?? 0);
            if ($cid > 0) {
                $countsByCatId[$cid] = (int) ($row['cnt'] ?? 0);
            }
        }
        $cache->set($cacheKey, $countsByCatId, 60);
    }
} catch (\Throwable) {
    $rows = (new Dbexec())->run(
        "SELECT category, COUNT(*) AS cnt
           FROM torrents
          WHERE visible = 'yes'
            AND (del IS NULL OR del = 'no')
            AND (banned IS NULL OR banned = 'no')
          GROUP BY category",
        null,
        'ALL'
    ) ?: [];
    foreach ($rows as $row) {
        $cid = (int) ($row['category'] ?? 0);
        if ($cid > 0) {
            $countsByCatId[$cid] = (int) ($row['cnt'] ?? 0);
        }
    }
}

$cat = new Category();
$groups = [];
$totalTorrents = 0;
$subCount = 0;

foreach ($cat->parentCats() as $p) {
    $pid = (int) ($p['id'] ?? 0);
    $pName = (string) ($p['name'] ?? '');
    $pSlug = str_replace(' ', '', strtolower($pName));
    $pUrl = '/category/' . rawurlencode($pSlug) . '/';

    $subs = [];
    $parentTotal = $countsByCatId[$pid] ?? 0;
    foreach ($cat->subCats($pid) as $s) {
        $sid = (int) ($s['id'] ?? 0);
        $sName = (string) ($s['name'] ?? '');
        $sSlug = str_replace(' ', '', strtolower($sName));
        $cnt = $countsByCatId[$sid] ?? 0;
        $parentTotal += $cnt;
        $subCount++;
        $subs[] = [
            'id'    => $sid,
            'name'  => $sName,
            'icon'  => (string) ($s['icon'] ?? 'tag'),
            'url'   => $pUrl . rawurlencode($sSlug) . '/',
            'count' => $cnt,
        ];
    }

    $totalTorrents += $parentTotal;
    $groups[] = [
        'id'    => $pid,
        'name'  => $pName,
        'icon'  => (string) ($p['icon'] ?? 'folder'),
        'url'   => $pUrl,
        'total' => $parentTotal,
        'subs'  => $subs,
    ];
}

Http::response(View::render('torrent/categories.latte', [
    'title'         => lang()->trans('browse.cat', domain: 'common'),
    'groups'        => $groups,
    'totalTorrents' => $totalTorrents,
    'parentCount'   => count($groups),
    'subCount'      => $subCount,
    'rssEnabled'    => (bool) ($siteConfig['rss_enabled'] ?? true),
    'canUpload'     => (int) ($curuser['id'] ?? 0) > 0 && permission('torrents.upload'),
]));
