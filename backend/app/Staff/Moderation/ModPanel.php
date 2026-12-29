<?php
declare(strict_types=1);

namespace JH\Staff\Moderation;

use JH\Http;
use JH\Common\Time;
use JH\Community\Forum;
use JH\Misc\Misc;

class ModPanel extends Moderation
{
    public string $page;
    private array $user;
    private bool $status = false;

    /**
     * Supported moderation sections
     */
    public const array TYPES = ['torrents', 'users', 'blog', 'comments', 'userwall', 'forum', 'images'];

    public static function permissionFor(string $type): string
    {
        return match ($type) {
            'forum_post' => 'forum.edit',
            'images'     => 'staff.gallery.moderate',
            default      => "{$type}.edit",
        };
    }

    public static function permittedTypes(): array
    {
        $user = Http::getSession('CURUSER');
        if (!is_array($user) || (int) ($user['id'] ?? 0) <= 0 || !permission('mod.panel')) {
            return [];
        }

        $types = array_values(array_filter(self::TYPES, static fn(string $type): bool => permission(self::permissionFor($type))));
        if (in_array('forum', $types, true)) {
            $types[] = 'forum_post';
        }
        return $types;
    }

    public function __construct(string $section)
    {
        $this->page = $section;
        $this->user = Http::getSession('CURUSER') ?? [];
        $this->status = $this->check();
        parent::__construct();
    }

    /**
     * Check if the logged-in user has permissions for this section
     */
    public function check(): bool
    {
        if (empty($this->user) || !permission('mod.panel')) {
            return false;
        }

        if (!\in_array($this->page, self::TYPES, true)) {
            return false;
        }

        if (!permission(self::permissionFor($this->page))) {
            return false;
        }

        return true;
    }

    /**
     * Return moderation access status
     */
    public function statusCheck(): bool
    {
        return $this->status;
    }

    /**
     * Fetch structured reported items for Latte rendering.
     *
     * @return array{heading: string, itemHeader: string, emptyText: string, rows: list<array{id: int, type: string, name: string, url: ?string, thumb: ?string, timeHtml: string}>}
     */
    public function fetchItems(): array
    {
        if ($this->check() === false) {
            Misc::showError();
            return ['heading' => '', 'itemHeader' => '', 'emptyText' => '', 'rows' => []];
        }

        if ($this->page === 'forum') {
            $forum = new Forum($this->db);
            $rows = $this->db->run(
                "SELECT votedfor, MAX(addedon) AS addedon FROM reports
                 WHERE type = 'forum_post' AND dealtwith = '0'
                 GROUP BY votedfor ORDER BY addedon DESC",
                null,
                'ALL'
            ) ?: [];
            $items = [];
            foreach ($rows as $row) {
                $id = (int) $row['votedfor'];
                $topic = $forum->topicForPost($id);
                if (!$topic || !$forum->canRead($topic, $this->user)) {
                    continue;
                }
                $items[] = [
                    'id'       => $id,
                    'type'     => 'forum_post',
                    'name'     => (string) $topic['subject'] . ' #post' . $id,
                    'url'      => $forum->postUrl($topic, $id, true),
                    'thumb'    => null,
                    'timeHtml' => Time::timeTag((string) $row['addedon']),
                    'deleted'  => false,
                ];
            }
            return [
                'heading'    => 'Reported forum posts',
                'itemHeader' => 'Topic / post',
                'emptyText'  => 'No reported forum posts found.',
                'rows'       => $items,
            ];
        }

        $sectionName = ucfirst($this->page);
        $joinConfig = $this->getJoinConfig($this->page);
        $wallColumns = $this->page === 'userwall' ? ', wall_owner.username AS wall_owner' : '';
        $wallJoin = $this->page === 'userwall' ? 'LEFT JOIN users wall_owner ON wall_owner.id = t.user' : '';
        $commentColumns = $this->page === 'comments'
            ? ', ct.id AS torrent_id, ct.name AS torrent_name, cb.id AS blog_id, cb.title AS blog_title, t.faq AS faq_id' : '';
        $commentJoins = $this->page === 'comments'
            ? 'LEFT JOIN torrents ct ON ct.id = t.torrent LEFT JOIN blog cb ON cb.id = t.blog' : '';
        $imageColumns = $this->page === 'images' ? ', t.filename AS image_filename' : '';

        $sql = "SELECT r.addedby, r.votedfor, r.reason, r.addedon, t.{$joinConfig['id_col']} AS item_exists, {$joinConfig['name_col']} AS item_name {$wallColumns} {$commentColumns} {$imageColumns}
                FROM (
                    SELECT votedfor, MAX(id) AS latest_id
                    FROM reports
                    WHERE type = ? AND dealtwith = '0'
                    GROUP BY votedfor
                ) latest
                JOIN reports r ON r.id = latest.latest_id
                LEFT JOIN {$joinConfig['table']} t ON r.votedfor = t.{$joinConfig['id_col']}
                {$wallJoin} {$commentJoins}
                ORDER BY r.addedon DESC";
        $rows = $this->db->run($sql, [$this->page], 'ALL') ?: [];

        $singular = match ($this->page) {
            'torrents' => 'torrent',
            'users'    => 'user',
            'blog'     => 'blog post',
            'comments' => 'comment',
            'userwall' => 'wall post',
            'images'   => 'image',
            default    => 'item',
        };

        $items = [];
        foreach ($rows as $res) {
            $id = (int) $res['votedfor'];
            $isDeleted = empty($res['item_exists']);
            if ($isDeleted) {
                $name = '[Deleted ' . $singular . ' #' . $id . ']';
                $itemUrl = null;
                $thumbUrl = null;
            } else {
                $rawName = (string) ($res['item_name'] ?? '');
                $name = trim($rawName) === '' ? '[' . ucfirst($singular) . ' #' . $id . ']' : $rawName;
                $itemUrl = match ($this->page) {
                    'userwall' => empty($res['wall_owner']) ? null : '/user/' . rawurlencode($res['wall_owner']) . '/',
                    'comments' => !empty($res['faq_id'])
                        ? '/faq/show/' . (int) $res['faq_id'] . '/'
                        : (!empty($res['torrent_id'])
                            ? $this->generateUrl('torrents', (int) $res['torrent_id'], (string) $res['torrent_name'])
                            : (!empty($res['blog_id']) ? $this->generateUrl('blog', (int) $res['blog_id'], (string) $res['blog_title']) : null)),
                    'images'   => !empty($res['image_filename']) ? '/image/' . rawurlencode((string) $res['image_filename']) . '/full/' : null,
                    default    => $this->generateUrl($this->page, $id, $rawName),
                };
                $thumbUrl = ($this->page === 'images' && !empty($res['image_filename']))
                    ? '/image/' . rawurlencode((string) $res['image_filename']) . '/thumb/'
                    : null;
            }
            $items[] = [
                'id'       => $id,
                'type'     => $this->page,
                'name'     => $name,
                'url'      => $itemUrl,
                'thumb'    => $thumbUrl,
                'timeHtml' => Time::timeTag((string) $res['addedon']),
                'deleted'  => $isDeleted,
            ];
        }

        return [
            'heading'    => 'Find reported ' . $sectionName . ' here',
            'itemHeader' => 'Reported ' . $sectionName,
            'emptyText'  => 'No reported ' . $this->page . ' found.',
            'rows'       => $items,
        ];
    }

