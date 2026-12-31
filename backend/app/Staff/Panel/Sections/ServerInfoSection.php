<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Init\Init;
use JH\Language;
use JH\Push\PushService;
use JH\Search\Search;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use JH\Torrent\ScrapeQueue;

final class ServerInfoSection extends Section
{
    private const array EXTENSIONS = [
        'pdo',
        'pdo_mysql',
        'mbstring',
        'curl',
        'openssl',
        'intl',
        'fileinfo',
        'gd',
        'imagick',
        'zip',
        'gmp',
        'bcmath',
        'redis',
        'igbinary',
        'memcached',
        'apcu',
        'sockets',
        'sodium',
        'zlib',
        'xml',
    ];

    public function key(): string
    {
        return 'server-info';
    }

    public function title(): string
    {
        return Language::service()->trans('serverinfo.title', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-hdd-stack-fill';
    }

    public function order(): int
    {
        return 80;
    }

    public function permission(): string
    {
        return 'staff.server.info';
    }

    public function permissions(): array
    {
        return [
            $this->permission() => Language::service()->trans('serverinfo.permission', [], 'staff'),
        ];
    }

    public function group(): string
    {
        return Language::service()->trans('group.operations', [], 'staff');
    }

    public function description(): string
    {
        return Language::service()->trans('serverinfo.description', [], 'staff');
    }

    public function summary(Context $ctx): ?string
    {
        $cacheType = strtolower(trim((string) (Config::siteConfig()['cache_type'] ?? 'disk')));
        $driver = 'MySQL';
        try {
            $version = (string) $ctx->db->run('SELECT VERSION()', null, 'COUNT');
            if ($version !== '') {
                $driver = stripos($version, 'mariadb') !== false ? 'MariaDB' : 'MySQL';
            }
        } catch (\Throwable) {
            $driver = 'SQL';
        }

        return Language::service()->trans('serverinfo.summary', [
            '%php%' => PHP_VERSION,
            '%db%' => $driver,
            '%cache%' => \strtoupper($cacheType),
        ], 'staff');
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'opcache-reset') {
            return $ctx->isPost() ? $this->resetOpcache($ctx) : Result::notFound();
        }
        if ($ctx->action === 'maintenance-run') {
            return $ctx->isPost() ? $this->runMaintenance($ctx) : Result::notFound();
        }
        if ($ctx->action === 'composer-audit') {
            return $ctx->isPost() ? $this->runComposerAudit($ctx) : Result::notFound();
        }
        if ($ctx->action !== null && $ctx->action !== 'list') {
            return Result::notFound();
        }

        $cfg = Config::siteConfig();

        return Result::view('sections/server-info.latte', [
            'sectionTitle' => $this->title(),
            'sectionIcon' => $this->icon(),
            'web' => self::collectWebInfo($cfg),
            'php' => self::collectPhpInfo(),
            'extensions' => self::collectExtensions(),
            'db' => self::collectDatabaseInfo($ctx),
            'cache' => self::collectCacheInfo($cfg),
            'search' => self::collectSearchInfo($ctx),
            'services' => self::collectServicesInfo($ctx, $cfg),
            'storage' => self::collectStorageInfo($cfg),
            'geoip' => \JH\Network\GeoIp::status(),
            'maintenance' => \JH\Maintenance\MaintenanceService::lastStatus(),
            'security' => self::collectSecurityInfo(),
        ]);
    }

    private function runMaintenance(Context $ctx): Result
    {
        $res = \JH\Maintenance\MaintenanceService::run($ctx->db);
        Audit::log($ctx, 'server.maintenance.run', 'maintenance', $res);
        return Result::redirect(
            $ctx->baseUrl,
            sprintf(
                'Maintenance completed in %.1f ms (disk cache: %d, temp: %d, guests: %d, sessions: %d).',
                $res['duration_ms'],
                $res['disk_cache_purged'],
                $res['temp_files_purged'],
                $res['guests_purged'],
                $res['sessions_purged']
            ),
            'success'
        );
    }

