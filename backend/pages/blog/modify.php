<?php

use JH\Attachment\AttachmentService;
use JH\Blog\Control;
use JH\Blog\View as BlogView;
use JH\Common\Config;
use JH\Common\Textbox;
use JH\Http;
use JH\Init\Init;
use JH\Misc\Misc;
use JH\Security\InputValidator;
use JH\Security\Csrf;
use JH\Theme\View;

Init::loggedIn();

$curuser = Http::getSession('CURUSER');
if (!is_array($curuser) || ($curuser['blog'] ?? '') !== 'yes') {
    Misc::showError(lang()->trans('error', domain: 'error'), lang()->trans('post.failed', domain: 'blog'));
}

if (!permission('blog.view')) {
    Misc::showError(lang()->trans('access.denied', domain: 'blog'), lang()->trans('no.permission.view', domain: 'blog'));
}

$id = Http::attribute('pid');
if (!InputValidator::isValidId($id)) {
    Misc::showError();
}

$blog = new BlogView((int) $id);
if (!$blog->status() || ((int) $curuser['id'] !== $blog->publishedId() && !permission('blog.edit'))) {
    Misc::showError();
}

$control = new Control();
$attachments = new AttachmentService();
$error = '';
$canPublishNews = permission('news.publish');
$newsEnabled = $blog->siteNews();
$csrfKey = 'blog_modify_csrf';
$csrf = new Csrf($csrfKey);

if (Http::method() === 'POST') {
    if (!$csrf->verifyRequest()) {
        $error = lang()->trans('csrf.expiry', domain: 'common');
    } elseif (Http::post('delete')) {
        if ($control->deletePost((int) $id)) {
            $csrf->refreshToken();
            $author = $blog->userInfo();
            Http::redirect(Config::siteConfig()['SITEURL'] . '/user/' . urlencode($author->name()) . '/blog/', 303);
        }
        $error = lang()->trans('delete.failed', domain: 'blog');
    } elseif (Http::post('submit')) {
        if ($canPublishNews) {
            $newsEnabled = Http::post('news') === 'yes';
        }
        $data = [
            'id' => (int) $id,
            'title' => trim((string) Http::post('name', '')),
            'body' => trim((string) Http::post('bbody', '')),
            'status' => Http::post('pstat') === 'yes' ? 'publish' : 'hide',
            'comments' => Http::post('cmt') === 'yes' ? 'yes' : 'no',
            'news' => $newsEnabled ? 'yes' : 'no',
        ];

        $saved = $control->editPost($data);
        $removeIds = is_array(Http::post('remove_attachments')) ? array_map('intval', Http::post('remove_attachments')) : [];
        if ($removeIds !== []) {
            $attachments->deleteByIds(AttachmentService::TYPE_BLOG, (int) $id, $removeIds);
        }
        $uploadRes = ['saved' => 0, 'errors' => []];
        if (isset($_FILES['attachments']) && is_array($_FILES['attachments'])) {
            $uploadRes = $attachments->attachUploads(
                AttachmentService::TYPE_BLOG,
                (int) $id,
                (int) $curuser['id'],
                $_FILES['attachments']
            );
        }
        if ($uploadRes['errors'] !== []) {
            $error = implode(' ', $uploadRes['errors']);
        } elseif ($saved || $removeIds !== [] || $uploadRes['saved'] > 0) {
            $csrf->refreshToken();
            Http::redirect($blog->postUrl(), 303);
        } else {
            $error = $control->errorMessages();
        }
    }
}

Http::response(View::render('blog/modify.latte', [
    'title' => 'Blog',
    'id' => (int) $id,
    'blogTitle' => $blog->title(),
    'commentsEnabled' => $blog->commentStatus(),
    'newsEnabled' => $newsEnabled,
    'canPublishNews' => $canPublishNews,
    'postPublished' => $blog->postStatus() !== 'hide',
    'error' => $error,
    'csrfKey' => $csrfKey,
    'csrfToken' => $csrf->getToken(),
    'textbox' => Textbox::textBox('blogedit', 'bbody', $blog->body(false), 8, 10000),
    'attachmentsEnabled' => AttachmentService::isEnabled(),
    'attachmentMaxMb' => AttachmentService::maxSizeMb(),
    'attachmentMaxCount' => AttachmentService::maxPerPost(),
    'existingAttachments' => $attachments->forEntity(AttachmentService::TYPE_BLOG, (int) $id),
]));
