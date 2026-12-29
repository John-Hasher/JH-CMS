<?php
declare(strict_types=1);

namespace JH\User;

use Carbon\Carbon;
use JH\Common\Config;
use JH\Common\Time;
use JH\DB\Dbexec;
use JH\Init\Init;
use JH\Network\Network;

/**
 * Staff controls for a user account: bans with reason and duration, soft delete (the row and all
 * records stay), warnings, the watch list (every request of a watched user is logged), and
 * small account fixes (2FA reset, confirm, force logout).
 *
 * Needs database/029_user_account_control.sql.
 */
final class AccountControl
{
    private const string WATCH_CACHE = 'watched_user_ids';
    public const int REASON_MAX = 500;

    private Dbexec $db;

    public function __construct(?Dbexec $db = null)
    {
        $this->db = $db ?? new Dbexec(throwOnError: true);
    }

    /** @return array{banned:bool,ban_reason:string,ban_until:?string,deleted:bool,deleted_at:?string,delete_reason:string,watched:bool,password_locked:bool,failed_logins:int} */
    public function status(int $userId): array
    {
        $none = ['banned' => false, 'ban_reason' => '', 'ban_until' => null, 'deleted' => false, 'deleted_at' => null, 'delete_reason' => '', 'watched' => false, 'password_locked' => false, 'failed_logins' => 0];
        try {
            $row = $this->db->run(
                'SELECT u.banned, u.ban_reason, u.ban_until, u.deleted, u.deleted_at, u.delete_reason,
                        COALESCE(a.password_locked, 0) AS password_locked, COALESCE(a.failed_logins, 0) AS failed_logins
                   FROM users u LEFT JOIN auth a ON a.id = u.id WHERE u.id = ?',
                [$userId],
                'FETCH'
            );
            if (!\is_array($row)) {
                return $none;
            }
            return [
                'banned' => self::banActive($row),
                'ban_reason' => (string) $row['ban_reason'],
                'ban_until' => $row['ban_until'] === null ? null : (string) $row['ban_until'],
                'deleted' => (int) $row['deleted'] === 1,
                'deleted_at' => $row['deleted_at'] === null ? null : (string) $row['deleted_at'],
                'delete_reason' => (string) $row['delete_reason'],
                'watched' => $this->isWatched($userId),
                'password_locked' => (int) ($row['password_locked'] ?? 0) === 1,
                'failed_logins' => (int) ($row['failed_logins'] ?? 0),
            ];
        } catch (\Throwable) {
            return $none;
        }
    }

    /** True while the user row carries a ban that has not expired. */
    public static function banActive(array $row, ?string $tz = null): bool
    {
        if ((int) ($row['banned'] ?? 0) !== 1) {
            return false;
        }
        $until = $row['ban_until'] ?? null;
        return $until === null || $until === '' || Carbon::parse((string) $until, $tz ?? self::tz())->isFuture();
    }

    private static function tz(): string
    {
        return (string) (Config::siteConfig()['SITE_TZ'] ?? date_default_timezone_get());
    }

    private static function inDays(int $days): string
    {
        return Carbon::now(self::tz())->addDays($days)->format('Y-m-d H:i:s');
    }

    /** Message shown on the login page when the account cannot sign in, or null when it can. */
    public function loginBlock(int $userId): ?string
    {
        try {
            $row = $this->db->run('SELECT banned, ban_reason, ban_until, deleted FROM users WHERE id = ?', [$userId], 'FETCH');
        } catch (\Throwable) {
            return 'Unable to verify account status right now.';
        }
        if (!\is_array($row)) {
            return null;
        }
        if ((int) $row['deleted'] === 1) {
            return 'This account has been deleted.';
        }
        if (self::banActive($row)) {
            $until = $row['ban_until'] ?? null;
            return 'This account is banned' . ($until ? ' until ' . $until : ' permanently') . '. Reason: ' . (string) $row['ban_reason'];
        }
        if ((int) $row['banned'] === 1) {
            $this->lift($userId, 0);   // the ban ran out
        }
        return null;
    }

