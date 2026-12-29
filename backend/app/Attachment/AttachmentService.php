<?php
declare(strict_types=1);

namespace JH\Attachment;

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Security\UploadScanner;

/**
 * Manages secure .zip file attachments for blog posts and forum posts.
 *
 * Files are stored above the web root under {IMPORT_LOC}/attachments/YYYY/MM/
 * with random filenames, validated by extension, magic bytes, MIME type,
 * ZipArchive consistency, entry path safety, zip-bomb ratio/cap, and UploadScanner.
 */
class AttachmentService
{
    public const string TYPE_BLOG = 'blog';
    public const string TYPE_FORUM_POST = 'forum_post';

    private const int MAX_ZIP_ENTRIES = 500;
    private const int MAX_UNCOMPRESSED_CAP = 268_435_456; // 256 MB
    private const int MIN_UNCOMPRESSED_FLOOR = 52_428_800; // 50 MB
    private const int MAX_COMPRESSION_RATIO = 50;
    private const array ALLOWED_MIMES = [
        'application/zip',
        'application/x-zip-compressed',
        'application/x-zip',
        'multipart/x-zip',
    ];

    private Dbexec $db;

    public function __construct(?Dbexec $db = null)
    {
        $this->db = $db ?? new Dbexec();
    }

    public static function isEnabled(): bool
    {
        return Config::featureEnabled('attachments_enabled');
    }

    public static function maxSizeMb(): int
    {
        $val = (int) (Config::siteConfig()['attachment_max_size_mb'] ?? 15);
        return max(1, min(100, $val));
    }

    public static function maxPerPost(): int
    {
        $val = (int) (Config::siteConfig()['attachment_max_per_post'] ?? 3);
        return max(1, min(20, $val));
    }

    public static function baseDir(): string
    {
        $importLoc = trim((string) (Config::siteConfig()['IMPORT_LOC'] ?? 'imports'), '/\\');
        if ($importLoc === '') {
            $importLoc = 'imports';
        }
        return rtrim(Config::folder(), '/\\') . DIRECTORY_SEPARATOR . $importLoc . DIRECTORY_SEPARATOR . 'attachments';
    }

