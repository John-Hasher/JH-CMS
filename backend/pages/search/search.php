<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Http;
use JH\Misc\Misc;
use JH\Page\Pagination;
use JH\Page\TorrentTable;
use JH\Search\ContentSearch;
use JH\Search\Query as Q;
use JH\Search\Search;
use JH\Theme\View;
use JH\Torrent\Category;
use JH\User\HiddenCategories;

$siteConfig = Config::siteConfig();
$curuser = Http::getSession('CURUSER', []);
if (!empty($siteConfig['MEMBERSONLY']) && (int) ($curuser['id'] ?? 0) <= 0) {
    Misc::showError(lang()->trans('search', domain: 'common'), lang()->trans('browse.members.only', domain: 'common'), false);
}
if (!Config::featureEnabled('search_enabled')) {
    Misc::showError(lang()->trans('search', domain: 'common'), lang()->trans('feature.search.disabled', domain: 'common'), false);
}

$torrentsEnabled = Config::featureEnabled('torrents_enabled');
$rawType = strtolower(trim((string) Http::query('type', '')));
$allowedQueryTypes = ['torrents', 'topic', 'thread', 'blog', 'faq', 'all'];
if (!in_array($rawType, $allowedQueryTypes, true)) {
    $activeType = $torrentsEnabled ? 'torrents' : 'all';
} elseif ($rawType === 'torrents' && !$torrentsEnabled) {
    $activeType = 'all';
} elseif ($rawType === 'topic') {
    $activeType = ContentSearch::TYPE_THREAD;
} else {
    $activeType = $rawType;
}

$curuserId = (int) ($curuser['id'] ?? 0);
$cat = new Category();

$rawAttr = Http::attribute('q');
$q = is_string($rawAttr) ? trim(rawurldecode($rawAttr)) : '';
if ($q === '') {
    $getQuery = trim((string) (Http::query('query') ?? Http::query('q', '')));
    if ($getQuery !== '') {
        $forwardParams = Http::request()->query->all();
        unset($forwardParams['query'], $forwardParams['q']);
        $target = '/search/' . rawurlencode($getQuery) . '/';
        $cleanParams = array_filter($forwardParams, static fn($v): bool => is_string($v) && trim($v) !== '');
        if ($cleanParams !== []) {
            $target .= '?' . http_build_query($cleanParams);
        }
        Http::redirect($target, 302);
    }
}

$page     = max(1, (int) Http::attribute('pg', 1));
$rawSort  = Http::query('sort');
$sortby   = is_string($rawSort) && $rawSort !== '' ? strtolower(trim($rawSort)) : null;
$orderby  = strtolower(trim((string) Http::query('order', 'desc')));
$rawCat   = Http::query('category');
$category = is_string($rawCat) && trim($rawCat) !== '' ? strtolower(trim($rawCat)) : null;

$sortSuffix = null;
if ($sortby !== null) {
    if (!in_array($sortby, TorrentTable::HEAD_URL, true) || !in_array($orderby, ['asc', 'desc'], true)) {
        Misc::showError();
    }
    $sortSuffix = "sort={$sortby}&order={$orderby}";
}

// Resolve parent or child category filter slug
$resolvedCatId = null;
$resolvedCatIsParent = true;
$resolvedCatName = null;
if ($category !== null) {
    $parentMatch = $cat->findLink($category);
    if ($parentMatch !== false) {
        $resolvedCatId = (int) $parentMatch;
        $resolvedCatIsParent = true;
        $cRow = $cat->cat($resolvedCatId);
        $resolvedCatName = is_array($cRow) ? (string) ($cRow['name'] ?? $category) : $category;
    } else {
        $childMatch = false;
        foreach ($cat->parentCats() as $p) {
            $foundChild = $cat->findLink($category, (int) ($p['id'] ?? 0));
            if ($foundChild !== false) {
                $childMatch = (int) $foundChild;
                break;
            }
        }
        if ($childMatch === false) {
            Misc::showError();
        }
        $resolvedCatId = $childMatch;
        $resolvedCatIsParent = false;
        $cRow = $cat->cat($resolvedCatId);
        $resolvedCatName = is_array($cRow) ? (string) ($cRow['name'] ?? $category) : $category;
    }
}

