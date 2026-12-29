<?php

use JH\Common\Config;
use JH\Common\Time;
use JH\Community\Forum;
use JH\Community\Polls;
use JH\Http;
use JH\Theme\View;

$user = Http::getSession('CURUSER', Config::GUESTS);
$polls = new Polls();
$rows = $polls->recent(50);
$community = new Forum();
$visible = [];
foreach ($rows as &$row) {
    $postId = (int) ($row['post_id'] ?? 0);
    $post = $postId > 0 ? $community->post($postId) : null;
    $topic = $post ? $community->topic((int) $post['topicid']) : null;
    if (!$topic || !$community->canRead($topic, $user)) {
        continue;
    }
    $row['created_tag'] = Time::timeTag($row['created_at']);
    $row['topic_subject'] = $topic['subject'];
    $visible[] = $row;
}
unset($row);

Http::response(View::render('polls/index.latte', [
    'title' => lang()->trans('title', domain: 'polls'),
    'polls' => $visible,
]));
