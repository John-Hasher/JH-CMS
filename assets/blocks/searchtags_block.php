<?php
declare(strict_types=1);

use JH\Search\SearchTags;
use JH\Theme\Template as T;

if (!\JH\Common\Config::featureEnabled('search_enabled')) {
    return;
}

T::beginBlock($lang->trans('search.tags', [], 'blocks'));

try {
    $tags = SearchTags::forBlock($DB, $cache);
} catch (\Throwable) {
    $tags = [];
}

if ($tags === []) {
    echo '<p class="small fg-2 mb-0">'
        . htmlspecialchars($lang->trans('no.search.tags', [], 'common'), ENT_QUOTES, 'UTF-8')
        . '</p>';
} else {
    echo '<div class="searchtags-cloud">';
    foreach ($tags as $tag) {
        $q      = (string) $tag['query'];
        $hit    = (int) $tag['hit'];
        $weight = (int) $tag['weight'];
        $style  = (string) $tag['style'];
        $pinned = (bool) $tag['pinned'];
        $icon   = (string) $tag['icon'];
        $url    = '/search/' . rawurlencode($q) . '/';
        $title  = $hit > 0
            ? $lang->trans('search.tags.hits', ['%count%' => $hit], 'blocks')
            : $q;

        $classes = 'searchtags-chip '
            . ($style !== 'auto' ? 'searchtags-style-' . $style : 'searchtags-w' . $weight)
            . ($pinned ? ' searchtags-pinned' : '');

        echo '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"'
            . ' class="' . htmlspecialchars($classes, ENT_QUOTES, 'UTF-8') . '"'
            . ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '">'
            . '<i class="bi ' . htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') . ' searchtags-hash" aria-hidden="true"></i>'
            . '<span>' . htmlspecialchars($q, ENT_QUOTES, 'UTF-8') . '</span>'
            . '</a>';
    }
    echo '</div>';
}

T::endBlock();
