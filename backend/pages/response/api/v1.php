<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Community\Forum;
use JH\DB\Dbexec;
use JH\Feed\FeedXml;
use JH\Http;
use JH\Misc\Misc;
use JH\Network\Network;
use JH\Search\Search;
use JH\Security\ApiKeyService;
use JH\Torrent\BookmarkService;
use JH\Torrent\Category;
use JH\Torrent\View as TorrentView;
use JH\User\Permissions;

$endpoint = (string) Http::attribute('endpoint', '');
$downloadsEnabled = Config::featureEnabled('torrent_downloads_enabled');
Http::releaseSessionLock();
$requiredScope = match ($endpoint) {
    'search'           => 'search',
    'torrent'          => 'torrents',
    'bookmarks'        => 'bookmarks',
    'blogs', 'blog'    => 'blogs',
    'community_forums',
    'community_topics',
    'community_topic'  => 'community',
    'faq_list',
    'faq_show'         => 'faq',
    default            => '',
};

$headers = ['Cache-Control' => 'private, no-store'];
if (!(bool) (Config::siteConfig()['api_enabled'] ?? true)) {
    Http::cachedPrivateJson(['ok' => false, 'error' => 'API is currently disabled by site configuration.'], 503, $headers);
}
$authHeader = (string) (Http::request()->headers->get('Authorization') ?? '');
$rawKey = '';
if (preg_match('/^\s*Bearer\s+(.+)\s*$/i', $authHeader, $m)) {
    $rawKey = trim($m[1]);
} elseif (($xk = (string) (Http::request()->headers->get('X-API-Key') ?? '')) !== '') {
    $rawKey = trim($xk);
}

if ($rawKey === '') {
    Http::cachedPrivateJson(['ok' => false, 'error' => 'Missing API key (use Authorization: Bearer <token> or X-API-Key).'], 401, $headers);
}

$auth = (new ApiKeyService())->authenticate($rawKey, $requiredScope, (string) Network::getIP());
if ($auth === null) {
    Http::cachedPrivateJson(['ok' => false, 'error' => 'Invalid, revoked, or insufficient-scope API key.'], 403, $headers);
}

$uid = $auth['user_id'];
$apiUser = [
    'id'          => $auth['user_id'],
    'username'    => $auth['username'],
    'class'       => $auth['class'],
    'forumbanned' => $auth['forumbanned'],
];
$siteUrl = FeedXml::baseUrl(Config::siteConfig());

if ($endpoint === 'search') {
    if (!Permissions::can($apiUser, 'torrents.view')) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Insufficient permissions to view torrents.'], 403, $headers);
    }
    $q = trim((string) Http::query('q', ''));
    if ($q === '') {
        $q = trim((string) Http::query('s', ''));
    }
    $cat = max(0, (int) Http::query('category', 0));
    $page = max(1, (int) Http::query('page', 1));
    $limit = max(1, min(50, (int) Http::query('limit', 25)));
    $sort = (string) Http::query('sort', 'added');
    $order = strtolower((string) Http::query('order', 'desc')) === 'asc' ? 'asc' : 'desc';

    $search = new Search($sort, $order, true, $limit);
    $search->setPage($page);
    $filters = $cat > 0 ? ['category' => $cat] : [];
    $total = $search->advancedSearch($q, $filters);
    if (!$search->checkStatus()) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Search service unavailable.'], 503, $headers);
    }

    $cats = new Category();
    $items = [];
    foreach ($search->hits() as $h) {
        $tid = (int) ($h['id'] ?? 0);
        if ($tid <= 0) {
            continue;
        }
        $catId = (int) ($h['category'] ?? 0);
        $items[] = [
            'id'           => $tid,
            'name'         => (string) ($h['name'] ?? ''),
            'category_id'  => $catId,
            'category'     => (string) ($cats->cat($catId)['name'] ?? ''),
            'size'         => (int) ($h['size'] ?? 0),
            'seeders'      => (int) ($h['seeders'] ?? 0),
            'leechers'     => (int) ($h['leechers'] ?? 0),
            'added'        => (int) ($h['added'] ?? 0),
            'download_url' => $downloadsEnabled ? $siteUrl . "/torrent/download/t{$tid}/" : null,
        ];
    }

    Http::cachedPrivateJson([
        'ok'    => true,
        'total' => $total,
        'page'  => $page,
        'limit' => $limit,
        'items' => $items,
    ], 200, $headers);
}

