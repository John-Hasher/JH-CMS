<?php

use JH\Common\Config;
use JH\Common\Textbox;
use JH\Http;
use JH\Init\Init;
use JH\Language;
use JH\Misc\Misc;
use JH\Security\InputValidator as V;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\Torrent as TR;
use JH\Torrent\View as TorrentView;
use Symfony\Component\Mime\MimeTypes;

Init::loggedIn();

$lang        = Language::service();
$site_config = Config::siteConfig();
$curuser     = Http::getSession('CURUSER');

if (!permission('torrents.upload')) {
    Misc::showError(message: $lang->trans('not.uploader', domain: 'torrent'));
}

$cat     = new TR\Category();
$csrfKey = 'torrent_file_upload';
$csrf    = new Csrf($csrfKey, 'HTTP_X_CSRF_TOKEN', 1800);
$token   = $csrf->getToken();

$errors   = [];
$step     = 1;
$uploadId = null;

// 1. Step 1: validate the uploaded .torrent and stage it
if (Http::method() === 'POST' && Http::post('upload')) {
    if (!$csrf->verifyRequest()) {
        $errors[] = $lang->trans('csrf.expiry', domain: 'common');
    } elseif (!Http::hasFile('torrent') || !Http::file('torrent')->isValid()) {
        $errors[] = $lang->trans('error.upload.file', domain: 'torrent');
    } else {
        $uploadedFile = Http::file('torrent');
        $f = [
            'tmp_name' => $uploadedFile->getPathname(),
            'name'     => $uploadedFile->getClientOriginalName(),
            'size'     => $uploadedFile->getSize(),
        ];

        $maxSizeBytes = ($site_config['max_torrent_size'] ?? 1) * 1024 * 1024; // MB -> bytes
        $extension    = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
        $allowedMimes = ['application/x-bittorrent', 'application/octet-stream', 'text/plain'];

        if ($f['size'] > $maxSizeBytes) {
            $errors[] = $lang->trans('torrent.size', ['%size%' => $maxSizeBytes], 'torrent');
        } elseif (!is_uploaded_file($f['tmp_name'])) {
            $errors[] = $lang->trans('no.load', domain: 'torrent');
        } elseif ($extension !== 'torrent') {
            $errors[] = $lang->trans('invalid.file', domain: 'torrent');
        } elseif (!in_array((new MimeTypes())->guessMimeType($f['tmp_name']), $allowedMimes, true)) {
            $errors[] = $lang->trans('invalid.file', domain: 'torrent');
        } else {
            $scan = \JH\Security\UploadScanner::scanFile($f['tmp_name'], false);
            if (!$scan['safe']) {
                $errors[] = (string) ($scan['reason'] ?? 'Upload rejected by security scanner.');
            } else {
            $insert = new TR\Insert($f['tmp_name']);
            if (!$insert->status()) {
                $errors = array_merge($errors, $insert->getErrors());
            } else {
                try {
                    $tmpLoc     = Config::folder() . $site_config['IMPORT_LOC'] . 'tmp_torrent';
                    $stagedData = $insert->storeTemp($f, $tmpLoc);
                    $uploadId   = bin2hex(random_bytes(8));

                    $pendingUploads            = Http::getSession('pending_uploads', []);
                    $pendingUploads[$uploadId] = $stagedData;
                    Http::setSession('pending_uploads', $pendingUploads);
                    $step = 2;
                } catch (\RuntimeException $e) {
                    $errors[] = $e->getMessage();
                }
            }
            }
        }
    }
}

