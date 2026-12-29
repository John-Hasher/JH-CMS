<?php
declare(strict_types=1);

namespace JH\Security;

/**
 * Authenticated symmetric encryption helper (XChaCha20-Poly1305) with key rotation support.
 * Uses `enc:v2:<kid>:<base64>` for new writes and supports decrypting legacy `enc:v1:<base64>`
 * as well as rotated keys listed in `APP_KEY_PREVIOUS` (comma-separated).
 */
final class SecretBox
{
    public const string PREFIX = 'enc:v1:';
    public const string PREFIX_V1 = 'enc:v1:';
    public const string PREFIX_V2 = 'enc:v2:';

    private static bool $warnedMissingKey = false;

    public static function isConfigured(): bool
    {
        return extension_loaded('sodium') && self::rawKeyInput() !== '';
    }

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX_V2) || str_starts_with($value, self::PREFIX_V1);
    }

    public static function encrypt(string $plaintext): string
    {
        if (
            $plaintext === ''
            || str_starts_with($plaintext, self::PREFIX_V2)
            || str_starts_with($plaintext, self::PREFIX_V1)
        ) {
            return $plaintext;
        }
        if (!self::isConfigured()) {
            if ((!\defined('APP_DEBUG') || !APP_DEBUG) && PHP_SAPI !== 'cli') {
                throw new \RuntimeException('SecretBox: APP_KEY must be configured in production.');
            }
            if (!self::$warnedMissingKey && (!\defined('APP_DEBUG') || !APP_DEBUG)) {
                self::$warnedMissingKey = true;
                error_log('SecretBox: APP_KEY is not configured; storing secret unencrypted.');
            }
            return $plaintext;
        }
        $key = self::primaryKey();
        if ($key === null) {
            if ((!\defined('APP_DEBUG') || !APP_DEBUG) && PHP_SAPI !== 'cli') {
                throw new \RuntimeException('SecretBox: invalid APP_KEY configuration in production.');
            }
            return $plaintext;
        }
        $kid = self::keyId($key);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, '', $nonce, $key);
        return self::PREFIX_V2 . $kid . ':' . base64_encode($nonce . $cipher);
    }

    public static function decrypt(string $value): string
    {
        if (str_starts_with($value, self::PREFIX_V2)) {
            $rest = substr($value, strlen(self::PREFIX_V2));
            $sep = strpos($rest, ':');
            if ($sep === false || $sep < 1) {
                return '';
            }
            $kid = substr($rest, 0, $sep);
            $b64 = substr($rest, $sep + 1);
            return self::decryptPayload($b64, $kid);
        }
        if (str_starts_with($value, self::PREFIX_V1)) {
            return self::decryptPayload(substr($value, strlen(self::PREFIX_V1)), null);
        }
        return $value;
    }

    public static function needsReencrypt(string $value): bool
    {
        if (!self::isConfigured() || $value === '') {
            return false;
        }
        if (str_starts_with($value, self::PREFIX_V1)) {
            return true;
        }
        if (!str_starts_with($value, self::PREFIX_V2)) {
            return false;
        }
        $primary = self::primaryKey();
        if ($primary === null) {
            return false;
        }
        return !str_starts_with($value, self::PREFIX_V2 . self::keyId($primary) . ':');
    }

    public static function reencrypt(string $value): string
    {
        if (!self::needsReencrypt($value)) {
            return $value;
        }
        $plain = self::decrypt($value);
        return $plain !== '' ? self::encrypt($plain) : $value;
    }

    /**
     * @return array{configured: bool, sodium: bool, active_kid: ?string, rotated_keys: int}
     */
    public static function status(): array
    {
        $primary = self::primaryKey();
        $prev = self::previousKeys();
        return [
            'configured'   => self::isConfigured(),
            'sodium'       => extension_loaded('sodium'),
            'active_kid'   => $primary !== null ? self::keyId($primary) : null,
            'rotated_keys' => \count($prev),
        ];
    }

    private static function decryptPayload(string $b64, ?string $preferredKid): string
    {
        if (!extension_loaded('sodium')) {
            return '';
        }
        $payload = base64_decode($b64, true);
        if ($payload === false || strlen($payload) <= SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            return '';
        }
        $nonce = substr($payload, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = substr($payload, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        $keys = self::keyring();
        if ($preferredKid !== null && isset($keys[$preferredKid])) {
            $plain = @sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, '', $nonce, $keys[$preferredKid]);
            if (\is_string($plain)) {
                return $plain;
            }
        }
        foreach ($keys as $kid => $key) {
            if ($preferredKid !== null && $kid === $preferredKid) {
                continue;
            }
            $plain = @sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, '', $nonce, $key);
            if (\is_string($plain)) {
                return $plain;
            }
        }
        return '';
    }

    private static function rawKeyInput(): string
    {
        $raw = $_ENV['APP_KEY'] ?? (getenv('APP_KEY') !== false ? getenv('APP_KEY') : '');
        return is_string($raw) ? trim($raw) : '';
    }

    private static function primaryKey(): ?string
    {
        $raw = self::rawKeyInput();
        return $raw !== '' ? self::deriveKey($raw) : null;
    }

    /**
     * @return list<string>
     */
    private static function previousKeys(): array
    {
        $rawPrev = $_ENV['APP_KEY_PREVIOUS'] ?? (getenv('APP_KEY_PREVIOUS') !== false ? getenv('APP_KEY_PREVIOUS') : '');
        if (!is_string($rawPrev) || trim($rawPrev) === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $rawPrev) as $item) {
            $item = trim($item);
            if ($item !== '') {
                $out[] = self::deriveKey($item);
            }
        }
        return $out;
    }

    /**
     * @return array<string, string>
     */
    private static function keyring(): array
    {
        $ring = [];
        $primary = self::primaryKey();
        if ($primary !== null) {
            $ring[self::keyId($primary)] = $primary;
        }
        foreach (self::previousKeys() as $k) {
            $kid = self::keyId($k);
            if (!isset($ring[$kid])) {
                $ring[$kid] = $k;
            }
        }
        return $ring;
    }

    private static function deriveKey(string $raw): string
    {
        if (str_starts_with($raw, 'base64:')) {
            $decoded = base64_decode(substr($raw, 7), true);
            if ($decoded !== false && strlen($decoded) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                return $decoded;
            }
        }
        if (strlen($raw) === 64 && ctype_xdigit($raw)) {
            $bin = hex2bin($raw);
            if ($bin !== false && strlen($bin) === SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                return $bin;
            }
        }
        return hash('sha256', $raw, true);
    }

    private static function keyId(string $binaryKey): string
    {
        return substr(hash('sha256', $binaryKey), 0, 8);
    }
}
