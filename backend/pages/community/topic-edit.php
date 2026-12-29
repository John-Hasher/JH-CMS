<?php

use JH\Attachment\AttachmentService;
use JH\Common\Config;
use JH\Common\Textbox;
use JH\Community\Forum;
use JH\Http;
use JH\Init\Init;
use JH\Routes\Load;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\User\Permissions;

$community = new Forum();
$user = Http::getSession('CURUSER', Config::GUESTS);
if ((int) ($user['id'] ?? 0) <= 0) {
    Init::loggedIn();
}

$canManageTopics = Permissions::can($user, 'admin.full') || Permissions::can($user, 'staff.forums.manage');
$canPinTopic = Permissions::can($user, 'forum.edit');
if (!$canManageTopics && !$canPinTopic) {
    Load::error(404);
}

$topicId = (int) Http::attribute('topicId', 0);
$topic = $community->topic($topicId);
$forum = $topic ? $community->forum((int) $topic['forumid']) : null;
if (!$community->isEnabled() || !$topic || !$forum || !$community->canRead($topic, $user)) {
    Load::error(404);
}

$openingPost = $community->openingPost($topicId);
if (!$openingPost) {
    Load::error(404);
}

$csrf = new Csrf('community_token', 'HTTP_X_CSRF_TOKEN');
$attachmentService = new AttachmentService();
$error = null;
$subject = (string) $topic['subject'];
$body = (string) ($openingPost['body'] ?? '');
$sticky = ($topic['sticky'] ?? 'no') === 'yes';
if (Http::method() === 'POST') {
    if (!$csrf->verifyRequest()) {
        Http::response(lang()->trans('csrf.invalid', domain: 'community'), 403);
    }
    $postedSubject = Http::post('subject', '');
    $postedBody = Http::post('body', '');
    $subject = is_string($postedSubject) ? $postedSubject : '';
    $body = is_string($postedBody) ? $postedBody : '';
    if ($canPinTopic) {
        $sticky = Http::post('sticky', 'no') === 'yes';
    }

    $updated = $community->updateTopicContent($topicId, (int) $user['id'], $subject, $body, $canPinTopic ? $sticky : null);
    $removeIds = is_array(Http::post('remove_attachments')) ? array_map('intval', Http::post('remove_attachments')) : [];
    if ($removeIds !== []) {
        $attachmentService->deleteByIds(AttachmentService::TYPE_FORUM_POST, (int) $openingPost['id'], $removeIds);
    }
    $uploadRes = ['saved' => 0, 'errors' => []];
    if (isset($_FILES['attachments']) && is_array($_FILES['attachments'])) {
        $uploadRes = $attachmentService->attachUploads(
            AttachmentService::TYPE_FORUM_POST,
            (int) $openingPost['id'],
            (int) $user['id'],
            $_FILES['attachments']
        );
    }
    if ($uploadRes['errors'] !== []) {
        $error = implode(' ', $uploadRes['errors']);
    } elseif ($updated) {
        $updatedTopic = $community->topic($topicId);
        $slugId = Forum::topicSlugId((string) ($updatedTopic['subject'] ?? $subject), $topicId);
        Http::redirect('/community/topic/' . $slugId . '/1/');
    } else {
        $error = lang()->trans('topic.edit.invalid', domain: 'community');
    }
}

$csrfToken = $csrf->getToken();
Http::response(View::render('community/topic-edit.latte', [
    'title' => lang()->trans('topic.edit.title', domain: 'community'),
    'forum' => $forum,
    'topic' => $topic,
    'subject' => trim($subject),
    'sticky' => $sticky,
    'canPinTopic' => $canPinTopic,
    'bodyEditor' => Textbox::textBox('communityEditTopic', 'body', $body, 10, 50000),
    'action' => '/community/topic/' . (string) Http::attribute('topicSlugId', '') . '/edit/',
    'csrfKey' => 'community_token',
    'csrfToken' => $csrfToken,
    'error' => $error,
    'attachmentsEnabled' => AttachmentService::isEnabled(),
    'attachmentMaxMb' => AttachmentService::maxSizeMb(),
    'attachmentMaxCount' => AttachmentService::maxPerPost(),
    'existingAttachments' => $attachmentService->forEntity(AttachmentService::TYPE_FORUM_POST, (int) $openingPost['id']),
]));
