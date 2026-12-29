<?php
declare(strict_types=1);
namespace JH\Torrent;

use JH\Common\Time;
use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Language;
use JH\Torrent\FileHandler;
use Symfony\Component\Translation\Translator;
use JH\Search\Search;
use JH\Http;
use JH\Log;
use JH\User\Reputation;
use JH\User\Achievement;

class Insert
{

private TorrentFile $torrent;
private array $config;
public int $uploader = 0;
public string $protocol = '';
public array $error = [];
private ?Log $log = null;
private Dbexec $db;
private Translator $lang;
public function __construct(mixed $file)
{
    $this->config = Config::siteConfig();
    $this->db     = new Dbexec();
    $this->lang   = Language::service();

    // A guest has no CURUSER, and assigning null to "public int" throws a TypeError
    $curuser = Http::getSession('CURUSER');
    $this->uploader = (int) ($curuser['id'] ?? 0);
    if ($this->uploader <= 0) {
        $this->error[] = $this->lang->trans('login.required', domain: 'torrent');   // add this translation key
        return;
    }

    try {
        $this->torrent = @TorrentFile::load($file);

        // Limits while parsing: a hostile .torrent can hold hundreds of thousands of files or deep
        // folder nesting, and "../" in a path is dangerous for the downloader's client.
        $files = 0;
        $this->torrent->setParseValidator(function ($name, array $paths) use (&$files): void {
            if (++$files > 20000 || \count($paths) > 32) {
                throw new ParseException('Torrent has too many files or folders');
            }
            foreach ($paths as $p) {
                if ($p === '.' || $p === '..' || str_contains((string) $p, "\0")) {
                    throw new ParseException('Unsafe file path');
                }
            }
        });

        $this->torrent->parse(); // rejects fake torrent files
    } catch (\Throwable $e) {
        // The real reason goes to the log, the visitor gets the generic message
        $this->log()->error('torrent', 'Torrent file could not be read', ['error' => $e->getMessage()]);
        $this->error[] = $this->lang->trans('read.error', domain: 'torrent');
        return;
    }

    $this->protocol = $this->torrent->getProtocol();

    if (!$this->protocolCheck()) {
        return;
    }
    if ($this->torrent->isPrivate()) {
        $this->error[] = $this->lang->trans('no.private', domain: 'torrent');
        return;
    }
    if ($this->checkInfoHash()) {
        $this->error[] = $this->lang->trans('torrent.excist', domain: 'torrent');
    }
}

private function log(): Log
{
    return $this->log ??= new Log();
}
public function status():bool
{
    return (empty($this->error));
}

public function getErrors():array
{
    return $this->error;
}

/**
 * Find potential duplicate torrents by similar normalized name or identical file size.
 *
 * @return list<array{id:int,name:string,size:int,seeders:int,leechers:int,match:string}>
 */
public static function findPotentialDuplicates(string $title, int $sizeBytes, ?\JH\DB\Dbexec $db = null): array
{
    $db ??= new \JH\DB\Dbexec();
    $cleanTitle = trim(preg_replace('/\s+/', ' ', str_replace(['.', '_', '-'], ' ', $title)) ?? '');
    $tokens = array_values(array_filter(
        explode(' ', $cleanTitle),
        static fn(string $t): bool => mb_strlen($t) >= 3
    ));
    $likePrefix = '';
    if ($tokens !== []) {
        $likePrefix = implode(' ', array_slice($tokens, 0, 3));
    }

    $conds = [];
    $params = [];
    if ($sizeBytes > 0) {
        $conds[] = 'size = ?';
        $params[] = $sizeBytes;
    }
    if ($likePrefix !== '') {
        $conds[] = 'name LIKE ?';
        $params[] = '%' . addcslashes($likePrefix, '%_\\') . '%';
    }
    if ($conds === []) {
        return [];
    }

    $rows = $db->run(
        'SELECT id, name, size, seeders, leechers FROM torrents WHERE ' . implode(' OR ', $conds) . ' ORDER BY id DESC LIMIT 5',
        $params,
        'ALL'
    );
    if (!\is_array($rows)) {
        return [];
    }

    $results = [];
    foreach ($rows as $row) {
        $rowSize = (int) ($row['size'] ?? 0);
        $match = ($sizeBytes > 0 && $rowSize === $sizeBytes) ? 'size' : 'name';
        $results[] = [
            'id'       => (int) $row['id'],
            'name'     => (string) $row['name'],
            'size'     => $rowSize,
            'seeders'  => (int) ($row['seeders'] ?? 0),
            'leechers' => (int) ($row['leechers'] ?? 0),
            'match'    => $match,
        ];
    }
    return $results;
}

private function protocolCheck(): bool
{
    $allowed = match ($this->protocol) {
        'v1'     => true,
        'v2'     => (bool) $this->config['TORRENT_V2'],
        'hybrid' => (bool) $this->config['TORRENT_HYBRID'],
        default  => false,
    };

    if ($allowed) {
        return true;
    }

    $this->error[] = match ($this->protocol) {
        'v2'     => $this->lang->trans('no.torrentv2', domain: 'torrent'),
        'hybrid' => $this->lang->trans('no.hybrid', domain: 'torrent'),
        default  => $this->lang->trans('error.add', domain: 'torrent'),
    };
    return false;
}
/**
 * will update torrent file with new announce, tracker list, comment based on the torrent settings
 * @return void
 */
public function setCustom():void
{
    if($this->config['announce']){
        $this->torrent->setAnnounce($this->config['announce_url']);
    }
    if($this->config['insert_announce']){
        $this->torrent->setAnnounceList($this->config['announce_list']);
    }
    if($this->config['insert_comment']){
        $this->torrent->setComment($this->config['torrent_comment']);
    }
}
/**
     * Move the verified uploaded file to the temporary staging directory.
     * Call this ONLY after confirming status() === true.
     *
     * @param array $fileData Raw $_FILES['torrent'] array
     * @param string $tempDir Optional custom temporary directory
     * @return array Staged metadata payload
     * @throws \RuntimeException If file movement fails
     */
    public function storeTemp(array $fileData, string $tempDir = ''): array|bool
    {
        $tmpSource = $fileData['tmp_name'];
        $originalName = $fileData['name'] ?? 'file.torrent';

        // Prepare staging directory
        $targetDir = $tempDir !== '' ? $tempDir : sys_get_temp_dir() . '/torrent_staging';
        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            $this->log()->error('torrent', 'Failed to create temporary upload directory.');
            return false;
           // throw new \RuntimeException("Failed to create temporary upload directory.");
        }
        $this->cleanupTemp($targetDir);
        // Generate clean unique filename
        $uniqueId = bin2hex(random_bytes(16));
        $stagedPath = $targetDir . '/' . $uniqueId . '.torrent';

