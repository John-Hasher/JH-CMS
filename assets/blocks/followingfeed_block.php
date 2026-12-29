<?php
declare(strict_types=1);

use JH\Common\Time;
use JH\Http;
use JH\Theme\Template as T;
use JH\User\FollowService;

$curuser = Http::getSession('CURUSER');
$uid = is_array($curuser) ? (int) ($curuser['id'] ?? 0) : 0;
if ($uid <= 0) {
    return;
}

T::beginBlock($lang->trans('following.feed', [], 'blocks'));

$cacheKey = 'followingfeed_block_v1_' . $uid;
$expires = 60;
if (($items = $cache->get($cacheKey, $expires)) === false) {
    $items = (new FollowService($DB))->feed($uid, 8, 0, $curuser);
    $cache->set($cacheKey, $items, $expires);
}

if (empty($items)) {
    echo '<div class="small fg-2 d-flex align-items-center gap-2">'
        . '<i class="bi bi-people fs-5 flex-shrink-0" aria-hidden="true"></i>'
        . '<span>' . htmlspecialchars($lang->trans('following.empty', [], 'blocks'), ENT_QUOTES, 'UTF-8') . '</span>'
        . '</div>';
} else {
    echo '<ul class="list-unstyled mb-0">';
    foreach ($items as $i => $item) {
        $type = (string) ($item['type'] ?? 'blog');
        [$badgeClass, $iconClass, $typeLabel] = match ($type) {
            'torrent' => ['theme-success', 'icon-torrent', 'Torrent'],
            'news' => ['theme-warning', 'bi bi-newspaper', 'News'],
            'thread' => ['theme-primary', 'bi bi-chat-square-text', 'Thread'],
            default => ['theme-info', 'bi bi-journal-text', 'Blog'],
        };

        $url = htmlspecialchars((string) ($item['url'] ?? '#'), ENT_QUOTES, 'UTF-8');
        $title = htmlspecialchars((string) ($item['title'] ?? ''), ENT_QUOTES, 'UTF-8');
        $authorName = (string) ($item['author_name'] ?? 'User');
        $authorHtml = htmlspecialchars($authorName, ENT_QUOTES, 'UTF-8');
        $authorUrl = '/user/' . rawurlencode($authorName) . '/';
        $meta = (string) ($item['meta'] ?? '');
        $createdAt = (string) ($item['created_at'] ?? '');

        echo '<li class="py-1">'
            . ($i > 0 ? '<hr class="my-2">' : '')
            . '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2">'
            . '<div class="d-flex flex-wrap align-items-center gap-2 text-break" style="min-width:0;flex:1 1 auto;">'
            . '<span class="badge badge-subtle ' . $badgeClass . ' rounded-pill flex-shrink-0">'
            . '<i class="' . $iconClass . ' me-1" aria-hidden="true"></i>' . $typeLabel
            . '</span>'
            . '<a class="fw-semibold text-decoration-none fg-body text-break" href="' . $url . '">' . $title . '</a>'
            . '</div>'
            . ($createdAt !== '' ? '<span class="small fg-2 text-nowrap">' . Time::timeTag($createdAt) . '</span>' : '')
            . '</div>'
            . '<div class="small fg-2 mt-1">'
            . '<i class="bi bi-person me-1" aria-hidden="true"></i>'
            . '<a class="text-decoration-none fg-2" href="' . htmlspecialchars($authorUrl, ENT_QUOTES, 'UTF-8') . '">' . $authorHtml . '</a>'
            . ($meta !== '' ? ' &middot; ' . htmlspecialchars($meta, ENT_QUOTES, 'UTF-8') : '')
            . '</div>'
            . '</li>';
    }
    echo '</ul>';
    echo '<div class="mt-2 pt-2 border-top d-flex justify-content-end">'
        . '<a class="small text-decoration-none fw-semibold" href="/following/">'
        . htmlspecialchars($lang->trans('following.viewall', [], 'blocks'), ENT_QUOTES, 'UTF-8')
        . ' <i class="bi bi-arrow-right-short" aria-hidden="true"></i></a>'
        . '</div>';
}

T::endBlock();
