<?php
declare(strict_types=1);
namespace JH;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

class Http
{
    private static ?Request $request = null;
    private static ?Session $session = null;
    private static ?string $cspNonce = null;
    /** @var array<string, mixed> In-request ephemeral attributes for cookie-less guests */
    private static array $ephemeral = [];

    public static function cspNonce(): string
    {
        return self::$cspNonce ??= base64_encode(random_bytes(16));
    }

    /**
     * Initialize or retrieve the global request object.
     */
    public static function request(): Request
    {
        if (self::$request === null) {
            self::$request = Request::createFromGlobals();
            if (self::hasSessionCookie()) {
                self::$request->setSession(self::session());
            }
        }
        return self::$request;
    }

    public static function isSecureConnection(): bool
    {
        if (self::$request !== null) {
            return self::$request->isSecure();
        }
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }
        $trusted = Request::getTrustedProxies();
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($trusted !== [] && $remote !== '') {
            return Request::createFromGlobals()->isSecure();
        }
        return false;
    }

    /** Stores an HTTP-only preference cookie using transport-appropriate Secure flags and __Host- prefix on HTTPS. */
    public static function setPreferenceCookie(string $name, string $value, int $ttlSeconds = 31536000): void
    {
        $isSecure = self::isSecureConnection();
        $cookieName = ($isSecure && !str_starts_with($name, '__Host-')) ? '__Host-' . $name : $name;
        setcookie($cookieName, $value, [
            'expires'  => time() + $ttlSeconds,
            'path'     => '/',
            'secure'   => $isSecure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** Reads a preference cookie, checking the HTTPS __Host- prefixed name first. */
    public static function getPreferenceCookie(string $name, string $default = ''): string
    {
        $cookies = self::request()->cookies;
        if (!str_starts_with($name, '__Host-') && $cookies->has('__Host-' . $name)) {
            return (string) $cookies->get('__Host-' . $name, $default);
        }
        return (string) $cookies->get($name, $default);
    }

    /**
     * Initialize, start, and manage the Session.
     */
    public static function session(): Session
    {
        if (self::$session !== null) {
            return self::$session;
        }

        $isSecure = self::isSecureConnection();
        $options = [
            'cache_limiter'    => '0',
            'cookie_httponly'  => true,
            'cookie_secure'    => $isSecure,
            'cookie_samesite'  => 'Lax',
            'cookie_path'      => '/',
            'cookie_lifetime'  => 0,
            'use_only_cookies' => true,
            'use_strict_mode'  => true,
        ];
        if ($isSecure) {
            $options['name'] = '__Host-PHPSESSID';
        }

        $handler = null;
        try {
            $cache = \JH\Init\Init::cache();
            $redis = $cache->redisObj();
            if ($redis instanceof \Redis) {
                $ttl = max(1440, (int) (\ini_get('session.gc_maxlifetime') ?: 86400));
                $handler = new RedisSessionHandler($redis, [
                    'prefix' => $cache->prefix . 'sess_',
                    'ttl'    => $ttl,
                ]);
            }
        } catch (\Throwable) {
            $handler = null;
        }

        return self::$session = new Session(new NativeSessionStorage($options, $handler));
    }

    // --- Input Accessors ---

    public static function query(string $key, mixed $default = null): mixed
    {
        $all = self::request()->query->all();
        if (!\array_key_exists($key, $all) || \is_array($all[$key])) {
            return $default;
        }
        return $all[$key];
    }

    public static function post(string $key, mixed $default = null): mixed
    {
        $all = self::request()->request->all();
        if (!\array_key_exists($key, $all) || \is_array($all[$key])) {
            return $default;
        }
        return $all[$key];
    }

    /** Array-valued POST field (e.g. name="options[]"); non-arrays yield []. */
    public static function postArray(string $key): array
    {
        $value = self::request()->request->all()[$key] ?? [];
        return is_array($value) ? $value : [];
    }

    /**
     * Retrieve an uploaded file object (replaces $_FILES)
     */
    public static function file(string $key): ?UploadedFile
    {
        return self::request()->files->get($key);
    }

    // --- Session Accessors ---

    public static function hasSessionCookie(): bool
    {
        $isSecure = self::isSecureConnection();
        $candidates = $isSecure
            ? ['__Host-PHPSESSID', session_name() ?: 'PHPSESSID']
            : [session_name() ?: 'PHPSESSID'];
        foreach ($candidates as $name) {
            if ($name !== '' && isset($_COOKIE[$name]) && \is_string($_COOKIE[$name]) && $_COOKIE[$name] !== '') {
                return true;
            }
        }
        return false;
    }

    public static function isSessionStarted(): bool
    {
        return (self::$session !== null && self::$session->isStarted()) || session_status() === PHP_SESSION_ACTIVE;
    }

    public static function setEphemeral(string $key, mixed $value): void
    {
        if (self::isSessionStarted()) {
            self::session()->set($key, $value);
            return;
        }
        self::$ephemeral[$key] = $value;
    }

    public static function removeEphemeral(string $key): void
    {
        unset(self::$ephemeral[$key]);
        if (self::isSessionStarted()) {
            self::session()->remove($key);
        }
    }

    private static function flushEphemeralInto(Session $session): void
    {
        if (self::$ephemeral === []) {
            return;
        }
        $pending = self::$ephemeral;
        self::$ephemeral = [];
        foreach ($pending as $k => $v) {
            if (!$session->has((string) $k)) {
                $session->set((string) $k, $v);
            }
        }
    }

    public static function setSession(string $key, mixed $value): void
    {
        $session = self::session();
        self::flushEphemeralInto($session);
        $session->set($key, $value);
    }

    public static function getSession(string $key, mixed $default = null): mixed
    {
        if (!self::isSessionStarted() && !self::hasSessionCookie()) {
            return \array_key_exists($key, self::$ephemeral) ? self::$ephemeral[$key] : $default;
        }
        $session = self::session();
        self::flushEphemeralInto($session);
        return $session->get($key, $default);
    }

    public static function flashes(string $type): array
    {
        if (!self::isSessionStarted() && !self::hasSessionCookie()) {
            return [];
        }
        return self::session()->getFlashBag()->get($type);
    }

    /** Stateless HMAC token for guest actions (e.g. language switcher) without starting a PHP session. */
    public static function guestActionToken(string $action, int $dayOffset = 0): string
    {
        $key = (string) ($_ENV['APP_KEY'] ?? $_SERVER['APP_KEY'] ?? '');
        if ($key === '') {
            $keyFile = \dirname(__DIR__, 2) . '/cache/config/guest_hmac.key';
            if (is_file($keyFile)) {
                $key = trim((string) @file_get_contents($keyFile));
            }
            if ($key === '') {
                $key = bin2hex(random_bytes(32));
                $dir = \dirname($keyFile);
                if (!is_dir($dir)) {
                    @mkdir($dir, 0750, true);
                }
                @file_put_contents($keyFile, $key, LOCK_EX);
                @chmod($keyFile, 0600);
            }
        }
        $day = gmdate('Y-m-d', time() + ($dayOffset * 86400));
        $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120);
        return hash_hmac('sha256', $action . '|' . $day . '|' . $ua, $key);
    }

    public static function verifyGuestActionToken(string $action, string $provided): bool
    {
        if ($provided === '') {
            return false;
        }
        return hash_equals(self::guestActionToken($action, 0), $provided)
            || hash_equals(self::guestActionToken($action, -1), $provided);
    }

    /**
     * Set a flash message (temporary session data that deletes itself after reading)
     */
    public static function flash(string $type, string $message): void
    {
        self::session()->getFlashBag()->add($type, $message);
    }

    // --- Responses ---

    private const array DEFAULT_SECURITY_HEADERS = [
        'X-Content-Type-Options'       => 'nosniff',
        'Referrer-Policy'              => 'strict-origin-when-cross-origin',
        'X-Frame-Options'              => 'SAMEORIGIN',
        'Permissions-Policy'           => 'camera=(), microphone=(), geolocation=(), payment=()',
        'Cross-Origin-Opener-Policy'   => 'same-origin',
        'Cross-Origin-Resource-Policy' => 'same-site',
    ];

    /** Applies baseline security headers (without overwriting explicit headers) and sends the Response. */
    public static function send(Response $response): never
    {
        foreach (self::DEFAULT_SECURITY_HEADERS as $header => $value) {
            if (!$response->headers->has($header)) {
                $response->headers->set($header, $value);
            }
        }
        if (self::request()->isSecure() && !$response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if (!$response->headers->has('Content-Security-Policy') && !$response->headers->has('Content-Security-Policy-Report-Only')) {
            $nonce = self::cspNonce();
            $csp = "default-src 'self'; "
                . "script-src 'self' 'nonce-{$nonce}' https://challenges.cloudflare.com https://js.hcaptcha.com; "
                . "style-src 'self' 'unsafe-inline'; "
                . "img-src 'self' data: https:; "
                . "font-src 'self' data:; "
                . "frame-src 'self' https://www.youtube.com https://challenges.cloudflare.com https://newassets.hcaptcha.com; "
                . "object-src 'none'; "
                . "base-uri 'self'; "
                . "form-action 'self'; "
                . "frame-ancestors 'self'; "
                . (self::request()->isSecure() ? "upgrade-insecure-requests; " : '')
                . "report-uri /csp-report/; report-to csp-endpoint";
            $enforce = false;
            try {
                $enforce = !empty(\JH\Common\Config::siteConfig()['csp_enforce']);
            } catch (\Throwable) {
            }
            if (!$response->headers->has('Reporting-Endpoints')) {
                $response->headers->set('Reporting-Endpoints', 'csp-endpoint="/csp-report/"');
            }
            $response->headers->set($enforce ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only', $csp);
        }
        if ($response->getStatusCode() === 200
            && !$response->headers->has('Link')
            && str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')
        ) {
            $linkHeader = self::buildPreloadLinkHeader();
            if ($linkHeader !== '') {
                $response->headers->set('Link', $linkHeader);
            }
        }
        if (!headers_sent()) {
            header_remove('Cache-Control');
        }
        $response->send();
        exit;
    }

    public static function response(string $content, int $status = 200, array $headers = []): never
    {
        self::send(new Response($content, $status, $headers));
    }

    /** Builds RFC 8288 Link preload headers via Symfony WebLink so 103 Early Hints matches SRI & versioned URLs. */
    public static function buildPreloadLinkHeader(): string
    {
        $assets = ['/static/css/bootstrap.min.css', '/static/css/icon/bootstrap-icons.min.css', '/static/css/app.min.css'];
        $provider = new \Symfony\Component\WebLink\GenericLinkProvider();
        foreach ($assets as $path) {
            $href = \JH\Theme\Functions::asset($path);
            $link = (new \Symfony\Component\WebLink\Link('preload', $href))->withAttribute('as', 'style');
            $sri = \JH\Theme\Functions::sri($path);
            if ($sri !== '') {
                $link = $link
                    ->withAttribute('integrity', $sri)
                    ->withAttribute('crossorigin', 'anonymous');
            }
            $provider = $provider->withLink($link);
        }
        $biFont = \JH\Theme\Functions::asset('/static/css/icon/fonts/bootstrap-icons.subset.woff2');
        $provider = $provider->withLink(
            (new \Symfony\Component\WebLink\Link('preload', $biFont))
                ->withAttribute('as', 'font')
                ->withAttribute('type', 'font/woff2')
                ->withAttribute('crossorigin', 'anonymous')
        );
        $bsJs = \JH\Theme\Functions::asset('/static/js/bootstrap.bundle.min.js');
        $provider = $provider->withLink(new \Symfony\Component\WebLink\Link('modulepreload', $bsJs));
        return (string) (new \Symfony\Component\WebLink\HttpHeaderSerializer())->serialize($provider->getLinks());
    }

    /** True for anonymous GET requests that carry no session cookie and have not started a session. */
    public static function isCacheableGuest(): bool
    {
        return self::method() === 'GET' && !self::isSessionStarted() && !self::hasSessionCookie();
    }

    /** Sends an authenticated/private JSON response with ETag validation (304 Not Modified). */
    public static function cachedPrivateJson(mixed $data, int $status = 200, array $extraHeaders = []): never
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!\is_string($json)) {
            self::json($data, $status, $extraHeaders);
        }
        $etag = '"' . hash('xxh3', $json) . '"';
        $headers = array_merge([
            'Content-Type' => 'application/json',
            'ETag' => $etag,
            'Cache-Control' => 'private, no-cache',
        ], $extraHeaders);

        if ($status === 200 && self::etagMatches($etag)) {
            self::send(new Response('', 304, $headers));
        }
        self::send(new Response($json, $status, $headers));
    }

    /**
     * Send an HTTP response with ETag / 304 validation and explicit Cache-Control.
     */
    public static function etagMatches(string $etag): bool
    {
        $clientTags = array_map(
            static fn(string $t): string => preg_replace('~^W/|-(?:gzip|br)(?=")~', '', trim($t)) ?? trim($t),
            explode(',', (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''))
        );
        return \in_array($etag, $clientTags, true) || \in_array('*', $clientTags, true);
    }

    public static function cachedPublicResponse(string $content, string $contentType, int $maxAge = 300, array $extraHeaders = []): never
    {
        $etag = '"' . hash('xxh3', $content) . '"';
        $headers = array_merge([
            'Content-Type' => $contentType,
            'ETag' => $etag,
            'Cache-Control' => $maxAge > 0
                ? "public, max-age={$maxAge}, stale-while-revalidate=" . min($maxAge * 2, 3600)
                : 'private, no-store',
        ], $extraHeaders);

        $ifNoneMatch = (string) self::request()->headers->get('If-None-Match', '');
        if ($ifNoneMatch !== '' && $maxAge > 0) {
            foreach (array_map('trim', explode(',', $ifNoneMatch)) as $candidate) {
                $clean = preg_replace('/^W\//', '', $candidate);
                if ($candidate === '*' || $clean === $etag) {
                    self::send(new Response('', 304, $headers));
                }
            }
        }

        self::send(new Response($content, 200, $headers));
    }
    /**
     * json output
     * @param mixed $data
     * @param int $status
     * @param array $headers
     * @return never
     */
    public static function json(mixed $data, int $status = 200, array $headers = []): never
    {
        self::send(new JsonResponse($data, $status, $headers));
    }

    public static function redirect(string $url, int $status = 302): never
    {
        self::send(new RedirectResponse($url, $status));
    }

    /**
     * Securely fetch the Request Origin header.
     */
    public static function origin(): ?string
    {
        return self::request()->headers->get('Origin');
    }

    /**
     * Retrieve all active attributes stored in the session.
     */
    public static function allSession(): array
    {
        return self::session()->all();
    }
    /**
     * hasFile
     * @param string $key
     * @return bool
     */
    public static function hasFile(string $key): bool
    {
        return self::file($key) instanceof UploadedFile;
    }
    /**
     * Check if its an ajax request
     * @return bool
     */
    public static function isAjax(): bool
    {
        return self::request()->isXmlHttpRequest();
    }
    /**
     * to check type of request method
     * @return string
     */
    public static function method(): string
    {
        return self::request()->getMethod();
    }
    public static function attribute(string $key, mixed $default = null): mixed
    {
        return self::request()->attributes->get($key, $default);
    }

    /** Release the PHP session file lock early on read-only endpoints so concurrent requests don't serialize. */
    public static function releaseSessionLock(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (self::$session !== null && self::$session->isStarted()) {
                self::$session->save();
            } else {
                session_write_close();
            }
        }
    }

}
