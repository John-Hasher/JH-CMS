<?php

declare(strict_types=1);

namespace JH;

use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Encoders\AvifEncoder;
use Intervention\Image\Encoders\GifEncoder;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\EncoderInterface;
use Intervention\Image\Interfaces\ImageInterface;
use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Language;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

class Gallery
{
    private const MIME_TO_EXT = [
        'image/jpeg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
    ];

    private Dbexec $db;
    private int $userId;
    private bool $readonly;
    private string $importFolder;
    private string $imageFold;
    private string $tmbFold;
    private int $maxSize;
    private array $allowedTypes;

    public function __construct(bool $readonly = false)
    {
        $this->readonly = $readonly;
        $this->db = new Dbexec(false);
        $curuser = Http::getSession('CURUSER');
        $this->userId = (int) ($curuser['id'] ?? 0);

        $cfg = Config::siteConfig();
        $this->importFolder = rtrim(Config::folder(), '/\\') . '/' . trim((string) ($cfg['IMPORT_LOC'] ?? 'imports'), '/\\') . '/';
        $this->imageFold = trim((string) ($cfg['IMAGE_FOLD'] ?? 'images'), '/\\');
        $this->tmbFold = trim((string) ($cfg['TMB_FOLD'] ?? 'thumbnails'), '/\\');

        $maxMb = max(1, (int) ($cfg['image_max_filesize'] ?? 5));
        $this->maxSize = $maxMb * 1024 * 1024;
        $this->allowedTypes = array_keys(self::MIME_TO_EXT);
    }

    /**
     * Normalized gallery configuration settings.
     *
     * @return array{max_file_mb:int,max_images_per_user:int,max_storage_mb:int,max_dimension:int,auto_webp:bool,allowed_formats:array<int,string>}
     */
    public function settings(): array
    {
        $cfg = Config::siteConfig();
        $rawFormats = strtolower((string) ($cfg['gallery_allowed_formats'] ?? 'jpg,jpeg,png,gif,webp,avif'));
        $formats = array_values(array_unique(array_filter(array_map('trim', explode(',', $rawFormats)))));
        if ($formats === []) {
            $formats = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];
        }

