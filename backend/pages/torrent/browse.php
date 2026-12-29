<?php

use JH\Common\Config;
use JH\Http;
use JH\Misc\Misc;
use JH\Page\TorrentTable;
use JH\Search\Search;
use JH\Theme\View;
use JH\Torrent\Category;
use JH\User\HiddenCategories;

$siteConfig = Config::siteConfig();
$curuser = Http::getSession('CURUSER', []);
if (!empty($siteConfig['MEMBERSONLY']) && (int) ($curuser['id'] ?? 0) <= 0) {
    Misc::showError(lang()->trans('notice', domain: 'common'), lang()->trans('browse.members.only', domain: 'common'), false);
}
$curuserId = (int) ($curuser['id'] ?? 0);

$page    = max(1, (int) Http::attribute('pg', 1));
$pcat    = strtolower(trim((string) Http::attribute('pcat', '')));
$scat    = strtolower(trim((string) Http::attribute('scat', '')));
$rawSort = Http::query('sort');
$sortby  = is_string($rawSort) && $rawSort !== '' ? strtolower(trim($rawSort)) : null;
$orderby = strtolower(trim((string) Http::query('order', 'desc')));

$cat    = new Category();
$browse = new Search();

// 1. Resolve category / sub-category
if ($pcat === '') {
    Misc::showError();
}

$pcategory = $cat->findLink($pcat);
if ($pcategory === false) {
    Misc::showError();
}

$pall       = $cat->cat((int) $pcategory);
$parentName = (string) ($pall['name'] ?? '');
$parentIcon = (string) ($pall['icon'] ?? 'folder');
$parentSlug = str_replace(' ', '', strtolower($parentName));
$parentUrl  = '/category/' . rawurlencode($parentSlug) . '/';

$catname   = $parentName;
$caticon   = $parentIcon;
$childName = null;
$url       = $parentUrl;

if ($scat !== '') {
    $catid = $cat->findLink($scat, (int) $pcategory);
    if ($catid === false) {
        Misc::showError();
    }
    $sall      = $cat->cat((int) $catid);
    $childName = (string) ($sall['name'] ?? '');
    $childSlug = str_replace(' ', '', strtolower($childName));
    $catname   = "{$parentName} - {$childName}";
    $caticon   = (string) ($sall['icon'] ?? $parentIcon);
    $url       = $parentUrl . rawurlencode($childSlug) . '/';
    $csel      = false;
} else {
    $catid = (int) $pcategory;
    $csel  = true;
}

// 2. Sorting
$sortSuffix = null;
if ($sortby !== null) {
    if (!in_array($sortby, TorrentTable::HEAD_URL, true) || !in_array($orderby, ['asc', 'desc'], true)) {
        Misc::showError();
    }
    $sortSuffix = "sort={$sortby}&order={$orderby}";
}

// 3. Run the search
$browse->setPage($page);
if ($curuserId > 0 && $csel) {
    $hiddenLeafIds = HiddenCategories::getExpandedLeafIds($curuserId);
    if ($hiddenLeafIds !== []) {
        $browse->setUserPreferences($hiddenLeafIds);
    }
}
if ($sortSuffix !== null) {
    $browse->sort([$sortby], [$orderby]);
}

$find       = (int) $browse->browseCategory((int) $catid, $csel);
$status     = $browse->checkStatus();
$totalPages = 0;

if ($status) {
    $browse->pagination($url, $sortSuffix !== null ? "?{$sortSuffix}" : null);
    $totalPages = $browse->totalPages();
    if ($page > 1 && $page > $totalPages) {
        Misc::showError();
    }
}

// Extract Manticore sub_category facet counts (from parent query or cached parent facet query)
$subCounts   = null;
$parentTotal = null;
if ($status) {
    if ($csel && $browse->result()) {
        $subCounts   = [];
        $parentTotal = $find;
        $facets      = $browse->result()->getFacets();
        $buckets     = is_array($facets['sub_category']['buckets'] ?? null) ? $facets['sub_category']['buckets'] : [];
        foreach ($buckets as $bucket) {
            $bid = (int) ($bucket['key'] ?? 0);
            if ($bid > 0) {
                $subCounts[$bid] = (int) ($bucket['doc_count'] ?? 0);
            }
        }
    } elseif (!$csel) {
        $facetData = $browse->subCategoryCounts((int) $pcategory);
        if (is_array($facetData)) {
            $subCounts               = $facetData['subs'];
            $subCounts[(int) $catid] = $find;
            $parentTotal             = max((int) $facetData['total'], $find);
        }
    }
}

$qs = $sortSuffix !== null ? "?{$sortSuffix}" : '';

