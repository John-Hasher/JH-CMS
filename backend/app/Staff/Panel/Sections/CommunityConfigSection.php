<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Language;
use JH\Staff\Panel\ConfigGroupSection;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;

final class CommunityConfigSection extends ConfigGroupSection
{
    protected function groupKey(): string
    {
        return 'community';
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'toggle-forums') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'FORUMS', 'community.toggle.forums') : Result::notFound();
        }
        if ($ctx->action === 'toggle-shoutbox') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'SHOUTBOX', 'community.toggle.shoutbox') : Result::notFound();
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

        $flashKey = $key === 'FORUMS'
            ? ($next ? 'community.quick.forums.on' : 'community.quick.forums.off')
            : ($next ? 'community.quick.shoutbox.on' : 'community.quick.shoutbox.off');

        return Result::redirect($ctx->baseUrl, Language::service()->trans($flashKey, [], 'staff'));
    }

    private static function buildQuickControls(): array
    {
        $cfg = Config::siteConfig();
        $forums = (bool) ($cfg['FORUMS'] ?? false);
        $shoutbox = (bool) ($cfg['SHOUTBOX'] ?? false);
        $news = (bool) ($cfg['NEWSON'] ?? false);
        $oldCensor = (bool) ($cfg['OLD_CENSOR'] ?? false);

        return [
            'heading' => Language::service()->trans('community.quick.heading', [], 'staff'),
            'help' => Language::service()->trans('community.quick.help', [], 'staff'),
            'icon' => 'bi-people',
            'badges' => [
                [
                    'text' => Language::service()->trans($forums ? 'community.quick.badge.forums.on' : 'community.quick.badge.forums.off', [], 'staff'),
                    'theme' => $forums ? 'theme-success' : 'theme-secondary',
                ],
                [
                    'text' => Language::service()->trans($shoutbox ? 'community.quick.badge.shoutbox.on' : 'community.quick.badge.shoutbox.off', [], 'staff'),
                    'theme' => $shoutbox ? 'theme-success' : 'theme-secondary',
                ],
                [
                    'text' => Language::service()->trans($news ? 'community.quick.badge.news.on' : 'community.quick.badge.news.off', [], 'staff'),
                    'theme' => $news ? 'theme-primary' : 'theme-secondary',
                ],
                [
                    'text' => Language::service()->trans($oldCensor ? 'community.quick.badge.censor.legacy' : 'community.quick.badge.censor.modern', [], 'staff'),
                    'theme' => 'theme-secondary',
                ],
            ],
            'actions' => [
                [
                    'action' => 'toggle-forums',
                    'label' => Language::service()->trans($forums ? 'community.quick.btn.forums.off' : 'community.quick.btn.forums.on', [], 'staff'),
                    'icon' => 'bi-chat-square-text',
                    'style' => 'btn-outline theme-primary',
                    'confirm' => '',
                ],
                [
                    'action' => 'toggle-shoutbox',
                    'label' => Language::service()->trans($shoutbox ? 'community.quick.btn.shoutbox.off' : 'community.quick.btn.shoutbox.on', [], 'staff'),
                    'icon' => 'bi-chat-dots',
                    'style' => 'btn-outline theme-primary',
                    'confirm' => '',
                ],
            ],
        ];
    }
}
