<?php
use JH\Theme\Template as T;
use JH\Misc\Misc;

if (!\JH\Common\Config::featureEnabled('torrents_enabled')) {
    return;
}

T::beginBlock('Most Active Torrents');

$expires = 600;
if (($rows = $cache->get('mostactivetorrents_block_v2', $expires)) === false) {
    $rows = $DB->run(
        "SELECT id, name, seeders, leechers FROM torrents
          WHERE publish = 'yes' AND del = 'no' AND visible = 'yes' AND banned = 'no'
          ORDER BY (seeders + leechers) DESC, seeders DESC LIMIT 5",
        null,
        'ALL'
    );
    $rows = is_array($rows) ? $rows : [];
    $cache->set('mostactivetorrents_block_v2', $rows, $expires);
}

if (!$rows) {
    echo '<div class="small fg-2">' . htmlspecialchars($lang->trans('nothing.found', [], 'common'), ENT_QUOTES, 'UTF-8') . '</div>';
} else {
    echo '<ul class="list-unstyled mb-0">';
    foreach ($rows as $i => $row) {
        $url = '/' . Misc::titleUrl((string) $row['name']) . '-t' . (int) $row['id'] . '.html';
        echo '<li>' . ($i > 0 ? '<hr class="my-2">' : '')
            . '<a class="text-decoration-none fw-semibold text-break small" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars((string) $row['name'], ENT_QUOTES, 'UTF-8') . '</a>'
            . '<div class="small fg-2"><span class="text-success">S:' . (int) $row['seeders'] . '</span> / <span class="text-danger">L:' . (int) $row['leechers'] . '</span></div>'
            . '</li>';
    }
    echo '</ul>';
}

T::endBlock();
