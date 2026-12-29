<?php
declare(strict_types=1);
namespace JH\Search;

use \JH\Common\Config;
use \JH\DB\Dbexec;
use \JH\Page\Pagination;
use \JH\Cache\Cache;
use \JH\Log;
use \Manticoresearch\Client;
use \Manticoresearch\Table;
use \Manticoresearch\Search as MSearch;
use \Manticoresearch\Exceptions\ResponseException;
use \Manticoresearch\Exceptions\RuntimeException;
use \Manticoresearch\Exceptions\NoMoreNodesException;

/**
 * Manticore-backed torrent search.
 *
 * Requires the tables in search_schema.sql (search_logs, search_queue, saved_searches).
 * IMPORTANT: the index schema changed (hashes are now string attributes, new table
 * options). Re-create the table and re-index: dropAll(); createTable(); addAll();
 *
 * Design note: all query configuration (page, sort, filters, preferences) is stored on
 * this object and applied to a FRESH Manticore Search builder for every query. Nothing
 * leaks between calls, and fallbacks (fuzzy) can rebuild the same query safely.
 */
class Search
{
    public $query, $result, $conn, $page, $error, $paginationview, $status;
    /** "Did you mean ...?" text, set by query() when results are few. */
    public ?string $suggestion = null;

    private $server, $ops, $host, $port, $index, $db, $offset = 0, $sort, $order, $pagination;
    private bool $initOk = false;
    private ?bool $reachable = null;
    /** true (default): names are stored HTML-escaped and highlights use real <i> tags, so legacy
     *  code that prints result rows directly (e.g. TorrentTable) stays safe. false: store raw names,
     *  use markers and escape on output via hits()/nameHtml(). Config key: search_escape_names */
    private bool $escapeNames = true;
    private int $perpage = 25;
    private int $maxResult = 2500;

    /** @var callable[] pending filters applied to the next query */
    private array $filters = [];
    private array $blockedCategories = [];
    private array $hiddenIds = [];

    private array $logBuffer = [];
    private bool $logHooked = false;
    private float $logSampleRate = 1.0;
    private ?string $logUserHash = null;

    private ?Log $log = null;          // lazy-created JH\Log (channel "search")
    private const LOG_CHANNEL = 'search';
    private ?Cache $cache = null;      // lazy-created JH\Cache\Cache (redis/memcached/disk)
    private int $cacheTtlShort = 30;   // autocomplete, facets
    private int $cacheTtlLong  = 600;  // tag cloud, trending

    private const SORT_WHITELIST = ['seeders', 'leechers', 'added', 'size', 'id', 'relevance'];
    private const FILTER_WHITELIST = ['category', 'main_category', 'owner'];
    private const HL_PRE  = '[[hl]]';
    private const HL_POST = '[[/hl]]';

    /** Release-name noise ignored when building "related torrents" queries. */
    private const NOISE = [
        '1080p','720p','480p','2160p','4k','uhd','hdr','x264','x265','h264','h265','hevc','avc',
        'webrip','webdl','web','dl','bluray','bdrip','brrip','hdtv','dvdrip','remux','aac','ac3',
        'dts','ddp5','atmos','proper','repack','internal','multi','dual','the','and','of','a','in'
    ];

    /**
     * Which torrents belong in the index. One definition used by indexing, single-document sync
     * and the consistency check, so they can never disagree.
     */
    private const INDEXABLE = "torrents.publish = 'yes' AND torrents.del = 'no' AND torrents.visible = 'yes' AND torrents.banned = 'no'";

    /** main_category = the parent category, or the category itself when it is a top-level one (parent_id = 0). */
    private const TORRENT_SELECT =
        "SELECT torrents.id AS id, info_hash, info_hash2, torrents.name, tags, size, owner, seeders, leechers,
                UNIX_TIMESTAMP(added) AS added, torrents.category AS category,
                COALESCE(NULLIF(categories.parent_id, 0), torrents.category) AS main_category
         FROM torrents LEFT JOIN categories ON torrents.category = categories.id";

    public function __construct(
        string $sort = '',
        string $order = '',
        bool $silent = false,
        ?int $perPage = null,
        ?int $maxResult = null
    )
    {
        $cfg = Config::siteConfig();
        $this->host  = $cfg['search_host'];
        $this->port  = $cfg['search_port'];
        $this->index = $cfg['search_index'];
        $this->perpage   = $perPage   ?? (int)($cfg['search_per_page']   ?? 25);
        $this->maxResult = $maxResult ?? (int)($cfg['search_max_result'] ?? 2500);
        $this->logSampleRate = (float)($cfg['search_log_sample'] ?? 1.0);
        $this->escapeNames = (bool)($cfg['search_escape_names'] ?? true);

        $this->db = new Dbexec();
        $this->pagination = new Pagination();
        $this->status = false;

        try {
            $this->server = new Client(['host' => $this->host, 'port' => $this->port]);
            $this->conn = new MSearch($this->server);
            $this->ops  = new Table($this->server, $this->index);
            $this->conn->setTable($this->index);
            $this->initOk = true;
        } catch (ResponseException | RuntimeException | NoMoreNodesException $e) {
            $this->error = $e->getMessage();
            $this->logWarning('Search init failed: ' . $e->getMessage(), [
                'host' => (string)$this->host,
                'port' => (int)$this->port,
            ]);
            if (!$silent) {
                echo lang()->trans('search.init.error', [], 'common') . "\n";
            }
        }
    }

    /* ======================================================================
     * Connection / status / monitoring
     * ==================================================================== */

    /**
     * True when Manticore really answers. The client constructor never contacts the server, so a
     * ping is made (once per object) instead of only reporting constructor errors.
     */
    public function checkConnection(): bool
    {
        if (!$this->initOk || !empty($this->error)) {
            return false;
        }
        if ($this->reachable === null) {
            try {
                $this->server->nodes()->status();
                $this->reachable = true;
            } catch (\Throwable $e) {
                $this->error = $e->getMessage();
                $this->reachable = false;
            }
        }
        return $this->reachable;
    }

    public function checkError(): mixed
    {
        return $this->error ?? null;
    }

    public function checkStatus(): bool
    {
        return $this->status;
    }

    /** Returns a fresh, unconfigured Manticore search builder for the index. */
    public function connection(): object
    {
        return $this->fresh();
    }

    /** Read-only Manticore server and configured index status for staff monitoring. */
    public function monitoringInfo(): array
    {
        $info = [
            'host' => (string) $this->host,
            'port' => (int) $this->port,
            'index' => (string) $this->index,
            'connected' => false,
            'serverStatus' => [],
            'indexStatus' => [],
            'error' => $this->checkError(),
            'indexError' => null,
        ];

        if (!$this->initOk) {
            return $info;
        }

        try {
            $info['serverStatus'] = self::monitoringRows($this->server->nodes()->status());
            $info['connected'] = true;
        } catch (\Throwable $error) {
            $info['error'] = $error->getMessage();
            return $info;
        }

        try {
            $info['indexStatus'] = self::monitoringRows($this->ops->status());
        } catch (\Throwable $error) {
            $info['indexError'] = $error->getMessage();
        }

        return $info;
    }

    private static function monitoringRows(mixed $status): array
    {
        if (!\is_array($status)) {
            return [];
        }
        $rows = [];
        foreach ($status as $name => $value) {
            if (!\is_scalar($value) && $value !== null) {
                continue;
            }
            $rows[] = [
                'name' => (string) $name,
                'value' => $value === null ? '' : (\is_bool($value) ? ($value ? 'true' : 'false') : (string) $value),
            ];
        }
        return $rows;
    }

