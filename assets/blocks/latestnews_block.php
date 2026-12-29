<?php
use JH\Theme\Template as T;
use JH\Common\Time;
use JH\Misc\Misc;

if (!\JH\Common\Config::featureEnabled('blog_enabled')) {
    return;
}

T::beginBlock($lang->trans('latestnews', [], 'blocks'));

$expires = 900; // Cache time in seconds

if (($rows = $cache->get('latestnews_block', $expires)) === false) {
    $rows = $DB->run("SELECT id, title, pon FROM blog WHERE news = 'yes' AND status = 'publish' AND del = 'no' ORDER BY pon DESC LIMIT 5", null, 'ALL');
    $rows = is_array($rows) ? $rows : [];
    $cache->set('latestnews_block', $rows, $expires);
}

if (!$rows) {
    echo '<div class="small fg-2">' . htmlspecialchars($lang->trans('news.no', [], 'blocks'), ENT_QUOTES, 'UTF-8') . '</div>';
} else {
    echo '<ul class="list-unstyled mb-0">';
    foreach ($rows as $row) {
        $url = '/blog/' . Misc::titleUrl($row['title']) . '-b' . (int) $row['id'] . '.html';
        echo '<li class="mb-2"><a class="text-decoration-none fw-semibold text-break" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') . '</a>'
            . '<div class="small fg-2"><i class="bi bi-clock me-1" aria-hidden="true"></i>' . Time::timeTag($row['pon']) . '</div></li>';
    }
    echo '</ul>';
}

T::endBlock();
