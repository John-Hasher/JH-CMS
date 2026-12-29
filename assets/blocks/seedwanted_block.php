<?php
use JH\Theme\Template as T;
use JH\Misc\Misc;

if (!\JH\Common\Config::featureEnabled('torrents_enabled')) {
    return;
}

T::beginBlock('Seeders Wanted');

$expires = 600;
if (($rows = $cache->get('seedwanted_block_v2', $expires)) === false) {
    $rows = $DB->run(
        "SELECT id, name, seeders, leechers FROM torrents
          WHERE publish = 'yes' AND del = 'no' AND visible = 'yes' AND banned = 'no' AND seeders = 0 AND leechers > 0
          ORDER BY leechers DESC LIMIT 5",
        null,
        'ALL'
    );
    $rows = is_array($rows) ? $rows : [];
    $cache->set('seedwanted_block_v2', $rows, $expires);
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
            . '<div class="small text-danger">Leechers: ' . (int) $row['leechers'] . '</div></li>';
    }
    echo '</ul>';
}

T::endBlock();
