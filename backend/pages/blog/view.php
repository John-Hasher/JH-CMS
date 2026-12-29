<?php

use JH\Attachment\AttachmentService;
use JH\Http;
use JH\Init\Init;
use JH\Misc\Misc;
use JH\Theme\View;
use JH\Common\Textbox;
use JH\Blog\View as BlogView;
use JH\Page\ViewCount;
use JH\Page\ViewFormat;


$curuser = Http::getSession('CURUSER');

// Guard 1: Permission Check
if (!permission('blog.view')) {
    Misc::showError(lang()->trans('access.denied', domain: 'blog'), lang()->trans('no.permission.view', domain: 'blog'));
    exit;
}

// Guard 2: Valid PID Check (digits only)
$pid = (string) Http::attribute('pid', '');
if (!ctype_digit($pid)) {
    Misc::showError();
    exit;
}

$blogpost = new BlogView((int) $pid);

// Guard 3: Post Existence / Visibility Check
if (!$blogpost->status()) {
    Misc::showError();
    exit;
}

$isHidden   = $blogpost->postStatus() === 'hide';
$hasControl = $blogpost->hasControl();

if (($isHidden && !$hasControl) || ($blogpost->isDeleted() && !$blogpost->isMod())) {
    Misc::showError();
    exit;
}

$isPublisher = $blogpost->isPublisher();

// Page views tracking
if (!$isPublisher && $blogpost->postStatus() === 'publish') {
    ViewCount::checkView('blog', $blogpost->id);
}

// Comments setup
$cPgt         = 'b';
$commentsOpen = JH\Common\Config::featureEnabled('comments_enabled') && $blogpost->commentStatus() && $blogpost->postStatus() === 'publish';

// Output rendered Latte template
Http::response(View::render('blog/view.latte', [
    'title'        => 'Blog',
    'blogpost'     => $blogpost,
    'by'           => $blogpost->userInfo(),
    'isHidden'     => $isHidden,
    'hasControl'   => $hasControl,
    'canReport'    => !$isPublisher,
    'bbtag'        => ViewFormat::formatContent("[blog={$blogpost->id}]"),
    'commentsOpen' => $commentsOpen,
    'commentBox'   => $commentsOpen ? Textbox::textBox('comment', 'cbody', '', 5, 350) : '',
    'cPid'         => (int) $blogpost->id,
    'cPg'          => '1',
    'cPgt'         => $cPgt,
    'cTpg'             => (new \JH\Comment\CommentService())->pages($cPgt, $blogpost->id),
    'attachments'      => (new AttachmentService())->forEntity(AttachmentService::TYPE_BLOG, (int) $blogpost->id),
    'shareUrl'         => $blogpost->postUrl(),
    'widgetUrl'        => rtrim((string) (\JH\Common\Config::siteConfig()['SITEURL'] ?? ''), '/') . '/widget/blog/' . (int) $blogpost->id . '.png',
    'canExternalShare' => !$isHidden && !$blogpost->isDeleted(),
]));
