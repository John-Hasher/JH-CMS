<?php
declare(strict_types=1);

namespace JH\Search;

use JH\Common\Config;
use JH\Community\Forum;
use JH\DB\Dbexec;
use JH\Misc\Misc;
use JH\User\Permissions;
use Manticoresearch\Client;
use Manticoresearch\Search as MSearch;
use Manticoresearch\Table;

/**
 * Manticore-backed search index for non-torrent community content:
 * Blog posts, FAQ entries, and Forum threads.
 *
 * Uses a sibling RT table (`{search_index}_content`) so the existing torrent
 * index schema, stats, and queries remain completely untouched.
 */
class ContentSearch
{
    public const string TYPE_BLOG = 'blog';
    public const string TYPE_FAQ = 'faq';
    public const string TYPE_THREAD = 'thread';

    public const array ALL_TYPES = [
        self::TYPE_BLOG,
        self::TYPE_FAQ,
        self::TYPE_THREAD,
    ];

    private const int OFFSET_BLOG = 1_000_000_000;
    private const int OFFSET_FAQ = 2_000_000_000;
    private const int OFFSET_THREAD = 3_000_000_000;

    private const string HL_PRE = '[[hl]]';
    private const string HL_POST = '[[/hl]]';

    private const int MAX_BODY_BYTES = 65_536;
    private const int BATCH_SIZE = 200;

    private Dbexec $db;
    private string $host;
    private int $port;
    private string $index;
    private ?Client $server = null;
    private ?Table $ops = null;
    private bool $initOk = false;
    private ?bool $reachable = null;
    private ?bool $tableExistsCache = null;
    private ?string $error = null;

    public function __construct(?Dbexec $db = null)
    {
        $cfg = Config::siteConfig();
        $this->host = (string) ($cfg['search_host'] ?? '127.0.0.1');
        $this->port = (int) ($cfg['search_port'] ?? 9308);
        $baseIndex = trim((string) ($cfg['search_index'] ?? 'torrents'));
        $this->index = ($baseIndex !== '' ? $baseIndex : 'torrents') . '_content';
        $this->db = $db ?? new Dbexec();

        try {
            $this->server = new Client(['host' => $this->host, 'port' => $this->port]);
            $this->ops = new Table($this->server, $this->index);
            $this->initOk = true;
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }
    }

    /**
     * Deterministic 64-bit Manticore document ID for a content item.
     */
    public static function docId(string $type, int $entityId): int
    {
        if ($entityId <= 0) {
            throw new \InvalidArgumentException('Entity ID must be positive.');
        }

        return match ($type) {
            self::TYPE_BLOG => self::OFFSET_BLOG + $entityId,
            self::TYPE_FAQ => self::OFFSET_FAQ + $entityId,
            self::TYPE_THREAD => self::OFFSET_THREAD + $entityId,
            default => throw new \InvalidArgumentException("Unsupported content search type: {$type}"),
        };
    }

