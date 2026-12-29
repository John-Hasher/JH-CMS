<?php
declare(strict_types=1);

use JH\Attachment\AttachmentService;
use JH\Blog\View as BlogView;
use JH\Common\Config;
use JH\Community\Forum;
use JH\Http;
use JH\Misc\Misc;

$user = Http::getSession('CURUSER', Config::GUESTS);
Http::releaseSessionLock();

if (!AttachmentService::isEnabled()) {
    Misc::showError();
}

$id = (int) Http::attribute('id', 0);
$service = new AttachmentService();
$attachment = $service->find($id);
if ($attachment === null) {
    Misc::showError();
}

$entityType = (string) $attachment['entity_type'];
$entityId = (int) $attachment['entity_id'];

if ($entityType === AttachmentService::TYPE_BLOG) {
    $cfg = Config::siteConfig();
    if (!Config::featureEnabled('blog_enabled') || !permission('blog.view')) {
        Misc::showError();
    }
    if (!empty($cfg['MEMBERSONLY']) && (int) ($user['id'] ?? 0) <= 0) {
        Misc::showError();
    }
    $blog = new BlogView($entityId);
    if (!$blog->status()) {
        Misc::showError();
    }
    $isHidden = $blog->postStatus() === 'hide';
    if (($isHidden && !$blog->hasControl()) || ($blog->isDeleted() && !$blog->isMod())) {
        Misc::showError();
    }
} elseif ($entityType === AttachmentService::TYPE_FORUM_POST) {
    if (!Config::featureEnabled('community_enabled')) {
        Misc::showError();
    }
    $forum = new Forum();
    $post = $forum->post($entityId);
    $topic = $post ? $forum->topic((int) $post['topicid']) : null;
    if (!$post || !$topic || !$forum->canRead($topic, $user)) {
        Misc::showError();
    }
} else {
    Misc::showError();
}

$realFile = $service->resolvePath($attachment);
if ($realFile === null) {
    Misc::showError();
}

$service->incrementDownloads($id);

$downloadName = (string) ($attachment['original_name'] ?? 'attachment.zip');
$asciiName = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName);
if ($asciiName === '' || $asciiName === '.zip') {
    $asciiName = 'attachment-' . $id . '.zip';
}
$size = filesize($realFile) ?: (int) ($attachment['file_size'] ?? 0);

header_remove('Pragma');
header_remove('Expires');
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $asciiName . "\"; filename*=UTF-8''" . rawurlencode($downloadName));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cross-Origin-Resource-Policy: same-site');
header('Cache-Control: private, no-transform');

$accelPrefix = trim((string) ($_ENV['IMAGE_ACCEL_PREFIX'] ?? getenv('IMAGE_ACCEL_PREFIX') ?: ''));
if ($accelPrefix !== '') {
    $baseImportDir = realpath(rtrim(Config::folder() . '/' . trim((string) (Config::siteConfig()['IMPORT_LOC'] ?? 'imports'), '/\\'), '/\\'));
    if ($baseImportDir !== false && str_starts_with($realFile, $baseImportDir . DIRECTORY_SEPARATOR)) {
        $relPath = str_replace('\\', '/', substr($realFile, strlen($baseImportDir) + 1));
        header('X-Accel-Redirect: ' . rtrim($accelPrefix, '/') . '/' . ltrim($relPath, '/'));
        exit;
    }
}
if (($_ENV['IMAGE_XSENDFILE'] ?? getenv('IMAGE_XSENDFILE') ?: '') === '1') {
    header('X-Sendfile: ' . $realFile);
    exit;
}

header('Content-Length: ' . $size);
if (ob_get_level() > 0) {
    ob_clean();
}
flush();
readfile($realFile);
exit;
