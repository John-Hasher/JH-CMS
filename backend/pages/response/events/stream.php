<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Http;
use JH\Init\Init;
use JH\Chat\Chat;
use JH\User\NotificationService;

$user = Http::getSession('CURUSER');
$uid = \is_array($user) ? (int) ($user['id'] ?? 0) : 0;
if ($uid <= 0) {
    Http::response('', 401);
}

// Release session lock immediately so concurrent requests never block.
Http::releaseSessionLock();

// Default to instant snapshot mode (0s) so PHP-FPM / php-cgi workers are never held open.
// Operators on Linux PHP-FPM with dedicated headroom can opt into streaming via SSE_STREAM_SECONDS=1..15.
$streamSeconds = 0;
if (\PHP_OS_FAMILY !== 'Windows') {
    $configured = (int) ($_ENV['SSE_STREAM_SECONDS'] ?? getenv('SSE_STREAM_SECONDS') ?: 0);
    if ($configured > 0) {
        $streamSeconds = min(15, $configured);
    }
}

$cache = Init::cache();
$redis = null;
$globalKey = '';
$userKey = '';
$acquired = false;

if ($streamSeconds > 0) {
    try {
        $redis = $cache->redisObj();
        if ($redis instanceof \Redis) {
            $globalKey = $cache->prefix . 'sse_global_active';
            $userKey = $cache->prefix . 'sse_user_active_' . $uid;
            $gCount = (int) $redis->incr($globalKey);
            $redis->expire($globalKey, 35);
            $uCount = (int) $redis->incr($userKey);
            $redis->expire($userKey, 35);
            if ($gCount > 10 || $uCount > 2) {
                $redis->decr($globalKey);
                $redis->decr($userKey);
                Http::response('', 204, ['Retry-After' => '5', 'Cache-Control' => 'no-store']);
            }
            $acquired = true;
        }
    } catch (\Throwable) {
        $redis = null;
    }
}

$release = static function () use (&$acquired, $redis, $globalKey, $userKey): void {
    if (!$acquired || !($redis instanceof \Redis)) {
        return;
    }
    $acquired = false;
    try {
        if ((int) $redis->decr($globalKey) < 0) {
            $redis->set($globalKey, '0', ['ex' => 35]);
        }
        if ((int) $redis->decr($userKey) < 0) {
            $redis->set($userKey, '0', ['ex' => 35]);
        }
    } catch (\Throwable) {
    }
};
register_shutdown_function($release);

while (ob_get_level() > 0) {
    @ob_end_flush();
}
@set_time_limit($streamSeconds > 0 ? 30 : 10);
ignore_user_abort(false);

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Accel-Buffering: no');

$retryMs = $streamSeconds > 0 ? 4000 : 5000;
echo "retry: {$retryMs}\n\n";

$db = new Dbexec();
$notifications = new NotificationService($db);
$lastUnread = null;
$lastUnreadMsgs = null;
$start = time();
$lastPing = $start;

try {
    do {
        $unread = $notifications->unreadCount($uid);
        $unreadMsgs = Chat::unreadCount($uid);
        if ($unread !== $lastUnread || $unreadMsgs !== $lastUnreadMsgs) {
            $lastUnread = $unread;
            $lastUnreadMsgs = $unreadMsgs;
            $prefs = $notifications->getPreferences($uid);
            $latest = $unread > 0 ? $notifications->recentUnread($uid, 3) : [];
            echo "event: notifications\ndata: " . json_encode([
                'uid'             => $uid,
                'unread'          => $unread,
                'unread_messages' => $unreadMsgs,
                'latest'          => $latest,
                'toasts'          => (bool) ($prefs['toasts'] ?? true),
            ]) . "\n\n";
        }

        @flush();

        if ($streamSeconds <= 0) {
            break;
        }
        if ((time() - $lastPing) >= 10) {
            $lastPing = time();
            echo ": ping\n\n";
            @flush();
        }
        sleep(2);
    } while ((time() - $start) < $streamSeconds && !connection_aborted());
} finally {
    $release();
}
exit;
