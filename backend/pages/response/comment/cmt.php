<?php
use JH\Http;
$contentId = filter_var(Http::post('i'), FILTER_VALIDATE_INT);
$type = (string) Http::post('p', '');
if ($contentId !== false && $contentId !== null && $contentId > 0) {
    $pages = (new JH\Comment\CommentService())->pages($type, $contentId);
    Http::json(['tp' => utf8_str($pages)]);
}
