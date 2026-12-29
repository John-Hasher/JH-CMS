<?php
declare(strict_types=1);

/**
 * CLI production updater for JH CMS.
 *
 * Usage:
 *   php bin/update.php --dry-run
 *   php bin/update.php
 */

use JH\Cache\Cache;
use JH\DB\Dbconn;
use JH\DB\Dbexec;
use JH\DB\Migrator;
use JH\Search\ContentSearch;
use JH\Search\Search;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$options = getopt('', [
    'dry-run',
    'from:',
    'baseline:',
    'skip-cleanup',
    'skip-migrations',
    'skip-cache',
    'skip-search',
    'reindex-content',
    'reindex-torrents',
    'help',
]);

if (isset($options['help'])) {
    echo <<<TEXT
JH CMS Production Updater

Usage:
  php bin/update.php [options]

Options:
  --dry-run            Preview all update steps without making changes
  --from=NNN           Only run unapplied migrations numbered >= NNN (e.g. --from=050)
  --baseline=NNN       Mark migrations numbered <= NNN as applied without running them
  --skip-cleanup       Skip removing obsolete files from previous releases
  --skip-migrations    Skip running database migrations
  --skip-search        Skip checking or reindexing Manticore Search
  --skip-cache         Skip flushing and warming application/template caches
  --reindex-content    Force full reindex of the Manticore content index (blog/faq/topics)
  --reindex-torrents   Force full reindex of the Manticore torrents index
  --help               Show this help message

TEXT;
    exit(0);
}

$dryRun = isset($options['dry-run']);
$fromPrefix = isset($options['from']) ? trim((string) $options['from']) : null;
$baselinePrefix = isset($options['baseline']) ? trim((string) $options['baseline']) : null;
$skipCleanup = isset($options['skip-cleanup']);
$skipMigrations = isset($options['skip-migrations']);
$skipSearch = isset($options['skip-search']);
$skipCache = isset($options['skip-cache']);
$reindexContent = isset($options['reindex-content']);
$reindexTorrents = isset($options['reindex-torrents']);

$root = dirname(__DIR__);
$envFile = $root . '/backend/DB.env';
$envCacheFile = $root . '/cache/config/env.cache.php';

$say = static function (string $msg): void {
    echo $msg . "\n";
};

$fail = static function (string $msg): never {
    fwrite(STDERR, "[ERROR] {$msg}\n");
    exit(1);
};

$removePath = static function (string $path): int {
    if (!file_exists($path) && !is_link($path)) {
        return 0;
    }
    if (is_file($path) || is_link($path)) {
        return @unlink($path) ? 1 : 0;
    }

    $removed = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $entry) {
        if (!$entry instanceof SplFileInfo) {
            continue;
        }
        $entryPath = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            if (@rmdir($entryPath)) {
                $removed++;
            }
        } elseif (@unlink($entryPath)) {
            $removed++;
        }
    }
    if (@rmdir($path)) {
        $removed++;
    }
    return $removed;
};

$say('=== JH CMS Production Updater' . ($dryRun ? ' (DRY RUN)' : '') . ' ===');
$say('');

// 1. Runtime, extensions, directories & env check
$say('[1/6] Checking PHP runtime, extensions, directories & environment...');
if (version_compare(PHP_VERSION, '8.5.0', '<')) {
    $fail('PHP 8.5.0 or higher is required (found ' . PHP_VERSION . ').');
}

$requiredExts = ['pdo_mysql', 'sodium', 'gd', 'mbstring', 'intl', 'openssl', 'fileinfo'];
$missingExts = [];
foreach ($requiredExts as $ext) {
    if (!extension_loaded($ext)) {
        $missingExts[] = $ext;
    }
}
if ($missingExts !== []) {
    $fail('Missing required PHP extension(s): ' . implode(', ', $missingExts));
}
foreach (['redis', 'zip'] as $optExt) {
    if (!extension_loaded($optExt)) {
        $say("  [warn] Optional extension '{$optExt}' is not loaded.");
    }
}

if (!is_file($envFile)) {
    $fail('backend/DB.env not found. For a fresh install, run: php bin/install.php');
}

$envRaw = (string) file_get_contents($envFile);
if (preg_match('/^APP_KEY=(.+)$/m', $envRaw, $m) !== 1 || trim($m[1], " \t\r\n\"'") === '') {
    $say('  [warn] APP_KEY in backend/DB.env is empty or missing. Set a 32-byte key in production.');
}

foreach (['cache/config', 'cache/router', 'cache/latte', 'cache/queries', 'exports/Logs', 'imports', 'imports/attachments'] as $dir) {
    $full = $root . '/' . $dir;
    if (!is_dir($full)) {
        if ($dryRun) {
            $say("  [dry-run] Would create directory: {$dir}");
        } elseif (!@mkdir($full, 0750, true) && !is_dir($full)) {
            $fail("Could not create writable directory: {$dir}");
        }
    }
}

if (!$dryRun) {
    @chmod($envFile, 0600);
    if (is_file($envCacheFile)) {
        @unlink($envCacheFile);
    }
}
$say('  [ok] PHP ' . PHP_VERSION . ', extensions, directories, and backend/DB.env ready.');
$say('');

