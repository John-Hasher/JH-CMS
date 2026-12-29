<?php
declare(strict_types=1);

namespace JH\Page;
use JH\Language;

class TorrentTable
{
    public string $tablehead;
    public static array $heads;
    public const array HEAD_URL = ["added", "size", "seeders", "leechers"];
    private object $lang;
    private ?\JH\Torrent\Category $categoryHelper = null;

    public function __construct(string $type, mixed $data, array $sorttype = [])
    {
        $this->lang = Language::service();

        self::$heads = [
            $this->lang->trans('added', domain: 'torrent'),
            $this->lang->trans('size', domain: 'torrent'),
            $this->lang->trans('seed', domain: 'torrent'),
            $this->lang->trans('leech', domain: 'torrent')
        ];

        $this->tableHead($sorttype);
        echo \call_user_func([$this, $type], $data);
    }

public function tableHead(array $sorttype = []): void
    {
        $sortBy = $sorttype[0] ?? null;
        $sortDir = strtolower((string) ($sorttype[1] ?? ''));
        $pageUrl = (string) ($sorttype[2] ?? '');
        $useAmp = (bool) ($sorttype[3] ?? false);

        $by = match ($sortDir) {
            "asc"   => "<i class=\"bi bi-arrow-up-short torrent-sort-arrow\" aria-hidden=\"true\"></i>",
            "desc"  => "<i class=\"bi bi-arrow-down-short torrent-sort-arrow\" aria-hidden=\"true\"></i>",
            default => ''
        };

        $this->tablehead = "<thead class=\"torrent-table-head\">
            <tr>
                <th class=\"torrent-th-icon text-center\" scope=\"col\"><i class=\"bi bi-grid-3x3-gap\" aria-hidden=\"true\"></i></th>
                <th class=\"torrent-th-name\" scope=\"col\">{$this->lang->trans('name', domain: 'torrent')}</th>";

        foreach (self::HEAD_URL as $a => $name) {
            $colClass = match ($name) {
                'added'    => 'torrent-col-added',
                'size'     => 'torrent-col-size',
                'seeders'  => 'text-center torrent-col-peers',
                'leechers' => 'text-center torrent-col-peers',
                default    => '',
            };
            $headLabel = htmlspecialchars(self::$heads[$a], ENT_QUOTES, 'UTF-8');

            if ($pageUrl === '') {
                $this->tablehead .= "<th class=\"{$colClass}\" scope=\"col\">{$headLabel}</th>";
                continue;
            }

            $isActive = ($sortBy === $name);
            $ariaSort = '';
            if ($isActive) {
                $nextOrder = ($sortDir === 'desc') ? 'asc' : 'desc';
                $nextLabel = ($nextOrder === 'desc')
                    ? $this->lang->trans('desc', domain: 'torrent')
                    : $this->lang->trans('asc', domain: 'torrent');
                $titleText = trim($this->lang->trans('change.order', domain: 'torrent')) . ' ' . $nextLabel . ': ' . self::$heads[$a];
                $icon = $by;
                $linkClass = 'torrent-sort-link is-active';
                $ariaSort = ' aria-sort="' . ($sortDir === 'asc' ? 'ascending' : 'descending') . '"';
            } else {
                $nextOrder = 'desc';
                $titleText = trim($this->lang->trans('change.order.desc', domain: 'torrent')) . ': ' . self::$heads[$a];
                $icon = '';
                $linkClass = 'torrent-sort-link';
            }

            $sep = $useAmp ? '&' : '?';
            $url = htmlspecialchars("{$pageUrl}{$sep}sort={$name}&order={$nextOrder}", ENT_QUOTES, 'UTF-8');
            $titleAttr = htmlspecialchars($titleText, ENT_QUOTES, 'UTF-8');

            $this->tablehead .= "<th class=\"{$colClass}\" scope=\"col\"{$ariaSort}>
                <a href=\"{$url}\" class=\"{$linkClass}\" title=\"{$titleAttr}\">
                    <span>{$headLabel}</span>{$icon}
                </a>
            </th>";
        }

        $this->tablehead .= "</tr></thead>";
    }

// --- HTML Wrapper Helper ---
    private function startTable(): string
    {
        return "<div class=\"torrent-table-card\">
                    <div class=\"torrent-table-toolbar d-flex justify-content-between align-items-center px-3 py-2 border-bottom\">
                        <span class=\"small fg-2 d-none md:d-inline\"><kbd class=\"px-1 rounded border\">Ctrl+K</kbd> quick jump</span>
                        <button type=\"button\" class=\"btn-outline theme-secondary btn-sm torrent-density-btn ms-auto\" data-table-density-toggle aria-pressed=\"false\">
                            <i class=\"bi bi-arrows-collapse me-1\" aria-hidden=\"true\"></i><span data-density-label>Compact view</span>
                        </button>
                    </div>
                    <div class=\"table-responsive\">
                        <table class=\"table table-hover align-middle mb-0 torrent-table\">
                            {$this->tablehead}
                            <tbody>";
    }

