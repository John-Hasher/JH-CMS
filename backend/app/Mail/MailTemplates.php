<?php
declare(strict_types=1);

namespace JH\Mail;

use InvalidArgumentException;

class MailTemplates
{
    private const COLOR_PRIMARY = '#2563eb';

    /**
     * Password reset email.
     *
     * @param array $contents Required: name, url, sitename. Optional: expires (e.g. "60 minutes")
     * @return array{subject: string, body: string, alt: string}
     */
    public static function passwordReset(array $contents): array
    {
        self::requireKeys($contents, ['name', 'url', 'sitename']);

        $rawName    = (string) $contents['name'];
        $rawUrl     = (string) $contents['url'];
        $rawSite    = (string) $contents['sitename'];
        $rawExpires = isset($contents['expires']) ? (string) $contents['expires'] : '';

        $name    = self::e($rawName);
        $url     = self::e($rawUrl);
        $site    = self::e($rawSite);
        $expires = $rawExpires !== ''
            ? 'This link will expire in <strong>' . self::e($rawExpires) . '</strong> and can only be used once.'
            : 'This link will expire shortly and can only be used once.';

        $subject = self::cleanSubject("Reset Your {$rawSite} Password");
        $button = self::button($url, 'Reset Password');

        $content = <<<HTML
<h2 style="margin:0 0 20px;color:#111827;font-size:26px;">Password Reset Request</h2>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">Hi <strong>{$name}</strong>,</p>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">
    We received a request to reset the password for your account. If you made this request,
    click the button below to choose a new password.
</p>

{$button}

<div style="background:#f8fafc;border-left:4px solid #2563eb;padding:15px;margin:30px 0;">
    <strong style="color:#111827;">Security Reminder</strong>
    <p style="margin:8px 0 0;color:#4b5563;font-size:14px;line-height:1.6;">
        {$expires} Never share your password or this link with anyone.
    </p>
</div>

<p style="margin:0;font-size:15px;line-height:1.7;color:#4b5563;">
    If you did not request a password reset, no action is required. Your current password will continue to work.
</p>

<hr style="border:none;border-top:1px solid #e5e7eb;margin:30px 0;">

<p style="margin:0 0 10px;font-size:13px;color:#6b7280;">
    Having trouble with the button? Copy and paste this link into your browser:
</p>
<p style="margin:0;word-break:break-all;background:#f9fafb;padding:12px;border:1px solid #e5e7eb;border-radius:6px;font-size:12px;">
    <a href="{$url}" style="color:#2563eb;">{$url}</a>
</p>

<p style="margin:35px 0 0;color:#111827;">
    Regards,<br><strong>The {$site} Team</strong>
</p>
HTML;

        $body = self::layout(
            $site,
            'Account Security',
            'Password Reset',
            "Use this link to reset your {$site} password.",
            $content
        );

        $expiryText = $rawExpires !== '' ? "This link expires in {$rawExpires} and can only be used once.\n\n" : '';

        $alt = "Hi {$rawName},\n\n"
             . "We received a request to reset your {$rawSite} password.\n\n"
             . "Use the following link to reset it:\n\n{$rawUrl}\n\n"
             . $expiryText
             . "If you did not request this change, you can safely ignore this email.\n\n"
             . "Regards,\nThe {$rawSite} Team";

        return ['subject' => $subject, 'body' => $body, 'alt' => $alt];
    }

