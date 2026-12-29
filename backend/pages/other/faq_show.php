<?php
declare(strict_types=1);

use JH\Comment\CommentService;
use JH\Common\Config;
use JH\Common\Textbox;
use JH\DB\Dbexec;
use JH\Http;
use JH\Misc\Misc;
use JH\Page\FaqVotes;
use JH\Page\SitePages;
use JH\Page\ViewFormat;
use JH\Theme\View;

$id = (int) Http::attribute('id', 0);
if ($id < 1) {
    Misc::showError();
}

$db = new Dbexec();
SitePages::ensure($db);

$canManage = permission('staff.faq.manage');
$faq = SitePages::faqById($db, $id, $canManage);
if ($faq === null) {
    Misc::showError();
}

if ($faq['visible'] === 'yes' && $faq['category_visible'] === 'yes' && !\JH\Security\BotDetector::isBot()) {
    $db->run('UPDATE guide_pages SET views = views + 1 WHERE id = ?', [$id]);
    $faq['views'] = (int) $faq['views'] + 1;
}

$userId = (int) (Http::getSession('CURUSER')['id'] ?? 0);
$voteSummary = (new FaqVotes($db))->summary($id, $userId);
$votesEnabled = Config::featureEnabled('votes_enabled');
$commentsOpen = Config::featureEnabled('comments_enabled')
    && $faq['visible'] === 'yes'
    && $faq['category_visible'] === 'yes';

$cPgt = 'f';
$siteUrl = rtrim((string) (Config::siteConfig()['SITEURL'] ?? ''), '/');
$shareUrl = $siteUrl . '/faq/show/' . $id . '/';

$html = View::render('other/faq_show.latte', [
    'title'        => $faq['title'] . ' — ' . lang()->trans('faq', [], 'common'),
    'faq'          => $faq,
    'answerHtml'   => ViewFormat::formatContentCached((string) $faq['body'], 'faq', 900),
    'bbtag'        => ViewFormat::formatContentCached("[faq={$id}]", 'faqtag', 900),
    'shortcode'        => "[faq={$id}]",
    'shareUrl'         => $shareUrl,
    'widgetUrl'        => $siteUrl . '/widget/faq/' . $id . '.png',
    'canExternalShare' => $faq['visible'] === 'yes' && $faq['category_visible'] === 'yes',
    'canManage'    => $canManage,
    'votesEnabled' => $votesEnabled,
    'votes'        => $voteSummary,
    'commentsOpen' => $commentsOpen,
    'commentBox'   => $commentsOpen ? Textbox::textBox('comment', 'cbody', '', 5, 350) : '',
    'cPid'         => $id,
    'cPg'          => '1',
    'cPgt'         => $cPgt,
    'cTpg'         => (new CommentService($db))->pages($cPgt, $id),
]);
if (Http::isCacheableGuest()) {
    Http::cachedPublicResponse($html, 'text/html; charset=utf-8', 120);
}
Http::response($html);