// Parse advanced filter GET parameters
$rawMinSize = Http::query('min_size');
$minSizeVal = $rawMinSize !== null && is_numeric($rawMinSize) && (float) $rawMinSize > 0 ? (int) round((float) $rawMinSize) : null;
$minUnit = strtoupper(trim((string) Http::query('min_unit', 'GB'))) === 'MB' ? 'MB' : 'GB';
$rawMaxSize = Http::query('max_size');
$maxSizeVal = $rawMaxSize !== null && is_numeric($rawMaxSize) && (float) $rawMaxSize > 0 ? (int) round((float) $rawMaxSize) : null;
$maxUnit = strtoupper(trim((string) Http::query('max_unit', 'GB'))) === 'MB' ? 'MB' : 'GB';
$dateParam = strtolower(trim((string) Http::query('date', '')));
$dateSecondsMap = ['1d' => 86400, '7d' => 604800, '30d' => 2592000, '365d' => 31536000];
if (!isset($dateSecondsMap[$dateParam])) {
    $dateParam = '';
}
$rawMinSeeders = Http::query('min_seeders');
$minSeeders = $rawMinSeeders !== null && is_numeric($rawMinSeeders) && (int) $rawMinSeeders > 0 ? (int) $rawMinSeeders : null;
$rawHideDead = (string) Http::query('hide_dead', '');
$hideDead = $rawHideDead !== '' && $rawHideDead !== '0';
$tagFilter = trim((string) Http::query('tag', ''));
if (mb_strlen($tagFilter) > 64) {
    $tagFilter = mb_substr($tagFilter, 0, 64);
}

$advParams = [];
if ($minSizeVal !== null) {
    $advParams['min_size'] = (string) $minSizeVal;
    $advParams['min_unit'] = $minUnit;
}
if ($maxSizeVal !== null) {
    $advParams['max_size'] = (string) $maxSizeVal;
    $advParams['max_unit'] = $maxUnit;
}
if ($dateParam !== '') {
    $advParams['date'] = $dateParam;
}
if ($minSeeders !== null) {
    $advParams['min_seeders'] = (string) $minSeeders;
}
if ($hideDead) {
    $advParams['hide_dead'] = '1';
}
if ($tagFilter !== '') {
    $advParams['tag'] = $tagFilter;
}

$manticoreFilters = [];
if ($minSizeVal !== null) {
    $manticoreFilters['min_size'] = $minSizeVal * ($minUnit === 'MB' ? 1048576 : 1073741824);
}
if ($maxSizeVal !== null) {
    $manticoreFilters['max_size'] = $maxSizeVal * ($maxUnit === 'MB' ? 1048576 : 1073741824);
}
if ($dateParam !== '') {
    $manticoreFilters['date_from'] = time() - $dateSecondsMap[$dateParam];
}
if ($minSeeders !== null) {
    $manticoreFilters['min_seeders'] = $minSeeders;
}
if ($hideDead) {
    $manticoreFilters['hide_dead'] = true;
}
if ($tagFilter !== '') {
    $manticoreFilters['tag'] = $tagFilter;
}

$hasAdvFilters = $advParams !== [] || $category !== null || $sortby !== null || $rawType !== '';
$isPartial = (Http::request()->headers->get('X-Partial') === '1' || Http::request()->headers->get('HX-Request') === 'true');

$parentCats = [];
foreach ($cat->parentCats() as $p) {
    $pName = (string) ($p['name'] ?? '');
    $pSlug = str_replace(' ', '', strtolower($pName));
    $parentCats[] = [
        'name' => $pName,
        'icon' => (string) ($p['icon'] ?? 'folder'),
        'url'  => '/category/' . rawurlencode($pSlug) . '/',
    ];
}