    /**
     * Security alert sent when password login is locked after too many failed attempts.
     *
     * @param array $contents Required: name, url, sitename, attempts. Optional: ip, time
     * @return array{subject: string, body: string, alt: string}
     */
    public static function loginLockout(array $contents): array
    {
        self::requireKeys($contents, ['name', 'url', 'sitename', 'attempts']);

        $rawName     = (string) $contents['name'];
        $rawUrl      = (string) $contents['url'];
        $rawSite     = (string) $contents['sitename'];
        $rawAttempts = (int) $contents['attempts'];
        $rawIp       = isset($contents['ip']) ? (string) $contents['ip'] : '';
        $rawTime     = isset($contents['time']) ? (string) $contents['time'] : '';

        $name = self::e($rawName);
        $url  = self::e($rawUrl);
        $site = self::e($rawSite);

        $details = '';
        if ($rawIp !== '' || $rawTime !== '') {
            $details = '<p style="margin:8px 0 0;color:#4b5563;font-size:14px;line-height:1.6;">'
                . ($rawIp !== '' ? '<strong>IP Address:</strong> ' . self::e($rawIp) . '<br>' : '')
                . ($rawTime !== '' ? '<strong>Time:</strong> ' . self::e($rawTime) : '')
                . '</p>';
        }

        $subject = self::cleanSubject("Password Login Locked on {$rawSite}");
        $button  = self::button($url, 'Reset Password');

        $content = <<<HTML
<h2 style="margin:0 0 20px;color:#111827;font-size:26px;">Password Login Temporarily Locked</h2>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">Hi <strong>{$name}</strong>,</p>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">
    We detected <strong>{$rawAttempts}</strong> failed password login attempts on your <strong>{$site}</strong> account.
    To protect your account, password sign-in has been locked.
</p>

<div style="background:#fef2f2;border-left:4px solid #dc2626;padding:15px;margin:24px 0;">
    <strong style="color:#991b1b;">How to regain access</strong>
    <p style="margin:8px 0 0;color:#4b5563;font-size:14px;line-height:1.6;">
        You can still sign in immediately using a registered <strong>Passkey</strong>, or reset your password via
        <strong>Account Recovery</strong> below to unlock password login.
    </p>
    {$details}
</div>

{$button}

<p style="margin:0;font-size:15px;line-height:1.7;color:#4b5563;">
    If this wasn't you, we recommend resetting your password right away and enabling a Passkey or Two-Factor Authentication.
</p>

<p style="margin:35px 0 0;color:#111827;">
    Regards,<br><strong>The {$site} Team</strong>
</p>
HTML;

        $body = self::layout(
            $site,
            'Account Security',
            'Password Login Locked',
            "Password login was locked on your {$site} account after {$rawAttempts} failed attempts.",
            $content
        );

        $alt = "Hi {$rawName},\n\n"
             . "We detected {$rawAttempts} failed password login attempts on your {$rawSite} account. "
             . "To protect your account, password login has been locked.\n\n"
             . ($rawIp !== '' ? "IP Address: {$rawIp}\n" : '')
             . ($rawTime !== '' ? "Time: {$rawTime}\n\n" : "\n")
             . "You can still sign in with a registered Passkey, or reset your password via Account Recovery to unlock password login:\n\n"
             . "{$rawUrl}\n\n"
             . "Regards,\nThe {$rawSite} Team";

        return ['subject' => $subject, 'body' => $body, 'alt' => $alt];
    }

    /**
     * Registration / welcome email.
     *
     * @param array $contents Required: name, url, sitename. Optional: expires
     * @return array{subject: string, body: string, alt: string}
     */
    public static function registration(array $contents): array
    {
        self::requireKeys($contents, ['name', 'url', 'sitename']);

        $rawName = (string) $contents['name'];
        $rawUrl  = (string) $contents['url'];
        $rawSite = (string) $contents['sitename'];

        $name = self::e($rawName);
        $url  = self::e($rawUrl);
        $site = self::e($rawSite);

        $subject = self::cleanSubject("Welcome to {$rawSite}");
        $button = self::button($url, 'Confirm Email');

        $content = <<<HTML
<h2 style="margin:0 0 20px;color:#111827;font-size:26px;">Welcome aboard!</h2>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">Hi <strong>{$name}</strong>,</p>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">
    Thanks for creating an account with {$site}. Please confirm your email address to get started.
</p>

{$button}

<p style="margin:0 0 10px;font-size:13px;color:#6b7280;">
    Having trouble with the button? Copy and paste this link into your browser:
</p>
<p style="margin:0;word-break:break-all;background:#f9fafb;padding:12px;border:1px solid #e5e7eb;border-radius:6px;font-size:12px;">
    <a href="{$url}" style="color:#2563eb;">{$url}</a>
</p>

<p style="margin:35px 0 0;color:#111827;">
    Regards,<br><strong>The {$site} Team</strong>
</p>
HTML;

        $body = self::layout($site, 'Welcome', 'Welcome', "Confirm your email to get started with {$site}.", $content);

        $alt = "Hi {$rawName},\n\n"
             . "Thanks for creating an account with {$rawSite}.\n\n"
             . "Please confirm your email address using this link:\n\n{$rawUrl}\n\n"
             . "Regards,\nThe {$rawSite} Team";

        return ['subject' => $subject, 'body' => $body, 'alt' => $alt];
    }

    /* ---------------------------------------------------------------
     * Shared helpers
     * ------------------------------------------------------------- */