    private function runComposerAudit(Context $ctx): Result
    {
        $root = rtrim(Config::folder(), '/\\');
        $composerDir = is_file($root . '/composer.json') ? $root : $root . '/backend';
        $auditFile = $root . '/cache/composer_audit.json';
        $cmd = 'composer audit --working-dir=' . escapeshellarg($composerDir) . ' --format=json --no-interaction';
        $out = [];
        $code = 0;
        @exec($cmd . ' 2>&1', $out, $code);
        $raw = implode("\n", $out);
        $decoded = json_decode($raw, true);
        $advisories = \is_array($decoded['advisories'] ?? null) ? \count($decoded['advisories']) : null;
        $snapshot = [
            'checked_at' => gmdate('Y-m-d H:i:s') . ' UTC',
            'exit_code'  => $code,
            'advisories' => $advisories,
            'summary'    => $advisories === null ? mb_substr(trim($raw), 0, 240) : ($advisories === 0 ? 'No known vulnerabilities' : "{$advisories} advisory package(s) found"),
        ];
        @file_put_contents($auditFile, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}', LOCK_EX);
        Audit::log($ctx, 'server.composer.audit', 'composer', $snapshot);
        return Result::redirect($ctx->baseUrl, 'Composer audit: ' . $snapshot['summary'], $advisories === 0 ? 'success' : 'warning');
    }

    /**
     * @return array<string, mixed>
     */
    private static function collectSecurityInfo(): array
    {
        $root = rtrim(Config::folder(), '/\\');
        $composerPath = is_file($root . '/composer.json') ? $root . '/composer.json' : $root . '/backend/composer.json';
        $composerJson = @json_decode((string) @file_get_contents($composerPath), true);
        $hasRoave = \is_array($composerJson) && isset($composerJson['require-dev']['roave/security-advisories']);
        $hasPhpunit = \is_array($composerJson) && isset($composerJson['require-dev']['phpunit/phpunit']);
        $auditRaw = @file_get_contents($root . '/cache/composer_audit.json');
        $audit = \is_string($auditRaw) ? json_decode($auditRaw, true) : null;

        return [
            'secretBox'       => \JH\Security\SecretBox::status(),
            'sriAssets'       => \JH\Theme\Functions::manifestCount(),
            'roaveAdvisories' => $hasRoave,
            'phpunit'         => $hasPhpunit,
            'audit'           => \is_array($audit) ? $audit : null,
        ];
    }

    private function resetOpcache(Context $ctx): Result
    {
        if (\function_exists('opcache_reset') && @opcache_reset()) {
            Audit::log($ctx, 'server.opcache.reset', 'php:opcache', []);
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('serverinfo.opcache.cleared', [], 'staff')
            );
        }

