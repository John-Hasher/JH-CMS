<?php

use JH\Attachment\AttachmentService;
use JH\Common\Config;
use JH\Common\Time;
use JH\Common\Textbox;
use JH\Community\Forum;
use JH\Http;
use JH\Init\Init;
use JH\Misc\Misc;
use JH\Security\Csrf;
use JH\Page\Pagination;
use JH\Theme\View;

$community = new Forum();
$user = Http::getSession('CURUSER', Config::GUESTS);
$forumSlug = (string) Http::attribute('forumSlug', '');
$legacyId = ctype_digit($forumSlug) ? (int) $forumSlug : 0;
$forum = $legacyId > 0 ? $community->forum($legacyId) : $community->forumBySlug($forumSlug);

if (!$community->isEnabled()) {
    Misc::showError(lang()->trans('title', domain: 'community'), lang()->trans('disabled', domain: 'community'), false);
}
if (!$forum || !$community->canRead($forum, $user)) {
    if ((int) ($user['id'] ?? 0) <= 0) {
        Init::loggedIn();
    }
    Misc::showError(lang()->trans('title', domain: 'community'), lang()->trans('no.access.forum', domain: 'community'), false);
}
if ($legacyId > 0 && Http::method() === 'GET') {
    Http::redirect('/community/forum/' . $forum['slug'] . '/', 301);
}

$csrf = new Csrf('community_token', 'HTTP_X_CSRF_TOKEN');
$error = null;
$submittedBody = '';
if (Http::method() === 'POST') {
    if (!$csrf->verifyRequest()) {
        Http::response(lang()->trans('csrf.invalid', domain: 'community'), 403);
    }
    if ((int) ($user['id'] ?? 0) <= 0) {
        Init::loggedIn();
    }

    $subject = Http::post('subject', '');
    $body = Http::post('body', '');
    $submittedBody = is_string($body) ? $body : '';
    $topicId = $community->createTopic(
        (int) $forum['id'],
        $user,
        is_string($subject) ? $subject : '',
        $submittedBody
    );
    if ($topicId !== false) {
        if (isset($_FILES['attachments']) && is_array($_FILES['attachments'])) {
            $opening = $community->openingPost((int) $topicId);
            if (is_array($opening) && !empty($opening['id'])) {
                (new AttachmentService())->attachUploads(
                    AttachmentService::TYPE_FORUM_POST,
                    (int) $opening['id'],
                    (int) ($user['id'] ?? 0),
                    $_FILES['attachments']
                );
            }
        }
        Http::redirect('/community/topic/' . $topicId . '/');
    }
    $error = lang()->trans('topic.create.failed', domain: 'community');
}

$page = max(1, (int) Http::attribute('forumPage', Http::query('page', 1)));
$listing = $community->topics((int) $forum['id'], $page, $user);
foreach ($listing['rows'] as &$topic) {
    $topic['last_post_at_tag'] = !empty($topic['last_post_at']) ? Time::timeTag((string) $topic['last_post_at']) : '';
}
unset($topic);
$pagination = new Pagination();
$pagination->set($listing['total'], $community->topicsPerPage(), '/community/' . $forum['slug'] . '/', $listing['page']);
$csrfToken = $csrf->getToken();

Http::response(View::render('community/forum.latte', [
    'title' => $forum['name'],
    'forum' => $forum,
    'topics' => $listing['rows'],
    'page' => $listing['page'],
    'totalPages' => $listing['totalPages'],
    'paginationHtml' => $pagination->view(),
    'canWrite' => $community->canWrite($forum, $user) && ($forum['allow_new_topics'] ?? 'yes') === 'yes',
    'topicBox' => Textbox::textBox('communityTopic', 'body', $submittedBody, 6, 50000),
    'csrfKey' => 'community_token',
    'csrfToken' => $csrfToken,
    'error' => $error,
    'attachmentsEnabled' => AttachmentService::isEnabled(),
    'attachmentMaxMb' => AttachmentService::maxSizeMb(),
    'attachmentMaxCount' => AttachmentService::maxPerPost(),
]));