        if (!move_uploaded_file($tmpSource, $stagedPath)) {
            //throw new \RuntimeException("Failed to move uploaded file to temporary storage.");
            $this->log()->error('torrent', 'Failed to move uploaded file to temporary storage.');
            return false;
        }

        return [
            'staged_path'   => $stagedPath,
            'original_name' => pathinfo($originalName, PATHINFO_FILENAME),
            'extension'     => strtolower(pathinfo($originalName, PATHINFO_EXTENSION)),
            'size'          => filesize($stagedPath),
            'info_hash'     => $this->torrent->getInfoHash(),
            'file_list'     => $this->torrent->getFileList(),
            'created_at'    => time(),
        ];
    }
/**
 * cleans up temperory files from disk if expired
 * @param string $tempDir
 * @param int $maxAgeSeconds
 * @return int
 */
public function cleanupTemp(string $tempDir = '', int $maxAgeSeconds = 900): int
{
    if (!is_dir($tempDir)) {
        return 0;
    }

    $deletedCount = 0;
    $files = glob($tempDir . '/*.torrent');

    if ($files === false) {
        return 0;
    }

    $currentTime = time();

    foreach ($files as $file) {
        if (is_file($file)) {
            if (($currentTime - filemtime($file)) > $maxAgeSeconds) {
                if (@unlink($file)) {
                    $deletedCount++;
                }
            }
        }
    }
    if($deletedCount > 0){
        $this->log()->info('torrent', 'Deleted temp stored torrent(for Upload proccess) files from disk',['removed'=>$deletedCount]);
    }
    return $deletedCount;
}

