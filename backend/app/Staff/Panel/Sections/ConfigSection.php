<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Common\MediaMetadata;
use JH\Language;
use JH\Staff\Panel\ConfigGroupSection;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;

final class ConfigSection extends ConfigGroupSection
{
    protected function groupKey(): string
    {
        return 'site';
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'toggle-online') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'SITE_ONLINE', 'site.toggle.online') : Result::notFound();
        }
        if ($ctx->action === 'toggle-notice') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'SITENOTICEON', 'site.toggle.notice') : Result::notFound();
        }
        if ($ctx->action === 'test-media') {
            return $ctx->isPost() ? $this->testMediaProvider($ctx) : Result::notFound();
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
        $next = !((bool) ($cfg[$key] ?? false));
        $this->upsertSetting($ctx, $key, $next, $auditAction);

        $flashKey = $key === 'SITE_ONLINE'
            ? ($next ? 'site.quick.online.on' : 'site.quick.online.off')
            : ($next ? 'site.quick.notice.on' : 'site.quick.notice.off');

        return Result::redirect($ctx->baseUrl, Language::service()->trans($flashKey, [], 'staff'));
    }

    private function testMediaProvider(Context $ctx): Result
    {
        $cfg = Config::siteConfig();
        $provider = strtoupper(MediaMetadata::provider($cfg));
        $start = microtime(true);

        try {
            $data = MediaMetadata::client($cfg)->fetch(['i' => 'tt0111161']);
            $ms = (int) round((microtime(true) - $start) * 1000);
            $title = trim((string) ($data['Title'] ?? 'OK'));
            $year = trim((string) ($data['Year'] ?? ''));
            $label = $year !== '' ? "{$title} ({$year})" : $title;
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('site.quick.media.ok', [
                    '%provider%' => $provider,
                    '%title%' => $label,
                    '%ms%' => $ms,
                ], 'staff')
            );
        } catch (\Throwable $e) {
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('site.quick.media.failed', [
                    '%provider%' => $provider,
                    '%error%' => $e->getMessage(),
                ], 'staff'),
                'danger'
            );
        }
    }

    private static function buildQuickControls(): array
    {
        $cfg = Config::siteConfig();
        $online = (bool) ($cfg['SITE_ONLINE'] ?? true);
        $notice = (bool) ($cfg['SITENOTICEON'] ?? false);
        $provider = MediaMetadata::provider($cfg);
        $keyName = $provider === 'tmdb' ? 'tmdb_api_key' : 'omdb_api_key';
        $hasKey = trim((string) ($cfg[$keyName] ?? '')) !== '';

        return [
            'heading' => Language::service()->trans('site.quick.heading', [], 'staff'),
            'help' => Language::service()->trans('site.quick.help', [], 'staff'),
            'icon' => 'bi-sliders2',
            'badges' => [
                [
                    'text' => Language::service()->trans($online ? 'home.status.online' : 'home.status.maintenance', [], 'staff'),
                    'theme' => $online ? 'theme-success' : 'theme-warning',
                ],
                [
                    'text' => Language::service()->trans($notice ? 'site.quick.badge.notice.on' : 'site.quick.badge.notice.off', [], 'staff'),
                    'theme' => $notice ? 'theme-primary' : 'theme-secondary',
                ],
                [
                    'text' => strtoupper($provider) . ' · ' . Language::service()->trans($hasKey ? 'site.quick.badge.key.ok' : 'site.quick.badge.key.missing', [], 'staff'),
                    'theme' => $hasKey ? 'theme-success' : 'theme-danger',
                ],
            ],
            'actions' => [
                [
                    'action' => 'toggle-online',
                    'label' => Language::service()->trans($online ? 'site.quick.btn.offline' : 'site.quick.btn.online', [], 'staff'),
                    'icon' => $online ? 'bi-pause-circle' : 'bi-play-circle',
                    'style' => $online ? 'btn-outline theme-warning' : 'btn-solid theme-success',
                    'confirm' => $online ? Language::service()->trans('site.quick.confirm.offline', [], 'staff') : '',
                ],
                [
                    'action' => 'toggle-notice',
                    'label' => Language::service()->trans($notice ? 'site.quick.btn.notice.off' : 'site.quick.btn.notice.on', [], 'staff'),
                    'icon' => 'bi-megaphone',
                    'style' => 'btn-outline theme-primary',
                    'confirm' => '',
                ],
                [
                    'action' => 'test-media',
                    'label' => Language::service()->trans('site.quick.btn.test.media', ['%provider%' => strtoupper($provider)], 'staff'),
                    'icon' => 'bi-film',
                    'style' => 'btn-outline theme-primary',
                    'confirm' => '',
                ],
            ],
        ];
    }
}
