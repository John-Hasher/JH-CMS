<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Http;
use JH\Security\ApiKeyService;
use JH\Theme\View;

$siteCfg = Config::siteConfig();
$siteUrl = rtrim((string) ($siteCfg['SITEURL'] ?? ''), '/');
$siteName = (string) ($siteCfg['SITENAME'] ?? 'Site');
$user = Http::getSession('CURUSER', []);
$loggedIn = is_array($user) && (int) ($user['id'] ?? 0) > 0;
$torrentsEnabled = Config::featureEnabled('torrents_enabled');
$searchEnabled = Config::featureEnabled('search_enabled');
$blogEnabled = Config::featureEnabled('blog_enabled');
$communityEnabled = Config::featureEnabled('community_enabled') && (bool) ($siteCfg['FORUMS'] ?? false);
$scopes = ApiKeyService::enabledScopes($siteCfg);

$moduleLabels = [];
if ($torrentsEnabled) {
    $moduleLabels[] = 'torrents';
    $moduleLabels[] = 'bookmarks';
}
if ($blogEnabled) {
    $moduleLabels[] = 'blogs/news';
}
if ($communityEnabled) {
    $moduleLabels[] = 'community forums';
}
$moduleLabels[] = 'FAQ';
$labelCount = count($moduleLabels);
if ($labelCount === 1) {
    $moduleSummary = $moduleLabels[0];
} elseif ($labelCount === 2) {
    $moduleSummary = $moduleLabels[0] . ' and ' . $moduleLabels[1];
} else {
    $lastLabel = array_pop($moduleLabels);
    $moduleSummary = implode(', ', $moduleLabels) . ', and ' . $lastLabel;
}

Http::response(View::render('other/api.latte', [
    'title'            => 'API Documentation',
    'show_blocks'      => false,
    'siteUrl'          => $siteUrl,
    'siteName'         => $siteName,
    'loggedIn'         => $loggedIn,
    'scopes'           => $scopes,
    'moduleSummary'    => $moduleSummary,
    'apiEnabled'       => (bool) ($siteCfg['api_enabled'] ?? true),
    'torrentsEnabled'  => $torrentsEnabled,
    'searchEnabled'    => $searchEnabled,
    'blogEnabled'      => $blogEnabled,
    'communityEnabled' => $communityEnabled,
]));
