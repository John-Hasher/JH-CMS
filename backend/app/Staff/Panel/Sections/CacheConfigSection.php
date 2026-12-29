<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Init\Init;
use JH\Language;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\ConfigGroupSection;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;

final class CacheConfigSection extends ConfigGroupSection
{
    private const array CLEAR_TARGETS = ['app', 'latte', 'router', 'i18n', 'config', 'all'];

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'clear') {
            return $ctx->isPost() ? $this->clearCacheTarget($ctx) : Result::notFound();
        }

        $result = parent::handle($ctx);
        if ($result->kind !== 'view' || $result->target !== 'sections/config.latte') {
            return $result;
        }

        return Result::view($result->target, \array_merge($result->data, [
            'cacheDiagnostics' => self::diagnostics(),
            'cacheControls' => true,
        ]));
    }

    private function clearCacheTarget(Context $ctx): Result
    {
        $target = $ctx->str('target');
        if (!\in_array($target, self::CLEAR_TARGETS, true)) {
            return Result::notFound();
        }

        $root = rtrim(Config::folder(), '/\\') . '/';
        $ok = true;

        try {
            if ($target === 'app' || $target === 'all') {
                $flushed = Init::cache()->flush();
                if ($target === 'app') {
                    $ok = $flushed;
                }
            }
            if ($target === 'latte' || $target === 'all') {
                self::clearDirectoryFiles($root . 'cache/latte');
            }
            if ($target === 'router' || $target === 'all') {
                self::clearDirectoryFiles($root . 'cache/router');
            }
            if ($target === 'i18n' || $target === 'all') {
                Language::clearCache();
            }
            if ($target === 'config' || $target === 'all') {
                Config::reset();
                if (\function_exists('opcache_reset')) {
                    @opcache_reset();
                }
            }
        } catch (\Throwable) {
            $ok = false;
        }

        if (!$ok) {
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('cache.clear.failed', ['%target%' => $target], 'staff'),
                'warning'
            );
        }

        Audit::log($ctx, 'cache.clear', 'cache:' . $target, ['target' => $target]);
        return Result::redirect(
            $ctx->baseUrl,
            Language::service()->trans('cache.cleared.' . $target, [], 'staff')
        );
    }

    private static function clearDirectoryFiles(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
    }

    protected function groupKey(): string
    {
        return 'cache';
    }

    private static function diagnostics(): array
    {
        $cache = Init::cache();
        $status = $cache->status();
        $configuredDriver = strtolower(trim((string) (Config::siteConfig()['cache_type'] ?? 'disk')));
        $serverInfo = [];
        $serverError = null;

        try {
            $serverStatus = $cache->serverStatus();
            if (\is_array($serverStatus)) {
                $metrics = [
                    'uptime', 'curr_items', 'total_items', 'bytes', 'curr_connections',
                    'total_connections', 'get_hits', 'get_misses',
                ];
                foreach ($serverStatus as $nodeStats) {
                    if (!\is_array($nodeStats)) {
                        continue;
                    }
                    foreach ($metrics as $metric) {
                        if (\array_key_exists($metric, $nodeStats)) {
                            $serverInfo[$metric] = $nodeStats[$metric];
                        }
                    }
                    break;
                }
            } elseif (\is_scalar($serverStatus)) {
                $serverInfo['response'] = (string) $serverStatus;
            }
        } catch (\Throwable $error) {
            $serverError = $error->getMessage();
        }

        return [
            'configuredDriver' => $configuredDriver,
            'activeDriver' => $cache->type,
            'fallback' => $configuredDriver !== $cache->type || !$cache->checkType(),
            'status' => (string) ($status['status'] ?? 'UNKNOWN'),
            'error' => $cache->checkError() ?? $serverError,
            'directory' => $status['directory'] ?? null,
            'writable' => $status['writeable'] ?? null,
            'serverInfo' => $serverInfo,
        ];
    }
}