if ($endpoint === 'torrent') {
    if (!Permissions::can($apiUser, 'torrents.view')) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Insufficient permissions to view torrents.'], 403, $headers);
    }
    $tid = (int) Http::attribute('id', 0);
    if ($tid <= 0) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Invalid torrent ID.'], 400, $headers);
    }
    $view = new TorrentView($tid);
    $canEditTorrents = Permissions::can($apiUser, 'torrents.edit');
    if (
        !$view->status
        || (!$canEditTorrents && (
            $view->deleted()
            || ($view->torrent['visible'] ?? 'yes') !== 'yes'
            || ($view->torrent['banned'] ?? 'no') === 'yes'
        ))
    ) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Torrent not found.'], 404, $headers);
    }
    $row = $view->torrent;
    Http::cachedPrivateJson([
        'ok'      => true,
        'torrent' => [
            'id'           => $view->id(),
            'name'         => (string) ($row['name'] ?? ''),
            'category_id'  => (int) ($row['category'] ?? 0),
            'category'     => strip_tags($view->category()),
            'size'         => (int) ($row['size'] ?? 0),
            'numfiles'     => (int) ($row['numfiles'] ?? 0),
            'seeders'      => (int) ($row['seeders'] ?? 0),
            'leechers'     => (int) ($row['leechers'] ?? 0),
            'views'        => (int) ($row['views'] ?? 0),
            'hits'         => (int) ($row['hits'] ?? 0),
            'imdb'         => (string) ($row['imdb'] ?? ''),
            'tags'         => (string) ($row['tags'] ?? ''),
            'added'        => (string) ($row['added'] ?? ''),
            'download_url' => $downloadsEnabled ? $siteUrl . "/torrent/download/t{$view->id()}/" : null,
        ],
    ], 200, $headers);
}

if ($endpoint === 'bookmarks') {
    if (!Permissions::can($apiUser, 'torrents.view')) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Insufficient permissions to view torrents.'], 403, $headers);
    }
    $page = max(1, (int) Http::query('page', 1));
    $limit = max(1, min(50, (int) Http::query('limit', 25)));
    $data = (new BookmarkService())->listForUser($uid, $page, $limit);
    $items = [];
    foreach ($data['items'] as $r) {
        $tid = (int) ($r['id'] ?? 0);
        $items[] = [
            'id'           => $tid,
            'name'         => (string) ($r['name'] ?? ''),
            'category_id'  => (int) ($r['category'] ?? 0),
            'size'         => (int) ($r['size'] ?? 0),
            'seeders'      => (int) ($r['seeders'] ?? 0),
            'leechers'     => (int) ($r['leechers'] ?? 0),
            'added'        => (string) ($r['added'] ?? ''),
            'download_url' => $downloadsEnabled ? $siteUrl . "/torrent/download/t{$tid}/" : null,
        ];
    }
    Http::cachedPrivateJson([
        'ok'    => true,
        'total' => $data['total'],
        'page'  => $page,
        'limit' => $limit,
        'items' => $items,
    ], 200, $headers);
}

