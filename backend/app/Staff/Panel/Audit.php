<?php
declare(strict_types=1);

namespace JH\Staff\Panel;

use JH\Common\Config;
use JH\Common\Mail;
use JH\Log;
use JH\Network\HttpClientFactory;
use JH\Security\IpGuard;

/** Records who changed what. Call it inside the same transaction as the change. */
final class Audit
{
    private const array ALERT_PREFIXES = [
        'role.',
        'config.',
        'access.',
        'users.ban',
        'users.delete',
        'users.role',
        'api_key.',
        'api.toggle',
        'gallery.delete',
        'site.maintenance',
        'staff.',
    ];

    /**
     * @param string $action e.g. 'role.update'
     * @param string $target e.g. 'role:5 Moderator'
     */
    public static function log(Context $ctx, string $action, string $target, array $details = []): void
    {
        $actorName = mb_substr((string) ($ctx->user['username'] ?? ''), 0, 64);
        $actionClean = mb_substr($action, 0, 48);
        $targetClean = mb_substr($target, 0, 96);
        $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
        $detailsJson = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: null;

        $ctx->db->run(
            'INSERT INTO staff_audit (actor_id, actor_name, action, target, details, ip) VALUES (?, ?, ?, ?, ?, ?)',
            [
                $ctx->userId(),
                $actorName,
                $actionClean,
                $targetClean,
                $detailsJson,
                $ip,
            ]
        );

        if (self::isSensitiveAction($actionClean)) {
            self::sendAlerts($actorName, $actionClean, $targetClean, $ip, $details);
        }
    }

    public static function isSensitiveAction(string $action): bool
    {
        foreach (self::ALERT_PREFIXES as $prefix) {
            if (str_starts_with($action, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private static function sendAlerts(string $actor, string $action, string $target, string $ip, array $details): void
    {
        try {
            $cfg = Config::siteConfig();
            $webhook = trim((string) ($cfg['audit_alert_webhook'] ?? ''));
            $email = trim((string) ($cfg['audit_alert_email'] ?? ''));
            if ($webhook === '' && $email === '') {
                return;
            }

            $siteName = (string) ($cfg['SITENAME'] ?? 'JH');
            $time = gmdate('Y-m-d H:i:s') . ' UTC';
            $summary = "[{$siteName}] Staff audit: {$actor} performed {$action} on {$target} (IP: {$ip}) at {$time}";

            if ($webhook !== '' && \JH\Security\InputValidator::isSafeWebhookUrl($webhook)) {
                try {
                    $resolved = IpGuard::resolvePublicIps($webhook, ['https', 'http']);
                    if ($resolved === null) {
                        Log::shared()->warning('audit', 'Blocked non-public audit webhook URL');
                    } else {
                        $payload = [
                            'content' => $summary,
                            'text'    => $summary,
                            'event'   => [
                                'site'    => $siteName,
                                'actor'   => $actor,
                                'action'  => $action,
                                'target'  => $target,
                                'ip'      => $ip,
                                'time'    => $time,
                                'details' => $details,
                            ],
                        ];
                        HttpClientFactory::get(['max_redirects' => 0])->request('POST', $webhook, [
                            'json'          => $payload,
                            'timeout'       => 2.0,
                            'max_duration'  => 2.5,
                            'max_redirects' => 0,
                            'resolve'       => [$resolved['host'] => $resolved['ip']],
                        ])->getStatusCode();
                    }
                } catch (\Throwable $e) {
                    Log::shared()->warning('audit', 'Failed to deliver security alert webhook', [
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($email !== '' && \JH\Security\InputValidator::isValidEmail($email)) {
                try {
                    $detailsText = json_encode($details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
                    Mail::send(
                        $email,
                        "[{$siteName}] Security Alert: {$action}",
                        $summary . "\n\nDetails:\n" . $detailsText,
                        '<p>' . htmlspecialchars($summary, ENT_QUOTES, 'UTF-8') . '</p><pre>' . htmlspecialchars($detailsText, ENT_QUOTES, 'UTF-8') . '</pre>'
                    );
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable) {
        }
    }
}
