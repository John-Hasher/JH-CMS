<?php
declare(strict_types=1);
namespace JH\Torrent;
use JH\Init\Init;
use JH\Common\Config;
use JH\Common\Time;
use JH\DB\Dbexec;
use JH\Misc\Misc;
use JH\Torrent\FileHandler;
use JH\Http;

class View
{
public $tid,$cache,$torrent,$error,$status,$icon;
private string $table = "torrents";
private int $c_exp = 1800;
private $db,$raw,$key,$config,$curuser;
private ?\JH\User\User $uploaderUser = null;
private ?Category $categoryHelper = null;
private ?array $parsedMediaInfo = null;
public function __construct(int $id, ?array $preloadedRow = null, ?Category $categoryHelper = null)
{
    $this->curuser = Http::getSession('CURUSER');
    $this->cache = Init::cache();//new Cache;
    $this->db = new Dbexec();
    $this->categoryHelper = $categoryHelper;
    $this->tid = $id;
    $this->key = "{$this->table}_{$this->tid}";
    $this->config = Config::siteConfig();
    if ($preloadedRow !== null && isset($preloadedRow['id'])) {
        $this->torrent = $preloadedRow;
        $this->status = true;
    } else {
        $this->status = $this->fetch();
    }
}
private function fetchDb(): bool
{
    $data = $this->db->run("SELECT * FROM $this->table WHERE id=?",[$this->tid],"FETCH");
    if(isset($data['id'])){
        $this->raw = $data;
        return true;
    }else{
        return false;
    }
}

private function fetchCache(): mixed
{
    $res = $this->cache->Get($this->key);
    return (\is_array($res))?$res:false;
}
private function fetch(): bool
{
    $error = lang()->trans('not.found', domain: 'torrent');
   if($this->cache->isCached()){
      $tdata = $this->fetchCache();
      if($tdata){
        $this->torrent = $tdata;
        return true;
      }else{
        $db = $this->fetchDb();
        if($db){
            $this->cache->Set($this->key,$this->raw,$this->c_exp);
            $this->torrent = $this->raw;
            return true;
        }else{
           $this->error = $error;
           return false;
        }
      }
   }else{
    $db = $this->fetchDb();
    if($db){
        $this->torrent = $this->raw;
        return true;
    }else{
        $this->error = $error;
        return false;
    }
   }
}
public function raw():array
{
    return $this->torrent??[];
}
public function id():?int
{
    return $this->torrent['id']??null;
}
public function rawName(): string
{
    return (string)($this->torrent['name'] ?? '');
}
public function name(): string
{
    return htmlspecialchars($this->rawName(), ENT_QUOTES, 'UTF-8');
}
public function protocol(): string
{
    return $this->torrent['protocol']??'';
}
public function infohash(): mixed
{
    return match ($this->protocol()) {
        "v1"    => $this->torrent["info_hash"],
        "v2"    => $this->torrent['info_hash2'],
        "hybrid"=>[$this->torrent['info_hash'],$this->torrent['info_hash2']],
        default => null
    };
}
public function hashForRefresh(): ?string
{
    return match ($this->protocol()) {
        "v1"    => $this->torrent["info_hash"],
        "v2"    => $this->torrent['info_hash2_announce'],
        "hybrid"=> $this->torrent['info_hash'],
        default => ''
    };
}
private function unser(string $key): array
{
    return Misc::decodeStructured((string) ($this->torrent[$key] ?? '')) ?? [];
}
private function trackerList(): array
{
    $raw = $this->config['insert_announce'] ? $this->config['announce_list'] : $this->unser('trackerurls');
    $out = [];
    foreach ((array)$raw as $t) {
        $u = \is_array($t) ? ($t[0] ?? '') : $t;
        if (\is_string($u) && $u !== '') {
            $out[] = $u;
        }
    }
    return $out;
}
public function trackersForRefresh():array
{
    return $this->trackerList();
}
public function trackers(): string
{
    $r = "<table class=\"table table-sm table-hover p-3\" style=\"max-width:80%;\">
            <thead>
                <tr>
                    <th>Trackers</th>
                </tr>
            </thead>
            <tbody style=\"font-size:0.8em !important;\">";
    foreach($this->trackerList() as $url){
        $r .="<tr><td>".htmlspecialchars(\is_array($url)?$url[0]:$url)."</td></tr>";
    }
    $r .= "</tbody></table>";
    return $r;
}
public function hasControl(): bool
{
    $uid = (int)($this->curuser['id'] ?? 0);
    return $uid > 0 && ($uid === (int)$this->uploaderId() || permission("torrents.edit"));
}
/**
 * with title and url
 * @param mixed $n
 * @param bool $nesc without htmlspecialchars
 * @return string
 */
public function title(?string $n=null,bool $nesc=false): string
{
    $name = (!empty($n))?$n:$this->torrent['name'];
    $len = 70; //cut name length
    if ($nesc) {
        $stripped = strip_tags((string) $name, '<mark>');
        $escaped = htmlspecialchars(Misc::trunicateString($stripped, $len), ENT_QUOTES, 'UTF-8', false);
        $shortname = str_replace(['&lt;mark&gt;', '&lt;/mark&gt;'], ['<mark>', '</mark>'], $escaped);
        if (substr_count($shortname, '<mark>') > substr_count($shortname, '</mark>')) {
            $shortname .= '</mark>';
        }
    } else {
        $shortname = htmlspecialchars(Misc::trunicateString((string) $name, $len), ENT_QUOTES, 'UTF-8');
    }
    return "<a title=\"".htmlspecialchars((string) $this->torrent["name"], ENT_QUOTES, 'UTF-8')."\" href=\"/".Misc::titleUrl($this->torrent['name'])."-t{$this->torrent['id']}.html\"><b>{$shortname}</b></a>";
}
public function downloadFile():void
{
    $path = Config::folder().$this->config['IMPORT_LOC'].$this->config['TORRENT_LOC']."{$this->id()}.torrent.gz";
    $newName = (($this->config['insert_prefix_name'])?$this->config['prefix_name']:'').Misc::trunicateString($this->name(), 70).".torrent";
    $torrent = new FileHandler();
    $torrent->download($path, $newName);
}
public function anonymous(): bool
{
    return ($this->torrent["anon"]=="yes")?true:false;
}
private function uploaderUser(): \JH\User\User
{
    return $this->uploaderUser ??= new \JH\User\User("i", $this->torrent["owner"]);
}
public function uploader(bool $plain = true): string
{
    $u = $this->uploaderUser();
    return $plain ? $u->name() : $u->name(true);
}
public function uploaderId():?int
{
    return $this->torrent["owner"]??null;
}
public function uploaderLink(): string
{
    $link = "<a href=\"/user/" . urlencode($this->uploader()) . "/\">" . $this->uploader(false) . "</a>";
    if (!$this->anonymous()) {
        return $link;
    }
    return $this->hasControl() ? "<small>Anonymous</small> ({$link})" : "<small>Anonymous</small>";
}
public function size(): string
{
 return $this->mkSize($this->torrent["size"]);
}
public function seedCount(): int
{
    return (int) ($this->torrent["seeders"] ?? 0);
}
public function leechCount(): int
{
    return (int) ($this->torrent["leechers"] ?? 0);
}
public function seed(): string
{
    return "<span class=\"text-success small\"><b>".number_format($this->torrent["seeders"])."</b></span>";
}
public function leech(): string
{
    return "<span class=\"text-danger small\"><b>".number_format($this->torrent["leechers"])."</b></span>";
}
public static function mkSize(int|float|string $bytes, int $precision = 2, bool $si = false): string
{
    if (!is_numeric($bytes)) {
        return '0 B';
    }

    $bytes = max(0.0, (float) $bytes);
    $base  = $si ? 1000 : 1024;
    $units = ['B', 'kB', 'MB', 'GB', 'TB', 'PB', 'EB', 'ZB', 'YB'];
    $last  = \count($units) - 1;

    if ($bytes < $base) {
        return number_format($bytes, 0, '.', '') . ' B';
    }

    $i     = min((int) floor(log($bytes, $base)), $last);
    $value = round($bytes / $base ** $i, $precision);

    // 1048575 rounds to 1024.00 kB, so move up a unit and show 1.00 MB
    if ($value >= $base && $i < $last) {
        $i++;
        $value = round($bytes / $base ** $i, $precision);
    }
    return number_format($value, $precision, '.', '') . ' ' . $units[$i];
}
public function added(): string
{
    return Time::timeTag($this->torrent['added']);
}
public function category(): string
{
    $cat = $this->categoryHelper ??= new Category();
    $cats = $cat->cat((int) ($this->torrent['category'] ?? 0));
    if (!\is_array($cats)) {
        $this->icon = '<i class="bi bi-folder"></i>';
        return '';
    }
    $catp = !empty($cats['parent_id']) ? $cat->cat((int) $cats['parent_id']) : false;
    $cName = htmlspecialchars((string) ($cats['name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $cIcon = htmlspecialchars((string) ($cats['icon'] ?? 'folder'), ENT_QUOTES, 'UTF-8');
    $ucats = rawurlencode(str_replace(' ', '', strtolower((string) ($cats['name'] ?? ''))));
    if (!\is_array($catp)) {
        $this->icon = "<a href=\"/category/{$ucats}/\" title=\"{$cName}\"><i class=\"bi bi-{$cIcon}\"></i></a>";
        return "<a class=\"ulink\" href=\"/category/{$ucats}/\">{$cName}</a>";
    }
    $pName = htmlspecialchars((string) ($catp['name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $ucatp = rawurlencode(str_replace(' ', '', strtolower((string) ($catp['name'] ?? ''))));
    $this->icon = "<a href=\"/category/{$ucatp}/{$ucats}/\" title=\"{$pName} - {$cName}\"><i class=\"bi bi-{$cIcon}\"></i></a>";
    return "<a class=\"ulink\" href=\"/category/{$ucatp}/\">{$pName}</a> <b><i class=\"bi bi-caret-right-fill\"></i></b> <a class=\"ulink\" href=\"/category/{$ucatp}/{$ucats}/\">{$cName}</a>";
}
public function visible():bool
{
    return ($this->torrent['visible']=='yes')?true:false;
}
public function categoryId():?int
{
    return $this->torrent['category']??null;
}
public function icon(): string
{
    if ($this->icon === null) {
        $this->category();
    }
    return (string)$this->icon;
}
public function imdb():string
{
    return \JH\Common\ImdbId::toExternal((string) ($this->torrent['imdb'] ?? ''));
}
public function views():string|int
{
    return number_format($this->torrent['views']);
}
public function downloaded():string|int
{
    return number_format($this->torrent["hits"]);
}
public function deleted(): bool
{
    return ($this->torrent["del"]=="yes")?true:false;
}
public function deletedReason():string
{
    return ($this->torrent['del_action']=='uploader')?lang()->trans('self.delete',domain:'torrent'):$this->torrent['del_reason'];
}
public function deletedOn():string
{
    return (!empty($this->torrent['del_on']))?Time::timeTag($this->torrent['del_on']):'';
}
public function featuredUntil(): ?string
{
    $v = trim((string) ($this->torrent['featured_until'] ?? ''));
    return $v !== '' ? $v : null;
}
public function freeleechUntil(): ?string
{
    $v = trim((string) ($this->torrent['freeleech_until'] ?? ''));
    return $v !== '' ? $v : null;
}
public function isFeatured(): bool
{
    $v = $this->featuredUntil();
    return $v !== null && (strtotime($v) ?: 0) > time();
}
public function isFreeleech(): bool
{
    $v = $this->freeleechUntil();
    return $v !== null && (strtotime($v) ?: 0) > time();
}
public function magnetUri(): ?string
{
    $protocol = strtolower(trim($this->protocol()));
    $h1 = strtolower(trim((string) ($this->torrent['info_hash'] ?? '')));
    $h2 = strtolower(trim((string) ($this->torrent['info_hash2'] ?? '')));

    $params = [];
    if ($protocol !== 'v2' && $h1 !== '') {
        $params[] = 'xt=urn:btih:' . $h1;
    }
    if ($protocol !== 'v1' && $h2 !== '') {
        // BEP 52: v2 magnet xt=urn:btmh uses multihash 0x12 (sha2-256) + 0x20 (32 bytes) = "1220" prefix
        $btmh = (strlen($h2) === 68 && str_starts_with($h2, '1220')) ? $h2 : ('1220' . $h2);
        $params[] = 'xt=urn:btmh:' . $btmh;
    }
    if ($params === []) {
        return '';
    }

    $rawName = $this->rawName();
    if (!empty($this->config['insert_prefix_name'])) {
        $rawName = (string) ($this->config['prefix_name'] ?? '') . $rawName;
    }
    if ($rawName !== '') {
        $params[] = 'dn=' . rawurlencode($rawName);
    }

    $trackers = array_values(array_unique(array_filter(
        array_map('trim', $this->trackerList()),
        static fn(string $u): bool => $u !== ''
    )));
    foreach ($trackers as $u) {
        $params[] = 'tr=' . rawurlencode($u);
    }

    return 'magnet:?' . implode('&', $params);
}
// Returns the search tags for editing.
public function searchTags(): string
{
    $array = json_decode($this->torrent['tags'] ?? '', true);
    if (\is_array($array)) {
        return implode(';', $array);
    }
    return '';
}
public function tags(): string
{
    $r = '<div class="container pb-4">';
    $tags = json_decode($this->torrent['tags'] ?? '', true);
    if (!\is_array($tags)) {
        return $r . '</div>';
    }
    foreach ($tags as $tag) {
        $r .= '<a href="/search/' . urlencode($tag) . '/"><span class="badge theme-accent">' . htmlspecialchars($tag, ENT_QUOTES, 'UTF-8') . '</span></a>&nbsp;';
    }
    return $r . '</div>';
}
public function lastRefresh():string
{
    return $this->torrent["last_action"];
}

public function widgetVersion(): int
{
    $s = $this->lastRefresh();

    if ($s === '' || $s === null) {
        return TorrentWidget::LAYOUT_VER;
    }
    if (ctype_digit($s)) {                  // already a unix timestamp
        return (int) $s + TorrentWidget::LAYOUT_VER;
    }
    $t = strtotime($s);                     // "Y-m-d H:i:s"
    return ($t !== false ? $t : crc32($s)) + TorrentWidget::LAYOUT_VER;   // fallback: any change in the string changes the version
}
public function renderWidget(): string
{
    if ($this->status) {
        $href = '/' . ltrim($this->url(), '/');
        $src  = '/widget/torrent/' . $this->id() . '.png?v=' . $this->widgetVersion();

        return '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '">'
             . '<img class="swidget-img" loading="lazy" height="32" '
             . 'src="' . htmlspecialchars($src, ENT_QUOTES) . '" '
             . 'alt="' . htmlspecialchars($this->name(), ENT_QUOTES) . '">'
             . '</a>';
    }

    // Torrent not found: keep your existing DOM fallback here
    // (your original code set $d_class and $icon for this case).
    $d_class = '';
    $icon    = 'bi-question-circle';
    $head    = '<em>' . htmlspecialchars(lang()->trans('content.torrent.prefix', [], 'common'), ENT_QUOTES) . '</em>';

    // no id="" on purpose: the same tag can appear several times on a page
    return '<span class="swidget d-inline-flex align-items-center px-3 py-1 rounded-pill border ' . $d_class . ' text-decoration-none shadow-sm">'
         . '<i class="bi ' . $icon . ' fs-6 me-2 opacity-75"></i>'
         . '<span class="fw-semibold text-truncate">' . $head . '</span></span>';
}

public function mediainfoRaw(): string
{
    return (string) ($this->torrent['mediainfo'] ?? '');
}
public function mediainfo(): array
{
    return $this->parsedMediaInfo ??= MediaInfoParser::parse($this->mediainfoRaw());
}
public function about(): string
{
    return \JH\Page\ViewFormat::formatContentCached((string) ($this->torrent["descr"] ?? ''), 'torrent', 600);
}
public function files(): string
{
    return $this->filetree($this->unser('fstruct'), true, (int)$this->torrent["size"]);
}
public function titleUrl(): string
{
    return urlencode(Misc::titleUrl($this->torrent["name"]));
}
public function url():string
{
    return urlencode(Misc::titleUrl($this->torrent["name"]))."-t{$this->id()}.html";
}
/** Total bytes of everything under a folder. */
private function treeSize(array $a): int
{
    $total = 0;
    foreach ($a as $f) {
        $total += \is_array($f) ? $this->treeSize($f) : (int)$f;
    }
    return $total;
}

/** Folders first, then files, each group in natural order (file2 before file10). */
public function sortFiles(array $a): array
{
    uksort($a, function ($aKey, $bKey) use ($a) {
        $aDir = \is_array($a[$aKey]);
        $bDir = \is_array($a[$bKey]);
        if ($aDir !== $bDir) {
            return $aDir ? -1 : 1;
        }
        return strnatcasecmp((string)$aKey, (string)$bKey);
    });
    return $a;
}

/**
 * @param int|null $size unused, kept so existing calls like fileTree($tree, true, $size) still work
 */
public function fileTree(array $a, bool $start = false, ?int $size = null): string
{
    if (!$a) {
        return $start ? '<div class="text-body-secondary small p-3">No files</div>' : '';
    }

    $r = $start
        ? '<div class="card shadow-sm border-0 mb-4"><div class="card-body"><div class="file-tree"><ul class="list-unstyled mb-0">'
        : '';

    foreach ($this->sortFiles($a) as $name => $f) {
        $safe = htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8');

        if (\is_array($f)) {
            $id   = bin2hex(random_bytes(6));
            $size = $this->mkSize($this->treeSize($f));

            $r .= '<li class="my-1">'
                . '<div class="d-flex align-items-center folder-toggle py-1 px-2 rounded" role="button" tabindex="0"'
                . ' data-tree-toggle="' . $id . '" aria-expanded="true">'
                .   '<i id="fldi' . $id . '" class="bi bi-folder2-open text-warning me-2 fs-5"></i>'
                .   '<span class="fw-semibold text-body text-break">' . $safe . '</span>'
                .   '<span class="badge bg-body-secondary text-body-secondary border ms-auto flex-shrink-0">' . $size . '</span>'
                . '</div>'
                . '<div class="collapse show ps-3 border-start ms-3 mt-1" id="treefld' . $id . '">'
                .   '<ul class="list-unstyled mb-0">' . $this->fileTree($f) . '</ul>'
                . '</div>'
                . '</li>';
        } else {
            $r .= '<li class="d-flex justify-content-between align-items-center py-1 px-2 my-1 file-item rounded">'
                . '<div class="text-truncate pe-2">'
                .   '<i class="bi bi-file-earmark-text text-body-secondary me-2"></i>'
                .   '<span class="text-body" title="' . $safe . '">' . $safe . '</span>'
                . '</div>'
                . '<span class="badge bg-body-secondary text-body-secondary border flex-shrink-0">' . $this->mkSize((int)$f) . '</span>'
                . '</li>';
        }
    }

    return $r . ($start ? '</ul></div></div></div>' : '');
}


}
