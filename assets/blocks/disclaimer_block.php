<?php
use JH\Theme\Template as T;

$disclaimer = !empty($config['DISCLAIMERON']) ? trim((string) ($config['disclaimer_text'] ?? '')) : '';

if ($disclaimer !== '') {
    T::beginBlock($lang->trans('disclaimer', [], 'blocks'));
    // Admin-written HTML, like the site notice
    echo '<div class="small fg-2">' . $disclaimer . '</div>';
    T::endBlock();
}