    /**
     * Exact number of documents in the index. Throws when the index cannot be read.
     * cutoff=0 is required: by default Manticore stops counting early (total_relation "gte") and
     * reports 0 for limit(0), which made a fully populated index look empty.
     */
    public function countOrFail(): int
    {
        if (!$this->initOk) {
            throw new \RuntimeException((string) ($this->error ?: 'Search is not initialised'));
        }
        return (int) $this->fresh()->limit(0)->option('cutoff', 0)->get()->getTotal();
    }

    /** Number of documents in the index (0 when it cannot be read; use countOrFail() to tell the difference). */
    public function count(): int
    {
        try {
            return $this->countOrFail();
        } catch (\Throwable $e) {
            $this->logError('count', $e);
            return 0;
        }
    }

    /** Compares indexable torrents in MySQL against documents in the index. Throws if the index is unreadable. */
    public function consistencyCheck(): array
    {
        $row = $this->db->run("SELECT COUNT(*) AS c FROM torrents WHERE " . self::INDEXABLE, [], "FETCH");
        $dbCount = (int) (\is_array($row) ? (array_values($row)[0] ?? 0) : 0);
        $indexCount = $this->countOrFail();
        return [
            'db' => $dbCount,
            'index' => $indexCount,
            'diff' => $dbCount - $indexCount,
            'ok' => $dbCount === $indexCount,
        ];
    }

    /* ======================================================================
     * Index management
     * ==================================================================== */

    /**
     * Creates the index table. Pass a name to create a shadow table for reindexing.
     * Hashes are string ATTRIBUTES (exact match), not full-text fields.
     */
    public function createTable(?string $name = null): void
    {
        $table = $name ? new Table($this->server, $name) : $this->ops;
        $table->create([
            'name'          => ['type' => 'text'],
            'tags'          => ['type' => 'text'],
            'info_hash'     => ['type' => 'string'],
            'info_hash2'    => ['type' => 'string'],
            'added'         => ['type' => 'timestamp'],
            'size'          => ['type' => 'bigint'],
            'owner'         => ['type' => 'int'],
            'seeders'       => ['type' => 'int'],
            'leechers'      => ['type' => 'int'],
            'category'      => ['type' => 'int'],
            'main_category' => ['type' => 'int'],
        ], [
            'min_infix_len' => 2,                  // autocomplete, wildcard, fuzzy, QSUGGEST
            'morphology'    => 'stem_en,stem_ru',  // adjust to your languages
            'html_strip'    => 1,
            'charset_table' => 'non_cjk',
            'blend_chars'   => '-, _, &, +',       // keep "WEB-DL", "c++" searchable as a whole and in parts
        ], true);
    }

    /** Index document built from a DB row. Raw text: escape on output, not on index. */
    private function buildDocument(array $d): array
    {
        return [
            'name'          => $this->escapeNames
                ? htmlspecialchars((string)($d['name'] ?? ''))   // table has html_strip=1, so entities are decoded for matching
                : (string)($d['name'] ?? ''),
            'info_hash'     => strtolower((string)($d['info_hash'] ?? '')),
            'info_hash2'    => strtolower((string)($d['info_hash2'] ?? '')),
            'tags'          => $this->searchTags((string)($d['tags'] ?? '')),
            'added'         => (int)($d['added'] ?? 0),
            'size'          => (int)($d['size'] ?? 0),
            'owner'         => (int)($d['owner'] ?? 0),
            'seeders'       => (int)($d['seeders'] ?? 0),
            'leechers'      => (int)($d['leechers'] ?? 0),
            'category'      => (int)($d['category'] ?? 0),
            'main_category' => (int)($d['main_category'] ?? 0),
        ];
    }

    private function fetchTorrentData(int $i): ?array
    {
        return $this->db->run(
            self::TORRENT_SELECT . " WHERE " . self::INDEXABLE . " AND torrents.id=?",
            [$i],
            "FETCH"
        ) ?: null;
    }

    /** Decodes MySQL JSON tags into a ';' separated string for Manticore. */
    private function searchTags(string $tags): string
    {
        if ($tags === '') {
            return '';
        }
        $decoded = json_decode($tags, true);
        if (\is_array($decoded)) {
            $clean = array_filter(array_map(fn($t) => trim((string)$t), $decoded), 'strlen');
            return implode(';', $clean);
        }
        return '';
    }

    /** Sends documents through the bulk API as REPLACE (safe to re-run). */
    private function bulkReplace(string $table, array $docs): void
    {
        if (!$docs) {
            return;
        }
        $ops = [];
        foreach ($docs as $id => $doc) {
            $ops[] = ['replace' => ['table' => $table, 'id' => (int)$id, 'doc' => $doc]];
        }
        $this->server->bulk(['body' => $ops]);
    }

    /** Streams published torrents into a table using keyset pagination (bounded memory). */
    private function indexInto(string $table, int $batchSize = 500): int
    {
        $lastId = 0;
        $total = 0;
        $limit = max(1, $batchSize);
        do {
            $stmt = $this->db->run(
                self::TORRENT_SELECT . " WHERE " . self::INDEXABLE . " AND torrents.id > ?
                 ORDER BY torrents.id ASC LIMIT {$limit}",
                [$lastId]
            );
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $docs = [];
            foreach ($rows as $d) {
                $docs[(int)$d['id']] = $this->buildDocument($d);
                $lastId = (int)$d['id'];
            }
            $this->bulkReplace($table, $docs);
            $total += \count($docs);
        } while (\count($rows) === $limit);
        return $total;
    }

    public function addAll(): void
    {
        $this->indexInto($this->index);
    }

    /**
     * Full reindex. With $swap=true it builds a shadow table first and then renames it into
     * place (minimal downtime). The swap uses ALTER TABLE ... RENAME, so check that your
     * Manticore version supports it; if not, use $swap=false.
     */
    public function reindexAll(bool $swap = true): int
    {
        if (!$swap) {
            return $this->reindexInPlace();
        }

        $shadow = $this->index . '_new';
        $old    = $this->index . '_old';
        try {
            (new Table($this->server, $shadow))->drop(true);
            $this->createTable($shadow);
            $total = $this->indexInto($shadow);

            (new Table($this->server, $old))->drop(true);
            $this->server->sql("ALTER TABLE {$this->index} RENAME {$old}", true);
            try {
                $this->server->sql("ALTER TABLE {$shadow} RENAME {$this->index}", true);
            } catch (\Throwable $e) {
                // second rename failed: put the live table back so search keeps working
                $this->server->sql("ALTER TABLE {$old} RENAME {$this->index}", true);
                throw $e;
            }
            (new Table($this->server, $old))->drop(true);
            return $total;
        } catch (\Throwable $e) {
            // RENAME unsupported or failed: clean up and rebuild in place (search is incomplete meanwhile)
            $this->logError('reindexAll.swap', $e);
            try {
                (new Table($this->server, $shadow))->drop(true);
            } catch (\Throwable) {
            }
            return $this->reindexInPlace();
        }
    }

    /** Empties the live table and fills it again. Creates the table when it does not exist yet. */
    private function reindexInPlace(): int
    {
        try {
            $this->ops->truncate();
        } catch (\Throwable) {
            $this->createTable();
        }
        return $this->indexInto($this->index);
    }

    /** Adds or replaces one torrent (REPLACE, so it is safe to call again). Throws on failure. */
    public function add(int $i): void
    {
        $this->update($i);
    }

    /**
     * Replaces one torrent. Torrents that are no longer indexable (hidden, banned, deleted,
     * unpublished) are removed from the index instead. Throws on failure.
     */
    public function update(int $i): void
    {
        $d = $this->fetchTorrentData($i);
        if ($d) {
            $this->ops->replaceDocument($this->buildDocument($d), (int)$d['id']);
        } else {
            $this->ops->deleteDocument($i);
        }
    }

