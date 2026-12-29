<?php
use JH\Http;
use JH\Misc\Misc;
use JH\Theme\View;
$CURUSER = Http::getSession('CURUSER');
$site_config = JH\Common\Config::siteConfig();
if(permission('blog.view')){
    $view = '';
    $blog = new JH\Blog\Blog("NEWS",FALSE,12);
    if($blog->getTotal() > 0){
        $blog->setPage(1);
        $view = $blog->viewNews();
        //$blog->pagination($url);
    }
    Http::response(View::render('blog/home.latte', [
        'blog' => $view,
        'rssEnabled' => JH\Common\Config::featureEnabled('rss_enabled'),
    ]));
}else{
    Misc::showError(lang()->trans('error',domain:'error'),lang()->trans('denied',domain:'error'));
}