// Empty query and no filters: render the search shell with prompt & category shortcuts
if ($q === '' && !$hasAdvFilters) {
    $ctx = [
        'title'             => lang()->trans('search', domain: 'common'),
        'url'               => '/search/',
        'q'                 => '',
        'search_query'      => '',
        'page'              => 1,
        'totalPages'        => 0,
        'status'            => true,
        'missingQuery'      => true,
        'suggestion'        => null,
        'total'             => 0,
        'count'             => 0,
        'categories'        => [],
        'parentCats'        => $parentCats,
        'sortOptions'       => [],
        'activeFilterChips' => [],
        'savedSearchJson'   => null,
        'catName'           => null,
        'allUrl'            => '/search/',
        'sortSuffix'        => null,
        'tableHtml'         => '',
        'paginationHtml'    => '',
        'activeType'        => $activeType,
        'scopeTabs'         => [],
        'contentItems'      => [],
    ];
    if ($isPartial) {
        Http::response(View::renderFragment('search/_results.latte', $ctx), 200, [
            'X-Page-Title' => $ctx['title'],
            'Vary'         => 'X-Partial, HX-Request',
        ]);
    }
    Http::response(View::render('search/search.latte', $ctx));
}

if ($q !== '') {
    Q::addRecent($q);
}

$url = $q !== '' ? '/search/' . rawurlencode($q) . '/' : '/search/';
$buildQueryString = static function (array $params): string {
    $clean = array_filter($params, static fn($v): bool => $v !== null && $v !== '');
    return $clean !== [] ? '?' . http_build_query($clean) : '';
};

$renderResult = static function (array $ctx) use ($isPartial): never {
    if ($isPartial) {
        Http::response(View::renderFragment('search/_results.latte', $ctx), 200, [
            'X-Page-Title' => $ctx['title'],
            'Vary'         => 'X-Partial, HX-Request',
        ]);
    }
    Http::response(View::render('search/search.latte', $ctx));
};

// Build unified scope tabs when searching by keyword
$hiddenLeafIds = ($curuserId > 0 && $category === null) ? HiddenCategories::getExpandedLeafIds($curuserId) : [];
$scopeTabs = [];
$contentFilters = isset($manticoreFilters['date_from']) ? ['date_from' => $manticoreFilters['date_from']] : [];
$contentSearch = new ContentSearch();
$contentAllowed = $contentSearch->allowedTypes($curuser);
$contentCounts = ($q !== '' || $contentFilters !== []) ? $contentSearch->countsByType($q, $curuser, $contentFilters) : [
    ContentSearch::TYPE_THREAD => 0,
    ContentSearch::TYPE_BLOG   => 0,
    ContentSearch::TYPE_FAQ    => 0,
];

$buildScopeTabs = static function (?int $torrentCount) use ($url, $torrentsEnabled, $contentAllowed, $contentCounts, $activeType, $dateParam, $sortby, $orderby, $buildQueryString): array {
    $tabs = [];
    $contentSum = (int) ($contentCounts[ContentSearch::TYPE_THREAD] ?? 0)
        + (int) ($contentCounts[ContentSearch::TYPE_BLOG] ?? 0)
        + (int) ($contentCounts[ContentSearch::TYPE_FAQ] ?? 0);

    $makeTabUrl = static function (string $tabParam) use ($url, $dateParam, $sortby, $orderby, $buildQueryString): string {
        $params = ['type' => $tabParam];
        if ($dateParam !== '') {
            $params['date'] = $dateParam;
        }
        if ($sortby === 'added' && $tabParam !== 'faq') {
            $params['sort'] = 'added';
            $params['order'] = $orderby;
        }
        return $url . $buildQueryString($params);
    };

    $tabs[] = [
        'key'    => 'all',
        'label'  => lang()->trans('all.short', domain: 'common'),
        'icon'   => 'grid-fill',
        'count'  => $torrentCount !== null ? ($torrentCount + $contentSum) : $contentSum,
        'active' => $activeType === 'all',
        'url'    => $makeTabUrl('all'),
    ];

    if ($torrentsEnabled) {
        $tabs[] = [
            'key'    => 'torrents',
            'label'  => lang()->trans('torrents', domain: 'common'),
            'icon'   => 'hdd-network',
            'count'  => $torrentCount,
            'active' => $activeType === 'torrents',
            'url'    => $makeTabUrl('torrents'),
        ];
    }

    $scopeMeta = [
        ContentSearch::TYPE_THREAD => ['label' => 'Topics', 'icon' => 'chat-square-text', 'param' => 'topic'],
        ContentSearch::TYPE_BLOG   => ['label' => 'Blogs',  'icon' => 'journal-richtext'],
        ContentSearch::TYPE_FAQ    => ['label' => 'FAQ',    'icon' => 'question-circle'],
    ];
    foreach ($scopeMeta as $tKey => $meta) {
        if (!in_array($tKey, $contentAllowed, true)) {
            continue;
        }
        $tabs[] = [
            'key'    => $tKey,
            'label'  => $meta['label'],
            'icon'   => $meta['icon'],
            'count'  => (int) ($contentCounts[$tKey] ?? 0),
            'active' => $activeType === $tKey,
            'url'    => $makeTabUrl($meta['param'] ?? $tKey),
        ];
    }

    return $tabs;
};