    /**
     * Reliable index update for upload / edit / delete code: applies the change now and, if the
     * search server is unavailable, stores it in search_queue so processQueue() retries it.
     * Never throws. Returns true when the index was updated immediately.
     *
     * @param string $action add|update|delete
     */
    public function sync(int $torrentId, string $action = 'update'): bool
    {
        try {
            if (!$this->initOk) {
                throw new \RuntimeException((string) ($this->error ?: 'Search is not initialised'));
            }
            if ($action === 'delete') {
                $this->delete($torrentId);
            } else {
                $this->update($torrentId);
            }
            return true;
        } catch (\Throwable $e) {
            $this->logError('sync', $e);
            $this->enqueue($torrentId, $action);
            return false;
        }
    }

    public function updatePeers(int $id, int $seed, int $leech): void
    {
        $this->ops->updateDocument(['seeders' => $seed, 'leechers' => $leech], $id);
    }

    /**
     * Batch peer update for tracker scrapes.
     * @param array $rows [['id' => 1, 'seeders' => 5, 'leechers' => 2], ...]
     */
    public function updatePeersBatch(array $rows): int
    {
        $n = 0;
        foreach (array_chunk($rows, 500) as $chunk) {
            $ops = [];
            foreach ($chunk as $r) {
                $ops[] = ['update' => [
                    'table' => $this->index,
                    'id'    => (int)$r['id'],
                    'doc'   => ['seeders' => (int)$r['seeders'], 'leechers' => (int)$r['leechers']],
                ]];
            }
            try {
                $this->server->bulk(['body' => $ops]);
                $n += \count($ops);
            } catch (\Throwable $e) {
                $this->logError('updatePeersBatch', $e);
            }
        }
        return $n;
    }

    public function delete(int $i): mixed
    {
        return $this->ops->deleteDocument($i);
    }

    /**
     * Deletes all documents from the search index.
     * If $dataOnly is true only the data is truncated, otherwise the table is dropped.
     */
    public function dropAll(bool $dataOnly = false): mixed
    {
        if ($dataOnly) {
            return $this->ops->truncate();
        }
        return $this->ops->drop(false);
    }

    /* ======================================================================
     * Indexing queue (decouples uploads/edits from search availability)
     * ==================================================================== */

    /** @param string $action add|update|delete */
    public function enqueue(int $torrentId, string $action = 'update'): void
    {
        if (!\in_array($action, ['add', 'update', 'delete'], true)) {
            return;
        }
        try {
            $this->db->run(
                "INSERT INTO search_queue (torrent_id, action, created_at) VALUES (?, ?, NOW())",
                [$torrentId, $action],
                "COUNT"
            );
        } catch (\Throwable $e) {
            $this->logError('enqueue', $e);
        }
    }

