<?php
declare(strict_types=1);

namespace JH\User;

use JH\Cache\Cache;
use JH\DB\Dbexec;
use JH\Init\Init;
use PDO;

/**
 * Role based permissions on top of Dbexec, cached with your JH\Cache\Cache.
 * Default deny: unknown keys, unknown roles, NULLs and database errors all mean "no".
 *
 *   Permissions::can($curuser, 'blog.edit');
 *
 * Old code that reads $curuser['edit_blog'] === 'yes' keeps working:
 *   $curuser = array_merge($curuser, Permissions::legacyFlags((int) $curuser['class'], (int) $curuser['id']));
 *
 * Cache keys (prefix is added by Cache itself):
 *   rbac_role_{roleId}   set of permission keys held by a role      (1 hour)
 *   rbac_user_{userId}   that user's overrides, [] for most users   (10 minutes)
 *   rbac_legacy          legacy column => permission key map        (1 hour)
 */
final class Permissions
{
    private const ROLE_TTL   = 3600;
    private const USER_TTL   = 600;
    private const LEGACY_TTL = 3600;

    private static ?Dbexec $db = null;

    /** Shared cache, only used for memcached/redis (same rule as the User class: disk is skipped). */
    private static ?Cache $cache = null;
    private static bool $cacheResolved = false;

    /** @var array<int, array<string, true>> role id => set of permission keys (per request) */
    private static array $roleCache = [];

    /** @var array<int, array<string, bool>> user id => perm key => allowed (per request) */
    private static array $userCache = [];

    /** @var array<string, string>|null legacy column => perm key (per request) */
    private static ?array $legacyMap = null;

    /** Optional: pass your own Dbexec / Cache (for tests). Otherwise defaults are created on first use. */
    public static function init(?Dbexec $db = null, ?Cache $cache = null): void
    {
        self::$db            = $db;
        self::$cache         = $cache;
        self::$cacheResolved = $cache !== null;
        self::$roleCache     = self::$userCache = [];
        self::$legacyMap     = null;
    }

    /** Can this user do $key? $user needs 'class' (role id) and, for per-user overrides, 'id'. */
    public static function can(array $user, string $key): bool
    {
        $uid = (int) ($user['id'] ?? 0);

        // A per-user exception wins over the role, in both directions
        if ($uid > 0) {
            $overrides = self::userOverrides($uid);
            if ($overrides === null) {
                return false;                       // could not read overrides: fail closed
            }
            if (array_key_exists($key, $overrides)) {
                return $overrides[$key];
            }
        }

        return isset(self::forRole((int) ($user['class'] ?? 0))[$key]);
    }

    /** All keys the role holds, as a set. Empty on error. */
    public static function forRole(int $roleId): array
    {
        if ($roleId <= 0) {
            return [];
        }
        if (isset(self::$roleCache[$roleId])) {
            return self::$roleCache[$roleId];
        }

        $cacheKey = "rbac_role_{$roleId}";
        $hit = self::cacheGet($cacheKey);
        if ($hit !== null) {
            return self::$roleCache[$roleId] = $hit;
        }

        $keys = self::db()->run(
            'SELECT p.perm_key
               FROM role_permissions rp
               JOIN permissions p ON p.id = rp.permission_id
              WHERE rp.role_id = ?',
            [$roleId], 'ALL', PDO::FETCH_COLUMN
        );
        if ($keys === false) {
            return [];                              // Dbexec already logged it; never cache a failure
        }
        $set = array_fill_keys($keys, true);

        self::cacheSet($cacheKey, $set, self::ROLE_TTL);
        return self::$roleCache[$roleId] = $set;
    }

    /**
     * The old 'yes'/'no' columns, rebuilt from the new tables
     * (only for permissions that came from the old table, i.e. have a legacy_column).
     */
    public static function legacyFlags(int $roleId, int $userId = 0): array
    {
        $columns = self::legacyColumns();
        $held    = self::forRole($roleId);
        $over    = $userId > 0 ? self::userOverrides($userId) : [];

        $flags = [];
        foreach ($columns as $col => $key) {
            if ($over === null) {
                $allowed = false;                   // overrides unreadable: everything denied
            } else {
                $allowed = array_key_exists($key, $over) ? $over[$key] : isset($held[$key]);
            }
            $flags[$col] = $allowed ? 'yes' : 'no';
        }
        return $flags;
    }

