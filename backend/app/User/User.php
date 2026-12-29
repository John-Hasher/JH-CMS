<?php
declare(strict_types=1);

namespace JH\User;

use JH\Http;
use JH\Init\Init;
use JH\Common\Config;
use JH\Common\Time;
use JH\Misc\Misc;
use JH\Page\ViewFormat;
use JH\Cache\Cache;
use JH\DB\Dbexec;

class User
{
    private static array $requestUsers = [];
    private static array $requestNames = [];
    private static array $requestRoles = [];
    private static array $liveRepsLoaded = [];

    private array $user = [];
    private array $role = [];           // row from `roles` (was $ugroup / `groups`)
    private array $config;
    private ?array $cuser;
    private Cache $cache;
    private Dbexec $pdo;

    public bool $status = false;

    private const array CACHE_HIDDEN_FIELDS = [
        'password', 'secret', 'editsecret', 'passkey', 'utoken', 'stafflog', 'ptoken', 'expiry',
    ];

    public static function cacheIdKey(int $id): string
    {
        return "users_id_{$id}";
    }

    public static function cacheNameKey(string $username): string
    {
        return 'users_name_' . hash('sha256', strtolower($username));
    }

    private static function sanitizeRow(array $row): array
    {
        foreach (self::CACHE_HIDDEN_FIELDS as $field) {
            unset($row[$field]);
        }
        return $row;
    }

    public static function invalidateCache(int $userId, ?string $username = null, ?string $oldUsername = null): void
    {
        unset(self::$requestUsers[$userId], self::$liveRepsLoaded[$userId]);
        $cache = Init::cache();
        $cache->delete(self::cacheIdKey($userId));
        $cache->delete("users_{$userId}");

        foreach (array_filter([$username, $oldUsername]) as $name) {
            $lower = strtolower((string) $name);
            unset(self::$requestNames[$lower]);
            $cache->delete(self::cacheNameKey((string) $name));
            $cache->delete("users_{$name}");
            $cache->delete("users_{$lower}");
        }
    }