// Handle non-torrent content search modes (thread, blog, faq, all)
if ($activeType !== 'torrents') {
    $urlType = $activeType === ContentSearch::TYPE_THREAD ? 'topic' : $activeType;
    $contentSort = ($sortby === 'added') ? 'added' : null;
    $contentBaseParams = ['type' => $urlType] + ($dateParam !== '' ? ['date' => $dateParam] : []);
    $contentPageParams = $contentBaseParams + ($contentSort !== null ? ['sort' => $contentSort, 'order' => $orderby] : []);
    $torrentsTabParams = ['type' => 'torrents'] + ($dateParam !== '' ? ['date' => $dateParam] : []) + ($contentSort !== null ? ['sort' => $contentSort, 'order' => $orderby] : []);
    $torrentsTabUrl = $url . $buildQueryString($torrentsTabParams);
    $tCount = 0;
    $tOk = false;
    $allTorrentsHtml = '';

    if ($torrentsEnabled && ($q !== '' || $contentFilters !== [] || $contentSort !== null)) {
        try {
            $tSearch = new Search($contentSort ?? '', $orderby, true);
            $tSearch->setPage(1);
            $tSearch->setPerPage($activeType === 'all' && $page === 1 ? 10 : 1);
            if ($hiddenLeafIds !== []) {
                $tSearch->setUserPreferences($hiddenLeafIds);
            }
            if ($contentSort === 'added') {
                $tSearch->sort(['added'], [$orderby]);
            }
            if ($contentFilters !== []) {
                $tSearch->applyFilters($contentFilters);
            }
            $tCount = $q !== '' ? $tSearch->query($q, false) : $tSearch->advancedSearch('', $contentFilters);
            $tOk = $tSearch->checkStatus();
            if ($activeType === 'all' && $page === 1 && $tOk && $tCount > 0 && $tSearch->result()) {
                $allTorrentTableUrl = $url . $buildQueryString(['type' => 'torrents'] + ($dateParam !== '' ? ['date' => $dateParam] : []));
                ob_start();
                new TorrentTable('searchList', $tSearch->result(), [$contentSort, $contentSort !== null ? $orderby : null, $allTorrentTableUrl, true]);
                $allTorrentsHtml = (string) ob_get_clean();
            }
        } catch (\Throwable) {
            $tCount = 0;
            $tOk = false;
            $allTorrentsHtml = '';
        }
    }

    if (($q !== '' || $hasAdvFilters) && ($contentAllowed !== [] || $torrentsEnabled)) {
        $scopeTabs = $buildScopeTabs($torrentsEnabled ? $tCount : 0);
    }

    $reqTypes = $activeType === 'all' ? $contentAllowed : [$activeType];
    $perPage = 20;
    $contentResult = $contentSearch->search($q, $reqTypes, $curuser, $page, $perPage, $contentSort, $orderby, $contentFilters);
    $isAll = $activeType === 'all';
    $overallStatus = $isAll
        ? (($contentResult !== null) || ($torrentsEnabled && $tOk))
        : ($contentResult !== null);

    $contentSortOptions = [];
    if ($activeType === ContentSearch::TYPE_THREAD || $activeType === ContentSearch::TYPE_BLOG || $isAll) {
        if ($q !== '') {
            $contentSortOptions[] = [
                'key'    => 'relevance',
                'label'  => lang()->trans('adv.sort.relevance', domain: 'common'),
                'active' => $contentSort === null,
                'dir'    => 'desc',
                'url'    => $url . $buildQueryString($contentBaseParams),
            ];
        }
        $nextOrder = ($contentSort === 'added' && $orderby === 'desc') ? 'asc' : 'desc';
        $contentSortOptions[] = [
            'key'    => 'added',
            'label'  => lang()->trans('added', domain: 'torrent'),
            'active' => $contentSort === 'added',
            'dir'    => $contentSort === 'added' ? $orderby : 'desc',
            'url'    => $url . $buildQueryString($contentBaseParams + ['sort' => 'added', 'order' => $nextOrder]),
        ];
    }

    $contentFilterChips = [];
    if ($dateParam !== '') {
        $removeDateParams = ['type' => $urlType] + ($contentSort !== null ? ['sort' => $contentSort, 'order' => $orderby] : []);
        $contentFilterChips[] = [
            'label'     => lang()->trans('adv.date.' . $dateParam, domain: 'common'),
            'removeUrl' => $url . $buildQueryString($removeDateParams),
        ];
    }

    if (!$overallStatus) {
        $renderResult([
            'title'             => lang()->trans('search', domain: 'common') . ($q !== '' ? ' - ' . $q : ''),
            'url'               => $url,
            'allUrl'            => $url . $buildQueryString($contentPageParams),
            'q'                 => $q,
            'search_query'      => $q,
            'page'              => $page,
            'totalPages'        => 0,
            'status'            => false,
            'missingQuery'      => false,
            'suggestion'        => null,
            'total'             => 0,
            'count'             => 0,
            'categories'        => [],
            'parentCats'        => $parentCats,
            'sortOptions'       => [],
            'activeFilterChips' => $contentFilterChips,
            'qualityFacets'     => [],
            'savedSearchJson'   => null,
            'catName'           => null,
            'sortSuffix'        => $contentSort !== null ? "sort={$contentSort}&order={$orderby}" : null,
            'tableHtml'         => '',
            'paginationHtml'    => '',
            'activeType'        => $activeType,
            'scopeTabs'         => $scopeTabs,
            'contentItems'      => [],
            'allTorrentsHtml'   => '',
            'allTorrentTotal'   => 0,
            'torrentsTabUrl'    => $torrentsTabUrl,
            'contentTotal'      => 0,
        ]);
    }

    $cTotal = $contentResult !== null ? (int) $contentResult['total'] : 0;
    $cTotalPages = $contentResult !== null ? (int) $contentResult['totalPages'] : 0;
    $cItems = $contentResult !== null ? $contentResult['items'] : [];
    if ($page > 1 && $cTotalPages > 0 && $page > $cTotalPages) {
        Misc::showError();
    }

    $cPaginationHtml = '';
    if ($cTotalPages > 1) {
        $pager = new Pagination();
        $pager->set($cTotal, $perPage, $url, $page);
        $pager->setUrlsuffix($buildQueryString($contentPageParams));
        $cPaginationHtml = $pager->view();
    }

    $combinedTotal = $isAll ? (($torrentsEnabled ? $tCount : 0) + $cTotal) : $cTotal;

    $renderResult([
        'title'             => lang()->trans('search', domain: 'common') . ($q !== '' ? ' - ' . $q : ''),
        'url'               => $url,
        'allUrl'            => $url . $buildQueryString($contentPageParams),
        'q'                 => $q,
        'search_query'      => $q,
        'page'              => $page,
        'totalPages'        => $cTotalPages,
        'status'            => true,
        'missingQuery'      => $q === '' && !$hasAdvFilters,
        'suggestion'        => null,
        'total'             => $combinedTotal,
        'count'             => $combinedTotal,
        'categories'        => [],
        'parentCats'        => $parentCats,
        'sortOptions'       => $contentSortOptions,
        'activeFilterChips' => $contentFilterChips,
        'qualityFacets'     => [],
        'savedSearchJson'   => null,
        'catName'           => null,
        'sortSuffix'        => $contentSort !== null ? "sort={$contentSort}&order={$orderby}" : null,
        'tableHtml'         => '',
        'paginationHtml'    => $cPaginationHtml,
        'activeType'        => $activeType,
        'scopeTabs'         => $scopeTabs,
        'contentItems'      => $cItems,
        'allTorrentsHtml'   => $isAll ? $allTorrentsHtml : '',
        'allTorrentTotal'   => $isAll ? $tCount : 0,
        'torrentsTabUrl'    => $torrentsTabUrl,
        'contentTotal'      => $cTotal,
    ]);
}

