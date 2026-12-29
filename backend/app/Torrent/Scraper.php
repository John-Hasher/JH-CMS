<?php
declare(strict_types=1);
namespace JH\Torrent;

use JH\Language;

use Amp\Cancellation;
use Amp\Dns;
use Amp\Dns\DnsRecord;
use Amp\Future;
use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request as AmpRequest;
use Amp\Socket;
use Amp\Socket\ConnectContext;
use Amp\Socket\SocketAddress;
use Amp\Socket\SocketConnector;
use Amp\TimeoutCancellation;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use function Amp\async;

class Scraper
{
    /** Ignore tracker responses bigger than this (bytes). */
    private const int MAX_BODY = 1048576;

    /** Max hashes per request (UDP packets can't carry many more). */
    private const int MAX_HASHES = 64;

    private const int DNS_CACHE_TTL = 300;
    private const int MAX_DNS_CACHE = 256;

    /** @var array<string, array{ip: ?string, exp: int}> */
    private static array $dnsCache = [];

    private array $errors = [];
    private array $infohashes = [];
    private int $timeout = 2;
    private ?HttpClientInterface $customClient = null;

    public function __construct(?HttpClientInterface $client = null)
    {
        $this->customClient = $client;
    }

    private function t(string $key, array $params = []): string
    {
        return Language::service()->trans($key, $params, 'torrent');
    }

    /**
     * Scrapes HTTP(S) and UDP trackers.
     *
     * HTTP trackers are queried at the same time and all answers are merged (highest count per field wins).
     * UDP trackers are raced: the first answer is used when every hash has peers. If any hash shows
     * 0 seeders and 0 leechers, the remaining trackers are awaited too and the best counts are returned,
     * because a tracker that doesn't know a torrent answers 0/0 very quickly.
     *
     * Announce or scrape URLs both work. The scrape URL is derived from the announce path (BEP 48).
     *
     * @param array|string $hashes   one or more 40-char hex info hashes (max 64)
     * @param array|string $trackers tracker URLs, flat or nested ([[url], [url]])
     * @param int|null     $max_trackers max trackers to use
     * @param int          $timeout seconds per tracker
     * @param bool         $announce use announce instead of scrape (UDP: first hash only)
     * @return array hash => ['seeders' => int, 'completed' => int, 'leechers' => int]
     */
    public function scrape($hashes, $trackers, ?int $max_trackers = null, int $timeout = 2, bool $announce = false): array
    {
        $this->errors = [];
        $this->infohashes = [];
        $final_result = [];

        $trackers = $this->flatten(\is_array($trackers) ? $trackers : [$trackers]);
        if (!$trackers) {
            $this->errors[] = $this->t('scrape.no.trackers');
            return $final_result;
        }

        $this->timeout = $timeout > 0 ? $timeout : 2;

        try {
            $this->infohashes = $this->normalizeInfohashes($hashes);
        } catch (\RangeException $e) {
            $this->errors[] = $e->getMessage();
            return $final_result;
        }

        $candidates = [];
        $uniqueHosts = [];
        $max_iterations = $max_trackers !== null ? max(0, $max_trackers) : \count($trackers);
        $count = 0;

        foreach (array_unique($trackers) as $tracker) {
            if ($count >= $max_iterations) {
                break;
            }

            $info = parse_url($tracker);
            $protocol = isset($info['scheme']) ? strtolower($info['scheme']) : null;
            $host = $info['host'] ?? null;

            if (empty($protocol) || empty($host) || !TorrentFile::isSafeTrackerUrl($tracker, false)) {
                $this->errors[] = $this->t('scrape.tracker.invalid', ['%tracker%' => $this->safeUrl($tracker)]);
                continue;
            }

            if ($protocol !== 'http' && $protocol !== 'https' && $protocol !== 'udp') {
                $this->errors[] = $this->t('scrape.protocol.unsupported', ['%protocol%' => $protocol, '%host%' => $host]);
                continue;
            }

            $candidates[] = [
                'tracker'  => $tracker,
                'protocol' => $protocol,
                'host'     => $host,
                'port'     => $info['port'] ?? null,
                'path'     => $info['path'] ?? null,
                'query'    => $info['query'] ?? null,
            ];
            $uniqueHosts[$host] = true;
            $count++;
        }

        $resolvedIps = $this->resolvePublicIpsAsync(array_keys($uniqueHosts));
        $http_trackers = [];
        $udp_trackers = [];

        foreach ($candidates as $c) {
            $resolvedIp = $resolvedIps[$c['host']] ?? null;
            if ($resolvedIp === null) {
                $this->errors[] = $this->t('scrape.tracker.invalid', ['%tracker%' => $this->safeUrl($c['tracker'])]);
                continue;
            }
            if ($c['protocol'] === 'udp') {
                $udp_trackers[] = [
                    'host' => $c['host'],
                    'ip'   => $resolvedIp,
                    'port' => $c['port'] ?? 80,
                ];
            } else {
                $http_trackers[] = [
                    'protocol' => $c['protocol'],
                    'host'     => $c['host'],
                    'ip'       => $resolvedIp,
                    'port'     => $c['port'] ?? ($c['protocol'] === 'https' ? 443 : 80),
                    'path'     => $c['path'],
                    'query'    => $c['query'],
                ];
            }
        }

        // Run HTTP(S) and UDP scrapes concurrently when both exist
        if ($http_trackers !== [] && $udp_trackers !== []) {
            $futures = [
                'http' => async(fn(): array => $this->scrapeHttpConcurrent($this->infohashes, $http_trackers, $announce)),
                'udp'  => async(fn(): array => $this->scrapeUdp($this->infohashes, $udp_trackers, $announce)),
            ];
            [$errs, $vals] = Future\awaitAll($futures);
            foreach ($errs as $e) {
                $this->errors[] = $e->getMessage();
            }
            foreach ($vals as $v) {
                if (\is_array($v)) {
                    $final_result = $this->mergeResults($final_result, $v);
                }
            }
        } elseif ($http_trackers !== []) {
            $final_result = $this->mergeResults(
                $final_result,
                $this->scrapeHttpConcurrent($this->infohashes, $http_trackers, $announce)
            );
        } elseif ($udp_trackers !== []) {
            $final_result = $this->mergeResults(
                $final_result,
                $this->scrapeUdp($this->infohashes, $udp_trackers, $announce)
            );
        }

        return $final_result;
    }

