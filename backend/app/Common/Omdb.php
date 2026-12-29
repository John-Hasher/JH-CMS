<?php
declare(strict_types=1);

namespace JH\Common;

use JH\Cache\Cache;
use JH\Init\Init;
use JH\Log;
use JH\Network\HttpClientFactory;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class Omdb
{
    private const string URL = 'https://www.omdbapi.com/';
    private const array PARAMETERS = ['i', 't', 's', 'type', 'y', 'plot', 'page', 'Season', 'Episode'];
    private const array POSTER_HOSTS = ['m.media-amazon.com', 'images-na.ssl-images-amazon.com', 'ia.media-imdb.com'];
    private const array POSTER_TYPES = [IMAGETYPE_WEBP => 'webp', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif'];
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
        $this->apiKey = trim($config['omdb_api_key'] ?? '');
        $this->cacheTtl = $config['omdb_cache_ttl'] ?? 86400;
        $this->subfolder = trim($config['SUBFOLDER'] ?? '', '/\\');
    }

    /**
     * Fetch an OMDb JSON response by IMDb ID (i), title (t), or search term (s).
     *
     * @param array<string, string|int> $parameters OMDb query parameters
     * @return array<string, mixed>
     * @throws \InvalidArgumentException for invalid parameters
     * @throws \RuntimeException for configuration, cache, or OMDb failures
     */
    public function fetch(array $parameters): array
    {
        if ($this->apiKey === '') {
            $this->fail('OMDb API key is not configured.');
        }
        if ($this->cacheTtl < 0 || $this->cacheTtl > 2592000) {
            $this->fail('OMDb cache lifetime must be between 0 and 2592000 seconds.');
        }

        foreach ($parameters as $key => $value) {
            if (!in_array($key, self::PARAMETERS, true) || (!is_string($value) && !is_int($value))) {
                $this->invalid('Invalid OMDb query parameter.');
            }
            $parameters[$key] = trim((string) $value);
            if ($parameters[$key] === '') {
                $this->invalid('OMDb query parameters cannot be empty.');
            }
        }
        $identifiers = array_intersect(['i', 't', 's'], array_keys($parameters));
        if (count($identifiers) !== 1) {
            $this->invalid('Provide exactly one OMDb IMDb ID, title, or search term.');
        }
        if (isset($parameters['type']) && !in_array($parameters['type'], ['movie', 'series', 'episode'], true)) {
            $this->invalid('Invalid OMDb result type.');
        }
        if (isset($parameters['plot']) && !in_array($parameters['plot'], ['short', 'full'], true)) {
            $this->invalid('Invalid OMDb plot length.');
        }
        if (isset($parameters['page']) && (!ctype_digit($parameters['page']) || (int) $parameters['page'] < 1 || (int) $parameters['page'] > 100)) {
            $this->invalid('OMDb search page must be between 1 and 100.');
        }

        ksort($parameters);
        $key = 'omdb_' . hash_hmac('sha256', http_build_query($parameters, '', '&', PHP_QUERY_RFC3986), $this->apiKey);
        if ($this->cacheTtl > 0) {
            try {
                $cached = $this->cache->get($key);
            } catch (\RedisException | \MemcachedException) {
                $this->fail('Failed to read the OMDb cache.');
            }
            if ($cached !== false) {
                if (is_array($cached) && ($cached['Response'] ?? null) === 'False') {
                    $this->fail('OMDb API error: ' . (string) ($cached['Error'] ?? 'Unknown API error'));
                }
                if (!is_array($cached) || ($cached['Response'] ?? null) !== 'True') {
                    $this->fail('The cached OMDb response is invalid.');
                }
                return $this->localizePosters($cached);
            }
        }

        try {
            $response = $this->http->request('GET', self::URL, [
                'query' => ['apikey' => $this->apiKey, 'r' => 'json'] + $parameters,
                'headers' => ['Accept' => 'application/json'],
                'timeout' => 3,
                'max_duration' => 6,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (TransportExceptionInterface) {
            if ($this->cacheTtl > 0) {
                try {
                    $this->cache->set($key, ['Response' => 'False', 'Error' => 'Connection error'], min($this->cacheTtl, self::NEGATIVE_TTL));
                } catch (\Throwable) {
                }
            }
            $this->fail('OMDb request failed due to a connection error.');
        }
        if ($status < 200 || $status >= 300) {
            if ($this->cacheTtl > 0) {
                try {
                    $this->cache->set($key, ['Response' => 'False', 'Error' => "HTTP status {$status}"], min($this->cacheTtl, self::NEGATIVE_TTL));
                } catch (\Throwable) {
                }
            }
            $this->fail("OMDb request failed with HTTP status {$status}.");
        }
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->fail('OMDb returned invalid JSON.');
        }
        if (!is_array($data) || !isset($data['Response']) || !in_array($data['Response'], ['True', 'False'], true)) {
            $this->fail('OMDb returned an invalid response.');
        }
        if ($data['Response'] === 'False') {
            $error = is_string($data['Error'] ?? null) ? $data['Error'] : 'Unknown API error';
            $error = str_ireplace([$this->apiKey, rawurlencode($this->apiKey), urlencode($this->apiKey)], '[redacted]', $error);
            $error = substr(str_replace(["\r", "\n"], ' ', $error), 0, 500);
            if ($this->cacheTtl > 0) {
                try {
                    $this->cache->set($key, ['Response' => 'False', 'Error' => $error], min($this->cacheTtl, self::NEGATIVE_TTL));
                } catch (\Throwable) {
                }
            }
            $this->fail('OMDb API error: ' . $error);
        }
        if ($this->cacheTtl > 0) {
            try {
                $stored = $this->cache->set($key, $data, $this->cacheTtl);
            } catch (\RedisException | \MemcachedException) {
                $this->fail('Failed to cache the OMDb response.');
            }
            if (!$stored) {
                $this->fail('Failed to cache the OMDb response.');
            }
        }
        return $this->localizePosters($data);
    }

    private function localizePosters(array $data): array
    {
        if (isset($data['Poster']) && $data['Poster'] !== 'N/A' && $data['Poster'] !== '') {
            if (!is_string($data['Poster'])) {
                $this->fail('OMDb returned an invalid poster URL.');
            }
            $data['Poster'] = $this->cachePoster($data['Poster']);
        }
        if (isset($data['Search']) && is_array($data['Search'])) {
            foreach ($data['Search'] as $index => $item) {
                if (!is_array($item)) {
                    $this->fail('OMDb returned an invalid search result.');
                }
                $data['Search'][$index] = $this->localizePosters($item);
            }
        }
        return $data;
    }

    private function cachePoster(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https'
            || !in_array(strtolower($parts['host'] ?? ''), self::POSTER_HOSTS, true)
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            $this->fail('OMDb returned an untrusted poster URL.');
        }

        $directory = Config::publicFolder() . 'images/poster';
        $name = hash('sha256', $url);
        $urlPrefix = ($this->subfolder === '' ? '' : '/' . $this->subfolder) . '/images/poster/';
        foreach (self::POSTER_TYPES as $extension) {
            if (is_file($directory . '/' . $name . '.' . $extension)) {
                return $urlPrefix . $name . '.' . $extension;
            }
        }

        try {
            $response = $this->http->request('GET', $url, [
                'timeout' => 3,
                'max_duration' => 6,
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                $response->cancel();
                $this->log->error('omdb', "OMDb poster request failed with HTTP status {$status}.");
                return $this->placeholderPoster($urlPrefix);
            }
            $body = '';
            foreach ($this->http->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (strlen($body) > self::MAX_POSTER_BYTES) {
                    $response->cancel();
                    $this->fail('OMDb poster exceeds the maximum size.');
                }
            }
        } catch (TransportExceptionInterface) {
            $this->log->error('omdb', 'OMDb poster request failed due to a connection error.');
            return $this->placeholderPoster($urlPrefix);
        }
        $image = @getimagesizefromstring($body);
        $extension = is_array($image) ? (self::POSTER_TYPES[$image[2]] ?? null) : null;
        if ($extension === null) {
            $this->fail('OMDb returned an invalid poster image.');
        }

        // Prefer resized WebP poster for faster delivery when GD + imagewebp are available
        if ($extension !== 'gif' && $extension !== 'webp' && function_exists('imagecreatefromstring') && function_exists('imagewebp')) {
            $webp = $this->encodeWebpPoster($body, (int) ($image[0] ?? 0), (int) ($image[1] ?? 0));
            if ($webp !== null) {
                $body = $webp;
                $extension = 'webp';
            }
        }
        if (!is_dir($directory)) {
            if (!@mkdir($directory, 0755, true) && !is_dir($directory)) {
                $this->fail('Failed to create the OMDb poster directory.');
            }
            @chmod($directory, 0755);
        }
        $target = $directory . '/' . $name . '.' . $extension;
        $temp = @tempnam($directory, 'poster_');
        if ($temp === false) {
            $this->fail('Failed to create an OMDb poster cache file.');
        }
        try {
            if (@file_put_contents($temp, $body, LOCK_EX) !== strlen($body)) {
                $this->fail('Failed to write the OMDb poster cache file.');
            }
            @chmod($temp, 0644);
            if (!@rename($temp, $target) && !is_file($target)) {
                $this->fail('Failed to store the OMDb poster cache file.');
            }
        } finally {
            if (is_file($temp) && !@unlink($temp)) {
                $this->log->error('omdb', 'Failed to remove a temporary OMDb poster file.');
            }
        }
        return $urlPrefix . $name . '.' . $extension;
    }

    private function encodeWebpPoster(string $rawBytes, int $width, int $height, int $maxWidth = 600): ?string
    {
        if ($width <= 0 || $height <= 0) {
            return null;
        }
        $src = @imagecreatefromstring($rawBytes);
        if (!$src) {
            return null;
        }
        $target = $src;
        try {
            if ($width > $maxWidth) {
                $newW = $maxWidth;
                $newH = max(1, (int) round($height * ($maxWidth / $width)));
                $resized = imagecreatetruecolor($newW, $newH);
                if ($resized !== false) {
                    imagealphablending($resized, false);
                    imagesavealpha($resized, true);
                    imagecopyresampled($resized, $src, 0, 0, 0, 0, $newW, $newH, $width, $height);
                    $target = $resized;
                }
            } else {
                imagepalettetotruecolor($target);
                imagealphablending($target, false);
                imagesavealpha($target, true);
            }
            ob_start();
            $ok = @imagewebp($target, null, 82);
            $webp = ob_get_clean();
            return ($ok && is_string($webp) && $webp !== '' && strlen($webp) < strlen($rawBytes)) ? $webp : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function placeholderPoster(string $urlPrefix): string
    {
        return dirname($urlPrefix, 1) . '/poster-unavailable.svg';
    }

    public function ratingBar(float|int|string|null $rating): ?array
    {
        if (!is_numeric($rating)) {
            return null;                                    // null or "N/A" -> no bar
        }

        $value = max(0.0, min(10.0, (float) $rating));      // clamp to 0-10, e.g. 8.6
        $pct   = round($value * 10, 1);                     // 86.0, rounded to avoid 43.49999...

        $class = match (true) {
            $pct >= 80 => 'rating-great',
            $pct >= 70 => 'rating-good',
            $pct >= 60 => 'rating-ok',
            $pct >= 40 => 'rating-mixed',
            default    => 'rating-poor',
        };

        return [
            'value' => $value,                              // 8.6
            'pct'   => $pct,                                // 86.0
            'class' => $class,                              // rating-great
            'label' => number_format($value, 1) . '/10',    // 8.6/10
        ];
    }

    private function fail(string $message): never
    {
        $this->log->error('omdb', $message);
        throw new \RuntimeException($message);
    }

    private function invalid(string $message): never
    {
        $this->log->error('omdb', $message);
        throw new \InvalidArgumentException($message);
    }
}
