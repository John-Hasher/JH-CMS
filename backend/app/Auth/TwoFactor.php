<?php
declare(strict_types=1);

namespace JH\Auth;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use InvalidArgumentException;
use JH\DB\Dbexec;
use JH\Security\SecretBox;
use OTPHP\TOTP;

/** TOTP two-factor authentication (authenticator apps) with single-use recovery codes. */
final class TwoFactor
{
    public const RECOVERY_CODES = 8;

    public function __construct(private Dbexec $db = new Dbexec(true))
    {
    }

    public function isEnabled(int $userId): bool
    {
        $row = $this->db->run('SELECT enabled FROM user_totp WHERE user_id = ?', [$userId], 'FETCH');
        return is_array($row) && (int) $row['enabled'] === 1;
    }

    /** True when the user has either TOTP 2FA enabled or at least one registered WebAuthn passkey. */
    public function hasAnyFactor(int $userId): bool
    {
        if ($userId < 1) {
            return false;
        }
        if ($this->isEnabled($userId)) {
            return true;
        }
        try {
            return (int) $this->db->run('SELECT COUNT(*) FROM pkauth WHERE userid = ?', [$userId], 'COUNT') > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Secret of a started but not yet confirmed setup. */
    public function pendingSecret(int $userId): ?string
    {
        $row = $this->db->run('SELECT secret, enabled FROM user_totp WHERE user_id = ?', [$userId], 'FETCH');
        return is_array($row) && (int) $row['enabled'] === 0 ? SecretBox::decrypt((string) $row['secret']) : null;
    }

    /** Creates (or reuses) a not yet active secret for the setup screen. */
    public function beginSetup(int $userId): string
    {
        $row = $this->db->run('SELECT secret, enabled FROM user_totp WHERE user_id = ?', [$userId], 'FETCH');
        if (is_array($row) && (int) $row['enabled'] === 1) throw new InvalidArgumentException('settings.2fa.already');
        if (is_array($row)) return SecretBox::decrypt((string) $row['secret']);
        $secret = \ParagonIE\ConstantTime\Base32::encodeUpperUnpadded(random_bytes(20));
        $stored = SecretBox::encrypt($secret);
        $this->db->run(
            'INSERT INTO user_totp (user_id, secret, enabled, recovery_codes, last_step, created_at) VALUES (?, ?, 0, NULL, 0, ?)',
            [$userId, $stored, date('Y-m-d H:i:s')], 'STATUS'
        );
        return $secret;
    }

    public function provisioningUri(string $secret, string $account, string $issuer): string
    {
        $totp = TOTP::createFromSecret($secret);
        $totp->setLabel($account);
        $totp->setIssuer($issuer);
        return $totp->getProvisioningUri();
    }

    public function qrSvg(string $uri): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(200, 1), new SvgImageBackEnd()));
        return 'data:image/svg+xml;base64,' . base64_encode($writer->writeString($uri));
    }

    /** @return list<string> plain recovery codes, shown once */
    public function enable(int $userId, string $code): array
    {
        $row = $this->db->run('SELECT secret, enabled FROM user_totp WHERE user_id = ?', [$userId], 'FETCH');
        if (!is_array($row) || (int) $row['enabled'] === 1) throw new InvalidArgumentException('settings.2fa.invalid.setup');
        $step = $this->matchStep(SecretBox::decrypt((string) $row['secret']), $code, 0);
        if ($step === null) throw new InvalidArgumentException('settings.2fa.code.invalid');
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $codes[] = strtolower(bin2hex(random_bytes(3)) . '-' . bin2hex(random_bytes(3)));
        }
        $this->db->run(
            'UPDATE user_totp SET enabled = 1, recovery_codes = ?, last_step = ? WHERE user_id = ?',
            [json_encode(array_map([$this, 'hashCode'], $codes)), $step, $userId], 'STATUS'
        );
        return $codes;
    }

    public function disable(int $userId, string $password, string $code): void
    {
        $auth = $this->db->run('SELECT password FROM auth WHERE id = ?', [$userId], 'FETCH');
        if (!is_array($auth) || !password_verify($password, (string) $auth['password'])) {
            throw new InvalidArgumentException('settings.invalid.current.password');
        }
        if (!$this->verify($userId, $code)) throw new InvalidArgumentException('settings.2fa.code.invalid');
        $this->db->run('DELETE FROM user_totp WHERE user_id = ?', [$userId], 'STATUS');
    }

    /** Accepts a current authenticator code (never twice) or an unused recovery code. */
    public function verify(int $userId, string $code): bool
    {
        $row = $this->db->run('SELECT secret, enabled, recovery_codes, last_step FROM user_totp WHERE user_id = ?', [$userId], 'FETCH');
        if (!is_array($row) || (int) $row['enabled'] !== 1) return false;
        $code = trim($code);

        $step = $this->matchStep(SecretBox::decrypt((string) $row['secret']), $code, (int) $row['last_step']);
        if ($step !== null) {
            return (bool) $this->db->run(
                'UPDATE user_totp SET last_step = ? WHERE user_id = ? AND last_step < ?', [$step, $userId, $step], 'STATUS'
            );
        }

        $hash = $this->hashCode($code);
        $codes = json_decode((string) $row['recovery_codes'], true);
        $codes = is_array($codes) ? $codes : [];
        $at = false;
        foreach ($codes as $idx => $storedHash) {
            if (is_string($storedHash) && hash_equals($storedHash, $hash)) {
                $at = $idx;
                break;
            }
        }
        if ($at === false) return false;
        unset($codes[$at]);
        return (bool) $this->db->run(
            'UPDATE user_totp SET recovery_codes = ? WHERE user_id = ? AND recovery_codes = ?',
            [json_encode(array_values($codes)), $userId, $row['recovery_codes']], 'STATUS'
        );
    }

    /** @return int|null matched time step greater than $after */
    private function matchStep(string $secret, string $code, int $after): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        if (!preg_match('/^\d{6}$/', $code)) return null;
        $totp = TOTP::createFromSecret($secret);
        $now = time();
        foreach ([0, -1, 1] as $offset) {
            $time = $now + $offset * $totp->getPeriod();
            $step = intdiv($time, $totp->getPeriod());
            if ($step > $after && hash_equals($totp->at($time), $code)) return $step;
        }
        return null;
    }

    private function hashCode(string $code): string
    {
        return hash('sha256', strtolower(trim($code)));
    }
}