    /**
     * Converts BBCode/HTML markup into clean plain text suitable for indexing.
     */
    public static function cleanText(string $text, int $maxBytes = self::MAX_BODY_BYTES): string
    {
        if ($text === '') {
            return '';
        }

        // Remove [img]...[/img] payloads so image URLs don't pollute search text.
        $cleaned = (string) preg_replace('~\[img[^\]]*\].*?\[/img\]~is', ' ', $text);
        // Strip BBCode tags while preserving inner text.
        $cleaned = (string) preg_replace('~\[/?[a-z][a-z0-9_-]*(?:=[^\]]*)?\]~i', ' ', $cleaned);
        // Strip HTML tags and decode entities.
        $cleaned = strip_tags($cleaned);
        $cleaned = html_entity_decode($cleaned, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Collapse whitespace.
        $cleaned = (string) preg_replace('/\s+/u', ' ', $cleaned);
        $cleaned = trim($cleaned);

        if ($maxBytes > 0 && strlen($cleaned) > $maxBytes) {
            $cleaned = trim(mb_strcut($cleaned, 0, $maxBytes, 'UTF-8'));
        }

        return $cleaned;
    }

    /**
     * Builds an XSS-safe HTML snippet from a Manticore highlight or plain fallback.
     * Escapes all HTML first, then converts our internal highlight markers to <mark>.
     */
    public static function renderSafeSnippet(?string $highlighted, string $fallbackBody, int $maxChars = 220): string
    {
        $source = ($highlighted !== null && trim($highlighted) !== '') ? $highlighted : $fallbackBody;
        if ($source === '') {
            return '';
        }

        if ($highlighted === null || trim($highlighted) === '') {
            $plain = self::cleanText($source, $maxChars * 4);
            if (mb_strlen($plain, 'UTF-8') > $maxChars) {
                $plain = rtrim(mb_substr($plain, 0, $maxChars, 'UTF-8')) . '…';
            }
            $source = $plain;
        }

        $escaped = htmlspecialchars($source, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return str_replace(
            [self::HL_PRE, self::HL_POST],
            ['<mark>', '</mark>'],
            $escaped
        );
    }

    /**
     * Fail-safe wrapper for real-time write hooks so user actions never fail if Manticore is offline.
     */
    public static function syncSafe(callable $fn): void
    {
        try {
            $instance = new self();
            if (!$instance->checkConnection() || !$instance->tableExists()) {
                return;
            }
            $fn($instance);
        } catch (\Throwable) {
            // Never interrupt blog/FAQ/forum writes if Manticore is unreachable.
        }
    }

    public function indexName(): string
    {
        return $this->index;
    }

    public function checkError(): ?string
    {
        return $this->error;
    }

    public function checkConnection(): bool
    {
        if (!$this->initOk || $this->server === null) {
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

    public function tableExists(): bool
    {
        if (!$this->initOk || $this->ops === null) {
            return false;
        }
        if ($this->tableExistsCache !== null) {
            return $this->tableExistsCache;
        }
        try {
            $this->ops->describe();
            $this->tableExistsCache = true;
        } catch (\Throwable) {
            $this->tableExistsCache = false;
        }
        return $this->tableExistsCache;
    }

    public function count(): int
    {
        if (!$this->initOk || $this->server === null || !$this->tableExists()) {
            return 0;
        }
        try {
            $builder = (new MSearch($this->server))
                ->setTable($this->index)
                ->limit(0)
                ->option('cutoff', 0);
            return (int) $builder->get()->getTotal();
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            return 0;
        }
    }

    /**
     * Compares indexable DB counts (blog, faq, thread) against Manticore document count.
     *
     * @return array{db: int, index: int, diff: int, ok: bool, byType: array<string, int>}
     */
    public function consistencyCheck(): array
    {
        $blogs = (int) $this->db->run(
            "SELECT COUNT(*) FROM blog WHERE status = 'publish' AND (del IS NULL OR del = 'no')",
            null,
            'COUNT'
        );
        $faqs = (int) $this->db->run(
            "SELECT COUNT(*)
               FROM guide_pages p
               JOIN guide_categories c ON c.id = p.category_id
              WHERE c.guide = 'faq' AND c.visible = 'yes' AND p.visible = 'yes'",
            null,
            'COUNT'
        );
        $threads = (int) $this->db->run('SELECT COUNT(*) FROM forum_topics', null, 'COUNT');
        $dbTotal = $blogs + $faqs + $threads;
        $indexTotal = $this->count();

        return [
            'db' => $dbTotal,
            'index' => $indexTotal,
            'diff' => $dbTotal - $indexTotal,
            'ok' => $this->tableExists() && $dbTotal === $indexTotal,
            'byType' => [
                self::TYPE_BLOG => $blogs,
                self::TYPE_FAQ => $faqs,
                self::TYPE_THREAD => $threads,
            ],
        ];
    }

    /* ======================================================================
     * Index management
     * ==================================================================== */

    public function createTable(?string $name = null): void
    {
        if (!$this->initOk || $this->server === null) {
            throw new \RuntimeException($this->error ?? 'Manticore client is not initialized.');
        }

        $table = $name !== null ? new Table($this->server, $name) : $this->ops;
        $table?->create([
            'title' => ['type' => 'text'],
            'body' => ['type' => 'text'],
            'tags' => ['type' => 'text'],
            'content_type' => ['type' => 'string'],
            'entity_id' => ['type' => 'int'],
            'category_name' => ['type' => 'string'],
            'author_id' => ['type' => 'int'],
            'author_name' => ['type' => 'string'],
            'url' => ['type' => 'string'],
            'min_class_read' => ['type' => 'int'],
            'guest_read' => ['type' => 'int'],
            'is_top' => ['type' => 'int'],
            'created_at' => ['type' => 'timestamp'],
            'views' => ['type' => 'int'],
            'reply_count' => ['type' => 'int'],
        ], [
            'min_infix_len' => 2,
            'morphology' => 'stem_en,stem_ru',
            'html_strip' => 1,
            'charset_table' => 'non_cjk',
            'blend_chars' => '-, _, &, +',
        ], true);

        if ($name === null) {
            $this->tableExistsCache = true;
        }
    }

    public function dropAll(bool $recreate = false): void
    {
        if (!$this->initOk || $this->ops === null) {
            return;
        }
        $this->ops->drop(true);
        $this->tableExistsCache = false;
        if ($recreate) {
            $this->createTable();
        }
    }

    public function addAll(): int
    {
        if (!$this->initOk || $this->ops === null) {
            throw new \RuntimeException($this->error ?? 'Manticore client is not initialized.');
        }
        if (!$this->tableExists()) {
            $this->createTable();
        }

        $total = 0;
        $total += $this->indexAllBlogs();
        $total += $this->indexAllFaqs();
        $total += $this->indexAllThreads();

        return $total;
    }

    public function reindexAll(): int
    {
        if (!$this->initOk || $this->ops === null) {
            throw new \RuntimeException($this->error ?? 'Manticore client is not initialized.');
        }
        if ($this->tableExists()) {
            $this->ops->truncate();
        } else {
            $this->createTable();
        }

        return $this->addAll();
    }

    /* ======================================================================
     * Real-time sync helpers
     * ==================================================================== */

    public function syncBlog(int $blogId): void
    {
        if ($blogId <= 0 || !$this->initOk || $this->ops === null || !$this->tableExists()) {
            return;
        }

        $row = $this->db->run(
            "SELECT b.id, b.title, b.body, b.pby, b.pon, b.news, b.views, u.username AS author_name
               FROM blog b
               LEFT JOIN users u ON u.id = b.pby
              WHERE b.id = ?
                AND b.status = 'publish'
                AND (b.del IS NULL OR b.del = 'no')
              LIMIT 1",
            [$blogId],
            'FETCH'
        );

        if (!is_array($row)) {
            $this->delete(self::TYPE_BLOG, $blogId);
            return;
        }

        $this->ops->replaceDocument($this->buildBlogDoc($row), self::docId(self::TYPE_BLOG, $blogId));
    }

    public function syncFaq(int $pageId): void
    {
        if ($pageId <= 0 || !$this->initOk || $this->ops === null || !$this->tableExists()) {
            return;
        }

        $row = $this->db->run(
            "SELECT p.id, p.title, p.body, p.tags, p.is_top, p.views, p.updated_at, c.title AS category_title
               FROM guide_pages p
               JOIN guide_categories c ON c.id = p.category_id
              WHERE p.id = ?
                AND c.guide = 'faq'
                AND c.visible = 'yes'
                AND p.visible = 'yes'
              LIMIT 1",
            [$pageId],
            'FETCH'
        );

        if (!is_array($row)) {
            $this->delete(self::TYPE_FAQ, $pageId);
            return;
        }

        $this->ops->replaceDocument($this->buildFaqDoc($row), self::docId(self::TYPE_FAQ, $pageId));
    }

    public function syncFaqCategory(int $categoryId): void
    {
        if ($categoryId <= 0 || !$this->initOk || $this->ops === null || !$this->tableExists()) {
            return;
        }

        $rows = $this->db->run(
            'SELECT id FROM guide_pages WHERE category_id = ?',
            [$categoryId],
            'ALL'
        ) ?: [];

        foreach ($rows as $row) {
            $this->syncFaq((int) ($row['id'] ?? 0));
        }
    }

    public function syncThread(int $topicId): void
    {
        if ($topicId <= 0 || !$this->initOk || $this->ops === null || !$this->tableExists()) {
            return;
        }

        $row = $this->db->run(
            "SELECT t.id, t.subject, t.userid, t.views, t.sticky,
                    t.minclassread AS topic_min_read, t.guest_read AS topic_guest_read,
                    f.name AS forum_name, f.minclassread AS forum_min_read, f.guest_read AS forum_guest_read,
                    g.minclassread AS group_min_read, g.guest_read AS group_guest_read,
                    author.username AS author_name,
                    lp.added AS last_post_at
               FROM forum_topics t
               JOIN forum_forums f ON f.id = t.forumid
               JOIN forum_groups g ON g.id = f.group_id
               LEFT JOIN users author ON author.id = t.userid
               LEFT JOIN forum_posts lp ON lp.id = t.lastpost
              WHERE t.id = ?
              LIMIT 1",
            [$topicId],
            'FETCH'
        );

        if (!is_array($row)) {
            $this->delete(self::TYPE_THREAD, $topicId);
            return;
        }

        $posts = $this->db->run(
            'SELECT body FROM forum_posts WHERE topicid = ? ORDER BY id ASC LIMIT 50',
            [$topicId],
            'ALL'
        ) ?: [];
        $totalPosts = (int) $this->db->run(
            'SELECT COUNT(*) FROM forum_posts WHERE topicid = ?',
            [$topicId],
            'COUNT'
        );
        $bodies = [];
        foreach ($posts as $p) {
            $bodies[] = (string) ($p['body'] ?? '');
        }

        $this->ops->replaceDocument(
            $this->buildThreadDoc($row, implode("\n", $bodies), max(0, $totalPosts - 1)),
            self::docId(self::TYPE_THREAD, $topicId)
        );
    }

    public function syncForumThreads(int $forumId): void
    {
        if ($forumId <= 0 || !$this->initOk || $this->ops === null || !$this->tableExists()) {
            return;
        }

        $rows = $this->db->run('SELECT id FROM forum_topics WHERE forumid = ?', [$forumId], 'ALL') ?: [];
        foreach ($rows as $row) {
            $this->syncThread((int) ($row['id'] ?? 0));
        }
    }

    public function syncGroupThreads(int $groupId): void
    {
        if ($groupId <= 0 || !$this->initOk || $this->ops === null || !$this->tableExists()) {
            return;
        }

        $rows = $this->db->run(
            'SELECT t.id FROM forum_topics t JOIN forum_forums f ON f.id = t.forumid WHERE f.group_id = ?',
            [$groupId],
            'ALL'
        ) ?: [];
        foreach ($rows as $row) {
            $this->syncThread((int) ($row['id'] ?? 0));
        }
    }

    public function delete(string $type, int $entityId): void
    {
        if ($entityId <= 0 || !$this->initOk || $this->ops === null || !$this->tableExists()) {
            return;
        }
        try {
            $this->ops->deleteDocument(self::docId($type, $entityId));
        } catch (\Throwable) {
            // Document may already be absent.
        }
    }

    /* ======================================================================
     * Permission-aware search
     * ==================================================================== */

    /**
     * Returns content types the given user is allowed to search.
     *
     * @return string[]
     */
    public function allowedTypes(array $user): array
    {
        $cfg = Config::siteConfig();
        $isGuest = (int) ($user['id'] ?? 0) <= 0;
        if (!empty($cfg['MEMBERSONLY']) && $isGuest) {
            return [];
        }

        $allowed = [];
        if (Config::featureEnabled('community_enabled') && (new Forum($this->db))->canVisit($user)) {
            $allowed[] = self::TYPE_THREAD;
        }
        if (Config::featureEnabled('blog_enabled') && Permissions::can($user, 'blog.view')) {
            $allowed[] = self::TYPE_BLOG;
        }
        $allowed[] = self::TYPE_FAQ;

        return $allowed;
    }

    /**
     * Per-type result counts for the given query using Manticore facets.
     *
     * @param array<string, mixed> $filters
     * @return array<string, int>
     */
    public function countsByType(string $query, array $user, array $filters = []): array
    {
        $zeros = [
            self::TYPE_BLOG => 0,
            self::TYPE_FAQ => 0,
            self::TYPE_THREAD => 0,
        ];

        $query = trim($query);
        $dateFrom = !empty($filters['date_from']) ? (int) $filters['date_from'] : 0;
        $allowed = $this->allowedTypes($user);
        if (($query === '' && $dateFrom <= 0) || $allowed === [] || !$this->initOk || $this->server === null || !$this->tableExists()) {
            return $zeros;
        }

        try {
            $builder = (new MSearch($this->server))
                ->setTable($this->index)
                ->filter('content_type', 'in', $allowed)
                ->limit(0)
                ->option('cutoff', 0)
                ->facet('content_type', 'content_type', 10);

            if ($query !== '') {
                $builder->match($query);
            }
            if ($dateFrom > 0) {
                $builder->filter('created_at', 'gte', $dateFrom);
            }

            $this->applyAccessFilter($builder, $user);

            $res = $builder->get();
            $facets = method_exists($res, 'getFacets') ? $res->getFacets() : [];
            $buckets = is_array($facets['content_type']['buckets'] ?? null)
                ? $facets['content_type']['buckets']
                : [];

            foreach ($buckets as $bucket) {
                $key = (string) ($bucket['key'] ?? '');
                if (array_key_exists($key, $zeros)) {
                    $zeros[$key] = (int) ($bucket['doc_count'] ?? 0);
                }
            }
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }

        return $zeros;
    }

    /**
     * Searches Blog, FAQ, and/or Forum Threads with permission filtering and safe highlighted snippets.
     * Returns null when Manticore or the content index is unavailable.
     *
     * @param string[] $types
     * @param array<string, mixed> $filters
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, perPage: int, totalPages: int, counts: array<string, int>}|null
     */
    public function search(
        string $query,
        array $types,
        array $user,
        int $page = 1,
        int $perPage = 20,
        ?string $sort = null,
        string $order = 'desc',
        array $filters = []
    ): ?array {
        if (!$this->initOk || $this->server === null || !$this->tableExists()) {
            return null;
        }

        $query = trim($query);
        $dateFrom = !empty($filters['date_from']) ? (int) $filters['date_from'] : 0;
        $allowed = $this->allowedTypes($user);
        $effectiveTypes = array_values(array_intersect($types === [] ? self::ALL_TYPES : $types, $allowed));
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        if ($effectiveTypes === [] || ($query === '' && $dateFrom <= 0 && $sort === null)) {
            return [
                'items' => [],
                'total' => 0,
                'page' => $page,
                'perPage' => $perPage,
                'totalPages' => 0,
                'counts' => [self::TYPE_BLOG => 0, self::TYPE_FAQ => 0, self::TYPE_THREAD => 0],
            ];
        }

        try {
            $res = $this->runContentQuery($query, $effectiveTypes, $user, $page, $perPage, false, $sort, $order, $filters);
            $total = (int) $res->getTotal();

            // Retry with fuzzy matching when exact match yields nothing on meaningful terms.
            if ($query !== '' && $total === 0 && mb_strlen($query, 'UTF-8') >= 3) {
                $fuzzyRes = $this->runContentQuery($query, $effectiveTypes, $user, $page, $perPage, true, $sort, $order, $filters);
                if ((int) $fuzzyRes->getTotal() > 0) {
                    $res = $fuzzyRes;
                    $total = (int) $fuzzyRes->getTotal();
                }
            }

            $items = [];
            foreach ($res as $doc) {
                $data = $doc->getData();
                $hl = $doc->getHighlight();
                $titleHl = is_array($hl['title'] ?? null) && isset($hl['title'][0]) ? (string) $hl['title'][0] : null;
                $bodyHl = is_array($hl['body'] ?? null) && isset($hl['body'][0]) ? (string) $hl['body'][0] : null;
                $rawTitle = (string) ($data['title'] ?? '');
                $rawBody = (string) ($data['body'] ?? '');

                $items[] = [
                    'type' => (string) ($data['content_type'] ?? ''),
                    'id' => (int) ($data['entity_id'] ?? 0),
                    'title' => $rawTitle,
                    'titleHtml' => $titleHl !== null
                        ? self::renderSafeSnippet($titleHl, $rawTitle, 260)
                        : htmlspecialchars($rawTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    'snippet' => self::renderSafeSnippet($bodyHl, $rawBody, 220),
                    'category' => (string) ($data['category_name'] ?? ''),
                    'author_id' => (int) ($data['author_id'] ?? 0),
                    'author_name' => (string) ($data['author_name'] ?? ''),
                    'url' => (string) ($data['url'] ?? '#'),
                    'created_at' => (int) ($data['created_at'] ?? 0),
                    'views' => (int) ($data['views'] ?? 0),
                    'reply_count' => (int) ($data['reply_count'] ?? 0),
                    'is_top' => !empty($data['is_top']),
                ];
            }

            $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 0;

            return [
                'items' => $items,
                'total' => $total,
                'page' => $page,
                'perPage' => $perPage,
                'totalPages' => $totalPages,
                'counts' => $this->countsByType($query, $user, $filters),
            ];
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            return null;
        }
    }

    /**
     * Live FAQ search helper returning items compatible with /faq/search/.
     * Returns null when Manticore or the content index is unavailable.
     *
     * @return array<int, array{id: int, title: string, category_title: string, is_top: bool, url: string}>|null
     */
    public function searchFaq(string $query, int $limit = 12): ?array
    {
        if (!$this->initOk || $this->server === null || !$this->tableExists()) {
            return null;
        }

        $query = trim($query);
        if (mb_strlen($query, 'UTF-8') < 2) {
            return [];
        }

        try {
            $builder = (new MSearch($this->server))
                ->setTable($this->index)
                ->match($query)
                ->filter('content_type', self::TYPE_FAQ)
                ->limit(max(1, min(50, $limit)))
                ->sort('is_top', 'desc')
                ->option('cutoff', 0);

            $res = $builder->get();
            if ((int) $res->getTotal() === 0 && mb_strlen($query, 'UTF-8') >= 3) {
                $fuzzy = (new MSearch($this->server))
                    ->setTable($this->index)
                    ->match($query)
                    ->filter('content_type', self::TYPE_FAQ)
                    ->limit(max(1, min(50, $limit)))
                    ->sort('is_top', 'desc')
                    ->option('fuzzy', 1)
                    ->option('cutoff', 0)
                    ->get();
                if ((int) $fuzzy->getTotal() > 0) {
                    $res = $fuzzy;
                }
            }

            $items = [];
            foreach ($res as $doc) {
                $data = $doc->getData();
                $id = (int) ($data['entity_id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $items[] = [
                    'id' => $id,
                    'title' => (string) ($data['title'] ?? ''),
                    'category_title' => (string) ($data['category_name'] ?? ''),
                    'is_top' => !empty($data['is_top']),
                    'url' => (string) ($data['url'] ?? ('/faq/show/' . $id . '/')),
                ];
            }

            return $items;
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            return null;
        }
    }

    /**
     * Searches forum thread IDs via Manticore respecting the viewer's permissions.
     * Returns null when Manticore or the content index is unavailable.
     *
     * @return array{ids: int[], total: int}|null
     */
    public function searchThreadIds(string $query, int $page, int $perPage, array $user): ?array
    {
        if (!$this->initOk || $this->server === null || !$this->tableExists()) {
            return null;
        }

        $query = trim($query);
        if ($query === '') {
            return ['ids' => [], 'total' => 0];
        }

        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));

        try {
            $builder = (new MSearch($this->server))
                ->setTable($this->index)
                ->match($query)
                ->filter('content_type', self::TYPE_THREAD)
                ->limit($perPage)
                ->offset(($page - 1) * $perPage)
                ->option('cutoff', 0);

            $this->applyAccessFilter($builder, $user);

            $res = $builder->get();
            $total = (int) $res->getTotal();

            if ($total === 0 && mb_strlen($query, 'UTF-8') >= 3) {
                $fuzzy = (new MSearch($this->server))
                    ->setTable($this->index)
                    ->match($query)
                    ->filter('content_type', self::TYPE_THREAD)
                    ->limit($perPage)
                    ->offset(($page - 1) * $perPage)
                    ->option('fuzzy', 1)
                    ->option('cutoff', 0);
                $this->applyAccessFilter($fuzzy, $user);
                $fuzzyRes = $fuzzy->get();
                if ((int) $fuzzyRes->getTotal() > 0) {
                    $res = $fuzzyRes;
                    $total = (int) $fuzzyRes->getTotal();
                }
            }

            $ids = [];
            foreach ($res as $doc) {
                $id = (int) ($doc->getData()['entity_id'] ?? 0);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }

            return ['ids' => $ids, 'total' => $total];
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            return null;
        }
    }

    /* ======================================================================
     * Internal builders & batch indexers
     * ==================================================================== */

    /**
     * @param array<string, mixed> $filters
     */
    private function runContentQuery(
        string $query,
        array $types,
        array $user,
        int $page,
        int $perPage,
        bool $fuzzy,
        ?string $sort = null,
        string $order = 'desc',
        array $filters = []
    ): \Manticoresearch\ResultSet {
        $builder = (new MSearch($this->server))
            ->setTable($this->index)
            ->filter('content_type', 'in', $types)
            ->limit($perPage)
            ->offset(($page - 1) * $perPage)
            ->option('cutoff', 0);

        if ($query !== '') {
            $builder->match($query)->highlight(
                ['title', 'body'],
                [
                    'before_match' => self::HL_PRE,
                    'after_match' => self::HL_POST,
                    'limit' => 220,
                    'number_of_fragments' => 1,
                ]
            );
            if ($fuzzy) {
                $builder->option('fuzzy', 1);
            }
        }

        if (!empty($filters['date_from'])) {
            $builder->filter('created_at', 'gte', (int) $filters['date_from']);
        }

        $dir = strtolower($order) === 'asc' ? 'asc' : 'desc';
        if ($sort === 'added' || $sort === 'created_at') {
            $builder->sort('created_at', $dir);
        } elseif ($query === '') {
            $builder->sort('created_at', 'desc');
        }

        $this->applyAccessFilter($builder, $user);

        return $builder->get();
    }

    private function applyAccessFilter(MSearch $builder, array $user): void
    {
        if ((int) ($user['id'] ?? 0) <= 0) {
            $builder->filter('guest_read', 1);
        } else {
            $builder->filter('min_class_read', 'lte', (int) ($user['class'] ?? 0));
        }
    }

    private function indexAllBlogs(): int
    {
        $lastId = 0;
        $indexed = 0;

        while (true) {
            $rows = $this->db->run(
                "SELECT b.id, b.title, b.body, b.pby, b.pon, b.news, b.views, u.username AS author_name
                   FROM blog b
                   LEFT JOIN users u ON u.id = b.pby
                  WHERE b.id > ?
                    AND b.status = 'publish'
                    AND (b.del IS NULL OR b.del = 'no')
                  ORDER BY b.id ASC
                  LIMIT " . self::BATCH_SIZE,
                [$lastId],
                'ALL'
            ) ?: [];

            if ($rows === []) {
                break;
            }

            $docs = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $lastId = $id;
                $doc = $this->buildBlogDoc($row);
                $doc['id'] = self::docId(self::TYPE_BLOG, $id);
                $docs[] = $doc;
            }

            $this->ops?->addDocuments($docs);
            $indexed += count($docs);
        }

        return $indexed;
    }

    private function indexAllFaqs(): int
    {
        $lastId = 0;
        $indexed = 0;

        while (true) {
            $rows = $this->db->run(
                "SELECT p.id, p.title, p.body, p.tags, p.is_top, p.views, p.updated_at, c.title AS category_title
                   FROM guide_pages p
                   JOIN guide_categories c ON c.id = p.category_id
                  WHERE p.id > ?
                    AND c.guide = 'faq'
                    AND c.visible = 'yes'
                    AND p.visible = 'yes'
                  ORDER BY p.id ASC
                  LIMIT " . self::BATCH_SIZE,
                [$lastId],
                'ALL'
            ) ?: [];

            if ($rows === []) {
                break;
            }

            $docs = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $lastId = $id;
                $doc = $this->buildFaqDoc($row);
                $doc['id'] = self::docId(self::TYPE_FAQ, $id);
                $docs[] = $doc;
            }

            $this->ops?->addDocuments($docs);
            $indexed += count($docs);
        }

        return $indexed;
    }

    private function indexAllThreads(): int
    {
        $lastId = 0;
        $indexed = 0;

        while (true) {
            $rows = $this->db->run(
                "SELECT t.id, t.subject, t.userid, t.views, t.sticky,
                        t.minclassread AS topic_min_read, t.guest_read AS topic_guest_read,
                        f.name AS forum_name, f.minclassread AS forum_min_read, f.guest_read AS forum_guest_read,
                        g.minclassread AS group_min_read, g.guest_read AS group_guest_read,
                        author.username AS author_name,
                        lp.added AS last_post_at
                   FROM forum_topics t
                   JOIN forum_forums f ON f.id = t.forumid
                   JOIN forum_groups g ON g.id = f.group_id
                   LEFT JOIN users author ON author.id = t.userid
                   LEFT JOIN forum_posts lp ON lp.id = t.lastpost
                  WHERE t.id > ?
                  ORDER BY t.id ASC
                  LIMIT " . self::BATCH_SIZE,
                [$lastId],
                'ALL'
            ) ?: [];

            if ($rows === []) {
                break;
            }

            $topicIds = array_map(static fn(array $r): int => (int) $r['id'], $rows);
            $placeholders = implode(', ', array_fill(0, count($topicIds), '?'));

            $postRows = $this->db->run(
                "SELECT topicid, body FROM forum_posts WHERE topicid IN ({$placeholders}) ORDER BY id ASC",
                $topicIds,
                'ALL'
            ) ?: [];

            $bodiesByTopic = [];
            $countsByTopic = [];
            foreach ($postRows as $p) {
                $tid = (int) ($p['topicid'] ?? 0);
                $countsByTopic[$tid] = ($countsByTopic[$tid] ?? 0) + 1;
                if (!isset($bodiesByTopic[$tid])) {
                    $bodiesByTopic[$tid] = [];
                }
                if (count($bodiesByTopic[$tid]) < 50) {
                    $bodiesByTopic[$tid][] = (string) ($p['body'] ?? '');
                }
            }

            $docs = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $lastId = $id;
                $bodyText = implode("\n", $bodiesByTopic[$id] ?? []);
                $replyCount = max(0, ($countsByTopic[$id] ?? 0) - 1);
                $doc = $this->buildThreadDoc($row, $bodyText, $replyCount);
                $doc['id'] = self::docId(self::TYPE_THREAD, $id);
                $docs[] = $doc;
            }

            $this->ops?->addDocuments($docs);
            $indexed += count($docs);
        }

        return $indexed;
    }

    private function buildBlogDoc(array $row): array
    {
        $id = (int) $row['id'];
        $title = (string) ($row['title'] ?? '');
        $isNews = ($row['news'] ?? 'no') === 'yes';
        $ts = isset($row['pon']) ? (int) (strtotime((string) $row['pon']) ?: 0) : 0;

        return [
            'title' => self::cleanText($title, 512),
            'body' => self::cleanText((string) ($row['body'] ?? '')),
            'tags' => $isNews ? 'news announcement' : 'blog',
            'content_type' => self::TYPE_BLOG,
            'entity_id' => $id,
            'category_name' => $isNews ? 'News' : 'Blog',
            'author_id' => $isNews ? 0 : (int) ($row['pby'] ?? 0),
            'author_name' => $isNews ? '' : (string) ($row['author_name'] ?? ''),
            'url' => '/blog/' . Misc::titleUrl($title) . '-b' . $id . '.html',
            'min_class_read' => 0,
            'guest_read' => 1,
            'is_top' => $isNews ? 1 : 0,
            'created_at' => $ts,
            'views' => (int) ($row['views'] ?? 0),
            'reply_count' => 0,
        ];
    }

    private function buildFaqDoc(array $row): array
    {
        $id = (int) $row['id'];
        $title = (string) ($row['title'] ?? '');
        $categoryTitle = (string) ($row['category_title'] ?? 'FAQ');
        $rawTags = trim((string) ($row['tags'] ?? ''));
        $ts = !empty($row['updated_at']) ? (int) (strtotime((string) $row['updated_at']) ?: 0) : 0;

        return [
            'title' => self::cleanText($title, 512),
            'body' => self::cleanText((string) ($row['body'] ?? '')),
            'tags' => self::cleanText(trim($rawTags . ' ' . $categoryTitle), 1024),
            'content_type' => self::TYPE_FAQ,
            'entity_id' => $id,
            'category_name' => $categoryTitle,
            'author_id' => 0,
            'author_name' => '',
            'url' => '/faq/show/' . $id . '/',
            'min_class_read' => 0,
            'guest_read' => 1,
            'is_top' => !empty($row['is_top']) ? 1 : 0,
            'created_at' => $ts,
            'views' => (int) ($row['views'] ?? 0),
            'reply_count' => 0,
        ];
    }

    private function buildThreadDoc(array $row, string $combinedBody, int $replyCount): array
    {
        $id = (int) $row['id'];
        $subject = (string) ($row['subject'] ?? '');
        $forumName = (string) ($row['forum_name'] ?? '');
        $minClass = max(
            (int) ($row['group_min_read'] ?? 0),
            (int) ($row['forum_min_read'] ?? 0),
            (int) ($row['topic_min_read'] ?? 0)
        );
        $guestRead = (($row['group_guest_read'] ?? 'no') === 'yes'
            && ($row['forum_guest_read'] ?? 'no') === 'yes'
            && in_array((string) ($row['topic_guest_read'] ?? 'inherit'), ['inherit', 'yes'], true)) ? 1 : 0;
        $ts = !empty($row['last_post_at']) ? (int) (strtotime((string) $row['last_post_at']) ?: 0) : 0;

        return [
            'title' => self::cleanText($subject, 512),
            'body' => self::cleanText($combinedBody),
            'tags' => self::cleanText($forumName, 512),
            'content_type' => self::TYPE_THREAD,
            'entity_id' => $id,
            'category_name' => $forumName,
            'author_id' => (int) ($row['userid'] ?? 0),
            'author_name' => (string) ($row['author_name'] ?? ''),
            'url' => '/community/topic/' . Forum::topicSlugId($subject, $id) . '/',
            'min_class_read' => $minClass,
            'guest_read' => $guestRead,
            'is_top' => ($row['sticky'] ?? 'no') === 'yes' ? 1 : 0,
            'created_at' => $ts,
            'views' => (int) ($row['views'] ?? 0),
            'reply_count' => $replyCount,
        ];
    }
}
