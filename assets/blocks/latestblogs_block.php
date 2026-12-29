<?php
use JH\Theme\Template as T;
use JH\Common\Time;
use JH\Misc\Misc;

if (!\JH\Common\Config::featureEnabled('blog_enabled')) {
    return;
}

T::beginBlock($lang->trans('latestblogs', [], 'blocks'));

$expires = 900; // Cache time in seconds

if (($rows = $cache->get('latestblogs_block', $expires)) === false) {
    $rows = $DB->run(
        "SELECT b.id, b.title, b.pon, u.username FROM blog b LEFT JOIN users u ON u.id = b.pby
          WHERE b.news = 'no' AND b.status = 'publish' AND b.del = 'no' ORDER BY b.pon DESC LIMIT 6",
        null, 'ALL'
    );
    $rows = is_array($rows) ? $rows : [];
    $cache->set('latestblogs_block', $rows, $expires);
}

if (!$rows) {
    echo '<div class="small fg-2">' . htmlspecialchars($lang->trans('blogs.no', [], 'blocks'), ENT_QUOTES, 'UTF-8') . '</div>';
} else {
    echo '<ul class="list-unstyled mb-0">';
    foreach ($rows as $i => $row) {
        $url = '/blog/' . Misc::titleUrl($row['title']) . '-b' . (int) $row['id'] . '.html';
        echo '<li>' . ($i > 0 ? '<hr class="my-2">' : '')
            . '<a class="text-decoration-none fw-semibold text-break" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') . '</a>'
            . '<div class="small fg-2">'
            . (!empty($row['username']) ? '<i class="bi bi-person me-1" aria-hidden="true"></i>' . htmlspecialchars($row['username'], ENT_QUOTES, 'UTF-8') : '')
            . ' <i class="bi bi-clock ms-1 me-1" aria-hidden="true"></i>' . Time::timeTag($row['pon'])
            . '</div></li>';
    }
    echo '</ul>';
}

T::endBlock();
