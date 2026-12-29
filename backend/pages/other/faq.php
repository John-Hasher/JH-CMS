<?php
declare(strict_types=1);

use JH\DB\Dbexec;
use JH\Page\SitePages;
use JH\Page\ViewFormat;
use JH\Theme\View;

$db = new Dbexec();
SitePages::ensure($db);
$index = SitePages::faqIndex($db);

$legacyHtml = null;
if ($index['categories'] === []) {
    $legacy = SitePages::legacy('faq');
    if ($legacy !== '') {
        $legacyHtml = ViewFormat::formatContent($legacy);
    }
}

$html = View::render('other/faq.latte', [
    'title'        => lang()->trans('faq', [], 'common'),
    'blocktitle'   => lang()->trans('faq', [], 'common'),
    'icon'         => 'bi bi-question-circle-fill',
    'topQuestions' => $index['top'],
    'categories'   => $index['categories'],
    'legacyHtml'   => $legacyHtml,
]);
if (\JH\Http::isCacheableGuest()) {
    \JH\Http::cachedPublicResponse($html, 'text/html; charset=utf-8', 120);
}
\JH\Http::response($html);
