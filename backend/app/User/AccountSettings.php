<?php
declare(strict_types=1);

namespace JH\User;

use DateTimeImmutable;
use InvalidArgumentException;
use JH\Auth\Register;
use JH\Common\Time;
use JH\DB\Dbexec;
use JH\Security\PasswordStrength;
use JH\Security\SessionRegistry;
use RuntimeException;
use Throwable;

final class AccountSettings
{
    public function __construct(private Dbexec $db = new Dbexec(true))
    {
    }

    public function load(int $userId): ?array
    {
        $row = $this->db->run(
            'SELECT id, username, email, age, gender, country, avatar, signature, tz, language, privacy, hideshoutbox, acceptpms FROM users WHERE id = ?',
            [$userId], 'FETCH'
        );
        return is_array($row) ? $row : null;
    }

    public const VISIBILITY_FIELDS = ['show_country', 'show_birthday', 'show_uploads', 'show_friends'];
    public const VISIBILITY_LEVELS = ['public', 'friends', 'private'];
    public const MESSAGE_PRIVACY_LEVELS = ['all', 'friends', 'staff'];

    /** @return array<string,string> profile visibility levels; defaults apply when unset or not yet migrated */
    public function visibility(int $userId): array
    {
        $levels = array_fill_keys(self::VISIBILITY_FIELDS, 'public');
        try {
            $row = $this->db->run('SELECT ' . implode(', ', self::VISIBILITY_FIELDS) . ' FROM user_settings WHERE user_id = ?', [$userId], 'FETCH');
        } catch (Throwable) {
            return $levels;
        }
        if (is_array($row)) {
            foreach (self::VISIBILITY_FIELDS as $field) {
                if (in_array($row[$field] ?? null, self::VISIBILITY_LEVELS, true)) $levels[$field] = $row[$field];
            }
        }
        return $levels;
    }

    public static function canView(string $level, bool $owner, bool $staff, bool $friend): bool
    {
        if ($owner || $staff || $level === 'public') return true;
        return $level === 'friends' && $friend;
    }

    public static function canMessage(string $acceptPms, bool $owner, bool $staff, bool $friend): bool
    {
        if ($owner || $staff || $acceptPms === 'all') {
            return true;
        }
        return $acceptPms === 'friends' && $friend;
    }

    private function ensureVisibilityColumns(): void
    {
        if (is_array($this->db->run("SHOW COLUMNS FROM user_settings LIKE 'show_country'", [], 'FETCH'))) return;
        $this->db->run(
            "ALTER TABLE user_settings
                ADD COLUMN show_country VARCHAR(10) NOT NULL DEFAULT 'public',
                ADD COLUMN show_birthday VARCHAR(10) NOT NULL DEFAULT 'public',
                ADD COLUMN show_uploads VARCHAR(10) NOT NULL DEFAULT 'public',
                ADD COLUMN show_friends VARCHAR(10) NOT NULL DEFAULT 'public'",
            [], 'STATUS'
        );
    }

    public function countries(): array
    {
        return $this->db->run('SELECT id, name FROM countries ORDER BY name, id', [], 'ALL');
    }

    public function galleryImages(int $userId): array
    {
        return $this->db->run(
            'SELECT id, filename, custom_title FROM images WHERE user_id = ? ORDER BY id DESC',
            [$userId], 'ALL'
        );
    }

