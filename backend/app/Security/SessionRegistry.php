<?php
declare(strict_types=1);

namespace JH\Security;

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Init\Init;
use JH\Network\GeoIp;

/**
 * Tracks active authenticated sessions per user in Redis (primary) with a MySQL fallback
 * so members can inspect active sessions and revoke individual or all other sessions.
 */
final class SessionRegistry
{
    public static function sidHash(string $sid): string
    {
        return hash('sha256', $sid);
    }

    private static function ttlSeconds(): int
    {
        $sitol = (int) (Config::siteConfig()['sitol'] ?? 3600);
        return max(86400, $sitol);
    }

    private static function redisUserKey(int $uid, string $prefix): string
    {
        return $prefix . 'user_sessions:' . $uid;
    }

    public static function register(int $uid, string $sid, string $ip, string $ua, ?string $previousSid = null): void
    {
        if ($uid <= 0 || $sid === '') {
            return;
        }
        if ($previousSid !== null && $previousSid !== '' && $previousSid !== $sid) {
            self::remove($uid, $previousSid);
        }

        $now = time();
        $ttl = self::ttlSeconds();
        $sidHash = self::sidHash($sid);
        $cleanUa = mb_substr(trim($ua), 0, 255);
        $cleanIp = mb_substr(trim($ip), 0, 45);

        try {
            $cache = Init::cache();
            $redis = $cache->redisObj();
            if ($redis instanceof \Redis) {
                $rKey = self::redisUserKey($uid, $cache->prefix);
                $existingRaw = $redis->hGet($rKey, $sidHash);
                $createdAt = $now;
                if (\is_string($existingRaw) && $existingRaw !== '') {
                    $existing = json_decode($existingRaw, true);
                    if (\is_array($existing) && !empty($existing['created_at'])) {
                        $createdAt = (int) $existing['created_at'];
                    }
                }
                $payload = json_encode([
                    'sid'        => $sid,
                    'ip'         => $cleanIp,
                    'ua'         => $cleanUa,
                    'created_at' => $createdAt,
                    'last_seen'  => $now,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                if ($payload !== false) {
                    $redis->hSet($rKey, $sidHash, $payload);
                    $redis->expire($rKey, $ttl);
                }
            }
        } catch (\Throwable) {
        }

        try {
            (new Dbexec(true))->run(
                'INSERT INTO user_sessions (sid_hash, user_id, session_id, ip, user_agent, created_at, last_seen)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE ip = VALUES(ip), user_agent = VALUES(user_agent), last_seen = VALUES(last_seen)',
                [$sidHash, $uid, $sid, $cleanIp, $cleanUa, $now, $now],
                'STATUS'
            );
        } catch (\Throwable) {
        }
    }

    public static function touch(int $uid, string $sid, string $ip, string $ua): void
    {
        self::register($uid, $sid, $ip, $ua);
    }

    /**
     * @return list<array{id: string, ip: string, flag_html: string, device: string, user_agent: string, created_at: int, last_seen: int, is_current: bool}>
     */
    public static function listForUser(int $uid, string $currentSid): array
    {
        if ($uid <= 0) {
            return [];
        }

        $now = time();
        $cutoff = $now - self::ttlSeconds();
        $currentHash = $currentSid !== '' ? self::sidHash($currentSid) : '';
        $entries = [];

        try {
            $cache = Init::cache();
            $redis = $cache->redisObj();
            if ($redis instanceof \Redis) {
                $rKey = self::redisUserKey($uid, $cache->prefix);
                $all = $redis->hGetAll($rKey);
                if (\is_array($all)) {
                    $expired = [];
                    foreach ($all as $hash => $raw) {
                        $decoded = \is_string($raw) ? json_decode($raw, true) : null;
                        if (!\is_array($decoded) || (int) ($decoded['last_seen'] ?? 0) < $cutoff) {
                            $expired[] = (string) $hash;
                            continue;
                        }
                        $entries[(string) $hash] = [
                            'ip'         => (string) ($decoded['ip'] ?? ''),
                            'ua'         => (string) ($decoded['ua'] ?? ''),
                            'created_at' => (int) ($decoded['created_at'] ?? $now),
                            'last_seen'  => (int) ($decoded['last_seen'] ?? $now),
                        ];
                    }
                    if ($expired !== []) {
                        $redis->hDel($rKey, ...$expired);
                    }
                }
            }
        } catch (\Throwable) {
        }

        if ($entries === []) {
            try {
                $db = new Dbexec(true);
                $db->run('DELETE FROM user_sessions WHERE user_id = ? AND last_seen < ?', [$uid, $cutoff], 'STATUS');
                $rows = $db->run(
                    'SELECT sid_hash, ip, user_agent, created_at, last_seen FROM user_sessions WHERE user_id = ? ORDER BY last_seen DESC LIMIT 50',
                    [$uid],
                    'ALL'
                ) ?: [];
                foreach ($rows as $row) {
                    $entries[(string) $row['sid_hash']] = [
                        'ip'         => (string) ($row['ip'] ?? ''),
                        'ua'         => (string) ($row['user_agent'] ?? ''),
                        'created_at' => (int) ($row['created_at'] ?? $now),
                        'last_seen'  => (int) ($row['last_seen'] ?? $now),
                    ];
                }
            } catch (\Throwable) {
            }
        }

        $out = [];
        foreach ($entries as $hash => $meta) {
            $ip = $meta['ip'];
            $ua = $meta['ua'];
            $out[] = [
                'id'         => $hash,
                'ip'         => $ip,
                'flag_html'  => $ip !== '' ? GeoIp::flagHtml($ip) : '',
                'device'     => self::describeAgent($ua),
                'user_agent' => $ua,
                'created_at' => $meta['created_at'],
                'last_seen'  => $meta['last_seen'],
                'is_current' => $currentHash !== '' && hash_equals($currentHash, $hash),
            ];
        }

        usort($out, static function (array $a, array $b): int {
            if ($a['is_current'] !== $b['is_current']) {
                return $a['is_current'] ? -1 : 1;
            }
            return $b['last_seen'] <=> $a['last_seen'];
        });

        return $out;
    }

    public static function revokeOne(int $uid, string $sidHash): bool
    {
        if ($uid <= 0 || preg_match('/\A[a-f0-9]{64}\z/', $sidHash) !== 1) {
            return false;
        }

        $targetSid = null;
        $found = false;
        $ttl = self::ttlSeconds();

        try {
            $cache = Init::cache();
            $redis = $cache->redisObj();
            if ($redis instanceof \Redis) {
                $rKey = self::redisUserKey($uid, $cache->prefix);
                $raw = $redis->hGet($rKey, $sidHash);
                if (\is_string($raw) && $raw !== '') {
                    $found = true;
                    $decoded = json_decode($raw, true);
                    if (\is_array($decoded) && !empty($decoded['sid'])) {
                        $targetSid = (string) $decoded['sid'];
                    }
                    $redis->hDel($rKey, $sidHash);
                }
                if ($targetSid !== null && $targetSid !== '') {
                    $redis->unlink($cache->prefix . 'sess_' . $targetSid);
                }
            }
        } catch (\Throwable) {
        }

        try {
            $db = new Dbexec(true);
            $row = $db->run(
                'SELECT session_id FROM user_sessions WHERE user_id = ? AND sid_hash = ? LIMIT 1',
                [$uid, $sidHash],
                'FETCH'
            );
            if (\is_array($row)) {
                $found = true;
                if ($targetSid === null && !empty($row['session_id'])) {
                    $targetSid = (string) $row['session_id'];
                }
                $db->run('DELETE FROM user_sessions WHERE user_id = ? AND sid_hash = ?', [$uid, $sidHash], 'STATUS');
            }
        } catch (\Throwable) {
        }

        if ($found) {
            try {
                Init::cache()->set('revoked_sid_' . $sidHash, 1, $ttl);
            } catch (\Throwable) {
            }
        }

        return $found;
    }

    public static function revokeOthers(int $uid, string $currentSid): int
    {
        if ($uid <= 0) {
            return 0;
        }
        $currentHash = $currentSid !== '' ? self::sidHash($currentSid) : '';
        $ttl = self::ttlSeconds();
        $toRevoke = [];

        try {
            $cache = Init::cache();
            $redis = $cache->redisObj();
            if ($redis instanceof \Redis) {
                $rKey = self::redisUserKey($uid, $cache->prefix);
                $all = $redis->hGetAll($rKey);
                if (\is_array($all)) {
                    foreach ($all as $hash => $raw) {
                        if ($currentHash !== '' && hash_equals($currentHash, (string) $hash)) {
                            continue;
                        }
                        $decoded = \is_string($raw) ? json_decode($raw, true) : null;
                        $toRevoke[(string) $hash] = \is_array($decoded) ? (string) ($decoded['sid'] ?? '') : '';
                    }
                    if ($toRevoke !== []) {
                        $redis->hDel($rKey, ...array_keys($toRevoke));
                        $sessKeys = [];
                        foreach ($toRevoke as $sid) {
                            if ($sid !== '') {
                                $sessKeys[] = $cache->prefix . 'sess_' . $sid;
                            }
                        }
                        if ($sessKeys !== []) {
                            $redis->unlink($sessKeys);
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }

        try {
            $db = new Dbexec(true);
            $rows = $db->run('SELECT sid_hash, session_id FROM user_sessions WHERE user_id = ?', [$uid], 'ALL') ?: [];
            foreach ($rows as $row) {
                $hash = (string) ($row['sid_hash'] ?? '');
                if ($hash === '' || ($currentHash !== '' && hash_equals($currentHash, $hash))) {
                    continue;
                }
                $toRevoke[$hash] = (string) ($row['session_id'] ?? '');
            }
            if ($currentHash !== '') {
                $db->run('DELETE FROM user_sessions WHERE user_id = ? AND sid_hash <> ?', [$uid, $currentHash], 'STATUS');
            } else {
                $db->run('DELETE FROM user_sessions WHERE user_id = ?', [$uid], 'STATUS');
            }
        } catch (\Throwable) {
        }

        foreach (array_keys($toRevoke) as $hash) {
            try {
                Init::cache()->set('revoked_sid_' . $hash, 1, $ttl);
            } catch (\Throwable) {
            }
        }

        return \count($toRevoke);
    }

    public static function remove(int $uid, string $sid): void
    {
        if ($uid <= 0 || $sid === '') {
            return;
        }
        $sidHash = self::sidHash($sid);

        try {
            $cache = Init::cache();
            $redis = $cache->redisObj();
            if ($redis instanceof \Redis) {
                $redis->hDel(self::redisUserKey($uid, $cache->prefix), $sidHash);
            }
        } catch (\Throwable) {
        }

        try {
            (new Dbexec(true))->run('DELETE FROM user_sessions WHERE user_id = ? AND sid_hash = ?', [$uid, $sidHash], 'STATUS');
        } catch (\Throwable) {
        }
    }

    public static function isRevoked(string $sid): bool
    {
        if ($sid === '') {
            return false;
        }
        try {
            return Init::cache()->get('revoked_sid_' . self::sidHash($sid)) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function describeAgent(string $ua): string
    {
        $ua = trim($ua);
        if ($ua === '') {
            return 'Unknown device';
        }

        try {
            if (class_exists(\donatj\UserAgent\UserAgentParser::class)) {
                $parsed = (new \donatj\UserAgent\UserAgentParser())->parse($ua);
                $browser = trim((string) ($parsed->browser() ?? ''));
                $version = trim((string) ($parsed->browserVersion() ?? ''));
                $platform = trim((string) ($parsed->platform() ?? ''));

                if ($browser !== '' && $version !== '') {
                    // Keep major.minor for clean display (e.g. Chrome 132.0 -> Chrome 132)
                    $parts = explode('.', $version);
                    $shortVer = ($parts[1] ?? '0') === '0' ? $parts[0] : ($parts[0] . '.' . $parts[1]);
                    $browser .= ' ' . $shortVer;
                }
                if ($browser !== '' && $platform !== '') {
                    return "{$browser} on {$platform}";
                }
                if ($browser !== '') {
                    return $browser;
                }
                if ($platform !== '') {
                    return "Browser on {$platform}";
                }
            }
        } catch (\Throwable) {
        }

        $browser = match (true) {
            str_contains($ua, 'Edg/')     => 'Edge',
            str_contains($ua, 'OPR/'), str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/')  => 'Chrome',
            str_contains($ua, 'Safari/')  => 'Safari',
            default                       => 'Browser',
        };
        $os = match (true) {
            str_contains($ua, 'Windows')   => 'Windows',
            str_contains($ua, 'Android')   => 'Android',
            str_contains($ua, 'iPhone'), str_contains($ua, 'iPad') => 'iOS',
            str_contains($ua, 'Mac OS X')  => 'macOS',
            str_contains($ua, 'Linux')     => 'Linux',
            default                        => 'Unknown OS',
        };
        return "{$browser} on {$os}";
    }
}