if ($endpoint === 'blogs') {
    if (!Permissions::can($apiUser, 'blog.view')) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Insufficient permissions to view blogs.'], 403, $headers);
    }

    $rawType = strtolower(trim((string) Http::query('type', 'all')));
    $type = \in_array($rawType, ['news', 'posts', 'all'], true) ? $rawType : 'all';
    $authorId = max(0, (int) Http::query('author', 0));
    $q = mb_substr(trim((string) Http::query('q', '')), 0, 100);
    $page = max(1, (int) Http::query('page', 1));
    $limit = max(1, min(50, (int) Http::query('limit', 25)));
    $offset = ($page - 1) * $limit;

    $where = ["b.status = 'publish'", "b.del = 'no'"];
    $bind = [];
    if ($type === 'news') {
        $where[] = "b.news = 'yes'";
    } elseif ($type === 'posts') {
        $where[] = "b.news = 'no'";
    }
    if ($authorId > 0) {
        $where[] = 'b.pby = ?';
        $bind[] = $authorId;
    }
    if ($q !== '') {
        $needle = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $where[] = "(b.title LIKE ? ESCAPE '!' OR b.body LIKE ? ESCAPE '!')";
        $bind[] = $needle;
        $bind[] = $needle;
    }

    $whereSql = implode(' AND ', $where);
    $db = new Dbexec(true);
    $total = (int) $db->run("SELECT COUNT(*) FROM blog b WHERE {$whereSql}", $bind, 'COUNT');
    $rows = $db->run(
        "SELECT b.id, b.title, b.body, b.pby, b.pon, b.views, b.news, b.comments, u.username
           FROM blog b
           LEFT JOIN users u ON u.id = b.pby
          WHERE {$whereSql}
          ORDER BY b.pon DESC, b.id DESC
          LIMIT {$limit} OFFSET {$offset}",
        $bind,
        'ALL'
    ) ?: [];

    $items = [];
    foreach ($rows as $r) {
        $bid = (int) ($r['id'] ?? 0);
        $title = (string) ($r['title'] ?? '');
        $items[] = [
            'id'               => $bid,
            'title'            => $title,
            'excerpt'          => FeedXml::plainSummary((string) ($r['body'] ?? ''), 280),
            'is_news'          => ($r['news'] ?? 'no') === 'yes',
            'author_id'        => (int) ($r['pby'] ?? 0),
            'author'           => (string) ($r['username'] ?? ''),
            'views'            => (int) ($r['views'] ?? 0),
            'comments_enabled' => ($r['comments'] ?? 'no') === 'yes',
            'posted_at'        => (string) ($r['pon'] ?? ''),
            'url'              => $siteUrl . '/blog/' . Misc::titleUrl($title) . '-b' . $bid . '.html',
        ];
    }

    Http::cachedPrivateJson([
        'ok'    => true,
        'total' => $total,
        'page'  => $page,
        'limit' => $limit,
        'items' => $items,
    ], 200, $headers);
}

if ($endpoint === 'blog') {
    if (!Permissions::can($apiUser, 'blog.view')) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Insufficient permissions to view blogs.'], 403, $headers);
    }

    $bid = (int) Http::attribute('id', 0);
    if ($bid <= 0) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Invalid blog ID.'], 400, $headers);
    }

    $db = new Dbexec(true);
    $r = $db->run(
        "SELECT b.id, b.title, b.body, b.pby, b.pon, b.views, b.news, b.comments, u.username
           FROM blog b
           LEFT JOIN users u ON u.id = b.pby
          WHERE b.id = ? AND b.status = 'publish' AND b.del = 'no'
          LIMIT 1",
        [$bid],
        'FETCH'
    );
    if (!\is_array($r)) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Blog post not found.'], 404, $headers);
    }

    $title = (string) ($r['title'] ?? '');
    Http::cachedPrivateJson([
        'ok'   => true,
        'blog' => [
            'id'               => (int) $r['id'],
            'title'            => $title,
            'body'             => (string) ($r['body'] ?? ''),
            'excerpt'          => FeedXml::plainSummary((string) ($r['body'] ?? ''), 280),
            'is_news'          => ($r['news'] ?? 'no') === 'yes',
            'author_id'        => (int) ($r['pby'] ?? 0),
            'author'           => (string) ($r['username'] ?? ''),
            'views'            => (int) ($r['views'] ?? 0),
            'comments_enabled' => ($r['comments'] ?? 'no') === 'yes',
            'posted_at'        => (string) ($r['pon'] ?? ''),
            'url'              => $siteUrl . '/blog/' . Misc::titleUrl($title) . '-b' . (int) $r['id'] . '.html',
        ],
    ], 200, $headers);
}