    public static function normalizePasskeyDeviceName(?string $name, string $fallbackUserAgent = ''): string
    {
        $clean = (string) ($name ?? '');
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $clean) ?? '';
        $clean = preg_replace('/\s+/', ' ', $clean) ?? '';
        $clean = trim($clean);
        if ($clean !== '') {
            return mb_substr($clean, 0, 100);
        }
        $ua = trim($fallbackUserAgent);
        if ($ua !== '') {
            return mb_substr(SessionRegistry::describeAgent($ua), 0, 100);
        }
        return '';
    }

    /**
     * @return array{display: string, is_legacy_ua: bool, raw: string}
     */
    public static function formatPasskeyDeviceName(?string $storedName): array
    {
        $raw = trim((string) $storedName);
        $isLegacyUa = $raw !== '' && (
            str_starts_with($raw, 'Mozilla/')
            || str_starts_with($raw, 'Opera/')
            || (mb_strlen($raw) > 80 && str_contains($raw, '(') && str_contains($raw, ')'))
        );
        $display = $isLegacyUa ? SessionRegistry::describeAgent($raw) : $raw;
        return [
            'display' => $display,
            'is_legacy_ua' => $isLegacyUa,
            'raw' => $raw,
        ];
    }

    public static function passkeyDeviceIcon(string $displayName, string $rawName = ''): string
    {
        $haystack = strtolower(trim($displayName . ' ' . $rawName));
        if ($haystack === '') {
            return 'bi-key-fill';
        }
        foreach (['yubikey', 'yubico', 'titan', 'solokey', 'nitrokey', 'feitian', 'onlykey', 'fido', 'security key', 'usb', 'dongle', 'hardware'] as $kw) {
            if (str_contains($haystack, $kw)) {
                return 'bi-usb-drive';
            }
        }
        foreach (['iphone', 'ipad', 'ios', 'android', 'pixel', 'galaxy', 'samsung', 'oneplus', 'xiaomi', 'huawei', 'mobile', 'phone', 'tablet'] as $kw) {
            if (str_contains($haystack, $kw)) {
                return 'bi-phone';
            }
        }
        foreach (['windows', 'macos', 'macbook', 'mac os', 'imac', 'linux', 'ubuntu', 'fedora', 'debian', 'chromeos', 'laptop', 'desktop', 'thinkpad', 'surface', 'chrome', 'firefox', 'safari', 'edge', 'opera', 'brave', 'vivaldi'] as $kw) {
            if (str_contains($haystack, $kw)) {
                return 'bi-laptop';
            }
        }
        return 'bi-key-fill';
    }

    public function passkeys(int $userId): array
    {
        $rows = $this->db->run('SELECT id, device_name, created_at, updated_at, last_used_at FROM pkauth WHERE userid = ? ORDER BY created_at DESC, id DESC', [$userId], 'ALL') ?: [];
        foreach ($rows as &$row) {
            $raw = isset($row['device_name']) ? (string) $row['device_name'] : null;
            $formatted = self::formatPasskeyDeviceName($raw);
            $row['display_name'] = $formatted['display'];
            $row['is_legacy_ua'] = $formatted['is_legacy_ua'];
            $row['raw_device_name'] = $formatted['raw'];
            $row['device_icon'] = self::passkeyDeviceIcon($formatted['display'], $formatted['raw']);
        }
        unset($row);
        return $rows;
    }

    /** @return array{id:int,locale:string}|null selected language row when updated */
    public function saveProfile(int $userId, array $input): ?array
    {
        $age = $this->field($input, 'birthday');
        $gender = $this->field($input, 'gender');
        $country = $this->field($input, 'country');
        $avatarChoice = $this->field($input, 'avatar_choice');
        $signature = trim($this->field($input, 'signature'));
        $timezone = $this->field($input, 'timezone');

        $selectedLang = null;
        if (array_key_exists('language', $input) && is_string($input['language']) && trim($input['language']) !== '') {
            $rawLang = trim($input['language']);
            if (!ctype_digit($rawLang) || (int) $rawLang <= 0) {
                throw new InvalidArgumentException('settings.invalid.language');
            }
            $langRow = $this->db->run('SELECT id, locale FROM languages WHERE id = ? LIMIT 1', [(int) $rawLang], 'FETCH');
            if (!is_array($langRow)) {
                throw new InvalidArgumentException('settings.invalid.language');
            }
            $selectedLang = ['id' => (int) $langRow['id'], 'locale' => (string) $langRow['locale']];
        }

        if ($age !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $age);
            if (!$date || $date->format('Y-m-d') !== $age || $age > date('Y-m-d') || $age < '1000-01-01') {
                throw new InvalidArgumentException('settings.invalid.birthday');
            }
        }
        if (!in_array($gender, ['', 'male', 'female', 'other'], true)) throw new InvalidArgumentException('settings.invalid.gender');
        if (!ctype_digit($country) || (int) $country > 4294967295) throw new InvalidArgumentException('settings.invalid.country');
        $countryId = (int) $country;
        if ($countryId > 0 && !is_array($this->db->run('SELECT id FROM countries WHERE id = ?', [$countryId], 'FETCH'))) {
            throw new InvalidArgumentException('settings.invalid.country');
        }
        if (!in_array($avatarChoice, ['keep', 'default'], true) && !preg_match('/\Aimage:([1-9][0-9]{0,9})\z/', $avatarChoice)) {
            throw new InvalidArgumentException('settings.invalid.avatar');
        }
        if (mb_strlen($signature) > 200) throw new InvalidArgumentException('settings.invalid.signature');
        if (strlen($timezone) > 120 || !Time::checkZone($timezone)) throw new InvalidArgumentException('settings.invalid.timezone');

        if (!$this->db->begin()) throw new RuntimeException('Could not start account settings transaction');
        try {
            $user = $this->db->run('SELECT privacy, avatar FROM users WHERE id = ? FOR UPDATE', [$userId], 'FETCH');
            if (!is_array($user)) throw new RuntimeException('Account no longer exists');
            $avatar = (string) ($user['avatar'] ?? '');
            if ($avatarChoice === 'default') {
                $avatar = '';
            } elseif ($avatarChoice !== 'keep') {
                $image = $this->db->run(
                    'SELECT filename FROM images WHERE id = ? AND user_id = ? FOR UPDATE',
                    [(int) substr($avatarChoice, 6), $userId], 'FETCH'
                );
                $filename = is_array($image) ? ($image['filename'] ?? null) : null;
                if (!is_string($filename) || !preg_match('/\A[a-zA-Z0-9_-]+\z/', $filename) || strlen($filename) > 86) {
                    throw new InvalidArgumentException('settings.invalid.avatar');
                }
                $avatar = '/image/' . $filename . '/thumb/';
            }
            $updateSql = 'UPDATE users SET age = ?, gender = ?, country = ?, avatar = ?, signature = ?, tz = ?';
            $updateParams = [$age === '' ? null : $age, $gender === '' ? '' : ucfirst($gender), $countryId, $avatar, $signature, $timezone];
            if ($selectedLang !== null) {
                $updateSql .= ', language = ?';
                $updateParams[] = $selectedLang['id'];
            }
            $updateSql .= ' WHERE id = ?';
            $updateParams[] = $userId;
            $this->db->run($updateSql, $updateParams);
            $this->db->run(
                'INSERT INTO user_settings (user_id, age, gender, country, signature, tz, online_visible) VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE age = VALUES(age), gender = VALUES(gender), country = VALUES(country), signature = VALUES(signature), tz = VALUES(tz)',
                [$userId, $age === '' ? null : $age, $gender === '' ? null : $gender, $countryId ?: null, $signature, $timezone, $user['privacy'] === 'strong' ? 'off' : 'public']
            );
            if (!$this->db->commit()) throw new RuntimeException('Could not commit account settings');
            return $selectedLang;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function savePrivacy(int $userId, array $input): void
    {
        $online = $this->field($input, 'online');
        $shoutbox = $this->field($input, 'shoutbox');
        if (!in_array($online, ['show', 'hide'], true) || !in_array($shoutbox, ['show', 'hide'], true)) {
            throw new InvalidArgumentException('settings.invalid.preference');
        }
        $submittedAcceptPms = null;
        if (array_key_exists('acceptpms', $input)) {
            if (!is_string($input['acceptpms']) || !in_array($input['acceptpms'], self::MESSAGE_PRIVACY_LEVELS, true)) {
                throw new InvalidArgumentException('settings.invalid.preference');
            }
            $submittedAcceptPms = $input['acceptpms'];
        }
        $visibility = [];
        foreach (self::VISIBILITY_FIELDS as $field) {
            if (!array_key_exists($field, $input)) continue;
            if (!is_string($input[$field]) || !in_array($input[$field], self::VISIBILITY_LEVELS, true)) {
                throw new InvalidArgumentException('settings.invalid.preference');
            }
            $visibility[$field] = $input[$field];
        }
        if ($visibility) $this->ensureVisibilityColumns();

        if (!$this->db->begin()) throw new RuntimeException('Could not start privacy settings transaction');
        try {
            $user = $this->db->run('SELECT privacy, acceptpms, age, gender, country, signature, tz FROM users WHERE id = ? FOR UPDATE', [$userId], 'FETCH');
            if (!is_array($user)) throw new RuntimeException('Account no longer exists');
            $privacy = $online === 'hide' ? 'strong' : ($user['privacy'] === 'low' ? 'low' : 'normal');
            $acceptPms = $submittedAcceptPms ?? (in_array($user['acceptpms'] ?? '', self::MESSAGE_PRIVACY_LEVELS, true) ? (string) $user['acceptpms'] : 'all');
            $pmSetting = match ($acceptPms) {
                'friends' => 'friends',
                'staff' => 'off',
                default => 'public',
            };
            $gender = strtolower((string) ($user['gender'] ?? ''));
            $this->db->run('UPDATE users SET privacy = ?, hideshoutbox = ?, acceptpms = ? WHERE id = ?', [
                $privacy, $shoutbox === 'hide' ? 'yes' : 'no', $acceptPms, $userId,
            ]);
            $this->db->run(
                'INSERT INTO user_settings (user_id, age, gender, country, signature, tz, online_visible, pm) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE online_visible = VALUES(online_visible), pm = VALUES(pm)',
                [
                    $userId,
                    empty($user['age']) || $user['age'] === '0000-00-00' ? null : $user['age'],
                    in_array($gender, ['male', 'female', 'other'], true) ? $gender : null,
                    (int) ($user['country'] ?? 0) ?: null,
                    $user['signature'],
                    $user['tz'],
                    $online === 'hide' ? 'off' : 'public',
                    $pmSetting,
                ]
            );
            if ($visibility) {
                $this->db->run(
                    'UPDATE user_settings SET ' . implode(' = ?, ', array_keys($visibility)) . ' = ? WHERE user_id = ?',
                    [...array_values($visibility), $userId]
                );
            }
            if (!$this->db->commit()) throw new RuntimeException('Could not commit privacy settings');
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function changePassword(int $userId, string $current, string $password, string $confirm): string
    {
        if ($current === '' || strlen($current) > 256) throw new InvalidArgumentException('settings.invalid.current.password');
        if ($password !== $confirm) throw new InvalidArgumentException('settings.password.mismatch');
        if (!Register::passwordMeetsRequirements($password)) throw new InvalidArgumentException('settings.invalid.new.password');
        $userRow = $this->db->run('SELECT username, email FROM users WHERE id = ?', [$userId], 'FETCH');
        $context = \is_array($userRow) ? [(string) ($userRow['username'] ?? ''), (string) ($userRow['email'] ?? '')] : [];
        $strength = PasswordStrength::check($password, $context);
        if (!$strength['ok']) {
            throw new InvalidArgumentException('settings.' . ($strength['errorKey'] ?? 'password.weak'));
        }
        $auth = $this->db->run('SELECT password FROM auth WHERE id = ?', [$userId], 'FETCH');
        if (!is_array($auth) || !password_verify($current, (string) $auth['password'])) {
            throw new InvalidArgumentException('settings.invalid.current.password');
        }
        if (password_verify($password, (string) $auth['password'])) throw new InvalidArgumentException('settings.password.unchanged');
        $token = bin2hex(random_bytes(26));
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $updated = $this->db->run(
            'UPDATE auth SET password = ?, token = ?, ptoken = NULL, expiry = NULL, failed_logins = 0, password_locked = 0 WHERE id = ? AND BINARY password = BINARY ?',
            [$hash, $token, $userId, $auth['password']], 'STATUS'
        );
        if (!$updated) throw new RuntimeException('Account credentials changed concurrently');
        \JH\Init\Init::invalidateAuthState($userId);
        return $token;
    }

    public function renamePasskey(int $userId, int $passkeyId, string $deviceName): bool
    {
        if ($passkeyId <= 0) {
            return false;
        }
        $clean = self::normalizePasskeyDeviceName($deviceName);
        if ($clean === '') {
            throw new InvalidArgumentException('settings.passkey.name.invalid');
        }
        $row = $this->db->run('SELECT id FROM pkauth WHERE id = ? AND userid = ? LIMIT 1', [$passkeyId, $userId], 'FETCH');
        if (!is_array($row)) {
            return false;
        }
        $this->db->run('UPDATE pkauth SET device_name = ? WHERE id = ? AND userid = ?', [$clean, $passkeyId, $userId], 'STATUS');
        return true;
    }

    public function revokePasskey(int $userId, int $passkeyId): bool
    {
        return $passkeyId > 0 && $this->db->run('DELETE FROM pkauth WHERE id = ? AND userid = ?', [$passkeyId, $userId], 'STATUS');
    }

    private function field(array $input, string $key): string
    {
        if (!isset($input[$key]) || !is_string($input[$key])) throw new InvalidArgumentException('settings.invalid.input');
        return $input[$key];
    }
}
