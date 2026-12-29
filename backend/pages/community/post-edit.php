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
if (!$canManageTopics && !Permissions::can($user, 'forum.edit')) {
    Load::error(404);
}

$postId = (int) Http::attribute('postId', 0);
$post = $community->post($postId);
$topic = $post ? $community->topic((int) $post['topicid']) : null;
$forum = $topic ? $community->forum((int) $topic['forumid']) : null;
if (!$community->isEnabled() || !$post || !$topic || !$forum || !$community->canRead($topic, $user)) {
    Load::error(404);
}
$isOwner = (int) $post['userid'] === (int) $user['id'];
if (!$canManageTopics && (!$isOwner || ($topic['locked'] ?? 'no') === 'yes')) {
    Load::error(404);
}

// The opening post is edited together with the subject, so send it to the topic editor.
$openingPost = $community->openingPost((int) $topic['id']);
if ($openingPost && (int) $openingPost['id'] === $postId) {
    Http::redirect('/community/topic/' . Forum::topicSlugId((string) $topic['subject'], (int) $topic['id']) . '/edit/');
}

$csrf = new Csrf('community_token', 'HTTP_X_CSRF_TOKEN');
$attachmentService = new AttachmentService();
$error = null;
$body = (string) ($post['body'] ?? '');
if (Http::method() === 'POST') {
    if (!$csrf->verifyRequest()) {
        Http::response(lang()->trans('csrf.invalid', domain: 'community'), 403);
    }
    $postedBody = Http::post('body', '');
    $body = is_string($postedBody) ? $postedBody : '';

    $updated = $community->updatePostContent($postId, (int) $user['id'], $body);
    $removeIds = is_array(Http::post('remove_attachments')) ? array_map('intval', Http::post('remove_attachments')) : [];
    if ($removeIds !== []) {
        $attachmentService->deleteByIds(AttachmentService::TYPE_FORUM_POST, $postId, $removeIds);
    }
    $uploadRes = ['saved' => 0, 'errors' => []];
    if (isset($_FILES['attachments']) && is_array($_FILES['attachments'])) {
        $uploadRes = $attachmentService->attachUploads(
            AttachmentService::TYPE_FORUM_POST,
            $postId,
            (int) $user['id'],
            $_FILES['attachments']
        );
    }
    if ($uploadRes['errors'] !== []) {
        $error = implode(' ', $uploadRes['errors']);
    } elseif ($updated) {
        $slugId = Forum::topicSlugId((string) $topic['subject'], (int) $topic['id']);
        $page = $community->postPage((int) $topic['id'], $postId);
        Http::redirect('/community/topic/' . $slugId . '/' . $page . '/#post' . $postId);
    } else {
        $error = lang()->trans('post.edit.invalid', domain: 'community');
    }
}

$csrfToken = $csrf->getToken();
$backUrl = '/community/topic/' . Forum::topicSlugId((string) $topic['subject'], (int) $topic['id']) . '/'
    . $community->postPage((int) $topic['id'], $postId) . '/#post' . $postId;
Http::response(View::render('community/post-edit.latte', [
    'title' => lang()->trans('post.edit.title', domain: 'community'),
    'forum' => $forum,
    'topic' => $topic,
    'showSubject' => false,
    'subject' => (string) $topic['subject'],
    'bodyEditor' => Textbox::textBox('communityEditPost', 'body', $body, 10, 50000),
    'action' => '/community/post/' . $postId . '/edit/',
    'csrfKey' => 'community_token',
    'backUrl' => $backUrl,
    'csrfToken' => $csrfToken,
    'error' => $error,
    'attachmentsEnabled' => AttachmentService::isEnabled(),
    'attachmentMaxMb' => AttachmentService::maxSizeMb(),
    'attachmentMaxCount' => AttachmentService::maxPerPost(),
    'existingAttachments' => $attachmentService->forEntity(AttachmentService::TYPE_FORUM_POST, $postId),
]));
