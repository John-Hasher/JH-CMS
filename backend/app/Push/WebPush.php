<?php
declare(strict_types=1);

namespace JH\Push;

use JH\Network\HttpClientFactory;
use JH\Security\IpGuard;
use Symfony\Component\HttpClient\Psr18Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Pure-PHP RFC 8291 (aes128gcm) Web Push payload encryption and delivery.
 */
final class WebPush
{
    private const int RECORD_SIZE = 4096;

    private HttpClientInterface $http;

    public function __construct(?HttpClientInterface $http = null)
    {
        $this->http = $http ?? HttpClientFactory::get([
            'timeout'       => 6,
            'max_duration'  => 10,
            'max_redirects' => 0,
        ]);
    }

    /**
     * Encrypt UTF-8 payload for a browser subscription using RFC 8291 aes128gcm content encoding.
     */
    public static function encryptPayload(string $payload, string $userPublicKeyB64, string $userAuthSecretB64): string
    {
        $uaPublic = Vapid::base64UrlDecode($userPublicKeyB64);
        $authSecret = Vapid::base64UrlDecode($userAuthSecretB64);
        if (strlen($uaPublic) !== 65 || $uaPublic[0] !== "\x04") {
            throw new \InvalidArgumentException('Invalid subscription p256dh key.');
        }
        if (strlen($authSecret) !== 16) {
            throw new \InvalidArgumentException('Invalid subscription auth secret.');
        }

        $uaKey = Vapid::loadPublicKeyFromRaw($uaPublic);
        $asKey = Vapid::newEcKey();
        $asPublic = Vapid::uncompressedPublicKey($asKey);

        $sharedSecret = @openssl_pkey_derive($uaKey, $asKey, 32);
        if (!is_string($sharedSecret) || strlen($sharedSecret) !== 32) {
            throw new \RuntimeException('ECDH key derivation failed.');
        }

        $ikmInfo = "WebPush: info\x00" . $uaPublic . $asPublic;
        $ikm = hash_hkdf('sha256', $sharedSecret, 32, $ikmInfo, $authSecret);

        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\x00", $salt);

        $tag = '';
        $ciphertext = openssl_encrypt(
            $payload . "\x02",
            'aes-128-gcm',
            $cek,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            16
        );
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            throw new \RuntimeException('AES-128-GCM encryption failed.');
        }

        return $salt
            . pack('N', self::RECORD_SIZE)
            . chr(strlen($asPublic))
            . $asPublic
            . $ciphertext
            . $tag;
    }

    /**
     * Send an encrypted Web Push notification to one subscription endpoint.
     *
     * @return array{status: 'ok'|'expired'|'error', httpCode: int, error: ?string}
     */
    public function send(
        string $endpoint,
        string $userPublicKeyB64,
        string $userAuthSecretB64,
        string $jsonPayload,
        string $vapidSubject,
        string $vapidPublicKey,
        string $vapidPrivateKey,
        int $ttlSeconds = 86400
    ): array
    {
        $resolved = IpGuard::resolvePublicIps($endpoint, ['https']);
        if ($resolved === null) {
            return ['status' => 'error', 'httpCode' => 0, 'error' => 'Blocked non-public push endpoint.'];
        }

        $pinnedHttp = HttpClientFactory::get([
            'timeout'       => 6,
            'max_duration'  => 10,
            'max_redirects' => 0,
            'resolve'       => [$resolved['host'] => $resolved['ip']],
        ]);

        if (class_exists(\Minishlink\WebPush\WebPush::class)) {
            try {
                $psr18 = new Psr18Client($pinnedHttp);
                $libPush = new \Minishlink\WebPush\WebPush([
                    'VAPID' => [
                        'subject'    => $vapidSubject,
                        'publicKey'  => $vapidPublicKey,
                        'privateKey' => $vapidPrivateKey,
                    ],
                ], [
                    'TTL'     => max(60, min($ttlSeconds, 2419200)),
                    'urgency' => 'normal',
                ], $psr18);
                $subscription = \Minishlink\WebPush\Subscription::create([
                    'endpoint' => $endpoint,
                    'keys'     => [
                        'p256dh' => $userPublicKeyB64,
                        'auth'   => $userAuthSecretB64,
                    ],
                ]);
                $report = $libPush->sendOneNotification($subscription, $jsonPayload);
                $response = $report->getResponse();
                $code = $response !== null ? $response->getStatusCode() : 0;
                if ($report->isSuccess()) {
                    return ['status' => 'ok', 'httpCode' => $code > 0 ? $code : 201, 'error' => null];
                }
                if ($report->isSubscriptionExpired()) {
                    return ['status' => 'expired', 'httpCode' => $code > 0 ? $code : 410, 'error' => $report->getReason()];
                }
                return ['status' => 'error', 'httpCode' => $code, 'error' => $report->getReason()];
            } catch (\Throwable $e) {
                return ['status' => 'error', 'httpCode' => 0, 'error' => $e->getMessage()];
            }
        }

        try {
            $body = self::encryptPayload($jsonPayload, $userPublicKeyB64, $userAuthSecretB64);
            $authHeader = Vapid::authorizationHeader(
                $endpoint,
                $vapidSubject,
                $vapidPublicKey,
                $vapidPrivateKey
            );

            $response = $this->http->request('POST', $endpoint, [
                'max_redirects' => 0,
                'resolve'       => [$resolved['host'] => $resolved['ip']],
                'headers'       => [
                    'Authorization'    => $authHeader,
                    'Content-Encoding' => 'aes128gcm',
                    'Content-Type'     => 'application/octet-stream',
                    'TTL'              => (string) max(60, min($ttlSeconds, 2419200)),
                    'Urgency'          => 'normal',
                ],
                'body' => $body,
            ]);

            $code = $response->getStatusCode();
            if ($code >= 200 && $code < 300) {
                return ['status' => 'ok', 'httpCode' => $code, 'error' => null];
            }
            if ($code === 404 || $code === 410) {
                return ['status' => 'expired', 'httpCode' => $code, 'error' => "Push subscription expired (HTTP {$code})"];
            }
            return ['status' => 'error', 'httpCode' => $code, 'error' => "Push service returned HTTP {$code}"];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'httpCode' => 0, 'error' => $e->getMessage()];
        }
    }
}
