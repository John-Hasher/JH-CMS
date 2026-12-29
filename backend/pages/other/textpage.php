<?php
// Shared by the about, tos, contact and privacy pages: renders the staff-edited text of $slug.
use JH\DB\Dbexec;
use JH\Http;
use JH\Page\SitePages;
use JH\Page\ViewFormat;
use JH\Theme\View;

$slug = (string) Http::attribute('slug', $slug ?? '');
$icons = ['about' => 'bi bi-info-circle-fill', 'tos' => 'bi bi-box2-fill', 'contact' => 'bi bi-envelope-fill', 'privacy' => 'bi bi-shield-shaded'];
$blockTitles = ['tos' => 'tos.full'];

$db = new Dbexec();
SitePages::ensure($db);
$page = SitePages::text($db, $slug);

Http::response(View::render('other/page.latte', [
    'title'      => lang()->trans($slug, [], 'common'),
    'blocktitle' => $page['title'] !== '' ? $page['title'] : lang()->trans($blockTitles[$slug] ?? $slug, [], 'common'),
    'content'    => ViewFormat::formatContent($page['body']),
    'icon'       => $icons[$slug] ?? 'bi bi-file-text',
]));
