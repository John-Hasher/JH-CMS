<?php

use JH\Common\Config;
use JH\Community\Forum;
use JH\Http;
use JH\Init\Init;
use JH\Routes\Load;
use JH\Security\Csrf;
use JH\User\Permissions;

$community = new Forum();
$user = Http::getSession('CURUSER', Config::GUESTS);
if ((int) ($user['id'] ?? 0) <= 0) {
    Init::loggedIn();
}

$canManageTopics = Permissions::can($user, 'admin.full') || Permissions::can($user, 'staff.forums.manage');
if (!$canManageTopics && !Permissions::can($user, 'forum.delete')) {
    Load::error(404);
}

$csrf = new Csrf('community_token', 'HTTP_X_CSRF_TOKEN');
if (!$csrf->verifyRequest()) {
    Http::response(lang()->trans('csrf.invalid', domain: 'community'), 403);
}

$topicId = (int) Http::attribute('topicId', 0);
$topic = $community->topic($topicId);
$forum = $topic ? $community->forum((int) $topic['forumid']) : null;
if (!$community->isEnabled() || !$topic || !$forum || !$community->canRead($topic, $user)) {
    Load::error(404);
}

if (!$community->deleteTopic($topicId)) {
    Load::error(404);
}
Http::redirect('/community/' . $forum['slug'] . '/');