$baseAdvParams = ['type' => 'torrents'] + $advParams;
$allUrlParams = $baseAdvParams;
if ($sortby !== null) {
    $allUrlParams['sort'] = $sortby;
    $allUrlParams['order'] = $orderby;
}
$allUrl = $url . $buildQueryString($allUrlParams);

$search = new Search();
$search->setPage($page);
if ($hiddenLeafIds !== []) {
    $search->setUserPreferences($hiddenLeafIds);
}
if ($category === null && $sortSuffix !== null) {
    $search->sort([$sortby], [$orderby]);
}

if ($q !== '') {
    if ($manticoreFilters !== []) {
        $search->applyFilters($manticoreFilters);
    }
    $total = $search->query($q);
} else {
    $baseFilters = $manticoreFilters;
    $total = $search->advancedSearch('', $baseFilters);
}

if (($q !== '' || $hasAdvFilters) && $contentAllowed !== []) {
    $scopeTabs = $buildScopeTabs($total);
}

$status     = $search->checkStatus();
$suggestion = $q !== '' ? $search->suggestion : null;

if (!$status) {
    $renderResult([
        'title'             => lang()->trans('search', domain: 'common') . ($q !== '' ? ' - ' . $q : ''),
        'url'               => $url,
        'q'                 => $q,
        'search_query'      => $q,
        'page'              => $page,
        'totalPages'        => 0,
        'status'            => false,
        'missingQuery'      => false,
        'suggestion'        => null,
        'total'             => 0,
        'count'             => 0,
        'categories'        => [],
        'parentCats'        => $parentCats,
        'sortOptions'       => [],
        'activeFilterChips' => [],
        'savedSearchJson'   => null,
        'catName'           => null,
        'allUrl'            => $allUrl,
        'sortSuffix'        => $sortSuffix,
        'tableHtml'         => '',
        'paginationHtml'    => '',
        'activeType'        => $activeType,
        'scopeTabs'         => $scopeTabs,
        'contentItems'      => [],
    ]);
}

