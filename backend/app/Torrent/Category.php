<?php
declare(strict_types=1);
namespace JH\Torrent;
use JH\DB\Dbexec;
use JH\Cache\CacheFiles;
use function lang;

class Category
{
public $cid, $cats, $status;
private object $cache;
public static array $imdbCats;
private static ?array $memCats = null;
private static ?array $byId = null;
private string $key = "categories";

public static function resetMemoryCache(): void
{
    self::$memCats = null;
    self::$byId = null;
    self::$imdbCats = [];
}
public function __construct(?int $i=null)
{
    $this->cache = \JH\Init\Init::cache();
    $this->status = ($this->all())?"FROM CACHE":"FROM DB";
    if(isset($i)){
        $this->cid = $i;
    }
}

public function all()
{
    if (self::$memCats !== null) {
        $this->cats = self::$memCats;
        return true;
    }
    if ($this->fromCache()) {
        self::$memCats = \is_array($this->cats) ? $this->cats : [];
        self::$byId = null;
        return true;
    }
    if ((new CacheFiles())->refreshAll()) {
        $c = $this->cache->Get($this->key);
        if (\is_array($c)) {
            $this->cats = $c;
            self::$memCats = $c;
            self::$byId = null;
            return true;
        }
    }
    $this->cats = $this->fromDb();
    self::$memCats = $this->cats;
    self::$byId = null;
    return false;
}

public function fromCache(): bool
{
    if($this->cache->isCached()){
        $c_cat = $this->cache->Get($this->key);
        if($c_cat){
            if(\is_array($c_cat)){
                $this->cats = $c_cat;
                return true;
            }else{
                return false;
            }
        }else{
            return false;
        }
    }else{
        return false;
    }
}
public function fromDb(): array
{
    $o = new Dbexec();
    $q = $o->run("SELECT * FROM $this->key");
    return $q ? $q->fetchAll(\PDO::FETCH_ASSOC) : [];
}
public function cat(?int $i=null):mixed
{
    $id = empty($i) ? ($this->cid ?? null) : $i;
    if ($id === null) {
        return false;
    }
    if (self::$byId === null) {
        $map = [];
        foreach (\is_array($this->cats) ? $this->cats : [] as $r) {
            if (isset($r['id'])) {
                $map[(int) $r['id']] = $r;
            }
        }
        self::$byId = $map;
    }
    return self::$byId[(int) $id] ?? false;
}
public function parentCats(): array
{
    $k = "parent_id";
    $i = "0";
    $result = $this->search($i,$k);
    return $result;
}
public function subCats(int $i,bool $sort=false): array
{
    $k = "parent_id";
    $result = $this->search($i,$k);
    if($sort===false){
        return $result;
    }else{
        $r = [];
        foreach($result as $scat){
            $r[] = $scat['id'];
        }
        return $r;
    }
}
public function findID(string $name):int|string
{
  $k = "name";
  $i = $name;
$result = $this->search($i,$k);
$first = reset($result);
return \is_array($first) && isset($first['id']) ? $first['id'] : 0;
}

public function linksP(): array
{
    $key = $this->key."_link";
    $links = $this->cache->Get($key);
    if($links){
        $r = $links;
    }else{
    foreach($this->parentCats() as  $cat){
        $name = str_replace(' ', '', strtolower($cat['name']));
        $r[] =  [$name=>$cat['id']];
    }
        (isset($r))?$this->cache->Set($key,$r,10800):$r=[];
    }
    return $r;
}
public function linksSub(int $id): array
{
    $key = $this->key."_link_".$id;
    $links = $this->cache->Get($key);
    if($links){
        $r = $links;
    }else{
    foreach($this->subCats($id) as $cat){
        $name = str_replace(' ', '', strtolower($cat['name']));
        $r[] =  [$name=>$cat['id']];
    }
        (isset($r))?$this->cache->Set($key,$r,10800):$r=[];
    }
    return $r;
}

public function findLink(string $name,bool|int $parent=true): mixed
{
    $r = false;
    $array = ($parent===true)?$this->linksP():$this->linksSub($parent);
    foreach ($array as $cat) {
        if (key($cat) == $name) {
            $r = $cat[$name];
        }
    }
return $r;
}

private function search(int|string $i,string $k,bool|array $data=false)
{
    $arr = ($data===false)?$this->cats:$data;
    $result = array_filter($arr, function($v) use ($k, $i) {
        return isset($v[$k]) && $v[$k] == $i;
    });
return $result;
}

private function imdbCatList():void
{
    foreach ($this->parentCats() as $cat) {
        foreach ($this->subCats($cat["id"]) as $scat) {
            if($scat['imdb']=="yes"){
                self::$imdbCats[] = $scat['id'];
            }
        }
    }
}
/**
 * get all imdb supported category ids
 * @return array
 */
public function imdbCategory():array
{
    if(empty(self::$imdbCats)){
        $this->imdbCatList();
    }
    return self::$imdbCats ?? [];
}
public function checkCategory(int $i): bool
{
    $c = $this->cat($i);
    $r = ($c)?(($c['parent_id']!="0")?true:false):false;
    return $r;
}

/**
 * Parse comma/newline-separated search tags (supports optional "Label:token" format).
 *
 * @return list<array{label: string, token: string}>
 */
public static function parseSearchTags(?string $raw): array
{
    if ($raw === null || trim($raw) === '') {
        return [];
    }

    $parts = preg_split('/[,\r\n]+/u', $raw) ?: [];
    $seen = [];
    $out = [];

    foreach ($parts as $part) {
        $entry = trim($part);
        if ($entry === '') {
            continue;
        }
        if (str_contains($entry, ':')) {
            [$labelPart, $tokenPart] = array_pad(explode(':', $entry, 2), 2, '');
            $label = trim($labelPart);
            $token = trim($tokenPart);
        } else {
            $label = $entry;
            $token = $entry;
        }
        if ($label === '' || $token === '') {
            continue;
        }
        $label = mb_substr($label, 0, 40, 'UTF-8');
        $token = mb_substr($token, 0, 40, 'UTF-8');
        $key = mb_strtolower($token, 'UTF-8');
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = ['label' => $label, 'token' => $token];
        if (\count($out) >= 24) {
            break;
        }
    }

    return $out;
}

/**
 * Normalize raw search tag input to a canonical comma-separated string (or null when empty).
 */
public static function normalizeSearchTags(?string $raw): ?string
{
    $parsed = self::parseSearchTags($raw);
    if ($parsed === []) {
        return null;
    }

    $items = [];
    foreach ($parsed as $item) {
        $items[] = $item['label'] === $item['token']
            ? $item['label']
            : ($item['label'] . ':' . $item['token']);
    }

    return implode(', ', $items);
}

/**
 * Return configured search tags for a category, falling back to its parent category if unset.
 *
 * @return list<array{label: string, token: string}>
 */
public function searchTagsFor(int $categoryId): array
{
    $row = $this->cat($categoryId);
    if (!\is_array($row)) {
        return [];
    }

    $tags = self::parseSearchTags(isset($row['search_tags']) ? (string) $row['search_tags'] : null);
    if ($tags !== []) {
        return $tags;
    }

    $parentId = (int) ($row['parent_id'] ?? 0);
    if ($parentId > 0) {
        $parent = $this->cat($parentId);
        if (\is_array($parent)) {
            return self::parseSearchTags(isset($parent['search_tags']) ? (string) $parent['search_tags'] : null);
        }
    }

    return [];
}
public function printCategory(string $name,?int $selected=null): string
{
    $r = "<select id=\"type\" name=\"" . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "\" placeholder=\"Select Category\" autocomplete=\"off\">\n";
    $r .= "  <option value=\"\">" . lang()->trans('select.category',domain:'torrent') . "</option>\n";

    foreach ($this->parentCats() as $cat) {
        $catName = htmlspecialchars($cat['name'], ENT_QUOTES, 'UTF-8');
        $catIcon = htmlspecialchars($cat['icon'] ?? 'folder', ENT_QUOTES, 'UTF-8');

        $r .= "  <optgroup label=\"{$catName}\" data-icon=\"bi bi-{$catIcon}\">\n";

        foreach ($this->subCats($cat["id"]) as $scat) {
            $scatId = (int)$scat['id'];
            $scatName = htmlspecialchars($scat['name'], ENT_QUOTES, 'UTF-8');
            $scatIcon = htmlspecialchars($scat['icon'] ?? 'tag', ENT_QUOTES, 'UTF-8');
            $mySel = ($selected==$scatId)?" selected":"";
            $r .= "    <option value=\"{$scatId}\" data-icon=\"bi bi-{$scatIcon}\" data-parent=\"{$catName}\"{$mySel}>{$scatName}</option>\n";
        }

        $r .= "  </optgroup>\n";
    }

    $r .= "</select>";
    return $r;
}

}
