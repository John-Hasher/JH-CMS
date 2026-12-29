<?php
declare(strict_types=1);

namespace JH\Maintenance;

use JH\Common\Config;
use JH\DB\Dbexec;

/**
 * Sweeps expired disk-cache entries, stale temp files, inactive guest rows, and expired sessions.
 */
final class MaintenanceService
{
    public static function statusPath(): string
    {
        return rtrim(Config::folder(), '/\\') . '/cache/maintenance_status.json';
    }

    /**
     * @return array{
     *   last_run: string,
     *   duration_ms: float,
     *   disk_cache_purged: int,
     *   temp_files_purged: int,
     *   widgets_purged: int,
     *   guests_purged: int,
     *   sessions_purged: int,
     *   audit_purged: int
     * }
     */
    public static function run(?Dbexec $db = null): array
    {
        $start = microtime(true);
        $root = rtrim(Config::folder(), '/\\');
        $now = time();

        $cacheDir = rtrim($root, '/\\') . '/' . trim((string) (Config::SITECONFIG['cache_dir'] ?? 'cache/'), '/\\');
        $diskCachePurged = self::purgeExpiredDiskCache($cacheDir . '/diskcache', $now);
        $tempFilesPurged = 0;
        foreach ([$cacheDir . '/config', $cacheDir . '/router', $cacheDir . '/trans'] as $sub) {
            $tempFilesPurged += self::purgeStaleTempFiles($sub, $now - 86400);
        }

        $guestsPurged = 0;
        $sessionsPurged = 0;
        $auditPurged = 0;
        $db ??= new Dbexec();
        try {
            $stmt = $db->run('DELETE FROM guests WHERE last_activity < NOW() - INTERVAL 15 MINUTE');
            if ($stmt instanceof \PDOStatement) {
                $guestsPurged = $stmt->rowCount();
            }
        } catch (\Throwable) {
        }
        try {
            $stmt = $db->run('DELETE FROM user_sessions WHERE last_seen < ?', [$now - (30 * 86400)]);
            if ($stmt instanceof \PDOStatement) {
                $sessionsPurged = $stmt->rowCount();
            }
        } catch (\Throwable) {
        }
        try {
            $stmt = $db->run('DELETE FROM staff_audit WHERE created_at < NOW() - INTERVAL 180 DAY');
            if ($stmt instanceof \PDOStatement) {
                $auditPurged = $stmt->rowCount();
            }
        } catch (\Throwable) {
        }

        $widgetsPurged = self::purgeOrphanedWidgets($root . '/cache/widget', $now - (30 * 86400), $db);

        $result = [
            'last_run'          => gmdate('Y-m-d H:i:s') . ' UTC',
            'duration_ms'       => round((microtime(true) - $start) * 1000, 1),
            'disk_cache_purged' => $diskCachePurged,
            'temp_files_purged' => $tempFilesPurged,
            'widgets_purged'    => $widgetsPurged,
            'guests_purged'     => $guestsPurged,
            'sessions_purged'   => $sessionsPurged,
            'audit_purged'      => $auditPurged,
        ];

        $statusFile = self::statusPath();
        $dir = \dirname($statusFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            @file_put_contents($statusFile, $json, LOCK_EX);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function lastStatus(): ?array
    {
        $file = self::statusPath();
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return \is_array($decoded) ? $decoded : null;
    }

    private static function purgeExpiredDiskCache(string $dir, int $now): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            $raw = @file_get_contents($path);
            if (!is_string($raw) || $raw === '') {
                continue;
            }
            $payload = self::decodeDiskPayload($raw);
            if (!\is_array($payload) || !isset($payload['expires_at'])) {
                continue;
            }
            $exp = (int) $payload['expires_at'];
            if ($exp > 0 && $now > $exp && @unlink($path)) {
                $count++;
            }
        }
        return $count;
    }

    private static function decodeDiskPayload(string $raw): mixed
    {
        if (str_starts_with($raw, 'zst:') && \function_exists('zstd_uncompress')) {
            $dec = @zstd_uncompress(substr($raw, 4));
            if (\is_string($dec)) {
                $raw = $dec;
            }
        }
        if (str_starts_with($raw, 'igb:') && \function_exists('igbinary_unserialize')) {
            return @igbinary_unserialize(substr($raw, 4));
        }
        return @unserialize($raw, ['allowed_classes' => false]);
    }

    private static function purgeStaleTempFiles(string $cacheDir, int $cutoff): int
    {
        if (!is_dir($cacheDir)) {
            return 0;
        }
        $count = 0;
        $it = new \DirectoryIterator($cacheDir);
        foreach ($it as $file) {
            if ($file->isDot() || !$file->isFile()) {
                continue;
            }
            $name = $file->getFilename();
            if (!str_starts_with($name, 'tmp_') && !str_starts_with($name, 'env_') && !str_starts_with($name, 'named_')) {
                continue;
            }
            $mtime = $file->getMTime();
            if ($mtime > 0 && $mtime < $cutoff && @unlink($file->getPathname())) {
                $count++;
            }
        }
        return $count;
    }

    private static function purgeOrphanedWidgets(string $widgetDir, int $maxAgeCutoff, Dbexec $db): int
    {
        if (!is_dir($widgetDir)) {
            return 0;
        }
        $files = @scandir($widgetDir);
        if (!\is_array($files)) {
            return 0;
        }

        $candidates = [];
        $torrentIds = [];
        foreach ($files as $name) {
            if (!preg_match('/^t(\d+)(?:[._-].*)?\.(?:png|lock)$/', $name, $m)) {
                continue;
            }
            $tid = (int) $m[1];
            $path = $widgetDir . '/' . $name;
            if (!is_file($path)) {
                continue;
            }
            $candidates[] = ['path' => $path, 'tid' => $tid, 'mtime' => (int) (@filemtime($path) ?: 0)];
            if ($tid > 0) {
                $torrentIds[$tid] = $tid;
            }
        }

        if ($candidates === []) {
            return 0;
        }

        $existing = [];
        if ($torrentIds !== []) {
            foreach (array_chunk(array_values($torrentIds), 500) as $chunk) {
                try {
                    $placeholders = implode(',', array_fill(0, \count($chunk), '?'));
                    $rows = $db->run(
                        "SELECT id FROM torrents WHERE id IN ($placeholders) AND del = 'no'",
                        $chunk,
                        'ALL'
                    ) ?: [];
                    foreach ($rows as $row) {
                        $existing[(int) $row['id']] = true;
                    }
                } catch (\Throwable) {
                    // On DB error, fall back to age-based pruning only
                    foreach ($chunk as $id) {
                        $existing[$id] = true;
                    }
                }
            }
        }

        $count = 0;
        foreach ($candidates as $c) {
            $orphaned = !isset($existing[$c['tid']]);
            $expired = $c['mtime'] > 0 && $c['mtime'] < $maxAgeCutoff;
            if (($orphaned || $expired) && @unlink($c['path'])) {
                $count++;
            }
        }
        return $count;
    }
}
