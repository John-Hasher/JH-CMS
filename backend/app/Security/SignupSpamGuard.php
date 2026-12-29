<?php
declare(strict_types=1);

namespace JH\Security;

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Init\Init;
use JH\Log;

/**
 * Evaluates registration attempts for disposable email domains, rapid IP signups,
 * weak zxcvbn password scores, and suspicious/mismatched proxy headers.
 */
final class SignupSpamGuard
{
    private const array DEFAULT_DISPOSABLE_DOMAINS = [
        '10minutemail.com', '10minutemail.net', '20minutemail.com', 'burnermail.io',
        'dispostable.com', 'discard.email', 'dropmail.me', 'emailondeck.com',
        'fakeinbox.com', 'getairmail.com', 'getnada.com', 'guerrillamail.biz',
        'guerrillamail.com', 'guerrillamail.de', 'guerrillamail.info', 'guerrillamail.net',
        'guerrillamail.org', 'harakirimail.com', 'incognitomail.org', 'inboxkitten.com',
        'jetable.org', 'mailcatch.com', 'maildrop.cc', 'mailinator.com',
        'mailinator.net', 'mailnesia.com', 'mailnull.com', 'mintemail.com',
        'minutemail.com', 'mohmal.com', 'mytemp.email', 'nada.email',
        'noclickemail.com', 'sharklasers.com', 'spam4.me', 'spambox.us',
        'spamgourmet.com', 'temp-mail.io', 'temp-mail.org', 'tempail.com',
        'tempmail.com', 'tempmail.de', 'tempmail.net', 'tempmail.plus',
        'tempmailo.com', 'tempomail.fr', 'throwawaymail.com', 'trashmail.com',
        'trashmail.de', 'trashmail.net', 'trashmail.org', 'wegwerfmail.de',
        'yopmail.com', 'yopmail.fr', 'yopmail.net',
    ];

    /**
     * @return array<string, true>
     */
    private static function domainSet(?array $config = null): array
    {
        $config ??= Config::siteConfig();
        $set = array_fill_keys(self::DEFAULT_DISPOSABLE_DOMAINS, true);

        $extra = trim((string) ($config['disposable_email_domains'] ?? ''));
        if ($extra !== '') {
            foreach (preg_split('/[\s,;]+/', strtolower($extra)) ?: [] as $d) {
                $d = trim($d, '.');
                if ($d !== '' && str_contains($d, '.')) {
                    $set[$d] = true;
                }
            }
        }
        return $set;
    }

    public static function isDisposableEmail(string $email, ?array $config = null): bool
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }
        $domain = strtolower(trim(substr($email, $at + 1), '.'));
        if ($domain === '') {
            return false;
        }

        $set = self::domainSet($config);
        if (isset($set[$domain])) {
            return true;
        }

        $parts = explode('.', $domain);
        while (\count($parts) > 2) {
            array_shift($parts);
            if (isset($set[implode('.', $parts)])) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{allowed: bool, score: int, reasons: list<string>, errorKey: ?string}
     */
    public static function assess(string $email, string $username, string $password, string $ip, ?Dbexec $db = null, ?array $config = null): array
    {
        $config ??= Config::siteConfig();
        $enabled = !array_key_exists('signup_spam_guard', $config) || !empty($config['signup_spam_guard']);
        if (!$enabled) {
            return ['allowed' => true, 'score' => 0, 'reasons' => [], 'errorKey' => null];
        }

        $score = 0;
        $reasons = [];

        if (!InputValidator::isValidEmail($email)) {
            return [
                'allowed'  => false,
                'score'    => 100,
                'reasons'  => ['invalid_email_rfc'],
                'errorKey' => 'email.invalid',
            ];
        }

        if (self::isDisposableEmail($email, $config)) {
            return [
                'allowed'  => false,
                'score'    => 100,
                'reasons'  => ['disposable_email'],
                'errorKey' => 'email.disposable',
            ];
        }

        // 1. Rapid IP registrations (DB 24h count + Redis/cache 1h attempt velocity)
        if ($ip !== '' && $ip !== '0.0.0.0') {
            try {
                $db ??= new Dbexec(true);
                $recentUsers = (int) $db->run(
                    'SELECT COUNT(*) FROM users WHERE ip = ? AND added >= (NOW() - INTERVAL 1 DAY)',
                    [$ip],
                    'COUNT'
                );
                if ($recentUsers >= 3) {
                    $score += 60;
                    $reasons[] = 'ip_24h_registrations>=' . $recentUsers;
                } elseif ($recentUsers >= 2) {
                    $score += 35;
                    $reasons[] = 'ip_24h_registrations=' . $recentUsers;
                }
            } catch (\Throwable) {
            }

            try {
                $cache = Init::cache();
                $ipKey = 'signup_vel_' . hash('sha256', $ip);
                $attempts = (int) ($cache->get($ipKey) ?: 0) + 1;
                $cache->set($ipKey, $attempts, 3600);
                if ($attempts >= 6) {
                    $score += 45;
                    $reasons[] = 'ip_1h_velocity=' . $attempts;
                } elseif ($attempts >= 4) {
                    $score += 25;
                    $reasons[] = 'ip_1h_velocity=' . $attempts;
                }
            } catch (\Throwable) {
            }
        }

        // 2. Weak zxcvbn score check (score 0-1 is weak; 2+ is acceptable)
        try {
            $pw = PasswordStrength::check($password, [$username, $email], 0);
            if (($pw['score'] ?? 2) < 2) {
                $score += 25;
                $reasons[] = 'weak_zxcvbn_score=' . (int) ($pw['score'] ?? 0);
            }
        } catch (\Throwable) {
        }

        // 3. Mismatched proxy headers or missing User-Agent
        $xff = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $ua = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($ua === '') {
            $score += 15;
            $reasons[] = 'empty_user_agent';
        }
        if ($xff !== '') {
            $hops = array_values(array_filter(array_map('trim', explode(',', $xff))));
            $firstHop = $hops[0] ?? '';
            $remotePublic = $remoteAddr !== '' && filter_var($remoteAddr, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
            if (\count($hops) > 3 || ($remotePublic && $firstHop !== '' && $firstHop !== $remoteAddr)) {
                $score += 20;
                $reasons[] = 'proxy_header_mismatch';
            }
        }

        if ($score >= 30) {
            try {
                (new Log())->warning('security', 'Signup spam risk flagged', [
                    'username' => $username,
                    'ip'       => $ip,
                    'score'    => $score,
                    'reasons'  => $reasons,
                ]);
            } catch (\Throwable) {
            }
        }

        if ($score >= 60) {
            return [
                'allowed'  => false,
                'score'    => $score,
                'reasons'  => $reasons,
                'errorKey' => 'signup.spam.blocked',
            ];
        }

        return [
            'allowed'  => true,
            'score'    => $score,
            'reasons'  => $reasons,
            'errorKey' => null,
        ];
    }
}
