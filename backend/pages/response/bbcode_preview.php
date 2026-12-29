<?php
declare(strict_types=1);

use JH\Http;
use JH\Init\Init;
use JH\Page\ViewFormat;

Init::loggedIn(true);
Init::verifyAjaxCsrf();
Http::releaseSessionLock();

$text = (string) Http::post('text', '');
if (strlen($text) > 102400) {
    Http::json(['status' => '0', 'error' => 'Text is too large to preview.'], 422);
}

$html = trim($text) === ''
    ? '<p class="fg-2 fst-italic mb-0">Nothing to preview yet.</p>'
    : ViewFormat::formatContent($text);

Http::json(['status' => '1', 'html' => $html]);
