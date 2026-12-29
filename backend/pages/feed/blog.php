<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Feed\FeedResponder;
use JH\Feed\FeedXml;
use JH\Http;
use JH\Misc\Misc;
use JH\User\Permissions;

$siteConfig = Config::siteConfig();
$curuser = Http::getSession('CURUSER', Config::guests());
FeedResponder::guardMembersOnly($siteConfig, $curuser);
if (!Permissions::can($curuser, 'blog.view')) {
    FeedResponder::plainError('Access denied.', 403);
}

$req = FeedResponder::parseRequest();
$format = $req['format'];
$page = $req['page'];
$limit = $req['limit'];
$hasLimit = $req['hasLimit'];

$attrUsername = trim(rawurldecode((string) (Http::attribute('username', null) ?? Http::query('user', ''))));
$rawType = strtolower(trim((string) (Http::attribute('type', null) ?? Http::query('type', 'all'))));
$type = ($rawType === 'user' || $attrUsername !== '')
    ? 'user'
    : (\in_array($rawType, ['news', 'posts', 'all'], true) ? $rawType : 'all');

$db = new Dbexec(true);
$where = ["b.status = 'publish'", "b.del = 'no'"];
$bind = [];
$authorName = '';

if ($type === 'user') {
    if ($attrUsername === '') {
        FeedResponder::plainError('User blog not found.', 404);
    }
    $authorRow = $db->run(
        'SELECT id, username, blog, enabled, status, deleted FROM users WHERE username = ? LIMIT 1',
        [$attrUsername],
        'FETCH'
    );
    if (!\is_array($authorRow)
        || ($authorRow['enabled'] ?? 'no') !== 'yes'
        || ($authorRow['status'] ?? '') !== 'confirmed'
        || (int) ($authorRow['deleted'] ?? 0) === 1
        || ($authorRow['blog'] ?? 'no') !== 'yes') {
        FeedResponder::plainError('User blog not found.', 404);
    }
    $authorName = (string) $authorRow['username'];
    $where[] = "b.news = 'no'";
    $where[] = 'b.pby = ?';
    $bind[] = (int) $authorRow['id'];
} elseif ($type === 'news') {
    $where[] = "b.news = 'yes'";
} elseif ($type === 'posts') {
    $where[] = "b.news = 'no'";
}
$whereSql = implode(' AND ', $where);

$total = (int) $db->run("SELECT COUNT(*) FROM blog b WHERE {$whereSql}", $bind, 'COUNT');
$protoPrefix = '/' . $format;
$feedBasePath = match ($type) {
    'user'  => $protoPrefix . '/blog/user/' . rawurlencode($authorName) . '/',
    'news'  => $protoPrefix . '/blog/news/',
    default => $protoPrefix . '/blog/',
};
$queryParts = [];
if ($type === 'posts') {
    $queryParts['type'] = 'posts';
}
if ($hasLimit) {
    $queryParts['limit'] = $limit;
}
$qs = $queryParts !== [] ? ('?' . http_build_query($queryParts)) : '';
$baseUrl = FeedXml::baseUrl($siteConfig);
$pageUrl = static fn(int $p): string => $baseUrl . ($p <= 1 ? $feedBasePath : ($feedBasePath . $p . '/')) . $qs;
$paging = FeedResponder::paginate($page, $limit, $total, $pageUrl);

$offset = $limit * ($page - 1);
$rows = $db->run(
    "SELECT b.id, b.title, b.body, b.pon, b.news, u.username
       FROM blog b
       LEFT JOIN users u ON u.id = b.pby
      WHERE {$whereSql}
      ORDER BY b.pon DESC, b.id DESC
      LIMIT {$limit} OFFSET {$offset}",
    $bind,
    'ALL'
) ?: [];

$siteName = (string) ($siteConfig['SITENAME'] ?? 'JH');
$feedTitle = $siteName . match ($type) {
    'user'  => ' - ' . $authorName . "'s Blog",
    'news'  => ' - Site News',
    'posts' => ' - Member Blogs',
    default => ' - Blog & News',
};
if ($page > 1) {
    $feedTitle .= ' (Page ' . $page . ')';
}

$feedLink = $type === 'user'
    ? ($baseUrl . '/user/' . rawurlencode($authorName) . '/blog/')
    : ($baseUrl . '/blog/');

$items = [];
foreach ($rows as $row) {
    $id = (int) ($row['id'] ?? 0);
    $title = (string) ($row['title'] ?? 'Blog Post');
    $url = $baseUrl . '/blog/' . Misc::titleUrl($title) . '-b' . $id . '.html';
    $items[] = [
        'title' => $title,
        'url' => $url,
        'guid' => $url,
        'publishedTs' => strtotime((string) ($row['pon'] ?? '')) ?: time(),
        'summary' => FeedXml::plainSummary((string) ($row['body'] ?? ''), 320),
        'author' => (string) ($row['username'] ?? ''),
        'category' => ($row['news'] ?? 'no') === 'yes' ? 'News' : 'Blog',
    ];
}

$rendered = FeedXml::render([
    'title' => $feedTitle,
    'link' => $feedLink,
    'description' => (string) ($siteConfig['description'] ?? $feedTitle),
    'selfUrl' => $paging['selfUrl'],
    'firstUrl' => $paging['firstUrl'],
    'prevUrl' => $paging['prevUrl'],
    'nextUrl' => $paging['nextUrl'],
    'lastUrl' => $paging['lastUrl'],
    'updatedTs' => $items !== [] ? $items[0]['publishedTs'] : time(),
], $items, $format);

FeedResponder::sendXml($rendered['xml'], $rendered['contentType'], empty($siteConfig['MEMBERSONLY']) && (int) ($curuser['id'] ?? 0) <= 0);
