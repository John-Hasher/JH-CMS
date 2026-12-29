<?php
declare(strict_types=1);

namespace JH\Community;

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\User\Permissions;
use JH\User\Achievement;

final class Forum
{
    public const PAGE_SIZE = 20;

    private array $config;
    private Dbexec $db;
    private static bool $slugsSynchronized = false;

    public function __construct(?Dbexec $db = null)
    {
        $this->config = Config::siteConfig();
        $this->db = $db ?? new Dbexec(throwOnError: true);
    }

    public function isEnabled(): bool
    {
        return (bool) ($this->config['FORUMS'] ?? false);
    }

    public function topicsPerPage(): int
    {
        return max(1, min(100, (int) ($this->config['forum_topics_per_page'] ?? self::PAGE_SIZE)));
    }

    public function repliesPerPage(): int
    {
        return max(1, min(100, (int) ($this->config['forum_replies_per_page'] ?? self::PAGE_SIZE)));
    }

    public function canVisit(array $user): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }

        if ((int) ($user['id'] ?? 0) <= 0) {
            return (bool) ($this->config['FORUMS_GUESTREAD'] ?? false);
        }

        return ($user['forumbanned'] ?? 'no') !== 'yes'
            && (Permissions::can($user, 'admin.full') || Permissions::can($user, 'forum.view'));
    }

    public function canRead(array $forum, array $user): bool
    {
        if (!$this->canVisit($user)) {
            return false;
        }

        if ((int) ($user['id'] ?? 0) <= 0) {
            return ($forum['group_guest_read'] ?? 'yes') === 'yes'
                && ($forum['guest_read'] ?? 'no') === 'yes'
                && in_array($forum['topic_guest_read'] ?? 'inherit', ['inherit', 'yes'], true);
        }

        $minimum = max(
            (int) ($forum['group_minclassread'] ?? 1),
            (int) ($forum['minclassread'] ?? 1),
            (int) ($forum['topic_minclassread'] ?? 0)
        );
        return (int) ($user['class'] ?? 0) >= $minimum;
    }

    public function canWrite(array $forum, array $user): bool
    {
        $minimum = max(
            (int) ($forum['group_minclasswrite'] ?? 1),
            (int) ($forum['minclasswrite'] ?? 1),
            (int) ($forum['topic_minclasswrite'] ?? 0)
        );
        return (int) ($user['id'] ?? 0) > 0
            && $this->canRead($forum, $user)
            && (int) ($user['class'] ?? 0) >= $minimum;
    }

    public function forums(array $user): array
    {
        if (!$this->canVisit($user)) {
            return [];
        }

        $this->synchronizeSlugs();
        $rows = $this->db->run(
            'SELECT f.id, f.group_id, f.name, f.slug, f.description, f.category, f.minclassread, f.minclasswrite, f.guest_read, f.allow_new_topics,
                    g.name AS group_name, g.description AS group_description,
                    g.minclassread AS group_minclassread, g.minclasswrite AS group_minclasswrite, g.guest_read AS group_guest_read
               FROM forum_forums f JOIN forum_groups g ON g.id = f.group_id
              ORDER BY g.sort, g.name, f.sort, f.name',
            null,
            'ALL'
        ) ?: [];

        $visible = [];
        $forumIds = [];
        foreach ($rows as $row) {
            if (!$this->canRead($row, $user)) continue;
            $fid = (int) $row['id'];
            $forumIds[] = $fid;
            $row['topic_count'] = 0;
            $row['post_count'] = 0;
            $row['last_topic_id'] = null;
            $row['last_topic_subject'] = null;
            $row['last_topic_slug'] = null;
            $visible[$fid] = $row;
        }
        if ($forumIds === []) {
            return [];
        }

        [$access, $accessBind] = $this->topicAccess($user);
        $marks = implode(',', array_fill(0, \count($forumIds), '?'));

        $counts = $this->db->run(
            "SELECT t.forumid, COUNT(DISTINCT t.id) AS topic_count, COUNT(p.id) AS post_count
               FROM forum_topics t
               JOIN forum_forums f ON f.id = t.forumid
               JOIN forum_groups g ON g.id = f.group_id
               LEFT JOIN forum_posts p ON p.topicid = t.id
              WHERE t.forumid IN ({$marks}) AND {$access}
              GROUP BY t.forumid",
            [...$forumIds, ...$accessBind],
            'ALL'
        ) ?: [];
        foreach ($counts as $c) {
            $fid = (int) $c['forumid'];
            if (isset($visible[$fid])) {
                $visible[$fid]['topic_count'] = (int) $c['topic_count'];
                $visible[$fid]['post_count'] = (int) $c['post_count'];
            }
        }

        $latestRows = $this->db->run(
            "SELECT t.forumid, t.id, t.subject
               FROM forum_topics t
               JOIN (
                   SELECT t.forumid, MAX(t.lastpost) AS max_lp
                     FROM forum_topics t
                     JOIN forum_forums f ON f.id = t.forumid
                     JOIN forum_groups g ON g.id = f.group_id
                    WHERE t.forumid IN ({$marks}) AND {$access}
                    GROUP BY t.forumid
               ) m ON m.forumid = t.forumid AND t.lastpost = m.max_lp
               JOIN forum_forums f ON f.id = t.forumid
               JOIN forum_groups g ON g.id = f.group_id
              WHERE {$access}
              ORDER BY t.id DESC",
            [...$forumIds, ...$accessBind, ...$accessBind],
            'ALL'
        ) ?: [];
        foreach ($latestRows as $lr) {
            $fid = (int) $lr['forumid'];
            if (isset($visible[$fid]) && $visible[$fid]['last_topic_id'] === null) {
                $visible[$fid]['last_topic_id'] = (int) $lr['id'];
                $visible[$fid]['last_topic_subject'] = (string) $lr['subject'];
                $visible[$fid]['last_topic_slug'] = self::topicSlugId((string) $lr['subject'], (int) $lr['id']);
            }
        }

        return array_values($visible);
    }

    public function groups(array $user, int $page = 1): array
    {
        $forums = $this->forums($user);
        $total = count($forums);
        $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $totalPages);
        $forums = array_slice($forums, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $groups = [];
        foreach ($forums as $forum) {
            $id = (int) $forum['group_id'];
            if (!isset($groups[$id])) {
                $groups[$id] = [
                    'id' => $id,
                    'name' => $forum['group_name'],
                    'description' => $forum['group_description'],
                    'forums' => [],
                ];
            }
            $groups[$id]['forums'][] = $forum;
        }
        return [
            'groups' => array_values($groups),
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
        ];
    }

    public function searchTopics(string $query, int $page, array $user): array
    {
        $query = mb_substr(trim($query), 0, 100);
        if ($query === '' || !$this->canVisit($user)) {
            return ['rows' => [], 'page' => 1, 'total' => 0, 'totalPages' => 1];
        }

        [$access, $accessBind] = $this->topicAccess($user);
        $perPage = $this->topicsPerPage();
        $joins = ' FROM forum_topics t JOIN forum_forums f ON f.id = t.forumid JOIN forum_groups g ON g.id = f.group_id ';

        // Try Manticore content index first for faster, relevance-ranked search.
        $manticore = (new \JH\Search\ContentSearch($this->db))->searchThreadIds($query, $page, $perPage, $user);
        if ($manticore !== null) {
            $total = (int) $manticore['total'];
            $ids = $manticore['ids'];
            $totalPages = max(1, (int) ceil($total / $perPage));
            $page = min(max(1, $page), $totalPages);
            if ($total === 0 || $ids === []) {
                return ['rows' => [], 'page' => $page, 'total' => $total, 'totalPages' => $totalPages];
            }
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $rows = $this->db->run(
                'SELECT t.id, t.subject, t.userid AS author_id, t.locked, t.sticky, t.views, f.name AS forum_name,
                        author.username AS author_name,
                        GREATEST((SELECT COUNT(*) FROM forum_posts p WHERE p.topicid = t.id) - 1, 0) AS reply_count,
                        lp.added AS last_post_at
                   ' . $joins . '
                   LEFT JOIN users author ON author.id = t.userid
                   LEFT JOIN forum_posts lp ON lp.id = t.lastpost
                  WHERE ' . $access . ' AND t.id IN (' . $placeholders . ')
                  ORDER BY FIELD(t.id, ' . $placeholders . ')',
                [...$accessBind, ...$ids, ...$ids],
                'ALL'
            ) ?: [];
            foreach ($rows as &$row) {
                $row['topic_slug'] = self::topicSlugId((string) ($row['subject'] ?? ''), (int) $row['id']);
            }
            unset($row);

            return [
                'rows' => $rows,
                'page' => $page,
                'total' => $total,
                'totalPages' => $totalPages,
            ];
        }

        $useFulltext = mb_strlen($query) >= 3 && preg_match('/[\p{L}\p{N}]{3,}/u', $query) === 1;
        if ($useFulltext) {
            $ftQuery = trim((string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $query));
            $terms = array_values(array_filter(explode(' ', $ftQuery), static fn(string $t): bool => mb_strlen($t) >= 3));
            $booleanExpr = implode(' ', array_map(static fn(string $t): string => '+' . $t . '*', array_slice($terms, 0, 8)));
            $where = $access . ' AND (MATCH(t.subject) AGAINST(? IN BOOLEAN MODE) OR EXISTS (
                SELECT 1 FROM forum_posts matched_post
                 WHERE matched_post.topicid = t.id AND MATCH(matched_post.body) AGAINST(? IN BOOLEAN MODE)
            ))';
            $bind = [...$accessBind, $booleanExpr, $booleanExpr];
        } else {
            $needle = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where = $access . " AND (t.subject LIKE ? ESCAPE '!' OR EXISTS (
                SELECT 1 FROM forum_posts matched_post
                 WHERE matched_post.topicid = t.id AND matched_post.body LIKE ? ESCAPE '!'
            ))";
            $bind = [...$accessBind, $needle, $needle];
        }
        $total = (int) $this->db->run('SELECT COUNT(*)' . $joins . ' WHERE ' . $where, $bind, 'COUNT');
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $totalPages);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->run(
            'SELECT t.id, t.subject, t.userid AS author_id, t.locked, t.sticky, t.views, f.name AS forum_name,
                    author.username AS author_name,
                    GREATEST((SELECT COUNT(*) FROM forum_posts p WHERE p.topicid = t.id) - 1, 0) AS reply_count,
                    lp.added AS last_post_at
               ' . $joins . '
               LEFT JOIN users author ON author.id = t.userid
               LEFT JOIN forum_posts lp ON lp.id = t.lastpost
              WHERE ' . $where . '
              ORDER BY t.lastpost DESC, t.id DESC
              LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $bind,
            'ALL'
        ) ?: [];
        foreach ($rows as &$row) {
            $row['topic_slug'] = self::topicSlugId((string) ($row['subject'] ?? ''), (int) $row['id']);
        }
        unset($row);

        return [
            'rows' => $rows,
            'page' => $page,
            'total' => $total,
            'totalPages' => $totalPages,
        ];
    }

    public function forum(int $forumId): ?array
    {
        $this->synchronizeSlugs();
        $row = $this->db->run(
            'SELECT f.id, f.group_id, f.name, f.slug, f.description, f.category, f.minclassread, f.minclasswrite, f.guest_read, f.allow_new_topics,
                    g.name AS group_name, g.minclassread AS group_minclassread,
                    g.minclasswrite AS group_minclasswrite, g.guest_read AS group_guest_read
               FROM forum_forums f JOIN forum_groups g ON g.id = f.group_id WHERE f.id = ?',
            [$forumId],
            'FETCH'
        );
        return is_array($row) ? $row : null;
    }

    public function forumBySlug(string $slug): ?array
    {
        $this->synchronizeSlugs();
        $row = $this->db->run(
            'SELECT f.id, f.group_id, f.name, f.slug, f.description, f.category, f.minclassread, f.minclasswrite, f.guest_read, f.allow_new_topics,
                    g.name AS group_name, g.minclassread AS group_minclassread,
                    g.minclasswrite AS group_minclasswrite, g.guest_read AS group_guest_read
               FROM forum_forums f JOIN forum_groups g ON g.id = f.group_id WHERE f.slug = ?',
            [$slug], 'FETCH'
        );
        return is_array($row) ? $row : null;
    }

    public function ensureSlugs(): void
    {
        $this->synchronizeSlugs();
    }

    public function topics(int $forumId, int $page = 1, ?array $user = null): array
    {
        $user ??= Config::GUESTS;
        [$access, $accessBind] = $this->topicAccess($user);
        $joins = ' FROM forum_topics t JOIN forum_forums f ON f.id = t.forumid JOIN forum_groups g ON g.id = f.group_id ';
        $total = (int) $this->db->run('SELECT COUNT(*)' . $joins . ' WHERE t.forumid = ? AND ' . $access, [$forumId, ...$accessBind], 'COUNT');
        $postTotal = (int) $this->db->run(
            'SELECT COUNT(*) FROM forum_posts p JOIN forum_topics t ON t.id = p.topicid JOIN forum_forums f ON f.id = t.forumid JOIN forum_groups g ON g.id = f.group_id WHERE t.forumid = ? AND ' . $access,
            [$forumId, ...$accessBind], 'COUNT'
        );
        $perPage = $this->topicsPerPage();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $totalPages);
        $offset = ($page - 1) * $perPage;
        $rows = $this->db->run(
            'SELECT t.id, t.subject, t.userid AS author_id, t.locked, t.sticky, t.views, t.lastpost,
                    t.minclassread AS topic_minclassread, t.minclasswrite AS topic_minclasswrite, t.guest_read AS topic_guest_read,
                    author.username AS author_name,
                    GREATEST((SELECT COUNT(*) FROM forum_posts p WHERE p.topicid = t.id) - 1, 0) AS reply_count,
                    lp.added AS last_post_at,
                    lpu.username AS last_poster
               FROM forum_topics t JOIN forum_forums f ON f.id = t.forumid JOIN forum_groups g ON g.id = f.group_id
               LEFT JOIN users author ON author.id = t.userid
               LEFT JOIN forum_posts lp ON lp.id = t.lastpost
               LEFT JOIN users lpu ON lpu.id = lp.userid
              WHERE t.forumid = ? AND ' . $access . '
              ORDER BY (t.sticky = \'yes\') DESC, t.lastpost DESC, t.id DESC
              LIMIT ' . $perPage . ' OFFSET ' . $offset,
            [$forumId, ...$accessBind],
            'ALL'
        ) ?: [];
        foreach ($rows as &$row) {
            $row['topic_slug'] = self::topicSlugId((string) ($row['subject'] ?? ''), (int) $row['id']);
        }
        unset($row);

        return [
            'rows' => $rows,
            'page' => $page,
            'total' => $total,
            'totalPages' => $totalPages,
            'postTotal' => $postTotal,
        ];
    }

    public function recentTopics(array $user, ?int $forumId = null, string $query = '', int $page = 1, int $limit = 25, bool $includeBody = false): array
    {
        $limit = max(1, min(50, $limit));
        $page = max(1, $page);
        if (!$this->canVisit($user)) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'totalPages' => 1, 'limit' => $limit];
        }

        [$access, $bind] = $this->topicAccess($user);
        $where = [$access];
        if ($forumId !== null && $forumId > 0) {
            $where[] = 't.forumid = ?';
            $bind[] = $forumId;
        }
        $query = mb_substr(trim($query), 0, 100);
        if ($query !== '') {
            $needle = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where[] = "(t.subject LIKE ? ESCAPE '!' OR EXISTS (
                SELECT 1 FROM forum_posts mp
                 WHERE mp.topicid = t.id AND mp.body LIKE ? ESCAPE '!'
            ))";
            $bind[] = $needle;
            $bind[] = $needle;
        }

        $whereSql = implode(' AND ', $where);
        $joins = ' FROM forum_topics t JOIN forum_forums f ON f.id = t.forumid JOIN forum_groups g ON g.id = f.group_id ';
        $total = (int) $this->db->run('SELECT COUNT(*)' . $joins . ' WHERE ' . $whereSql, $bind, 'COUNT');
        $totalPages = max(1, (int) ceil($total / $limit));
        $offset = ($page - 1) * $limit;
        $bodyCol = $includeBody
            ? ", (SELECT p.body FROM forum_posts p WHERE p.topicid = t.id ORDER BY p.id ASC LIMIT 1) AS opening_body"
            : '';
        $orderSql = ($forumId !== null ? "(t.sticky = 'yes') DESC, " : '') . 't.lastpost DESC, t.id DESC';

        $rows = $this->db->run(
            'SELECT t.id, t.forumid, t.subject, t.userid AS author_id, t.locked, t.sticky, t.views, t.lastpost,
                    f.name AS forum_name, f.slug AS forum_slug, author.username AS author_name,
                    GREATEST((SELECT COUNT(*) FROM forum_posts p WHERE p.topicid = t.id) - 1, 0) AS reply_count,
                    (SELECT p.added FROM forum_posts p WHERE p.topicid = t.id ORDER BY p.id DESC LIMIT 1) AS last_post_at'
                    . $bodyCol
                    . $joins
                    . ' LEFT JOIN users author ON author.id = t.userid
                      WHERE ' . $whereSql . '
                      ORDER BY ' . $orderSql . '
                      LIMIT ' . $limit . ' OFFSET ' . $offset,
            $bind,
            'ALL'
        ) ?: [];
        foreach ($rows as &$row) {
            $row['topic_slug'] = self::topicSlugId((string) ($row['subject'] ?? ''), (int) $row['id']);
        }
        unset($row);

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'totalPages' => $totalPages,
            'limit' => $limit,
        ];
    }

    public function topic(int $topicId): ?array
    {
        $row = $this->db->run(
                'SELECT t.id, t.forumid, t.userid, t.subject, t.locked, t.sticky, t.views,
                    t.minclassread AS topic_minclassread, t.minclasswrite AS topic_minclasswrite, t.guest_read AS topic_guest_read,
                    f.name AS forum_name, f.slug AS forum_slug, f.description AS forum_description,
                    f.minclassread, f.minclasswrite, f.guest_read,
                    g.minclassread AS group_minclassread, g.minclasswrite AS group_minclasswrite, g.guest_read AS group_guest_read,
                    u.username AS author_name
               FROM forum_topics t
               JOIN forum_forums f ON f.id = t.forumid
                   JOIN forum_groups g ON g.id = f.group_id
               LEFT JOIN users u ON u.id = t.userid
              WHERE t.id = ?',
            [$topicId],
            'FETCH'
        );
        return \is_array($row) ? $row : null;
    }

    public function topicForPost(int $postId): ?array
    {
        $row = $this->db->run('SELECT topicid FROM forum_posts WHERE id = ?', [$postId], 'FETCH');
        return \is_array($row) ? $this->topic((int) $row['topicid']) : null;
    }

    public function openingPost(int $topicId): ?array
    {
        $row = $this->db->run(
            'SELECT id, body FROM forum_posts WHERE topicid = ? ORDER BY id ASC LIMIT 1',
            [$topicId],
            'FETCH'
        );
        return is_array($row) ? $row : null;
    }

    public function posts(int $topicId, int $page = 1, ?int $perPage = null): array
    {
        $total = (int) $this->db->run('SELECT COUNT(*) FROM forum_posts WHERE topicid = ?', [$topicId], 'COUNT');
        $limit = $perPage !== null ? max(1, min(50, $perPage)) : $this->repliesPerPage();
        $totalPages = max(1, (int) ceil($total / $limit));
        $page = min(max(1, $page), $totalPages);
        $offset = ($page - 1) * $limit;
        $rows = $this->db->run(
            'SELECT p.id, p.userid, p.added, p.body, p.editedat, u.username AS author_name, u.signature
               FROM forum_posts p LEFT JOIN users u ON u.id = p.userid
              WHERE p.topicid = ?
              ORDER BY p.id ASC
              LIMIT ' . $limit . ' OFFSET ' . $offset,
            [$topicId],
            'ALL'
        ) ?: [];

        return [
            'rows' => $rows,
            'page' => $page,
            'total' => $total,
            'totalPages' => $totalPages,
            'limit' => $limit,
        ];
    }

    public function post(int $postId): ?array
{
    if ($postId <= 0) {
        return null;
    }

    $row = $this->db->run(
        'SELECT id, topicid, userid, added, body, editedat, editedby FROM forum_posts WHERE id = ?',
        [$postId],
        'FETCH'
    );
    return is_array($row) ? $row : null;
}

