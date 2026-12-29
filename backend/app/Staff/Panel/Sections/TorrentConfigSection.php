<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Cache\CacheFiles;
use JH\Common\Config;
use JH\Language;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\ConfigGroupSection;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Torrent\Category;

final class TorrentConfigSection extends ConfigGroupSection
{
    protected function groupKey(): string
    {
        return 'torrents';
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'toggle-downloads') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'torrent_downloads_enabled', 'torrents.toggle.downloads') : Result::notFound();
        }
        if ($ctx->action === 'toggle-auto-promote') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'uploader_auto_promote', 'torrents.toggle.autopromote') : Result::notFound();
        }
        if ($ctx->action === 'toggle-external') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'ALLOWEXTERNAL', 'torrents.toggle.external') : Result::notFound();
        }
        if ($ctx->action === 'clear-torrent-cache') {
            return $ctx->isPost() ? $this->clearTorrentCache($ctx) : Result::notFound();
        }

        $result = parent::handle($ctx);
        if ($result->kind !== 'view' || $result->target !== 'sections/config.latte') {
            return $result;
        }

        return Result::view($result->target, array_merge($result->data, [
            'quickControls' => self::buildQuickControls(),
        ]));
    }

    private function toggleBoolSetting(Context $ctx, string $key, string $auditAction): Result
    {
        $cfg = Config::siteConfig();
        $default = $key === 'torrent_downloads_enabled';
        $next = !((bool) ($cfg[$key] ?? $default));
        $this->upsertSetting($ctx, $key, $next, $auditAction);

        $flashKey = match ($key) {
            'torrent_downloads_enabled' => $next ? 'torrents.quick.downloads.on' : 'torrents.quick.downloads.off',
            'uploader_auto_promote'     => $next ? 'torrents.quick.autopromote.on' : 'torrents.quick.autopromote.off',
            default                     => $next ? 'torrents.quick.external.on' : 'torrents.quick.external.off',
        };

        return Result::redirect($ctx->baseUrl, Language::service()->trans($flashKey, [], 'staff'));
    }

    private function clearTorrentCache(Context $ctx): Result
    {
        try {
            (new CacheFiles())->refreshAll();
            Category::resetMemoryCache();
            Audit::log($ctx, 'torrents.cache.refresh', 'torrents-config', []);
        } catch (\Throwable $e) {
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('torrents.quick.cache.failed', ['%error%' => $e->getMessage()], 'staff'),
                'danger'
            );
        }

        return Result::redirect($ctx->baseUrl, Language::service()->trans('torrents.quick.cache.done', [], 'staff'));
    }

    private static function buildQuickControls(): array
    {
        $cfg = Config::siteConfig();
        $downloads = (bool) ($cfg['torrent_downloads_enabled'] ?? true);
        $autoPromote = (bool) ($cfg['uploader_auto_promote'] ?? false);
        $external = (bool) ($cfg['ALLOWEXTERNAL'] ?? false);
        $scrape = (bool) ($cfg['UPLOADSCRAPE'] ?? false);
        $v2 = (bool) ($cfg['TORRENT_V2'] ?? false);
        $hybrid = (bool) ($cfg['TORRENT_HYBRID'] ?? false);

        return [
            'heading' => Language::service()->trans('torrents.quick.heading', [], 'staff'),
            'help' => Language::service()->trans('torrents.quick.help', [], 'staff'),
            'icon' => 'bi-cloud-arrow-up',
            'badges' => [
                [
                    'text' => Language::service()->trans($downloads ? 'torrents.quick.badge.downloads.on' : 'torrents.quick.badge.downloads.off', [], 'staff'),
                    'theme' => $downloads ? 'theme-success' : 'theme-danger',
                ],
                [
                    'text' => Language::service()->trans($autoPromote ? 'torrents.quick.badge.autopromote.on' : 'torrents.quick.badge.autopromote.off', [], 'staff'),
                    'theme' => $autoPromote ? 'theme-success' : 'theme-secondary',
                ],
                [
                    'text' => Language::service()->trans($external ? 'torrents.quick.badge.external.on' : 'torrents.quick.badge.external.off', [], 'staff'),
                    'theme' => $external ? 'theme-primary' : 'theme-secondary',
                ],
                [
                    'text' => Language::service()->trans($scrape ? 'torrents.quick.badge.scrape.on' : 'torrents.quick.badge.scrape.off', [], 'staff'),
                    'theme' => $scrape ? 'theme-success' : 'theme-secondary',
                ],
                [
                    'text' => 'v2: ' . ($v2 ? 'On' : 'Off') . ' · Hybrid: ' . ($hybrid ? 'On' : 'Off'),
                    'theme' => 'theme-secondary',
                ],
            ],
            'actions' => [
                [
                    'action' => 'toggle-downloads',
                    'label' => Language::service()->trans($downloads ? 'torrents.quick.btn.downloads.off' : 'torrents.quick.btn.downloads.on', [], 'staff'),
                    'icon' => 'bi-download',
                    'style' => $downloads ? 'btn-outline theme-danger' : 'btn-outline theme-success',
                    'confirm' => '',
                ],
                [
                    'action' => 'toggle-auto-promote',
                    'label' => Language::service()->trans($autoPromote ? 'torrents.quick.btn.autopromote.off' : 'torrents.quick.btn.autopromote.on', [], 'staff'),
                    'icon' => 'bi-award',
                    'style' => 'btn-outline theme-primary',
                    'confirm' => '',
                ],
                [
                    'action' => 'toggle-external',
                    'label' => Language::service()->trans($external ? 'torrents.quick.btn.external.off' : 'torrents.quick.btn.external.on', [], 'staff'),
                    'icon' => 'bi-globe',
                    'style' => 'btn-outline theme-primary',
                    'confirm' => '',
                ],
                [
                    'action' => 'clear-torrent-cache',
                    'label' => Language::service()->trans('torrents.quick.btn.cache', [], 'staff'),
                    'icon' => 'bi-arrow-repeat',
                    'style' => 'btn-outline theme-secondary',
                    'confirm' => '',
                ],
            ],
        ];
    }
}