    /** Shared HTML shell. All arguments must already be HTML-escaped. */
    private static function layout(string $site, string $tagline, string $title, string $preheader, string $content): string
    {
        $year = date('Y');

        return <<<HTML
                <!DOCTYPE html>
                <html lang="en">
                <head>
                    <meta charset="UTF-8">
                    <meta name="viewport" content="width=device-width, initial-scale=1.0">
                    <meta name="color-scheme" content="light">
                <title>{$title}</title>
                </head>
                <body style="margin:0;padding:0;background:#f4f7fb;font-family:'Segoe UI',Helvetica,Arial,sans-serif;">
                    <div style="display:none;max-height:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px;color:#f4f7fb;">
                        {$preheader}
                    </div>

                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f7fb;padding:40px 20px;">
                    <tr><td align="center">
                    <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"
                        style="background:#ffffff;border-radius:12px;overflow:hidden;max-width:600px;width:100%;">
                    <tr>
                    <td align="center" bgcolor="#2563eb" style="background:#2563eb;padding:35px 30px;">
                        <h1 style="margin:0;color:#ffffff;font-size:30px;">{$site}</h1>
                        <p style="margin:8px 0 0;color:#dbeafe;font-size:14px;">{$tagline}</p>
                    </td>
                    </tr>

                    <tr>
                        <td style="padding:40px;">
                            {$content}
                        </td>
                    </tr>

                    <tr>
                        <td align="center" style="background:#f9fafb;padding:20px;border-top:1px solid #e5e7eb;">
                            <p style="margin:0;color:#6b7280;font-size:12px;">This is an automated email. Please do not reply.</p>
                            <p style="margin:10px 0 0;color:#9ca3af;font-size:12px;">{$year} - {$site}</p>
                        </td>
                    </tr>

                        </table>
                        </td>
                    </tr>
                    </table>

                </body>
                </html>
        HTML;
    }

    /** Outlook-safe "bulletproof" button. $url and $label must be escaped. */
    private static function button(string $url, string $label): string
    {
        $color = self::COLOR_PRIMARY;

        return <<<HTML
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
    <tr>
        <td align="center" style="padding:25px 0;">
            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                <tr>
                    <td align="center" bgcolor="{$color}" style="border-radius:8px;background:{$color};">
                        <a href="{$url}" target="_blank"
                           style="display:inline-block;padding:15px 35px;color:#ffffff;text-decoration:none;font-size:16px;font-weight:600;border-radius:8px;">
                            {$label}
                        </a>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
HTML;
    }

        /**
     * Sent after the account has been registered and/or verified.
     *
     * @param array $contents Required: name, sitename. Optional: url (login link)
     * @return array{subject: string, body: string, alt: string}
     */
    public static function registrationCompleted(array $contents): array
    {
        self::requireKeys($contents, ['name', 'sitename','url']);

        $rawName = (string) $contents['name'];
        $rawSite = (string) $contents['sitename'];
        $rawUrl  = isset($contents['url']) ? (string) $contents['url'] : '';

        $name = self::e($rawName);
        $site = self::e($rawSite);

        $subject = self::cleanSubject("Your {$rawSite} account is ready");

        // Heredocs can't call static methods, so build the button first.
        $button = $rawUrl !== '' ? self::button(self::e($rawUrl), 'Log In') : '';

        $content = <<<HTML
<h2 style="margin:0 0 20px;color:#111827;font-size:26px;">Registration Completed</h2>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">Hi <strong>{$name}</strong>,</p>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">
    Your account at <strong>{$site}</strong> has been registered and is ready to use.
</p>

{$button}

<p style="margin:35px 0 0;color:#111827;">
    Regards,<br><strong>The {$site} Team</strong>
</p>
HTML;

        $body = self::layout(
            $site,
            'Welcome',
            'Registration Complete',
            "Your {$site} account is ready to use.",
            $content
        );

        $alt = "Hi {$rawName},\n\n"
             . "Your account at {$rawSite} has been registered and is ready to use.\n\n"
             . ($rawUrl !== '' ? "Log in here: {$rawUrl}\n\n" : '')
             . "Regards,\n{$rawSite}";

        return ['subject' => $subject, 'body' => $body, 'alt' => $alt];
    }

