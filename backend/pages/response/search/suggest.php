<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Http;
use JH\Search\Search;

Http::releaseSessionLock();
$siteConfig = Config::siteConfig();
$curuser = Http::getSession('CURUSER', []);
if (!Config::featureEnabled('search_enabled') || (!empty($siteConfig['MEMBERSONLY']) && (int) ($curuser['id'] ?? 0) <= 0)) {
    Http::json([]);
}

$term = trim((string) Http::attribute('term', ''));

// Multi-tag input ("action, comedy, sci"): complete only the last segment and
// skip tags the user has already picked.
$parts   = preg_split('/[,;]/u', $term);
$current = trim((string) array_pop($parts));
$chosen  = array_filter(array_map('trim', $parts), 'strlen');

$data = [];

if (mb_strlen($current) >= 2 && mb_strlen($term) <= 100) {
    if (Config::featureEnabled('torrents_enabled')) {
        // Silent mode: no HTML output on connection errors, safe for AJAX/JSON
        $search = new Search('', '', true);
        if ($search->checkConnection()) {
            foreach ($search->autocompleteTags($current, 10, $chosen) as $tag) {
                $data[] = ['data' => utf8_str($tag)];
            }
        }
    }

    if ($data === []) {
        $seen = [];
        $contentSearch = new \JH\Search\ContentSearch();
        $res = $contentSearch->search($current, [], $curuser, 1, 8);
        if (is_array($res)) {
            foreach ($res['items'] as $item) {
                $title = trim((string) ($item['title'] ?? ''));
                if ($title === '' || isset($seen[strtolower($title)])) {
                    continue;
                }
                $seen[strtolower($title)] = true;
                $data[] = ['data' => utf8_str($title)];
            }
        }
    }
}

// Always answer with valid JSON (an empty list when nothing matches),
// so the front end never waits on an empty response.
Http::json($data);