$categories = [];
$catId      = null;
$catName    = null;

if ($total > 0 && $search->result()) {
    $facets  = $search->result()->getFacets();
    $buckets = is_array($facets['category']['buckets'] ?? null) ? $facets['category']['buckets'] : [];

    foreach ($buckets as $bucket) {
        $d = $cat->cat((int) ($bucket['key'] ?? 0));
        if (!is_array($d)) {
            continue;
        }
        $link   = str_replace(' ', '', strtolower((string) ($d['name'] ?? '')));
        $isAct  = ($category === $link);
        $catParams = $baseAdvParams + ['category' => $link];
        if ($sortby !== null) {
            $catParams['sort'] = $sortby;
            $catParams['order'] = $orderby;
        }
        $catUrl = $url . $buildQueryString($catParams);

        if ($isAct) {
            $catId   = (int) ($bucket['key'] ?? 0);
            $catName = (string) ($d['name'] ?? '');
        }

        $categories[] = [
            'link'   => $link,
            'name'   => (string) ($d['name'] ?? ''),
            'icon'   => (string) ($d['icon'] ?? 'folder'),
            'count'  => (int) ($bucket['doc_count'] ?? 0),
            'active' => $isAct,
            'url'    => $catUrl,
        ];
    }
}

$active     = $search;
$count      = $total;
$tableParams = $baseAdvParams;
if ($category !== null) {
    $tableParams['category'] = $category;
}
$tableUrl   = $url . $buildQueryString($tableParams);
$inCat      = ($tableParams !== []);
$totalPages = 0;

