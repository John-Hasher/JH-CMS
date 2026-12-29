<?php
use JH\Http;
if (Http::post('t') === null) JH\Misc\Misc::showError();
JH\Init\Init::checkOrigin();
$post = Http::request()->request->all();
if (in_array((string) ($post['t'] ?? ''), ['n', 'e', 'd', 'r'], true)) {
    JH\Init\Init::verifyAjaxCsrf();
}
if (!JH\Common\Config::featureEnabled('comments_enabled')) {
    Http::json(['status' => '0', 'error' => lang()->trans('feature.comments.disabled', [], 'common')], 403);
}
$comments = new JH\Comment\CommentService(null, Http::getSession('CURUSER'));
$out = (string) $comments->updateUserWall($post);
Http::send(new Symfony\Component\HttpFoundation\Response($out, 200, [
    'Content-Type'  => 'application/json; charset=utf-8',
    'Cache-Control' => 'private, no-store',
]));
