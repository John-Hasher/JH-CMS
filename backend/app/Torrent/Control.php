<?php
declare(strict_types=1);
namespace JH\Torrent;

use JH\Http;
use JH\Misc\Misc;
use JH\Log;
use JH\History;
use JH\Common\Time;
use JH\DB\Dbexec;
use JH\Init\Init;
use JH\Search\Search;
use JH\Security\InputValidator as V;
use JH\User\Permissions;

class Control
{
    private View $torrent;
    private array $currentUser;
    public array $error = [];

    public function __construct(View $torrent, array $currentUser)
    {
        $this->torrent = $torrent;
        $this->currentUser = $currentUser;
    }

    public function handlePostRequest():bool
    {
        if (Http::method() !== 'POST') {
            return false;
        }
        if (Http::post('action')=='delete') {
            return $this->processDelete();
        }
        if (Http::post('action')=='edit') {
            return $this->processUpdate();
        }
        return false;
    }

    private function processDelete():bool
    {
        $id = $this->torrent->id();
        $delreason = trim(Http::post('reason',''));
        $hard = false;
        if(Permissions::can($this->currentUser, 'torrents.edit')){
            $hard = (Http::post('harddel','no')=='yes')?true:false;
        }

        if (empty($delreason)) {
            $this->error[] = lang()->trans('delete.reason.required', domain: 'torrent');
            return false;
        }

        return $this->delete($delreason,$hard);
    }

    private function delete(string $reason,bool $hard=false):bool
    {
        $id = $this->torrent->id();
        if($hard){
            (new FileHandler())->delete($id);
            $status = new Dbexec()->run("DELETE FROM torrents WHERE id = ?",[$id],"STATUS");
        }else{
            $status = new Dbexec()->run("UPDATE torrents SET del=?,del_reason=?,del_on=?,del_by=? WHERE id = ?",['yes',$reason,Time::datetimeNow(),$this->currentUser['id'],$id],"STATUS");
        }
        (new Search('', '', true))->sync($id, 'delete');
        Init::cache()->reset("torrents_{$id}");
        \JH\Cache\TaggedCache::invalidateTags(['torrents.list']);
        (new Log())->info('torrent','Torrent deleted',['id'=>$id,'user'=>$this->currentUser['id'],'reason'=>$reason,'hard'=>$hard]);
        return $status;
    }

