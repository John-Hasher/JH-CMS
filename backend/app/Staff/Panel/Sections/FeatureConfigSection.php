<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Language;
use JH\Push\PushService;
use JH\Push\Vapid;
use JH\Security\SecretBox;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\ConfigGroupSection;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;

final class FeatureConfigSection extends ConfigGroupSection
{
    protected function groupKey(): string
    {
        return 'features';
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'vapid-generate') {
            return $ctx->isPost() ? $this->generateVapidKeys($ctx) : Result::notFound();
        }
        if ($ctx->action === 'push-test') {
            return $ctx->isPost() ? $this->sendTestPush($ctx) : Result::notFound();
        }
        if ($ctx->action === 'toggle-torrents') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'torrents_enabled', 'features.toggle.torrents') : Result::notFound();
        }
        if ($ctx->action === 'toggle-community') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'community_enabled', 'features.toggle.community') : Result::notFound();
        }
        if ($ctx->action === 'toggle-blog') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'blog_enabled', 'features.toggle.blog') : Result::notFound();
        }
        if ($ctx->action === 'toggle-registration') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'registration_enabled', 'features.toggle.registration') : Result::notFound();
        }
        if ($ctx->action === 'toggle-api') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'api_enabled', 'features.toggle.api') : Result::notFound();
        }

        $result = parent::handle($ctx);
        if ($result->kind !== 'view' || $result->target !== 'sections/config.latte') {
            return $result;
        }

        return Result::view($result->target, \array_merge($result->data, [
            'quickControls' => self::buildQuickControls(),
            'pushControls' => self::pushControls($ctx),
        ]));
    }

    private function generateVapidKeys(Context $ctx): Result
    {
        try {
            $keys = Vapid::generateKeys();
            $cfg = Config::siteConfig();
            $rows = [
                'webpush_vapid_public_key' => $keys['publicKey'],
                'webpush_vapid_private_key' => SecretBox::encrypt($keys['privateKey']),
            ];

            if (trim((string) ($cfg['webpush_vapid_subject'] ?? '')) === '') {
                $siteEmail = trim((string) ($cfg['SITEEMAIL'] ?? ''));
                $rows['webpush_vapid_subject'] = $siteEmail !== '' ? 'mailto:' . $siteEmail : 'mailto:admin@localhost';
            }

            $tuples = [];
            $bind = [];
            foreach ($rows as $key => $value) {
                $tuples[] = '(?, ?, ?, ?)';
                $bind[] = $key;
                $bind[] = $this->groupKey();
                $bind[] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $bind[] = $ctx->userId();
            }

            $ctx->db->begin();
            $ctx->db->run(
                'INSERT INTO app_config_settings (setting_key, setting_group, setting_value, updated_by) VALUES ' . \implode(', ', $tuples) . '
                 ON DUPLICATE KEY UPDATE setting_group = VALUES(setting_group), setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = CURRENT_TIMESTAMP',
                $bind
            );
            Audit::log($ctx, 'webpush.vapid.generate', 'config:features', ['keys' => \array_keys($rows)]);
            $ctx->db->commit();
            Config::reset();

            return Result::redirect($ctx->baseUrl, Language::service()->trans('features.push.generated', [], 'staff'));
        } catch (\Throwable $e) {
            $ctx->db->rollBack();
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('features.push.generate.failed', ['%error%' => $e->getMessage()], 'staff'),
                'danger'
            );
        }
    }

    private function sendTestPush(Context $ctx): Result
    {
        if (!PushService::isEnabled()) {
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('features.push.test.disabled', [], 'staff'),
                'warning'
            );
        }

        $siteName = trim((string) (Config::siteConfig()['SITENAME'] ?? 'Site'));
        $sent = (new PushService($ctx->db))->sendNow(
            $ctx->userId(),
            $siteName . ' — Test Notification',
            'Web Push delivery from Staff Panel is working.',
            $ctx->baseUrl,
            'staff-test'
        );

        if ($sent > 0) {
            Audit::log($ctx, 'webpush.test', 'user:' . $ctx->userId(), ['sent' => $sent]);
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('features.push.test.sent', ['%count%' => $sent], 'staff')
            );
        }

        return Result::redirect(
            $ctx->baseUrl,
            Language::service()->trans('features.push.test.none', [], 'staff'),
            'warning'
        );
    }

    private static function pushControls(Context $ctx): array
    {
        $cfg = Config::siteConfig();
        $hasKeys = trim((string) ($cfg['webpush_vapid_public_key'] ?? '')) !== ''
            && trim((string) ($cfg['webpush_vapid_private_key'] ?? '')) !== '';
        $totalSubscribers = 0;
        $userSubscriptions = 0;

        try {
            $totalSubscribers = (int) $ctx->db->run('SELECT COUNT(*) FROM push_subscriptions', null, 'COUNT');
            $userSubscriptions = (new PushService($ctx->db))->countForUser($ctx->userId());
        } catch (\Throwable) {
        }

        return [
            'enabled' => PushService::isEnabled(),
            'vapidConfigured' => $hasKeys,
            'subscribers' => $totalSubscribers,
            'userSubscriptions' => $userSubscriptions,
        ];
    }

    private function toggleBoolSetting(Context $ctx, string $key, string $auditAction): Result
    {
        $cfg = Config::siteConfig();
        $next = !((bool) ($cfg[$key] ?? false));
        $this->upsertSetting($ctx, $key, $next, $auditAction);

        $flashKey = match ($key) {
            'torrents_enabled' => $next ? 'features.quick.torrents.on' : 'features.quick.torrents.off',
            'community_enabled' => $next ? 'features.quick.community.on' : 'features.quick.community.off',
            'blog_enabled' => $next ? 'features.quick.blog.on' : 'features.quick.blog.off',
            'registration_enabled' => $next ? 'features.quick.reg.on' : 'features.quick.reg.off',
            default => $next ? 'features.quick.api.on' : 'features.quick.api.off',
        };

        return Result::redirect($ctx->baseUrl, Language::service()->trans($flashKey, [], 'staff'));
    }

    private static function buildQuickControls(): array
    {
        $cfg = Config::siteConfig();
        $torrents = (bool) ($cfg['torrents_enabled'] ?? true);
        $community = (bool) ($cfg['community_enabled'] ?? true);
        $blog = (bool) ($cfg['blog_enabled'] ?? true);
        $reg = (bool) ($cfg['registration_enabled'] ?? true);
        $api = (bool) ($cfg['api_enabled'] ?? true);
        $rss = (bool) ($cfg['rss_enabled'] ?? true);
        $comments = (bool) ($cfg['comments_enabled'] ?? true);
        $search = (bool) ($cfg['search_enabled'] ?? true);

        return [
            'heading' => Language::service()->trans('features.quick.heading', [], 'staff'),
            'help' => Language::service()->trans('features.quick.help', [], 'staff'),
            'icon' => 'bi-toggles',
            'badges' => [
                [
                    'text' => Language::service()->trans($torrents ? 'features.quick.badge.torrents.on' : 'features.quick.badge.torrents.off', [], 'staff'),
                    'theme' => $torrents ? 'theme-success' : 'theme-warning',
                ],
                [
                    'text' => Language::service()->trans($community ? 'features.quick.badge.community.on' : 'features.quick.badge.community.off', [], 'staff'),
                    'theme' => $community ? 'theme-success' : 'theme-warning',
                ],
                [
                    'text' => Language::service()->trans($blog ? 'features.quick.badge.blog.on' : 'features.quick.badge.blog.off', [], 'staff'),
                    'theme' => $blog ? 'theme-success' : 'theme-warning',
                ],
                [
                    'text' => Language::service()->trans($reg ? 'features.quick.badge.reg.on' : 'features.quick.badge.reg.off', [], 'staff'),
                    'theme' => $reg ? 'theme-success' : 'theme-warning',
                ],
                [
                    'text' => Language::service()->trans($api ? 'features.quick.badge.api.on' : 'features.quick.badge.api.off', [], 'staff'),
                    'theme' => $api ? 'theme-success' : 'theme-secondary',
                ],
                [
                    'text' => 'RSS: ' . ($rss ? 'On' : 'Off'),
                    'theme' => $rss ? 'theme-primary' : 'theme-secondary',
                ],
                [
                    'text' => 'Comments: ' . ($comments ? 'On' : 'Off'),
                    'theme' => $comments ? 'theme-primary' : 'theme-secondary',
                ],
                [
                    'text' => 'Search: ' . ($search ? 'On' : 'Off'),
                    'theme' => $search ? 'theme-primary' : 'theme-secondary',
                ],
            ],
            'actions' => [
                [
                    'action' => 'toggle-torrents',
                    'label' => Language::service()->trans($torrents ? 'features.quick.btn.torrents.off' : 'features.quick.btn.torrents.on', [], 'staff'),
                    'icon' => 'bi-cloud-arrow-up',
                    'style' => $torrents ? 'btn-outline theme-warning' : 'btn-outline theme-success',
                    'confirm' => '',
                ],
                [
                    'action' => 'toggle-community',
                    'label' => Language::service()->trans($community ? 'features.quick.btn.community.off' : 'features.quick.btn.community.on', [], 'staff'),
                    'icon' => 'bi-people',
                    'style' => $community ? 'btn-outline theme-warning' : 'btn-outline theme-success',
                    'confirm' => '',
                ],
                [
                    'action' => 'toggle-blog',
                    'label' => Language::service()->trans($blog ? 'features.quick.btn.blog.off' : 'features.quick.btn.blog.on', [], 'staff'),
                    'icon' => 'bi-journal-text',
                    'style' => $blog ? 'btn-outline theme-warning' : 'btn-outline theme-success',
                    'confirm' => '',
                ],
                [
                    'action' => 'toggle-registration',
                    'label' => Language::service()->trans($reg ? 'features.quick.btn.reg.off' : 'features.quick.btn.reg.on', [], 'staff'),
                    'icon' => 'bi-person-plus',
                    'style' => $reg ? 'btn-outline theme-warning' : 'btn-outline theme-success',
                    'confirm' => '',
                ],
                [
                    'action' => 'toggle-api',
                    'label' => Language::service()->trans($api ? 'features.quick.btn.api.off' : 'features.quick.btn.api.on', [], 'staff'),
                    'icon' => 'bi-braces-asterisk',
                    'style' => 'btn-outline theme-primary',
                    'confirm' => '',
                ],
            ],
        ];
    }
}
