<?php
declare(strict_types=1);

use JH\Comment\CommentService;
use JH\Common\Config;
use JH\Community\PostVotes;
use JH\Http;
use JH\Init\Init;
use JH\Page\FaqVotes;
use JH\Torrent\Engagement;

Init::loggedIn(true);
$target = (string) Http::attribute('target', '');

if (Http::method() !== 'POST') {
    Http::json(['status' => '0', 'error' => lang()->trans('method.not.allowed', domain: 'error'), 'message' => lang()->trans('method.not.allowed', domain: 'error')], 405);
}

Init::verifyAjaxCsrf();

if (!Config::featureEnabled('votes_enabled')) {
    $msg = lang()->trans('feature.votes.disabled', [], 'common');
    Http::json(['status' => '0', 'error' => $msg, 'message' => $msg], 403);
}

$curuser = Http::getSession('CURUSER', []);
$userId = (int) ($curuser['id'] ?? 0);

switch ($target) {
    case 'comment':
    case 'wall':
        $commentId = filter_var(Http::post('c'), FILTER_VALIDATE_INT);
        $action = is_string(Http::post('a', '')) ? Http::post('a') : '';
        $comments = new CommentService(null, $curuser);
        $result = $commentId === false || $commentId < 1
            ? ['status' => '0']
            : ($target === 'wall' ? $comments->rateUserWall($commentId, $action) : $comments->rate($commentId, $action));
        Http::json(utf8_str($result));

    case 'forum':
        $postId = filter_var(Http::post('p'), FILTER_VALIDATE_INT);
        $action = is_string(Http::post('a', '')) ? Http::post('a') : '';
        $result = $postId === false || $postId < 1
            ? ['status' => '0']
            : (new PostVotes())->rate($postId, $curuser, $action);
        Http::json(utf8_str($result));

    case 'torrent':
        $torrentId = filter_var(Http::post('t'), FILTER_VALIDATE_INT);
        $action = is_string(Http::post('a', '')) ? Http::post('a') : '';
        $result = $torrentId === false || $torrentId < 1 || !permission('torrents.view')
            ? ['status' => '0']
            : (new Engagement())->rate($torrentId, $userId, $action);
        Http::json(utf8_str($result));

    case 'faq':
        $faqId = filter_var(Http::post('id'), FILTER_VALIDATE_INT);
        $rawVote = strtolower(trim((string) Http::post('v', '')));
        $direction = match ($rawVote) {
            'up', '1'    => 1,
            'down', '-1' => -1,
            default      => 0,
        };
        if ($faqId === false || $faqId < 1 || $direction === 0) {
            Http::json(['status' => '0', 'message' => 'Invalid vote parameters.'], 422);
        }
        $reason = Http::post('reason', null);
        $result = (new FaqVotes())->vote((int) $faqId, $userId, $direction, \is_string($reason) ? $reason : null);
        Http::json($result, ($result['status'] ?? '0') === '1' ? 200 : 422);

    default:
        Http::json(['status' => '0', 'message' => 'Unknown vote target.'], 404);
}
