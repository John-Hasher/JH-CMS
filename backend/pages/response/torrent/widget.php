<?php
declare(strict_types=1);

use JH\Http;
use JH\Common\Config;
use JH\Log;
use JH\Misc\Misc;
use JH\Torrent\TorrentWidget;
use JH\Torrent\View;

$log = Log::shared();

// id from the route attribute, with a fallback that reads it from the URL
$raw = (string) Http::attribute('tid', '');
if ($raw === '') {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
    if (preg_match('#^/widget/torrent/(\d+)(?:\.png)?$#', $path, $m)) {
        $raw = $m[1];
    }
}
$id = (int) $raw;
Http::releaseSessionLock();

$cfg = Config::siteConfig();
$curuser = Http::getSession('CURUSER', []);
$canEdit = permission('torrents.edit');
if ((!empty($cfg['MEMBERSONLY']) && (int) ($curuser['id'] ?? 0) <= 0) || (!empty($cfg['MEMBERSONLY']) && !permission('torrents.view'))) {
    http_response_code(403);
    exit;
}

$torrent = new View($id);

if (
    !$torrent->status
    || (!$canEdit && (
        $torrent->deleted()
        || ($torrent->torrent['visible'] ?? 'yes') !== 'yes'
        || ($torrent->torrent['banned'] ?? 'no') === 'yes'
    ))
) {
    $log->warning('widget', 'torrent not found', ['id' => $id]);
    http_response_code(404);
    exit;
}

$ver = $torrent->widgetVersion();

$cacheBase = (Config::folder() . 'cache');

$siteName = trim((string) ($cfg['SITENAME'] ?? ''));
$logoPath = rtrim(Config::publicFolder(), '/\\') . '/static/images/logo.png';
$logoMtime = is_file($logoPath) ? (@filemtime($logoPath) ?: 0) : 0;

try {
    //path to fonts
    $font = rtrim(Config::publicFolder(), '/\\') . '/static/fonts/OpenSans-Regular.ttf';
    $bold = rtrim(Config::publicFolder(), '/\\') . '/static/fonts/OpenSans-Bold.ttf';
    $renderer = new TorrentWidget(rtrim($cacheBase, '/\\') . '/widget', $font, $bold);
    $num = static fn($v): int => (int) preg_replace('/\D+/', '', strip_tags((string) $v));

    $file = $renderer->file($id, $ver, [
        // plain text: the renderer draws pixels, so there is nothing to escape
        'site_name' => $siteName,
        'site_logo' => is_file($logoPath) ? $logoPath : null,
        'prefix'    => lang()->trans('content.torrent.prefix', [], 'common'),
        'name'      => Misc::trunicateString($torrent->name(), 100),
        'seed'      => $num($torrent->seed()),
        'leech'     => $num($torrent->leech()),
    ]);
} catch (\Throwable $e) {
    $log->error('widget', 'render failed: ' . $e->getMessage(), [
        'id'        => $id,
        'version'   => $ver,
        'file'      => $e->getFile(),
        'line'      => $e->getLine(),
        'exception' => $e,
    ]);
    http_response_code(500);
    exit;
}

$etag = '"' . md5($id . '-' . $ver . '-' . TorrentWidget::LAYOUT_VER . '-' . $siteName . '-' . $logoMtime) . '"';

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: image/png');
header(
    isset($_GET['v']) && $_GET['v'] !== ''
        ? 'Cache-Control: public, max-age=31536000, immutable'
        : 'Cache-Control: public, max-age=300, must-revalidate'
);
header('ETag: ' . $etag);

if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}

$size = filesize($file);
if ($size === false || $size === 0) {
    $log->error('widget', 'cached file missing or empty', ['id' => $id, 'file' => $file]);
    http_response_code(500);
    exit;
}

$accelPrefix = trim((string) ($cfg['WIDGET_ACCEL_PREFIX'] ?? ''));
if ($accelPrefix !== '') {
    header('X-Accel-Redirect: ' . rtrim($accelPrefix, '/') . '/' . basename($file));
    exit;
}

if (!empty($cfg['IMAGE_XSENDFILE'])) {
    header('X-Sendfile: ' . $file);
    exit;
}

header('Content-Length: ' . $size);
readfile($file);
exit;
