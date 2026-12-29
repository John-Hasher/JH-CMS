<?php
use JH\Theme\Template as T;
use JH\Common\Time;
use JH\Misc\Misc;
use JH\Page\ViewFormat;

if (!\JH\Common\Config::featureEnabled('blog_enabled')) {
    return;
}

T::beginBlock($lang->trans('news', [], 'blocks'));

$expires = 900; // Cache time in seconds

if (($post = $cache->get('news_block', $expires)) === false) {
    $post = $DB->run(
        "SELECT b.id, b.title, b.body, b.pon, u.username
           FROM blog b
           LEFT JOIN users u ON u.id = b.pby
          WHERE b.news = 'yes' AND b.status = 'publish' AND b.del = 'no'
          ORDER BY b.pon DESC
          LIMIT 1",
        null,
        'FETCH'
    );
    $post = is_array($post) ? $post : null;
    $cache->set('news_block', $post, $expires);
}

if (!$post) {
    echo '<div class="small fg-2">' . htmlspecialchars($lang->trans('news.no', [], 'blocks'), ENT_QUOTES, 'UTF-8') . '</div>';
} else {
    $url = '/blog/' . Misc::titleUrl((string) $post['title']) . '-b' . (int) $post['id'] . '.html';
    echo '<article class="news-block-post">'
        . '<h5 class="fw-semibold mb-1 text-break">'
        . '<a class="text-decoration-none fg-body" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
        . htmlspecialchars((string) $post['title'], ENT_QUOTES, 'UTF-8')
        . '</a></h5>'
        . '<div class="small fg-2 mb-2">'
        . (!empty($post['username']) ? '<i class="bi bi-person me-1" aria-hidden="true"></i>' . htmlspecialchars((string) $post['username'], ENT_QUOTES, 'UTF-8') . ' ' : '')
        . '<i class="bi bi-clock ms-1 me-1" aria-hidden="true"></i>' . Time::timeTag($post['pon'])
        . '</div>'
        . '<div class="news-block-body text-break">' . ViewFormat::formatContentCached((string) $post['body'], 'news', 900) . '</div>'
        . '<div class="mt-2 pt-2 border-top d-flex justify-content-end">'
        . '<a class="small text-decoration-none fw-semibold" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
        . htmlspecialchars($lang->trans('news.readmore', [], 'blocks'), ENT_QUOTES, 'UTF-8')
        . ' <i class="bi bi-arrow-right-short" aria-hidden="true"></i></a>'
        . '</div>'
        . '</article>';
}

T::endBlock();
