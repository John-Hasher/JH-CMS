<?php
///TT John Hasher Editon - 2021
/// DO NOT PUBLISH / EDIT WITHOUT MY PERMISSION.
///BLOG SYSTEM
use JH\Http;
use JH\Init\Init as IN;
use JH\Misc\Misc;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\Attachment\AttachmentService;
use JH\Blog\Control;
use JH\Common as C;
IN::loggedIn();
$CURUSER = Http::getSession('CURUSER');
$site_config = C\Config::siteConfig();
if(isset($CURUSER) && $CURUSER['blog']=='yes'){
    $title = '';
    $body = '';
    $error = '';
    $cmt = true;
    $canPublishNews = permission('news.publish');
    $news = false;
    $csrfKey = 'blog_create_csrf';
    $csrf = new Csrf($csrfKey);
    if(Http::method() === 'POST'){
        $title = trim((string) Http::post('name', ''));
        $body = trim((string) Http::post('bbody', ''));
        $cmt = !empty(Http::post('cmt', null));
        $news = $canPublishNews && Http::post('news', null) === 'yes';
        if (!$csrf->verifyRequest()) {
            $error = lang()->trans('csrf.expiry', domain: 'common');
        } else {
            $opts= ["title"=>$title,"body"=>$body,"comments"=>$cmt,"news"=>$news];
            $control = new Control();
            $do = $control->addPost($opts);
            if(!$do){
                $error = $control->errorMessages();
            }else{
                if (isset($_FILES['attachments']) && is_array($_FILES['attachments'])) {
                    (new AttachmentService())->attachUploads(
                        AttachmentService::TYPE_BLOG,
                        $control->lastId(),
                        (int) ($CURUSER['id'] ?? 0),
                        $_FILES['attachments']
                    );
                }
                $csrf->refreshToken();
                Http::redirect($control->redirect());
            }
        }
    }
    Http::response(View::render('blog/create.latte', [
        'error'     => $error,
        'blogtitle' => $title,
        'comments'  => $cmt,
        'canPublishNews' => $canPublishNews,
        'newsEnabled' => $news,
        'csrfKey'   => $csrfKey,
        'csrfToken' => $csrf->getToken(),
        'textbox'   => C\Textbox::textBox("blog","bbody",$body, 8, 10000),
        'attachmentsEnabled' => AttachmentService::isEnabled(),
        'attachmentMaxMb'    => AttachmentService::maxSizeMb(),
        'attachmentMaxCount' => AttachmentService::maxPerPost(),
    ]));
}else{
    Misc::showError(lang()->trans('error',domain:'error'), lang()->trans('deny.post',domain:'blog'),false);
}