public function updatePostContent(int $postId, int $actorId, string $body): bool
{
    $body = trim($body);
    $post = $this->post($postId);
    if ($postId <= 0 || $actorId <= 0 || $body === '' || mb_strlen($body) > 50000 || !$post) {
        return false;
    }

    $this->db->run(
        'UPDATE forum_posts SET body = ?, editedby = ?, editedat = NOW() WHERE id = ?',
        [$body, $actorId, $postId]
    );
    $topicId = (int) ($post['topicid'] ?? 0);
    if ($topicId > 0) {
        \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->syncThread($topicId));
    }
    return true;
}

public function postPage(int $topicId, int $postId): int
{
    // Posts are ordered by id ASC in posts(), so position = number of posts up to and including this one.
    $position = (int) $this->db->run(
        'SELECT COUNT(*) FROM forum_posts WHERE topicid = ? AND id <= ?',
        [$topicId, $postId],
        'COUNT'
    );
    return max(1, (int) ceil($position / $this->repliesPerPage()));
}

public function postUrl(array $topic, int $postId, bool $reported = false): string
{
    return '/community/topic/' . self::topicSlugId((string) $topic['subject'], (int) $topic['id'])
        . '/' . $this->postPage((int) $topic['id'], $postId) . '/'
        . ($reported ? '?reported=1' : '') . '#post' . $postId;
}

    public function recordView(int $topicId): void
    {
        $this->db->run('UPDATE forum_topics SET views = views + 1 WHERE id = ?', [$topicId]);
    }

    public function updateTopicContent(int $topicId, int $actorId, string $subject, string $body, ?bool $sticky = null): bool
    {
        $subject = trim($subject);
        $body = trim($body);
        $openingPost = $this->openingPost($topicId);
        if ($topicId <= 0 || $actorId <= 0 || !$openingPost || $subject === '' || mb_strlen($subject) > 260 || $body === '' || mb_strlen($body) > 50000) {
            return false;
        }

        $this->db->begin();
        try {
            if ($sticky === null) {
                $this->db->run('UPDATE forum_topics SET subject = ? WHERE id = ?', [$subject, $topicId]);
            } else {
                $this->db->run(
                    'UPDATE forum_topics SET subject = ?, sticky = ? WHERE id = ?',
                    [$subject, $sticky ? 'yes' : 'no', $topicId]
                );
            }
            $this->db->run(
                'UPDATE forum_posts SET body = ?, editedby = ?, editedat = NOW() WHERE id = ? AND topicid = ?',
                [$body, $actorId, (int) $openingPost['id'], $topicId]
            );
            $this->db->commit();
            \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->syncThread($topicId));
            return true;
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function deleteTopic(int $topicId): bool
    {
        if ($topicId <= 0 || !is_array($this->db->run('SELECT id FROM forum_topics WHERE id = ?', [$topicId], 'FETCH'))) {
            return false;
        }

        $this->db->begin();
        try {
            (new \JH\Attachment\AttachmentService($this->db))->deleteForForumTopic($topicId);
            $this->db->run('DELETE FROM forum_poll_votes WHERE poll_id IN (SELECT id FROM forum_polls WHERE post_id IN (SELECT id FROM forum_posts WHERE topicid = ?))', [$topicId]);
            $this->db->run('DELETE FROM forum_poll_options WHERE poll_id IN (SELECT id FROM forum_polls WHERE post_id IN (SELECT id FROM forum_posts WHERE topicid = ?))', [$topicId]);
            $this->db->run('DELETE FROM forum_polls WHERE post_id IN (SELECT id FROM forum_posts WHERE topicid = ?)', [$topicId]);
            $this->db->run('DELETE FROM forum_readposts WHERE topicid = ?', [$topicId]);
            $this->db->run('DELETE FROM forum_post_votes WHERE post_id IN (SELECT id FROM forum_posts WHERE topicid = ?)', [$topicId]);
            $this->db->run('DELETE FROM forum_posts WHERE topicid = ?', [$topicId]);
            $this->db->run('DELETE FROM forum_topics WHERE id = ?', [$topicId]);
            $this->db->commit();
            \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->delete(\JH\Search\ContentSearch::TYPE_THREAD, $topicId));
            return true;
        } catch (\Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function createTopic(int $forumId, array $user, string $subject, string $body): int|false
    {
        $forum = $this->forum($forumId);
        $subject = trim($subject);
        $body = trim($body);
        if (!$forum || ($forum['allow_new_topics'] ?? 'yes') !== 'yes' || !$this->canWrite($forum, $user) || $subject === '' || mb_strlen($subject) > 260 || $body === '' || mb_strlen($body) > 50000) {
            return false;
        }

        $this->db->begin();
        try {
            $this->db->run('INSERT INTO forum_topics (userid, forumid, subject) VALUES (?, ?, ?)', [(int) $user['id'], $forumId, $subject]);
            $topicId = (int) $this->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            $this->db->run(
                'INSERT INTO forum_posts (topicid, userid, added, body) VALUES (?, ?, ?, ?)',
                [$topicId, (int) $user['id'], date('Y-m-d H:i:s'), $body]
            );
            $postId = (int) $this->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            $this->db->run('UPDATE forum_topics SET lastpost = ? WHERE id = ?', [$postId, $topicId]);
            $this->db->commit();
            $this->track((int) $user['id'], 'thread', $topicId, 'forum_topics');
            \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->syncThread($topicId));
            return $topicId;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function reply(int $topicId, array $user, string $body): int|false
    {
        $topic = $this->topic($topicId);
        $body = trim($body);
        if (!$topic || $topic['locked'] === 'yes' || !$this->canWrite($topic, $user) || $body === '' || mb_strlen($body) > 50000) {
            return false;
        }

        $this->db->begin();
        try {
            $postId = (int)$this->db->run(
                    'INSERT INTO forum_posts (topicid, userid, added, body) VALUES (?, ?, ?, ?)',
                    [$topicId, (int) $user['id'], date('Y-m-d H:i:s'), $body],
                    'ID'
                    );
            //$postId = (int) $this->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            $this->db->run('UPDATE forum_topics SET lastpost = ? WHERE id = ?', [$postId, $topicId]);
            $this->db->commit();
            $this->track((int) $user['id'], 'forum_reply', $postId, 'forum_replies');
            \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->syncThread($topicId));
            return $postId;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Reputation and counters are extras: a failure here must not undo a saved post. */
    private function track(int $userId, ?string $reputationAction, int $refId, string $counter): void
    {
        try {
            \JH\User\UserStats::increment($userId, $counter);
        } catch (\Throwable $e) {
            (new \JH\Log())->error('reputation', 'Forum tracking failed', ['ref' => $refId, 'counter' => $counter, 'error' => $e->getMessage()]);
        }
    }

    /** Newest topics the user may read, for sidebar blocks. @return list<array{id:int,subject:string,topic_slug:string,author:string,created:?string}> */
    public function newTopics(array $user, int $limit = 6): array
    {
        if (!$this->canVisit($user)) {
            return [];
        }
        $limit = max(1, min(20, $limit));
        [$access, $bind] = $this->topicAccess($user);
        $rows = $this->db->run(
            'SELECT t.id, t.subject, author.username AS author_name,
                    (SELECT p.added FROM forum_posts p WHERE p.topicid = t.id ORDER BY p.id ASC LIMIT 1) AS created_at
               FROM forum_topics t
               JOIN forum_forums f ON f.id = t.forumid
               JOIN forum_groups g ON g.id = f.group_id
               LEFT JOIN users author ON author.id = t.userid
              WHERE ' . $access . '
              ORDER BY t.id DESC LIMIT ' . $limit,
            $bind, 'ALL'
        );
        $topics = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $topics[] = [
                'id' => (int) $row['id'],
                'subject' => (string) $row['subject'],
                'topic_slug' => self::topicSlugId((string) $row['subject'], (int) $row['id']),
                'author' => (string) ($row['author_name'] ?? ''),
                'created' => $row['created_at'] !== null ? (string) $row['created_at'] : null,
            ];
        }
        return $topics;
    }

    private function latestTopic(int $forumId, array $user): ?array
    {
        [$access, $bind] = $this->topicAccess($user);
        $row = $this->db->run(
            'SELECT t.id, t.subject
               FROM forum_topics t
               JOIN forum_forums f ON f.id = t.forumid
               JOIN forum_groups g ON g.id = f.group_id
              WHERE t.forumid = ? AND ' . $access . '
              ORDER BY t.lastpost DESC, t.id DESC LIMIT 1',
            [$forumId, ...$bind], 'FETCH'
        );
        return is_array($row) ? $row : null;
    }

    private function topicAccess(array $user): array
    {
        if ((int) ($user['id'] ?? 0) <= 0) {
            return ["g.guest_read = 'yes' AND f.guest_read = 'yes' AND t.guest_read IN ('inherit', 'yes')", []];
        }
        return ['? >= GREATEST(g.minclassread, f.minclassread, COALESCE(t.minclassread, 0))', [(int) ($user['class'] ?? 0)]];
    }

    private function synchronizeSlugs(): void
    {
        if (self::$slugsSynchronized) return;
        try {
            $cache = \JH\Init\Init::cache();
            if ($cache->get('forum_slugs_synced_v1') === 1) {
                self::$slugsSynchronized = true;
                return;
            }
        } catch (\Throwable) {
        }
        $needsSync = $this->db->run("SELECT 1 FROM forum_forums WHERE slug IS NULL OR slug = '' LIMIT 1", null, 'COUNT');
        if (!$needsSync) {
            self::$slugsSynchronized = true;
            try {
                \JH\Init\Init::cache()->set('forum_slugs_synced_v1', 1, 3600);
            } catch (\Throwable) {
            }
            return;
        }
        $rows = $this->db->run('SELECT id, name, slug FROM forum_forums ORDER BY id', null, 'ALL') ?: [];
        $used = [];
        foreach ($rows as $row) {
            $slug = trim((string) ($row['slug'] ?? ''));
            if ($slug !== '') $used[$slug] = true;
        }
        foreach ($rows as $row) {
            if (trim((string) ($row['slug'] ?? '')) !== '') continue;
            $base = self::slug((string) ($row['name'] ?? '')) ?: 'forum';
            $slug = $base;
            for ($suffix = 2; isset($used[$slug]); $suffix++) $slug = $base . '-' . $suffix;
            $this->db->run('UPDATE forum_forums SET slug = ? WHERE id = ? AND slug IS NULL', [$slug, (int) $row['id']]);
            $used[$slug] = true;
        }
        self::$slugsSynchronized = true;
    }

    private static function slug(string $value): string
    {
        $slug = \JH\Common\TextHelper::slug($value, 'en', 80, '');
        return preg_match('/^\d+$/', $slug) === 1 ? 'forum-' . $slug : $slug;
    }

    public static function topicSlugId(string $subject, int $topicId): string
    {
        $slug = \JH\Common\TextHelper::slug($subject, 'en', 80, 'topic');
        return $slug . '-' . $topicId;
    }

    /** Tags that cost a lookup or nest content; not rendered inside quoted text or signatures. */
    public const LOOKUP_TAGS = '~\[/?(?:quote|poll|user|blog|torrent|thread|topic|image)(?:[=:][^\]\r\n]*)?\]~i';

    /** Plain text of a post for [quote=ID]: nested quotes and lookup tags removed, shortened to $limit characters. */
    public static function quoteText(string $body, int $limit = 600): string
    {
        $nested = '~\[quote(?:=[^\]\r\n]*)?\](?:(?!\[/?quote(?:=[^\]\r\n]*)?\])[\s\S])*+\[/quote\]~i';
        for ($i = 0; $i < 10; $i++) {
            $stripped = preg_replace($nested, '', $body, -1, $count);
            if ($stripped === null || $count === 0) {
                break;
            }
            $body = $stripped;
        }
        $body = trim((string) preg_replace(self::LOOKUP_TAGS, '', $body));
        if (mb_strlen($body) > $limit) {
            $body = rtrim(mb_substr($body, 0, $limit)) . '...';
        }
        return $body;
    }
}
