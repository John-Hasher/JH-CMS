<?php
declare(strict_types=1);

namespace JH\Security;

use JH\Common\Config;
use JH\Network\HttpClientFactory;
use ZxcvbnPhp\Zxcvbn;

/**
 * Password quality estimator (zxcvbn) with optional k-anonymity Have I Been Pwned range check.
 */
final class PasswordStrength
{
    /**
     * @param list<string> $userInputs Context strings (username, email) that should lower the password score
     * @return array{ok:bool,score:int,errorKey:?string,feedback:string}
     */
    public static function check(string $password, array $userInputs = []): array
    {
        $inputs = array_values(array_filter(array_map('trim', $userInputs), static fn(string $v): bool => $v !== ''));
        $zxcvbn = new Zxcvbn();
        $result = $zxcvbn->passwordStrength($password, $inputs);
        $score = (int) ($result['score'] ?? 0);
        $warning = (string) ($result['feedback']['warning'] ?? '');

        if ($score < 2) {
            return [
                'ok'       => false,
                'score'    => $score,
                'errorKey' => 'password.weak',
                'feedback' => $warning,
            ];
        }

        if (!empty(Config::siteConfig()['hibp_password_check']) && self::isBreached($password)) {
            return [
                'ok'       => false,
                'score'    => $score,
                'errorKey' => 'password.breached',
                'feedback' => 'Password found in public data breaches.',
            ];
        }

        return [
            'ok'       => true,
            'score'    => $score,
            'errorKey' => null,
            'feedback' => $warning,
        ];
    }

    /**
     * K-anonymity SHA-1 prefix check against Have I Been Pwned API (never transmits the password or full hash).
     * Fails open on any timeout or network error so registration never breaks offline.
     */
    public static function isBreached(string $password): bool
    {
        try {
            $sha1 = strtoupper(sha1($password));
            $prefix = substr($sha1, 0, 5);
            $suffix = substr($sha1, 5);

            $client = HttpClientFactory::get([
                'timeout'     => 1.5,
                'max_duration' => 2.0,
            ]);
            $response = $client->request('GET', 'https://api.pwnedpasswords.com/range/' . $prefix, [
                'headers' => [
                    'Add-Padding' => 'true',
                    'User-Agent'  => 'JH-SecurityCheck/1.0',
                ],
            ]);
            if ($response->getStatusCode() !== 200) {
                return false;
            }
            $body = $response->getContent(false);
            foreach (explode("\n", $body) as $line) {
                $parts = explode(':', trim($line), 2);
                if (count($parts) === 2 && strcasecmp($parts[0], $suffix) === 0 && (int) $parts[1] > 0) {
                    return true;
                }
            }
        } catch (\Throwable) {
        }
        return false;
    }
}
