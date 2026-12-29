<?php
declare(strict_types=1);

use JH\DB\Dbexec;
use JH\Http;
use JH\Page\SitePages;

Http::releaseSessionLock();
$q = trim((string) Http::query('q', ''));
if (mb_strlen($q) < 2) {
    Http::json(['items' => []]);
}

$db = new Dbexec();
$manticoreItems = (new \JH\Search\ContentSearch($db))->searchFaq($q, 12);
if ($manticoreItems !== null) {
    Http::json(['items' => $manticoreItems]);
}

SitePages::ensure($db);
$like = '%' . addcslashes($q, '%_\\') . '%';

$rows = $db->run(
    "SELECT p.id, p.title, p.is_top, c.title AS category_title
       FROM guide_pages p
       JOIN guide_categories c ON c.id = p.category_id
      WHERE c.guide = 'faq' AND c.visible = 'yes' AND p.visible = 'yes'
        AND (p.title LIKE ? OR p.body LIKE ? OR p.tags LIKE ?)
      ORDER BY p.is_top DESC,
               CASE WHEN p.title LIKE ? THEN 0 ELSE 1 END,
               p.sort, p.id
      LIMIT 12",
    [$like, $like, $like, $like],
    'ALL'
) ?: [];

$items = array_map(static fn(array $r): array => [
    'id'             => (int) $r['id'],
    'title'          => (string) $r['title'],
    'category_title' => (string) ($r['category_title'] ?? ''),
    'is_top'         => !empty($r['is_top']),
    'url'            => '/faq/show/' . (int) $r['id'] . '/',
], $rows);

Http::json(['items' => $items]);