    /**
     * Sent to the CURRENT address: confirm that the account owner asked to change the email address.
     *
     * @param array $contents Required: name, url, sitename, new_email. Optional: expires
     * @return array{subject: string, body: string, alt: string}
     */
    public static function emailChangeRequest(array $contents): array
    {
        self::requireKeys($contents, ['name', 'url', 'sitename', 'new_email']);

        $rawName = (string) $contents['name'];
        $rawUrl = (string) $contents['url'];
        $rawSite = (string) $contents['sitename'];
        $rawNew = (string) $contents['new_email'];
        $rawExpires = isset($contents['expires']) ? (string) $contents['expires'] : '1 hour';

        $name = self::e($rawName);
        $site = self::e($rawSite);
        $new = self::e($rawNew);
        $url = self::e($rawUrl);
        $expires = self::e($rawExpires);
        $button = self::button($url, 'Confirm Email Change');
        $subject = self::cleanSubject("Confirm your {$rawSite} email change");

        $content = <<<HTML
<h2 style="margin:0 0 20px;color:#111827;font-size:26px;">Confirm Email Change</h2>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">Hi <strong>{$name}</strong>,</p>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">
    A request was made to change the email address of your account to <strong>{$new}</strong>.
    If this was you, confirm the change with the button below.
</p>

{$button}

<div style="background:#f8fafc;border-left:4px solid #2563eb;padding:15px;margin:30px 0;">
    <strong style="color:#111827;">Security Reminder</strong>
    <p style="margin:8px 0 0;color:#4b5563;font-size:14px;line-height:1.6;">
        This link expires in <strong>{$expires}</strong>. If you did not ask for this change, ignore this email and
        consider changing your password: your email address will stay as it is.
    </p>
</div>

<p style="margin:0 0 10px;font-size:13px;color:#6b7280;">Having trouble with the button? Copy and paste this link into your browser:</p>
<p style="margin:0;word-break:break-all;background:#f9fafb;padding:12px;border:1px solid #e5e7eb;border-radius:6px;font-size:12px;">
    <a href="{$url}" style="color:#2563eb;">{$url}</a>
</p>

<p style="margin:35px 0 0;color:#111827;">
    Regards,<br><strong>The {$site} Team</strong>
</p>
HTML;

        $body = self::layout($site, 'Account Security', 'Confirm Email Change', "Confirm the change of your {$site} email address.", $content);

        $alt = "Hi {$rawName},\n\n"
             . "A request was made to change the email address of your {$rawSite} account to {$rawNew}.\n\n"
             . "If this was you, confirm the change with this link (valid for {$rawExpires}):\n\n{$rawUrl}\n\n"
             . "If you did not ask for this change, ignore this email: your address will stay as it is.\n\n"
             . "Regards,\nThe {$rawSite} Team";

        return ['subject' => $subject, 'body' => $body, 'alt' => $alt];
    }

    /**
     * Sent to both the old and the new address once the email address was changed.
     *
     * @param array $contents Required: name, sitename, old_email, new_email
     * @return array{subject: string, body: string, alt: string}
     */
    public static function emailChanged(array $contents): array
    {
        self::requireKeys($contents, ['name', 'sitename', 'old_email', 'new_email']);

        $rawName = (string) $contents['name'];
        $rawSite = (string) $contents['sitename'];
        $rawOld = (string) $contents['old_email'];
        $rawNew = (string) $contents['new_email'];

        $name = self::e($rawName);
        $site = self::e($rawSite);
        $old = self::e($rawOld);
        $new = self::e($rawNew);
        $subject = self::cleanSubject("Your {$rawSite} email address was changed");

        $content = <<<HTML
<h2 style="margin:0 0 20px;color:#111827;font-size:26px;">Email Address Changed</h2>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">Hi <strong>{$name}</strong>,</p>

<p style="margin:0 0 16px;font-size:16px;line-height:1.7;color:#4b5563;">
    The email address of your account at <strong>{$site}</strong> was changed from
    <strong>{$old}</strong> to <strong>{$new}</strong>.
</p>

<div style="background:#f8fafc;border-left:4px solid #2563eb;padding:15px;margin:30px 0;">
    <strong style="color:#111827;">Wasn't you?</strong>
    <p style="margin:8px 0 0;color:#4b5563;font-size:14px;line-height:1.6;">
        If you did not make this change, contact the site staff right away.
    </p>
</div>

<p style="margin:35px 0 0;color:#111827;">
    Regards,<br><strong>The {$site} Team</strong>
</p>
HTML;

        $body = self::layout($site, 'Account Security', 'Email Address Changed', "Your {$site} email address was changed.", $content);

        $alt = "Hi {$rawName},\n\n"
             . "The email address of your {$rawSite} account was changed from {$rawOld} to {$rawNew}.\n\n"
             . "If you did not make this change, contact the site staff right away.\n\n"
             . "Regards,\nThe {$rawSite} Team";

        return ['subject' => $subject, 'body' => $body, 'alt' => $alt];
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Prevent header injection via newlines in the subject. */
    private static function cleanSubject(string $subject): string
    {
        return trim(preg_replace('/[\r\n]+/', ' ', $subject));
    }

    private static function requireKeys(array $contents, array $keys): void
    {
        foreach ($keys as $key) {
            if (!isset($contents[$key]) || $contents[$key] === '') {
                throw new InvalidArgumentException("Missing required mail template key: '{$key}'");
            }
        }
    }
}
