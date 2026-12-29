<?php
// Shared by the faq and rules pages: renders the staff-edited categories and pages of $guide.
use JH\DB\Dbexec;
use JH\Http;
use JH\Page\SitePages;
use JH\Page\ViewFormat;
use JH\Theme\View;

$guide = (string) Http::attribute('guide', $guide ?? '');
$icons = ['faq' => 'bi bi-question-circle-fill', 'rules' => 'bi bi-journal-check'];

$db = new Dbexec();
SitePages::ensure($db);
$categories = SitePages::guide($db, $guide);
if ($categories === []) {
    // nothing published yet: show the text the site shipped with
    $legacy = SitePages::legacy($guide);
    if ($legacy !== '') {
        $categories = [['id' => 0, 'title' => '', 'pages' => [['id' => 0, 'title' => '', 'body' => $legacy]]]];
    }
}
foreach ($categories as &$category) {
    foreach ($category['pages'] as &$page) {
        $page['html'] = ViewFormat::formatContent($page['body']);
    }
    unset($page);
}
unset($category);

Http::response(View::render('other/guide.latte', [
    'title'      => lang()->trans($guide, [], 'common'),
    'blocktitle' => lang()->trans($guide, [], 'common'),
    'icon'       => $icons[$guide] ?? 'bi bi-file-text',
    'guide'      => $guide,
    'categories' => $categories,
]));