    private function endTable(): string
    {
        return "</tbody></table></div></div>";
    }

    private function extractTechPills(string $rawTitle): string
    {
        $pills = [];
        foreach (\JH\Torrent\ReleaseNameParser::pills($rawTitle, 4) as $label) {
            $pills[] = '<span class="torrent-tech-pill">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
        }
        return $pills !== [] ? ' <span class="torrent-tech-pills">' . implode('', $pills) . '</span>' : '';
    }

    // --- CODE OPTIMIZATION: Single Row Renderer ---
    private function buildRow(object $file, string $torrentName, string $metaText, bool $nesc = false): string
    {
        $seeds = number_format($file->seedCount());
        $leechs = number_format($file->leechCount());
        $tid = $file->id();
        $pills = $this->extractTechPills($file->rawName() !== '' ? $file->rawName() : strip_tags($torrentName));
        $quickActions = '';
        if (\JH\Common\Config::featureEnabled('torrent_downloads_enabled')) {
            $dlLabel = htmlspecialchars($this->lang->trans('download', domain: 'torrent'), ENT_QUOTES, 'UTF-8');
            $quickActions = "<span class=\"torrent-row-actions\">"
                . "<a href=\"/torrent/download/t{$tid}/\" class=\"btn-outline theme-primary btn-sm rounded-pill px-2 py-0\" title=\"{$dlLabel}\" aria-label=\"{$dlLabel}\"><i class=\"bi bi-download\" aria-hidden=\"true\"></i></a>"
                . "</span>";
        }
        $badges = '';
        if (method_exists($file, 'isFeatured') && $file->isFeatured()) {
            $badges .= ' <span class="badge theme-warning rounded-pill ms-1"><i class="bi bi-star-fill me-1" aria-hidden="true"></i>Featured</span>';
        }
        if (method_exists($file, 'isFreeleech') && $file->isFreeleech()) {
            $badges .= ' <span class="badge theme-success rounded-pill ms-1"><i class="bi bi-lightning-charge-fill me-1" aria-hidden="true"></i>Freeleech</span>';
        }
        return "<tr>
            <td class=\"torrent-td-icon\"><span class=\"torrent-row-icon\">{$file->icon()}</span></td>
            <td class=\"torrent-td-main\">
                <div class=\"torrent-row-title-wrap\">
                    <div class=\"torrent-row-title\">" . $file->title($torrentName, $nesc) . "{$badges}</div>
                    {$quickActions}
                </div>
                <div class=\"torrent-row-meta\">{$metaText}{$pills}</div>
            </td>
            <td class=\"torrent-col-added text-nowrap\" data-label=\"Added\">{$file->added()}</td>
            <td class=\"torrent-col-size text-nowrap\" data-label=\"Size\">{$file->size()}</td>
            <td class=\"torrent-col-peers text-center\" data-label=\"Seeders\">
                <span class=\"torrent-peer-pill torrent-peer-pill--seed\">{$seeds}</span>
            </td>
            <td class=\"torrent-col-peers text-center\" data-label=\"Leechers\">
                <span class=\"torrent-peer-pill torrent-peer-pill--leech\">{$leechs}</span>
            </td>
        </tr>\n";
    }

