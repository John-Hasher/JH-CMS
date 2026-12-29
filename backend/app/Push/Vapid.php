<?php
declare(strict_types=1);

namespace JH\Push;

/**
 * Pure-PHP P-256 ECDH & ES256 VAPID JWT helper (no third-party Web Push dependencies required).
 */
final class Vapid
{
    /** SubjectPublicKeyInfo ASN.1 DER prefix for uncompressed P-256 EC public key (65 bytes). */
    private const string P256_SPKI_PREFIX_HEX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $data): string
    {
        $clean = strtr(trim($data), '-_', '+/');
        $pad = strlen($clean) % 4;
        if ($pad !== 0) {
            $clean .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode($clean, true);
        return $decoded !== false ? $decoded : '';
    }

    /**
     * Create a new P-256 EC key handle, falling back to PHP's bundled openssl.cnf on Windows if OPENSSL_CONF is unset.
     */
    public static function newEcKey(): \OpenSSLAsymmetricKey
    {
        $params = [
            'curve_name'       => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ];
        $key = @openssl_pkey_new($params);
        if ($key instanceof \OpenSSLAsymmetricKey) {
            return $key;
        }
        while (openssl_error_string() !== false) {
        }

        $candidates = array_filter([
            getenv('OPENSSL_CONF') ?: null,
            dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf',
            dirname(PHP_BINARY) . '/openssl.cnf',
            '/etc/ssl/openssl.cnf',
            '/etc/pki/tls/openssl.cnf',
        ]);
        foreach ($candidates as $cnf) {
            if (!is_string($cnf) || !is_file($cnf)) {
                continue;
            }
            $key = @openssl_pkey_new($params + ['config' => $cnf]);
            if ($key instanceof \OpenSSLAsymmetricKey) {
                return $key;
            }
            while (openssl_error_string() !== false) {
            }
        }

        throw new \RuntimeException('Failed to initialize OpenSSL prime256v1 EC key.');
    }

    /**
     * Generate a fresh VAPID keypair encoded as base64url (65-byte uncompressed public key, 32-byte private scalar).
     *
     * @return array{publicKey: string, privateKey: string}
     */
    public static function generateKeys(): array
    {
        $key = self::newEcKey();
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y']) || empty($details['ec']['d'])) {
            throw new \RuntimeException('OpenSSL did not return P-256 EC coordinates.');
        }

        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $d = str_pad($details['ec']['d'], 32, "\x00", STR_PAD_LEFT);

        return [
            'publicKey'  => self::base64UrlEncode("\x04" . $x . $y),
            'privateKey' => self::base64UrlEncode($d),
        ];
    }

    /**
     * Return 65-byte uncompressed public key (0x04 || x || y) from an OpenSSL EC key.
     */
    public static function uncompressedPublicKey(\OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y'])) {
            throw new \RuntimeException('Invalid EC public key details.');
        }
        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        return "\x04" . $x . $y;
    }

    /**
     * Convert raw 65-byte uncompressed P-256 public point to an OpenSSL public key handle.
     */
    public static function loadPublicKeyFromRaw(string $rawUncompressed): \OpenSSLAsymmetricKey
    {
        if (strlen($rawUncompressed) !== 65 || $rawUncompressed[0] !== "\x04") {
            throw new \InvalidArgumentException('Expected 65-byte uncompressed P-256 public key.');
        }
        $der = hex2bin(self::P256_SPKI_PREFIX_HEX) . $rawUncompressed;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if (!$key instanceof \OpenSSLAsymmetricKey) {
            throw new \RuntimeException('Could not parse uncompressed P-256 public key.');
        }
        return $key;
    }

    /**
     * Build SEC1 PEM ECPrivateKey from base64url VAPID public and private scalars.
     */
    public static function loadPrivateKeyFromBase64Url(string $publicKeyB64, string $privateKeyB64): \OpenSSLAsymmetricKey
    {
        $pub = self::base64UrlDecode($publicKeyB64);
        $d = self::base64UrlDecode($privateKeyB64);
        if (strlen($pub) !== 65 || $pub[0] !== "\x04" || strlen($d) !== 32) {
            throw new \InvalidArgumentException('Invalid VAPID key lengths.');
        }

        // SEC1 ECPrivateKey:
        // SEQUENCE { version INTEGER(1), privateKey OCTET STRING(32), [0] OID(prime256v1), [1] BIT STRING(00 || pub) }
        $seq = "\x02\x01\x01"
             . "\x04\x20" . $d
             . "\xa0\x0a\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07"
             . "\xa1\x44\x03\x42\x00" . $pub;
        $der = "\x30" . chr(strlen($seq)) . $seq;
        $pem = "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
        $key = openssl_pkey_get_private($pem);
        if (!$key instanceof \OpenSSLAsymmetricKey) {
            throw new \RuntimeException('Failed to construct OpenSSL VAPID private key.');
        }
        return $key;
    }

    /**
     * Build RFC 8292 Authorization header (`vapid t=..., k=...`) for a push endpoint.
     */
    public static function authorizationHeader(
        string $endpoint,
        string $subject,
        string $publicKeyB64,
        string $privateKeyB64,
        int $ttlSeconds = 43200
    ): string
    {
        $parts = parse_url($endpoint);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw new \InvalidArgumentException('Invalid push endpoint URL.');
        }
        $aud = strtolower($parts['scheme']) . '://' . strtolower($parts['host'])
             . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');

        $header = self::base64UrlEncode(json_encode(['typ' => 'JWT', 'alg' => 'ES256'], JSON_THROW_ON_ERROR));
        $payload = self::base64UrlEncode(json_encode([
            'aud' => $aud,
            'exp' => time() + max(60, min($ttlSeconds, 86400)),
            'sub' => $subject !== '' ? $subject : 'mailto:admin@localhost',
        ], JSON_THROW_ON_ERROR));

        $signingInput = $header . '.' . $payload;
        $privKey = self::loadPrivateKeyFromBase64Url($publicKeyB64, $privateKeyB64);

        $derSig = '';
        if (!openssl_sign($signingInput, $derSig, $privKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Failed to sign VAPID JWT.');
        }
        $rawSig = self::derToRawSignature($derSig);

        return 'vapid t=' . $signingInput . '.' . self::base64UrlEncode($rawSig) . ', k=' . $publicKeyB64;
    }

    /**
     * Convert OpenSSL ASN.1 DER ECDSA signature into raw 64-byte IEEE P1363 (r || s).
     */
    private static function derToRawSignature(string $der): string
    {
        $pos = 0;
        if (ord($der[$pos] ?? '') !== 0x30) {
            throw new \RuntimeException('Invalid ECDSA DER signature.');
        }
        $pos++;
        $seqLen = ord($der[$pos++] ?? '');
        if (($seqLen & 0x80) !== 0) {
            $pos += ($seqLen & 0x7f);
        }
        $r = self::readDerInt($der, $pos);
        $s = self::readDerInt($der, $pos);
        return $r . $s;
    }

    private static function readDerInt(string $der, int &$pos): string
    {
        if (ord($der[$pos] ?? '') !== 0x02) {
            throw new \RuntimeException('Expected INTEGER in ECDSA signature.');
        }
        $pos++;
        $len = ord($der[$pos++] ?? '');
        $val = substr($der, $pos, $len);
        $pos += $len;
        $val = ltrim($val, "\x00");
        return str_pad(substr($val, -32), 32, "\x00", STR_PAD_LEFT);
    }
}