    private function processUpdate():bool
    {
        $updateset = [];
        $updatepar = [];
        $id = $this->torrent->id();
        $row = $this->torrent->torrent;
        $history = new History();
        $postName = trim(Http::post('name',$row['name']));
        $name = str_replace(".torrent", "", $postName);
        if ($row['name'] !== $name) {
            if (empty($name) || !V::checkLength($name,7,150)) {
                $this->error[] = lang()->trans('e.title', domain:'torrent');
                return false;
            }else{
                $updateset[] = "name = ?";
                $updatepar[] = $name;
                $history->newLine("NAME: {$row['name']}  TO  {$name}");
            }
        }

        $postDescr = Http::post('descr', $row['descr']);
        if ($row['descr'] !== $postDescr) {
            if(empty($postDescr) || !V::checkLength($postDescr,10,65535)){
                $this->error[] = lang()->trans('e.descr',['%maxlength%'=>number_format(65535)],'torrent');
                return false;
            }else{
                $updateset[] = "descr = ?";
                $updatepar[] = $postDescr;
                $history->newLine("DESCRIPTION: Edited.");
            }
        }

        $category = (int)Http::post('category', $row['category']);
        if ($category > 0 && $row['category'] !== $category && (new Category())->checkCategory($category)) {
            $updateset[] = "category = ?";
            $updatepar[] = $category;
            $history->newLine("CATEGORY(ID):  {$row['category']} TO {$category}");
        }

        $postImdb = Http::post('imdb');
        if ($postImdb !== null) {
            $imdb = \JH\Common\ImdbId::normalize((string) $postImdb);
            $effectiveCategory = ($category > 0 && (new Category())->checkCategory($category)) ? $category : (int) $row['category'];
            if ((string) ($row['imdb'] ?? '0') !== $imdb && \in_array($effectiveCategory, (new Category())->imdbCategory())) {
                $updateset[] = "imdb = ?";
                $updatepar[] = $imdb;
                $history->newLine("IMDB: {$row['imdb']}  TO {$imdb}");
            }
        }

        $visible = Http::post('visible') === 'yes' ? 'yes' : 'no';
        if(Permissions::can($this->currentUser, 'torrents.edit')){
            if ($row['visible'] != $visible) {
                $updateset[] = "visible = ?";
                $updatepar[] = $visible;
                $history->newLine("VISIBILITY: {$row['visible']} TO {$visible}");
            }
        }

        $anon = Http::post('anon') === 'yes' ? 'yes' : 'no';
        if ($row['anon'] != $anon) {
            $updateset[] = "anon = ?";
            $updatepar[] = $anon;
            $history->newLine("ANONYMITY: {$row['anon']} TO {$anon}");
        }

        $sTags = trim(Http::post('stags', ''));
        if ($row['tags'] != $sTags) {
            $searchTags = (V::checkLength($sTags,3,120))?Misc::searchTag($sTags):'';
            $updateset[] = "tags = ?";
            $updatepar[] = $searchTags;
            $history->newLine("SEARCH TAGS: {$row['tags']} TO {$searchTags}");
            //"UPDATE torrents SET tags = JSON_ARRAY_APPEND(COALESCE(tags, '[]'), '$', ?) WHERE id = ? AND NOT JSON_CONTAINS(COALESCE(tags, '[]'), JSON_QUOTE(?))"
        }

        $postMediaInfo = MediaInfoParser::normalizeText((string) Http::post('mediainfo', (string) ($row['mediainfo'] ?? '')));
        if (Http::hasFile('nfo_file') && Http::file('nfo_file')->isValid()) {
            $nfoFile = Http::file('nfo_file');
            $nfoExt = strtolower((string) pathinfo($nfoFile->getClientOriginalName(), PATHINFO_EXTENSION));
            if ($nfoFile->getSize() <= 262144 && \in_array($nfoExt, ['nfo', 'txt', 'log'], true)) {
                $rawNfo = @file_get_contents($nfoFile->getPathname());
                if (\is_string($rawNfo) && trim($rawNfo) !== '') {
                    $postMediaInfo = MediaInfoParser::normalizeText($rawNfo);
                }
            }
        }
        if ($postMediaInfo !== (string) ($row['mediainfo'] ?? '')) {
            $updateset[] = "mediainfo = ?";
            $updatepar[] = $postMediaInfo !== '' ? $postMediaInfo : null;
            $history->newLine("MEDIAINFO/NFO: Updated.");
        }

        if (Permissions::can($this->currentUser, 'torrents.edit')) {
            foreach (['featured_until' => 'FEATURED', 'freeleech_until' => 'FREELEECH'] as $col => $label) {
                $rawDate = Http::post($col);
                if ($rawDate !== null) {
                    $cleanDate = trim((string) $rawDate);
                    $normalized = null;
                    if ($cleanDate !== '') {
                        $ts = strtotime($cleanDate);
                        if ($ts !== false) {
                            $normalized = date('Y-m-d H:i:s', $ts);
                        }
                    }
                    $oldVal = !empty($row[$col]) ? (string) $row[$col] : null;
                    if ($oldVal !== $normalized) {
                        $updateset[] = "{$col} = ?";
                        $updatepar[] = $normalized;
                        $history->newLine("{$label}: " . ($oldVal ?? 'none') . ' TO ' . ($normalized ?? 'none'));
                    }
                }
            }
        }

        if (!empty($updateset)) {
            $updateset[] = "history = ?";
            $updatepar[] = $history->fullHistory($row['history']);

            (new Dbexec())->run("UPDATE torrents SET " . implode(", ", $updateset) . " WHERE id = ?", [...$updatepar, $id], 'STATUS');

            // update() removes the torrent from the index when it is no longer indexable (hidden, banned...)
            (new Search('', '', true))->sync($id, 'update');
            Init::cache()->reset("torrents_{$id}");
            \JH\Cache\TaggedCache::invalidateTags(['torrents.list']);

            // F2: Notify users who bookmarked this torrent
            try {
                $bmDb = new Dbexec();
                $bmUsers = $bmDb->run(
                    'SELECT user_id FROM torrent_bookmarks WHERE torrent_id = ? AND user_id <> ? LIMIT 200',
                    [$id, (int) ($this->currentUser['id'] ?? 0)],
                    'ALL'
                ) ?: [];
                if ($bmUsers !== []) {
                    $notif = new \JH\User\NotificationService($bmDb);
                    $tName = $this->torrent->rawName();
                    $tUrl = '/' . $this->torrent->url();
                    foreach ($bmUsers as $bu) {
                        $notif->notify(
                            (int) $bu['user_id'],
                            'bookmark_update',
                            'Bookmarked torrent updated',
                            mb_substr($tName, 0, 180),
                            $tUrl
                        );
                    }
                }
            } catch (\Throwable) {
            }
        }
        return true;
    }

    public function getErrors():array
    {
        return $this->error;
    }
}
