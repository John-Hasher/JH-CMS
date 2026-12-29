<?php

use JH\Common\Config;
use JH\Community\Forum;
use JH\Community\Polls;
use JH\Http;
use JH\Init\Init;
use JH\Routes\Load;
use JH\Security\Csrf;
use JH\Theme\View;

Init::loggedIn();
if (!permission('polls.create')) {
    Http::response(View::render('error/error.latte', [
        'title' => lang()->trans('forbidden.title', domain: 'error'),
        'message' => lang()->trans('access.denied', domain: 'error'),
    ]), 403);
}

$user = Http::getSession('CURUSER', Config::GUESTS);
$community = new Forum();
$postId = (int) Http::query('post', Http::post('post_id', 0));
$post = $community->post($postId);
$topic = $post ? $community->topic((int) $post['topicid']) : null;
$openingPost = $topic ? $community->openingPost((int) $topic['id']) : null;
if (!$post || !$topic || !$openingPost || (int) $openingPost['id'] !== $postId || !$community->canRead($topic, $user)) {
    Load::error(404);
}
if ((int) $post['userid'] !== (int) ($user['id'] ?? 0) && !permission('forum.edit')) {
    Http::response(View::render('error/error.latte', [
        'title' => lang()->trans('forbidden.title', domain: 'error'),
        'message' => lang()->trans('access.denied', domain: 'error'),
    ]), 403);
}
$polls = new Polls();
if ($polls->findForPost($postId) !== null) {
    Load::error(404);
}
$postUrl = $community->postUrl($topic, $postId);
$csrf = new Csrf('polls_token');
$error = null;
$form = ['question' => '', 'options' => ['', '', '', ''], 'multiple' => false, 'closes_at' => ''];

if (Http::method() === 'POST') {
    $options = Http::postArray('options');
    $question = Http::post('question', '');
    $closesAt = Http::post('closes_at', '');
    $form = [
        'question' => is_string($question) ? $question : '',
        'options' => is_array($options) ? array_map(fn($o) => is_string($o) ? $o : '', array_slice(array_values($options), 0, Polls::MAX_OPTIONS + 5)) : [],
        'multiple' => Http::post('multiple', '') === '1',
        'closes_at' => is_string($closesAt) ? $closesAt : '',
    ];
    if (!$csrf->verifyRequest()) {
        $error = lang()->trans('error.csrf', domain: 'polls');
    } else {
        $result = $polls->create((int) $user['id'], $postId, $form['question'], $form['options'], $form['multiple'], $form['closes_at']);
        if (is_int($result)) {
            Http::redirect($postUrl, 303);
        }
        $error = lang()->trans($result, domain: 'polls');
    }
    while (count($form['options']) < 4) {
        $form['options'][] = '';
    }
}

Http::response(View::render('polls/create.latte', [
    'title' => lang()->trans('create', domain: 'polls'),
    'error' => $error,
    'form' => $form,
    'postId' => $postId,
    'postUrl' => $postUrl,
    'postSubject' => $topic['subject'],
    'maxOptions' => Polls::MAX_OPTIONS,
    'maxQuestion' => Polls::MAX_QUESTION,
    'maxOption' => Polls::MAX_OPTION,
    'csrfKey' => 'polls_token',
    'csrfToken' => $csrf->getToken(),
]));
