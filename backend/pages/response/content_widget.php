<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Community\Forum;
use JH\DB\Dbexec;
use JH\Http;
use JH\Log;
use JH\Misc\Misc;
use JH\Page\ContentWidget;
use JH\Page\FaqVotes;
use JH\Page\SitePages;

$log = Log::shared();
$type = (string) Http::attribute('type', '');
$id = (int) Http::attribute('id', 0);

$curuser = Http::getSession('CURUSER', Config::GUESTS);
Http::releaseSessionLock();

if ($id <= 0 || !in_array($type, [ContentWidget::TYPE_BLOG, ContentWidget::TYPE_FAQ, ContentWidget::TYPE_TOPIC], true)) {
    http_response_code(404);
    exit;
}

$cfg = Config::siteConfig();
$isGuest = (int) ($curuser['id'] ?? 0) <= 0;
if (!empty($cfg['MEMBERSONLY']) && $isGuest) {
    http_response_code(403);
    exit;
}

$db = new Dbexec();
$prefix = '';
$title = '';
$badge = '';
$isPublic = true;

if ($type === ContentWidget::TYPE_BLOG) {
    if (!Config::featureEnabled('blog_enabled')) {
        http_response_code(404);
        exit;
    }
    $row = $db->run(
        "SELECT title, news, views
           FROM blog
          WHERE id = ?
            AND status = 'publish'
            AND (del IS NULL OR del = 'no')
          LIMIT 1",
        [$id],
        'FETCH'
    );
    if (!is_array($row)) {
        http_response_code(404);
        exit;
    }
    $isNews = ($row['news'] ?? 'no') === 'yes';
    $prefix = $isNews ? 'NEWS:' : 'BLOG:';
    $title = (string) ($row['title'] ?? '');
    $views = (int) ($row['views'] ?? 0);
    $badge = number_format($views) . ($views === 1 ? ' view' : ' views');
} elseif ($type === ContentWidget::TYPE_FAQ) {
    SitePages::ensure($db);
    $row = $db->run(
        "SELECT p.title, p.views
           FROM guide_pages p
           JOIN guide_categories c ON c.id = p.category_id
          WHERE p.id = ?
            AND c.guide = 'faq'
            AND c.visible = 'yes'
            AND p.visible = 'yes'
          LIMIT 1",
        [$id],
        'FETCH'
    );
    if (!is_array($row)) {
        http_response_code(404);
        exit;
    }
    $prefix = 'FAQ:';
    $title = (string) ($row['title'] ?? '');
    $voteSummary = (new FaqVotes($db))->summary($id, 0);
    $score = (int) ($voteSummary['score'] ?? 0);
    $views = (int) ($row['views'] ?? 0);
    $badge = $score > 0
        ? "+{$score} helpful"
        : (number_format($views) . ($views === 1 ? ' view' : ' views'));
} else { // TYPE_TOPIC
    if (!Config::featureEnabled('community_enabled')) {
        http_response_code(404);
        exit;
    }
    $forum = new Forum($db);
    $topic = $forum->topic($id);
    if (!$topic || !$forum->canRead($topic, $curuser)) {
        http_response_code(404);
        exit;
    }
    $isPublic = $forum->canRead($topic, Config::GUESTS);
    $postCount = (int) $db->run('SELECT COUNT(*) FROM forum_posts WHERE topicid = ?', [$id], 'COUNT');
    $replies = max(0, $postCount - 1);
    $prefix = 'TOPIC:';
    $title = (string) ($topic['subject'] ?? '');
    $badge = number_format($replies) . ($replies === 1 ? ' reply' : ' replies');
}

$title = Misc::trunicateString($title, 100);
$verHash = substr(md5($prefix . '|' . $title . '|' . $badge), 0, 10);
$cacheBase = rtrim(Config::folder(), '/\\') . '/cache/widget';
$siteName = trim((string) ($cfg['SITENAME'] ?? ''));
$logoPath = rtrim(Config::publicFolder(), '/\\') . '/static/images/logo.png';
$logoMtime = is_file($logoPath) ? (@filemtime($logoPath) ?: 0) : 0;

try {
    $font = rtrim(Config::publicFolder(), '/\\') . '/static/fonts/OpenSans-Regular.ttf';
    $bold = rtrim(Config::publicFolder(), '/\\') . '/static/fonts/OpenSans-Bold.ttf';
    $renderer = new ContentWidget($cacheBase, $font, $bold);
    $file = $renderer->file($type, $id, $verHash, [
        'site_name' => $siteName,
        'site_logo' => is_file($logoPath) ? $logoPath : null,
        'prefix' => $prefix,
        'title' => $title,
        'badge' => $badge,
    ]);
} catch (\Throwable $e) {
    $log->error('widget', 'content widget render failed: ' . $e->getMessage(), [
        'type' => $type,
        'id' => $id,
        'exception' => $e,
    ]);
    http_response_code(500);
    exit;
}

$etag = '"' . md5($type . '-' . $id . '-' . $verHash . '-' . ContentWidget::LAYOUT_VER . '-' . $siteName . '-' . $logoMtime) . '"';

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: image/png');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: cross-origin');
header(
    !$isPublic
        ? 'Cache-Control: private, no-store'
        : (isset($_GET['v']) && $_GET['v'] !== ''
            ? 'Cache-Control: public, max-age=31536000, immutable'
            : 'Cache-Control: public, max-age=300, must-revalidate')
);
header('ETag: ' . $etag);

if ($isPublic && ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}

$size = filesize($file);
if ($size === false || $size === 0) {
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
