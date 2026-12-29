<?php
declare(strict_types=1);

namespace JH\Page;

use JH\DB\Dbexec;

/** Editable site pages (about, tos, contact, privacy) and the FAQ / rules guides (categories with pages). */
final class SitePages
{
    public const PAGES = ['about', 'faq', 'tos', 'contact', 'rules', 'privacy'];
    public const TEXT_PAGES = ['about', 'tos', 'contact', 'privacy'];
    public const GUIDES = ['faq', 'rules'];

    private static bool $ready = false;

    public static function ensure(Dbexec $db): void
    {
        if (self::$ready) {
            return;
        }
        $db->run('CREATE TABLE IF NOT EXISTS `site_pages` (
            `slug` VARCHAR(32) NOT NULL,
            `title` VARCHAR(150) NOT NULL DEFAULT \'\',
            `body` MEDIUMTEXT NOT NULL,
            `updated_by` INT UNSIGNED DEFAULT NULL,
            `updated_at` DATETIME DEFAULT NULL,
            PRIMARY KEY (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $db->run('CREATE TABLE IF NOT EXISTS `guide_categories` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `guide` ENUM(\'faq\', \'rules\') NOT NULL,
            `title` VARCHAR(120) NOT NULL,
            `sort` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `visible` ENUM(\'yes\', \'no\') NOT NULL DEFAULT \'yes\',
            PRIMARY KEY (`id`),
            KEY `guide_sort` (`guide`, `sort`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $db->run('CREATE TABLE IF NOT EXISTS `guide_pages` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `category_id` INT UNSIGNED NOT NULL,
            `title` VARCHAR(200) NOT NULL,
            `body` MEDIUMTEXT NOT NULL,
            `sort` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `visible` ENUM(\'yes\', \'no\') NOT NULL DEFAULT \'yes\',
            `is_top` TINYINT(1) NOT NULL DEFAULT 0,
            `views` INT UNSIGNED NOT NULL DEFAULT 0,
            `updated_at` DATETIME DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `category_sort` (`category_id`, `sort`),
            KEY `idx_guide_pages_top` (`is_top`, `sort`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $db->run('CREATE TABLE IF NOT EXISTS `faq_votes` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `faq_id` INT UNSIGNED NOT NULL,
            `user_id` INT UNSIGNED NOT NULL,
            `vote` TINYINT NOT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_faq_user` (`faq_id`, `user_id`),
            KEY `idx_faq_votes_faq` (`faq_id`, `vote`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        self::$ready = true;
    }

    /** Stored text of a page, or the text it shipped with when staff have not edited it yet. */
    public static function text(Dbexec $db, string $slug): array
    {
        $row = $db->run('SELECT title, body FROM site_pages WHERE slug = ?', [$slug], 'FETCH');
        if (is_array($row)) {
            return ['title' => (string) $row['title'], 'body' => (string) $row['body'], 'stored' => true];
        }
        return ['title' => '', 'body' => self::legacy($slug), 'stored' => false];
    }

    public static function legacy(string $slug): string
    {
        $file = __DIR__ . '/../../../assets/pages/' . $slug . '.txt';
        return in_array($slug, self::PAGES, true) && is_file($file) ? (string) file_get_contents($file) : '';
    }

    /** @return list<array{id: int, title: string, pages: list<array{id: int, title: string, body: string}>}> visible categories with visible pages */
    public static function guide(Dbexec $db, string $guide): array
    {
        $categories = $db->run(
            'SELECT id, title FROM guide_categories WHERE guide = ? AND visible = \'yes\' ORDER BY sort, id', [$guide], 'ALL'
        ) ?: [];
        $pages = $db->run(
            'SELECT p.id, p.category_id, p.title, p.body FROM guide_pages p
               JOIN guide_categories c ON c.id = p.category_id
              WHERE c.guide = ? AND c.visible = \'yes\' AND p.visible = \'yes\' ORDER BY p.sort, p.id', [$guide], 'ALL'
        ) ?: [];
        $result = [];
        foreach ($categories as $category) {
            $result[(int) $category['id']] = ['id' => (int) $category['id'], 'title' => (string) $category['title'], 'pages' => []];
        }
        foreach ($pages as $page) {
            if (isset($result[(int) $page['category_id']])) {
                $result[(int) $page['category_id']]['pages'][] = [
                    'id' => (int) $page['id'], 'title' => (string) $page['title'], 'body' => (string) $page['body'],
                ];
            }
        }
        return array_values(array_filter($result, static fn (array $c): bool => $c['pages'] !== []));
    }

    public const string FAQ_INDEX_CACHE_KEY = 'faq_index_v1';

    public static function invalidateFaqCache(): void
    {
        try {
            \JH\Init\Init::cache()->delete(self::FAQ_INDEX_CACHE_KEY);
        } catch (\Throwable) {
        }
    }

    /**
     * Questions-only FAQ index with curated Top Questions, vote counts, and comment counts.
     * Cached in Redis/app cache for 5 minutes (P1).
     *
     * @return array{top: list<array<string, mixed>>, categories: list<array{id: int, title: string, pages: list<array<string, mixed>>}>}
     */
    public static function faqIndex(Dbexec $db): array
    {
        try {
            $cache = \JH\Init\Init::cache();
            $cached = $cache->get(self::FAQ_INDEX_CACHE_KEY);
            if (\is_array($cached) && isset($cached['top'], $cached['categories'])) {
                return $cached;
            }
        } catch (\Throwable) {
            $cache = null;
        }

        $categories = $db->run(
            "SELECT id, title FROM guide_categories WHERE guide = 'faq' AND visible = 'yes' ORDER BY sort, id",
            null,
            'ALL'
        ) ?: [];
        $pages = $db->run(
            "SELECT p.id, p.category_id, p.title, p.is_top, p.views, p.tags, p.updated_at, c.title AS category_title,
                    COALESCE(v.up_votes, 0) AS up_votes,
                    COALESCE(v.down_votes, 0) AS down_votes,
                    COALESCE(cm.comment_count, 0) AS comment_count
               FROM guide_pages p
               JOIN guide_categories c ON c.id = p.category_id
               LEFT JOIN (
                   SELECT faq_id,
                          SUM(CASE WHEN vote = 1 THEN 1 ELSE 0 END) AS up_votes,
                          SUM(CASE WHEN vote = -1 THEN 1 ELSE 0 END) AS down_votes
                     FROM faq_votes
                    GROUP BY faq_id
               ) v ON v.faq_id = p.id
               LEFT JOIN (
                   SELECT faq, COUNT(*) AS comment_count
                     FROM comments
                    WHERE faq > 0 AND rem = 'no'
                    GROUP BY faq
               ) cm ON cm.faq = p.id
              WHERE c.guide = 'faq' AND c.visible = 'yes' AND p.visible = 'yes'
              ORDER BY p.sort, p.id",
            null,
            'ALL'
        ) ?: [];

        $grouped = [];
        foreach ($categories as $category) {
            $grouped[(int) $category['id']] = [
                'id'    => (int) $category['id'],
                'title' => (string) $category['title'],
                'pages' => [],
            ];
        }

        $top = [];
        foreach ($pages as $page) {
            $up = (int) ($page['up_votes'] ?? 0);
            $down = (int) ($page['down_votes'] ?? 0);
            $item = [
                'id'             => (int) $page['id'],
                'category_id'    => (int) $page['category_id'],
                'category_title' => (string) ($page['category_title'] ?? ''),
                'title'          => (string) $page['title'],
                'is_top'         => !empty($page['is_top']),
                'views'          => (int) ($page['views'] ?? 0),
                'tags'           => self::parseTags((string) ($page['tags'] ?? '')),
                'updated_at'     => (string) ($page['updated_at'] ?? ''),
                'up_votes'       => $up,
                'down_votes'     => $down,
                'score'          => $up - $down,
                'comment_count'  => (int) ($page['comment_count'] ?? 0),
            ];
            if ($item['is_top']) {
                $top[] = $item;
            }
            if (isset($grouped[$item['category_id']])) {
                $grouped[$item['category_id']]['pages'][] = $item;
            }
        }

        $result = [
            'top'        => $top,
            'categories' => array_values(array_filter($grouped, static fn (array $c): bool => $c['pages'] !== [])),
        ];

        if ($cache !== null) {
            try {
                $cache->set(self::FAQ_INDEX_CACHE_KEY, $result, 300);
            } catch (\Throwable) {
            }
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    public static function parseTags(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }
        $parts = array_map(static fn(string $t): string => mb_strtolower(trim($t)), explode(',', $raw));
        return array_values(array_unique(array_filter($parts, static fn(string $t): bool => $t !== '')));
    }

    /**
     * Load a single FAQ question with category metadata, tags, related questions, and siblings.
     *
     * @return array<string, mixed>|null
     */
    public static function faqById(Dbexec $db, int $id, bool $includeHidden = false): ?array
    {
        if ($id < 1) {
            return null;
        }

        $visSql = $includeHidden ? '' : " AND c.visible = 'yes' AND p.visible = 'yes'";
        $row = $db->run(
            "SELECT p.id, p.category_id, p.title, p.body, p.sort, p.visible, p.is_top, p.views, p.tags, p.updated_at,
                    c.title AS category_title, c.visible AS category_visible
               FROM guide_pages p
               JOIN guide_categories c ON c.id = p.category_id
              WHERE p.id = ? AND c.guide = 'faq'{$visSql}
              LIMIT 1",
            [$id],
            'FETCH'
        );
        if (!\is_array($row)) {
            return null;
        }

        $tags = self::parseTags((string) ($row['tags'] ?? ''));
        $related = [];
        if ($tags !== []) {
            $conds = [];
            $params = [$id];
            foreach (array_slice($tags, 0, 5) as $tag) {
                $conds[] = 'LOWER(p.tags) LIKE ?';
                $params[] = '%' . addcslashes($tag, '%_\\') . '%';
            }
            $relRows = $db->run(
                "SELECT p.id, p.title FROM guide_pages p
                   JOIN guide_categories c ON c.id = p.category_id
                  WHERE c.guide = 'faq' AND c.visible = 'yes' AND p.visible = 'yes'
                    AND p.id <> ? AND (" . implode(' OR ', $conds) . ")
                  ORDER BY p.is_top DESC, p.sort, p.id
                  LIMIT 6",
                $params,
                'ALL'
            ) ?: [];
            $related = array_map(static fn (array $r): array => [
                'id'    => (int) $r['id'],
                'title' => (string) $r['title'],
            ], $relRows);
        }

        $siblings = $db->run(
            "SELECT id, title FROM guide_pages
              WHERE category_id = ? AND id <> ? AND visible = 'yes'
              ORDER BY sort, id
              LIMIT 12",
            [(int) $row['category_id'], $id],
            'ALL'
        ) ?: [];

        return [
            'id'               => (int) $row['id'],
            'category_id'      => (int) $row['category_id'],
            'category_title'   => (string) $row['category_title'],
            'category_visible' => (string) $row['category_visible'],
            'title'            => (string) $row['title'],
            'body'             => (string) $row['body'],
            'visible'          => (string) $row['visible'],
            'is_top'           => !empty($row['is_top']),
            'views'            => (int) ($row['views'] ?? 0),
            'tags'             => $tags,
            'tags_raw'         => (string) ($row['tags'] ?? ''),
            'related'          => $related,
            'updated_at'       => (string) ($row['updated_at'] ?? ''),
            'siblings'         => array_map(static fn (array $s): array => [
                'id'    => (int) $s['id'],
                'title' => (string) $s['title'],
            ], $siblings),
        ];
    }

    /** Splits BBCode on [size=4]Heading[/size] lines into [heading => body] (used to import the shipped rules). */
    public static function splitSections(string $text): array
    {
        $parts = preg_split('/\[size=4\]\s*(.*?)\s*\[\/size\]/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $sections = [];
        for ($i = 1; $i + 1 < count($parts); $i += 2) {
            $body = trim($parts[$i + 1]);
            if ($body !== '') {
                $sections[$parts[$i]] = $body;
            }
        }
        if ($sections === [] && trim($text) !== '') {
            $sections[''] = trim($text);
        }
        return $sections;
    }
}
