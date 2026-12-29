<?php
declare(strict_types=1);
namespace JH\Init;
use JH\Http;
use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Auth\Auth;
use JH\Network\Network as N;
use JH\Misc\Misc;
use JH\Common\Time;
use JH\Cache\Cache;
use JH\Security\SessionGuard;
use JH\Log;
use JH\User\AccountControl;

class Init
{

private static mixed $cache = null;

private const REFRESH_SECONDS = 60;
private const AUTH_STATE_TTL = 60;

/** How often (seconds) last_access / ip / page are written. */
private const TOUCH_SECONDS = 60;

private const BAN_CACHE_KEY = 'ban_ranges';
private const BAN_CACHE_TTL = 300;

/** Columns that must not be kept in the session (password hash, secrets...). */
private const SESSION_HIDDEN_FIELDS = ['password', 'secret', 'editsecret', 'passkey', 'utoken', 'stafflog'];

/** @var array<int, array{0:string,1:string}>|null ban ranges as [firstHex, lastHex], built once per request */
private static ?array $banRanges = null;

public static function cache():Cache
{
    if (!self::$cache) {
        self::$cache = new Cache();
    }
    return self::$cache;
}

/** Invalidate the cached user auth/revocation state so bans, role changes, or logouts apply immediately. */
public static function invalidateAuthState(int $uid): void
{
    if ($uid <= 0) {
        return;
    }
    try {
        $cache = self::cache();
        if ($cache->type === 'redis' || $cache->type === 'memcached') {
            $cache->delete('auth_state_' . $uid);
        }
    } catch (\Throwable) {
    }
}

public static function checkOrigin(): void
{
    $config = Config::siteConfig();
    $allowedOrigin = rtrim((string) $config['SITEURL'], '/');
    $origin = HTTP::origin();

    // Enforce matching origin; return a 403 Forbidden status code on failure
    if ($origin && rtrim((string) $origin, '/') !== $allowedOrigin) {
        HTTP::json(["status" => "0", "error" => "Invalid origin"], 403);
    }
}

/**
 * Validates Origin and the session-bound X-AJAX-Token header for authenticated AJAX writes.
 */
public static function verifyAjaxCsrf(): void
{
    self::checkOrigin();
    $expected = Auth::getAToken();
    $provided = (string) ($_SERVER['HTTP_X_AJAX_TOKEN'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? Http::post('_token', ''));
    if (!\is_string($expected) || $expected === '' || $expected === '0' || $provided === '' || !hash_equals($expected, $provided)) {
        HTTP::json(["status" => "0", "error" => \JH\Language::service()->trans('csrf.expiry', [], 'common')], 403);
    }
}

public static function dbConn(): void
{
    $site_config = Config::siteConfig();
    $db          = new Dbexec();   // one object, passed on to userLogin()

    // 1. Output buffering (compression is handled by Nginx/Apache/CDN rather than PHP ob_gzhandler)
    if (!ob_get_level()) {
        ob_start();
    }

    self::userLogin($db); // populates the session user if authenticated

    if (HTTP::getSession('CURUSER') === null) {
        if (Http::isSessionStarted() || Http::hasSessionCookie()) {
            Http::setSession('CURUSER', Config::guests());
        } else {
            Http::setEphemeral('CURUSER', Config::guests());
        }
    }

    // 2. Language & locale: the languages table is only read when the user's language changed
    $curuser = HTTP::getSession('CURUSER');
    $isUser  = \is_array($curuser) && (int) ($curuser['id'] ?? 0) > 0;
    $lng     = null;
    if ($isUser && !empty($curuser['language'])) {
        $lng = (string) $curuser['language'];
    } elseif (!$isUser) {
        $cookieLng = Http::getPreferenceCookie('site_lang', '');
        if ($cookieLng !== '' && ctype_digit($cookieLng)) {
            foreach (\JH\Language::available() as $avail) {
                if ((string) $avail['id'] === $cookieLng) {
                    $lng = $cookieLng;
                    break;
                }
            }
        }
    }
    if ($lng === null || $lng === '') {
        $lng = (string) ($site_config['default_language'] ?? 1);
    }

    if (HTTP::getSession('locale') === null || HTTP::getSession('locale_lng') !== $lng) {
        $resolvedLocale = null;
        foreach (\JH\Language::available() as $avail) {
            if ((string) $avail['id'] === $lng) {
                $resolvedLocale = $avail['locale'];
                break;
            }
        }
        if ($resolvedLocale === null) {
            $row = $db->run("SELECT locale FROM languages WHERE id = ?", [$lng], "FETCH");
            $resolvedLocale = $row['locale'] ?? 'en';
        }
        if ($isUser || Http::isSessionStarted() || Http::hasSessionCookie()) {
            Http::setSession('locale', $resolvedLocale);
            Http::setSession('locale_lng', $lng);
        } else {
            Http::setEphemeral('locale', $resolvedLocale);
            Http::setEphemeral('locale_lng', $lng);
        }
    }

    Time::setLocale();
}

public static function userLogin(?Dbexec $db = null): void
{
    $db ??= new Dbexec();

    // 1. IP checks
    $ip = N::getIP();
    if (empty($ip) || self::isBanned($ip, $db)) {
        self::forbid();
    }

    // 2. Guests: nothing else to do
    $uid = HTTP::getSession('uid');
    if (HTTP::getSession('logged') === null && $uid === null) {
        if (Http::isSessionStarted() || Http::hasSessionCookie()) {
            HTTP::session()->remove('CURUSER');
        } else {
            Http::removeEphemeral('CURUSER');
        }
        self::addGuest($ip);
        return;
    }

    // 3. The guard runs on every request, as before
    if (!SessionGuard::validate()) {
        self::dropSession($ip);
        return;
    }

    $now  = time();
    $user = HTTP::getSession('CURUSER');

    // 4. Re-read the user row only when the cached copy is older than REFRESH_SECONDS.
    //    To force a refresh after the user changes something, call HTTP::setSession('urefresh', 0).
    $fresh = \is_array($user)
        && (int) ($user['id'] ?? 0) === (int) $uid
        && ($now - (int) HTTP::getSession('urefresh')) < self::REFRESH_SECONDS;

    if ($fresh) {
        // Immediate revocation & role change check on every authenticated request
        $uidInt = (int) $uid;
        $cache = self::cache();
        $useStateCache = $cache->type === 'redis' || $cache->type === 'memcached';
        $stateKey = 'auth_state_' . $uidInt;
        $state = null;
        if ($useStateCache) {
            $cachedState = $cache->get($stateKey);
            if (\is_array($cachedState)) {
                $state = $cachedState;
            }
        }
        if ($state === null) {
            $state = $db->run(
                "SELECT u.enabled, u.status, u.deleted, u.banned, u.ban_until, u.class, a.token AS utoken
                   FROM users u
                   LEFT JOIN auth a ON u.id = a.id
                  WHERE u.id = ?",
                [$uid],
                "FETCH"
            );
            if ($useStateCache && \is_array($state)) {
                $cache->set($stateKey, $state, self::AUTH_STATE_TTL);
            }
        }
        if (!$state
            || ($state['enabled'] ?? 'no') !== 'yes'
            || ($state['status'] ?? '') !== 'confirmed'
            || !self::tokenOk(HTTP::getSession('utoken'), $state['utoken'] ?? null)
            || (int) ($state['deleted'] ?? 0) === 1
            || AccountControl::banActive($state)) {
            if ($useStateCache) {
                $cache->delete($stateKey);
            }
            self::dropSession($ip);
            return;
        }
        if ((int) ($state['class'] ?? 0) !== (int) ($user['class'] ?? 0)) {
            $fresh = false;
        }
    }

    if (!$fresh) {
        $row = $db->run(
            "SELECT u.*, a.token AS utoken
             FROM users u
             LEFT JOIN auth a ON u.id = a.id
             WHERE u.id = ? AND u.enabled = 'yes' AND u.status = 'confirmed'",
            [$uid],
            "FETCH"
        );

        if (!$row || !self::tokenOk(HTTP::getSession('utoken'), $row['utoken'] ?? null)
            || (int) ($row['deleted'] ?? 0) === 1 || AccountControl::banActive($row)) {
            self::dropSession($ip);
            return;
        }

        $rowToken = $row['utoken'] ?? null;

        foreach (self::SESSION_HIDDEN_FIELDS as $field) {
            unset($row[$field]);
        }

        HTTP::setSession('CURUSER', $row);
        HTTP::setSession('urefresh', $now);
        $user = $row;
        try {
            $cache = self::cache();
            if ($cache->type === 'redis' || $cache->type === 'memcached') {
                $cache->set('auth_state_' . (int) $uid, [
                    'enabled'   => $row['enabled'] ?? 'no',
                    'status'    => $row['status'] ?? '',
                    'deleted'   => $row['deleted'] ?? 0,
                    'banned'    => $row['banned'] ?? 0,
                    'ban_until' => $row['ban_until'] ?? null,
                    'class'     => $row['class'] ?? 0,
                    'utoken'    => $rowToken,
                ], self::AUTH_STATE_TTL);
            }
        } catch (\Throwable) {
        }
    }

    // 5. Write "last seen" at most once per TOUCH_SECONDS instead of on every page view
    if (($now - (int) HTTP::getSession('utouch')) >= self::TOUCH_SECONDS) {
        $db->run(
            "UPDATE users SET last_access = ?, ip = ?, page = ? WHERE id = ?",
            [Time::datetimeNow(), $ip, Misc::where($user['id'], false), $user['id']],
            "STATUS"
        );
        \JH\Security\SessionRegistry::touch(
            (int) $user['id'],
            HTTP::session()->getId(),
            $ip,
            (string) HTTP::request()->headers->get('User-Agent', '')
        );
        HTTP::setSession('utouch', $now);
    }

    if (($now - (int) HTTP::getSession('ltime')) >= self::TOUCH_SECONDS) {
        HTTP::setSession('ltime', $now);
    }

    try {
        AccountControl::logRequest((int) $user['id']);   // only stores a row for watched users
    } catch (\Throwable) {
    }
}
/** Log the session out and continue as a guest. */
private static function dropSession(string $ip): void
{
    Auth::logoutCookie();
    HTTP::session()->invalidate();
    self::addGuest($ip);
}

/**
 * Session token vs database token. hash_equals() is timing-safe.
 * Users without an auth row (null token) behave exactly as before: they pass only with a null session token.
 */
private static function tokenOk(mixed $sessionToken, mixed $dbToken): bool
{
    if (!\is_string($sessionToken) || !\is_string($dbToken) || $sessionToken === '' || $dbToken === '') {
        return false;
    }
    return hash_equals($dbToken, $sessionToken);
}

/** The 403 page. Built only when it is needed (before, three translations were looked up on every request). */
private static function forbid(): never
{
    $lang  = \JH\Language::service();
    $title = htmlspecialchars($lang->trans('forbidden.title', [], 'error'), ENT_QUOTES, 'UTF-8');
    $msg   = htmlspecialchars($lang->trans('access.denied', [], 'error'), ENT_QUOTES, 'UTF-8');

    HTTP::response("<html><head><title>{$title}</title></head><body><h1>{$title}</h1>{$msg}</body></html>", 403);
    exit;
}

/* ------------------------------------------------------------------ */
/* IP bans                                                             */
/* ------------------------------------------------------------------ */

/**
 * Hex form of an IP address, or null if it is not valid. IPv4 gives 8 hex characters, IPv6 gives 32,
 * so two addresses of the same family can be compared with strcmp() (no bcmath needed).
 * An IPv4-mapped IPv6 address (::ffff:1.2.3.4) counts as the IPv4 address.
 */
private static function ipHex(string $ip): ?string
{
    $bin = @inet_pton(trim($ip));
    if ($bin === false) {
        return null;
    }
    if (\strlen($bin) === 16 && str_starts_with($bin, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
        $bin = substr($bin, 12);
    }
    return bin2hex($bin);
}

/** All ban ranges, read from the database at most once per BAN_CACHE_TTL seconds (and once per request). */
private static function banRanges(Dbexec $db): array
{
    if (self::$banRanges !== null) {
        return self::$banRanges;
    }

    $cache  = \JH\Init\Init::cache();
    $cached = $cache->Get(self::BAN_CACHE_KEY);
    if (\is_array($cached) && isset($cached['r'])) {
        return self::$banRanges = $cached['r'];
    }

    $ranges = [];
    $res    = $db->run("SELECT first, last FROM bans");
    while ($row = $res->fetch(\PDO::FETCH_ASSOC)) {
        $first = self::ipHex((string) $row['first']);
        $last  = self::ipHex((string) $row['last']);

        // skip broken rows, mixed IPv4/IPv6 ranges and reversed ranges
        if ($first !== null && $last !== null && \strlen($first) === \strlen($last) && strcmp($first, $last) <= 0) {
            $ranges[] = [$first, $last];
        }
    }

    // wrapped in an array so "no bans" is still a cache hit and not a miss
    $cache->set(self::BAN_CACHE_KEY, ['r' => $ranges], self::BAN_CACHE_TTL);

    return self::$banRanges = $ranges;
}
 // When an admin adds or removes a ban, clear the cache so it takes effect at once:
//     \JH\Init\Init::cache()->reset('ban_ranges');
private static function isBanned(string $ip, Dbexec $db): bool
{
    $hex = self::ipHex($ip);
    if ($hex === null) {
        return false;
    }

    foreach (self::banRanges($db) as [$first, $last]) {
        if (\strlen($first) === \strlen($hex) && strcmp($hex, $first) >= 0 && strcmp($hex, $last) <= 0) {
            return true;
        }
    }
    return false;
}
private static function addGuest(string $ip):void
{
    if (\JH\Security\BotDetector::isBot()) {
        return;
    }
    $config = Config::siteConfig();
    if($config['record_guest']){
        if($config['record_guest_type']=='redis'){
            $redis = self::cache();
            if($redis->redisObj() != false){
                    $currentTime = Time();
                    $redisKey = 'online_guests';
                    $redis->redisObj()->zAdd($redisKey, $currentTime, $ip);
                    $fiveMinutesAgo = $currentTime - 300;
                    $redis->redisObj()->zRemRangeByScore($redisKey, '-inf', (string) $fiveMinutesAgo);
            }
        }else{
            $db = new Dbexec();
            $db->run("INSERT INTO guests (ip, last_activity) VALUES (?, NOW()) ON DUPLICATE KEY UPDATE last_activity = NOW()",[$ip]);
            // Clean up inactive guests probabilistically (~2% of hits) to avoid table lock contention on every request
            if (random_int(1, 50) === 1) {
                $db->run("DELETE FROM guests WHERE last_activity < NOW() - INTERVAL 5 MINUTE");
            }
        }
    }
}
public static function guestCount():int
{
    $config = Config::siteConfig();
    $count = 0;
    if($config['record_guest']){
        if($config['record_guest_type']=='redis'){
            $redis = self::cache();
            if($redis->redisObj() != false){
                $count = $redis->redisObj()->zcard('online_guests');
            }
        }else{
            $count = new Dbexec()->run("SELECT COUNT(*) FROM guests",NULL,'COUNT');
        }
    }
    return (int)$count;
}
public static function loggedIn(bool $s = false): void
{
    $currUser = HTTP::getSession('CURUSER');
    $userId = isset($currUser['id']) ? (int)$currUser['id'] : 0;
    if ($userId <= 0) {
        if ($s) {
            HTTP::json(['status' => '0', 'error' => 'Authentication required'], 401);
        } else {
            $currUri = HTTP::request()->getRequestUri();
            $rUrl = '/login/?r=' . urlencode($currUri);
            HTTP::redirect($rUrl);
            exit;
        }
    }
}

public static function activeUser():object|bool
{
    $currentUser = HTTP::getSession('CURUSER');
    return ($currentUser && ($currentUser['id'] ?? 0) > 0)?new \JH\User\User("id",$currentUser['id']):false;
}

public static function microtimeFloat():float
{
    return microtime(true);
}

public static function getToken(): bool|string
{
    return Auth::getAToken();
}

}