// 2. Step 2: validate details and publish the torrent
if (Http::method() === 'POST' && Http::post('complete')) {
    $uploadId       = Http::post('ulid');
    $pendingUploads = Http::getSession('pending_uploads', []);

    if (!$csrf->verifyRequest()) {
        $errors[] = $lang->trans('csrf.expiry', domain: 'common');
        $step     = 2;
    } elseif (empty($uploadId) || empty($pendingUploads[$uploadId]) || !file_exists($pendingUploads[$uploadId]['staged_path'])) {
        $errors[] = $lang->trans('csrf.expiry', domain: 'common');
        $step     = 1;
    } else {
        $stagedPath     = $pendingUploads[$uploadId]['staged_path'];
        $title          = str_replace('.torrent', '', trim(Http::post('title', '')));
        $description    = trim(Http::post('descr', ''));
        $mediaInfoText  = trim((string) Http::post('mediainfo', ''));
        if (Http::hasFile('nfo_file') && Http::file('nfo_file')->isValid()) {
            $nfoFile = Http::file('nfo_file');
            $nfoExt = strtolower((string) pathinfo($nfoFile->getClientOriginalName(), PATHINFO_EXTENSION));
            if ($nfoFile->getSize() <= 262144 && in_array($nfoExt, ['nfo', 'txt', 'log'], true)) {
                $rawNfo = @file_get_contents($nfoFile->getPathname());
                if (is_string($rawNfo) && trim($rawNfo) !== '') {
                    $mediaInfoText = $rawNfo;
                }
            }
        }
        $category    = (int) Http::post('type', 0);
        $searchTags  = trim(Http::post('stags', ''));
        $rawImdb     = (string) Http::post('imdb', '');
        $maxDescrLen = 65535;

        if (empty($title) || !V::checkLength($title, 7, 150)) {
            $errors[] = $lang->trans('e.title', domain: 'torrent');
            $step     = 2;
        } elseif (!$category || !$cat->checkCategory($category)) {
            $errors[] = $lang->trans('select.cat', domain: 'torrent');
            $step     = 2;
        } elseif (empty($description) || !V::checkLength($description, 10, $maxDescrLen)) {
            $errors[] = $lang->trans('e.descr', ['%maxlength%' => number_format($maxDescrLen)], 'torrent');
            $step     = 2;
        } else {
            $imdb = in_array($category, $cat->imdbCategory())
                ? \JH\Common\ImdbId::normalize($rawImdb)
                : '0';
            $searchTags = V::checkLength($searchTags, 3, 120) ? Misc::searchTag($searchTags) : '';

            $file = new TR\Insert($stagedPath);
            if (!$file->status()) {
                $errors = array_merge($errors, $file->getErrors());
                $step   = 2;
            } else {
                $anonAllowed = filter_var($site_config['ANONYMOUSUPLOAD'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $tid = $file->upload([
                    'Descr'     => $description,
                    'MediaInfo' => $mediaInfoText,
                    'Name'      => $title,
                    'Cat'       => $category,
                    'Anon'      => ($anonAllowed && Http::post('annon') === 'yes') ? 'yes' : 'no',
                    'Tags'      => $searchTags,
                    'imdb'      => $imdb,
                ]);

                if ($tid) {
                    @unlink($stagedPath);
                    unset($pendingUploads[$uploadId]);
                    Http::setSession('pending_uploads', $pendingUploads);
                    $csrf->refreshToken();

                    $torrent = new TorrentView((int) $tid);
                    if ($torrent->status) {
                        if (($torrent->torrent['anon'] ?? 'no') !== 'yes') {
                            $curUser = Http::getSession('CURUSER', []);
                            (new \JH\User\FollowService())->notifyFollowers(
                                (int) ($curUser['id'] ?? 0),
                                (string) ($curUser['username'] ?? 'Someone'),
                                'torrent',
                                $title,
                                '/' . ltrim($torrent->url(), '/')
                            );
                        }
                        Http::redirect(Config::siteConfig()['SITEURL'] . "/{$torrent->url()}", 303);
                    }
                    $step = 3; // uploaded, but the torrent page could not be loaded
                }
            }
        }
    }
}

// 3. Staged file info for the step 2 form
$staged = null;
$potentialDuplicates = [];
if ($step === 2 && !empty($uploadId)) {
    $pending = Http::getSession('pending_uploads', [])[$uploadId] ?? null;
    if ($pending) {
        $staged = [
            'name'   => $pending['original_name'],
            'sizeKB' => number_format($pending['size'] / 1024, 2),
        ];
        $potentialDuplicates = TR\Insert::findPotentialDuplicates(
            (string) ($pending['original_name'] ?? ''),
            (int) ($pending['torrent_size'] ?? $pending['size'] ?? 0)
        );
    }
}

// 4. Form defaults (re-filled on validation errors)
$formTitle     = Http::post('title', $staged['name'] ?? '');
$formTags      = Http::post('stags', '');
$formAnon      = Http::post('annon', 'no');
$formMediaInfo = (string) Http::post('mediainfo', '');
$descr         = htmlspecialchars(Http::post('descr', ''));

$uploadRulesRaw = trim((string) ($site_config['UPLOADRULES'] ?? ''));
$uploadRulesHtml = $uploadRulesRaw !== '' ? \JH\Page\ViewFormat::formatContent($uploadRulesRaw) : null;

// 5. Output rendered Latte template
Http::response(View::render('torrent/upload.latte', [
    'title'         => $lang->trans('title.upload', domain: 'torrent'),
    'uploadRules'   => $uploadRulesHtml,
    'step'          => $step,
    'errors'        => $errors,
    'csrfKey'       => $csrfKey,
    'token'         => $token,
    'uploadId'      => $uploadId,
    'staged'              => $staged,
    'potentialDuplicates' => $potentialDuplicates,
    'formTitle'           => $formTitle,
    'formTags'      => $formTags,
    'formAnon'      => $formAnon,
    'formMediaInfo' => $formMediaInfo,
    'anonAllowed' => filter_var($site_config['ANONYMOUSUPLOAD'] ?? false, FILTER_VALIDATE_BOOLEAN),
    'catDropdown' => $step === 2 ? $cat->printCategory('type') : '',
    'descrBox'    => $step === 2 ? Textbox::textBox('upload_complete', 'descr', $descr, 8) : '',
    'imdbJson'    => json_encode($cat->imdbCategory()),
    'startOver'   => $lang->trans('startover.btn'),
]));
