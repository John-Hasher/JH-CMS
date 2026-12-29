<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Common\MediaMetadata;
use JH\Common\Omdb;
use JH\Common\Tmdb;
use JH\Http;

if (Http::method() !== 'POST') {
    Http::json(['status' => '0', 'error' => 'Method not allowed'], 405);
}
Http::releaseSessionLock();

$rawImdb = trim((string) Http::post('imdb_id', ''));
$rawTitle = trim((string) Http::post('title', ''));
$requestedProvider = strtolower(trim((string) Http::post('provider', '')));

if ($rawImdb === '' && $rawTitle === '') {
    Http::json(['status' => '0', 'error' => 'Enter an IMDb ID or title first.'], 422);
}

$cfg = Config::siteConfig();
$params = [];
if ($rawImdb !== '') {
    $external = \JH\Common\ImdbId::toExternal($rawImdb, 5, 12);
    if ($external === '') {
        Http::json(['status' => '0', 'error' => 'Invalid IMDb ID format.'], 422);
    }
    $params['i'] = $external;
} else {
    $params['t'] = mb_substr($rawTitle, 0, 120);
}

$candidates = [];
if ($requestedProvider === 'tmdb' || $requestedProvider === 'omdb') {
    $candidates[] = $requestedProvider;
} else {
    $primary = MediaMetadata::provider($cfg);
    $candidates[] = $primary;
    $candidates[] = $primary === 'tmdb' ? 'omdb' : 'tmdb';
}

$lastError = 'Media metadata service is not configured.';
foreach ($candidates as $prov) {
    $keyName = $prov === 'tmdb' ? 'tmdb_api_key' : 'omdb_api_key';
    if (trim((string) ($cfg[$keyName] ?? '')) === '') {
        continue;
    }
    try {
        $client = $prov === 'tmdb' ? new Tmdb(config: $cfg) : new Omdb(config: $cfg);
        $data = $client->fetch($params);
        $title = trim((string) ($data['Title'] ?? ''));
        $year = trim((string) ($data['Year'] ?? ''));
        $genres = trim((string) ($data['Genre'] ?? ''));
        $plot = trim((string) ($data['Plot'] ?? ''));
        $director = trim((string) ($data['Director'] ?? ''));
        $actors = trim((string) ($data['Actors'] ?? ''));
        $rating = trim((string) ($data['imdbRating'] ?? ''));
        $poster = trim((string) ($data['Poster'] ?? ''));
        $type = trim((string) ($data['Type'] ?? ''));

        $lines = [];
        if ($title !== '') {
            $lines[] = '[b]' . $title . ($year !== '' ? " ({$year})" : '') . '[/b]';
        }
        if ($genres !== '') {
            $lines[] = '[b]Genre:[/b] ' . $genres;
        }
        if ($rating !== '' && $rating !== 'N/A') {
            $lines[] = '[b]Rating:[/b] ' . $rating . '/10';
        }
        if ($director !== '' && $director !== 'N/A') {
            $lines[] = '[b]Director:[/b] ' . $director;
        }
        if ($actors !== '' && $actors !== 'N/A') {
            $lines[] = '[b]Cast:[/b] ' . $actors;
        }
        if ($plot !== '' && $plot !== 'N/A') {
            $lines[] = "\n" . $plot;
        }

        $tagList = [];
        if ($genres !== '' && $genres !== 'N/A') {
            foreach (explode(',', $genres) as $g) {
                $g = trim($g);
                if ($g !== '') {
                    $tagList[] = $g;
                }
            }
        }

        Http::json([
            'status'   => '1',
            'provider' => $prov,
            'data'     => [
                'title'       => $title,
                'year'        => $year,
                'genres'      => $genres,
                'tags'        => \array_slice($tagList, 0, 8),
                'poster'      => $poster,
                'plot'        => $plot,
                'rating'      => $rating,
                'type'        => $type,
                'director'    => $director,
                'actors'      => $actors,
                'description' => implode("\n", $lines),
            ],
        ]);
    } catch (\Throwable $e) {
        $lastError = $e->getMessage();
    }
}

Http::json(['status' => '0', 'error' => $lastError], 404);