    /**
     * Fetch and render the reported items list for the current section
     */
    public function fetchList(): string
    {
        if ($this->check() === false) {
            Misc::showError();
            return '';
        }
        return \JH\Theme\View::render('modpanel/_report_table.latte', ['data' => $this->fetchItems()]);
    }

    /**
     * Mark a specific report as resolved/dealt with
     */
    public function resolveReport(int $votedfor): bool
    {
        if (!$this->check()) {
            return false;
        }

        $this->db->run(
            "UPDATE reports SET dealtwith = '1' WHERE votedfor = ? AND type = ?",
            [$votedfor, $this->page]
        );

        return true;
    }

    /**
     * Get total pending report count for this section
     */
    public function getPendingCount(): int
    {
        if (!$this->check()) {
            return 0;
        }
        $type = $this->page === 'forum' ? 'forum_post' : $this->page;
        return (new Report(null, $this->db))->countPendingByType([$type])[$this->page] ?? 0;
    }

    /**
     * Map moderation sections to their respective database tables and columns
     */
    private function getJoinConfig(string $type): array
    {
        return match ($type) {
            'users'    => ['table' => 'users', 'id_col' => 'id', 'name_col' => 't.username'],
            'blog'     => ['table' => 'blog', 'id_col' => 'id', 'name_col' => 't.title'],
            'comments' => ['table' => 'comments', 'id_col' => 'id', 'name_col' => 't.text'],
            'userwall' => ['table' => 'userwall', 'id_col' => 'id', 'name_col' => 't.text'],
            'forum'    => ['table' => 'forum_posts', 'id_col' => 'id', 'name_col' => 't.body'],
            'images'   => ['table' => 'images',      'id_col' => 'id', 'name_col' => "COALESCE(NULLIF(t.custom_title, ''), t.filename)"],
            default    => ['table' => 'torrents', 'id_col' => 'id', 'name_col' => 't.name'],
        };
    }

    /**
     * Helper to construct dynamic URLs based on the section
     */
    private function generateUrl(string $type, int $id, string $title): ?string
    {
        $seoTitle = urlencode(Misc::titleUrl($title));
        $username = rawurlencode($title);

        return match ($type) {
            'users'    => "/user/{$username}/",
            'blog'     => "/blog/{$seoTitle}-b{$id}.html",
            'images'   => '/image/' . rawurlencode($title) . '/full/',
            'comments', 'forum' => null,
            default    => "/{$seoTitle}-t{$id}.html",
        };
    }
}
