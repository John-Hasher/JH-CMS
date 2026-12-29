<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Common\Time;
use JH\Http;
use JH\Misc\Misc;
use JH\Search\Search;
use JH\Theme\Template as T;
use JH\Torrent\Category;
use JH\Torrent\View as TorrentView;

if (!Config::featureEnabled('torrents_enabled')) {
    return;
}

$curUser = Http::getSession('CURUSER', []);
if (!empty($config['MEMBERSONLY']) && (int) ($curUser['id'] ?? 0) <= 0 && empty($_SERVER['CURUSER'])) {
    return;
}

$expires = 180;
$sections = $cache->get('categorytoptorrents_block_v4');

if (!\is_array($sections)) {
    $catHelper = new Category();
    $parents = $catHelper->parentCats();
    $byCat = [];

    $search = new Search('', '', true);
    if ($search->checkConnection()) {
        foreach ($parents as $p) {
            $pid = (int) ($p['id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $search->setPerPage(5);
            $search->setPage(1);
            $search->sort(['seeders', 'leechers', 'id'], ['desc', 'desc', 'desc']);
            $search->feedTorrents(['main_category' => $pid]);
            $byCat[$pid] = $search->hits();
        }
    } else {
        try {
            $rows = $DB->run(
                "SELECT ranked.id, ranked.name, ranked.size, ranked.seeders, ranked.leechers, ranked.category, ranked.added, ranked.main_cat
                 FROM (
                     SELECT t.id, t.name, t.size, t.seeders, t.leechers, t.category, t.added,
                            COALESCE(NULLIF(c.parent_id, 0), t.category) AS main_cat,
                            ROW_NUMBER() OVER (
                                PARTITION BY COALESCE(NULLIF(c.parent_id, 0), t.category)
                                ORDER BY t.seeders DESC, t.leechers DESC, t.id DESC
                            ) AS rn
                     FROM torrents t
                     LEFT JOIN categories c ON c.id = t.category
                     WHERE t.publish = 'yes' AND t.del = 'no' AND t.visible = 'yes' AND t.banned = 'no'
                 ) ranked
                 WHERE ranked.rn <= 5
                 ORDER BY ranked.main_cat ASC, ranked.rn ASC",
                null,
                'ALL'
            );
            foreach (\is_array($rows) ? $rows : [] as $r) {
                $mc = (int) ($r['main_cat'] ?? 0);
                $byCat[$mc][] = $r;
            }
        } catch (\Throwable) {
        }
    }

    $sections = [];
    foreach ($parents as $p) {
        $pid = (int) ($p['id'] ?? 0);
        if (empty($byCat[$pid])) {
            continue;
        }
        $pName = (string) ($p['name'] ?? '');
        $pSlug = str_replace(' ', '', strtolower($pName));
        $items = [];
        foreach ($byCat[$pid] as $item) {
            $subId = (int) ($item['category'] ?? 0);
            if ($subId > 0 && $subId !== $pid) {
                $subRow = $catHelper->cat($subId);
                if (\is_array($subRow) && !empty($subRow['name'])) {
                    $subName = (string) $subRow['name'];
                    $item['sub_name'] = $subName;
                    $item['sub_slug'] = str_replace(' ', '', strtolower($subName));
                    $item['sub_icon'] = (string) ($subRow['icon'] ?? 'tag');
                }
            }
            $items[] = $item;
        }
        if ($items === []) {
            continue;
        }
        $sections[] = [
            'id' => $pid,
            'name' => $pName,
            'slug' => $pSlug,
            'icon' => (string) ($p['icon'] ?? 'folder'),
            'items' => $items,
        ];
    }

    $cache->set('categorytoptorrents_block_v4', $sections, $expires);
}

$sections = array_values(array_filter(
    $sections,
    static fn (array $cat): bool => !empty($cat['items']) && \is_array($cat['items'])
));
if ($sections === []) {
    return;
}

T::beginBlock($lang->trans('top.by.category', [], 'blocks'));

$rssEnabled = !empty($config['rss_enabled'] ?? true);
$isMiddle = isset($type) && str_starts_with((string) $type, 'middle');
$colClass = $isMiddle ? 'col-12 lg:col-6' : 'col-12';
$seedLabel = htmlspecialchars($lang->trans('seed', [], 'torrent'), ENT_QUOTES, 'UTF-8');
$leechLabel = htmlspecialchars($lang->trans('leech', [], 'torrent'), ENT_QUOTES, 'UTF-8');
$siteTzName = (string) ($config['SITE_TZ'] ?? 'UTC');
try {
    $siteTz = new \DateTimeZone($siteTzName !== '' ? $siteTzName : 'UTC');
} catch (\Throwable) {
    $siteTz = new \DateTimeZone('UTC');
}

echo '<div class="row g-3">';
foreach ($sections as $cat) {
    $slug = rawurlencode((string) $cat['slug']);
    $catUrl = '/category/' . $slug . '/';
    $rssUrl = '/rss/top/' . $slug . '/';
    $atomUrl = '/atom/top/' . $slug . '/';
    $safeName = htmlspecialchars((string) $cat['name'], ENT_QUOTES, 'UTF-8');
    $safeIcon = htmlspecialchars((string) $cat['icon'], ENT_QUOTES, 'UTF-8');

    echo '<div class="' . $colClass . '"><div class="border rounded-3 p-3 h-100">'
        . '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 pb-2 mb-2 border-bottom">'
        . '<a href="' . htmlspecialchars($catUrl, ENT_QUOTES, 'UTF-8') . '" class="fw-bolder text-decoration-none fg-body d-inline-flex align-items-center gap-2">'
        . '<i class="bi bi-' . $safeIcon . ' fg-primary" aria-hidden="true"></i><span>' . $safeName . '</span></a>';

    if ($rssEnabled) {
        echo '<div class="d-flex align-items-center gap-1">'
            . '<a href="' . htmlspecialchars($rssUrl, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener" class="badge theme-warning text-decoration-none" title="' . $safeName . ' Top RSS">'
            . '<i class="bi bi-rss-fill me-1" aria-hidden="true"></i>RSS</a>'
            . '<a href="' . htmlspecialchars($atomUrl, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener" class="badge theme-secondary text-decoration-none" title="' . $safeName . ' Top Atom">'
            . '<i class="bi bi-broadcast me-1" aria-hidden="true"></i>Atom</a>'
            . '</div>';
    }
    echo '</div>';

    $items = \is_array($cat['items'] ?? null) ? $cat['items'] : [];
    echo '<ul class="list-unstyled mb-0">';
    foreach ($items as $i => $row) {
        $tName = (string) ($row['name'] ?? 'Torrent');
        $tUrl = '/' . Misc::titleUrl($tName) . '-t' . (int) ($row['id'] ?? 0) . '.html';
        $rawAdded = $row['added'] ?? null;
        if (is_numeric($rawAdded) && (int) $rawAdded > 0) {
            $addedStr = (new \DateTimeImmutable('@' . (int) $rawAdded))->setTimezone($siteTz)->format('Y-m-d H:i:s');
        } else {
            $addedStr = is_string($rawAdded) ? trim($rawAdded) : '';
        }
        $addedHtml = $addedStr !== '' ? Time::timeTag($addedStr) : '';
        $subBadgeHtml = '';
        if (!empty($row['sub_name']) && !empty($row['sub_slug'])) {
            $subUrl = '/category/' . $slug . '/' . rawurlencode((string) $row['sub_slug']) . '/';
            $subIcon = htmlspecialchars((string) ($row['sub_icon'] ?? 'tag'), ENT_QUOTES, 'UTF-8');
            $subName = htmlspecialchars((string) $row['sub_name'], ENT_QUOTES, 'UTF-8');
            $subBadgeHtml = '<a href="' . htmlspecialchars($subUrl, ENT_QUOTES, 'UTF-8') . '" class="badge badge-subtle theme-primary text-decoration-none">'
                . '<i class="bi bi-' . $subIcon . ' me-1" aria-hidden="true"></i>' . $subName . '</a>';
        }
        $seeds = number_format((int) ($row['seeders'] ?? 0));
        $leechs = number_format((int) ($row['leechers'] ?? 0));

        echo '<li>' . ($i > 0 ? '<hr class="my-2">' : '')
            . '<a class="text-decoration-none fw-bold text-break" href="' . htmlspecialchars($tUrl, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars($tName, ENT_QUOTES, 'UTF-8') . '</a>'
            . '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-1">'
            . '<div class="small fg-2 d-flex flex-wrap align-items-center gap-2">'
            . $subBadgeHtml
            . '<span>' . TorrentView::mkSize((int) ($row['size'] ?? 0)) . '</span>'
            . ($addedHtml !== '' ? '<span class="text-nowrap"><i class="bi bi-clock me-1" aria-hidden="true"></i>' . $addedHtml . '</span>' : '')
            . '</div>'
            . '<div class="d-inline-flex align-items-center gap-1 small">'
            . '<span class="torrent-peer-pill torrent-peer-pill--seed" title="' . $seedLabel . '">S: ' . $seeds . '</span>'
            . '<span class="torrent-peer-pill torrent-peer-pill--leech" title="' . $leechLabel . '">L: ' . $leechs . '</span>'
            . '</div>'
            . '</div></li>';
    }
    echo '</ul>';

    echo '</div></div>';
}
echo '</div>';

T::endBlock();