    /** Process the queue (run from cron). Collapses repeated actions per torrent. Returns documents processed. */
    public function processQueue(int $limit = 200): int
    {
        if (!$this->initOk) {
            return 0;
        }
        $limit = max(1, $limit);
        $rows = $this->db->run("SELECT id, torrent_id, action FROM search_queue ORDER BY id ASC LIMIT {$limit}")
                         ->fetchAll(\PDO::FETCH_ASSOC);
        if (!$rows) {
            return 0;
        }

        $latest = [];
        foreach ($rows as $r) {
            $latest[(int)$r['torrent_id']] = $r['action'];
        }

        $toDelete = [];
        $toUpsert = [];
        foreach ($latest as $tid => $action) {
            if ($tid <= 0) {
                continue;
            }
            if ($action === 'delete') {
                $toDelete[] = $tid;
            } else {
                $toUpsert[] = $tid;
            }
        }

        $done = 0;
        try {
            if ($toUpsert !== []) {
                $ph = implode(',', array_fill(0, \count($toUpsert), '?'));
                $stmt = $this->db->run(
                    self::TORRENT_SELECT . ' WHERE ' . self::INDEXABLE . " AND torrents.id IN ({$ph})",
                    $toUpsert
                );
                $docs = [];
                $foundIds = [];
                foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $d) {
                    $did = (int) $d['id'];
                    $docs[$did] = $this->buildDocument($d);
                    $foundIds[$did] = true;
                }
                if ($docs !== []) {
                    $this->bulkReplace($this->table, $docs);
                    $done += \count($docs);
                }
                foreach ($toUpsert as $tid) {
                    if (!isset($foundIds[$tid])) {
                        $toDelete[] = $tid;
                    }
                }
            }
            foreach (array_values(array_unique($toDelete)) as $tid) {
                $this->delete($tid);
                $done++;
            }
        } catch (\Throwable $e) {
            $this->logError('processQueue', $e);
            return $done; // keep rows for retry
        }

        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        $ph = implode(',', array_fill(0, \count($ids), '?'));
        $this->db->run("DELETE FROM search_queue WHERE id IN ($ph)", $ids, "COUNT");
        return $done;
    }

    /* ======================================================================
     * Query configuration (stored, applied to a fresh builder per query)
     * ==================================================================== */

    public function perPage(): int
    {
        return $this->perpage;
    }

    public function setPerPage(int $perPage): int
    {
        $this->perpage = max(1, min(100, $perPage));
        if (isset($this->page)) {
            $this->setPage((int) $this->page);
        }
        return $this->perpage;
    }

    public function setPage(int $pn = 1): int
    {
        // Manticore refuses offset + limit beyond max_matches: never go past the last reachable page
        $lastPage = max(1, intdiv($this->maxResult, max(1, $this->perpage)));
        $this->page = min(($pn > 0) ? $pn : 1, $lastPage);
        $this->offset = $this->perpage * ($this->page - 1);
        return $this->offset;
    }

    /**
     * Sort by one or more whitelisted attributes. Use 'relevance' for keyword weight.
     * Defaults to seeders desc, leechers desc.
     */
    public function sort(?array $type = null, ?array $order = null): void
    {
        $type  = $type  ?? [];
        $order = $order ?? [];

        if (empty($type) || empty($order) || \count($type) !== \count($order)) {
            $this->sort  = ['seeders', 'leechers'];
            $this->order = ['desc', 'desc'];
            return;
        }

        $s = [];
        $o = [];
        foreach ($type as $i => $attr) {
            if (!\in_array($attr, self::SORT_WHITELIST, true)) {
                continue;
            }
            $s[] = $attr;
            $o[] = strtolower((string)$order[$i]) === 'asc' ? 'asc' : 'desc';
        }
        if (!$s) {
            $this->sort  = ['seeders', 'leechers'];
            $this->order = ['desc', 'desc'];
            return;
        }
        $this->sort  = $s;
        $this->order = $o;
    }

    /** Filter (category-style) or sort by a whitelisted attribute. */
    public function searchOption(string $attr, mixed $order, bool $category = false): void
    {
        if ($category) {
            if (\in_array($attr, self::FILTER_WHITELIST, true)) {
                $this->addFilter(fn(MSearch $s) => $s->filter($attr, (int)$order));
            }
            return;
        }
        $this->sort([$attr], [(string)$order]);
    }

    private function addFilter(callable $fn): self
    {
        $this->filters[] = $fn;
        return $this;
    }

    public function filterDateRange(int $startTimestamp, int $endTimestamp): self
    {
        return $this->addFilter(fn(MSearch $s) => $s->filter('added', 'range', [$startTimestamp, $endTimestamp]));
    }

    public function filterSizeRange(int $minBytes, int $maxBytes): self
    {
        return $this->addFilter(fn(MSearch $s) => $s->filter('size', 'range', [$minBytes, $maxBytes]));
    }

    public function filterMinSeeders(int $min): self
    {
        return $this->addFilter(fn(MSearch $s) => $s->filter('seeders', 'gte', $min));
    }

    /** Filter by a tag (phrase match inside the tags field). */
    public function filterTag(string $tag): self
    {
        $clean = $this->sanitize($tag);
        if ($clean !== '') {
            $this->addFilter(fn(MSearch $s) => $s->match('"' . $clean . '"', 'tags'));
        }
        return $this;
    }

    /**
     * Combined filters in one call.
     * Keys: category (int|int[]), main_category (int|int[]), owner, min_size, max_size,
     *       date_from, date_to, min_seeders, hide_dead (bool), tag
     */
    public function applyFilters(array $f): self
    {
        foreach (['category', 'main_category'] as $key) {
            if (!empty($f[$key])) {
                $vals = array_map('intval', (array)$f[$key]);
                $this->addFilter(fn(MSearch $s) => \count($vals) === 1 ? $s->filter($key, $vals[0]) : $s->filter($key, 'in', $vals));
            }
        }
        if (!empty($f['owner'])) {
            $o = (int)$f['owner'];
            $this->addFilter(fn(MSearch $s) => $s->filter('owner', $o));
        }
        if (isset($f['min_size']) && isset($f['max_size'])) {
            $this->filterSizeRange((int) $f['min_size'], (int) $f['max_size']);
        } elseif (isset($f['min_size'])) {
            $minBytes = (int) $f['min_size'];
            $this->addFilter(fn(MSearch $s) => $s->filter('size', 'gte', $minBytes));
        } elseif (isset($f['max_size'])) {
            $maxBytes = (int) $f['max_size'];
            $this->addFilter(fn(MSearch $s) => $s->filter('size', 'lte', $maxBytes));
        }
        if (isset($f['date_from']) && isset($f['date_to'])) {
            $this->filterDateRange((int) $f['date_from'], (int) $f['date_to']);
        } elseif (isset($f['date_from'])) {
            $fromTs = (int) $f['date_from'];
            $this->addFilter(fn(MSearch $s) => $s->filter('added', 'gte', $fromTs));
        } elseif (isset($f['date_to'])) {
            $toTs = (int) $f['date_to'];
            $this->addFilter(fn(MSearch $s) => $s->filter('added', 'lte', $toTs));
        }
        $minSeed = !empty($f['hide_dead']) ? max(1, (int)($f['min_seeders'] ?? 1)) : (int)($f['min_seeders'] ?? 0);
        if ($minSeed > 0) {
            $this->filterMinSeeders($minSeed);
        }
        if (!empty($f['tag'])) {
            $this->filterTag((string)$f['tag']);
        }
        return $this;
    }

    /** Per-user personalisation: hide blocked categories and already-seen torrents. */
    public function setUserPreferences(array $blockedCategories = [], array $hiddenIds = []): self
    {
        $this->blockedCategories = array_values(array_filter(array_map('intval', $blockedCategories)));
        $this->hiddenIds = array_values(array_filter(array_map('intval', $hiddenIds)));
        return $this;
    }

    private function resetConfig(): void
    {
        $this->filters = [];
        $this->sort = null;
        $this->order = null;
    }

    private function fresh(): MSearch
    {
        $s = new MSearch($this->server);
        $s->setTable($this->index);
        return $s;
    }

    /**
     * Builds a new search object from the stored configuration.
     * Options: facets (bool), paged (bool, default true), defaultSort ([attrs, orders])
     */
    private function build(array $o = []): MSearch
    {
        $s = $this->fresh();
        $s->maxMatches($this->maxResult);
        // Exact totals for pagination and counters (the default is an early-stopped estimate)
        $s->option('cutoff', 0);
        if ($o['paged'] ?? true) {
            $s->limit($this->perpage)->offset($this->offset);
        }

        [$attrs, $orders] = ($this->sort && $this->order)
            ? [$this->sort, $this->order]
            : ($o['defaultSort'] ?? [['seeders', 'leechers'], ['desc', 'desc']]);

        $map = fn($a) => $a === 'relevance' ? '_score' : $a;
        if (\count($attrs) === 1) {
            $s->sort($map($attrs[0]), $orders[0]);
        } else {
            $list = [];
            foreach ($attrs as $i => $a) {
                $list[] = [$map($a) => $orders[$i]];
            }
            $s->sort($list);
        }

        if ($this->blockedCategories) {
            $s->notFilter('category', 'in', $this->blockedCategories);
        }
        if ($this->hiddenIds) {
            $s->notFilter('id', 'in', $this->hiddenIds);
        }
        foreach ($this->filters as $fn) {
            $fn($s);
        }
        if (!empty($o['facets'])) {
            // Aggregation named 'category' counts MAIN categories (what search.php reads);
            // 'sub_category' counts leaf categories.
            $s->facet('main_category', 'category', $this->maxResult);
            $s->facet('category', 'sub_category', 500);
        }
        return $s;
    }

    /** Executes a configured search. $configure receives the builder and must return it. */
    private function runSearch(callable $configure, array $opts = []): int
    {
        if (!$this->initOk) {
            return 0;
        }
        try {
            $this->result = $configure($this->build($opts))->get();
            $this->status = true;
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            $this->logError('runSearch', $e);
            $this->result = null;
        }
        return $this->result ? (int)$this->result->getTotal() : 0;
    }

    /* ======================================================================
     * Pagination
     * ==================================================================== */

    public function pagination(?string $url = null, ?string $ext = null): void
    {
        if (isset($this->page) && $this->result) {
            $page_url = (empty($url) || $url === false) ? "/search/" . urlencode((string)$this->query) . "/" : $url;
            if (!empty($ext)) {
                $this->pagination->setUrlsuffix($ext);
            }
            $this->pagination->set($this->result->getTotal(), $this->perpage, $page_url, $this->page);
            $this->paginationview = $this->pagination->view();
        }
    }

    public function totalPages(): int
    {
        return $this->pagination->totalPages();
    }

    public function viewPagination(): string
    {
        return $this->paginationview ?? '';
    }

    public function currentUrl(): mixed
    {
        return $this->pagination->currentURL();
    }

    /**
     * Cursor ("search after") pagination for feeds/APIs, not limited by max_matches offset.
     * Relies on ids increasing with upload time. Returns ['hits' => [...], 'next_cursor' => ?int].
     */
    public function searchAfter(?int $cursor, int $limit = 50, string $q = ''): array
    {
        $this->sort(['id'], ['desc']);
        if ($cursor) {
            $this->addFilter(fn(MSearch $s) => $s->filter('id', 'lt', $cursor));
        }
        $match = $q !== '' ? $this->parseBoolean($q) : '';
        $limit = max(1, min($limit, 200));

        $this->runSearch(function (MSearch $s) use ($match, $limit) {
            $s->limit($limit)->offset(0);
            if ($match !== '') {
                $s->match($match, 'name,tags');
            }
            return $s;
        }, ['paged' => false]);
        $this->resetConfig();

        $hits = $this->hits();
        $last = $hits ? end($hits)['id'] : null;
        return ['hits' => $hits, 'next_cursor' => \count($hits) === $limit ? $last : null];
    }

    /* ======================================================================
     * Searching
     * ==================================================================== */

    public function userUploads(int $id): int
    {
        if (!$this->sort) {
            $this->sort(['added'], ['desc']);
        }
        $this->addFilter(fn(MSearch $s) => $s->filter('owner', $id));
        $n = $this->runSearch(fn(MSearch $s) => $s->option('cutoff', 0));
        $this->resetConfig();
        return $n;
    }

    public function topTorrents(int $limit): int
    {
        $n = $this->runSearch(
            fn(MSearch $s) => $s->limit($limit)->option('cutoff', 0),
            ['defaultSort' => [['added'], ['desc']]]
        );
        $this->resetConfig();
        return $n;
    }

    public function browseCategory(int $id, bool $parent): int
    {
        $col = $parent ? 'main_category' : 'category';
        $this->addFilter(fn(MSearch $s) => $s->filter($col, $id));
        $n = $this->runSearch(fn(MSearch $s) => $s->option('cutoff', 0), ['facets' => $parent]);
        $this->resetConfig();
        return $n;
    }

    /**
     * Cached parent total and per-subcategory counts via Manticore facets.
     *
     * @return array{total: int, subs: array<int, int>}|null
     */
    public function subCategoryCounts(int $parentId): ?array
    {
        if ($parentId <= 0 || !$this->initOk) {
            return null;
        }

        $cache = $this->cacheTtlShort > 0 ? $this->cache() : null;
        $cacheKey = null;
        if ($cache !== null) {
            $blockedKey = implode(',', $this->blockedCategories);
            $hiddenKey  = implode(',', $this->hiddenIds);
            $cacheKey   = 'jhsearch_g' . $this->cacheGen($cache) . '_'
                . hash('xxh3', $this->index . '|subcat_counts:' . $parentId . ':' . $blockedKey . ':' . $hiddenKey);
            try {
                $hit = $cache->get($cacheKey);
                if (\is_array($hit) && \array_key_exists('v', $hit) && \is_array($hit['v'])) {
                    return $hit['v'];
                }
            } catch (\Throwable $e) {
                $this->logError('subCategoryCounts.cacheGet', $e);
            }
        }

        try {
            $s = $this->fresh()
                ->filter('main_category', $parentId)
                ->limit(0)
                ->option('cutoff', 0)
                ->facet('category', 'sub_category', 500);

            if ($this->blockedCategories) {
                $s->notFilter('category', 'in', $this->blockedCategories);
            }
            if ($this->hiddenIds) {
                $s->notFilter('id', 'in', $this->hiddenIds);
            }

            $res     = $s->get();
            $facets  = method_exists($res, 'getFacets') ? $res->getFacets() : [];
            $buckets = \is_array($facets['sub_category']['buckets'] ?? null) ? $facets['sub_category']['buckets'] : [];
            $subs    = [];
            foreach ($buckets as $bucket) {
                $bid = (int) ($bucket['key'] ?? 0);
                if ($bid > 0) {
                    $subs[$bid] = (int) ($bucket['doc_count'] ?? 0);
                }
            }

            $val = [
                'total' => (int) $res->getTotal(),
                'subs'  => $subs,
            ];
        } catch (\Throwable $e) {
            $this->logError('subCategoryCounts', $e);
            return null;
        }

        if ($cache !== null && $cacheKey !== null) {
            try {
                $cache->set($cacheKey, ['v' => $val], $this->cacheTtlShort);
            } catch (\Throwable $e) {
                $this->logError('subCategoryCounts.cacheSet', $e);
            }
        }

        return $val;
    }

    /** Filter-only listing combined with advanced filters, optionally with keywords. */
    public function advancedSearch(string $q = '', array $filters = []): int
    {
        $this->applyFilters($filters);
        if (trim($q) !== '') {
            return $this->query($q);
        }
        $n = $this->runSearch(fn(MSearch $s) => $s->option('cutoff', 0), ['facets' => true]);
        $this->resetConfig();
        return $n;
    }

    /**
     * Paginated torrent listing for RSS / Atom syndication feeds without unnecessary facet queries.
     *
     * @param array<string, mixed> $filters
     */
    public function feedTorrents(array $filters = [], string $q = ''): int
    {
        $this->applyFilters($filters);
        if (trim($q) !== '') {
            return $this->query($q, false);
        }
        $n = $this->runSearch(fn(MSearch $s) => $s->option('cutoff', 0));
        $this->resetConfig();
        return $n;
    }

    /**
     * Main keyword search.
     *  - 40/64 char hex input => exact hash lookup
     *  - supports "exact phrase", -exclude and OR
     *  - field weights, highlighting, facets
     *  - zero-result fuzzy fallback and "did you mean" suggestion
     */
    public function query(string $q, bool $log = true): int
    {
        $raw = trim($q);
        if (mb_strlen($raw) < 2) {
            return 0;
        }
        $this->suggestion = null;
        $this->query = $this->sanitize($raw);
        $count = 0;

        try {
            // Exact hash lookup
            $hashLower = strtolower($raw);
            if (preg_match('/^[a-f0-9]{40}$|^[a-f0-9]{64}$/', $hashLower)) {
                $this->query = $hashLower;
                $col = \strlen($hashLower) === 40 ? 'info_hash' : 'info_hash2';
                $count = $this->runSearch(fn(MSearch $s) => $s->filter($col, $hashLower)->option('cutoff', 0), ['facets' => true]);
            } else {
                $match = $this->parseBoolean($raw);
                if ($match === '') {
                    return 0;
                }

                $weights = ['name' => 10, 'tags' => 3];
                $hl = fn(MSearch $s) => $s->stripBadUtf8(true)
                    ->highlight(['name'], ['pre_tags' => $this->hlTags()[0], 'post_tags' => $this->hlTags()[1]]);

                $count = $this->runSearch(
                    fn(MSearch $s) => $hl($s->match($match, 'name,tags')->option('field_weights', $weights)),
                    ['facets' => true]
                );

                // Fuzzy fallback (Manticore 6.3+, needs min_infix_len > 0)
                if ($count === 0 && mb_strlen($this->query) >= 3) {
                    $count = $this->runSearch(
                        fn(MSearch $s) => $hl($s->match($this->query, 'name,tags')->option('fuzzy', 1)->option('distance', 2)),
                        ['facets' => true]
                    );
                }

                // "Did you mean ...?" when results are few
                if ($count < 3) {
                    $this->suggestion = $this->didYouMean($raw);
                }
            }
        } finally {
            $this->resetConfig();
        }

        if ($log) {
            $this->logQuery($this->query, $count);
        }
        return $count;
    }

    public function result(): mixed
    {
        return $this->result;
    }

    /** Facets from the last query: ['main_category' => [...], 'category' => [...]] */
    public function getFacets(): array
    {
        if ($this->result && method_exists($this->result, 'getFacets')) {
            return $this->result->getFacets();
        }
        return [];
    }

    /**
     * Clean, controller-ready hits. 'name_html' is HTML-safe with highlighting applied.
     * Use this instead of reading raw Manticore result objects in templates.
     */
    public function hits(?object $result = null): array
    {
        $result = $result ?? $this->result;
        if (!$result) {
            return [];
        }
        $out = [];
        foreach ($result as $hit) {
            $d = method_exists($hit, 'getData') ? $hit->getData() : (array)$hit;
            $hl = $this->hitHighlight($hit);
            $name = (string)($d['name'] ?? '');
            $snippet = $hl['name'][0] ?? null;

            $out[] = [
                'id'            => (int)(method_exists($hit, 'getId') ? $hit->getId() : ($d['id'] ?? 0)),
                'name'          => $this->escapeNames ? html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $name,
                'name_html'     => $this->renderHighlight($snippet, $name),
                'tags'          => array_values(array_filter(explode(';', (string)($d['tags'] ?? '')), 'strlen')),
                'info_hash'     => $d['info_hash'] ?? '',
                'info_hash2'    => $d['info_hash2'] ?? '',
                'size'          => (int)($d['size'] ?? 0),
                'added'         => (int)($d['added'] ?? 0),
                'owner'         => (int)($d['owner'] ?? 0),
                'seeders'       => (int)($d['seeders'] ?? 0),
                'leechers'      => (int)($d['leechers'] ?? 0),
                'category'      => (int)($d['category'] ?? 0),
                'main_category' => (int)($d['main_category'] ?? 0),
                'score'         => method_exists($hit, 'getScore') ? $hit->getScore() : null,
            ];
        }
        return $out;
    }

    /**
     * Highlight data for a hit, or [] when the query had no highlighting.
     * ResultHit::getHighlight() raises an "Undefined array key" warning for hits without
     * highlight data (hash lookups, listings, autocomplete...), so it is guarded here.
     */
    private function hitHighlight(object $hit): array
    {
        $raw = (array) $hit;
        if (array_key_exists("\0*\0data", $raw) && \is_array($raw["\0*\0data"])) {
            return \is_array($raw["\0*\0data"]['highlight'] ?? null) ? $raw["\0*\0data"]['highlight'] : [];
        }
        if (!method_exists($hit, 'getHighlight')) {
            return [];
        }
        $hl = @$hit->getHighlight();
        return \is_array($hl) ? $hl : [];
    }

    /**
     * HTML-safe, highlighted torrent name for ONE raw result hit.
     * Drop-in for templates that loop over $search->result() directly.
     */
    public function nameHtml(object $hit): string
    {
        $d  = method_exists($hit, 'getData') ? $hit->getData() : (array)$hit;
        $hl = $this->hitHighlight($hit);
        return $this->renderHighlight($hl['name'][0] ?? null, (string)($d['name'] ?? ''));
    }

    /**
     * Converts a RAW highlight string from Manticore (containing [[hl]]..[[/hl]] markers)
     * into HTML-safe output with <i class="text-info"> tags. Use this wherever existing
     * code prints a highlight string directly.
     */
    public function markHighlight(string $snippet): string
    {
        return $this->renderHighlight($snippet, '');
    }

    private function renderHighlight(?string $snippet, string $fallback): string
    {
        if ($this->escapeNames) {
            // Stored text is already HTML-escaped and highlight tags are already real HTML.
            return ($snippet !== null && $snippet !== '') ? $snippet : $fallback;
        }
        if ($snippet === null || $snippet === '') {
            return htmlspecialchars($fallback, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        $safe = htmlspecialchars($snippet, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return str_replace(
            [self::HL_PRE, self::HL_POST],
            ['<i class="text-info">', '</i>'],
            $safe
        );
    }

    /** [pre, post] highlight tags for the current mode. */
    private function hlTags(): array
    {
        return $this->escapeNames
            ? ['<i class="text-info">', '</i>']
            : [self::HL_PRE, self::HL_POST];
    }

    /* ======================================================================
     * Query normalisation / parsing
     * ==================================================================== */

    /** Unicode normalisation (NFKC), lowercase, ё => е. Accents are folded by the index charset_table. */
    private function normalize(string $s): string
    {
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_KC);
            if ($n !== false) {
                $s = $n;
            }
        }
        $s = mb_strtolower($s, 'UTF-8');
        return str_replace(['ё'], ['е'], $s);
    }

    /** Plain-words sanitising (operators removed). Punctuation becomes a space. */
    private function sanitize(string $q): string
    {
        $q = $this->normalize(strip_tags($q));
        $q = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $q);
        return trim(preg_replace('/\s+/u', ' ', $q));
    }

    /**
     * Converts user input into a safe Manticore expression.
     * Supported: "exact phrase", -excluded, word OR word. Everything else is stripped.
     * Returns '' when there is no positive term.
     */
    private function parseBoolean(string $raw): string
    {
        $raw = $this->normalize(strip_tags($raw));
        // Keep OR case-insensitive: normalize() lowercased it already.
        preg_match_all('/(-?)"([^"]+)"|(-?)([^\s"]+)/u', $raw, $m, PREG_SET_ORDER);

        $groups = [];
        $negs = [];
        $pendingOr = false;
        $lastPositive = null;

        foreach ($m as $t) {
            $phrase = ($t[2] ?? '') !== '';
            $neg  = $phrase ? (($t[1] ?? '') === '-') : (($t[3] ?? '') === '-');
            $text = $phrase ? $t[2] : ($t[4] ?? '');

            if (!$phrase && !$neg && $text === 'or') {
                $pendingOr = $lastPositive !== null;
                continue;
            }

            $clean = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text)));
            if ($clean === '') {
                continue;
            }
            $item = ($phrase || str_contains($clean, ' ')) ? '"' . $clean . '"' : $clean;

            if ($neg) {
                $negs[] = '-' . $item;
                continue;
            }
            if ($pendingOr && $lastPositive !== null) {
                $groups[$lastPositive] = '(' . $groups[$lastPositive] . ' | ' . $item . ')';
                $pendingOr = false;
                continue;
            }
            $groups[] = $item;
            $lastPositive = array_key_last($groups);
            $pendingOr = false;
        }

        if (!$groups) {
            return '';
        }
        return implode(' ', array_merge($groups, $negs));
    }

    /* ======================================================================
     * Autocomplete, tags, suggestions
     * ==================================================================== */

    /** Search-as-you-type: popular past queries first, then matching torrent names. */
    public function autocomplete(string $q, int $limit = 10): array
    {
        $clean = $this->sanitize($q);
        if (mb_strlen($clean) < 2 || !$this->initOk) {
            return [];
        }
        return $this->cached("ac:$limit:$clean", $this->cacheTtlShort, function () use ($clean, $limit) {
            $out = [];

            foreach ($this->popularQueriesLike($clean, 5) as $p) {
                $out[$p] = true;
            }

            try {
                $words = explode(' ', $clean);
                $last = array_pop($words);
                $expr = trim(implode(' ', $words) . ' ' . $last . '*');
                $res = $this->fresh()->match($expr, 'name')
                    ->sort('seeders', 'desc')
                    ->limit($limit * 2)
                    ->get();
                foreach ($this->hits($res) as $h) {
                    $out[$h['name']] = true;
                }
            } catch (\Throwable $e) {
                $this->logError('autocomplete', $e);
            }
            return \array_slice(array_keys($out), 0, $limit);
        });
    }

    /** Tag suggestions that match the typed prefix. */
    /**
     * Tag suggestions for the typed text.
     *  - keeps the ORIGINAL tag casing/punctuation ("Sci-Fi", not "sci fi")
     *  - ranks tags that START with the input first, then by how often they occur
     *  - $exclude lets a multi-tag input skip tags the user already picked
     *
     * @param string[] $exclude tags to leave out (case-insensitive)
     * @return string[]
     */
    public function autocompleteTags(string $q, int $limit = 10, array $exclude = []): array
    {
        $clean = $this->sanitize($q);
        if (mb_strlen($clean) < 2 || !$this->initOk) {
            return [];
        }
        $limit = max(1, min($limit, 50));
        $skip = [];
        foreach ($exclude as $x) {
            $skip[$this->sanitize((string)$x)] = true;
        }

        $cacheKey = 'act:' . $limit . ':' . $clean . ':' . hash('xxh3', (string) json_encode(array_keys($skip)));
        return $this->cached($cacheKey, $this->cacheTtlShort, function () use ($clean, $limit, $skip) {
            try {
                $words = explode(' ', $clean);
                $last = array_pop($words);
                $expr = trim(implode(' ', $words) . ' ' . $last . '*');
                $res = $this->fresh()->match($expr, 'tags')->sort('seeders', 'desc')->limit(100)->get();

                $found = []; // normalized => ['label' => original, 'count' => n, 'starts' => bool]
                foreach ($this->hits($res) as $h) {
                    foreach ($h['tags'] as $tag) {
                        $label = trim($tag);
                        if ($label === '') {
                            continue;
                        }
                        $norm = $this->sanitize($label); // same normalisation as the input
                        if ($norm === '' || isset($skip[$norm]) || !str_contains($norm, $clean)) {
                            continue;
                        }
                        if (!isset($found[$norm])) {
                            $found[$norm] = ['label' => $label, 'count' => 0, 'starts' => str_starts_with($norm, $clean)];
                        }
                        $found[$norm]['count']++;
                    }
                }

                uasort($found, fn($a, $b) => [$b['starts'], $b['count']] <=> [$a['starts'], $a['count']]);
                return \array_slice(array_column($found, 'label'), 0, $limit);
            } catch (\Throwable $e) {
                $this->logError('autocompleteTags', $e);
                return [];
            }
        });
    }

    /**
     * Tag cloud: [tag => count] over the most-seeded $sample documents.
     * (For exact global counts, store tag ids in a multi-value int attribute and facet on it.)
     */
    public function tagCloud(int $limit = 50, int $sample = 1000): array
    {
        if (!$this->initOk) {
            return [];
        }
        return $this->cached("cloud:$limit:$sample", $this->cacheTtlLong, function () use ($limit, $sample) {
            try {
                $res = $this->fresh()->maxMatches($sample)->limit($sample)->sort('seeders', 'desc')->get();
                $counts = [];
                foreach ($this->hits($res) as $h) {
                    foreach ($h['tags'] as $tag) {
                        $key = mb_strtolower(trim($tag));
                        if ($key !== '') {
                            $counts[$key] = ($counts[$key] ?? 0) + 1;
                        }
                    }
                }
                arsort($counts);
                return \array_slice($counts, 0, $limit, true);
            } catch (\Throwable $e) {
                $this->logError('tagCloud', $e);
                return [];
            }
        });
    }

    /** Typo correction via Manticore QSUGGEST, word by word. Returns corrected query or null. */
    public function didYouMean(string $q): ?string
    {
        if (!$this->initOk) {
            return null;
        }
        $words = explode(' ', $this->sanitize($q));
        $changed = false;
        foreach ($words as $i => $w) {
            if (mb_strlen($w) < 3 || ctype_digit($w)) {
                continue;
            }
            $s = $this->suggestWord($w);
            if ($s !== null && $s !== $w) {
                $words[$i] = $s;
                $changed = true;
            }
        }
        return $changed ? implode(' ', $words) : null;
    }

    private function suggestWord(string $w): ?string
    {
        return $this->cached("sg:$w", $this->cacheTtlLong, function () use ($w) {
            try {
                // $w only contains letters/digits (sanitize); index comes from config.
                $r = $this->server->sql("CALL QSUGGEST('{$w}', '{$this->index}')", true);
                $rows = $r[0]['data'] ?? $r['data'] ?? [];
                return $rows[0]['suggest'] ?? null;
            } catch (\Throwable $e) {
                $this->logError('suggestWord', $e);
                return null;
            }
        });
    }

    /** "More like this": similar names/tags in the same category, ordered by relevance then seeders. */
    public function related(int $id, int $limit = 10): array
    {
        $d = $this->fetchTorrentData($id);
        if (!$d || !$this->initOk) {
            return [];
        }
        $words = [];
        foreach (explode(' ', $this->sanitize($d['name'] . ' ' . str_replace(';', ' ', $this->searchTags((string)$d['tags'])))) as $w) {
            if (mb_strlen($w) >= 3 && !\in_array($w, self::NOISE, true) && !ctype_digit($w)) {
                $words[$w] = true;
            }
        }
        $words = \array_slice(array_keys($words), 0, 8);
        $n = \count($words);
        if ($n === 0) {
            return [];
        }
        $expr = $n >= 3 ? '"' . implode(' ', $words) . '"/' . max(2, (int)ceil($n / 2))
              : ($n === 2 ? $words[0] . ' | ' . $words[1] : $words[0]);

        try {
            $res = $this->fresh()
                ->match($expr, 'name,tags')
                ->filter('category', (int)$d['category'])
                ->notFilter('id', 'in', [$id])
                ->sort([['_score' => 'desc'], ['seeders' => 'desc']])
                ->limit($limit)
                ->get();
            return $this->hits($res);
        } catch (\Throwable $e) {
            $this->logError('related', $e);
            return [];
        }
    }

    /* ======================================================================
     * Analytics: search logging, trending, zero-result queries
     * ==================================================================== */

    /** Optional: associate logs with a hashed user/IP identifier (check your privacy policy). */
    public function setLogUser(?string $identifier): self
    {
        $this->logUserHash = $identifier !== null ? substr(hash('sha256', $identifier), 0, 16) : null;
        return $this;
    }

    /** Buffered: rows are written in one multi-row INSERT at script shutdown. */
    private function logQuery(string $queryString, int $resultCount): void
    {
        if (\JH\Security\BotDetector::isBot()) {
            return;
        }
        $q = mb_substr(trim($queryString), 0, 255);
        if ($q === '') {
            return;
        }
        if ($this->logSampleRate < 1.0 && (random_int(0, 1_000_000) / 1_000_000) > $this->logSampleRate) {
            return;
        }
        $this->logBuffer[] = [$q, $resultCount, date('Y-m-d H:i:s'), $this->logUserHash];

        if (!$this->logHooked) {
            $this->logHooked = true;
            register_shutdown_function(fn() => $this->flushLogs());
        }
    }

    public function flushLogs(): void
    {
        if (!$this->logBuffer) {
            return;
        }
        $buffer = $this->logBuffer;
        $this->logBuffer = [];
        try {
            foreach (array_chunk($buffer, 100) as $chunk) {
                $ph = implode(',', array_fill(0, \count($chunk), '(?, ?, ?, ?)'));
                $params = [];
                foreach ($chunk as $r) {
                    array_push($params, ...$r);
                }
                $this->db->run(
                    "INSERT INTO search_logs (query, results_count, searched_at, user_hash) VALUES $ph",
                    $params,
                    "EXEC"
                );
            }
        } catch (\Throwable $e) {
            $this->logError('flushLogs', $e); // never break the request over analytics
        }
    }

    /** Most searched queries that returned results. */
    public function trending(int $days = 7, int $limit = 10): array
    {
        $days = max(1, $days);
        $limit = max(1, $limit);
        return $this->cached("trend:$days:$limit", $this->cacheTtlLong, function () use ($days, $limit) {
            try {
                return $this->db->run(
                    "SELECT query, COUNT(*) AS searches FROM search_logs
                     WHERE searched_at >= (NOW() - INTERVAL ? DAY) AND results_count > 0
                     GROUP BY query ORDER BY searches DESC LIMIT {$limit}",
                    [$days]
                )->fetchAll(\PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                $this->logError('trending', $e);
                return [];
            }
        });
    }

    /** Queries that found nothing: useful for synonyms, missing content and tuning. */
    public function zeroResultQueries(int $days = 7, int $limit = 25): array
    {
        $days = max(1, $days);
        $limit = max(1, $limit);
        return $this->cached("zero:$days:$limit", $this->cacheTtlLong, function () use ($days, $limit) {
            try {
                return $this->db->run(
                    "SELECT query, COUNT(*) AS searches FROM search_logs
                     WHERE searched_at >= (NOW() - INTERVAL ? DAY) AND results_count = 0
                     GROUP BY query ORDER BY searches DESC LIMIT {$limit}",
                    [$days]
                )->fetchAll(\PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                $this->logError('zeroResultQueries', $e);
                return [];
            }
        });
    }

    private function popularQueriesLike(string $prefix, int $limit): array
    {
        try {
            $like = addcslashes($prefix, '%_\\') . '%';
            $limit = max(1, $limit);
            $rows = $this->db->run(
                "SELECT query FROM search_logs
                 WHERE query LIKE ? AND results_count > 0 AND searched_at >= (NOW() - INTERVAL 30 DAY)
                 GROUP BY query ORDER BY COUNT(*) DESC LIMIT {$limit}",
                [$like]
            )->fetchAll(\PDO::FETCH_COLUMN);
            return $rows ?: [];
        } catch (\Throwable $e) {
            $this->logError('popularQueriesLike', $e);
            return [];
        }
    }

    /* ======================================================================
     * Saved searches / alerts
     * ==================================================================== */

    /** Save a search for a user. $filters uses the same keys as applyFilters(). */
    public function saveSearch(int $userId, string $query, array $filters = []): bool
    {
        $q = mb_substr(trim($query), 0, 255);
        if ($q === '') {
            return false;
        }
        try {
            $this->db->run(
                "INSERT INTO saved_searches (user_id, query, filters, last_run, created_at) VALUES (?, ?, ?, ?, NOW())",
                [$userId, $q, json_encode($filters), time()],
                "EXEC"
            );
            return true;
        } catch (\Throwable $e) {
            $this->logError('saveSearch', $e);
            return false;
        }
    }

    /**
     * Run all saved searches for torrents added since their last run (call from cron on a
     * dedicated instance). $notify receives (array $savedSearchRow, array $hits, int $total).
     * Returns the number of alerts sent.
     */
    public function checkSavedSearches(callable $notify, int $limit = 200): int
    {
        $limit = max(1, $limit);
        $rows = $this->db->run("SELECT id, user_id, query, filters, last_run FROM saved_searches ORDER BY last_run ASC LIMIT {$limit}")
                         ->fetchAll(\PDO::FETCH_ASSOC);
        $sent = 0;
        $now = time();
        $updatedIds = [];

        try {
            foreach ($rows as $row) {
                $this->resetConfig();
                $this->setPage(1);
                $this->sort(['added'], ['desc']);
                $this->applyFilters(json_decode((string)$row['filters'], true) ?: []);
                $since = (int)$row['last_run'];
                $this->addFilter(fn(MSearch $s) => $s->filter('added', 'gte', $since));

                $total = $this->query($row['query'], false);
                if ($total > 0) {
                    $notify($row, $this->hits(), $total);
                    $sent++;
                }
                $updatedIds[] = (int) $row['id'];
            }
        } finally {
            foreach (array_chunk($updatedIds, 200) as $chunk) {
                $ph = implode(',', array_fill(0, \count($chunk), '?'));
                $this->db->run("UPDATE saved_searches SET last_run = ? WHERE id IN ({$ph})", [$now, ...$chunk], "EXEC");
            }
        }
        return $sent;
    }

    /* ======================================================================
     * Debugging
     * ==================================================================== */

    /** Inspect tags of the most recent indexed documents. */
    public function debugGetAllTags(int $limit = 50): array
    {
        try {
            $res = $this->fresh()->sort('added', 'desc')->limit($limit)->get();
            $out = [];
            foreach ($this->hits($res) as $h) {
                $out[] = ['id' => $h['id'], 'tags' => $h['tags'] ?: 'empty'];
            }
            return $out;
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /* ======================================================================
     * Internals
     * ==================================================================== */

    /** Lazily creates the shared cache (Redis/Memcached/disk, per site config). Null if it cannot be built. */
    private function cache(): ?Cache
    {
        if ($this->cache === null) {
            try {
                $this->cache = \JH\Init\Init::cache();
            } catch (\Throwable $e) {
                $this->logError('cache', $e);
                return null;
            }
        }
        return $this->cache;
    }

    private static ?int $cacheGeneration = null;

    private function cacheGen(Cache $cache): int
    {
        if (self::$cacheGeneration !== null) {
            return self::$cacheGeneration;
        }
        try {
            $gen = $cache->get('jhsearch_gen');
            if (is_int($gen) && $gen > 0) {
                return self::$cacheGeneration = $gen;
            }
            if (is_numeric($gen) && (int) $gen > 0) {
                return self::$cacheGeneration = (int) $gen;
            }
        } catch (\Throwable $e) {
            $this->logError('cache.gen', $e);
        }
        return self::$cacheGeneration = 1;
    }

    /**
     * Remember-style cache on top of JH\Cache\Cache.
     * Values are wrapped in ['v' => $value] because Cache::get() returns false on a miss,
     * which would otherwise be indistinguishable from a cached false/null/empty value.
     * Keys are hashed and namespace-versioned so flushCache() only invalidates Search keys.
     */
    private function cached(string $key, int $ttl, callable $fn): mixed
    {
        $cache = $ttl > 0 ? $this->cache() : null;
        if ($cache === null) {
            return $fn();
        }

        $k = 'jhsearch_g' . $this->cacheGen($cache) . '_' . hash('xxh3', $this->index . '|' . $key);
        try {
            $hit = $cache->get($k);
            if (\is_array($hit) && \array_key_exists('v', $hit)) {
                return $hit['v'];
            }
        } catch (\Throwable $e) {
            $this->logError('cache.get', $e);
        }

        $val = $fn();
        try {
            $cache->set($k, ['v' => $val], $ttl);
        } catch (\Throwable $e) {
            $this->logError('cache.set', $e);
        }
        return $val;
    }

    /** Clears this class's cached entries by advancing the namespace generation counter. */
    public function flushCache(): bool
    {
        $cache = $this->cache();
        if (!$cache) {
            return false;
        }
        $next = $this->cacheGen($cache) + 1;
        self::$cacheGeneration = $next;
        return (bool) $cache->set('jhsearch_gen', $next, 86400 * 30);
    }

    /**
     * Collects daily total & zero-result search volume over the last $days days for uPlot charts.
     *
     * @return array{timestamps: list<int>, total: list<int>, zero: list<int>}
     */
    public function dailyVolume(int $days = 7): array
    {
        $days = max(2, min(90, $days));
        $byDay = [];
        try {
            $rows = $this->db->run(
                'SELECT DATE(searched_at) AS d, COUNT(*) AS total_cnt, SUM(CASE WHEN results_count = 0 THEN 1 ELSE 0 END) AS zero_cnt
                   FROM search_logs
                  WHERE searched_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
                  GROUP BY DATE(searched_at)
                  ORDER BY d ASC',
                [$days - 1],
                'ALL'
            );
            foreach (\is_array($rows) ? $rows : [] as $r) {
                $d = (string) ($r['d'] ?? '');
                if ($d !== '') {
                    $byDay[$d] = [
                        'total' => (int) ($r['total_cnt'] ?? 0),
                        'zero'  => (int) ($r['zero_cnt'] ?? 0),
                    ];
                }
            }
        } catch (\Throwable $e) {
            $this->logError('dailyVolume', $e);
        }

        $timestamps = [];
        $total = [];
        $zero = [];
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        for ($i = $days - 1; $i >= 0; $i--) {
            $dt = $today->modify("-{$i} days");
            $key = $dt->format('Y-m-d');
            $timestamps[] = $dt->getTimestamp();
            $total[] = $byDay[$key]['total'] ?? 0;
            $zero[] = $byDay[$key]['zero'] ?? 0;
        }

        return ['timestamps' => $timestamps, 'total' => $total, 'zero' => $zero];
    }

    /** Lazily creates the logger. Null if it cannot be built (e.g. unwritable log dir). */
    private function logger(): ?Log
    {
        if ($this->log === null) {
            try {
                $this->log = new Log();
            } catch (\Throwable $e) {
                error_log('[Search::logger] ' . $e->getMessage());
                return null;
            }
        }
        return $this->log;
    }

    /**
     * Logs an exception to the "search" channel (logs/search/search.log, daily rotation).
     * Never throws: logging problems must not break a search request. Falls back to PHP's
     * error_log() if JH\Log is unavailable.
     */
    private function logError(string $where, \Throwable $e): void
    {
        try {
            $log = $this->logger();
            if ($log !== null) {
                $log->error(self::LOG_CHANNEL, "Search::{$where}: " . $e->getMessage(), [
                    'exception' => $e::class,
                    'file'      => $e->getFile(),
                    'line'      => $e->getLine(),
                    'index'     => (string)$this->index,
                ]);
                return;
            }
        } catch (\Throwable) {
            // fall through to error_log
        }
        error_log("[Search::$where] " . $e->getMessage());
    }

    /** Non-exception events worth recording (e.g. connection problems at startup). */
    private function logWarning(string $message, array $context = []): void
    {
        try {
            $this->logger()?->warning(self::LOG_CHANNEL, $message, $context);
        } catch (\Throwable) {
            error_log('[Search] ' . $message);
        }
    }
}
