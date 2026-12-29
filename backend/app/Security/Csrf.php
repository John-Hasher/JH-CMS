<?php
declare(strict_types=1);
namespace JH\Security;

use JH\Http;

class Csrf
{
    private string $sessionKey;
    private string $headerName;
    private int $expirySeconds;

    /**
     * @param string $sessionKey  Session key for token storage
     * @param string $headerName  Header name for AJAX requests
     * @param int    $expirySeconds Token lifetime in seconds (default: 30 minutes)
     */
    public function __construct(
        string $sessionKey = 'csrf_token',
        string $headerName = 'HTTP_X_CSRF_TOKEN',
        int $expirySeconds = 1800 // 30 minutes
    )
    {
        $this->sessionKey     = $sessionKey;
        $this->headerName     = $headerName;
        $this->expirySeconds  = $expirySeconds;
    }

    /**
     * Generate or return existing token.
     */
    public function getToken(): string
    {
        $data = Http::getSession($this->sessionKey);

        // If no token or expired → regenerate
        if (empty($data) || !$this->isValidStructure($data) || $this->isExpired($data)) {
            $data = [
                'token'     => bin2hex(random_bytes(32)),
                'generated' => time()
            ];
            Http::setSession($this->sessionKey, $data);
        }

        return $data['token'];
    }

    /**
     * Validate a token string.
     */
    public function validateToken(?string $token): bool
    {
        $data = Http::getSession($this->sessionKey);

        if (!$this->isValidStructure($data)) {
            return false;
        }

        // Expired?
        if ($this->isExpired($data)) {
            return false;
        }

        return is_string($token) && hash_equals($data['token'], $token);
    }

    /**
     * Validate incoming request (POST, PUT, DELETE, PATCH).
     */
    public function verifyRequest(): bool
    {
        $method = Http::method() ?? 'GET';

        if (!in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'])) {
            return true;
        }

        $token = null;

        if (!empty($_SERVER[$this->headerName])) {
            $token = $_SERVER[$this->headerName];
        } elseif (!empty(Http::post($this->sessionKey))) {
            $token = Http::post($this->sessionKey);
        }

        return $this->validateToken($token);
    }

    /**
     * Force-regenerate token.
     */
    public function refreshToken(): string
    {
        $data = [
            'token'     => bin2hex(random_bytes(32)),
            'generated' => time()
        ];

        Http::setSession($this->sessionKey, $data);
        return $data['token'];
    }

    /**
     * Check if stored session data has correct structure.
     */
    private function isValidStructure(mixed $data): bool
    {
        return \is_array($data)
            && isset($data['token'])
            && isset($data['generated']);
    }

    /**
     * Check if token is expired.
     */
    private function isExpired(array $data): bool
    {
        return (time() - $data['generated']) > $this->expirySeconds;
    }
}