        return [
            'max_file_mb' => max(1, (int) ($cfg['image_max_filesize'] ?? 5)),
            'max_images_per_user' => max(0, (int) ($cfg['gallery_max_images_per_user'] ?? 100)),
            'max_storage_mb' => max(0, (int) ($cfg['gallery_max_storage_mb'] ?? 100)),
            'max_dimension' => max(0, (int) ($cfg['gallery_max_dimension'] ?? 2560)),
            'auto_webp' => (bool) ($cfg['gallery_auto_webp'] ?? false),
            'allowed_formats' => $formats,
        ];
    }

    /**
     * Current usage and quota limits for a user.
     */
    public function getUserQuota(?int $userId = null): array
    {
        $uid = $userId ?? $this->userId;
        $settings = $this->settings();
        $row = $this->db->run(
            'SELECT COUNT(*) AS cnt, COALESCE(SUM(file_size), 0) AS total_bytes FROM images WHERE user_id = ?',
            [$uid],
            'FETCH'
        );

        $usedCount = (int) ($row['cnt'] ?? 0);
        $usedBytes = (int) ($row['total_bytes'] ?? 0);
        $maxImages = $settings['max_images_per_user'];
        $maxBytes = $settings['max_storage_mb'] > 0 ? $settings['max_storage_mb'] * 1024 * 1024 : 0;

        $countPct = $maxImages > 0 ? min(100, (int) round(($usedCount / $maxImages) * 100)) : 0;
        $storagePct = $maxBytes > 0 ? min(100, (int) round(($usedBytes / $maxBytes) * 100)) : 0;

        return [
            'used_count' => $usedCount,
            'used_bytes' => $usedBytes,
            'used_mb' => round($usedBytes / 1048576, 2),
            'max_images' => $maxImages,
            'max_bytes' => $maxBytes,
            'max_mb' => $settings['max_storage_mb'],
            'count_pct' => $countPct,
            'storage_pct' => $storagePct,
        ];
    }

    /**
     * Legacy helper returning all images for a user ordered newest first.
     */
    public function getUserImages(?int $userId = null): array
    {
        $uid = $userId ?? $this->userId;
        $rows = $this->db->run(
            'SELECT i.*, a.name AS album_name, a.slug AS album_slug
             FROM images i
             LEFT JOIN gallery_albums a ON a.id = i.album_id
             WHERE i.user_id = ?
             ORDER BY i.created_at DESC, i.id DESC',
            [$uid],
            'ALL'
        );

        return array_map([$this, 'formatImageRow'], \is_array($rows) ? $rows : []);
    }

    /**
     * Paginated, searchable, filterable gallery listing for a user.
     */
    public function listUserImages(array $filters = [], ?int $userId = null): array
    {
        $uid = $userId ?? $this->userId;
        $search = trim((string) ($filters['q'] ?? ''));
        $albumId = isset($filters['album_id']) && $filters['album_id'] !== '' ? (int) $filters['album_id'] : null;
        $format = strtolower(trim((string) ($filters['format'] ?? '')));
        $sort = strtolower(trim((string) ($filters['sort'] ?? 'newest')));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(60, (int) ($filters['per_page'] ?? 24)));

        $where = ['i.user_id = ?'];
        $params = [$uid];

        if ($search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $where[] = '(i.custom_title LIKE ? OR i.custom_caption LIKE ? OR i.original_name LIKE ? OR i.filename LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }

        if ($albumId !== null) {
            if ($albumId === 0) {
                $where[] = 'i.album_id IS NULL';
            } else {
                $where[] = 'i.album_id = ?';
                $params[] = $albumId;
            }
        }

        if ($format !== '' && in_array($format, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'], true)) {
            if ($format === 'jpg' || $format === 'jpeg') {
                $where[] = "(i.format IN ('jpg', 'jpeg') OR i.path LIKE '%.jpg' OR i.path LIKE '%.jpeg')";
            } else {
                $where[] = '(i.format = ? OR i.path LIKE ?)';
                $params[] = $format;
                $params[] = '%.' . $format;
            }
        }

        $orderBy = match ($sort) {
            'oldest' => 'i.created_at ASC, i.id ASC',
            'title' => 'COALESCE(NULLIF(i.custom_title, ""), i.original_name, i.filename) ASC, i.id DESC',
            'largest' => 'i.file_size DESC, i.id DESC',
            default => 'i.created_at DESC, i.id DESC',
        };

        $whereSql = implode(' AND ', $where);
        $total = (int) $this->db->run("SELECT COUNT(*) FROM images i WHERE {$whereSql}", $params, 'COUNT');
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $offset = ($page - 1) * $perPage;

        $sql = "SELECT i.*, a.name AS album_name, a.slug AS album_slug
                FROM images i
                LEFT JOIN gallery_albums a ON a.id = i.album_id
                WHERE {$whereSql}
                ORDER BY {$orderBy}
                LIMIT {$perPage} OFFSET {$offset}";

        $rows = $this->db->run($sql, $params, 'ALL');

        return [
            'items' => array_map([$this, 'formatImageRow'], \is_array($rows) ? $rows : []),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => $pages,
        ];
    }

    public function getImagesByFilenames(array $filenames): array
    {
        if ($filenames === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($filenames), '?'));
        $rows = $this->db->run(
            "SELECT id, filename, custom_title, custom_caption, is_spoiler, width, height FROM images WHERE filename IN ($placeholders)",
            array_values($filenames),
            'ALL'
        );

        $map = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            $map[$row['filename']] = $row;
        }
        return $map;
    }

    /**
     * Upload a single image (UploadedFile or $_FILES array) with quota enforcement, format allowlist,
     * SHA-256 deduplication, optional max-dimension downscale, and optional WebP conversion.
     *
     * @param array<string, mixed> $options {title?: string, caption?: string, album_id?: int|null, is_spoiler?: bool}
     */
    public function uploadImage(mixed $file, array $options = []): array
    {
        if ($this->readonly) {
            return ['success' => false, 'message' => self::t('readonly'), 'duplicate' => false, 'image' => null];
        }

        if ($file instanceof UploadedFile) {
            $tmpPath = $file->getPathname();
            $error = $file->getError();
            $size = (int) $file->getSize();
            $clientName = $file->getClientOriginalName();
            $isValid = $file->isValid() && $tmpPath !== '' && is_file($tmpPath);
        } elseif (\is_array($file)) {
            $tmpPath = (string) ($file['tmp_name'] ?? '');
            $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            $size = (int) ($file['size'] ?? 0);
            $clientName = (string) ($file['name'] ?? '');
            $isValid = $tmpPath !== '' && is_uploaded_file($tmpPath);
        } else {
            return ['success' => false, 'message' => self::t('no.image.selected'), 'duplicate' => false, 'image' => null];
        }

        if (!$isValid || $error !== UPLOAD_ERR_OK) {
            return ['success' => false, 'message' => self::t('no.image.selected'), 'duplicate' => false, 'image' => null];
        }

        $settings = $this->settings();
        if ($size > $this->maxSize) {
            return [
                'success' => false,
                'message' => self::t('image.too.large', ['%size%' => $settings['max_file_mb']]),
                'duplicate' => false,
                'image' => null,
            ];
        }

        $quota = $this->getUserQuota($this->userId);
        if ($quota['max_images'] > 0 && $quota['used_count'] >= $quota['max_images']) {
            return [
                'success' => false,
                'message' => sprintf('Image quota reached (%d / %d images). Delete unused images to upload more.', $quota['used_count'], $quota['max_images']),
                'duplicate' => false,
                'image' => null,
            ];
        }

        if ($quota['max_bytes'] > 0 && ($quota['used_bytes'] + $size) > $quota['max_bytes']) {
            return [
                'success' => false,
                'message' => sprintf('Storage quota exceeded (%.1f / %d MB).', $quota['used_mb'], $quota['max_mb']),
                'duplicate' => false,
                'image' => null,
            ];
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($tmpPath);
        if (!\is_string($mimeType) || !in_array($mimeType, $this->allowedTypes, true)) {
            return ['success' => false, 'message' => self::t('image.invalid.format'), 'duplicate' => false, 'image' => null];
        }

        $ext = self::MIME_TO_EXT[$mimeType] ?? '';
        if ($ext === '' || !$this->isFormatAllowed($ext, $settings['allowed_formats'])) {
            return [
                'success' => false,
                'message' => sprintf('Image format "%s" is disabled by site settings.', strtoupper($ext ?: 'unknown')),
                'duplicate' => false,
                'image' => null,
            ];
        }

        if (@getimagesize($tmpPath) === false) {
            return ['success' => false, 'message' => self::t('image.invalid.format'), 'duplicate' => false, 'image' => null];
        }

        // S5: Scan for embedded PHP tags (animated GIF defense) & optional ClamAV
        $scan = \JH\Security\UploadScanner::scanFile($tmpPath, true);
        if (!$scan['safe']) {
            return ['success' => false, 'message' => (string) ($scan['reason'] ?? 'Upload rejected by security scanner.'), 'duplicate' => false, 'image' => null];
        }

        $sourceSha256 = hash_file('sha256', $tmpPath) ?: null;
        if ($sourceSha256 !== null) {
            $existing = $this->db->run(
                'SELECT i.*, a.name AS album_name, a.slug AS album_slug
                 FROM images i
                 LEFT JOIN gallery_albums a ON a.id = i.album_id
                 WHERE i.user_id = ? AND i.sha256 = ?
                 LIMIT 1',
                [$this->userId, $sourceSha256],
                'FETCH'
            );
            if (\is_array($existing)) {
                return [
                    'success' => true,
                    'duplicate' => true,
                    'message' => 'Duplicate image detected — reused existing upload.',
                    'image' => $this->formatImageRow($existing),
                ];
            }
        }

        $targetExt = $ext;
        if ($settings['auto_webp'] && !in_array($ext, ['gif', 'webp', 'avif'], true)) {
            $targetExt = 'webp';
        }

        $albumId = isset($options['album_id']) && (int) $options['album_id'] > 0
            ? $this->validateUserAlbumId((int) $options['album_id'], $this->userId)
            : null;
        $isSpoiler = !empty($options['is_spoiler']) ? 1 : 0;

        $filename = Uuid::v7()->toRfc4122();
        $relPath = $this->imageFold . '/' . $filename . '.' . $targetExt;
        $relThumbPath = $this->tmbFold . '/' . $filename . '.' . $targetExt;

        $destDir = $this->importFolder . $this->imageFold;
        $thumbDir = $this->importFolder . $this->tmbFold;
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0755, true);
        }
        if (!is_dir($thumbDir)) {
            @mkdir($thumbDir, 0755, true);
        }

        $destPath = $this->importFolder . $relPath;
        $thumbPath = $this->importFolder . $relThumbPath;

        $processed = $this->sanitizeUploadedImage($tmpPath, $destPath, $ext, $targetExt, $settings['max_dimension']);
        if (!$processed['ok']) {
            return ['success' => false, 'message' => self::t('image.process.error'), 'duplicate' => false, 'image' => null];
        }

        $this->createThumbnail($destPath, $thumbPath, $targetExt);

        $originalName = $this->cleanFilename($clientName !== '' ? $clientName : ($filename . '.' . $targetExt));
        $customTitle = trim((string) ($options['title'] ?? ''));
        $customCaption = trim((string) ($options['caption'] ?? ''));
        $fileSize = (int) (@filesize($destPath) ?: $size);
        $width = (int) $processed['width'];
        $height = (int) $processed['height'];

        $newId = $this->db->run(
            'INSERT INTO images (user_id, album_id, filename, original_name, path, thumb_path, file_size, width, height, format, sha256, custom_title, custom_caption, is_spoiler)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $this->userId,
                $albumId,
                $filename,
                $originalName,
                $relPath,
                $relThumbPath,
                $fileSize,
                $width,
                $height,
                $targetExt,
                $sourceSha256,
                $customTitle !== '' ? mb_substr($customTitle, 0, 255) : null,
                $customCaption !== '' ? mb_substr($customCaption, 0, 2000) : null,
                $isSpoiler,
            ],
            'ID'
        );

        if (!$newId) {
            $this->unlinkPaths($relPath, $relThumbPath);
            return ['success' => false, 'message' => self::t('image.add.failed'), 'duplicate' => false, 'image' => null];
        }

        $row = $this->db->run(
            'SELECT i.*, a.name AS album_name, a.slug AS album_slug
             FROM images i
             LEFT JOIN gallery_albums a ON a.id = i.album_id
             WHERE i.id = ?',
            [(int) $newId],
            'FETCH'
        );

        return [
            'success' => true,
            'duplicate' => false,
            'message' => self::t('image.add.success'),
            'image' => \is_array($row) ? $this->formatImageRow($row) : null,
        ];
    }

    public function updateMetadata(
        int $id,
        string $title,
        string $caption,
        ?int $albumId = null,
        ?bool $isSpoiler = null
    ): array
    {
        if ($this->readonly) {
            return ['success' => false, 'message' => self::t('readonly')];
        }

        $exists = $this->db->run('SELECT id FROM images WHERE id = ? AND user_id = ?', [$id, $this->userId], 'FETCH');
        if (!\is_array($exists)) {
            return ['success' => false, 'message' => self::t('image.unauthorized')];
        }

        $title = mb_substr(trim($title), 0, 255);
        $caption = mb_substr(trim($caption), 0, 2000);

        $sets = ['custom_title = ?', 'custom_caption = ?'];
        $params = [$title !== '' ? $title : null, $caption !== '' ? $caption : null];

        if ($albumId !== null) {
            $validAlbum = $albumId > 0 ? $this->validateUserAlbumId($albumId, $this->userId) : null;
            $sets[] = 'album_id = ?';
            $params[] = $validAlbum;
        }
        if ($isSpoiler !== null) {
            $sets[] = 'is_spoiler = ?';
            $params[] = $isSpoiler ? 1 : 0;
        }

        $params[] = $id;
        $params[] = $this->userId;

        $this->db->run(
            'UPDATE images SET ' . implode(', ', $sets) . ' WHERE id = ? AND user_id = ?',
            $params,
            'EXEC'
        );

        return ['success' => true, 'message' => self::t('image.updated')];
    }

    /**
     * In-place image transform: rotate_cw, rotate_ccw, crop_square, resize.
     */
    public function transformImage(
        int $imageId,
        string $operation,
        ?int $maxWidth = null,
        ?int $maxHeight = null
    ): array
    {
        if ($this->readonly) {
            return ['success' => false, 'message' => self::t('readonly')];
        }

        $row = $this->db->run('SELECT * FROM images WHERE id = ? AND user_id = ?', [$imageId, $this->userId], 'FETCH');
        if (!\is_array($row)) {
            return ['success' => false, 'message' => self::t('image.unauthorized')];
        }

        $relPath = ltrim(str_replace('\\', '/', (string) $row['path']), '/');
        $relThumb = ltrim(str_replace('\\', '/', (string) $row['thumb_path']), '/');
        $filePath = $this->importFolder . $relPath;
        $thumbPath = $this->importFolder . $relThumb;
        $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));

        if (!is_file($filePath)) {
            return ['success' => false, 'message' => 'Image file missing on disk.'];
        }

        try {
            $image = $this->imageManager()->decodePath($filePath);
            $w = $image->width();
            $h = $image->height();

            switch ($operation) {
                case 'rotate_cw':
                    $image->rotate(-90);
                    break;
                case 'rotate_ccw':
                    $image->rotate(90);
                    break;
                case 'crop_square':
                    $side = min($w, $h);
                    $offsetX = (int) floor(($w - $side) / 2);
                    $offsetY = (int) floor(($h - $side) / 2);
                    $image->crop($side, $side, $offsetX, $offsetY);
                    break;
                case 'resize':
                    $targetW = max(16, min(4096, (int) ($maxWidth ?? $w)));
                    $targetH = max(16, min(4096, (int) ($maxHeight ?? $h)));
                    $image->scaleDown($targetW, $targetH);
                    break;
                default:
                    return ['success' => false, 'message' => 'Unsupported transform operation.'];
            }

            $image->encode($this->encoderForExtension($ext))->save($filePath);
            $this->optimizeImageFile($filePath);
            $this->createThumbnail($filePath, $thumbPath, $ext);

            $newW = $image->width();
            $newH = $image->height();
            $newSize = (int) (@filesize($filePath) ?: $row['file_size']);
            $newHash = hash_file('sha256', $filePath) ?: $row['sha256'];

            $this->db->run(
                'UPDATE images SET width = ?, height = ?, file_size = ?, sha256 = ? WHERE id = ? AND user_id = ?',
                [$newW, $newH, $newSize, $newHash, $imageId, $this->userId],
                'EXEC'
            );

            self::invalidateImageCache((string) $row['filename']);

            $updated = $this->db->run(
                'SELECT i.*, a.name AS album_name, a.slug AS album_slug
                 FROM images i
                 LEFT JOIN gallery_albums a ON a.id = i.album_id
                 WHERE i.id = ?',
                [$imageId],
                'FETCH'
            );

            return [
                'success' => true,
                'message' => 'Image updated.',
                'image' => \is_array($updated) ? $this->formatImageRow($updated) : null,
            ];
        } catch (\Throwable) {
            return ['success' => false, 'message' => 'Image transform failed.'];
        }
    }

    /**
     * Set one of the user's gallery images as their profile avatar.
     */
    public function setAsAvatar(int $imageId): array
    {
        if ($this->readonly) {
            return ['success' => false, 'message' => self::t('readonly')];
        }

        $row = $this->db->run('SELECT id, filename FROM images WHERE id = ? AND user_id = ?', [$imageId, $this->userId], 'FETCH');
        if (!\is_array($row)) {
            return ['success' => false, 'message' => self::t('image.unauthorized')];
        }

        $avatarUrl = '/image/' . $row['filename'] . '/thumb/';
        $this->db->run('UPDATE images SET avatar = 0 WHERE user_id = ?', [$this->userId], 'EXEC');
        $this->db->run('UPDATE images SET avatar = 1 WHERE id = ? AND user_id = ?', [$imageId, $this->userId], 'EXEC');
        $this->db->run('UPDATE users SET avatar = ? WHERE id = ?', [$avatarUrl, $this->userId], 'EXEC');

        try {
            \JH\User\User::invalidateCache($this->userId);
        } catch (\Throwable) {
        }

        $curuser = Http::getSession('CURUSER');
        if (\is_array($curuser) && (int) ($curuser['id'] ?? 0) === $this->userId) {
            $curuser['avatar'] = $avatarUrl;
            Http::setSession('CURUSER', $curuser);
        }

        return ['success' => true, 'message' => 'Avatar updated.', 'avatar_url' => $avatarUrl];
    }

    /**
     * Delete an owned image (preserving avatar lock & transaction order).
     */
    public function deleteImage(int $id): array
    {
        if ($this->readonly) {
            return ['success' => false, 'message' => self::t('readonly')];
        }

        $this->db->begin();
        $user = $this->db->run('SELECT avatar FROM users WHERE id = ? FOR UPDATE', [$this->userId], 'FETCH');
        $image = $this->db->run('SELECT * FROM images WHERE id = ? AND user_id = ? FOR UPDATE', [$id, $this->userId], 'FETCH');

        if (!\is_array($image)) {
            $this->db->rollBack();
            return ['success' => false, 'message' => self::t('image.delete.failed')];
        }

        if (\is_array($user) && (string) ($user['avatar'] ?? '') === '/image/' . $image['filename'] . '/thumb/') {
            $this->db->rollBack();
            return ['success' => false, 'message' => self::t('image.avatar.in.use')];
        }

        $deleted = $this->db->run('DELETE FROM images WHERE id = ? AND user_id = ?', [$id, $this->userId], 'STATUS');
        if (!$deleted) {
            $this->db->rollBack();
            return ['success' => false, 'message' => self::t('image.delete.failed')];
        }

        $this->db->commit();
        self::invalidateImageCache((string) ($image['filename'] ?? ''));
        $this->unlinkPaths((string) ($image['path'] ?? ''), (string) ($image['thumb_path'] ?? ''));

        return ['success' => true, 'message' => self::t('image.deleted')];
    }

    public static function invalidateImageCache(string $filename): void
    {
        $clean = basename(trim($filename));
        if ($clean === '') {
            return;
        }
        try {
            \JH\Init\Init::cache()->delete('img_meta_' . hash('xxh3', $clean));
        } catch (\Throwable) {
        }
    }

    public function bulkDelete(array $ids): int
    {
        if ($this->readonly) {
            return 0;
        }
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
        if ($cleanIds === []) {
            return 0;
        }

        $deleted = 0;
        foreach ($cleanIds as $id) {
            $res = $this->deleteImage($id);
            if (!empty($res['success'])) {
                $deleted++;
            }
        }
        return $deleted;
    }

    public function bulkMoveToAlbum(array $ids, ?int $albumId): int
    {
        if ($this->readonly) {
            return 0;
        }
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
        if ($cleanIds === []) {
            return 0;
        }

        $validAlbum = ($albumId !== null && $albumId > 0) ? $this->validateUserAlbumId($albumId, $this->userId) : null;
        $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $params = array_merge([$validAlbum], $cleanIds, [$this->userId]);

        $stmt = $this->db->run(
            "UPDATE images SET album_id = ? WHERE id IN ({$placeholders}) AND user_id = ?",
            $params
        );
        return $stmt instanceof \PDOStatement ? $stmt->rowCount() : 0;
    }

    public function getUserAlbums(?int $userId = null): array
    {
        $uid = $userId ?? $this->userId;
        $rows = $this->db->run(
            'SELECT a.*, COUNT(i.id) AS image_count
             FROM gallery_albums a
             LEFT JOIN images i ON i.album_id = a.id
             WHERE a.user_id = ?
             GROUP BY a.id
             ORDER BY a.created_at DESC, a.id DESC',
            [$uid],
            'ALL'
        );
        return \is_array($rows) ? $rows : [];
    }

    public function createAlbum(string $name, string $description = '', string $visibility = 'private'): array
    {
        if ($this->readonly) {
            return ['success' => false, 'message' => self::t('readonly'), 'album' => null];
        }
        $name = mb_substr(trim($name), 0, 120);
        if ($name === '') {
            return ['success' => false, 'message' => 'Album name is required.', 'album' => null];
        }

        $description = mb_substr(trim($description), 0, 500);
        $visibility = in_array($visibility, ['private', 'unlisted', 'public'], true) ? $visibility : 'private';
        $slug = $this->generateUniqueAlbumSlug($name);

        $id = (int) $this->db->run(
            'INSERT INTO gallery_albums (user_id, slug, name, description, visibility) VALUES (?, ?, ?, ?, ?)',
            [$this->userId, $slug, $name, $description !== '' ? $description : null, $visibility],
            'ID'
        );

        $album = $id > 0 ? $this->db->run('SELECT * FROM gallery_albums WHERE id = ?', [$id], 'FETCH') : null;

        return ['success' => true, 'message' => 'Album created.', 'album' => \is_array($album) ? $album : null];
    }

    public function updateAlbum(int $albumId, string $name, string $description = '', string $visibility = 'private'): bool
    {
        if ($this->readonly) {
            return false;
        }
        $name = mb_substr(trim($name), 0, 120);
        if ($name === '') {
            return false;
        }
        $description = mb_substr(trim($description), 0, 500);
        $visibility = in_array($visibility, ['private', 'unlisted', 'public'], true) ? $visibility : 'private';

        return (bool) $this->db->run(
            'UPDATE gallery_albums SET name = ?, description = ?, visibility = ? WHERE id = ? AND user_id = ?',
            [$name, $description !== '' ? $description : null, $visibility, $albumId, $this->userId],
            'EXEC'
        );
    }

    public function deleteAlbum(int $albumId): bool
    {
        if ($this->readonly) {
            return false;
        }
        return (bool) $this->db->run(
            'DELETE FROM gallery_albums WHERE id = ? AND user_id = ?',
            [$albumId, $this->userId],
            'STATUS'
        );
    }

    public function getPublicAlbum(string $slug, ?int $viewerId = null): ?array
    {
        $album = $this->db->run(
            'SELECT a.*, u.username
             FROM gallery_albums a
             LEFT JOIN users u ON u.id = a.user_id
             WHERE a.slug = ?
             LIMIT 1',
            [$slug],
            'FETCH'
        );

        if (!\is_array($album)) {
            return null;
        }

        $isOwner = $viewerId !== null && (int) $album['user_id'] === $viewerId;
        if ($album['visibility'] === 'private' && !$isOwner) {
            return null;
        }

        $rows = $this->db->run(
            'SELECT * FROM images WHERE album_id = ? ORDER BY created_at DESC, id DESC',
            [(int) $album['id']],
            'ALL'
        );

        $album['images'] = array_map([$this, 'formatImageRow'], \is_array($rows) ? $rows : []);
        return $album;
    }

    public function setSpoilerFlag(int $imageId, bool $isSpoiler): bool
    {
        return (bool) $this->db->run('UPDATE images SET is_spoiler = ? WHERE id = ?', [$isSpoiler ? 1 : 0, $imageId], 'EXEC');
    }

    /**
     * Find IDs of uploaded images not referenced in torrents, forum posts, comments, blogs, news, or user avatars/signatures.
     *
     * @return array<int, int>
     */
    public function findUnusedImageIds(int $limit = 500): array
    {
        $limit = max(1, min(2000, $limit));
        $images = $this->db->run("SELECT id, filename FROM images ORDER BY id DESC LIMIT {$limit}", null, 'ALL');
        if (!\is_array($images) || $images === []) {
            return [];
        }

        $corpusParts = [];
        $queries = [
            'SELECT descr AS txt FROM torrents WHERE descr IS NOT NULL AND descr LIKE "%[image=%"',
            'SELECT body AS txt FROM forum_posts WHERE body IS NOT NULL AND body LIKE "%[image=%"',
            'SELECT text AS txt FROM comments WHERE text IS NOT NULL AND text LIKE "%[image=%"',
            'SELECT body AS txt FROM blogs WHERE body IS NOT NULL AND body LIKE "%[image=%"',
            'SELECT body AS txt FROM news WHERE body IS NOT NULL AND body LIKE "%[image=%"',
            'SELECT signature AS txt FROM users WHERE signature IS NOT NULL AND signature LIKE "%[image=%"',
            'SELECT avatar AS txt FROM users WHERE avatar IS NOT NULL AND avatar LIKE "%/image/%"',
        ];

        foreach ($queries as $sql) {
            try {
                $rows = $this->db->run($sql, null, 'ALL');
                foreach (\is_array($rows) ? $rows : [] as $r) {
                    if (!empty($r['txt'])) {
                        $corpusParts[] = (string) $r['txt'];
                    }
                }
            } catch (\Throwable) {
                // Ignore if an optional module table does not exist.
            }
        }

        $corpus = implode("\n", $corpusParts);
        $unused = [];
        foreach ($images as $img) {
            $fname = (string) $img['filename'];
            if ($fname !== '' && !str_contains($corpus, $fname)) {
                $unused[] = (int) $img['id'];
            }
        }

        return $unused;
    }

    /**
     * Replace [image=filename] and [image=filename|spoiler|nsfw] shortcodes with gallery figure HTML.
     */
    public function parseShortcodes(string $text): string
    {
        if (!str_contains($text, '[image=')) {
            return $text;
        }

        $pattern = '/\[image=([a-zA-Z0-9\-\._]+)((?:\|[a-zA-Z0-9_\-]+)*)\]/';
        if (!preg_match_all($pattern, $text, $matches, PREG_SET_ORDER)) {
            return $text;
        }

        $filenames = array_values(array_unique(array_map(static fn ($m) => $m[1], $matches)));
        $metadataMap = $this->getImagesByFilenames($filenames);

        return (string) preg_replace_callback($pattern, function ($match) use ($metadataMap) {
            $filename = $match[1];
            $flagsRaw = strtolower($match[2]);
            $hasSpoilerFlag = str_contains($flagsRaw, '|spoiler') || str_contains($flagsRaw, '|nsfw');

            $meta = $metadataMap[$filename] ?? null;
            $isSpoiler = $hasSpoilerFlag || (!empty($meta['is_spoiler']));

            $eFilename = htmlspecialchars($filename, ENT_QUOTES, 'UTF-8');
            $url = '/image/' . $eFilename . '/full/';
            $thumbUrl = '/image/' . $eFilename . '/thumb/';

            $title = $meta && !empty($meta['custom_title']) ? htmlspecialchars((string) $meta['custom_title'], ENT_QUOTES, 'UTF-8') : '';
            $caption = $meta && !empty($meta['custom_caption']) ? htmlspecialchars((string) $meta['custom_caption'], ENT_QUOTES, 'UTF-8') : '';
            $widthAttr = '';
            $heightAttr = '';
            if ($meta && !empty($meta['width']) && !empty($meta['height'])) {
                $fullW = (int) $meta['width'];
                $fullH = (int) $meta['height'];
                $scale = min(1.0, 250 / max($fullW, $fullH));
                $widthAttr = ' width="' . (int) round($fullW * $scale) . '"';
                $heightAttr = ' height="' . (int) round($fullH * $scale) . '"';
            }

            $wrapperClass = 'position-relative overflow-hidden rounded' . ($isSpoiler ? ' jh-img-spoiler' : '');
            $spoilerBtn = $isSpoiler
                ? '<button type="button" class="btn btn-sm btn-dark jh-spoiler-reveal" data-action="gallery-spoiler-toggle"><i class="bi bi-eye me-1" aria-hidden="true"></i>Spoiler / NSFW — Click to Reveal</button>'
                : '';

            $reportBtn = ($meta && !empty($meta['id']))
                ? '<button type="button" class="btn-outline theme-secondary btn-sm py-0 px-1 float-end" data-action="rep-item" data-item-id="' . (int) $meta['id'] . '" data-item-type="images" title="Report image" aria-label="Report image"><i class="bi bi-flag" aria-hidden="true"></i></button>'
                : '';
            $figcaption = '<figcaption class="figure-caption mt-2 text-start clearfix">'
                . $reportBtn
                . ($title !== '' ? '<strong class="d-block">' . $title . '</strong>' : '')
                . ($caption !== '' ? '<span class="small">' . $caption . '</span>' : '')
                . '</figcaption>';

            return '<figure class="figure d-inline-block my-2 p-2 bg-1 border rounded shadow-sm gallery-shortcode-figure">'
                . '<div class="' . $wrapperClass . '">'
                . '<a href="' . $url . '" class="glightbox" data-type="image" data-gallery="post-images" data-title="' . $title . '" data-description="' . $caption . '">'
                . '<img src="' . $thumbUrl . '" alt="' . ($title !== '' ? $title : $eFilename) . '" loading="lazy" class="figure-img img-fluid rounded mb-0"' . $widthAttr . $heightAttr . '>'
                . '</a>'
                . $spoilerBtn
                . '</div>'
                . $figcaption
                . '</figure>';
        }, $text);
    }

    private function formatImageRow(array $row): array
    {
        $filename = (string) ($row['filename'] ?? '');
        $ext = strtolower(pathinfo((string) ($row['path'] ?? ''), PATHINFO_EXTENSION));
        $format = !empty($row['format']) ? strtolower((string) $row['format']) : $ext;
        $bytes = (int) ($row['file_size'] ?? 0);

        return [
            'id' => (int) ($row['id'] ?? 0),
            'user_id' => (int) ($row['user_id'] ?? 0),
            'album_id' => isset($row['album_id']) ? (int) $row['album_id'] : null,
            'album_name' => (string) ($row['album_name'] ?? ''),
            'album_slug' => (string) ($row['album_slug'] ?? ''),
            'filename' => $filename,
            'original_name' => (string) ($row['original_name'] ?? ''),
            'url' => '/image/' . $filename . '/full/',
            'thumb_url' => '/image/' . $filename . '/thumb/',
            'title' => (string) ($row['custom_title'] ?? ''),
            'caption' => (string) ($row['custom_caption'] ?? ''),
            'raw_title' => (string) ($row['custom_title'] ?? ''),
            'raw_caption' => (string) ($row['custom_caption'] ?? ''),
            'file_size' => $bytes,
            'file_size_label' => $bytes > 0 ? $this->formatBytes($bytes) : '',
            'width' => (int) ($row['width'] ?? 0),
            'height' => (int) ($row['height'] ?? 0),
            'format' => strtoupper($format),
            'is_spoiler' => !empty($row['is_spoiler']),
            'avatar' => !empty($row['avatar']),
            'created_at' => (string) ($row['created_at'] ?? ''),
        ];
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }

    private function isFormatAllowed(string $ext, array $allowedFormats): bool
    {
        $ext = strtolower($ext);
        if (in_array($ext, $allowedFormats, true)) {
            return true;
        }
        if ($ext === 'jpg' && in_array('jpeg', $allowedFormats, true)) {
            return true;
        }
        return $ext === 'jpeg' && in_array('jpg', $allowedFormats, true);
    }

    private function validateUserAlbumId(int $albumId, int $userId): ?int
    {
        $found = $this->db->run('SELECT id FROM gallery_albums WHERE id = ? AND user_id = ?', [$albumId, $userId], 'COUNT');
        return $found ? (int) $found : null;
    }

    private function generateUniqueAlbumSlug(string $name): string
    {
        $base = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
        $base = trim($base, '-');
        if ($base === '') {
            $base = 'album';
        }
        $base = substr($base, 0, 60);
        return $base . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
    }

    private function unlinkPaths(string $relPath, string $relThumbPath): void
    {
        foreach ([$relPath, $relThumbPath] as $rel) {
            $clean = ltrim(str_replace('\\', '/', $rel), '/');
            if ($clean === '' || str_contains($clean, '..')) {
                continue;
            }
            $full = $this->importFolder . $clean;
            @unlink($full);
            if ($rel === $relThumbPath) {
                $avif = preg_replace('/\.[^.]+$/', '.avif', $full);
                if (\is_string($avif) && $avif !== $full) {
                    @unlink($avif);
                }
            }
        }
    }

    private function imageManager(): ImageManager
    {
        return ImageManager::usingDriver(GdDriver::class);
    }

    private function encoderForExtension(string $ext): EncoderInterface
    {
        return match (strtolower($ext)) {
            'jpg', 'jpeg' => new JpegEncoder(quality: 90),
            'png' => new PngEncoder(),
            'gif' => new GifEncoder(),
            'webp' => new WebpEncoder(quality: 90),
            'avif' => new AvifEncoder(quality: 80),
            default => new JpegEncoder(quality: 90),
        };
    }

    /**
     * Re-encode via GD (strips EXIF/payloads) and optionally scale down oversized dimensions.
     *
     * @return array{ok:bool,width:int,height:int}
     */
    private function sanitizeUploadedImage(
        string $tmpPath,
        string $destPath,
        string $sourceExt,
        string $targetExt,
        int $maxDimension = 0
    ): array
    {
        $isAnimated = false;
        if ($sourceExt === 'gif') {
            $raw = @file_get_contents($tmpPath);
            $isAnimated = $raw !== false && preg_match_all('#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $raw) > 1;
        }

        if ($isAnimated && $sourceExt === $targetExt) {
            if (@move_uploaded_file($tmpPath, $destPath) || @copy($tmpPath, $destPath)) {
                $info = @getimagesize($destPath);
                return [
                    'ok' => true,
                    'width' => (int) ($info[0] ?? 0),
                    'height' => (int) ($info[1] ?? 0),
                ];
            }
            return ['ok' => false, 'width' => 0, 'height' => 0];
        }

        try {
            /** @var ImageInterface $image */
            $image = $this->imageManager()->decodePath($tmpPath);
            if ($maxDimension > 0 && ($image->width() > $maxDimension || $image->height() > $maxDimension)) {
                $image->scaleDown($maxDimension, $maxDimension);
            }
            $image->encode($this->encoderForExtension($targetExt))->save($destPath);
            $this->optimizeImageFile($destPath);

            return [
                'ok' => true,
                'width' => $image->width(),
                'height' => $image->height(),
            ];
        } catch (\Throwable) {
            return ['ok' => false, 'width' => 0, 'height' => 0];
        }
    }

    private function createThumbnail(string $sourcePath, string $destPath, string $ext): bool
    {
        try {
            $image = $this->imageManager()->decodePath($sourcePath);
            $image->scaleDown(250, 250);
            $image->encode($this->encoderForExtension($ext))->save($destPath);
            $this->optimizeImageFile($destPath);

            if (function_exists('imageavif') && $ext !== 'avif') {
                $avifPath = preg_replace('/\.[^.]+$/', '.avif', $destPath);
                if (\is_string($avifPath) && $avifPath !== $destPath) {
                    $image->encode(new AvifEncoder(quality: 80))->save($avifPath);
                    $this->optimizeImageFile($avifPath);
                }
            }
            return true;
        } catch (\Throwable) {
            return @copy($sourcePath, $destPath);
        }
    }

    /** Losslessly optimizes saved image files when OS binaries (jpegoptim/optipng/cwebp/etc.) exist. */
    private function optimizeImageFile(string $path): void
    {
        if ($path === '' || !is_file($path) || !class_exists(\Spatie\ImageOptimizer\OptimizerChainFactory::class)) {
            return;
        }
        try {
            \Spatie\ImageOptimizer\OptimizerChainFactory::create()->optimize($path);
        } catch (\Throwable) {
        }
    }

    private function cleanFilename(string $filename): string
    {
        $filename = preg_replace('/[^a-zA-Z0-9\-\._]/', '', $filename);
        return substr((string) $filename, 0, 100);
    }

    private static function t(string $key, array $params = []): string
    {
        return Language::service()->trans($key, $params, 'gallery');
    }
}
