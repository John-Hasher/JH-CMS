<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Community\Forum;
use JH\DB\Dbexec;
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

$topicId = (int) Http::attribute('topicId', 0);
$topic = $topicId > 0 ? $forumSvc->topic($topicId) : null;
if ($topic === null) {
    FeedResponder::plainError('Topic not found.', 404);
}
if (!$forumSvc->canRead($topic, $curuser)) {
    FeedResponder::plainError('Access denied.', 403);
}

$req = FeedResponder::parseRequest();
$format = $req['format'];
$page = $req['page'];
$limit = $req['limit'];
$hasLimit = $req['hasLimit'];

$db = new Dbexec(true);
$total = (int) $db->run('SELECT COUNT(*) FROM forum_posts WHERE topicid = ?', [$topicId], 'COUNT');
$baseUrl = FeedXml::baseUrl($siteConfig);
$feedBasePath = '/' . $format . '/community/topic/' . $topicId . '/';
$limitQs = $hasLimit ? ('?limit=' . $limit) : '';
$pageUrl = static fn(int $p): string => $baseUrl . ($p <= 1 ? $feedBasePath : ($feedBasePath . $p . '/')) . $limitQs;
$paging = FeedResponder::paginate($page, $limit, $total, $pageUrl);

$offset = ($page - 1) * $limit;
$rows = $db->run(
    "SELECT p.id, p.userid, p.added, p.body, u.username AS author_name
       FROM forum_posts p
       LEFT JOIN users u ON u.id = p.userid
      WHERE p.topicid = ?
      ORDER BY p.id DESC
      LIMIT {$limit} OFFSET {$offset}",
    [$topicId],
    'ALL'
) ?: [];

$siteName = (string) ($siteConfig['SITENAME'] ?? 'JH');
$subject = (string) ($topic['subject'] ?? 'Topic');
$forumName = (string) ($topic['forum_name'] ?? 'Community');
$topicSlug = Forum::topicSlugId($subject, $topicId);

$feedTitle = $siteName . ' - ' . $subject . ($page > 1 ? (' (Page ' . $page . ')') : '');
$feedLink = $baseUrl . '/community/topic/' . $topicSlug . '/1/';

$repliesPerPage = $forumSvc->repliesPerPage();
$items = [];
foreach ($rows as $idx => $row) {
    $postId = (int) ($row['id'] ?? 0);
    $position = max(1, $total - $offset - $idx);
    $postPage = max(1, (int) ceil($position / $repliesPerPage));
    $postUrl = $baseUrl . '/community/topic/' . $topicSlug . '/' . $postPage . '/#post' . $postId;

    $items[] = [
        'title' => $position === 1 ? $subject : ('Re: ' . $subject),
        'url' => $postUrl,
        'guid' => $postUrl,
        'publishedTs' => strtotime((string) ($row['added'] ?? '')) ?: time(),
        'summary' => FeedXml::plainSummary((string) ($row['body'] ?? ''), 320),
        'author' => (string) ($row['author_name'] ?? ''),
        'category' => $forumName,
    ];
}

$rendered = FeedXml::render([
    'title' => $feedTitle,
    'link' => $feedLink,
    'description' => $forumName . ' — ' . $subject,
    'selfUrl' => $paging['selfUrl'],
    'firstUrl' => $paging['firstUrl'],
    'prevUrl' => $paging['prevUrl'],
    'nextUrl' => $paging['nextUrl'],
    'lastUrl' => $paging['lastUrl'],
    'updatedTs' => $items !== [] ? $items[0]['publishedTs'] : time(),
], $items, $format);

FeedResponder::sendXml($rendered['xml'], $rendered['contentType'], empty($siteConfig['MEMBERSONLY']) && (int) ($curuser['id'] ?? 0) <= 0);