    /* ------------------------------------------------------------------ */
    /* Input helpers                                                       */
    /* ------------------------------------------------------------------ */

    /** Accepts ['url', ...] or [['url'], ...] and returns a flat list of non-empty strings. */
    private function flatten(array $list): array
    {
        $out = [];
        foreach ($list as $t) {
            $u = \is_array($t) ? ($t[0] ?? '') : $t;
            if (\is_string($u) && trim($u) !== '') {
                $out[] = trim($u);
            }
        }
        return $out;
    }

    /** Remove the query string (passkeys) before a URL goes into an error message. */
    private function safeUrl(string $url): string
    {
        return preg_replace('/[?#].*$/', '', $url) ?? '';
    }

    /**
     * Resolve many tracker hostnames concurrently using Amp\Dns with 300s memoization and SSRF filtering.
     * @param list<string> $hosts
     * @return array<string, ?string>
     */
    private function resolvePublicIpsAsync(array $hosts): array
    {
        $now = time();
        $results = [];
        $pending = [];
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;

        foreach ($hosts as $host) {
            $clean = strtolower(trim($host, "[] \t\n\r\0\x0B"));
            if ($clean === '' || $clean === 'localhost' || str_ends_with($clean, '.localhost') || str_ends_with($clean, '.local') || str_ends_with($clean, '.internal')) {
                $results[$host] = null;
                continue;
            }
            if (filter_var($clean, FILTER_VALIDATE_IP) !== false) {
                $results[$host] = filter_var($clean, FILTER_VALIDATE_IP, $flags) !== false ? $clean : null;
                continue;
            }
            if (isset(self::$dnsCache[$clean]) && self::$dnsCache[$clean]['exp'] > $now) {
                $results[$host] = self::$dnsCache[$clean]['ip'];
                continue;
            }
            $pending[$host] = async(function () use ($clean, $flags): ?string {
                try {
                    $records = Dns\resolve($clean, null, new TimeoutCancellation((float) $this->timeout));
                } catch (\Throwable) {
                    return null;
                }
                $ips = [];
                foreach ($records as $rec) {
                    if ($rec instanceof DnsRecord) {
                        $ips[] = $rec->getValue();
                    }
                }
                $ips = array_values(array_unique(array_filter($ips, static fn($v): bool => \is_string($v) && $v !== '')));
                if ($ips === []) {
                    return null;
                }
                foreach ($ips as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP, $flags) === false) {
                        return null;
                    }
                }
                return $ips[0];
            });
        }

        if ($pending !== []) {
            [$errs, $vals] = Future\awaitAll($pending);
            foreach ($pending as $host => $_) {
                $clean = strtolower(trim($host, "[] \t\n\r\0\x0B"));
                $ip = isset($vals[$host]) && \is_string($vals[$host]) ? $vals[$host] : null;
                $results[$host] = $ip;
                if (\count(self::$dnsCache) >= self::MAX_DNS_CACHE) {
                    $first = array_key_first(self::$dnsCache);
                    if ($first !== null) {
                        unset(self::$dnsCache[$first]);
                    }
                }
                self::$dnsCache[$clean] = ['ip' => $ip, 'exp' => $now + self::DNS_CACHE_TTL];
            }
        }

        return $results;
    }

    private function normalizeInfohashes($infoHashes): array
    {
        if (!\is_array($infoHashes)) {
            $infoHashes = [$infoHashes];
        }

        $clean = [];
        foreach ($infoHashes as $h) {
            $h = \is_string($h) ? strtolower(trim($h)) : '';
            if (!preg_match('/^[a-f0-9]{40}$/', $h)) {
                $this->errors[] = $this->t('scrape.infohash.invalid', ['%hash%' => $h]);
                continue;
            }
            $clean[$h] = true;
        }
        $clean = array_keys($clean);

        $total = \count($clean);
        if ($total > self::MAX_HASHES || $total < 1) {
            throw new \RangeException($this->t('scrape.infohash.count.invalid', ['%count%' => $total]));
        }

        return $clean;
    }

    /**
     * Combine results of several trackers: the highest count per field wins.
     */
    private function mergeResults(array $into, array $from): array
    {
        foreach ($from as $hash => $d) {
            $hash = strtolower((string) $hash);
            $cur = $into[$hash] ?? ['seeders' => 0, 'completed' => 0, 'leechers' => 0];
            foreach (['seeders', 'completed', 'leechers'] as $k) {
                $cur[$k] = max((int) ($cur[$k] ?? 0), (int) ($d[$k] ?? 0));
            }
            $into[$hash] = $cur;
        }
        return $into;
    }

    /** True when every wanted hash is present and has at least one seeder or leecher. */
    private function allHavePeers(array $result, array $hashes): bool
    {
        foreach ($hashes as $h) {
            $row = $result[$h] ?? null;
            if (!\is_array($row) || ((int) ($row['seeders'] ?? 0) + (int) ($row['leechers'] ?? 0)) === 0) {
                return false;
            }
        }
        return true;
    }

    /* ------------------------------------------------------------------ */
    /* HTTP                                                                */
    /* ------------------------------------------------------------------ */

    private function getPasskey(?string $path): string
    {
        if ($path !== null && preg_match('/[a-z0-9]{32}/i', $path, $m)) {
            return '/' . $m[0];
        }
        return '';
    }

    /** BEP 48: .../announce -> .../scrape. Falls back to <passkey>/scrape. */
    private function scrapePath(?string $path): string
    {
        if (preg_match('~^(.*/)announce([^/]*)$~', (string) $path, $m)) {
            return $m[1] . 'scrape' . $m[2];
        }
        return $this->getPasskey($path) . '/scrape';
    }

    private function announcePath(?string $path): string
    {
        return ($path !== null && $path !== '' && $path !== '/') ? $path : '/announce';
    }

    private function query(?string $existing, array $parts): string
    {
        if ($existing !== null && $existing !== '') {
            array_unshift($parts, $existing);
        }
        return implode('&', $parts);
    }

    /**
     * @return array{0: array<string, string>, 1: array<string, array<string, mixed>>}
     */
    private function buildHttpRequests(array $infohashes, array $trackers, bool $announce): array
    {
        $peer_id = '-SP0054-' . substr(bin2hex(random_bytes(6)), 0, 12);
        $requests = [];
        $tracker_map = [];

        foreach ($trackers as $index => $t) {
            $rawHost = trim((string) $t['host'], '[]');
            $urlHost = str_contains($rawHost, ':') ? "[{$rawHost}]" : $rawHost;
            $base = "{$t['protocol']}://{$urlHost}:{$t['port']}";

            if ($announce) {
                foreach ($infohashes as $hash) {
                    $qs = $this->query($t['query'], [
                        'info_hash=' . rawurlencode(pack('H*', $hash)),
                        'peer_id=' . rawurlencode($peer_id),
                        'port=6881', 'uploaded=0', 'downloaded=0', 'left=1', 'compact=1', 'numwant=0',
                    ]);
                    $key = "announce_{$index}_{$hash}";
                    $requests[$key] = $base . $this->announcePath($t['path']) . '?' . $qs;
                    $tracker_map[$key] = ['type' => 'announce', 'tracker' => $t, 'hash' => $hash];
                }
            } else {
                $parts = [];
                foreach ($infohashes as $hash) {
                    $parts[] = 'info_hash=' . rawurlencode(pack('H*', $hash));
                }
                $key = "scrape_{$index}";
                $requests[$key] = $base . $this->scrapePath($t['path']) . '?' . $this->query($t['query'], $parts);
                $tracker_map[$key] = ['type' => 'scrape', 'tracker' => $t, 'hashes' => $infohashes];
            }
        }

        return [$requests, $tracker_map];
    }

    private function scrapeHttpConcurrent(array $infohashes, array $trackers, bool $announce): array
    {
        if ($this->customClient !== null) {
            return $this->scrapeHttpSymfony($infohashes, $trackers, $announce);
        }

        $ipMap = [];
        foreach ($trackers as $t) {
            $rawHost = strtolower(trim((string) $t['host'], '[]'));
            $ipMap[$rawHost] = (string) $t['ip'];
        }

        $innerConnector = Socket\socketConnector();
        $pinnedConnector = new class($innerConnector, $ipMap) implements SocketConnector {
            public function __construct(
                private readonly SocketConnector $inner,
                private readonly array $ipMap,
            )
            {
            }

            public function connect(SocketAddress|string $uri, ?ConnectContext $context = null, ?Cancellation $cancellation = null): Socket\Socket
            {
                if (\is_string($uri)) {
                    $parsed = parse_url(str_contains($uri, '://') ? $uri : 'tcp://' . $uri);
                    $host = strtolower(trim((string) ($parsed['host'] ?? ''), '[]'));
                    $port = (int) ($parsed['port'] ?? 80);
                    if ($host !== '' && isset($this->ipMap[$host])) {
                        $ip = $this->ipMap[$host];
                        $ipAddr = str_contains($ip, ':') ? "[{$ip}]" : $ip;
                        $uri = "tcp://{$ipAddr}:{$port}";
                    }
                }
                return $this->inner->connect($uri, $context, $cancellation);
            }
        };

        $ampClient = (new HttpClientBuilder())
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory($pinnedConnector)))
            ->followRedirects(0)
            ->retry(0)
            ->build();

        [$requests, $tracker_map] = $this->buildHttpRequests($infohashes, $trackers, $announce);

        $timeout = (float) $this->timeout;
        $futures = [];
        foreach ($requests as $key => $url) {
            $futures[$key] = async(static function () use ($ampClient, $url, $timeout): array {
                $req = new AmpRequest($url, 'GET');
                $req->setTcpConnectTimeout($timeout);
                $req->setTlsHandshakeTimeout($timeout);
                $req->setTransferTimeout($timeout);
                $req->setInactivityTimeout($timeout);
                $req->setBodySizeLimit(self::MAX_BODY);
                $res = $ampClient->request($req, new TimeoutCancellation($timeout));
                return [
                    'status' => $res->getStatus(),
                    'body'   => $res->getBody()->buffer(new TimeoutCancellation($timeout), self::MAX_BODY),
                ];
            });
        }

        [$errs, $vals] = Future\awaitAll($futures);
        $final = [];

        foreach ($tracker_map as $key => $meta) {
            $host = $meta['tracker']['host'];
            if (isset($errs[$key])) {
                $this->errors[] = $this->t('scrape.http.failed', ['%key%' => $host]);
                continue;
            }
            $resp = $vals[$key] ?? null;
            if (!\is_array($resp)) {
                $this->errors[] = $this->t('scrape.tracker.failed', ['%host%' => $host]);
                continue;
            }
            $final = $this->parseHttpTrackerResponse($final, $meta, (int) $resp['status'], (string) $resp['body']);
        }

        return $final;
    }

    private function scrapeHttpSymfony(array $infohashes, array $trackers, bool $announce): array
    {
        $options = [
            'timeout'       => $this->timeout, // idle timeout
            'max_duration'  => $this->timeout, // total time per request
            'max_redirects' => 0,
            // abort oversized responses early instead of downloading them
            'on_progress'   => static function (int $downloaded, int $total): void {
                if ($downloaded > self::MAX_BODY || $total > self::MAX_BODY) {
                    throw new \RuntimeException('response too large');
                }
            },
        ];

        [$requests, $tracker_map] = $this->buildHttpRequests($infohashes, $trackers, $announce);
        $responses = [];
        foreach ($requests as $key => $url) {
            $t = $tracker_map[$key]['tracker'];
            $rawHost = trim((string) $t['host'], '[]');
            $responses[$key] = $this->customClient->request('GET', $url, $options + ['resolve' => [$rawHost => $t['ip']]]);
        }

        $final = [];

        foreach ($responses as $key => $response) {
            $meta = $tracker_map[$key];
            $host = $meta['tracker']['host'];

            try {
                $status = $response->getStatusCode();
                $body = $response->getContent(false); // false: don't throw on 4xx/5xx
            } catch (HttpExceptionInterface $e) {
                // the exception text is not shown: it contains the request URL (and passkey)
                $this->errors[] = $this->t('scrape.http.failed', ['%key%' => $host]);
                continue;
            }

            $final = $this->parseHttpTrackerResponse($final, $meta, $status, $body);
        }

        return $final;
    }

    private function parseHttpTrackerResponse(array $final, array $meta, int $status, string $body): array
    {
        $host = $meta['tracker']['host'];
        if ($status >= 400 || $body === '' || \strlen($body) > self::MAX_BODY) {
            $this->errors[] = $this->t('scrape.tracker.failed', ['%host%' => $host]);
            return $final;
        }

        try {
            $data = $this->bdecode($body);
        } catch (\Throwable $e) {
            $data = null;
        }

        if (!\is_array($data)) {
            $this->errors[] = $this->t('scrape.response.invalid', ['%host%' => $host]);
            return $final;
        }
        if (isset($data['failure reason'])) {
            $this->errors[] = $this->t('scrape.tracker.failed', ['%host%' => $host]);
            return $final;
        }

        if ($meta['type'] === 'announce') {
            if (!isset($data['complete']) && !isset($data['incomplete'])) {
                $this->errors[] = $this->t('scrape.response.invalid', ['%host%' => $host]);
                return $final;
            }
            return $this->mergeResults($final, [$meta['hash'] => $this->peerRow($data)]);
        }

        $files = $data['files'] ?? null;
        if (!\is_array($files)) {
            $this->errors[] = $this->t('scrape.response.invalid', ['%host%' => $host]);
            return $final;
        }

        $parsed = [];
        foreach ($meta['hashes'] as $hash) {
            $f = $files[pack('H*', $hash)] ?? null;
            if (\is_array($f)) {
                $parsed[$hash] = $this->peerRow($f);
            } else {
                $this->errors[] = $this->t('scrape.hash.tracker.invalid', ['%hash%' => $hash, '%host%' => $host]);
            }
        }
        return $this->mergeResults($final, $parsed);
    }

    /** complete/downloaded/incomplete (bencode keys) -> seeders/completed/leechers */
    private function peerRow(array $d): array
    {
        return [
            'seeders'   => max(0, (int) ($d['complete'] ?? 0)),
            'completed' => max(0, (int) ($d['downloaded'] ?? 0)),
            'leechers'  => max(0, (int) ($d['incomplete'] ?? 0)),
        ];
    }

    /**
     * Minimal bencode decoder (depth limited). Throws on malformed input.
     */
    private function bdecode(string $s, int &$p = 0, int $depth = 0): mixed
    {
        if ($depth > 8 || $p >= \strlen($s)) {
            throw new \UnexpectedValueException('bencode');
        }

        $c = $s[$p];

        if ($c === 'i') {
            $e = strpos($s, 'e', $p);
            if ($e === false) {
                throw new \UnexpectedValueException('bencode int');
            }
            $n = (int) substr($s, $p + 1, $e - $p - 1);
            $p = $e + 1;
            return $n;
        }

        if ($c === 'l' || $c === 'd') {
            $p++;
            $out = [];
            while (true) {
                if ($p >= \strlen($s)) {
                    throw new \UnexpectedValueException('bencode end');
                }
                if ($s[$p] === 'e') {
                    $p++;
                    return $out;
                }
                if ($c === 'l') {
                    $out[] = $this->bdecode($s, $p, $depth + 1);
                } else {
                    $k = $this->bdecode($s, $p, $depth + 1);
                    $out[$k] = $this->bdecode($s, $p, $depth + 1);
                }
            }
        }

        if (ctype_digit($c)) {
            $colon = strpos($s, ':', $p);
            if ($colon === false) {
                throw new \UnexpectedValueException('bencode string');
            }
            $len = (int) substr($s, $p, $colon - $p);
            if ($colon + 1 + $len > \strlen($s)) {
                throw new \UnexpectedValueException('bencode length');
            }
            $str = substr($s, $colon + 1, $len);
            $p = $colon + 1 + $len;
            return $str;
        }

        throw new \UnexpectedValueException('bencode token');
    }

    /* ------------------------------------------------------------------ */
    /* UDP                                                                 */
    /* ------------------------------------------------------------------ */

    /**
     * Race all UDP trackers.
     * 1. awaitAny() gives the first tracker that answers.
     * 2. If every wanted hash has peers in that answer, it is returned right away.
     * 3. If any hash shows 0 seeders and 0 leechers (or is missing), awaitAll() waits for the other
     *    trackers (each is limited by the timeout) and the best count per field is returned.
     */
    private function scrapeUdp(array $infohashes, array $trackers, bool $announce): array
    {
        $futures = array_map(
            fn(array $t) => async(fn() => $this->udpWorker($t, $infohashes, $announce)),
            $trackers
        );

        try {
            $first = Future\awaitAny($futures);
        } catch (\Throwable $e) {
            $reasons = $e instanceof \Amp\CompositeException ? $e->getReasons() : [$e];
            foreach ($reasons as $r) {
                $this->errors[] = $r->getMessage();
            }
            $this->errors[] = $this->t('scrape.udp.all.failed', ['%reason%' => \count($reasons)]);
            return [];
        }

        $wanted = $announce ? [$infohashes[0]] : $infohashes;

        if ($this->allHavePeers($first, $wanted)) {
            foreach ($futures as $f) {
                $f->ignore(); // slower trackers are no longer needed
            }
            return $first;
        }

        [$errors, $values] = Future\awaitAll($futures);

        foreach ($errors as $e) {
            $this->errors[] = $e->getMessage();
        }

        $best = [];
        foreach ($values as $v) {
            $best = $this->mergeResults($best, $v);
        }
        return $best;
    }

    /** One UDP tracker (BEP 15). Throws on any failure. */
    private function udpWorker(array $t, array $infohashes, bool $announce): array
    {
        $host = $t['host'];
        $ip = (string) ($t['ip'] ?? $host);
        $connectHost = str_contains($ip, ':') ? "[{$ip}]" : $ip;
        $cancellation = new \Amp\TimeoutCancellation($this->timeout);
        $socket = \Amp\Socket\connect("udp://{$connectHost}:{$t['port']}", cancellation: $cancellation);

        try {
            // 1. connect
            $tid = random_int(0, 2147483647);
            $socket->write("\x00\x00\x04\x17\x27\x10\x19\x80" . pack('N', 0) . pack('N', $tid));
            $resp = $socket->read($cancellation);
            $this->udpCheck($resp, 0, $tid, 16, $host);
            $connection_id = substr($resp, 8, 8);

            $tid2 = random_int(0, 2147483647);

            // 2a. announce (first hash only)
            if ($announce) {
                $hash = $infohashes[0];
                $peer_id = '-SP0054-' . substr(bin2hex(random_bytes(6)), 0, 12);

                $socket->write(
                    $connection_id . pack('N', 1) . pack('N', $tid2)
                    . pack('H*', $hash) . $peer_id
                    . pack('J', 0) . pack('J', 1) . pack('J', 0)      // downloaded, left, uploaded
                    . pack('N', 0) . pack('N', 0)                      // event none, ip default
                    . pack('N', random_int(0, 2147483647))             // key
                    . pack('N', 0)                                     // num_want: only the counts are needed
                    . pack('n', 6881)
                );
                $resp = $socket->read($cancellation);
                $this->udpCheck($resp, 1, $tid2, 20, $host);

                $u = unpack('Nleechers/Nseeders', substr($resp, 12, 8));
                if (!\is_array($u)) {
                    throw new \RuntimeException($this->t('scrape.udp.parse.failed', ['%host%' => $host]));
                }
                return [$hash => ['seeders' => $u['seeders'], 'completed' => 0, 'leechers' => $u['leechers']]];
            }

            // 2b. scrape
            $payload = '';
            foreach ($infohashes as $hash) {
                $payload .= pack('H*', $hash);
            }
            $socket->write($connection_id . pack('N', 2) . pack('N', $tid2) . $payload);
            $resp = $socket->read($cancellation);
            $this->udpCheck($resp, 2, $tid2, 20, $host);

            $out = [];
            $offset = 8;
            foreach ($infohashes as $hash) {
                $chunk = substr($resp, $offset, 12);
                if (\strlen($chunk) < 12) {
                    break; // tracker answered for fewer hashes
                }
                $row = unpack('Nseeders/Ncompleted/Nleechers', $chunk);
                if (!\is_array($row)) {
                    break;
                }
                $out[$hash] = $row;
                $offset += 12;
            }
            return $out;
        } finally {
            $socket->close();
        }
    }

    /** Validate a UDP tracker packet. Throws RuntimeException when it is not what we expect. */
    private function udpCheck(?string $resp, int $action, int $tid, int $minLength, string $host): void
    {
        if ($resp === null || \strlen($resp) < 8) {
            throw new \RuntimeException($this->t('scrape.udp.connection.response.invalid', ['%host%' => $host]));
        }

        $u = unpack('Naction/Ntid', $resp);
        if (!\is_array($u)) {
            throw new \RuntimeException($this->t('scrape.udp.parse.failed', ['%host%' => $host]));
        }

        if ($u['action'] === 3) { // tracker error message
            $msg = preg_replace('/[^\x20-\x7e]/', '', substr($resp, 8, 200));
            throw new \RuntimeException("{$host}: {$msg}");
        }
        if ($u['action'] !== $action || $u['tid'] !== $tid) {
            throw new \RuntimeException($this->t('scrape.udp.transaction.mismatch', ['%host%' => $host]));
        }
        if (\strlen($resp) < $minLength) {
            throw new \RuntimeException($this->t('scrape.udp.parse.failed', ['%host%' => $host]));
        }
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}
