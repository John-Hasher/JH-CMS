<?php
declare(strict_types=1);

namespace JH\Torrent;

use JH\DB\Dbexec;
use JH\Common\Config;
use JH\Language;
use JH\Init\Init;
use JH\Search\Search;
use JH\Common\Time;
use JH\Log;

class Scrape
{
    /** Max trackers scraped per torrent. */
    private const int MAX_TRACKERS = 10;

    /** Scraper accepts at most 64 hashes per request. */
    private const int HASHES_PER_REQUEST = 64;

    public int $seed = 0;
    public int $leech = 0;
    public int $tid = 0;
    public string $infohash = '';
    public array $result = [];
    public array $error = [];
    private \JH\Cache\Cache $cache;
    private array $config;

    public function __construct()
    {
        $this->config = Config::siteConfig();
        $this->cache  = Init::cache();
    }

    private function t(string $key, array $params = []): string
    {
        return Language::service()->trans($key, $params, 'torrent');
    }

    /**
     * Accepts ['udp://..', ...] or [['udp://..'], ...] and returns a flat list of non-empty strings.
     */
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

    /**
     * Scrape one torrent. Returns true only when a tracker really answered for this hash.
     * On failure the stored seeders/leechers are NOT touched.
     */
    public function run(string $infohash, array $tracker, int $id = 0, bool $update = true): bool
    {
        $this->error  = [];
        $this->result = [];
        $this->seed   = 0;
        $this->leech  = 0;
        $this->tid    = $id;

        $infohash = strtolower(trim($infohash));
        $trackers = $this->flatten($tracker);

        if (!preg_match('/^[a-f0-9]{40}$/', $infohash) || !$trackers) {
            $this->error[] = $this->t('scrape.inputs.missing');
            $this->logerror('Scrape skipped: invalid info hash or no trackers', ['torrent_id' => $id, 'infohash' => $infohash]);
            return false;
        }
        $this->infohash = $infohash;

        $list = $this->optimizeTrackers(
            $trackers,
            $this->flatten($this->config['dead_announce_list'] ?? []),
            $this->flatten($this->config['announce_list'] ?? []),
            self::MAX_TRACKERS
        );

        $scraper = new Scraper();
        try {
            $result = $scraper->scrape($infohash, $list, timeout: 2);
        } catch (\Throwable $e) {
            $this->error[] = $e->getMessage();
            $this->logerror('Scraper threw an exception', null, 'error');
            return false;
        }
        $this->error = array_merge($this->error, (array) $scraper->getErrors());

        $result = \is_array($result) ? array_change_key_case($result, CASE_LOWER) : [];
        $row    = $result[$infohash] ?? null;

        // No tracker answered: keep the stored counts instead of writing zeros
        if (!\is_array($row) || !isset($row['seeders'], $row['leechers'])) {
            $this->error[] = $this->t('scrape.failed.hash', ['%hash%' => $infohash]);
            $this->logerror('No tracker returned data for this hash');
            return false;
        }

        $this->result[] = $result;
        $this->seed     = max(0, (int) $row['seeders']);
        $this->leech    = max(0, (int) $row['leechers']);

        if ($update && $id > 0) {
            $this->update($id, $this->seed, $this->leech);
        }
        return true;
    }

    /**
     * Flat list of tracker URLs. The Scraper class builds the /scrape URL itself,
     * so announce URLs are returned untouched.
     */
    public function trackers(array|bool $trackers): array
    {
        $src = ($this->config['insert_announce'] || !\is_array($trackers))
            ? ($this->config['announce_list'] ?? [])
            : $trackers;

        return $this->flatten((array) $src);
    }