    private function resolveRawTitle(object $file, array $docData): string
    {
        $raw = $file->rawName();
        if ($raw !== '') {
            return $raw;
        }
        return html_entity_decode((string) ($docData['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Batch-load torrent rows, uploader users, and shared category lookup to eliminate N+1 queries.
     *
     * @return array<int, array<string, mixed>>
     */
    private function preloadTorrents(iterable $results): array
    {
        $ids = [];
        foreach ($results as $t) {
            if (\is_object($t) && method_exists($t, 'getId')) {
                $id = (int) $t->getId();
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, \count($ids), '?'));
        $rows = (new \JH\DB\Dbexec())->run(
            "SELECT id, name, filename, category, owner, anon, added, size, numfiles, type,
                    seeders, leechers, views, hits, visible, del, imdb, protocol, tags, last_action,
                    featured_until, freeleech_until
               FROM torrents
              WHERE id IN ({$placeholders})",
            array_values($ids),
            'ALL'
        ) ?: [];
        $byId = [];
        $ownerIds = [];
        foreach ($rows as $row) {
            $tid = (int) ($row['id'] ?? 0);
            if ($tid > 0) {
                $byId[$tid] = $row;
                if (!empty($row['owner'])) {
                    $ownerIds[] = (int) $row['owner'];
                }
            }
        }
        if ($ownerIds !== []) {
            \JH\User\User::preload($ownerIds);
        }
        $this->categoryHelper ??= new \JH\Torrent\Category();
        return $byId;
    }

    // --- Streamlined List Methods ---

    public function searchList(mixed $a): string
    {
        $preloaded = $this->preloadTorrents($a);
        $r = $this->startTable();
        foreach ($a as $t) {
            $tid = (int) $t->getId();
            $title = $t->getHighlight();
            $file = new \JH\Torrent\View($tid, $preloaded[$tid] ?? null, $this->categoryHelper);
            $meta = "Posted by {$file->uploaderlink()} in {$file->category()}";
            $hasHighlight = isset($title['name'][0]) && \is_string($title['name'][0]) && $title['name'][0] !== '';
            $displayTitle = $hasHighlight ? $title['name'][0] : $file->rawName();

            $r .= $this->buildRow($file, $displayTitle, $meta, $hasHighlight);
        }
        return $r . $this->endTable();
    }

    public function browseList(mixed $a): string
    {
        $preloaded = $this->preloadTorrents($a);
        $r = $this->startTable();
        foreach ($a as $t) {
            $tid = (int) $t->getId();
            $d = $t->getData();
            $file = new \JH\Torrent\View($tid, $preloaded[$tid] ?? null, $this->categoryHelper);
            $meta = "Posted by {$file->uploaderlink()} in {$file->category()}";

            $r .= $this->buildRow($file, $this->resolveRawTitle($file, $d), $meta, false);
        }
        return $r . $this->endTable();
    }

    public function uploadList(mixed $a): string
    {
        $preloaded = $this->preloadTorrents($a);
        $user = \JH\Http::getSession('CURUSER', []);
        $viewerId = (int) ($user['id'] ?? 0);
        $canEdit = permission('torrents.edit');
        $r = $this->startTable();
        foreach ($a as $t) {
            $tid = (int) $t->getId();
            $d = $t->getData();
            $file = new \JH\Torrent\View($tid, $preloaded[$tid] ?? null, $this->categoryHelper);
            if ($file->anonymous() && !$canEdit && ($viewerId <= 0 || $viewerId !== (int) $file->uploaderId())) {
                continue;
            }
            $category = $file->category();
            $meta = "Posted by " . $file->uploaderlink() . " in {$category}";
            $r .= $this->buildRow($file, $this->resolveRawTitle($file, $d), $meta, false);
        }
        return $r . $this->endTable();
    }

    public function torrentList(mixed $a): string
    {
        $preloaded = $this->preloadTorrents($a);
        $r = $this->startTable();
        foreach ($a as $t) {
            $tid = (int) $t->getId();
            $d = $t->getData();
            $file = new \JH\Torrent\View($tid, $preloaded[$tid] ?? null, $this->categoryHelper);
            $meta = "Posted in {$file->category()}";

            $r .= $this->buildRow($file, $this->resolveRawTitle($file, $d), $meta, false);
        }
        return $r . $this->endTable();
    }
}
