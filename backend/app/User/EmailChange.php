<?php
declare(strict_types=1);

namespace JH\User;

use Closure;
use InvalidArgumentException;
use JH\Common\Config;
use JH\Common\Mail;
use JH\DB\Dbexec;
use JH\Mail\MailTemplates;

/** Email change: a link sent to the CURRENT address authorizes the change; both addresses are notified afterwards. */
final class EmailChange
{
    public const TTL = 3600;

    private Closure $mailer;
    private array $site;

    public function __construct(private Dbexec $db = new Dbexec(true), ?callable $mailer = null, ?array $site = null)
    {
        $this->mailer = $mailer !== null ? Closure::fromCallable($mailer) : static fn(string $to, string $name, string $subject, string $body, string $alt): bool => Mail::send($to, $name, $subject, $body, $alt);
        $this->site = $site ?? Config::siteConfig();
    }

    public function request(int $userId, string $newEmail, bool $confirmed): void
    {
        if (!$confirmed) throw new InvalidArgumentException('settings.email.confirm.required');
        $newEmail = strtolower(trim($newEmail));
        $user = $this->db->run('SELECT id, username, email FROM users WHERE id = ?', [$userId], 'FETCH');
        if (!is_array($user)) throw new InvalidArgumentException('settings.invalid.input');
        $this->validate($userId, $newEmail, (string) $user['email']);

        $token = bin2hex(random_bytes(32));
        $now = time();
        $this->db->run(
            'REPLACE INTO email_change_requests (user_id, new_email, token_hash, expires_at, created_at) VALUES (?, ?, ?, ?, ?)',
            [$userId, $newEmail, hash('sha256', $token), date('Y-m-d H:i:s', $now + self::TTL), date('Y-m-d H:i:s', $now)], 'STATUS'
        );
        $mail = MailTemplates::emailChangeRequest([
            'name' => (string) $user['username'],
            'url' => rtrim((string) $this->site['SITEURL'], '/') . '/account/email-confirm/' . $token . '/',
            'sitename' => (string) $this->site['SITENAME'],
            'new_email' => $newEmail,
            'expires' => '1 hour',
        ]);
        $this->send((string) $user['email'], (string) $user['username'], $mail);
    }

    /** @return array{old:string,new:string} */
    public function confirm(int $userId, string $token): array
    {
        $row = $token === '' ? null : $this->db->run(
            'SELECT new_email, expires_at FROM email_change_requests WHERE user_id = ? AND token_hash = ?',
            [$userId, hash('sha256', $token)], 'FETCH'
        );
        if (!is_array($row) || strtotime((string) $row['expires_at']) < time()) {
            throw new InvalidArgumentException('settings.email.link.invalid');
        }
        $user = $this->db->run('SELECT id, username, email FROM users WHERE id = ?', [$userId], 'FETCH');
        if (!is_array($user)) throw new InvalidArgumentException('settings.email.link.invalid');
        $old = (string) $user['email'];
        $new = (string) $row['new_email'];
        $this->validate($userId, $new, $old);

        $this->db->begin();
        try {
            $this->db->run('UPDATE users SET email = ? WHERE id = ?', [$new, $userId], 'STATUS');
            $this->db->run('DELETE FROM email_change_requests WHERE user_id = ?', [$userId], 'STATUS');
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $mail = MailTemplates::emailChanged([
            'name' => (string) $user['username'],
            'sitename' => (string) $this->site['SITENAME'],
            'old_email' => $old,
            'new_email' => $new,
        ]);
        foreach ([$old, $new] as $address) {
            try {
                ($this->mailer)($address, (string) $user['username'], $mail['subject'], $mail['body'], $mail['alt']);
            } catch (\Throwable) {
                // Notification delivery failure must not report failure after the email change already committed.
            }
        }
        return ['old' => $old, 'new' => $new];
    }

    private function validate(int $userId, string $email, string $current): void
    {
        if ($email === '' || strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('settings.email.invalid');
        }
        if ($email === strtolower($current)) throw new InvalidArgumentException('settings.email.same');
        $domain = substr((string) strrchr($email, '@'), 1);
        $banned = $this->db->run('SELECT 1 AS x FROM email_blacklist WHERE value = ? OR value = ? LIMIT 1', [$email, $domain], 'FETCH');
        if (!empty($banned)) throw new InvalidArgumentException('settings.email.banned');
        $taken = $this->db->run('SELECT 1 AS x FROM users WHERE email = ? AND id <> ? LIMIT 1', [$email, $userId], 'FETCH');
        if (!empty($taken)) throw new InvalidArgumentException('settings.email.taken');
    }

    private function send(string $to, string $name, array $mail): void
    {
        if (!($this->mailer)($to, $name, $mail['subject'], $mail['body'], $mail['alt'])) {
            throw new \RuntimeException('Mail could not be sent');
        }
    }
}
