<?php

use JH\Common\Config;
use JH\Common\Time;
use JH\Community\Forum;
use JH\Community\Polls;
use JH\Http;
use JH\Init\Init;
use JH\Routes\Load;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\User\Permissions;

$user = Http::getSession('CURUSER', Config::GUESTS);
$userId = (int) ($user['id'] ?? 0);
$pollId = (int) Http::attribute('pollId', 0);
$polls = new Polls();
$poll = $polls->find($pollId);
if ($poll === null) {
    Load::error(404);
}
$community = new Forum();
$postId = (int) ($poll['post_id'] ?? 0);
$post = $postId > 0 ? $community->post($postId) : null;
$topic = $post ? $community->topic((int) $post['topicid']) : null;
if (!$post || !$topic || !$community->canRead($topic, $user)) {
    Load::error(404);
}
$postUrl = $community->postUrl($topic, $postId);

$canManage = $userId > 0 && ($poll['user_id'] === $userId || Permissions::can($user, 'admin.full') || Permissions::can($user, 'staff.forums.manage'));
$csrf = new Csrf('polls_token');
$message = null;
$messageClass = 'theme-danger';

if (Http::method() === 'POST') {
    if ($userId <= 0) {
        Init::loggedIn();
    }
    if (!$csrf->verifyRequest()) {
        $message = lang()->trans('error.csrf', domain: 'polls');
    } else {
        $action = Http::post('action', '');
        if ($action === 'vote') {
            $choice = Http::request()->request->all()['choice'] ?? [];
            $result = $polls->vote($pollId, $userId, is_array($choice) ? array_values($choice) : [$choice]);
            $message = lang()->trans($result === 'ok' ? 'voted' : $result, domain: 'polls');
            $messageClass = $result === 'ok' ? 'theme-success' : 'theme-danger';
        } elseif ($action === 'close' && $canManage) {
            $polls->close($pollId);
            $message = lang()->trans('closed.done', domain: 'polls');
            $messageClass = 'theme-success';
        } elseif ($action === 'delete' && $canManage) {
            $polls->delete($pollId);
            Http::redirect($postUrl, 303);
        } else {
            $message = lang()->trans('error.action', domain: 'polls');
        }
        $poll = $polls->find($pollId) ?? $poll;
    }
}

$choices = $polls->choices($pollId, $userId);
$owner = new JH\User\User('id', $poll['user_id']);

Http::response(View::render('polls/view.latte', [
    'title' => $poll['question'],
    'poll' => $poll,
    'choices' => $choices,
    'canVote' => $userId > 0 && $poll['open'] && !$choices,
    'loggedIn' => $userId > 0,
    'canManage' => $canManage,
    'owner' => $owner->status() ? $owner->link() : '',
    'createdTag' => Time::timeTag($poll['created_at']),
    'closesTag' => $poll['closes_at'] !== null ? Time::timeTag($poll['closes_at']) : '',
    'postUrl' => $postUrl,
    'postSubject' => $topic['subject'],
    'message' => $message,
    'messageClass' => $messageClass,
    'csrfKey' => 'polls_token',
    'csrfToken' => $csrf->getToken(),
]));