$activeFilterKey = $resolvedCatId !== null
    ? ($resolvedCatIsParent ? 'main_category' : 'category')
    : null;

if ($total > 0) {
    if ($category === null) {
        $qsAll = ltrim($buildQueryString($allUrlParams), '?');
        $search->pagination($url, $qsAll !== '' ? $qsAll : null);
        $totalPages = $search->totalPages();
        if ($page > $totalPages) {
            Misc::showError();
        }
        if ($q !== '') {
            Q::addTag($q);
        }
    } else {
        $active = new Search();
        $active->setPage($page);

        $catFilterId = $catId ?? $resolvedCatId;
        $catName = $catName ?? $resolvedCatName;
        if ($sortby !== null) {
            $active->sort([$sortby], [$orderby]);
        }

        $filteredArgs = $manticoreFilters;
        if ($activeFilterKey !== null && $catFilterId !== null) {
            $filteredArgs[$activeFilterKey] = $catFilterId;
        }

        if ($q !== '') {
            $active->applyFilters($filteredArgs);
            // Do not double-log filtered searches in search_logs
            $count = $active->query($q, false);
        } else {
            $count = $active->advancedSearch('', $filteredArgs);
        }

        if (!$active->checkStatus()) {
            $status = false;
        } elseif ($count > 0) {
            $suffixParams = $baseAdvParams + ['category' => $category];
            if ($sortby !== null) {
                $suffixParams['sort'] = $sortby;
                $suffixParams['order'] = $orderby;
            }
            $suffix = ltrim($buildQueryString($suffixParams), '?');
            $active->pagination($url, $suffix !== '' ? $suffix : null);
            $totalPages = $active->totalPages();
            if ($page > $totalPages) {
                Misc::showError();
            }
        }
    }
}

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
    $optParams = $tableParams + ['sort' => $key, 'order' => $nextOrder];
    $sortOptions[] = [
        'key'    => $key,
        'label'  => $label,
        'active' => $isCurrent,
        'dir'    => $isCurrent ? $orderby : 'desc',
        'url'    => $url . $buildQueryString($optParams),
    ];
}

// Active advanced filter chips with remove URLs
$activeFilterChips = [];
$fullParams = $tableParams;
if ($sortby !== null) {
    $fullParams['sort'] = $sortby;
    $fullParams['order'] = $orderby;
}
$makeRemoveUrl = static function (array $keysToRemove) use ($url, $fullParams, $buildQueryString): string {
    $p = $fullParams;
    foreach ($keysToRemove as $k) {
        unset($p[$k]);
    }
    return $url . $buildQueryString($p);
};
if ($minSizeVal !== null) {
    $activeFilterChips[] = [
        'label'     => lang()->trans('adv.size.min', domain: 'common') . ": {$minSizeVal} {$minUnit}",
        'removeUrl' => $makeRemoveUrl(['min_size', 'min_unit']),
    ];
}
if ($maxSizeVal !== null) {
    $activeFilterChips[] = [
        'label'     => lang()->trans('adv.size.max', domain: 'common') . ": {$maxSizeVal} {$maxUnit}",
        'removeUrl' => $makeRemoveUrl(['max_size', 'max_unit']),
    ];
}
if ($dateParam !== '') {
    $activeFilterChips[] = [
        'label'     => lang()->trans('adv.date.' . $dateParam, domain: 'common'),
        'removeUrl' => $makeRemoveUrl(['date']),
    ];
}
if ($minSeeders !== null) {
    $activeFilterChips[] = [
        'label'     => lang()->trans('adv.min.seeders', domain: 'common') . ": {$minSeeders}+",
        'removeUrl' => $makeRemoveUrl(['min_seeders']),
    ];
}
if ($hideDead) {
    $activeFilterChips[] = [
        'label'     => lang()->trans('adv.hide.dead', domain: 'common'),
        'removeUrl' => $makeRemoveUrl(['hide_dead']),
    ];
}
if ($tagFilter !== '') {
    $activeFilterChips[] = [
        'label'     => "#{$tagFilter}",
        'removeUrl' => $makeRemoveUrl(['tag']),
    ];
}

