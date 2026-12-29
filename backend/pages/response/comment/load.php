<?php
use JH\Http;
\JH\Http::releaseSessionLock();
if (!JH\Common\Config::featureEnabled('comments_enabled')) {
    Http::json([]);
}
JH\Init\Init::checkOrigin();
$type = (string) Http::query('type');
$contentId = filter_var(Http::query('pcid'), FILTER_VALIDATE_INT);
$page = Http::query('pg',1);
if ($contentId === false || $contentId === null || $contentId < 1 || ($page !== 'all' && filter_var($page, FILTER_VALIDATE_INT) === false)) {
    echo '[]';
    exit;
}

$comments = new JH\Comment\CommentService();
if (Http::query('target') !== null) {
    $target = filter_var(Http::query('target'), FILTER_VALIDATE_INT);
    $targetPage = $target === false || $target === null ? null : $comments->targetPage($type, $contentId, $target);
    Http::json($targetPage === null ? ['error' => 'Comment not found'] : ['page' => $targetPage]);
    exit;
}
Http::json(utf8_str($comments->listComments($type, $contentId, $page)));