/**
 * Checks tracker list and if empty, adds the default list from config to the torrent file
 */
private function defaultTrackers():void
{
    if(empty($this->torrent->getAnnounceList())){
        $this->torrent->setAnnounceList($this->config['announce_list']);
    }
}

/**
 * data method array keys
 * $this->protocol,//0
 * $this->torrent->getInfoHashV1(),//1
 * $this->torrent->getInfoHashV2(),//2
 * $this->torrent->getName(),//3
 * $this->torrent->getMagnetLink(),//4
 * $this->torrent->getSize(),//5
 * $this->torrent->getFileMode(),//6
 * $this->torrent->getFileCount(),//7
 * $this->torrent->getFileTree(),//8
 * $this->torrent->getAnnounce(),//9
 * $this->torrent->getFlatAnnounceList(),//10
 * $this->torrent->getInfoHashV2ForTracker()//11
 * @return array<array|float|int|mixed|string>
 */
public function data():array
{
    return [
        $this->protocol,//0
        $this->torrent->getInfoHashV1(),//1
        $this->torrent->getInfoHashV2(),//2
        $this->torrent->getName(),//3
        $this->torrent->getMagnetLink(),//4
        $this->torrent->getSize(),//5
        $this->torrent->getFileMode(),//6
        $this->torrent->getFileCount(),//7
        $this->torrent->getFileTree(),//8
        $this->torrent->getAnnounce(),//9
        $this->torrent->getFlatAnnounceList(),//10
        $this->torrent->getInfoHashV2ForTracker()//11
    ];
}
/**
 * compress the raw data and import to disk in .gz
 * @param string $name
 * @return void
 */
public function save(string $name):void
{
   // $path = $_SERVER['DOCUMENT_ROOT'].$this->config['torrent_dir']."/".$name.".torrent";
   // $this->torrent->dump($path);
   (new FileHandler())->storeRaw($this->torrent->dumpToString(),"{$name}.torrent");

}
/**
 * check if the infohash excist in the database(duplicate)
 * @return bool true if excist
 */
public function checkInfoHash(): bool
{
    $checks = [];

    if ($this->protocol !== 'v2' && ($h = $this->torrent->getInfoHashV1())) {
        $checks['info_hash'] = $h;
    }
    if ($this->protocol !== 'v1' && ($h = $this->torrent->getInfoHashV2())) {
        $checks['info_hash2'] = $h;
    }

    foreach ($checks as $col => $hash) { // $col is one of the two fixed names above
        $row = $this->db->run("SELECT id FROM torrents WHERE {$col} = ? LIMIT 1", [$hash], "FETCH");
        if (!empty($row['id'])) {
            return true;
        }
    }
    return false;
}
/**
 * Cleans and validates the form data for torrent upload.
 * Ensures required fields are present and properly formatted.
 * @param array $f
 * @param string $fallbackName
 * @return array{Anon: string, Cat: int, Descr: string, MediaInfo: string, Name: string, Tags: string, imdb: string}
 */
private function cleanForm(array $f, string $fallbackName): ?array
{
    $name = trim((string) ($f['Name'] ?? ''));
    $name = mb_substr($name !== '' ? $name : $fallbackName, 0, 255);

    $cat = (int) ($f['Cat'] ?? 0);
    if ($cat <= 0 || empty((new Category())->cat($cat))) {
        $this->error[] = $this->lang->trans('error.add', domain: 'torrent');   // or a dedicated "bad category" key
        return null;
    }

    // the page code compares anon with "yes" and splits tags on ";"
    $tags = array_slice(array_unique(array_filter(array_map('trim', explode(';', (string) ($f['Tags'] ?? ''))))), 0, 15);
    $imdb = \JH\Common\ImdbId::normalize((string) ($f['imdb'] ?? ''));

    return [
        'Name'      => $name,
        'Cat'       => $cat,
        'Descr'     => (string) ($f['Descr'] ?? ''),
        'MediaInfo' => MediaInfoParser::normalizeText((string) ($f['MediaInfo'] ?? '')),
        'Anon'      => (($f['Anon'] ?? 'no') === 'yes') ? 'yes' : 'no',
        'Tags'      => implode(';', $tags),
        'imdb'      => $imdb,
    ];
}
/**
 * initiates torrent upload (saving on disk+DB)
 * @param array $formData with keys Descr,Name,Cat,Tags,Anon
 * @return int|false false if failed and success will return torrent id
 */
