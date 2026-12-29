<?php
use JH\Http;
use JH\Theme\Template as T;
T::beginBlock(lang()->trans('navigation',[],'blocks'));
$CURUSER = Http::getSession('CURUSER');
echo "<div id='navigate' class='bMenu'><ul>";
echo "<li><a href='/home/'>".lang()->trans('home',[],'common')."</a></li>";
if (permission('torrents.view') || !JH\Common\Config::siteConfig()["MEMBERSONLY"]){
        echo "<li><a href='/search/'>".lang()->trans('search',[],'common')."</a></li>";
}
echo "<li><a href='/rules/'>".lang()->trans('rules',[],'common')."</a></li>";
echo "<li><a href='/faq/'>".lang()->trans('faq',[],'common')."</a></li>";
echo "</ul></div>";
T::endBlock();
