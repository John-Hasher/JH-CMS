<?php

use JH\Http;
use JH\Attachment\AttachmentService;
use JH\Common\Config;
use JH\Common\Time;
use JH\Common\Textbox;
use JH\Community\Forum;
use JH\Community\Polls;
use JH\Community\PostVotes;
use JH\Init\Init;
use JH\Misc\Misc;
use JH\Page\Pagination;
use JH\Page\ViewFormat;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\User\Permissions;

$community = new Forum();
$user = Http::getSession('CURUSER', Config::GUESTS);
$topicId = (int) Http::attribute('topicId', 0);
$requestedSlugId = (string) Http::attribute('topicSlugId', '');
$legacyTopicUrl = (bool) Http::attribute('legacyTopicUrl', false);
$routePage = Http::attribute('topicPage', null);
$topic = $community->topic($topicId);
$forum = $topic ? $community->forum((int) $topic['forumid']) : null;

if (!$community->isEnabled()) {
    Misc::showError(lang()->trans('title', domain: 'community'), lang()->trans('disabled', domain: 'community'), false);
}
if (!$topic || !$forum || !$community->canRead($topic, $user)) {
    if ((int) ($user['id'] ?? 0) <= 0) {
        Init::loggedIn();
    }
    Misc::showError(lang()->trans('title', domain: 'community'), lang()->trans('no.access.topic', domain: 'community'), false);
}
$canManageTopics = Permissions::can($user, 'admin.full') || Permissions::can($user, 'staff.forums.manage');
$canEditTopic = $canManageTopics || Permissions::can($user, 'forum.edit');
$canDeleteTopic = $canManageTopics || Permissions::can($user, 'forum.delete');
$canEditOwnReplies = Permissions::can($user, 'forum.edit');
$currentUserId = (int) ($user['id'] ?? 0);
$topicLocked = ($topic['locked'] ?? 'no') === 'yes';
$openingPostId = (int) ($community->openingPost($topicId)['id'] ?? 0);
$topicSlugId = Forum::topicSlugId((string) $topic['subject'], $topicId);
$pageRequest = $routePage ?? Http::query('page', 1);
$page = $pageRequest === 'last' ? PHP_INT_MAX : max(1, (int) $pageRequest);
$listing = $community->posts($topicId, $page);
if (Http::method() === 'GET' && ($legacyTopicUrl || $requestedSlugId !== $topicSlugId || $routePage === null)) {
    Http::redirect('/community/topic/' . $topicSlugId . '/' . $listing['page'] . '/', 301);
}

$csrf = new Csrf('community_token', 'HTTP_X_CSRF_TOKEN');
$error = null;
$submittedBody = '';
$canWrite = $community->canWrite($topic, $user) && $topic['locked'] !== 'yes';
$quoteId = (int) Http::query('quote', 0);
if (Http::method() === 'GET' && $quoteId > 0 && $canWrite) {
    $quoted = $community->post($quoteId);
    if ($quoted && (int) $quoted['topicid'] === $topicId) {
        $submittedBody = '[quote=' . (int) $quoted['id'] . "]\n\n";
    }
}
if (Http::method() === 'POST') {
    if (!$csrf->verifyRequest()) {
        Http::response(lang()->trans('csrf.invalid', domain: 'community'), 403);
    }
    if ((int) ($user['id'] ?? 0) <= 0) {
        Init::loggedIn();
    }

    $body = Http::post('body', '');
    $submittedBody = is_string($body) ? $body : '';
    $postId = $community->reply($topicId, $user, $submittedBody);
    if ($postId !== false) {
        if (isset($_FILES['attachments']) && is_array($_FILES['attachments'])) {
            (new AttachmentService())->attachUploads(
                AttachmentService::TYPE_FORUM_POST,
                (int) $postId,
                (int) ($user['id'] ?? 0),
                $_FILES['attachments']
            );
        }
        $lastPage = $community->posts($topicId, PHP_INT_MAX)['page'];
        Http::redirect('/community/topic/' . $topicSlugId . '/' . $lastPage . '/#post' . $postId);
    }
    $error = lang()->trans('reply.create.failed', domain: 'community');
}