    /**
     * Batch-preloads user rows (and their roles) in two SQL queries to eliminate N+1 lookups.
     * @param array<int|string> $ids
     */
    public static function preload(array $ids): void
    {
        $missing = [];
        foreach ($ids as $raw) {
            $id = (int) $raw;
            if ($id > 0 && !isset(self::$requestUsers[$id])) {
                $missing[$id] = $id;
            }
        }
        if ($missing === []) {
            return;
        }

        $pdo   = new Dbexec();
        $cache = Init::cache();
        $redis = $cache->isCached() ? $cache->redisObj() : null;
        $roleIds = [];

        if ($redis instanceof \Redis) {
            try {
                $keys = array_map(static fn(int $id): string => $cache->prefix . self::cacheIdKey($id), array_values($missing));
                $hits = $redis->mGet($keys);
                if (\is_array($hits)) {
                    $idx = 0;
                    foreach ($missing as $id) {
                        $raw = $hits[$idx++] ?? false;
                        if (\is_string($raw) && $raw !== '') {
                            $row = $cache->decodeRedis($raw);
                            if (\is_array($row) && !empty($row['id'])) {
                                $row = self::sanitizeRow($row);
                                self::$requestUsers[$id] = $row;
                                self::$liveRepsLoaded[$id] = true;
                                if (!empty($row['username'])) {
                                    self::$requestNames[strtolower((string) $row['username'])] = $id;
                                }
                                $rid = (int) ($row['class'] ?? 0);
                                if ($rid > 0 && !isset(self::$requestRoles[$rid])) {
                                    $roleIds[$rid] = $rid;
                                }
                                unset($missing[$id]);
                            }
                        }
                    }
                }
            } catch (\Throwable) {
            }
        }

        if ($missing !== []) {
            $ph   = implode(',', array_fill(0, \count($missing), '?'));
            $rows = $pdo->run(
                "SELECT id, username, email, status, added, last_login, last_access, privacy, stylesheet, language, info, ip, class, avatar, uploaded, downloaded, title, country, enabled, mca, gender, age, warned, signature, forumbanned, page, tz, hideshoutbox, reps, blog, acceptpms, profile_hide_options, wall_status, wall_status_update, reputation, banned, ban_until, deleted FROM users WHERE id IN ({$ph})",
                array_values($missing),
                'ALL'
            );
            if ($rows === false) {
                $rows = $pdo->run("SELECT * FROM users WHERE id IN ({$ph})", array_values($missing), 'ALL');
            }

            foreach (\is_array($rows) ? $rows : [] as $row) {
                $row = self::sanitizeRow($row);
                $id  = (int) $row['id'];
                self::$requestUsers[$id] = $row;
                self::$liveRepsLoaded[$id] = true;
                if (!empty($row['username'])) {
                    self::$requestNames[strtolower((string) $row['username'])] = $id;
                }
                if ($cache->isCached()) {
                    $cache->Set(self::cacheIdKey($id), $row, 1800);
                }
                $rid = (int) ($row['class'] ?? 0);
                if ($rid > 0 && !isset(self::$requestRoles[$rid])) {
                    $roleIds[$rid] = $rid;
                }
            }
        }

        if ($roleIds !== []) {
            if ($redis instanceof \Redis) {
                try {
                    $rkeys = array_map(static fn(int $rid): string => $cache->prefix . "roles_{$rid}", array_values($roleIds));
                    $rhits = $redis->mGet($rkeys);
                    if (\is_array($rhits)) {
                        $idx = 0;
                        foreach ($roleIds as $rid) {
                            $raw = $rhits[$idx++] ?? false;
                            if (\is_string($raw) && $raw !== '') {
                                $rrow = $cache->decodeRedis($raw);
                                if (\is_array($rrow) && !empty($rrow['id'])) {
                                    self::$requestRoles[$rid] = $rrow;
                                    unset($roleIds[$rid]);
                                }
                            }
                        }
                    }
                } catch (\Throwable) {
                }
            }
            if ($roleIds !== []) {
                $rph   = implode(',', array_fill(0, \count($roleIds), '?'));
                $rrows = $pdo->run("SELECT * FROM roles WHERE id IN ({$rph})", array_values($roleIds), 'ALL');
                foreach (\is_array($rrows) ? $rrows : [] as $rrow) {
                    $rid = (int) $rrow['id'];
                    self::$requestRoles[$rid] = $rrow;
                    if ($cache->isCached()) {
                        $cache->Set("roles_{$rid}", $rrow, 3600);
                    }
                }
            }
        }
    }

    /** Clears in-request static user/role caches (called between worker jobs or after updates). */
    public static function clearMemoryCache(): void
    {
        self::$requestUsers   = [];
        self::$requestNames   = [];
        self::$requestRoles   = [];
        self::$liveRepsLoaded = [];
    }