if ($endpoint === 'community_forums') {
    $forumSvc = new Forum();
    if (!$forumSvc->isEnabled()) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Community forums are disabled.'], 503, $headers);
    }
    if (!$forumSvc->canVisit($apiUser)) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Insufficient permissions to view community forums.'], 403, $headers);
    }

    $forums = $forumSvc->forums($apiUser);
    $items = [];
    foreach ($forums as $f) {
        $slug = (string) ($f['slug'] ?? '');
        $items[] = [
            'id'                 => (int) ($f['id'] ?? 0),
            'group_id'           => (int) ($f['group_id'] ?? 0),
            'group_name'         => (string) ($f['group_name'] ?? ''),
            'name'               => (string) ($f['name'] ?? ''),
            'slug'               => $slug,
            'description'        => (string) ($f['description'] ?? ''),
            'topic_count'        => (int) ($f['topic_count'] ?? 0),
            'post_count'         => (int) ($f['post_count'] ?? 0),
            'last_topic_id'      => $f['last_topic_id'] !== null ? (int) $f['last_topic_id'] : null,
            'last_topic_subject' => $f['last_topic_subject'],
            'url'                => $siteUrl . '/community/' . rawurlencode($slug) . '/',
        ];
    }

    Http::cachedPrivateJson([
        'ok'    => true,
        'total' => \count($items),
        'items' => $items,
    ], 200, $headers);
}

if ($endpoint === 'community_topics') {
    $forumSvc = new Forum();
    if (!$forumSvc->isEnabled()) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Community forums are disabled.'], 503, $headers);
    }
    if (!$forumSvc->canVisit($apiUser)) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Insufficient permissions to view community forums.'], 403, $headers);
    }

    $forumParam = trim((string) Http::query('forum', ''));
    $forumId = null;
    if ($forumParam !== '') {
        $forum = ctype_digit($forumParam)
            ? $forumSvc->forum((int) $forumParam)
            : $forumSvc->forumBySlug($forumParam);
        if ($forum === null) {
            Http::cachedPrivateJson(['ok' => false, 'error' => 'Forum not found.'], 404, $headers);
        }
        if (!$forumSvc->canRead($forum, $apiUser)) {
            Http::cachedPrivateJson(['ok' => false, 'error' => 'Access denied for this forum.'], 403, $headers);
        }
        $forumId = (int) $forum['id'];
    }

    $q = trim((string) Http::query('q', ''));
    $page = max(1, (int) Http::query('page', 1));
    $limit = max(1, min(50, (int) Http::query('limit', 25)));
    $listing = $forumSvc->recentTopics($apiUser, $forumId, $q, $page, $limit, false);

    $items = [];
    foreach ($listing['rows'] as $r) {
        $items[] = [
            'id'           => (int) ($r['id'] ?? 0),
            'forum_id'     => (int) ($r['forumid'] ?? 0),
            'forum_slug'   => (string) ($r['forum_slug'] ?? ''),
            'forum_name'   => (string) ($r['forum_name'] ?? ''),
            'subject'      => (string) ($r['subject'] ?? ''),
            'author_id'    => (int) ($r['author_id'] ?? 0),
            'author'       => (string) ($r['author_name'] ?? ''),
            'locked'       => ($r['locked'] ?? 'no') === 'yes',
            'sticky'       => ($r['sticky'] ?? 'no') === 'yes',
            'views'        => (int) ($r['views'] ?? 0),
            'reply_count'  => (int) ($r['reply_count'] ?? 0),
            'last_post_at' => (string) ($r['last_post_at'] ?? ''),
            'url'          => $siteUrl . '/community/topic/' . (string) ($r['topic_slug'] ?? '') . '/1/',
        ];
    }

    Http::cachedPrivateJson([
        'ok'    => true,
        'total' => $listing['total'],
        'page'  => $page,
        'limit' => $limit,
        'items' => $items,
    ], 200, $headers);
}