    /** Call after editing a role's permissions ($roleId) or a user's overrides ($userId). */
    public static function flush(?int $roleId = null, ?int $userId = null): void
    {
        if ($roleId === null && $userId === null) {
            self::flushAll();
            return;
        }
        if ($roleId !== null) {
            unset(self::$roleCache[$roleId]);
            self::cacheDelete("rbac_role_{$roleId}");
        }
        if ($userId !== null) {
            unset(self::$userCache[$userId]);
            self::cacheDelete("rbac_user_{$userId}");
        }
    }

    /** After adding/removing permissions or roles. User override keys expire on their own within 10 minutes. */
    public static function flushAll(): void
    {
        $ids = self::db()->run('SELECT id FROM roles', null, 'ALL', PDO::FETCH_COLUMN);
        foreach (is_array($ids) ? $ids : [] as $id) {
            self::cacheDelete('rbac_role_' . (int) $id);
        }
        $userIds = self::db()->run('SELECT DISTINCT user_id FROM user_permissions', null, 'ALL', PDO::FETCH_COLUMN);
        foreach (is_array($userIds) ? $userIds : [] as $userId) {
            self::cacheDelete('rbac_user_' . (int) $userId);
        }
        self::cacheDelete('rbac_legacy');

        self::$roleCache = self::$userCache = [];
        self::$legacyMap = null;
    }

    // ---- internals ----

    /** @return array<string, bool>|null perm key => allowed, or null when the query failed */
    private static function userOverrides(int $userId): ?array
    {
        if (isset(self::$userCache[$userId])) {
            return self::$userCache[$userId];
        }

        $cacheKey = "rbac_user_{$userId}";
        $hit = self::cacheGet($cacheKey);                // [] is a valid hit: most users have no overrides
        if ($hit !== null) {
            return self::$userCache[$userId] = $hit;
        }

        $rows = self::db()->run(
            'SELECT p.perm_key, up.allowed
               FROM user_permissions up
               JOIN permissions p ON p.id = up.permission_id
              WHERE up.user_id = ?',
            [$userId], 'ALL', PDO::FETCH_KEY_PAIR
        );
        if ($rows === false) {
            return null;
        }

        $out = array_map(static fn ($v): bool => (bool) (int) $v, $rows);
        self::cacheSet($cacheKey, $out, self::USER_TTL);
        return self::$userCache[$userId] = $out;
    }

    /** @return array<string, string> legacy column => perm key */
    private static function legacyColumns(): array
    {
        if (self::$legacyMap !== null) {
            return self::$legacyMap;
        }

        $hit = self::cacheGet('rbac_legacy');
        if ($hit !== null) {
            return self::$legacyMap = $hit;
        }

        $rows = self::db()->run(
            'SELECT legacy_column, perm_key FROM permissions WHERE legacy_column IS NOT NULL',
            null, 'ALL', PDO::FETCH_KEY_PAIR
        );
        if ($rows === false) {
            return [];
        }

        self::cacheSet('rbac_legacy', $rows, self::LEGACY_TTL);
        return self::$legacyMap = $rows;
    }

    // ---- cache helpers: any cache problem silently falls back to the database ----

    private static function cache(): ?Cache
    {
        if (!self::$cacheResolved) {
            self::$cacheResolved = true;
            try {
                $c = Init::cache();
                self::$cache = $c->isCached() ? $c : null;   // memcached/redis only, like User
            } catch (\Throwable) {
                self::$cache = null;
            }
        }
        return self::$cache;
    }

    /** @return array|null the cached array (may be empty), or null on a miss or any cache error */
    private static function cacheGet(string $key): ?array
    {
        $cache = self::cache();
        if ($cache === null) {
            return null;
        }
        try {
            $value = $cache->get($key);
        } catch (\Throwable) {
            return null;
        }
        return is_array($value) ? $value : null;
    }

    private static function cacheSet(string $key, array $value, int $ttl): void
    {
        try {
            self::cache()?->set($key, $value, $ttl);
        } catch (\Throwable) {
            // cache is only an optimisation
        }
    }

    private static function cacheDelete(string $key): void
    {
        try {
            self::cache()?->delete($key);
        } catch (\Throwable) {
        }
    }

    private static function db(): Dbexec
    {
        return self::$db ??= new Dbexec();          // default mode: log and return false, never throw
    }
}
