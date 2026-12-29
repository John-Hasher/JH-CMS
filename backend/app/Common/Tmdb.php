<?php
declare(strict_types=1);

namespace JH\Common;

use JH\Cache\Cache;
use JH\Init\Init;
use JH\Log;
use JH\Network\HttpClientFactory;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class Tmdb
{
    private const string BASE_URL = 'https://api.themoviedb.org/3/';
    private const string IMAGE_BASE = 'https://image.tmdb.org/t/p/w500';
    private const array POSTER_TYPES = [
        IMAGETYPE_WEBP => 'webp',
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
    ];
    private const int MAX_POSTER_BYTES = 5242880;
    private const int NEGATIVE_TTL = 300;

    private Cache $cache;
    private HttpClientInterface $http;
    private Log $log;
    private string $apiKey;
    private int $cacheTtl;
    private string $subfolder;

    public function __construct(?Cache $cache = null, ?HttpClientInterface $http = null, ?Log $log = null, ?array $config = null)
    {
        $config ??= Config::siteConfig();
        $this->cache = $cache ?? Init::cache();
        $this->http = $http ?? HttpClientFactory::get();
        $this->log = $log ?? new Log();
        $this->apiKey = trim((string) ($config['tmdb_api_key'] ?? ''));
        $this->cacheTtl = (int) ($config['omdb_cache_ttl'] ?? 86400);
        $this->subfolder = trim((string) ($config['SUBFOLDER'] ?? ''), '/\\');
    }

    /**
     * Fetch TMDB metadata using OMDb-compatible parameters (`i` = IMDb ID, `t` = title)
     * and return an OMDb-compatible normalized array.
     *
     * @param array<string, string|int> $parameters
     * @return array<string, mixed>
     */
    public function fetch(array $parameters): array
    {
        if ($this->apiKey === '') {
            $this->fail('TMDB API key is not configured.');
        }
        if ($this->cacheTtl < 0 || $this->cacheTtl > 2592000) {
            $this->fail('Metadata cache lifetime must be between 0 and 2592000 seconds.');
        }

        $imdbId = trim((string) ($parameters['i'] ?? ''));
        $title = trim((string) ($parameters['t'] ?? ''));

        if ($imdbId !== '') {
            if (ctype_digit($imdbId)) {
                $imdbId = 'tt' . $imdbId;
            }
            if (preg_match('/\Att\d{5,12}\z/i', $imdbId) !== 1) {
                $this->invalid('Invalid IMDb ID for TMDB lookup.');
            }
            $imdbId = strtolower($imdbId);
            $cacheSeed = 'i=' . $imdbId;
        } elseif ($title !== '') {
            $cacheSeed = 't=' . $title . '&y=' . trim((string) ($parameters['y'] ?? ''));
        } else {
            $this->invalid('Provide an IMDb ID or title for TMDB lookup.');
        }

        $key = 'tmdb_' . hash_hmac('sha256', $cacheSeed, $this->apiKey);
        if ($this->cacheTtl > 0) {
            try {
                $cached = $this->cache->get($key);
            } catch (\Throwable) {
                $cached = false;
            }
            if ($cached !== false && \is_array($cached)) {
                if (($cached['Response'] ?? null) === 'False') {
                    $this->fail('TMDB API error: ' . (string) ($cached['Error'] ?? 'Not found'));
                }
                if (($cached['Response'] ?? null) === 'True') {
                    return $this->localizePoster($cached);
                }
            }
        }

        $normalized = $imdbId !== ''
            ? $this->lookupByImdbId($imdbId)
            : $this->lookupByTitle($title, trim((string) ($parameters['y'] ?? '')));

        if ($normalized === null) {
            if ($this->cacheTtl > 0) {
                try {
                    $this->cache->set($key, ['Response' => 'False', 'Error' => 'Media not found on TMDB'], min($this->cacheTtl, self::NEGATIVE_TTL));
                } catch (\Throwable) {
                }
            }
            $this->fail('Media not found on TMDB.');
        }

        if ($this->cacheTtl > 0) {
            try {
                $this->cache->set($key, $normalized, $this->cacheTtl);
            } catch (\Throwable) {
            }
        }

        return $this->localizePoster($normalized);
    }

    private function lookupByImdbId(string $imdbId): ?array
    {
        $find = $this->apiGet('find/' . rawurlencode($imdbId), ['external_source' => 'imdb_id']);

        $movie = $find['movie_results'][0] ?? null;
        if (\is_array($movie) && !empty($movie['id'])) {
            $details = $this->apiGet('movie/' . (int) $movie['id'], ['append_to_response' => 'credits']);
            return $this->mapMovie($details, $imdbId);
        }

        $tv = $find['tv_results'][0] ?? null;
        if (\is_array($tv) && !empty($tv['id'])) {
            $details = $this->apiGet('tv/' . (int) $tv['id'], ['append_to_response' => 'credits,external_ids']);
            return $this->mapSeries($details, $imdbId);
        }

        $ep = $find['tv_episode_results'][0] ?? null;
        if (\is_array($ep) && !empty($ep['show_id'])) {
            $showId = (int) $ep['show_id'];
            $show = $this->apiGet('tv/' . $showId, ['append_to_response' => 'credits,external_ids']);
            return $this->mapEpisode($ep, $show, $imdbId);
        }

        return null;
    }

    private function lookupByTitle(string $title, string $year): ?array
    {
        $query = ['query' => $title];
        if ($year !== '' && ctype_digit($year)) {
            $query['year'] = $year;
        }
        $search = $this->apiGet('search/multi', $query);
        foreach (($search['results'] ?? []) as $item) {
            if (!\is_array($item) || empty($item['id'])) {
                continue;
            }
            $mediaType = (string) ($item['media_type'] ?? '');
            if ($mediaType === 'movie') {
                $details = $this->apiGet('movie/' . (int) $item['id'], ['append_to_response' => 'credits']);
                return $this->mapMovie($details, (string) ($details['imdb_id'] ?? ''));
            }
            if ($mediaType === 'tv') {
                $details = $this->apiGet('tv/' . (int) $item['id'], ['append_to_response' => 'credits,external_ids']);
                return $this->mapSeries($details, (string) ($details['external_ids']['imdb_id'] ?? ''));
            }
        }
        return null;
    }

    /**
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     */
    private function apiGet(string $path, array $query = []): array
    {
        $isBearer = str_contains($this->apiKey, '.') || \strlen($this->apiKey) > 40;
        $headers = ['Accept' => 'application/json'];
        if ($isBearer) {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        } else {
            $query['api_key'] = $this->apiKey;
        }

        try {
            $response = $this->http->request('GET', self::BASE_URL . ltrim($path, '/'), [
                'query'         => $query,
                'headers'       => $headers,
                'timeout'       => 3,
                'max_duration'  => 6,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (TransportExceptionInterface) {
            $this->fail('TMDB request failed due to a connection error.');
        }

        if ($status < 200 || $status >= 300) {
            $this->fail("TMDB request failed with HTTP status {$status}.");
        }

        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->fail('TMDB returned invalid JSON.');
        }

        if (!\is_array($data)) {
            $this->fail('TMDB returned an invalid response.');
        }

        return $data;
    }

    private function mapMovie(array $d, string $imdbId): array
    {
        $credits = \is_array($d['credits'] ?? null) ? $d['credits'] : [];
        $crew = \is_array($credits['crew'] ?? null) ? $credits['crew'] : [];
        $cast = \is_array($credits['cast'] ?? null) ? $credits['cast'] : [];

        $directors = $this->filterCrew($crew, ['Director']);
        $writers = $this->filterCrew($crew, ['Writer', 'Screenplay', 'Story']);
        $actors = array_values(array_filter(array_map(
            static fn($c): string => \is_array($c) ? trim((string) ($c['name'] ?? '')) : '',
            \array_slice($cast, 0, 5)
        )));
        $genres = array_values(array_filter(array_map(
            static fn($g): string => \is_array($g) ? trim((string) ($g['name'] ?? '')) : '',
            \is_array($d['genres'] ?? null) ? $d['genres'] : []
        )));
        $companies = array_values(array_filter(array_map(
            static fn($p): string => \is_array($p) ? trim((string) ($p['name'] ?? '')) : '',
            \array_slice(\is_array($d['production_companies'] ?? null) ? $d['production_companies'] : [], 0, 3)
        )));

        $released = trim((string) ($d['release_date'] ?? ''));
        $year = \strlen($released) >= 4 ? substr($released, 0, 4) : '';
        $runtime = (int) ($d['runtime'] ?? 0);
        $vote = isset($d['vote_average']) && is_numeric($d['vote_average']) && (float) $d['vote_average'] > 0
            ? number_format((float) $d['vote_average'], 1, '.', '')
            : null;
        $posterPath = trim((string) ($d['poster_path'] ?? ''));

        return [
            'Response'     => 'True',
            'Provider'     => 'tmdb',
            'imdbID'       => $imdbId,
            'Title'        => trim((string) ($d['title'] ?? ($d['original_title'] ?? ''))),
            'Year'         => $year,
            'Genre'        => implode(', ', $genres),
            'Type'         => 'movie',
            'Runtime'      => $runtime > 0 ? "{$runtime} min" : '',
            'totalSeasons' => '',
            'Director'     => implode(', ', $directors),
            'Production'   => implode(', ', $companies),
            'Writer'       => implode(', ', $writers),
            'Released'     => $released,
            'Language'     => strtoupper(trim((string) ($d['original_language'] ?? ''))),
            'Actors'       => implode(', ', $actors),
            'Plot'         => trim((string) ($d['overview'] ?? '')),
            'imdbRating'   => $vote,
            'Poster'       => $posterPath !== '' ? self::IMAGE_BASE . $posterPath : '',
            'Season'       => '',
            'Episode'      => '',
        ];
    }

    private function mapSeries(array $d, string $imdbId): array
    {
        $credits = \is_array($d['credits'] ?? null) ? $d['credits'] : [];
        $cast = \is_array($credits['cast'] ?? null) ? $credits['cast'] : [];
        $creators = array_values(array_filter(array_map(
            static fn($c): string => \is_array($c) ? trim((string) ($c['name'] ?? '')) : '',
            \is_array($d['created_by'] ?? null) ? $d['created_by'] : []
        )));
        $actors = array_values(array_filter(array_map(
            static fn($c): string => \is_array($c) ? trim((string) ($c['name'] ?? '')) : '',
            \array_slice($cast, 0, 5)
        )));
        $genres = array_values(array_filter(array_map(
            static fn($g): string => \is_array($g) ? trim((string) ($g['name'] ?? '')) : '',
            \is_array($d['genres'] ?? null) ? $d['genres'] : []
        )));
        $networks = array_values(array_filter(array_map(
            static fn($n): string => \is_array($n) ? trim((string) ($n['name'] ?? '')) : '',
            \array_slice(\is_array($d['networks'] ?? null) ? $d['networks'] : [], 0, 3)
        )));

        $released = trim((string) ($d['first_air_date'] ?? ''));
        $year = \strlen($released) >= 4 ? substr($released, 0, 4) : '';
        $epRuntime = \is_array($d['episode_run_time'] ?? null) && !empty($d['episode_run_time'][0])
            ? (int) $d['episode_run_time'][0]
            : 0;
        $vote = isset($d['vote_average']) && is_numeric($d['vote_average']) && (float) $d['vote_average'] > 0
            ? number_format((float) $d['vote_average'], 1, '.', '')
            : null;
        $posterPath = trim((string) ($d['poster_path'] ?? ''));

        return [
            'Response'     => 'True',
            'Provider'     => 'tmdb',
            'imdbID'       => $imdbId,
            'Title'        => trim((string) ($d['name'] ?? ($d['original_name'] ?? ''))),
            'Year'         => $year,
            'Genre'        => implode(', ', $genres),
            'Type'         => 'series',
            'Runtime'      => $epRuntime > 0 ? "{$epRuntime} min" : '',
            'totalSeasons' => isset($d['number_of_seasons']) ? (string) $d['number_of_seasons'] : '',
            'Director'     => '',
            'Production'   => implode(', ', $networks),
            'Writer'       => implode(', ', $creators),
            'Released'     => $released,
            'Language'     => strtoupper(trim((string) ($d['original_language'] ?? ''))),
            'Actors'       => implode(', ', $actors),
            'Plot'         => trim((string) ($d['overview'] ?? '')),
            'imdbRating'   => $vote,
            'Poster'       => $posterPath !== '' ? self::IMAGE_BASE . $posterPath : '',
            'Season'       => '',
            'Episode'      => '',
        ];
    }

    private function mapEpisode(array $ep, array $show, string $imdbId): array
    {
        $base = $this->mapSeries($show, $imdbId);
        $airDate = trim((string) ($ep['air_date'] ?? ''));
        $stillPath = trim((string) ($ep['still_path'] ?? ($show['poster_path'] ?? '')));
        $vote = isset($ep['vote_average']) && is_numeric($ep['vote_average']) && (float) $ep['vote_average'] > 0
            ? number_format((float) $ep['vote_average'], 1, '.', '')
            : $base['imdbRating'];
        $seriesImdb = trim((string) ($show['external_ids']['imdb_id'] ?? ''));

        return array_merge($base, [
            'Title'      => trim((string) ($ep['name'] ?? $base['Title'])),
            'Type'       => 'episode',
            'Released'   => $airDate !== '' ? $airDate : $base['Released'],
            'Year'       => \strlen($airDate) >= 4 ? substr($airDate, 0, 4) : $base['Year'],
            'Plot'       => trim((string) ($ep['overview'] ?? $base['Plot'])),
            'imdbRating' => $vote,
            'Poster'     => $stillPath !== '' ? self::IMAGE_BASE . $stillPath : $base['Poster'],
            'Season'     => isset($ep['season_number']) ? (string) $ep['season_number'] : '',
            'Episode'    => isset($ep['episode_number']) ? (string) $ep['episode_number'] : '',
            'seriesID'   => $seriesImdb !== '' ? $seriesImdb : null,
        ]);
    }

    /**
     * @param list<array<string, mixed>> $crew
     * @param list<string> $jobs
     * @return list<string>
     */
    private function filterCrew(array $crew, array $jobs): array
    {
        $names = [];
        foreach ($crew as $member) {
            if (!\is_array($member)) {
                continue;
            }
            if (\in_array((string) ($member['job'] ?? ''), $jobs, true)) {
                $name = trim((string) ($member['name'] ?? ''));
                if ($name !== '') {
                    $names[$name] = true;
                }
            }
            if (\count($names) >= 5) {
                break;
            }
        }
        return array_keys($names);
    }

    private function localizePoster(array $data): array
    {
        $urlPrefix = ($this->subfolder === '' ? '' : '/' . $this->subfolder) . '/images/poster/';
        $poster = trim((string) ($data['Poster'] ?? ''));
        if ($poster === '') {
            $data['Poster'] = dirname($urlPrefix, 1) . '/poster-unavailable.svg';
            return $data;
        }
        if (str_starts_with($poster, 'https://image.tmdb.org/')) {
            $data['Poster'] = $this->cachePoster($poster, $urlPrefix);
        }
        return $data;
    }

    private function cachePoster(string $url, string $urlPrefix): string
    {
        $directory = Config::publicFolder() . 'images/poster';
        $name = hash('sha256', $url);
        foreach (self::POSTER_TYPES as $extension) {
            if (is_file($directory . '/' . $name . '.' . $extension)) {
                return $urlPrefix . $name . '.' . $extension;
            }
        }

        try {
            $response = $this->http->request('GET', $url, [
                'timeout'       => 3,
                'max_duration'  => 6,
                'max_redirects' => 0,
            ]);
            if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
                $response->cancel();
                return dirname($urlPrefix, 1) . '/poster-unavailable.svg';
            }
            $body = '';
            foreach ($this->http->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (\strlen($body) > self::MAX_POSTER_BYTES) {
                    $response->cancel();
                    return dirname($urlPrefix, 1) . '/poster-unavailable.svg';
                }
            }
        } catch (TransportExceptionInterface) {
            return dirname($urlPrefix, 1) . '/poster-unavailable.svg';
        }

        $image = @getimagesizefromstring($body);
        $extension = \is_array($image) ? (self::POSTER_TYPES[$image[2]] ?? null) : null;
        if ($extension === null) {
            return dirname($urlPrefix, 1) . '/poster-unavailable.svg';
        }

        if ($extension !== 'gif' && $extension !== 'webp' && function_exists('imagecreatefromstring') && function_exists('imagewebp')) {
            $src = @imagecreatefromstring($body);
            if ($src) {
                imagepalettetotruecolor($src);
                imagealphablending($src, false);
                imagesavealpha($src, true);
                ob_start();
                $ok = @imagewebp($src, null, 82);
                $webp = ob_get_clean();
                if ($ok && \is_string($webp) && $webp !== '' && \strlen($webp) < \strlen($body)) {
                    $body = $webp;
                    $extension = 'webp';
                }
            }
        }

        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            return dirname($urlPrefix, 1) . '/poster-unavailable.svg';
        }
        $target = $directory . '/' . $name . '.' . $extension;
        $temp = @tempnam($directory, 'tmdb_poster_');
        if ($temp !== false) {
            if (@file_put_contents($temp, $body, LOCK_EX) === \strlen($body)) {
                @chmod($temp, 0644);
                @rename($temp, $target);
            }
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
        return is_file($target) ? ($urlPrefix . $name . '.' . $extension) : dirname($urlPrefix, 1) . '/poster-unavailable.svg';
    }

    public function ratingBar(float|int|string|null $rating): ?array
    {
        if (!is_numeric($rating)) {
            return null;
        }
        $value = max(0.0, min(10.0, (float) $rating));
        $pct = round($value * 10, 1);
        $class = match (true) {
            $pct >= 80 => 'rating-great',
            $pct >= 70 => 'rating-good',
            $pct >= 60 => 'rating-ok',
            $pct >= 40 => 'rating-mixed',
            default    => 'rating-poor',
        };
        return [
            'value' => $value,
            'pct'   => $pct,
            'class' => $class,
            'label' => number_format($value, 1) . '/10',
        ];
    }

    private function fail(string $message): never
    {
        $this->log->error('tmdb', $message);
        throw new \RuntimeException($message);
    }

    private function invalid(string $message): never
    {
        $this->log->error('tmdb', $message);
        throw new \InvalidArgumentException($message);
    }
}