    /**
     * @param string $searchType Search type: 'id' or 'name'
     * @param string|int $identifier User ID or Username
     */
    public function __construct(string $searchType, string|int $identifier)
    {
        $this->pdo = new Dbexec();
        $this->config = Config::siteConfig();
        $this->cuser = Http::getSession("CURUSER");
        $this->cache = Init::cache();

        $byId = \in_array($searchType, ['i', 'id'], true);
        if ($byId) {
            $intId = (int) $identifier;
            if ($intId > 0 && isset(self::$requestUsers[$intId])) {
                $this->user = self::$requestUsers[$intId];
            }
        } else {
            $lower = strtolower((string) $identifier);
            if (isset(self::$requestNames[$lower])) {
                $this->user = self::$requestUsers[self::$requestNames[$lower]] ?? [];
            }
        }

        if (empty($this->user)) {
            $column   = $byId ? "id = ?" : "username = ?";
            $cacheKey = $byId ? self::cacheIdKey((int) $identifier) : self::cacheNameKey((string) $identifier);

            if ($this->cache->isCached()) {
                $cachedUser = $this->cache->Get($cacheKey);
                if (\is_array($cachedUser) && !empty($cachedUser['id'])) {
                    $this->user = self::sanitizeRow($cachedUser);
                    self::$liveRepsLoaded[(int) $this->user['id']] = true;
                } else {
                    $this->user = $this->fetchUserData($column, $identifier);
                    if (!empty($this->user['id'])) {
                        $uid = (int) $this->user['id'];
                        self::$liveRepsLoaded[$uid] = true;
                        $this->cache->Set(self::cacheIdKey($uid), $this->user, 1800);
                        if (!$byId) {
                            $this->cache->Set(self::cacheNameKey((string) $this->user['username']), $this->user, 1800);
                        }
                    }
                }
            } else {
                $this->user = $this->fetchUserData($column, $identifier);
                if (!empty($this->user['id'])) {
                    self::$liveRepsLoaded[(int) $this->user['id']] = true;
                }
            }

            if (!empty($this->user['id'])) {
                $uid = (int) $this->user['id'];
                self::$requestUsers[$uid] = $this->user;
                if (!empty($this->user['username'])) {
                    self::$requestNames[strtolower((string) $this->user['username'])] = $uid;
                }
            }
        }

        // Fetch the user's role if the user exists (users.class = roles.id)
        if (!empty($this->user['id'])) {
            $this->status = true;
            $roleId = (int) $this->user['class'];
            if (isset(self::$requestRoles[$roleId])) {
                $this->role = self::$requestRoles[$roleId];
            } else {
                $roleCacheKey = "roles_" . $roleId;
                if ($this->cache->isCached()) {
                    $cachedRole = $this->cache->Get($roleCacheKey);
                    if (\is_array($cachedRole) && !empty($cachedRole)) {
                        $this->role = $cachedRole;
                    } else {
                        $this->role = $this->fetchRoleData($roleId);
                        if (!empty($this->role)) {
                            $this->cache->Set($roleCacheKey, $this->role, 3600);
                        }
                    }
                } else {
                    $this->role = $this->fetchRoleData($roleId);
                }
                if (!empty($this->role)) {
                    self::$requestRoles[$roleId] = $this->role;
                }
            }
        } else {
            $this->status = false;
        }
    }

    public function status(): bool
    {
        return $this->status;
    }

    private function fetchUserData(string $columnCondition, int|string $identifier): array
    {
        $result = $this->pdo->run("SELECT * FROM users WHERE {$columnCondition} LIMIT 1", [$identifier], "FETCH");
        return \is_array($result) ? self::sanitizeRow($result) : [];
    }

    private function fetchRoleData(int $roleId): array
    {
        $result = $this->pdo->run("SELECT * FROM roles WHERE id = ? LIMIT 1", [$roleId], "FETCH");
        return \is_array($result) ? $result : [];
    }

    // ---- Roles & permissions ----

    /** Role id (users.class). Same as rankid(). */
    public function roleId(): int
    {
        return (int)($this->user['class'] ?? 0);
    }

    /** Role name (the old groups.level). */
    public function roleName(): string
    {
        return (string)($this->role['name'] ?? '');
    }

    /** Can this user do $permission, e.g. 'blog.edit'? Per-user overrides apply. Default deny. */
    public function can(string $permission): bool
    {
        return $this->status && Permissions::can($this->user, $permission);
    }

    // ---- Profile data ----

    public function accountStatus(): string
    {
        return $this->user['status'] ?? '';
    }

    /**
     * @return array{
     *   hide_tabs: bool,
     *   hidden_tabs: list<string>,
     *   hide_message: bool,
     *   hide_report: bool,
     *   hide_add_friend: bool,
     *   hide_reputation: bool,
     *   hide_profile_grid: bool,
     *   hide_profile_wall: bool
     * }
     */
    public function profileHideOptions(): array
    {
        return ProfileVisibility::decode(
            isset($this->user['profile_hide_options']) ? (string) $this->user['profile_hide_options'] : null
        );
    }

    public function statusText(): string
    {
        return $this->status()
            ? \JH\Language::service()->trans('user.found', [], 'account')
            : '<span class="fg-danger">' . \JH\Language::service()->trans('user.not.found', [], 'account') . '</span>';
    }

    public function id(): ?int
    {
        return isset($this->user['id']) ? (int)$this->user['id'] : null;
    }

    public function isDeleted(): bool
    {
        return (int) ($this->user['deleted'] ?? 0) === 1 || ($this->user['status'] ?? '') === 'deleted';
    }

