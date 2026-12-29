<?php
use JH\Common\Config;
use JH\Theme\Template as T;

if (!Config::featureEnabled('search_enabled')) {
    return;
}

T::beginBlock($lang->trans('search', [], 'common'));
echo '<form method="get" action="/search/" class="d-flex gap-2">'
    . '<input type="search" name="query" class="form-control form-control-sm" placeholder="' . htmlspecialchars($lang->trans('search', [], 'common'), ENT_QUOTES, 'UTF-8') . '" required>'
    . '<button type="submit" class="btn-solid theme-primary btn-sm"><i class="bi bi-search"></i></button>'
    . '</form>';
T::endBlock();