if ($endpoint === 'community_topic') {
    $forumSvc = new Forum();
    if (!$forumSvc->isEnabled()) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Community forums are disabled.'], 503, $headers);
    }
    if (!$forumSvc->canVisit($apiUser)) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Insufficient permissions to view community forums.'], 403, $headers);
    }

    $topicId = (int) Http::attribute('id', 0);
    if ($topicId <= 0) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Invalid topic ID.'], 400, $headers);
    }

    $topic = $forumSvc->topic($topicId);
    if ($topic === null) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Topic not found.'], 404, $headers);
    }
    if (!$forumSvc->canRead($topic, $apiUser)) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Access denied for this topic.'], 403, $headers);
    }

    $page = max(1, (int) Http::query('page', 1));
    $limit = max(1, min(50, (int) Http::query('limit', 25)));
    $posts = $forumSvc->posts($topicId, $page, $limit);
    $topicSlug = Forum::topicSlugId((string) ($topic['subject'] ?? ''), $topicId);

    $postItems = [];
    foreach ($posts['rows'] as $p) {
        $postItems[] = [
            'id'        => (int) ($p['id'] ?? 0),
            'author_id' => (int) ($p['userid'] ?? 0),
            'author'    => (string) ($p['author_name'] ?? ''),
            'body'      => (string) ($p['body'] ?? ''),
            'added'     => (string) ($p['added'] ?? ''),
            'edited_at' => $p['editedat'] ?? null,
        ];
    }

    Http::cachedPrivateJson([
        'ok'    => true,
        'topic' => [
            'id'         => $topicId,
            'forum_id'   => (int) ($topic['forumid'] ?? 0),
            'forum_slug' => (string) ($topic['forum_slug'] ?? ''),
            'forum_name' => (string) ($topic['forum_name'] ?? ''),
            'subject'    => (string) ($topic['subject'] ?? ''),
            'author_id'  => (int) ($topic['userid'] ?? 0),
            'author'     => (string) ($topic['author_name'] ?? ''),
            'locked'     => ($topic['locked'] ?? 'no') === 'yes',
            'sticky'     => ($topic['sticky'] ?? 'no') === 'yes',
            'views'      => (int) ($topic['views'] ?? 0),
            'url'        => $siteUrl . '/community/topic/' . $topicSlug . '/1/',
        ],
        'posts' => [
            'total' => $posts['total'],
            'page'  => $posts['page'],
            'limit' => $posts['limit'],
            'items' => $postItems,
        ],
    ], 200, $headers);
}

if ($endpoint === 'faq_list') {
    $db = new Dbexec();
    \JH\Page\SitePages::ensure($db);
    $index = \JH\Page\SitePages::faqIndex($db);
    Http::cachedPrivateJson([
        'ok'         => true,
        'top'        => $index['top'],
        'categories' => $index['categories'],
    ], 200, $headers);
}

if ($endpoint === 'faq_show') {
    $faqId = (int) Http::attribute('id', 0);
    if ($faqId <= 0) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'Invalid FAQ ID.'], 400, $headers);
    }
    $db = new Dbexec();
    \JH\Page\SitePages::ensure($db);
    $faq = \JH\Page\SitePages::faqById($db, $faqId, false);
    if ($faq === null) {
        Http::cachedPrivateJson(['ok' => false, 'error' => 'FAQ item not found.'], 404, $headers);
    }
    $votes = (new \JH\Page\FaqVotes($db))->summary($faqId, $uid);
    Http::cachedPrivateJson([
        'ok'    => true,
        'faq'   => $faq,
        'votes' => ['up' => $votes['up'], 'down' => $votes['down'], 'score' => $votes['score']],
    ], 200, $headers);
}

Http::json(['ok' => false, 'error' => 'Not found.'], 404, $headers);
