<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Common\Mail;
use JH\Language;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\ConfigGroupSection;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;

final class EmailConfigSection extends ConfigGroupSection
{
    protected function groupKey(): string
    {
        return 'email';
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'test-email') {
            return $ctx->isPost() ? $this->sendTestEmail($ctx) : Result::notFound();
        }

        $result = parent::handle($ctx);
        if ($result->kind !== 'view' || $result->target !== 'sections/config.latte') {
            return $result;
        }

        $cfg = Config::siteConfig();
        $defaultRecipient = trim((string) ($ctx->user['email'] ?? ''));
        if ($defaultRecipient === '') {
            $defaultRecipient = trim((string) ($cfg['SITEEMAIL'] ?? ''));
        }

        return Result::view($result->target, \array_merge($result->data, [
            'emailTestControls' => [
                'defaultRecipient' => $defaultRecipient,
                'driver' => strtolower(trim((string) ($cfg['mail_type'] ?? 'mail'))),
            ],
        ]));
    }

    private function sendTestEmail(Context $ctx): Result
    {
        $recipient = $ctx->str('recipient');
        if ($recipient === '' || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('email.test.invalid', [], 'staff'),
                'danger'
            );
        }

        $cfg = Config::siteConfig();
        $siteName = trim((string) ($cfg['SITENAME'] ?? 'Site'));
        $staffName = (string) ($ctx->user['username'] ?? 'Staff');
        $sent = Mail::sendNow(
            $recipient,
            $staffName,
            $siteName . ' — Test Email',
            '<p>This is a synchronous test email sent from the <strong>' . \htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . '</strong> Staff Panel.</p>',
            'This is a synchronous test email sent from the Staff Panel.'
        );

        if ($sent) {
            Audit::log($ctx, 'email.test', 'email:' . $recipient, ['driver' => (string) ($cfg['mail_type'] ?? 'mail')]);
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('email.test.sent', ['%email%' => $recipient], 'staff')
            );
        }

        $error = Mail::lastError() ?: 'Unknown transport error.';
        return Result::redirect(
            $ctx->baseUrl,
            Language::service()->trans('email.test.failed', ['%error%' => $error], 'staff'),
            'danger'
        );
    }
}
