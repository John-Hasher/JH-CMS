<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Community\Forum;
use JH\Feed\FeedXml;
use JH\Http;
use JH\Language;
use JH\Misc\Misc;
use JH\Theme\View;
use JH\Torrent\Category;
use JH\User\Permissions;

$siteConfig = Config::siteConfig();
$curuser = Http::getSession('CURUSER', Config::guests());
if (!empty($siteConfig['MEMBERSONLY']) && (int) ($curuser['id'] ?? 0) <= 0) {
    Misc::showError(lang()->trans('notice', domain: 'common'), lang()->trans('browse.members.only', domain: 'common'), false);
}

$lang = Language::service();
$baseUrl = FeedXml::baseUrl($siteConfig);

$torrentsEnabled = Config::featureEnabled('torrents_enabled') && Permissions::can($curuser, 'torrents.view');
$blogEnabled = Config::featureEnabled('blog_enabled') && Permissions::can($curuser, 'blog.view');
$communityEnabled = Config::featureEnabled('community_enabled');

$categories = [];
if ($torrentsEnabled) {
    $catHelper = new Category();
    foreach ($catHelper->parentCats() as $p) {
        $pid = (int) ($p['id'] ?? 0);
        $pName = (string) ($p['name'] ?? '');
        $pSlug = str_replace(' ', '', strtolower($pName));
        $subs = [];
        foreach ($catHelper->subCats($pid) as $s) {
            $sName = (string) ($s['name'] ?? '');
            $sSlug = str_replace(' ', '', strtolower($sName));
            $subs[] = [
                'id' => (int) ($s['id'] ?? 0),
                'name' => $sName,
                'slug' => $sSlug,
                'icon' => (string) ($s['icon'] ?? 'tag'),
            ];
        }
        $categories[] = [
            'id' => $pid,
            'name' => $pName,
            'slug' => $pSlug,
            'icon' => (string) ($p['icon'] ?? 'folder'),
            'subs' => $subs,
        ];
    }
}

$forums = [];
$communityAccessible = false;
if ($communityEnabled) {
    $forumSvc = new Forum();
    if ($forumSvc->isEnabled() && $forumSvc->canVisit($curuser)) {
        $communityAccessible = true;
        $forums = $forumSvc->forums($curuser);
    }
}

Http::response(View::render('feed/builder.latte', [
    'title' => $lang->trans('rss.builder.title', [], 'common'),
    'baseUrl' => $baseUrl,
    'categories' => $categories,
    'torrentsEnabled' => $torrentsEnabled,
    'blogEnabled' => $blogEnabled,
    'communityAccessible' => $communityAccessible,
    'forums' => $forums,
    'limit' => 25,
]), 200, ['Vary' => 'Accept']);
