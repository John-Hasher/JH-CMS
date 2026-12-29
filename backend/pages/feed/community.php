<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Community\Forum;
use JH\Feed\FeedResponder;
use JH\Feed\FeedXml;
use JH\Http;

$siteConfig = Config::siteConfig();
$curuser = Http::getSession('CURUSER', Config::guests());
FeedResponder::guardMembersOnly($siteConfig, $curuser);

$forumSvc = new Forum();
if (!$forumSvc->isEnabled()) {
    FeedResponder::plainError('Community forums are disabled.', 503);
}
if (!$forumSvc->canVisit($curuser)) {
    FeedResponder::plainError('Access denied.', 403);
}

$slug = trim((string) Http::attribute('slug', ''));
$forum = null;
if ($slug !== '') {
    $forum = $forumSvc->forumBySlug($slug);
    if ($forum === null) {
        FeedResponder::plainError('Forum not found.', 404);
    }
    if (!$forumSvc->canRead($forum, $curuser)) {
        FeedResponder::plainError('Access denied.', 403);
    }
}

$req = FeedResponder::parseRequest();
$format = $req['format'];
$page = $req['page'];
$limit = $req['limit'];
$hasLimit = $req['hasLimit'];

$listing = $forumSvc->recentTopics($curuser, $forum !== null ? (int) $forum['id'] : null, '', $page, $limit, true);
$baseUrl = FeedXml::baseUrl($siteConfig);
$feedBasePath = '/' . $format . '/community/' . ($forum !== null ? (rawurlencode((string) $forum['slug']) . '/') : '');
$limitQs = $hasLimit ? ('?limit=' . $limit) : '';
$pageUrl = static fn(int $p): string => $baseUrl . ($p <= 1 ? $feedBasePath : ($feedBasePath . $p . '/')) . $limitQs;
$paging = FeedResponder::paginate($page, $limit, (int) $listing['total'], $pageUrl);

$siteName = (string) ($siteConfig['SITENAME'] ?? 'JH');
$feedTitle = $siteName . ' - Community' . ($forum !== null ? (' - ' . (string) $forum['name']) : '');
if ($page > 1) {
    $feedTitle .= ' (Page ' . $page . ')';
}
$feedLink = $forum !== null
    ? ($baseUrl . '/community/' . rawurlencode((string) $forum['slug']) . '/')
    : ($baseUrl . '/community/');
$feedDesc = $forum !== null && trim((string) ($forum['description'] ?? '')) !== ''
    ? (string) $forum['description']
    : (string) ($siteConfig['description'] ?? $feedTitle);

$items = [];
foreach ($listing['rows'] as $row) {
    $url = $baseUrl . '/community/topic/' . (string) $row['topic_slug'] . '/1/';
    $excerpt = FeedXml::plainSummary((string) ($row['opening_body'] ?? ''), 280);
    $stats = sprintf('Replies: %d | Views: %d', (int) ($row['reply_count'] ?? 0), (int) ($row['views'] ?? 0));

    $items[] = [
        'title' => (string) ($row['subject'] ?? 'Topic'),
        'url' => $url,
        'guid' => $url,
        'publishedTs' => strtotime((string) ($row['last_post_at'] ?? '')) ?: time(),
        'summary' => $excerpt !== '' ? ($excerpt . ' (' . $stats . ')') : $stats,
        'author' => (string) ($row['author_name'] ?? ''),
        'category' => (string) ($row['forum_name'] ?? ''),
    ];
}

$rendered = FeedXml::render([
    'title' => $feedTitle,
    'link' => $feedLink,
    'description' => $feedDesc,
    'selfUrl' => $paging['selfUrl'],
    'firstUrl' => $paging['firstUrl'],
    'prevUrl' => $paging['prevUrl'],
    'nextUrl' => $paging['nextUrl'],
    'lastUrl' => $paging['lastUrl'],
    'updatedTs' => $items !== [] ? $items[0]['publishedTs'] : time(),
], $items, $format);

FeedResponder::sendXml($rendered['xml'], $rendered['contentType'], empty($siteConfig['MEMBERSONLY']) && (int) ($curuser['id'] ?? 0) <= 0);