    public function ban(int $userId, int $by, string $reason, ?int $days): void
    {
        $reason = self::clean($reason);
        $now = Time::datetimeNow();
        $until = $days === null ? null : self::inDays($days);
        $this->db->begin();
        try {
            $this->db->run('UPDATE users SET banned = 1, ban_reason = ?, ban_until = ? WHERE id = ?', [$reason, $until, $userId]);
            $this->db->run('UPDATE user_bans SET lifted_at = ?, lifted_by = ? WHERE user_id = ? AND lifted_at IS NULL', [$now, $by, $userId]);
            $this->db->run('INSERT INTO user_bans (user_id, reason, banned_by, created_at, ban_until) VALUES (?, ?, ?, ?, ?)', [$userId, $reason, $by, $now, $until]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $this->forceLogout($userId);
    }

    public function unban(int $userId, int $by): void
    {
        $this->lift($userId, $by);
    }

    private function lift(int $userId, int $by): void
    {
        $this->db->begin();
        try {
            $this->db->run('UPDATE users SET banned = 0, ban_reason = NULL, ban_until = NULL WHERE id = ?', [$userId]);
            $this->db->run('UPDATE user_bans SET lifted_at = ?, lifted_by = ? WHERE user_id = ? AND lifted_at IS NULL', [Time::datetimeNow(), $by, $userId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        \JH\Init\Init::invalidateAuthState($userId);
    }

    /** The row, topics, comments and everything else stay; the account is only marked as deleted. */
    public function softDelete(int $userId, string $reason): void
    {
        $this->db->run('UPDATE users SET deleted = 1, deleted_at = ?, delete_reason = ? WHERE id = ?', [Time::datetimeNow(), self::clean($reason), $userId]);
        $this->forceLogout($userId);
    }

    public function restore(int $userId): void
    {
        $this->db->run('UPDATE users SET deleted = 0, deleted_at = NULL, delete_reason = NULL WHERE id = ?', [$userId]);
        \JH\Init\Init::invalidateAuthState($userId);
    }

    public function warn(int $userId, int $by, string $reason, int $days, string $type): void
    {
        $now = Time::datetimeNow();
        $expiry = self::inDays($days);
        $reason = self::clean($reason);
        $this->db->begin();
        try {
            $this->db->run('INSERT INTO warnings (userid, reason, added, expiry, warnedby, type) VALUES (?, ?, ?, ?, ?, ?)', [$userId, $reason, $now, $expiry, $by, mb_substr($type, 0, 50)]);
            $this->db->run("UPDATE users SET warned = 'yes' WHERE id = ?", [$userId]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        $bot = (int) (Config::siteConfig()['botacc'] ?? 0);
        if ($bot > 0) {
            $this->db->run('INSERT INTO messages (sender, receiver, msg, added) VALUES (?, ?, ?, ?)', [$bot, $userId, 'You have been warned. Reason: ' . $reason . ' - Expires: ' . $expiry, $now]);
            \JH\Chat\Chat::invalidateUnreadCache($userId);
            try {
                $botUser = new User('id', $bot);
                $threadUrl = $botUser->status() ? '/messages/' . rawurlencode($botUser->name()) . '/' : '/messages/';
                (new NotificationService($this->db))->notify(
                    $userId,
                    'message',
                    'Warning received',
                    'You have been warned. Reason: ' . $reason,
                    $threadUrl,
                    push: true
                );
            } catch (\Throwable) {
            }
        }
    }

    public function reset2fa(int $userId): void
    {
        $this->db->run('DELETE FROM user_totp WHERE user_id = ?', [$userId]);
    }

    public function confirmAccount(int $userId): void
    {
        $this->db->run("UPDATE users SET status = 'confirmed', enabled = 'yes' WHERE id = ?", [$userId]);
        \JH\Init\Init::invalidateAuthState($userId);
    }

    /** Changing the stored session token signs the user out on their next request. */
    public function forceLogout(int $userId): void
    {
        $this->db->run('UPDATE auth SET token = ? WHERE id = ?', [bin2hex(random_bytes(13)), $userId]);
        \JH\Init\Init::invalidateAuthState($userId);
    }

    /** Clears failed password login attempts and unlocks password sign-in. */
    public function unlockPasswordLogin(int $userId): void
    {
        $this->db->run('UPDATE auth SET failed_logins = 0, password_locked = 0 WHERE id = ?', [$userId]);
    }

    // ---- watch list ----

    public function watch(int $userId, int $by, string $reason): void
    {
        $this->db->run(
            'INSERT INTO user_watch (user_id, added_by, reason, created_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE reason = VALUES(reason), added_by = VALUES(added_by)',
            [$userId, $by, self::clean($reason), Time::datetimeNow()]
        );
        self::forgetWatchCache();
    }

    public function unwatch(int $userId): void
    {
        $this->db->run('DELETE FROM user_watch WHERE user_id = ?', [$userId]);
        self::forgetWatchCache();
    }

    public function isWatched(int $userId): bool
    {
        return \in_array($userId, self::watchedIds(), true);
    }

    /** @return list<int> */
    public static function watchedIds(): array
    {
        $cache = Init::cache();
        $ids = $cache->get(self::WATCH_CACHE);
        if (!\is_array($ids)) {
            $rows = (new Dbexec())->run('SELECT user_id FROM user_watch', null, 'ALL');
            $ids = array_map('intval', array_column(\is_array($rows) ? $rows : [], 'user_id'));
            $cache->set(self::WATCH_CACHE, $ids, 300);
        }
        return $ids;
    }

    private static function forgetWatchCache(): void
    {
        try {
            Init::cache()->delete(self::WATCH_CACHE);
        } catch (\Throwable) {
        }
    }

    /** Called on every request of a logged-in user; stores a row only when the user is watched. */
    public static function logRequest(int $userId): void
    {
        if (!\in_array($userId, self::watchedIds(), true)) {
            return;
        }
        $rawPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
        $rawPath = preg_replace('#^/(account/(?:reset|email-confirm|verify))/.*$#i', '/$1/[redacted]', $rawPath) ?? $rawPath;
        $path = mb_substr($rawPath, 0, 500);
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        // Field names only: submitted values (passwords, private messages) are never stored.
        $fields = $_POST === [] ? null : mb_substr(implode(',', array_keys($_POST)), 0, 500);
        (new Dbexec())->run(
            'INSERT INTO user_watch_log (user_id, method, path, fields, ip, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$userId, mb_substr($method, 0, 8), $path, $fields, (string) Network::getIP(), Time::datetimeNow()]
        );
    }

    /** @return list<array<string,mixed>> */
    public function recentActivity(int $userId, int $limit = 50, int $offset = 0): array
    {
        $rows = $this->db->run(
            'SELECT method, path, fields, ip, created_at FROM user_watch_log WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            [$userId],
            'ALL'
        );
        return \is_array($rows) ? $rows : [];
    }

    private static function clean(string $text): string
    {
        return mb_substr(trim($text), 0, self::REASON_MAX);
    }
}
