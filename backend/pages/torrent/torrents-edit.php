<?php
/// TT John Hasher Edition
/// DO NOT PUBLISH / EDIT WITHOUT MY PERMISSION.

use JH\Common\Config;
use JH\Common\Textbox;
use JH\Http;
use JH\Init\Init;
use JH\Language;
use JH\Misc\Misc;
use JH\Security\InputValidator;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\Torrent\Category;
use JH\Torrent\Control;
use JH\Torrent\View as TorrentView;
use JH\User\User;

Init::loggedIn();

$lang        = Language::service();
$site_config = Config::siteConfig();
$curuser     = Http::getSession('CURUSER');

if (!$curuser || $curuser['id'] <= 0) {
    Misc::showError();
}

$id = Http::attribute('id', 0);
if (!InputValidator::isValidId($id)) {
    Misc::showError();
}

$torrent = new TorrentView($id);
if (!$torrent->status) {
    Misc::showError();
}

$editTorrents = permission('torrents.edit');

if (!$editTorrents && $curuser['id'] != $torrent->uploaderId()) {
    Misc::showError();
}
if (!$editTorrents && $torrent->deleted()) {
    Misc::showError();
}

$csrfKey = 'torrent_edit_csrf';
$csrf    = new Csrf($csrfKey);
$errors  = [];
if (Http::method() === 'POST') {
    if (!$csrf->verifyRequest()) {
        $errors[] = $lang->trans('csrf.expiry', domain: 'common');
    } else {
        $uploader = new User('id', $torrent->uploaderId());
        $url      = $uploader->status() ? $uploader->url() . 'uploads/' : '';
        $action   = new Control($torrent, $curuser);

        if ($action->handlePostRequest()) {
            $csrf->refreshToken();
            if (Http::post('action') === 'edit') {
                Http::redirect(Config::siteConfig()['SITEURL'] . '/' . $torrent->url(), 303);
            }
            if (Http::post('action') === 'delete') {
                if (Http::post('harddel') || !$editTorrents) {
                    Http::redirect(Config::siteConfig()['SITEURL'] . (!empty($url) ? $url : ''), 303);
                }
                Http::redirect(Config::siteConfig()['SITEURL'] . '/' . $torrent->url(), 303);
            }
        } else {
            $errors = $action->getErrors();
        }
    }
}

$catObj = new Category();
$name       = trim(Http::post('name', $torrent->name()));
$searchTags = trim(Http::post('stags', $torrent->searchTags()));
$rawImdb    = (string) ($torrent->torrent['imdb'] ?? '');
$defaultImdb = ($rawImdb !== '' && $rawImdb !== '0') ? $rawImdb : '';
$imdb       = trim((string) Http::post('imdb', $defaultImdb));
$visible    = trim(Http::post('visible', $torrent->torrent['visible'] ?? 'yes'));
$anon       = trim(Http::post('anon', $torrent->torrent['anon'] ?? 'no'));
$descr      = trim(Http::post('descr', $torrent->torrent['descr'] ?? ''));
$mediainfo  = (string) Http::post('mediainfo', (string) ($torrent->torrent['mediainfo'] ?? ''));
$fmtDt = static function (?string $dt): string {
    if ($dt === null || $dt === '') return '';
    $ts = strtotime($dt);
    return $ts !== false ? date('Y-m-d\TH:i', $ts) : '';
};
$featuredUntil  = trim((string) Http::post('featured_until', $fmtDt($torrent->featuredUntil())));
$freeleechUntil = trim((string) Http::post('freeleech_until', $fmtDt($torrent->freeleechUntil())));

Http::response(View::render('torrent/edit.latte', [
    'title'        => $lang->trans('edit.torrent', domain: 'torrent') . ' ' . $torrent->name(),
    't'            => $torrent,
    'errors'       => $errors,
    'editTorrents' => $editTorrents,
    'anonAllowed'  => filter_var($site_config['ANONYMOUSUPLOAD'] ?? false, FILTER_VALIDATE_BOOLEAN),
    'name'         => $name,
    'searchTags'   => $searchTags,
    'imdb'         => $imdb,
    'visible'      => $visible,
    'anon'           => $anon,
    'mediainfo'      => $mediainfo,
    'featuredUntil'  => $featuredUntil,
    'freeleechUntil' => $freeleechUntil,
    'imdbHidden'   => !in_array($torrent->categoryId(), $catObj->imdbCategory()),
    'catDropdown'  => $catObj->printCategory('category', $torrent->categoryId()),
    'descrBox'     => Textbox::textBox('edittorrent', 'descr', $descr, 8),
    'imdbJson'     => json_encode($catObj->imdbCategory()),
    'csrfKey'      => $csrfKey,
    'csrfToken'    => $csrf->getToken(),
]));
