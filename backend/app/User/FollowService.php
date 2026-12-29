<?php
declare(strict_types=1);

namespace JH\User;

use JH\Common\Config;
use JH\Community\Forum;
use JH\DB\Dbexec;
use JH\Misc\Misc;

/**
 * Manages user follow relationships, follower counts, personalized following feed,
 * and follower notifications for new torrents/blogs.
 */
final class FollowService
{
    public function __construct(private Dbexec $db = new Dbexec(true))
    {
    }

    public function isFollowing(int $followerId, int $followingId): bool
    {
        if ($followerId <= 0 || $followingId <= 0 || $followerId === $followingId) {
            return false;
        }
        try {
            $cnt = (int) $this->db->run(
                'SELECT COUNT(*) FROM user_follows WHERE follower_id = ? AND following_id = ?',
                [$followerId, $followingId],
                'COUNT'
            );
            return $cnt > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array{following: bool, followers: int}
     */
    public function toggle(int $followerId, int $followingId, string $followerName = ''): array
    {
        if ($followerId <= 0 || $followingId <= 0 || $followerId === $followingId) {
            return ['following' => false, 'followers' => $this->followerCount($followingId)];
        }

        $exists = $this->isFollowing($followerId, $followingId);
        if ($exists) {
            $this->db->run(
                'DELETE FROM user_follows WHERE follower_id = ? AND following_id = ?',
                [$followerId, $followingId],
                'STATUS'
            );
            $following = false;
        } else {
            $this->db->run(
                'INSERT IGNORE INTO user_follows (follower_id, following_id) VALUES (?, ?)',
                [$followerId, $followingId],
                'STATUS'
            );
            $following = true;

            try {
                $actor = $followerName !== '' ? $followerName : 'Someone';
                (new NotificationService($this->db))->notify(
                    $followingId,
                    'follow',
                    "{$actor} started following you",
                    '',
                    '/user/' . rawurlencode($actor) . '/',
                    true
                );
            } catch (\Throwable) {
            }
        }

        return [
            'following' => $following,
            'followers' => $this->followerCount($followingId),
        ];
    }

    public function followerCount(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        try {
            return (int) $this->db->run(
                'SELECT COUNT(*) FROM user_follows WHERE following_id = ?',
                [$userId],
                'COUNT'
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    public function followingCount(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        try {
            return (int) $this->db->run(
                'SELECT COUNT(*) FROM user_follows WHERE follower_id = ?',
                [$userId],
                'COUNT'
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Merged activity feed of recent visible non-anonymous torrents, published blogs,
     * and readable forum threads from followed users.
     *
     * @return list<array{type: string, id: int, title: string, url: string, author_id: int, author_name: string, created_at: string, meta: string}>
     */
    public function feed(int $userId, int $limit = 30, int $offset = 0, ?array $viewer = null): array
    {
        if ($userId <= 0) {
            return [];
        }
        $limit = max(1, min(60, $limit));
        $offset = max(0, $offset);
        $fetchLimit = $limit + $offset;
        $items = [];

        if (Config::featureEnabled('torrents_enabled')) {
            try {
                $torrents = $this->db->run(
                    "SELECT t.id, t.name, t.owner, t.added, t.seeders, t.leechers, u.username
                       FROM user_follows f
                       JOIN torrents t ON t.owner = f.following_id
                       LEFT JOIN users u ON u.id = t.owner
                      WHERE f.follower_id = ?
                        AND t.visible = 'yes'
                        AND (t.del IS NULL OR t.del = 'no')
                        AND (t.banned IS NULL OR t.banned = 'no')
                        AND (t.anon IS NULL OR t.anon <> 'yes')
                      ORDER BY t.added DESC
                      LIMIT {$fetchLimit}",
                    [$userId],
                    'ALL'
                ) ?: [];

                foreach ($torrents as $r) {
                    $tid = (int) $r['id'];
                    $name = (string) ($r['name'] ?? 'Torrent');
                    $items[] = [
                        'type'        => 'torrent',
                        'id'          => $tid,
                        'title'       => $name,
                        'url'         => '/' . urlencode(Misc::titleUrl($name)) . '-t' . $tid . '.html',
                        'author_id'   => (int) ($r['owner'] ?? 0),
                        'author_name' => (string) ($r['username'] ?? 'User'),
                        'created_at'  => (string) ($r['added'] ?? ''),
                        'meta'        => (int) ($r['seeders'] ?? 0) . 'S / ' . (int) ($r['leechers'] ?? 0) . 'L',
                    ];
                }
            } catch (\Throwable) {
            }
        }

        if (Config::featureEnabled('blog_enabled')) {
            try {
                $blogs = $this->db->run(
                    "SELECT b.id, b.title, b.pby, b.pon, b.news, u.username
                       FROM user_follows f
                       JOIN blog b ON b.pby = f.following_id
                       LEFT JOIN users u ON u.id = b.pby
                      WHERE f.follower_id = ?
                        AND b.status = 'publish'
                        AND (b.del IS NULL OR b.del = 'no')
                      ORDER BY b.pon DESC
                      LIMIT {$fetchLimit}",
                    [$userId],
                    'ALL'
                ) ?: [];

                foreach ($blogs as $r) {
                    $bid = (int) $r['id'];
                    $title = (string) ($r['title'] ?? 'Blog post');
                    $items[] = [
                        'type'        => ($r['news'] ?? 'no') === 'yes' ? 'news' : 'blog',
                        'id'          => $bid,
                        'title'       => $title,
                        'url'         => '/blog/' . urlencode(Misc::titleUrl($title)) . '-b' . $bid . '.html',
                        'author_id'   => (int) ($r['pby'] ?? 0),
                        'author_name' => (string) ($r['username'] ?? 'User'),
                        'created_at'  => (string) ($r['pon'] ?? ''),
                        'meta'        => ($r['news'] ?? 'no') === 'yes' ? 'News' : 'Blog post',
                    ];
                }
            } catch (\Throwable) {
            }
        }

        if (Config::featureEnabled('community_enabled')) {
            try {
                $viewerClass = null;
                if (is_array($viewer) && array_key_exists('class', $viewer)) {
                    $viewerClass = (int) $viewer['class'];
                } else {
                    $row = $this->db->run('SELECT class FROM users WHERE id = ? LIMIT 1', [$userId], 'FETCH');
                    if (is_array($row) && isset($row['class'])) {
                        $viewerClass = (int) $row['class'];
                    }
                }
                if ($viewerClass !== null) {
                    $threads = $this->db->run(
                        "SELECT t.id, t.subject, t.userid, ff.name AS forum_name, u.username,
                                COALESCE(lp.added, '') AS created_at
                           FROM user_follows f
                           JOIN forum_topics t ON t.userid = f.following_id
                           JOIN forum_forums ff ON ff.id = t.forumid
                           JOIN forum_groups fg ON fg.id = ff.group_id
                           LEFT JOIN users u ON u.id = t.userid
                           LEFT JOIN forum_posts lp ON lp.id = t.lastpost
                          WHERE f.follower_id = ?
                            AND ? >= GREATEST(fg.minclassread, ff.minclassread, COALESCE(t.minclassread, 0))
                          ORDER BY COALESCE(lp.added, '1970-01-01 00:00:00') DESC, t.id DESC
                          LIMIT {$fetchLimit}",
                        [$userId, $viewerClass],
                        'ALL'
                    ) ?: [];

                    foreach ($threads as $r) {
                        $tid = (int) $r['id'];
                        $subject = (string) ($r['subject'] ?? 'Thread');
                        $items[] = [
                            'type'        => 'thread',
                            'id'          => $tid,
                            'title'       => $subject,
                            'url'         => '/community/topic/' . Forum::topicSlugId($subject, $tid) . '/1/',
                            'author_id'   => (int) ($r['userid'] ?? 0),
                            'author_name' => (string) ($r['username'] ?? 'User'),
                            'created_at'  => (string) ($r['created_at'] ?? ''),
                            'meta'        => (string) ($r['forum_name'] ?? 'Forum'),
                        ];
                    }
                }
            } catch (\Throwable) {
            }
        }

        usort($items, static fn(array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));
        return array_slice($items, $offset, $limit);
    }

    public function notifyFollowers(int $authorId, string $authorName, string $kind, string $title, string $url): int
    {
        if ($authorId <= 0) {
            return 0;
        }
        try {
            $rows = $this->db->run(
                'SELECT follower_id FROM user_follows WHERE following_id = ? ORDER BY created_at DESC LIMIT 200',
                [$authorId],
                'ALL'
            ) ?: [];
            if ($rows === []) {
                return 0;
            }
            $notifier = new NotificationService($this->db);
            $label = $kind === 'torrent' ? 'uploaded' : 'published';
            $count = 0;
            foreach ($rows as $row) {
                $fid = (int) ($row['follower_id'] ?? 0);
                if ($fid <= 0 || $fid === $authorId) {
                    continue;
                }
                $notifier->notify(
                    $fid,
                    'follow_' . $kind,
                    "{$authorName} {$label}: {$title}",
                    '',
                    $url,
                    true
                );
                $count++;
            }
            return $count;
        } catch (\Throwable) {
            return 0;
        }
    }
}
