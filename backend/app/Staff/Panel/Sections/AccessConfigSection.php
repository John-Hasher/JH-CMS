<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Language;
use JH\Network\GeoIp;
use JH\Security\SecretBox;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\ConfigGroupSection;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;

final class AccessConfigSection extends ConfigGroupSection
{
    protected function groupKey(): string
    {
        return 'access';
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'toggle-csp') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'csp_enforce', 'access.toggle.csp') : Result::notFound();
        }
        if ($ctx->action === 'toggle-invite-only') {
            return $ctx->isPost() ? $this->toggleBoolSetting($ctx, 'INVITEONLY', 'access.toggle.invite') : Result::notFound();
        }
        if ($ctx->action === 'purge-sessions') {
            return $ctx->isPost() ? $this->purgeExpiredSessions($ctx) : Result::notFound();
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

        $flashKey = $key === 'csp_enforce'
            ? ($next ? 'access.quick.csp.on' : 'access.quick.csp.off')
            : ($next ? 'access.quick.invite.on' : 'access.quick.invite.off');

        return Result::redirect($ctx->baseUrl, Language::service()->trans($flashKey, [], 'staff'));
    }

    private function purgeExpiredSessions(Context $ctx): Result
    {
        $purged = 0;
        try {
            $stmt = $ctx->db->run('DELETE FROM user_sessions WHERE last_active < NOW() - INTERVAL 30 DAY');
            if ($stmt instanceof \PDOStatement) {
                $purged = $stmt->rowCount();
            }
            Audit::log($ctx, 'access.purge.sessions', 'user_sessions', ['purged' => $purged]);
        } catch (\Throwable $e) {
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('access.quick.sessions.failed', ['%error%' => $e->getMessage()], 'staff'),
                'danger'
            );
        }

        return Result::redirect(
            $ctx->baseUrl,
            Language::service()->trans('access.quick.sessions.purged', ['%count%' => $purged], 'staff')
        );
    }

    private static function buildQuickControls(): array
    {
        $cfg = Config::siteConfig();
        $cspEnforce = (bool) ($cfg['csp_enforce'] ?? false);
        $inviteOnly = (bool) ($cfg['INVITEONLY'] ?? false);
        $hibp = (bool) ($cfg['hibp_password_check'] ?? false);
        $geoip = GeoIp::status();
        $secretBox = SecretBox::status();

        return [
            'heading' => Language::service()->trans('access.quick.heading', [], 'staff'),
            'help' => Language::service()->trans('access.quick.help', [], 'staff'),
            'icon' => 'bi-shield-check',
            'badges' => [
                [
                    'text' => Language::service()->trans($cspEnforce ? 'home.status.csp.enforced' : 'home.status.csp.report', [], 'staff'),
                    'theme' => $cspEnforce ? 'theme-success' : 'theme-warning',
                ],
                [
                    'text' => Language::service()->trans($inviteOnly ? 'access.quick.badge.invite.on' : 'access.quick.badge.invite.off', [], 'staff'),
                    'theme' => $inviteOnly ? 'theme-primary' : 'theme-secondary',
                ],
                [
                    'text' => Language::service()->trans($hibp ? 'access.quick.badge.hibp.on' : 'access.quick.badge.hibp.off', [], 'staff'),
                    'theme' => $hibp ? 'theme-success' : 'theme-secondary',
                ],
                [
                    'text' => Language::service()->trans($geoip['available'] ? 'access.quick.badge.geoip.ok' : 'access.quick.badge.geoip.missing', [], 'staff'),
                    'theme' => $geoip['available'] ? 'theme-success' : 'theme-warning',
                ],
                [
                    'text' => Language::service()->trans($secretBox['configured'] ? 'home.status.secretbox.ok' : 'home.status.secretbox.missing', [], 'staff'),
                    'theme' => $secretBox['configured'] ? 'theme-success' : 'theme-danger',
                ],
            ],
            'actions' => [
                [
                    'action' => 'toggle-csp',
                    'label' => Language::service()->trans($cspEnforce ? 'access.quick.btn.csp.off' : 'access.quick.btn.csp.on', [], 'staff'),
                    'icon' => 'bi-shield-lock',
                    'style' => $cspEnforce ? 'btn-outline theme-warning' : 'btn-outline theme-primary',
                    'confirm' => !$cspEnforce ? Language::service()->trans('access.quick.confirm.csp', [], 'staff') : '',
                ],
                [
                    'action' => 'toggle-invite-only',
                    'label' => Language::service()->trans($inviteOnly ? 'access.quick.btn.invite.off' : 'access.quick.btn.invite.on', [], 'staff'),
                    'icon' => 'bi-envelope-paper',
                    'style' => 'btn-outline theme-primary',
                    'confirm' => '',
                ],
                [
                    'action' => 'purge-sessions',
                    'label' => Language::service()->trans('access.quick.btn.purge.sessions', [], 'staff'),
                    'icon' => 'bi-person-x',
                    'style' => 'btn-outline theme-danger',
                    'confirm' => '',
                ],
            ],
        ];
    }
}
