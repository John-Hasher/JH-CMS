<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Gallery;
use JH\Init\Init;
use JH\Language;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

/**
 * Staff gallery moderation: search images by [image=...] BBCode tag, image URL, numeric ID,
 * filename, title, or uploader username, preview them, and permanently remove abusive uploads.
 */
final class GalleryModerationSection extends Section
{
    private const int PER_PAGE = 24;

    public function key(): string
    {
        return 'gallery-moderation';
    }

    public function title(): string
    {
        return self::t('gallery.mod.title');
    }

    public function permission(): string
    {
        return 'staff.gallery.moderate';
    }

    public function group(): string
    {
        return self::t('group.community');
    }

    public function description(): string
    {
        return self::t('gallery.mod.description');
    }

    public function icon(): string
    {
        return 'bi-images';
    }

    public function order(): int
    {
        return 61;
    }

    public function permissions(): array
    {
        return [$this->permission() => self::t('gallery.mod.permission')];
    }

    public function summary(Context $ctx): ?string
    {
        try {
            $count = (int) $ctx->db->run('SELECT COUNT(*) FROM images', null, 'COUNT');
            return self::t('gallery.mod.summary', ['%count%' => $count]);
        } catch (\Throwable) {
            return null;
        }
    }

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list'     => $this->listing($ctx),
            'delete'         => $ctx->isPost() ? $this->delete($ctx) : Result::notFound(),
            'save-settings'  => $ctx->isPost() ? $this->saveSettings($ctx) : Result::notFound(),
            'toggle-spoiler' => $ctx->isPost() ? $this->toggleSpoiler($ctx) : Result::notFound(),
            'delete-unused'  => $ctx->isPost() ? $this->deleteUnused($ctx) : Result::notFound(),
            default          => Result::notFound(),
        };
    }

    /**
     * Parses moderator search input into structured lookup tokens:
     *  - "[image=abc123]"       -> filename "abc123"
     *  - "/image/abc123/full/"  -> filename "abc123"
     *  - "#42" or "42"          -> id 42 (plus text fallback)
     *  - plain text             -> filename / title / username match
     *
     * @return array{id:?int,exactFilename:?string,text:string}
     */
    public static function parseQuery(string $raw): array
    {
        $q = trim($raw);
        if ($q === '') {
            return ['id' => null, 'exactFilename' => null, 'text' => ''];
        }

        if (preg_match('/\[image=([A-Za-z0-9\-_]+)(?:\|[A-Za-z0-9_\-]+)*\]/i', $q, $m)) {
            return ['id' => null, 'exactFilename' => $m[1], 'text' => $m[1]];
        }

        if (preg_match('~(?:^|/)image/([A-Za-z0-9\-_%]+)(?:/|$)~i', $q, $m)) {
            $fn = rawurldecode($m[1]);
            return ['id' => null, 'exactFilename' => $fn, 'text' => $fn];
        }

        if (preg_match('/^#?(\d+)$/', $q, $m)) {
            return ['id' => (int) $m[1], 'exactFilename' => null, 'text' => $m[1]];
        }

        return ['id' => null, 'exactFilename' => null, 'text' => $q];
    }

    private function listing(Context $ctx): Result
    {
        $rawQuery = trim((string) ($ctx->query['q'] ?? ''));
        $filter   = (string) ($ctx->query['filter'] ?? 'all');
        if (!\in_array($filter, ['all', 'reported', 'spoiler', 'unused'], true)) {
            $filter = 'all';
        }
        $page     = max(1, (int) ($ctx->query['page'] ?? 1));
        $parsed   = self::parseQuery($rawQuery);

        $whereParts = ['1 = 1'];
        $params = [];

        if ($parsed['exactFilename'] !== null) {
            $whereParts[] = 'i.filename = ?';
            $params[] = $parsed['exactFilename'];
        } elseif ($parsed['id'] !== null) {
            $whereParts[] = '(i.id = ? OR i.filename = ?)';
            $params[] = $parsed['id'];
            $params[] = $parsed['text'];
        } elseif ($parsed['text'] !== '') {
            $like   = '%' . addcslashes($parsed['text'], '%_\\') . '%';
            $whereParts[] = '(i.filename = ? OR i.filename LIKE ? OR i.custom_title LIKE ? OR u.username LIKE ?)';
            array_push($params, $parsed['text'], $like, $like, $like);
        }

        $galleryService = new Gallery(true);
        $unusedCache = Init::cache();
        $unusedIds = $unusedCache->get('gallery_unused_ids_v1');
        if (!\is_array($unusedIds)) {
            $unusedIds = $galleryService->findUnusedImageIds(500);
            try {
                $unusedCache->set('gallery_unused_ids_v1', $unusedIds, 120);
            } catch (\Throwable) {
            }
        }

        if ($filter === 'reported') {
            $whereParts[] = "EXISTS (SELECT 1 FROM reports r WHERE r.type = 'images' AND r.votedfor = i.id AND r.dealtwith = '0')";
        } elseif ($filter === 'spoiler') {
            $whereParts[] = 'i.is_spoiler = 1';
        } elseif ($filter === 'unused') {
            if ($unusedIds === []) {
                $whereParts[] = '1 = 0';
            } else {
                $in = implode(',', array_map('intval', $unusedIds));
                $whereParts[] = "i.id IN ({$in})";
            }
        }

        $where = implode(' AND ', $whereParts);

        $total = (int) $ctx->db->run(
            "SELECT COUNT(*) FROM images i LEFT JOIN users u ON u.id = i.user_id WHERE {$where}",
            $params,
            'COUNT'
        );

        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        $page       = min($page, $totalPages);
        $offset     = ($page - 1) * self::PER_PAGE;

        $rows = $ctx->db->run(
            "SELECT i.id, i.user_id, i.filename, i.path, i.thumb_path, i.custom_title, i.custom_caption,
                    i.is_spoiler, i.width, i.height, i.file_size, i.format, i.created_at,
                    COALESCE(u.username, '') AS username, COALESCE(u.avatar, '') AS user_avatar
               FROM images i
               LEFT JOIN users u ON u.id = i.user_id
              WHERE {$where}
              ORDER BY i.id DESC
              LIMIT " . self::PER_PAGE . ' OFFSET ' . $offset,
            $params,
            'ALL'
        );

        $importDir = $this->importFolder();
        $images    = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            $filename  = (string) $row['filename'];
            $thumbUrl  = '/image/' . rawurlencode($filename) . '/thumb/';
            $fullUrl   = '/image/' . rawurlencode($filename) . '/full/';
            $relPath   = ltrim(str_replace('\\', '/', (string) $row['path']), '/');
            $fileFound = !str_contains($relPath, '..') && is_file($importDir . $relPath);

            $images[] = [
                'id'         => (int) $row['id'],
                'userId'     => (int) $row['user_id'],
                'username'   => (string) $row['username'],
                'filename'   => $filename,
                'bbtag'      => '[image=' . $filename . ']',
                'title'      => trim((string) ($row['custom_title'] ?? '')) ?: $filename,
                'caption'    => trim((string) ($row['custom_caption'] ?? '')),
                'createdAt'  => (string) ($row['created_at'] ?? ''),
                'thumbUrl'   => $thumbUrl,
                'fullUrl'    => $fullUrl,
                'isSpoiler'  => !empty($row['is_spoiler']),
                'width'      => (int) ($row['width'] ?? 0),
                'height'     => (int) ($row['height'] ?? 0),
                'format'     => strtoupper((string) ($row['format'] ?? pathinfo($filename, PATHINFO_EXTENSION))),
                'inAvatar'   => (string) $row['user_avatar'] === '/image/' . $filename . '/' || (string) $row['user_avatar'] === '/image/' . $filename . '/thumb/',
                'fileExists' => $fileFound,
            ];
        }

        $openReportsCount = (int) $ctx->db->run(
            "SELECT COUNT(DISTINCT votedfor) FROM reports WHERE type = 'images' AND dealtwith = '0'",
            null,
            'COUNT'
        );

        return Result::view('sections/gallery-moderation.latte', [
            'q'                => $rawQuery,
            'filter'           => $filter,
            'images'           => $images,
            'total'            => $total,
            'page'             => $page,
            'totalPages'       => $totalPages,
            'settings'         => $galleryService->settings(),
            'openReportsCount' => $openReportsCount,
            'unusedCount'      => count($unusedIds),
        ]);
    }

    private function delete(Context $ctx): Result
    {
        $imageId = $ctx->id ?? (int) ($ctx->post['image_id'] ?? 0);
        $returnQ = trim((string) ($ctx->post['q'] ?? ''));
        $returnUrl = $ctx->baseUrl . ($returnQ !== '' ? '?q=' . rawurlencode($returnQ) : '');

        if ($imageId <= 0) {
            return Result::redirect($returnUrl, self::t('gallery.mod.not.found'), 'warning');
        }

        $image = $ctx->db->run(
            'SELECT i.id, i.user_id, i.filename, i.path, i.thumb_path, COALESCE(u.username, \'\') AS username
               FROM images i
               LEFT JOIN users u ON u.id = i.user_id
              WHERE i.id = ?',
            [$imageId],
            'FETCH'
        );
        if (!\is_array($image)) {
            return Result::redirect($returnUrl, self::t('gallery.mod.not.found'), 'warning');
        }

        $filename  = (string) $image['filename'];
        $avatarUri = '/image/' . $filename . '/thumb/';
        $ownerId   = (int) $image['user_id'];
        $ownerName = (string) $image['username'];

        $ctx->db->begin();
        // Reset avatar on any user currently using this gallery image so no broken/removed avatar remains
        $affectedUsers = $ctx->db->run('SELECT id, username FROM users WHERE avatar = ?', [$avatarUri], 'ALL');
        if (\is_array($affectedUsers) && $affectedUsers !== []) {
            $ctx->db->run("UPDATE users SET avatar = '' WHERE avatar = ?", [$avatarUri]);
        }
        $ctx->db->run('DELETE FROM images WHERE id = ?', [$imageId]);
        $ctx->db->run(
            "UPDATE reports SET dealtwith = '1', reviewby = ?, reviewon = NOW() WHERE type = 'images' AND votedfor = ? AND dealtwith = '0'",
            [(int) ($ctx->user['id'] ?? 0), $imageId]
        );
        $ctx->db->commit();

        // Invalidate cached user rows for anyone whose avatar was cleared
        try {
            foreach (\is_array($affectedUsers) ? $affectedUsers : [] as $u) {
                \JH\User\User::invalidateCache((int) $u['id'], (string) ($u['username'] ?? ''));
            }
        } catch (\Throwable) {
        }

        // Remove original image and thumbnail from disk safely
        Gallery::invalidateImageCache($filename);
        try {
            Init::cache()->delete('gallery_unused_ids_v1');
        } catch (\Throwable) {
        }
        $importDir = $this->importFolder();
        foreach ([(string) $image['path'], (string) $image['thumb_path']] as $rel) {
            $clean = ltrim(str_replace('\\', '/', $rel), '/');
            if ($clean !== '' && !str_contains($clean, '..')) {
                $full = $importDir . $clean;
                if (is_file($full)) {
                    @unlink($full);
                }
            }
        }

        Audit::log($ctx, 'gallery.delete', $this->key(), [
            'image_id' => $imageId,
            'filename' => $filename,
            'owner_id' => $ownerId,
            'owner'    => $ownerName,
        ]);

        return Result::redirect($returnUrl, self::t('gallery.mod.deleted', ['%tag%' => '[image=' . $filename . ']']));
    }

    private function saveSettings(Context $ctx): Result
    {
        $maxFileMb = max(1, min(100, (int) ($ctx->post['image_max_filesize'] ?? 5)));
        $maxImages = max(0, min(10000, (int) ($ctx->post['gallery_max_images_per_user'] ?? 100)));
        $maxStorageMb = max(0, min(50000, (int) ($ctx->post['gallery_max_storage_mb'] ?? 100)));
        $maxDimension = max(0, min(8192, (int) ($ctx->post['gallery_max_dimension'] ?? 2560)));
        $autoWebp = !empty($ctx->post['gallery_auto_webp']) ? '1' : '0';
        $formats = strtolower(trim((string) ($ctx->post['gallery_allowed_formats'] ?? 'jpg,jpeg,png,gif,webp,avif')));
        if ($formats === '') {
            $formats = 'jpg,jpeg,png,gif,webp,avif';
        }

        $actorId = (int) ($ctx->user['id'] ?? 0);
        Config::set($ctx->db, 'image_max_filesize', 'media', $maxFileMb, $actorId);
        Config::set($ctx->db, 'gallery_max_images_per_user', 'media', $maxImages, $actorId);
        Config::set($ctx->db, 'gallery_max_storage_mb', 'media', $maxStorageMb, $actorId);
        Config::set($ctx->db, 'gallery_max_dimension', 'media', $maxDimension, $actorId);
        Config::set($ctx->db, 'gallery_auto_webp', 'media', $autoWebp === '1', $actorId);
        Config::set($ctx->db, 'gallery_allowed_formats', 'media', $formats, $actorId);

        Audit::log($ctx, 'gallery.settings', $this->key(), [
            'max_file_mb' => $maxFileMb,
            'max_images'  => $maxImages,
            'max_mb'      => $maxStorageMb,
        ]);

        return Result::redirect($ctx->baseUrl, 'Gallery settings & quotas updated.');
    }

    private function toggleSpoiler(Context $ctx): Result
    {
        $imageId = (int) ($ctx->post['image_id'] ?? 0);
        $next = !empty($ctx->post['is_spoiler']);
        if ($imageId > 0) {
            (new Gallery(true))->setSpoilerFlag($imageId, $next);
            Audit::log($ctx, 'gallery.spoiler', $this->key(), ['image_id' => $imageId, 'is_spoiler' => $next]);
        }
        return Result::redirect($ctx->baseUrl, $next ? 'Marked image as Spoiler/NSFW.' : 'Removed Spoiler/NSFW flag.');
    }

    private function deleteUnused(Context $ctx): Result
    {
        $gallery = new Gallery(true);
        $ids = $gallery->findUnusedImageIds(200);
        $deleted = 0;
        if ($ids !== []) {
            $in = implode(',', array_map('intval', $ids));
            $rows = $ctx->db->run(
                "SELECT i.id, i.filename, i.path, i.thumb_path, COALESCE(u.avatar, '') AS user_avatar
                   FROM images i
                   LEFT JOIN users u ON u.id = i.user_id
                  WHERE i.id IN ({$in})",
                null,
                'ALL'
            );
            $importDir = $this->importFolder();
            foreach (\is_array($rows) ? $rows : [] as $r) {
                $fname = (string) $r['filename'];
                if ((string) $r['user_avatar'] === '/image/' . $fname . '/thumb/') {
                    continue;
                }
                if ($ctx->db->run('DELETE FROM images WHERE id = ?', [(int) $r['id']], 'STATUS')) {
                    Gallery::invalidateImageCache($fname);
                    foreach ([(string) $r['path'], (string) $r['thumb_path']] as $rel) {
                        $clean = ltrim(str_replace('\\', '/', $rel), '/');
                        if ($clean !== '' && !str_contains($clean, '..')) {
                            $full = $importDir . $clean;
                            @unlink($full);
                            if ($rel === (string) $r['thumb_path']) {
                                $avif = preg_replace('/\.[^.]+$/', '.avif', $full);
                                if (\is_string($avif) && $avif !== $full) {
                                    @unlink($avif);
                                }
                            }
                        }
                    }
                    $deleted++;
                }
            }
        }
        try {
            Init::cache()->delete('gallery_unused_ids_v1');
        } catch (\Throwable) {
        }
        Audit::log($ctx, 'gallery.cleanup_unused', $this->key(), ['deleted' => $deleted]);
        return Result::redirect($ctx->baseUrl, sprintf('Cleaned up %d unused image(s).', $deleted));
    }

    private function importFolder(): string
    {
        $cfg = Config::siteConfig();
        $loc = trim((string) ($cfg['IMPORT_LOC'] ?? 'imports'), '/\\');
        return rtrim(Config::folder(), '/\\') . '/' . ($loc !== '' ? $loc . '/' : '');
    }

    private static function t(string $key, array $params = []): string
    {
        return Language::service()->trans($key, $params, 'staff');
    }
}
