<?php
use JH\Misc\Misc;
use JH\DB\Dbexec;
use JH\Common\Config;
use JH\Http;
Http::releaseSessionLock();
$name = trim(Http::attribute('name'));
$type = Http::attribute('type') ?? 'full';
$config = Config::siteConfig();
if (empty($name)) {
    Misc::showError();
}
// Security Check: Clean string to completely prevent path traversal attacks (e.g., "../../index.php")
$name = basename($name);

// 3. Query resource utilizing the unique hidden hash filename string value (cached in Redis/app cache)
$imgCacheKey = 'img_meta_v2_' . hash('xxh3', $name);
$imgCache = \JH\Init\Init::cache();
$image = $imgCache->get($imgCacheKey);
if (!is_array($image) || !isset($image['path'], $image['thumb_path'])) {
    $stmt = (new Dbexec(true))->run(
        "SELECT i.path, i.thumb_path, i.user_id, a.visibility AS album_visibility
           FROM images i
           LEFT JOIN gallery_albums a ON a.id = i.album_id
          WHERE i.filename = ?",
        [$name]
    );
    $image = $stmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($image) && isset($image['path'], $image['thumb_path'])) {
        $image = [
            'path'             => (string) $image['path'],
            'thumb_path'       => (string) $image['thumb_path'],
            'user_id'          => (int) ($image['user_id'] ?? 0),
            'album_visibility' => (string) ($image['album_visibility'] ?? 'public'),
        ];
        try {
            $imgCache->set($imgCacheKey, $image, 600);
        } catch (\Throwable) {
        }
    }
}

if (!$image) {
    Misc::showError();
}

$isPrivateImage = ($image['album_visibility'] ?? 'public') === 'private';
if ($isPrivateImage) {
    $viewer = Http::hasSessionCookie() ? Http::getSession('CURUSER', []) : [];
    $viewerId = (int) ($viewer['id'] ?? 0);
    if ($viewerId <= 0 || ($viewerId !== (int) ($image['user_id'] ?? 0) && !permission('staff.gallery.moderate'))) {
        Misc::showError();
    }
}
$relativeWebPath = ($type === 'thumb') ? $image['thumb_path'] : $image['path'];
$baseImportDir = realpath(rtrim(Config::folder() . '/' . trim($config['IMPORT_LOC'], '/\\'), '/\\'));
$serverPhysicalPath = rtrim(Config::folder() . '/' . trim($config['IMPORT_LOC'], '/\\'), '/\\') . '/' . ltrim((string) $relativeWebPath, '/\\');
$realFile = $baseImportDir !== false ? realpath($serverPhysicalPath) : false;

if ($baseImportDir === false || $realFile === false || !str_starts_with($realFile, $baseImportDir . DIRECTORY_SEPARATOR) || !is_file($realFile)) {
    Misc::showError();
}

// Serve sibling AVIF thumbnail when browser supports image/avif
if ($type === 'thumb') {
    header('Vary: Accept');
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    if (str_contains($accept, 'image/avif')) {
        $avifCandidate = preg_replace('/\.[^.]+$/', '.avif', $realFile);
        if (is_string($avifCandidate) && $avifCandidate !== $realFile) {
            $realAvif = realpath($avifCandidate);
            if ($realAvif !== false && str_starts_with($realAvif, $baseImportDir . DIRECTORY_SEPARATOR) && is_file($realAvif)) {
                $realFile = $realAvif;
            }
        }
    }
}

// 5. Generate matching MIME content headers
$allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/avif', 'image/gif'];
$detectedMime = (new \finfo(FILEINFO_MIME_TYPE))->file($realFile);
if (!is_string($detectedMime) || !in_array($detectedMime, $allowedMimes, true)) {
    Misc::showError();
}

$mtime = filemtime($realFile) ?: time();
$size = filesize($realFile) ?: 0;
$etag = '"' . hash('xxh3', $realFile . '|' . $mtime . '|' . $size) . '"';

header_remove('Pragma');
header_remove('Expires');
header("Content-Type: " . $detectedMime);
header("X-Content-Type-Options: nosniff");
header("Cross-Origin-Resource-Policy: same-site");
header("Referrer-Policy: strict-origin-when-cross-origin");
header("Cache-Control: " . ($isPrivateImage ? "private, no-store" : "public, max-age=31536000, immutable"));
header("Last-Modified: " . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header("ETag: " . $etag);

if (Http::etagMatches($etag)) {
    http_response_code(304);
    exit;
}

$accelPrefix = trim((string) ($_ENV['IMAGE_ACCEL_PREFIX'] ?? getenv('IMAGE_ACCEL_PREFIX') ?: ''));
if ($accelPrefix !== '') {
    $relPath = str_replace('\\', '/', substr($realFile, strlen($baseImportDir) + 1));
    header('X-Accel-Redirect: ' . rtrim($accelPrefix, '/') . '/' . ltrim($relPath, '/'));
    exit;
}
if (($_ENV['IMAGE_XSENDFILE'] ?? getenv('IMAGE_XSENDFILE') ?: '') === '1') {
    header('X-Sendfile: ' . $realFile);
    exit;
}

header("Content-Length: " . $size);

if (ob_get_level() > 0) ob_clean();
flush();
readfile($realFile);
exit;