// 2. Clean up obsolete files left behind by file overwrites
$say('[2/6] Cleaning up obsolete files from previous releases...');
if ($skipCleanup) {
    $say('  [skip] --skip-cleanup enabled.');
} else {
    $obsoletePaths = [
        'backend/app/Core',
        'backend/app/Providers',
        'backend/app/Messenger/Chat.php',
        'backend/app/Messenger/View.php',
    ];
    $foundAny = false;
    foreach ($obsoletePaths as $rel) {
        $full = $root . '/' . $rel;
        if (file_exists($full) || is_link($full)) {
            $foundAny = true;
            if ($dryRun) {
                $say("  [dry-run] Would remove obsolete path: {$rel}");
            } else {
                $removePath($full);
                $say("  [ok] Removed obsolete path: {$rel}");
            }
        }
    }
    if (!$foundAny) {
        $say('  [ok] No obsolete files found.');
    }
}
$say('');

// Bootstrap only after stale env cache and obsolete files are cleaned up
$bootstrapped = false;
if (!$skipMigrations || !$skipSearch || !$skipCache) {
    require_once $root . '/backend/bootstrap.php';
    $bootstrapped = true;
}

// 3. Apply database migrations
$say('[3/6] Applying database migrations...');
if ($skipMigrations) {
    $say('  [skip] --skip-migrations enabled.');
} else {
    try {
        $migrator = new Migrator(Dbconn::getConnection(), $root . '/database/migrations');

        if ($baselinePrefix !== null && $baselinePrefix !== '') {
            $baselined = $migrator->baselineThrough($baselinePrefix, $dryRun);
            $say(sprintf(
                '  [%s] Baselined %d migration(s) through %s.',
                $dryRun ? 'dry-run' : 'ok',
                count($baselined),
                $baselinePrefix
            ));
        }

        $pending = $migrator->pending($fromPrefix);
        if ($pending === []) {
            $say('  [ok] Database is already up to date (0 pending migrations).');
        } else {
            foreach ($pending as $file) {
                $result = $migrator->apply($file, $dryRun);
                if ($result['dry_run']) {
                    $say(sprintf('  [dry-run] Would apply %s (%d statement(s)).', $file, $result['statements']));
                } else {
                    $note = $result['skipped_idempotent'] > 0
                        ? sprintf(', %d already-applied statement(s) skipped', $result['skipped_idempotent'])
                        : '';
                    $say(sprintf('  [ok] Applied %s (%d statement(s)%s).', $file, $result['statements'], $note));
                }
            }
        }
    } catch (Throwable $e) {
        $fail($e->getMessage());
    }
}
$say('');

// 4. Check Manticore Search indexes
$say('[4/6] Checking Manticore Search indexes...');
if ($skipSearch) {
    $say('  [skip] --skip-search enabled.');
} else {
    try {
        $search = new Search('', '', true);
        if (!$search->checkConnection()) {
            $say('  [warn] Manticore Search is not reachable (start it and re-run with --reindex-content if needed).');
        } else {
            $contentSearch = new ContentSearch(new Dbexec(true));
            if (!$contentSearch->checkConnection()) {
                $say('  [warn] Manticore content search client could not connect.');
            } elseif (!$contentSearch->tableExists()) {
                if ($dryRun) {
                    $say('  [dry-run] Would create content index ' . $contentSearch->indexName() . ' and reindex all content.');
                } else {
                    $contentSearch->createTable();
                    $indexed = $contentSearch->reindexAll();
                    $say(sprintf('  [ok] Created %s and indexed %d document(s).', $contentSearch->indexName(), $indexed));
                }
            } elseif ($reindexContent) {
                if ($dryRun) {
                    $say('  [dry-run] Would reindex content index ' . $contentSearch->indexName() . '.');
                } else {
                    $indexed = $contentSearch->reindexAll();
                    $say(sprintf('  [ok] Reindexed %s (%d document(s)).', $contentSearch->indexName(), $indexed));
                }
            } else {
                $say(sprintf('  [ok] Content index %s is ready (%d document(s)).', $contentSearch->indexName(), $contentSearch->count()));
            }

            if ($reindexTorrents) {
                if ($dryRun) {
                    $say('  [dry-run] Would reindex all torrents in Manticore Search.');
                } else {
                    $search->addAll();
                    $say('  [ok] Reindexed torrents in Manticore Search.');
                }
            }
        }
    } catch (Throwable $e) {
        $say('  [warn] Search check skipped: ' . $e->getMessage());
    }
}
$say('');

// 5. Clear & warm caches
$say('[5/6] Clearing & warming caches...');
if ($skipCache) {
    $say('  [skip] --skip-cache enabled.');
} elseif ($dryRun) {
    $say('  [dry-run] Would flush application cache and clear/warm router, config, env, and Latte caches.');
} else {
    try {
        (new Cache())->flush();
        $say('  [ok] Flushed application cache.');
    } catch (Throwable $e) {
        $say('  [warn] Could not flush application cache: ' . $e->getMessage());
    }

    $cacheClear = $root . '/bin/cache_clear.php';
    if (is_file($cacheClear)) {
        passthru(escapeshellarg(PHP_BINARY) . ' -d display_startup_errors=0 ' . escapeshellarg($cacheClear));
    } else {
        $say('  [warn] bin/cache_clear.php not found.');
    }
}
$say('');

// 6. Post-update reminders
$say('[6/6] Post-update reminders:');
$say('  - Reload/restart PHP-FPM (or flush OPcache) in your control panel.');
$say('  - Restart the background worker: php bin/process.php');
$say('  - Confirm backend/vendor/ matches backend/composer.lock (composer install --no-dev --optimize-autoloader).');
$say('  - Verify health in Staff Panel -> Server Info & Search Monitor.');
$say('');
$say($dryRun ? '=== Dry Run Complete (no changes made) ===' : '=== Update Complete ===');
exit(0);
