<?php
declare(strict_types=1);

namespace JH\Push;

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Log;
use JH\Security\IpGuard;

/**
 * Manages push_subscriptions and Web Push dispatch for users.
 * Gracefully returns disabled/empty results if push_subscriptions has not been migrated yet.
 */
final class PushService
{
    public function __construct(private Dbexec $db = new Dbexec(true))
    {
    }

    public static function isEnabled(): bool
    {
        $cfg = Config::siteConfig();
        return !empty($cfg['webpush_enabled'])
            && trim((string) ($cfg['webpush_vapid_public_key'] ?? '')) !== ''
            && trim((string) ($cfg['webpush_vapid_private_key'] ?? '')) !== '';
    }

    public static function publicKey(): string
    {
        $cfg = Config::siteConfig();
        return trim((string) ($cfg['webpush_vapid_public_key'] ?? ''));
    }

    public function countForUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        try {
            return (int) $this->db->run(
                'SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?',
                [$userId],
                'COUNT'
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Store or refresh a browser PushSubscription for $userId.
     */
    public function subscribe(
        int $userId,
        string $endpoint,
        string $p256dh,
        string $auth,
        string $userAgent = ''
    ): bool
    {
        if ($userId <= 0) {
            return false;
        }
        $endpoint = trim($endpoint);
        $parts = parse_url($endpoint);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || strlen($endpoint) > 512) {
            return false;
        }
        if (!IpGuard::isPublicUrl($endpoint, ['https'], true)) {
            return false;
        }

        $rawPub = Vapid::base64UrlDecode($p256dh);
        $rawAuth = Vapid::base64UrlDecode($auth);
        if (strlen($rawPub) !== 65 || $rawPub[0] !== "\x04" || strlen($rawAuth) !== 16) {
            return false;
        }

        $hash = hash('sha256', $endpoint);
        $ua = mb_substr(trim($userAgent), 0, 255);

        try {
            $existing = $this->db->run(
                'SELECT user_id FROM push_subscriptions WHERE endpoint_hash = ? LIMIT 1',
                [$hash],
                'FETCH'
            );
            if (\is_array($existing) && (int) ($existing['user_id'] ?? 0) !== $userId) {
                return false;
            }
            $this->db->run(
                'INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth, user_agent, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE
                    endpoint = VALUES(endpoint),
                    p256dh = VALUES(p256dh),
                    auth = VALUES(auth),
                    user_agent = VALUES(user_agent)',
                [$userId, $endpoint, $hash, trim($p256dh), trim($auth), $ua],
                'STATUS'
            );
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function unsubscribe(int $userId, string $endpoint): bool
    {
        $endpoint = trim($endpoint);
        if ($userId <= 0 || $endpoint === '') {
            return false;
        }
        $hash = hash('sha256', $endpoint);
        try {
            return (bool) $this->db->run(
                'DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?',
                [$userId, $hash],
                'STATUS'
            );
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Send a notification synchronously to all registered subscriptions of $userId.
     * Returns count of successfully delivered notifications.
     */
    public function sendNow(int $userId, string $title, string $body, string $url = '/', ?string $tag = null): int
    {
        if ($userId <= 0 || !self::isEnabled()) {
            return 0;
        }

        $cfg = Config::siteConfig();
        $pub = trim((string) ($cfg['webpush_vapid_public_key'] ?? ''));
        $priv = trim((string) ($cfg['webpush_vapid_private_key'] ?? ''));
        $subject = trim((string) ($cfg['webpush_vapid_subject'] ?? 'mailto:admin@localhost'));

        try {
            $subs = $this->db->run(
                'SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = ?',
                [$userId],
                'ALL'
            ) ?: [];
        } catch (\Throwable) {
            return 0;
        }
        if ($subs === []) {
            return 0;
        }

        $payload = json_encode([
            'title' => mb_substr($title, 0, 120),
            'body'  => mb_substr($body, 0, 240),
            'url'   => $url !== '' ? $url : '/',
            'tag'   => $tag ?? 'jh-alert',
            'icon'  => '/static/images/logo.png',
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $sender = new WebPush();
        $sent = 0;

        foreach ($subs as $sub) {
            $sid = (int) ($sub['id'] ?? 0);
            $res = $sender->send(
                (string) $sub['endpoint'],
                (string) $sub['p256dh'],
                (string) $sub['auth'],
                $payload,
                $subject,
                $pub,
                $priv
            );
            if ($res['status'] === 'ok') {
                $sent++;
                try {
                    $this->db->run('UPDATE push_subscriptions SET last_used_at = NOW() WHERE id = ?', [$sid], 'STATUS');
                } catch (\Throwable) {
                }
            } elseif ($res['status'] === 'expired') {
                try {
                    $this->db->run('DELETE FROM push_subscriptions WHERE id = ?', [$sid], 'STATUS');
                } catch (\Throwable) {
                }
            } else {
                (new Log())->warning('push', 'WebPush delivery error', [
                    'user_id' => $userId,
                    'sub_id'  => $sid,
                    'code'    => $res['httpCode'],
                    'error'   => $res['error'],
                ]);
            }
        }

        return $sent;
    }
}