// Parent category navigation strip
$parentNav = [];
foreach ($cat->parentCats() as $p) {
    $pName = (string) ($p['name'] ?? '');
    $pSlug = str_replace(' ', '', strtolower($pName));
    $parentNav[] = [
        'slug'   => $pSlug,
        'name'   => $pName,
        'icon'   => (string) ($p['icon'] ?? 'folder'),
        'url'    => '/category/' . rawurlencode($pSlug) . '/' . $qs,
        'active' => (int) ($p['id'] ?? 0) === (int) $pcategory,
    ];
}

// Subcategory filter strip under active parent
$subNav = [];
foreach ($cat->subCats((int) $pcategory) as $s) {
    $sid   = (int) ($s['id'] ?? 0);
    $sName = (string) ($s['name'] ?? '');
    $sSlug = str_replace(' ', '', strtolower($sName));
    $subNav[] = [
        'slug'   => $sSlug,
        'name'   => $sName,
        'icon'   => (string) ($s['icon'] ?? 'tag'),
        'count'  => $subCounts !== null ? ($subCounts[$sid] ?? 0) : null,
        'url'    => $parentUrl . rawurlencode($sSlug) . '/' . $qs,
        'active' => !$csel && $sid === (int) $catid,
    ];
}

// Quick sort options (useful on mobile where compact table headers may wrap/scroll)
$sortLabels = [
    'added'    => lang()->trans('added', domain: 'torrent'),
    'size'     => lang()->trans('size', domain: 'torrent'),
    'seeders'  => lang()->trans('seed', domain: 'torrent'),
    'leechers' => lang()->trans('leech', domain: 'torrent'),
];
$sortOptions = [];
foreach ($sortLabels as $key => $label) {
    $isCurrent = ($sortby === $key);
    $nextOrder = ($isCurrent && $orderby === 'desc') ? 'asc' : 'desc';
    $sortOptions[] = [
        'key'    => $key,
        'label'  => $label,
        'active' => $isCurrent,
        'dir'    => $isCurrent ? $orderby : 'desc',
        'url'    => "{$url}?sort={$key}&order={$nextOrder}",
    ];
}

// 4. Capture the rendered table and pagination
$tableHtml      = '';
$paginationHtml = '';

if ($status && $find > 0) {
    $tableArgs = ($sortSuffix !== null)
        ? [$sortby, $orderby, $url, false]
        : [null, null, $url, false];

    ob_start();
    new TorrentTable('browseList', $browse->result(), $tableArgs);
    $tableHtml = ob_get_clean();

    $paginationHtml = $browse->viewPagination();
}

// 5. Output rendered Latte template (or fragment for instant partial updates)
$rssEnabled = (bool) ($siteConfig['rss_enabled'] ?? true);
$feedSlugPath = !$csel
    ? rawurlencode($parentSlug) . '/' . rawurlencode($childSlug) . '/'
    : rawurlencode($parentSlug) . '/';

$categorySearchTags = [];
if (Config::featureEnabled('search_enabled')) {
    $activeCatSlug = $csel ? $parentSlug : $childSlug;
    foreach ($cat->searchTagsFor((int) $catid) as $ct) {
        $categorySearchTags[] = [
            'label' => $ct['label'],
            'url'   => '/search/' . rawurlencode($ct['token']) . '/?type=torrents&category=' . rawurlencode($activeCatSlug),
        ];
    }
}

$ctx = [
    'title'              => lang()->trans('browse', domain: 'common') . ' - ' . $catname,
    'caticon'            => $caticon,
    'catname'            => $catname,
    'parentName'         => $parentName,
    'parentIcon'         => $parentIcon,
    'parentUrl'          => $parentUrl . $qs,
    'parentTotal'        => $parentTotal,
    'childName'          => $childName,
    'parentNav'          => $parentNav,
    'subNav'             => $subNav,
    'categorySearchTags' => $categorySearchTags,
    'sortOptions'        => $sortOptions,
    'sortby'         => $sortby,
    'orderby'        => $orderby,
    'isChild'        => !$csel,
    'find'           => $find,
    'page'           => $page,
    'totalPages'     => $totalPages,
    'status'         => $status,
    'tableHtml'      => $tableHtml,
    'paginationHtml' => $paginationHtml,
    'rssEnabled'     => $rssEnabled,
    'rssUrl'         => '/rss/' . $feedSlugPath,
    'atomUrl'        => '/atom/' . $feedSlugPath,
];

$isPartial = (Http::request()->headers->get('X-Partial') === '1' || Http::request()->headers->get('HX-Request') === 'true');
if ($isPartial) {
    Http::response(View::renderFragment('torrent/_browse_content.latte', $ctx), 200, [
        'X-Page-Title' => $ctx['title'],
        'Vary'         => 'X-Partial, HX-Request',
    ]);
}

Http::response(View::render('torrent/browse.latte', $ctx));