    /**
     * Returns formatted user name
     * @param bool $styled Apply strike-through for deleted users or role prefix/suffix
     */
    public function name(bool $styled = false): string
    {
        $username = $this->user['username'] ?? '';

        if (!$styled) {
            return $username;
        }

        if ($this->isDeleted()) {
            return "<del>" . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . "</del>";
        }

        $prefix = $this->role['prefix'] ?? '';
        $suffix = $this->role['suffix'] ?? '';

        return $prefix . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . $suffix;
    }

    public function rank(bool $rawClass = false): string
    {
        if ($rawClass) {
            return (string)($this->user['class'] ?? '');
        }

        $title = $this->usertitle(true);
        if (empty($title)) {
            $title = $this->roleName() ?: (string)($this->user['level'] ?? '');
        }

        $prefix = $this->role['prefix'] ?? '';
        $suffix = $this->role['suffix'] ?? '';

        return $prefix . htmlspecialchars((string) $title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . $suffix;
    }

    public function class(): mixed
    {
        return $this->role['staff_sort'] ?? 0;
    }

    public function rep(bool $raw = false): string|int
    {
        $reps = (int) ($this->user['reps'] ?? 0);
        $uid  = (int) ($this->user['id'] ?? 0);
        // Only query live reps once per user per request when the user came from the 30-min shared cache
        if ($uid > 0 && !isset(self::$liveRepsLoaded[$uid])) {
            $live = $this->pdo->run('SELECT reps FROM users WHERE id = ?', [$uid], 'COUNT');
            if ($live !== false && $live !== null) {
                $reps = (int) $live;
                $this->user['reps'] = $reps;
                if (isset(self::$requestUsers[$uid])) {
                    self::$requestUsers[$uid]['reps'] = $reps;
                }
            }
            self::$liveRepsLoaded[$uid] = true;
        }

        if ($raw) {
            return $reps;
        }

        return '<i class="bi bi-stars" style="color:#ffa31a"></i> ' . Misc::numberShorten($reps);
    }

    /**
     * Determines user online status
     * @param bool $asIcon If true returns an HTML status dot, otherwise text 'Online'/'Offline'
     */
    public function online(bool $asIcon = false): string
    {
        $lastAccessTime = strtotime($this->user['last_access'] ?? '0');
        $timeDiff = strtotime(Time::datetimeNow()) - $lastAccessTime;

        $isOnline = false;

        $viewerIsStaff = \is_array($this->cuser) && Permissions::can($this->cuser, 'staff.panel');

        if (
            ($this->user['enabled'] ?? 'no') === 'yes' &&
            ($this->user['status'] ?? '') === 'confirmed' &&
            ($this->user['privacy'] ?? '') !== 'strong' &&
            $timeDiff <= 900
        ) {
            $isOnline = true;
        } elseif ($viewerIsStaff && $timeDiff <= 900) {
            $isOnline = true;
        }

        if ($asIcon) {
            $status = $isOnline ? 'online' : 'offline';
            return '<span class="avatar-status status-' . $status . ' position-static d-inline-block align-middle" style="--bs-avatar-status-size:.625rem;--bs-avatar-status-border-width:0;" title="' . $status . '" role="img" aria-label="' . ucfirst($status) . '"></span>&nbsp;';
        }

        return $isOnline ? 'Online' : 'Offline';
    }

    /** "5 minutes ago" since the user's last request; empty when unknown or hidden by the strong privacy level. */
    public function lastActive(bool $force = false): string
    {
        $last = (string) ($this->user['last_access'] ?? '');
        if ($last === '' || str_starts_with($last, '0000')) {
            return '';
        }
        $viewerIsStaff = \is_array($this->cuser) && Permissions::can($this->cuser, 'staff.panel');
        if (!$force && ($this->user['privacy'] ?? '') === 'strong' && !$viewerIsStaff) {
            return '';
        }
        return Time::elapsed($last);
    }

    public function useronline(bool $withUrl = false): string
    {
        // Parentheses matter: "." binds tighter than "?:", so the old version dropped the online icon
        return $this->online(true) . "&nbsp;" . ($withUrl ? $this->link() : $this->name(true));
    }

    public function link(): string
    {
        return '<a href="' . $this->url() . '">' . $this->name(true) . '</a>';
    }

    public function url(): string
    {
        $name = $this->name();
        return !empty($name) ? "/user/" . urlencode($name) . "/" : '';
    }

    public function country(): string
    {
        $countryId = (int)($this->user['country'] ?? 0);
        $cachedCountries = Misc::loadCountryList();
        if (\is_array($cachedCountries) && isset($cachedCountries[$countryId])) {
            $c = $cachedCountries[$countryId];
            return '<span class="flag-icon flag-icon-' . htmlspecialchars($c['flagpic'], ENT_QUOTES, 'UTF-8') . '"></span>&nbsp;' . htmlspecialchars($c['name'], ENT_QUOTES, 'UTF-8');
        }

        $res = $this->pdo->run("SELECT name, flagpic FROM countries WHERE id = ? LIMIT 1", [$countryId]);
        if ($res && $res->rowCount() === 1) {
            $arr = $res->fetch(\PDO::FETCH_ASSOC);
            return '<span class="flag-icon flag-icon-' . htmlspecialchars($arr['flagpic'], ENT_QUOTES, 'UTF-8') . '"></span>&nbsp;' . htmlspecialchars($arr['name'], ENT_QUOTES, 'UTF-8');
        }

        return '';
    }

    public function joined(): string
    {
        return Time::elapsed($this->user["added"] ?? '');
    }

    public function dateofbirth(): string
    {
        $age = (string) ($this->user["age"] ?? '');
        return ($age !== '' && !str_starts_with($age, '0000'))
            ? Time::date($age) . " (" . Time::yearsOld($age) . " years old)"
            : '';
    }

    public function isstaff(): string
    {
        return $this->user['staff'] ?? 'no';
    }

    public function userstatus(): string
    {
        return $this->user['status'] ?? '';
    }

    public function usertitle(bool $raw = false): string
    {
        $title = $this->user['title'] ?? '';
        if (empty($title)) {
            return '';
        }

        if ($raw) {
            return $title;
        }

        $prefix = $this->role['prefix'] ?? '';
        $suffix = $this->role['suffix'] ?? '';

        return $prefix . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . $suffix;
    }

    public function email(): string
    {
        return $this->user['email'] ?? '';
    }

    public function privacy(): string
    {
        return $this->user['privacy'] ?? 'normal';
    }

    public function acceptPms(): string
    {
        $val = (string) ($this->user['acceptpms'] ?? 'all');
        return in_array($val, ['all', 'friends', 'staff'], true) ? $val : 'all';
    }

    public function wall(bool $formatted = true): string
    {
        $wallStatus = $this->user['wall_status'] ?? '';
        if (empty($wallStatus)) {
            return '';
        }

        return $formatted
            ? ViewFormat::formatContent($wallStatus)
            : htmlspecialchars($wallStatus, ENT_QUOTES, 'UTF-8');
    }

    public function wallUpdated(): string
    {
        $updated = $this->user['wall_status_update'] ?? '';
        return empty($updated) ? '' : Time::timeTag($updated);
    }

    public function avatar(): string
    {
        return empty($this->user['avatar']) ? ($this->config['de_avatar'] ?? '') : htmlspecialchars($this->user['avatar'], ENT_QUOTES, 'UTF-8');
    }

    public function warned(): string
    {
        return $this->user['warned'] ?? '';
    }

    public function lastbrowse(): string
    {
        return $this->user['page'] ?? '';
    }

    public function activated(): string
    {
        return $this->user['enabled'] ?? '';
    }

    public function forumban(): string
    {
        return $this->user['forumbanned'] ?? 'no';
    }

    public function stafflog(): string
    {
        return $this->user['mca'] ?? '';
    }

    public function rankid(): int
    {
        return $this->roleId();
    }

    public function ip(): string
    {
        return $this->user['ip'] ?? '';
    }

    public function blog(): bool
    {
        return ($this->user['blog'] ?? 'no') === 'yes';
    }
}