if (Http::method() !== 'POST') {
    $community->recordView($topicId);
}
$posts = $listing['rows'];
$attachmentService = new AttachmentService();
$attachmentsByPost = $attachmentService->forEntities(AttachmentService::TYPE_FORUM_POST, array_column($posts, 'id'));
JH\User\User::preload(array_column($posts, 'userid'));
$pollIdsByPost = (new Polls())->idsForPosts(array_column($posts, 'id'));
$canCreatePoll = $currentUserId > 0 && Permissions::can($user, 'polls.create');
$topicUrl = '/community/topic/' . $topicSlugId . '/' . $listing['page'] . '/';
try {
    $voteSummary = (new PostVotes())->summary(array_column($posts, 'id'), $currentUserId);
} catch (Throwable) {
    $voteSummary = [];
}
foreach ($posts as &$post) {
    $post['votes'] = $voteSummary[(int) $post['id']] ?? ['up' => 0, 'down' => 0, 'score' => 0, 'mine' => 0];
    $post['can_vote'] = $currentUserId > 0 && (int) $post['userid'] !== $currentUserId;
    $post['quote_url'] = $topicUrl . '?quote=' . (int) $post['id'] . '#reply';
    $post['body_html'] = ViewFormat::formatContent((string) ($post['body'] ?? ''));
    $postId = (int) $post['id'];
    $post['attachments'] = $attachmentsByPost[$postId] ?? [];
    $post['poll_html'] = isset($pollIdsByPost[$postId]) ? ViewFormat::pollWidget($pollIdsByPost[$postId]) : '';
    $post['can_add_poll'] = $canCreatePoll && $postId === $openingPostId && !isset($pollIdsByPost[$postId]);
    $post['add_poll_url'] = '/polls/create/?post=' . $postId;
    // Signatures are shown on every post, so tags that need a database lookup or nest content are dropped.
    $signature = trim((string) preg_replace(Forum::LOOKUP_TAGS, '', (string) ($post['signature'] ?? '')));
    $post['signature_html'] = $signature !== '' ? ViewFormat::formatContent($signature) : '';
    $post['added_time_tag'] = !empty($post['added']) ? Time::timeTag((string) $post['added']) : '';
    $post['edited_time_tag'] = !empty($post['editedat']) && $post['editedat'] !== '0000-00-00 00:00:00'
        ? Time::timeTag((string) $post['editedat'])
        : '';
    $puser = new JH\User\User('id', $post['userid']);
    $post['user'] = ($puser->status()) ? $puser->link() : 'Unknown User';
    $post['user_rep'] = $puser->rep();
    $post['user_status'] = $puser->online(true) ?? '';
    $post['user_avatar'] = $puser->avatar();
    $post['can_report'] = $currentUserId > 0 && (int) $post['userid'] !== $currentUserId;

    $post['is_opening'] = (int) $post['id'] === $openingPostId;
    if ($post['is_opening']) {
        $post['can_edit'] = $canEditTopic;
        $post['edit_url'] = '/community/topic/' . $topicSlugId . '/edit/';
    } else {
        $post['can_edit'] = $canManageTopics
            || ($canEditOwnReplies && $currentUserId > 0 && (int) $post['userid'] === $currentUserId && !$topicLocked);
        $post['edit_url'] = '/community/post/' . (int) $post['id'] . '/edit/';
    }
}
unset($post);
$pagination = new Pagination();
$pagination->set($listing['total'], $community->repliesPerPage(), '/community/topic/' . $topicSlugId . '/', $listing['page']);
$pagination->setPageOneAsSegment(true);
$csrfToken = $csrf->getToken();

Http::response(View::render('community/topic.latte', [
    'title' => $topic['subject'],
    'forum' => $forum,
    'topic' => $topic,
    'topicSlugId' => $topicSlugId,
    'topicUrl' => $topicUrl,
    'posts' => $posts,
    'page' => $listing['page'],
    'totalPages' => $listing['totalPages'],
    'paginationHtml' => $pagination->view(),
    'sharePreview' => ViewFormat::formatContent("[topic={$topicId}]"),
    'canEditTopic' => $canEditTopic,
    'canDeleteTopic' => $canDeleteTopic,
    'canWrite' => $canWrite,
    'replyBox' => Textbox::textBox('communityReply', 'body', $submittedBody, 6, 50000),
    'csrfKey' => 'community_token',
    'csrfToken' => $csrfToken,
    'error' => $error,
    'attachmentsEnabled' => AttachmentService::isEnabled(),
    'attachmentMaxMb' => AttachmentService::maxSizeMb(),
    'attachmentMaxCount' => AttachmentService::maxPerPost(),
    'shareUrl' => rtrim((string) (Config::siteConfig()['SITEURL'] ?? ''), '/') . '/community/topic/' . $topicSlugId . '/1/',
    'widgetUrl' => rtrim((string) (Config::siteConfig()['SITEURL'] ?? ''), '/') . '/widget/topic/' . $topicId . '.png',
    'canExternalShare' => $community->canRead($topic, Config::GUESTS),
]));