public function upload(array $formData): int|false
{
    // 1. Prepare the torrent file
    // Drop root fields the uploader added (url-list / httpseeds make downloaders' clients fetch from
    // any URL, nodes, publisher...). Keeps announce, info, piece layers, comment, created by, creation date, encoding.
    // Do NOT use clean() or cleanInfoFields() here: they change the info dictionary, and with it the info hash.
    $this->torrent->cleanRootFields();

    $this->torrent->optimizeAnnounceList(
        $this->config['dead_announce_list'],
        $this->config['announce_list'],
        $this->config['max_trackers']
    );
    $this->setCustom();

    $data = $this->data();
    $form = $this->cleanForm($formData, (string) ($data[3] ?? ''));
    if ($form === null) {
        return false;
    }

    $date = Time::datetimeNow();

    // 2. Insert the row
    $sql = "INSERT INTO torrents (
                filename, owner, name, category, descr, mediainfo, anon, tags, imdb,
                protocol, added, info_hash, info_hash2, info_hash2_announce,
                size, type, numfiles, announce, trackerurls, fstruct,
                last_action, seeders, leechers
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

    $id = $this->db->run($sql, [
        $data[3], $this->uploader, $form['Name'], $form['Cat'],
        $form['Descr'], $form['MediaInfo'] !== '' ? $form['MediaInfo'] : null,
        $form['Anon'], $form['Tags'], $form['imdb'],
        $data[0], $date, $data[1], $data[2], $data[11],
        $data[5], $data[6], $data[7], $data[9],
        json_encode($data[10] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
        json_encode($data[8] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
        $date, 0, 0,
    ], 'ID');

    if (!$id) {
        return false;
    }
    $id = (int) $id;

    // 3. Save the file. If this fails the row must go too, otherwise the hash stays "taken"
    //    and the user can never upload the same torrent again.
    try {
        $this->save((string) $id);
    } catch (\Throwable $e) {
        $this->log()->error('torrent', 'Saving the torrent file failed, row removed', ['id' => $id, 'error' => $e->getMessage()]);
        $this->db->run("DELETE FROM torrents WHERE id = ?", [$id], "STATUS");
        $this->error[] = $this->lang->trans('error.add', domain: 'torrent');
        return false;
    }

    // 4. Everything below is optional: the torrent exists now, so none of it may fail the upload.
    try {
        \JH\Cache\TaggedCache::invalidateTags(['torrents.list']);
    } catch (\Throwable) {
    }
    try {
        (new Search('', '', true))->sync($id, 'add'); // queues a retry when search is down
    } catch (\Throwable $e) {
        $this->log()->error('torrent', 'Search index update failed', ['id' => $id, 'error' => $e->getMessage()]);
    }

    try {
        // 30 seconds: the uploader's client has to announce before a tracker knows the torrent.
        // (requestScrape(.., 0) would queue immediately and is meant for page views, not uploads.)
        \JH\Torrent\ScrapeQueue::scrapeNewTorrent($id, 30);
    } catch (\Throwable $e) {
        $this->log()->error('torrent', 'Could not queue the first scrape', ['id' => $id, 'error' => $e->getMessage()]);
    }

    try {
        \JH\User\UserStats::increment((int) $this->uploader, 'torrent_uploads');
    } catch (\Throwable $e) {
        $this->log()->error('torrent', 'Reputation award failed', ['id' => $id, 'error' => $e->getMessage()]);
    }

    return $id;
}
}