        return Result::redirect(
            $ctx->baseUrl,
            Language::service()->trans('serverinfo.opcache.unavailable', [], 'staff'),
            'warning'
        );
    }

    /**
     * Collect web server, host OS, timezone, and filesystem disk usage details.
     *
     * @return array<string, mixed>
     */
    private static function collectWebInfo(array $cfg): array
    {
        $root = rtrim(Config::folder(), '/\\') ?: (getcwd() ?: '.');
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

        $diskFree = @disk_free_space($root);
        $diskTotal = @disk_total_space($root);
        $diskUsed = ($diskFree !== false && $diskTotal !== false) ? max(0.0, $diskTotal - $diskFree) : null;
        $diskUsedPct = ($diskUsed !== null && $diskTotal !== false && $diskTotal > 0)
            ? round(($diskUsed / $diskTotal) * 100, 1)
            : null;

        $iniTz = trim((string) \ini_get('date.timezone'));
        $defaultZoneName = $iniTz !== '' ? $iniTz : 'UTC';
        try {
            $defaultZone = new \DateTimeZone($defaultZoneName);
        } catch (\Throwable) {
            $defaultZone = new \DateTimeZone('UTC');
        }
        $serverNow = new \DateTimeImmutable('now', $defaultZone);

        return [
            'software' => (string) ($_SERVER['SERVER_SOFTWARE'] ?? ('PHP ' . PHP_SAPI)),
            'protocol' => (string) ($_SERVER['SERVER_PROTOCOL'] ?? 'CLI'),
            'https' => $https,
            'os' => PHP_OS_FAMILY . ' — ' . \php_uname('s') . ' ' . \php_uname('r') . ' (' . \php_uname('m') . ')',
            'hostname' => (string) (\gethostname() ?: ($_SERVER['SERVER_NAME'] ?? 'localhost')),
            'defaultServerTime' => $serverNow->format('Y-m-d H:i:s T (P)'),
            'defaultServerTz' => $defaultZone->getName(),
            'utcTime' => \gmdate('Y-m-d H:i:s') . ' UTC',
            'appTime' => \date('Y-m-d H:i:s T (P)'),
            'phpTimezone' => \date_default_timezone_get(),
            'siteTimezone' => (string) ($cfg['SITE_TZ'] ?? 'UTC'),
            'appPath' => $root,
            'diskFree' => $diskFree !== false ? self::formatBytes((int) $diskFree) : 'N/A',
            'diskTotal' => $diskTotal !== false ? self::formatBytes((int) $diskTotal) : 'N/A',
            'diskUsedPct' => $diskUsedPct,
        ];
    }

    /**
     * Collect PHP runtime configuration limits and OPcache/JIT metrics.
     *
     * @return array<string, mixed>
     */
    private static function collectPhpInfo(): array
    {
        $opcacheEnabled = false;
        $opcacheAvailable = \function_exists('opcache_get_status');
        $jitEnabled = false;
        $cachedScripts = 0;
        $hitRate = null;
        $memUsed = null;
        $memFree = null;

        if ($opcacheAvailable) {
            try {
                $status = @opcache_get_status(false);
                if (\is_array($status) && !empty($status['opcache_enabled'])) {
                    $opcacheEnabled = true;
                    $jitEnabled = !empty($status['jit']['enabled']);
                    $stats = \is_array($status['opcache_statistics'] ?? null) ? $status['opcache_statistics'] : [];
                    $mem = \is_array($status['memory_usage'] ?? null) ? $status['memory_usage'] : [];
                    $cachedScripts = (int) ($stats['num_cached_scripts'] ?? 0);
                    $hitRate = isset($stats['opcache_hit_rate']) ? round((float) $stats['opcache_hit_rate'], 1) : null;
                    $memUsed = isset($mem['used_memory']) ? self::formatBytes((int) $mem['used_memory']) : null;
                    $memFree = isset($mem['free_memory']) ? self::formatBytes((int) $mem['free_memory']) : null;
                }
            } catch (\Throwable) {
            }
        }

        $displayErrors = (string) \ini_get('display_errors');

        return [
            'version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'zendVersion' => \zend_version(),
            'memoryLimit' => (string) \ini_get('memory_limit'),
            'maxExecutionTime' => (string) \ini_get('max_execution_time') . 's',
            'uploadMaxFilesize' => (string) \ini_get('upload_max_filesize'),
            'postMaxSize' => (string) \ini_get('post_max_size'),
            'maxInputVars' => (string) \ini_get('max_input_vars'),
            'displayErrors' => ($displayErrors === '1' || strtolower($displayErrors) === 'on'),
            'opcacheResetAvailable' => \function_exists('opcache_reset') && $opcacheEnabled,
            'opcacheEnabled' => $opcacheEnabled,
            'jitEnabled' => $jitEnabled,
            'cachedScripts' => $cachedScripts,
            'hitRate' => $hitRate,
            'memUsed' => $memUsed,
            'memFree' => $memFree,
        ];
    }

    /**
     * @return list<array{name: string, loaded: bool}>
     */
    private static function collectExtensions(): array
    {
        $list = [];
        foreach (self::EXTENSIONS as $ext) {
            $list[] = [
                'name' => $ext,
                'loaded' => \extension_loaded($ext),
            ];
        }
        return $list;
    }

    /**
     * Collect SQL server metadata, runtime status variables, and database table size breakdown.
     *
     * @return array<string, mixed>
     */
    private static function collectDatabaseInfo(Context $ctx): array
    {
        $info = [
            'connected' => false,
            'error' => null,
            'latencyMs' => null,
            'version' => 'Unknown',
            'comment' => '',
            'database' => '',
            'charset' => '',
            'collation' => '',
            'sqlMode' => '',
            'serverTime' => 'N/A',
            'systemTimezone' => '',
            'sessionTimezone' => '',
            'maxConnections' => 0,
            'innodbBufferPool' => 'N/A',
            'uptime' => 'N/A',
            'threadsConnected' => 0,
            'threadsRunning' => 0,
            'queries' => 0,
            'slowQueries' => 0,
            'abortedConnects' => 0,
            'tableCount' => 0,
            'estimatedRows' => 0,
            'dataSize' => '0 B',
            'indexSize' => '0 B',
            'totalSize' => '0 B',
            'largestTables' => [],
        ];

        try {
            $start = hrtime(true);
            $ctx->db->run('SELECT 1', null, 'COUNT');
            $info['latencyMs'] = round((hrtime(true) - $start) / 1_000_000, 2);
            $info['connected'] = true;

            $meta = $ctx->db->run(
                'SELECT VERSION() AS ver,
                        @@version_comment AS ver_comment,
                        DATABASE() AS db_name,
                        @@character_set_database AS db_charset,
                        @@collation_database AS db_collation,
                        @@sql_mode AS sql_mode,
                        NOW() AS db_now,
                        @@system_time_zone AS sys_tz,
                        @@time_zone AS session_tz,
                        @@max_connections AS max_connections,
                        @@innodb_buffer_pool_size AS innodb_pool',
                null,
                'FETCH'
            );
            if (\is_array($meta)) {
                $info['version'] = (string) ($meta['ver'] ?? 'Unknown');
                $info['comment'] = (string) ($meta['ver_comment'] ?? '');
                $info['database'] = (string) ($meta['db_name'] ?? '');
                $info['charset'] = (string) ($meta['db_charset'] ?? '');
                $info['collation'] = (string) ($meta['db_collation'] ?? '');
                $info['sqlMode'] = (string) ($meta['sql_mode'] ?? '');
                $info['serverTime'] = (string) ($meta['db_now'] ?? 'N/A');
                $info['systemTimezone'] = (string) ($meta['sys_tz'] ?? '');
                $info['sessionTimezone'] = (string) ($meta['session_tz'] ?? '');
                $info['maxConnections'] = (int) ($meta['max_connections'] ?? 0);
                $info['innodbBufferPool'] = self::formatBytes((int) ($meta['innodb_pool'] ?? 0));
            }

            try {
                $statusRows = $ctx->db->run(
                    "SHOW GLOBAL STATUS WHERE Variable_name IN ('Uptime', 'Threads_connected', 'Threads_running', 'Queries', 'Slow_queries', 'Aborted_connects')",
                    null,
                    'ALL'
                ) ?: [];
                $statusMap = [];
                foreach ($statusRows as $row) {
                    $statusMap[(string) ($row['Variable_name'] ?? '')] = (string) ($row['Value'] ?? '0');
                }
                $info['uptime'] = self::formatUptime((int) ($statusMap['Uptime'] ?? 0));
                $info['threadsConnected'] = (int) ($statusMap['Threads_connected'] ?? 0);
                $info['threadsRunning'] = (int) ($statusMap['Threads_running'] ?? 0);
                $info['queries'] = (int) ($statusMap['Queries'] ?? 0);
                $info['slowQueries'] = (int) ($statusMap['Slow_queries'] ?? 0);
                $info['abortedConnects'] = (int) ($statusMap['Aborted_connects'] ?? 0);
            } catch (\Throwable) {
            }

            if ($info['database'] !== '') {
                $totals = $ctx->db->run(
                    'SELECT COUNT(*) AS table_count,
                            COALESCE(SUM(TABLE_ROWS), 0) AS total_rows,
                            COALESCE(SUM(DATA_LENGTH), 0) AS data_bytes,
                            COALESCE(SUM(INDEX_LENGTH), 0) AS index_bytes
                     FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = ?',
                    [$info['database']],
                    'FETCH'
                );
                if (\is_array($totals)) {
                    $dataBytes = (int) ($totals['data_bytes'] ?? 0);
                    $indexBytes = (int) ($totals['index_bytes'] ?? 0);
                    $info['tableCount'] = (int) ($totals['table_count'] ?? 0);
                    $info['estimatedRows'] = (int) ($totals['total_rows'] ?? 0);
                    $info['dataSize'] = self::formatBytes($dataBytes);
                    $info['indexSize'] = self::formatBytes($indexBytes);
                    $info['totalSize'] = self::formatBytes($dataBytes + $indexBytes);
                }

                $largest = $ctx->db->run(
                    'SELECT TABLE_NAME AS name,
                            ENGINE AS engine,
                            TABLE_ROWS AS row_count,
                            DATA_LENGTH AS data_bytes,
                            INDEX_LENGTH AS index_bytes,
                            (DATA_LENGTH + INDEX_LENGTH) AS total_bytes
                     FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = ?
                     ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC
                     LIMIT 5',
                    [$info['database']],
                    'ALL'
                ) ?: [];

                foreach ($largest as $tableRow) {
                    $info['largestTables'][] = [
                        'name' => (string) ($tableRow['name'] ?? ''),
                        'engine' => (string) ($tableRow['engine'] ?? ''),
                        'rows' => (int) ($tableRow['row_count'] ?? 0),
                        'dataSize' => self::formatBytes((int) ($tableRow['data_bytes'] ?? 0)),
                        'indexSize' => self::formatBytes((int) ($tableRow['index_bytes'] ?? 0)),
                        'totalSize' => self::formatBytes((int) ($tableRow['total_bytes'] ?? 0)),
                    ];
                }
            }
        } catch (\Throwable $e) {
            $info['error'] = $e->getMessage();
        }

        return $info;
    }

    /**
     * Collect cache driver status, fallback state, and live roundtrip ping timing.
     *
     * @return array<string, mixed>
     */
    private static function collectCacheInfo(array $cfg): array
    {
        $configured = strtolower(trim((string) ($cfg['cache_type'] ?? 'disk')));
        $cache = Init::cache();
        $status = $cache->status();
        $pingMs = null;
        $pingOk = false;

        try {
            $probeKey = 'serverinfo_probe_' . bin2hex(random_bytes(4));
            $start = hrtime(true);
            $wrote = $cache->set($probeKey, 'ok', 30);
            $read = $wrote ? $cache->get($probeKey) : false;
            $cache->delete($probeKey);
            $pingMs = round((hrtime(true) - $start) / 1_000_000, 2);
            $pingOk = $wrote && $read === 'ok';
        } catch (\Throwable) {
        }

        return [
            'configuredDriver' => $configured,
            'activeDriver' => $cache->type,
            'fallback' => $configured !== $cache->type || !$cache->checkType(),
            'status' => \is_array($status) ? (string) ($status['status'] ?? 'UNKNOWN') : 'UNKNOWN',
            'error' => $cache->checkError(),
            'prefix' => $cache->prefix !== '' ? rtrim($cache->prefix, '_') : '(none)',
            'pingOk' => $pingOk,
            'pingMs' => $pingMs,
            'directory' => \is_array($status) ? ($status['directory'] ?? null) : null,
            'writable' => \is_array($status) ? ($status['writeable'] ?? null) : null,
        ];
    }

    /**
     * Collect Manticore Search connectivity, index consistency, and queue backlog.
     *
     * @return array<string, mixed>
     */
    private static function collectSearchInfo(Context $ctx): array
    {
        $search = new Search('', '', true);
        $monitor = $search->monitoringInfo();
        $consistency = null;
        $queuePending = 0;

        if (!empty($monitor['connected'])) {
            try {
                // Same exact-count check the Manticore config page uses
                // (SHOW TABLE STATUS "indexed_documents" is always 0 for real-time tables).
                $check = $search->consistencyCheck();
                $consistency = [
                    'db' => (int) $check['db'],
                    'index' => (int) $check['index'],
                    'diff' => abs((int) $check['db'] - (int) $check['index']),
                    'ok' => (bool) $check['ok'],
                ];
            } catch (\Throwable) {
            }
        }

        try {
            $queuePending = (int) $ctx->db->run('SELECT COUNT(*) FROM search_queue', null, 'COUNT');
        } catch (\Throwable) {
        }

        return [
            'monitor' => $monitor,
            'consistency' => $consistency,
            'queuePending' => $queuePending,
        ];
    }

    /**
     * Collect Messenger worker, queued jobs, non-secret Mail transport, and Web Push readiness.
     *
     * @return array<string, mixed>
     */
    private static function collectServicesInfo(Context $ctx, array $cfg): array
    {
        $worker = ScrapeQueue::monitoringInfo();
        $pendingMessages = 0;
        try {
            $pendingMessages = (int) $ctx->db->run('SELECT COUNT(*) FROM messenger_messages', null, 'COUNT');
        } catch (\Throwable) {
        }

        $pushSubs = 0;
        try {
            $pushSubs = (int) $ctx->db->run('SELECT COUNT(*) FROM push_subscriptions', null, 'COUNT');
        } catch (\Throwable) {
        }

        $mailDriver = strtolower(trim((string) ($cfg['mail_type'] ?? 'mail')));
        $mailEndpoint = $mailDriver === 'smtp'
            ? ((string) ($cfg['mail_smtp_host'] ?? '127.0.0.1') . ':' . (int) ($cfg['mail_smtp_port'] ?? 25)
                . (($cfg['mail_smtp_encryption'] ?? '') !== '' ? ' (' . strtoupper((string) $cfg['mail_smtp_encryption']) . ')' : ''))
            : 'PHP mail()';

        return [
            'workerOnline' => (bool) ($worker['workerOnline'] ?? false),
            'workerPid' => (int) ($worker['workerPid'] ?? 0),
            'pendingMessages' => $pendingMessages,
            'scrapeReady' => (int) ($worker['ready'] ?? 0),
            'mailDriver' => strtoupper($mailDriver),
            'mailEndpoint' => $mailEndpoint,
            'webpushEnabled' => PushService::isEnabled(),
            'webpushSubscribers' => $pushSubs,
        ];
    }

    /**
     * Check existence and writability of critical cache and upload directories.
     *
     * @return list<array{label: string, path: string, exists: bool, writable: bool}>
     */
    private static function collectStorageInfo(array $cfg): array
    {
        $root = rtrim(Config::folder(), '/\\') . '/';
        $importBase = trim(str_replace('\\', '/', (string) ($cfg['IMPORT_LOC'] ?? 'imports')), '/') ?: 'imports';
        $underImports = static function (string $sub) use ($importBase): string {
            $clean = trim(str_replace('\\', '/', $sub), '/');
            if ($clean === '') {
                return $importBase;
            }
            if (preg_match('~^(?:[A-Za-z]:[/\\\\]|/)~', $sub) === 1 || str_starts_with($clean, $importBase . '/') || $clean === $importBase) {
                return $clean;
            }
            return $importBase . '/' . $clean;
        };

        $configuredPaths = [
            'cache' => 'cache',
            'cache/latte' => 'cache/latte',
            'cache/trans' => 'cache/trans',
            'cache/config' => 'cache/config',
            'cache/router' => 'cache/router',
            'imports' => $importBase,
            'torrents' => $underImports((string) ($cfg['TORRENT_LOC'] ?? 'torrent')),
            'tmp_torrent' => $underImports('tmp_torrent'),
            'images' => $underImports((string) ($cfg['IMAGE_FOLD'] ?? 'images')),
            'thumbnails' => $underImports((string) ($cfg['TMB_FOLD'] ?? 'thumbnails')),
            'logs' => trim(str_replace('\\', '/', (string) ($cfg['LOG_LOC'] ?? 'exports/Logs')), '/'),
        ];

        $rows = [];
        foreach ($configuredPaths as $label => $relPath) {
            $full = preg_match('~^(?:[A-Za-z]:[/\\\\]|/)~', $relPath) === 1
                ? $relPath
                : $root . ltrim($relPath, '/\\');
            $exists = is_dir($full);
            $rows[] = [
                'label' => $label,
                'path' => $relPath,
                'exists' => $exists,
                'writable' => $exists && is_writable($full),
            ];
        }
        return $rows;
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $idx = 0;
        $val = (float) $bytes;
        while ($val >= 1024.0 && $idx < count($units) - 1) {
            $val /= 1024.0;
            $idx++;
        }
        return ($idx === 0 ? (string) $bytes : number_format($val, 2)) . ' ' . $units[$idx];
    }

    private static function formatUptime(int $seconds): string
    {
        if ($seconds <= 0) {
            return '0s';
        }
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $mins = intdiv($seconds % 3600, 60);
        $parts = [];
        if ($days > 0) {
            $parts[] = $days . 'd';
        }
        if ($hours > 0 || $days > 0) {
            $parts[] = $hours . 'h';
        }
        $parts[] = $mins . 'm';
        return \implode(' ', $parts);
    }
}