    /**
     * Scrape many hashes at once and store the results in batched SQL, Redis, and Manticore calls.
     * Hashes are the v1 info_hash values saved in the torrents table.
     *
     * @param array<string, int> $hashToId Optional pre-resolved lowercase info_hash => torrent id map
     */
    public function multiScrape(array $infohash, array $trackers, array $hashToId = []): void
    {
        $hashes = array_values(array_unique(array_map(
            fn($h) => \is_string($h) ? strtolower(trim($h)) : '',
            $infohash
        )));
        $hashes   = array_values(array_filter($hashes, fn($h) => (bool) preg_match('/^[a-f0-9]{40}$/', $h)));
        $trackers = $this->flatten($trackers);

        if (!$hashes || !$trackers) {
            return;
        }

        $normalizedMap = [];
        foreach ($hashToId as $ih => $tid) {
            $k = strtolower(trim((string) $ih));
            if ($k !== '' && (int) $tid > 0) {
                $normalizedMap[$k] = (int) $tid;
            }
        }

        $db     = new Dbexec();
        $search = new Search();
        $anyUpdated = false;

        foreach (array_chunk($hashes, self::HASHES_PER_REQUEST) as $chunk) {
            try {
                $res = (new Scraper())->scrape($chunk, $trackers);
            } catch (\Throwable $e) {
                $this->error[] = $e->getMessage();
                $this->logerror('multiScrape batch failed', ['hashes' => \count($chunk)], 'error');
                $this->error = [];
                continue;
            }
            if (!\is_array($res) || $res === []) {
                continue;
            }

            $parsed = [];
            $missingHashes = [];
            foreach ($res as $ih => $d) {
                $ih = strtolower((string) $ih);
                if (!isset($d['seeders'], $d['leechers'])) {
                    continue;
                }
                $parsed[$ih] = [
                    'seeders'  => max(0, (int) $d['seeders']),
                    'leechers' => max(0, (int) $d['leechers']),
                ];
                if (!isset($normalizedMap[$ih])) {
                    $missingHashes[] = $ih;
                }
            }

            if ($parsed === []) {
                continue;
            }

            if ($missingHashes !== []) {
                $in = implode(',', array_fill(0, \count($missingHashes), '?'));
                $found = $db->run(
                    "SELECT id, LOWER(info_hash) AS ih FROM torrents WHERE info_hash IN ({$in})",
                    $missingHashes,
                    'ALL'
                ) ?: [];
                foreach ($found as $r) {
                    $ih = strtolower((string) ($r['ih'] ?? ''));
                    $tid = (int) ($r['id'] ?? 0);
                    if ($ih !== '' && $tid > 0) {
                        $normalizedMap[$ih] = $tid;
                    }
                }
            }

            $updates = [];
            foreach ($parsed as $ih => $counts) {
                $tid = $normalizedMap[$ih] ?? 0;
                if ($tid > 0) {
                    $updates[$tid] = $counts;
                }
            }

            if ($updates === []) {
                continue;
            }

            $now = Time::datetimeNow();
            $seedCases = [];
            $leechCases = [];
            $seedParams = [];
            $leechParams = [];
            $ids = array_keys($updates);
            foreach ($updates as $tid => $counts) {
                $seedCases[] = 'WHEN ? THEN ?';
                $seedParams[] = $tid;
                $seedParams[] = $counts['seeders'];
                $leechCases[] = 'WHEN ? THEN ?';
                $leechParams[] = $tid;
                $leechParams[] = $counts['leechers'];
            }
            $idPlaceholders = implode(',', array_fill(0, \count($ids), '?'));
            $sql = 'UPDATE `torrents` SET `last_action` = ?, '
                . '`seeders` = CASE `id` ' . implode(' ', $seedCases) . ' END, '
                . '`leechers` = CASE `id` ' . implode(' ', $leechCases) . ' END '
                . "WHERE `id` IN ({$idPlaceholders})";

            $ok = $db->run($sql, [$now, ...$seedParams, ...$leechParams, ...$ids], 'STATUS');
            if (!$ok) {
                continue;
            }

            $anyUpdated = true;
            $this->cache->deleteMany(array_map(static fn(int $tid): string => "torrents_{$tid}", $ids));

            $peerBatch = [];
            foreach ($updates as $tid => $counts) {
                $peerBatch[] = [
                    'id'       => $tid,
                    'seeders'  => $counts['seeders'],
                    'leechers' => $counts['leechers'],
                ];
            }
            $search->updatePeersBatch($peerBatch);
            TorrentHealth::recordBatch($updates, $db);
        }

        if ($anyUpdated) {
            try {
                \JH\Cache\TaggedCache::invalidateTags(['torrents.list']);
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Scrape the torrents that were tried longest ago. Returns how many were picked.
     * Only v1/hybrid torrents, because multiScrape() uses the v1 info_hash column.
     */
    public static function runBatch(int $limit = 640): int
    {
        $db = new Dbexec();

        $rows = $db->run(
            "SELECT id, info_hash FROM torrents
             WHERE del = 'no' AND protocol IN ('v1', 'hybrid')
             ORDER BY last_scrape_try ASC
             LIMIT " . max(1, $limit)
        )->fetchAll(\PDO::FETCH_ASSOC);

        if (!$rows) {
            return 0;
        }

        // Mark as tried BEFORE scraping, so a crash or dead trackers can't bring the same rows back first.
        $ids = array_map('intval', array_column($rows, 'id'));
        $in  = implode(',', array_fill(0, \count($ids), '?'));
        $db->run("UPDATE torrents SET last_scrape_try = NOW() WHERE id IN ({$in})", $ids, 'STATUS');

        $hashToId = [];
        foreach ($rows as $row) {
            $ih = strtolower(trim((string) ($row['info_hash'] ?? '')));
            if ($ih !== '') {
                $hashToId[$ih] = (int) $row['id'];
            }
        }

        $scrape = new self();
        $scrape->multiScrape(array_keys($hashToId), $scrape->trackers(false), $hashToId);

        return \count($rows);
    }

    /**
     * Remove blacklisted trackers, then top up from the whitelist. All lists are flat arrays of URLs.
     * Announce and scrape URLs of the same tracker count as equal.
     */
    public function optimizeTrackers(array $currentTrackers, array $blacklist, array $whitelist, ?int $maxTrackers = null): array
    {
        $normalize = function (string $tracker): string {
            $tracker = trim(strtolower($tracker));
            $parsed  = parse_url($tracker);

            if (!$parsed || !isset($parsed['scheme'], $parsed['host'])) {
                return $tracker;
            }

            $scheme = $parsed['scheme'];
            $host   = $parsed['host'];
            $port   = $parsed['port'] ?? ($scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 0));

            // UDP paths are meaningless
            if ($scheme === 'udp') {
                return "{$scheme}://{$host}:{$port}";
            }

            // HTTP: ignore a trailing slash and treat /scrape like /announce
            $path = rtrim($parsed['path'] ?? '', '/');
            $path = preg_replace('~/scrape(?=(?:\.php)?$)~', '/announce', $path);
            return "{$scheme}://{$host}:{$port}{$path}";
        };

        $blacklisted = [];
        foreach ($blacklist as $item) {
            $blacklisted[$normalize($item)] = true;
        }

        // 1. Drop blacklisted and duplicate trackers
        $active   = [];
        $included = [];
        foreach ($currentTrackers as $tracker) {
            $n = $normalize($tracker);
            if (!isset($blacklisted[$n]) && !isset($included[$n])) {
                $active[]      = $tracker; // keep the original formatting
                $included[$n]  = true;
            }
        }

        if ($maxTrackers !== null) {
            $active = \array_slice($active, 0, $maxTrackers);
        }

        // 2. Fill free slots from the whitelist
        foreach ($whitelist as $white) {
            if ($maxTrackers !== null && \count($active) >= $maxTrackers) {
                break;
            }
            $n = $normalize($white);
            if (!isset($blacklisted[$n]) && !isset($included[$n])) {
                $active[]     = $white;
                $included[$n] = true;
            }
        }

        return $active;
    }

    public function update(int $id, int $seed, int $leech): bool
    {
        if ($id <= 0) {
            return false;
        }

        $r = (new Dbexec())->run(
            "UPDATE `torrents` SET `last_action` = ?, `seeders` = ?, `leechers` = ? WHERE `id` = ?",
            [Time::datetimeNow(), $seed, $leech, $id],
            "STATUS"
        );

        if ($r) {
            $this->cache->reset("torrents_{$id}");
            (new Search())->updatePeers($id, $seed, $leech);
            TorrentHealth::record($id, $seed, $leech);
        }

        if (!$r) {
            $this->error[] = "database update failed for torrent {$id}";
            $this->logerror('Database update failed', ['torrent_id' => $id, 'seeders' => $seed, 'leechers' => $leech], 'error');
        }

        return (bool) $r;
    }

    private static ?Log $log = null;

    /** One shared Log instance, because Log caches its file handlers. Swap in your own shared instance if you have one. */
    private function log(): Log
    {
        return self::$log ??= new Log();
    }

    /**
     * Write a failure to the "scrape" channel (<LOG_LOC>/scrape/scrape-YYYY-MM-DD.log).
     * Called only when a scrape really failed, so a dead tracker among working ones doesn't fill the log.
     * Logging must never break scraping, so any logger failure is swallowed.
     *
     * @param array|null $context defaults to the current torrent id and hash
     * @param string     $level   'warning' or 'error'
     */
    private function logerror(string $message, ?array $context = null, string $level = 'warning'): void
    {
        $context ??= array_filter(
            ['torrent_id' => $this->tid ?: null, 'infohash' => $this->infohash ?: null],
            fn($v) => $v !== null
        );

        if ($this->error) {
            $context['errors'] = array_values(array_unique(
                array_map(fn($e) => \is_string($e) ? $e : json_encode($e), $this->error)
            ));
        }

        try {
            match ($level) {
                'error' => $this->log()->error('scrape', $message, $context),
                default => $this->log()->warning('scrape', $message, $context),
            };
        } catch (\Throwable) {
        }
    }
}