    /**
     * Normalizes PHP's $_FILES['attachments'] array (single or multi-file) into a flat list.
     *
     * @return array<int, array{name: string, tmp_name: string, error: int, size: int}>
     */
    public static function normalizeFilesArray(array $filesInput): array
    {
        if (!isset($filesInput['name'])) {
            return [];
        }

        $out = [];
        if (is_array($filesInput['name'])) {
            $count = count($filesInput['name']);
            for ($i = 0; $i < $count; $i++) {
                $err = (int) ($filesInput['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                if ($err === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $out[] = [
                    'name' => (string) ($filesInput['name'][$i] ?? ''),
                    'tmp_name' => (string) ($filesInput['tmp_name'][$i] ?? ''),
                    'error' => $err,
                    'size' => (int) ($filesInput['size'][$i] ?? 0),
                ];
            }
        } else {
            $err = (int) ($filesInput['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($err !== UPLOAD_ERR_NO_FILE) {
                $out[] = [
                    'name' => (string) $filesInput['name'],
                    'tmp_name' => (string) ($filesInput['tmp_name'] ?? ''),
                    'error' => $err,
                    'size' => (int) ($filesInput['size'] ?? 0),
                ];
            }
        }

        return $out;
    }

    /**
     * Validates a candidate .zip file for type, size, structure, path safety, zip bombs, and malware.
     *
     * @return array{ok: bool, error: ?string, file_count: int, safe_name: string}
     */
    public static function validateZip(string $tmpPath, string $originalName, int $size): array
    {
        $safeName = self::sanitizeDisplayName($originalName);
        if (!str_ends_with(strtolower($originalName), '.zip')) {
            return ['ok' => false, 'error' => 'Only .zip files are allowed.', 'file_count' => 0, 'safe_name' => $safeName];
        }

        $maxBytes = self::maxSizeMb() * 1024 * 1024;
        if ($size <= 0 || !is_file($tmpPath)) {
            return ['ok' => false, 'error' => "Attachment \"{$safeName}\" is empty or unreadable.", 'file_count' => 0, 'safe_name' => $safeName];
        }
        if ($size > $maxBytes) {
            return ['ok' => false, 'error' => "Attachment \"{$safeName}\" exceeds the " . self::maxSizeMb() . ' MB limit.', 'file_count' => 0, 'safe_name' => $safeName];
        }

        // Check ZIP magic bytes (PK\x03\x04, PK\x05\x06, or PK\x07\x08).
        $fh = @fopen($tmpPath, 'rb');
        if (!is_resource($fh)) {
            return ['ok' => false, 'error' => "Attachment \"{$safeName}\" could not be read.", 'file_count' => 0, 'safe_name' => $safeName];
        }
        $magic = (string) fread($fh, 4);
        fclose($fh);
        if (!in_array($magic, ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"], true)) {
            return ['ok' => false, 'error' => "Attachment \"{$safeName}\" is not a valid ZIP archive.", 'file_count' => 0, 'safe_name' => $safeName];
        }

        // Verify detected MIME type via fileinfo.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath);
        if (!is_string($mime) || !in_array(strtolower($mime), self::ALLOWED_MIMES, true)) {
            return ['ok' => false, 'error' => "Attachment \"{$safeName}\" has an invalid MIME type.", 'file_count' => 0, 'safe_name' => $safeName];
        }

        // Inspect archive structure, entry paths, and uncompressed size.
        if (!class_exists(\ZipArchive::class)) {
            return ['ok' => false, 'error' => 'ZIP support is not available on the server.', 'file_count' => 0, 'safe_name' => $safeName];
        }

        $zip = new \ZipArchive();
        $openResult = $zip->open($tmpPath, \ZipArchive::CHECKCONS);
        if ($openResult !== true) {
            return ['ok' => false, 'error' => "Attachment \"{$safeName}\" is corrupted or not a valid ZIP file.", 'file_count' => 0, 'safe_name' => $safeName];
        }

        $numFiles = (int) $zip->numFiles;
        $totalUncompressed = 0;
        $maxUncompressed = min(self::MAX_UNCOMPRESSED_CAP, max(self::MIN_UNCOMPRESSED_FLOOR, $size * self::MAX_COMPRESSION_RATIO));

        try {
            if ($numFiles < 1) {
                return ['ok' => false, 'error' => "Attachment \"{$safeName}\" is an empty ZIP archive.", 'file_count' => 0, 'safe_name' => $safeName];
            }
            if ($numFiles > self::MAX_ZIP_ENTRIES) {
                return ['ok' => false, 'error' => "Attachment \"{$safeName}\" contains too many files (max " . self::MAX_ZIP_ENTRIES . ').', 'file_count' => 0, 'safe_name' => $safeName];
            }

            for ($i = 0; $i < $numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    continue;
                }
                $entryName = (string) ($stat['name'] ?? '');
                if (!self::isSafeEntryName($entryName)) {
                    return ['ok' => false, 'error' => "Attachment \"{$safeName}\" contains unsafe file paths.", 'file_count' => 0, 'safe_name' => $safeName];
                }
                $totalUncompressed += max(0, (int) ($stat['size'] ?? 0));
                if ($totalUncompressed > $maxUncompressed) {
                    return ['ok' => false, 'error' => "Attachment \"{$safeName}\" exceeds the safe uncompressed size limit.", 'file_count' => 0, 'safe_name' => $safeName];
                }
            }
        } finally {
            $zip->close();
        }

        // Optional ClamAV / malware scan.
        $scan = UploadScanner::scanFile($tmpPath, false);
        if (!$scan['safe']) {
            return ['ok' => false, 'error' => $scan['reason'] ?? 'Attachment rejected by security scan.', 'file_count' => 0, 'safe_name' => $safeName];
        }

        return ['ok' => true, 'error' => null, 'file_count' => $numFiles, 'safe_name' => $safeName];
    }

    /**
     * Validates, stores, and attaches uploaded .zip files to a blog post or forum post.
     *
     * @return array{saved: int, errors: string[]}
     */
    public function attachUploads(string $entityType, int $entityId, int $userId, array $filesInput): array
    {
        if (!in_array($entityType, [self::TYPE_BLOG, self::TYPE_FORUM_POST], true) || $entityId <= 0 || $userId <= 0) {
            return ['saved' => 0, 'errors' => []];
        }

        $files = self::normalizeFilesArray($filesInput);
        if ($files === []) {
            return ['saved' => 0, 'errors' => []];
        }

        if (!self::isEnabled()) {
            return ['saved' => 0, 'errors' => ['Attachments are currently disabled.']];
        }

        $existingCount = (int) $this->db->run(
            'SELECT COUNT(*) FROM attachments WHERE entity_type = ? AND entity_id = ?',
            [$entityType, $entityId],
            'COUNT'
        );
        $maxPerPost = self::maxPerPost();
        $remaining = max(0, $maxPerPost - $existingCount);
        $errors = [];
        $saved = 0;

        if ($remaining === 0) {
            return ['saved' => 0, 'errors' => ["Maximum of {$maxPerPost} attachments per post reached."]];
        }

        $subDir = date('Y/m');
        $targetDir = self::baseDir() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $subDir);
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
            return ['saved' => 0, 'errors' => ['Could not create attachment storage directory.']];
        }

        foreach ($files as $file) {
            if ($saved >= $remaining) {
                $errors[] = "Only {$maxPerPost} attachments are allowed per post; extra files were skipped.";
                break;
            }
            if ($file['error'] !== UPLOAD_ERR_OK) {
                $errors[] = 'Failed to upload "' . self::sanitizeDisplayName($file['name']) . '".';
                continue;
            }

            $actualSize = is_file($file['tmp_name']) ? (int) (filesize($file['tmp_name']) ?: 0) : $file['size'];
            $check = self::validateZip($file['tmp_name'], $file['name'], $actualSize);
            if (!$check['ok']) {
                $errors[] = $check['error'] ?? 'Invalid ZIP attachment.';
                continue;
            }

            $sha256 = (string) (hash_file('sha256', $file['tmp_name']) ?: '');
            if (strlen($sha256) !== 64) {
                $errors[] = 'Failed to hash "' . $check['safe_name'] . '".';
                continue;
            }

            $storedRel = $subDir . '/' . bin2hex(random_bytes(16)) . '.zip';
            $destPath = self::baseDir() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $storedRel);

            $moved = is_uploaded_file($file['tmp_name'])
                ? @move_uploaded_file($file['tmp_name'], $destPath)
                : @copy($file['tmp_name'], $destPath);

            if (!$moved) {
                $errors[] = 'Could not store "' . $check['safe_name'] . '".';
                continue;
            }
            @chmod($destPath, 0640);

            $this->db->run(
                'INSERT INTO attachments (entity_type, entity_id, user_id, original_name, stored_name, file_size, sha256, file_count)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $entityType,
                    $entityId,
                    $userId,
                    $check['safe_name'],
                    $storedRel,
                    $actualSize,
                    $sha256,
                    $check['file_count'],
                ],
                'ID'
            );
            $saved++;
        }

        return ['saved' => $saved, 'errors' => $errors];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forEntity(string $entityType, int $entityId): array
    {
        if ($entityId <= 0) {
            return [];
        }
        $rows = $this->db->run(
            'SELECT id, entity_type, entity_id, user_id, original_name, stored_name, file_size, sha256, file_count, downloads, created_at
               FROM attachments
              WHERE entity_type = ? AND entity_id = ?
              ORDER BY id ASC',
            [$entityType, $entityId],
            'ALL'
        ) ?: [];

        return array_map([self::class, 'formatRow'], $rows);
    }

    /**
     * Batch-loads attachments for multiple entities, grouped by entity_id.
     *
     * @param int[] $entityIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function forEntities(string $entityType, array $entityIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $entityIds), static fn(int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $rows = $this->db->run(
            "SELECT id, entity_type, entity_id, user_id, original_name, stored_name, file_size, sha256, file_count, downloads, created_at
               FROM attachments
              WHERE entity_type = ? AND entity_id IN ({$placeholders})
              ORDER BY id ASC",
            [$entityType, ...$ids],
            'ALL'
        ) ?: [];

        $grouped = [];
        foreach ($rows as $row) {
            $eid = (int) ($row['entity_id'] ?? 0);
            $grouped[$eid][] = self::formatRow($row);
        }

        return $grouped;
    }

    public function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = $this->db->run(
            'SELECT id, entity_type, entity_id, user_id, original_name, stored_name, file_size, sha256, file_count, downloads, created_at
               FROM attachments
              WHERE id = ?
              LIMIT 1',
            [$id],
            'FETCH'
        );
        return is_array($row) ? self::formatRow($row) : null;
    }

    public function resolvePath(array $attachment): ?string
    {
        $stored = ltrim(str_replace('\\', '/', (string) ($attachment['stored_name'] ?? '')), '/');
        if ($stored === '' || str_contains($stored, '..')) {
            return null;
        }
        $base = realpath(self::baseDir());
        if ($base === false) {
            return null;
        }
        $real = realpath($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $stored));
        if ($real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_file($real)) {
            return null;
        }
        return $real;
    }

    public function incrementDownloads(int $id): void
    {
        if ($id > 0) {
            $this->db->run('UPDATE attachments SET downloads = downloads + 1 WHERE id = ?', [$id]);
        }
    }

    /**
     * Deletes selected attachments belonging to the specified entity and removes their files from disk.
     *
     * @param int[] $ids
     */
    public function deleteByIds(string $entityType, int $entityId, array $ids): int
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
        if ($cleanIds === [] || $entityId <= 0) {
            return 0;
        }
        $placeholders = implode(', ', array_fill(0, count($cleanIds), '?'));
        $rows = $this->db->run(
            "SELECT id, stored_name FROM attachments WHERE entity_type = ? AND entity_id = ? AND id IN ({$placeholders})",
            [$entityType, $entityId, ...$cleanIds],
            'ALL'
        ) ?: [];

        if ($rows === []) {
            return 0;
        }

        $foundIds = [];
        foreach ($rows as $row) {
            $foundIds[] = (int) $row['id'];
            $path = $this->resolvePath($row);
            if ($path !== null) {
                @unlink($path);
            }
        }
        $delPlaceholders = implode(', ', array_fill(0, count($foundIds), '?'));
        $this->db->run(
            "DELETE FROM attachments WHERE id IN ({$delPlaceholders})",
            $foundIds
        );

        return count($foundIds);
    }

    /**
     * Deletes all attachments tied to any post inside a forum topic (DB rows + physical files).
     */
    public function deleteForForumTopic(int $topicId): void
    {
        if ($topicId <= 0) {
            return;
        }
        $rows = $this->db->run(
            "SELECT a.id, a.stored_name
               FROM attachments a
               JOIN forum_posts p ON p.id = a.entity_id
              WHERE a.entity_type = ? AND p.topicid = ?",
            [self::TYPE_FORUM_POST, $topicId],
            'ALL'
        ) ?: [];

        if ($rows === []) {
            return;
        }

        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int) $row['id'];
            $path = $this->resolvePath($row);
            if ($path !== null) {
                @unlink($path);
            }
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $this->db->run("DELETE FROM attachments WHERE id IN ({$placeholders})", $ids);
    }

    private static function formatRow(array $row): array
    {
        $size = (int) ($row['file_size'] ?? 0);
        $sha = (string) ($row['sha256'] ?? '');
        $id = (int) ($row['id'] ?? 0);

        return [
            'id' => $id,
            'entity_type' => (string) ($row['entity_type'] ?? ''),
            'entity_id' => (int) ($row['entity_id'] ?? 0),
            'user_id' => (int) ($row['user_id'] ?? 0),
            'original_name' => (string) ($row['original_name'] ?? 'attachment.zip'),
            'stored_name' => (string) ($row['stored_name'] ?? ''),
            'file_size' => $size,
            'size_formatted' => self::formatBytes($size),
            'sha256' => $sha,
            'sha256_short' => substr($sha, 0, 12),
            'file_count' => (int) ($row['file_count'] ?? 0),
            'downloads' => (int) ($row['downloads'] ?? 0),
            'download_url' => '/attachment/' . $id . '/',
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }

    private static function sanitizeDisplayName(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $base = (string) preg_replace('/[\x00-\x1F\x7F"<>|:*?]+/', '_', $base);
        $base = trim($base);
        if ($base === '') {
            $base = 'attachment.zip';
        }
        if (mb_strlen($base, 'UTF-8') > 180) {
            $ext = str_ends_with(strtolower($base), '.zip') ? '.zip' : '';
            $base = rtrim(mb_substr($base, 0, 180 - strlen($ext), 'UTF-8')) . $ext;
        }
        return $base;
    }

    private static function isSafeEntryName(string $entry): bool
    {
        if ($entry === '' || str_contains($entry, "\0") || str_contains($entry, '\\')) {
            return false;
        }
        if (str_starts_with($entry, '/') || preg_match('/^[A-Za-z]:/', $entry) === 1) {
            return false;
        }
        foreach (explode('/', $entry) as $part) {
            if ($part === '..') {
                return false;
            }
        }
        return true;
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1_048_576) {
            return number_format($bytes / 1_048_576, 2) . ' MB';
        }
        if ($bytes >= 1_024) {
            return number_format($bytes / 1_024, 1) . ' KB';
        }
        return $bytes . ' B';
    }
}