$savedSearchJson = null;
if ($curuserId > 0 && $q !== '') {
    $savedPayload = $manticoreFilters;
    if ($category !== null) {
        $savedPayload['category_slug'] = $category;
    }
    if ($resolvedCatId !== null && $activeFilterKey !== null) {
        $savedPayload[$activeFilterKey] = $resolvedCatId;
    }
    $savedSearchJson = json_encode([
        'query'   => $q,
        'filters' => $savedPayload,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

$tableHtml      = '';
$paginationHtml = '';

if ($status && $count > 0 && $active->result()) {
    $tableArgs = ($sortSuffix !== null)
        ? [$sortby, $orderby, $tableUrl, $inCat]
        : [null, null, $tableUrl, $inCat];

    ob_start();
    new TorrentTable('searchList', $active->result(), $tableArgs);
    $tableHtml = ob_get_clean();

    $paginationHtml = (string) ($active->paginationview ?? '');
}

$qualityFacets = [];
if ($resolvedCatId !== null) {
    foreach ($cat->searchTagsFor($resolvedCatId) as $qf) {
        $tok = $qf['token'];
        $pattern = '/(?:^|\s)' . preg_quote($tok, '/') . '(?=\s|$)/iu';
        $isOn = $q !== '' && preg_match($pattern, $q) === 1;
        if ($isOn) {
            $nextQ = trim((string) (preg_replace($pattern, ' ', $q) ?? ''));
            $nextQ = trim((string) (preg_replace('/\s+/u', ' ', $nextQ) ?? ''));
        } else {
            $nextQ = trim($q !== '' ? ($q . ' ' . $tok) : $tok);
        }
        $facetHref = ($nextQ !== '' ? ('/search/' . rawurlencode($nextQ) . '/') : '/search/')
            . $buildQueryString($tableParams);
        $qualityFacets[] = [
            'label'  => $qf['label'],
            'active' => $isOn,
            'url'    => $facetHref,
        ];
    }
}

$renderResult([
    'title'             => lang()->trans('search', domain: 'common') . ($q !== '' ? ' - ' . $q : ($catName ? ' - ' . $catName : '')),
    'url'               => $url,
    'allUrl'            => $allUrl,
    'q'                 => $q,
    'search_query'      => $q,
    'page'              => $page,
    'totalPages'        => $totalPages,
    'status'            => $status,
    'missingQuery'      => false,
    'suggestion'        => $suggestion,
    'total'             => $total,
    'count'             => $count,
    'categories'        => $categories,
    'parentCats'        => $parentCats,
    'sortOptions'       => $sortOptions,
    'activeFilterChips' => $activeFilterChips,
    'qualityFacets'     => $qualityFacets,
    'savedSearchJson'   => $savedSearchJson,
    'catName'           => $catName,
    'sortSuffix'        => $sortSuffix,
    'tableHtml'         => $tableHtml,
    'paginationHtml'    => $paginationHtml,
    'activeType'        => $activeType,
    'scopeTabs'         => $scopeTabs,
    'contentItems'      => [],
]);
