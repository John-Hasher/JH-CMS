<?php
declare(strict_types=1);

namespace JH\Auth;

use JH\Network\HttpClientFactory;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Gregwar\Captcha\CaptchaBuilder;
use Gregwar\Captcha\PhraseBuilder;
use JH\Common\Config;
use JH\Http;
use JH\Network\Network as N;

/**
 * Captcha / human verification.
 *
 * Config key "captcha":
 *   turnstile : Cloudflare Turnstile
 *   hcaptcha  : hCaptcha
 *   gregwar   : local image captcha (gregwar/captcha, needs ext-gd)
 *   anything else (default): same as gregwar
 *
 * Optional config keys:
 *   captcha_refresh_url         URL of the refresh endpoint (default /captcha/refresh)
 *   captcha_turnstile_callback  JS callback name (default "onSuccess", "" to disable)
 *   captcha_hostname            if set, remote tokens must have been issued for this hostname
 */
class HVerify
{
    private const SESSION_CODE = 'hcode';
    private const SESSION_TIME = 'hcode_time';

    private const CODE_TTL = 600;            // seconds a local code stays valid
    private const REFRESH_MIN_INTERVAL = 1;  // seconds between refreshes
    private const CODE_MIN = 5;
    private const CODE_MAX = 6;

    private const TURNSTILE_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    private const HCAPTCHA_URL  = 'https://hcaptcha.com/siteverify';

    private array $config;
    private ?HttpClientInterface $client = null;

    public function __construct()
    {
        $this->config = Config::siteConfig();

        if ($this->isRemote()) {
            $this->client = HttpClientFactory::get([
                'timeout'      => 3, // idle timeout
                'max_duration' => 5, // total time per request
            ]);
        }
    }

    private function driver(): string
    {
        $d = strtolower((string) ($this->config['captcha'] ?? ''));

        return match ($d) {
            'turnstile', 'hcaptcha' => $d,
            default => 'gregwar',
        };
    }

    private function isRemote(): bool
    {
        return \in_array($this->driver(), ['turnstile', 'hcaptcha'], true);
    }

    private function isLocal(): bool
    {
        return !$this->isRemote();
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /* ------------------------------------------------------------------
     * Rendering
     * ---------------------------------------------------------------- */

    public function viewChallenge(): string
    {
        switch ($this->driver()) {
            case 'turnstile':
                $callback = (string) ($this->config['captcha_turnstile_callback'] ?? 'onSuccess');
                $cb = $callback !== '' ? ' data-callback="' . self::e($callback) . '"' : '';

                return '<div class="cf-turnstile" data-sitekey="'
                    . self::e((string) ($this->config['captcha_turnstile_publickey'] ?? ''))
                    . '" data-theme="light" data-size="normal"' . $cb . '></div>';

            case 'hcaptcha':
                return '<div class="h-captcha" data-sitekey="'
                    . self::e((string) ($this->config['captcha_hcaptcha_publickey'] ?? ''))
                    . '"></div>';

            default:
                return $this->renderLocalChallenge();
        }
    }

    /**
     * Self-contained, balanced HTML block (image + refresh button + input).
     */
    private function renderLocalChallenge(): string
    {
        $image   = self::e($this->generateLocalImage());
        $refresh = self::e((string) '/captcha/refresh/');

        return '<div class="hcaptcha-local d-inline-flex flex-wrap align-items-center gap-2">'
            . '<img class="hcaptcha-image rounded border" alt="Verification code" src="' . $image . '">'
            . '<button type="button" class="btn-outline theme-secondary hcaptcha-refresh" data-hcaptcha-refresh="' . $refresh . '"'
            . ' aria-label="Refresh code" title="Refresh code">&#8635;</button>'
            . '<input id="hverification" class="form-control" style="width:8.5rem" type="text" maxlength="7" name="code"'
            . ' placeholder="Enter code" autocomplete="off" autocapitalize="off" spellcheck="false" required>'
            . '</div>';
    }

    public function verificationScript(): ?string
    {
        // Always return raw JS (no <script> tags) so callers can embed it inside {block js}.
        switch ($this->driver()) {
            case 'turnstile':
                return "(function(){var s=document.createElement('script');s.src='https://challenges.cloudflare.com/turnstile/v0/api.js';s.async=true;s.defer=true;document.head.appendChild(s);})();";

            case 'hcaptcha':
                return "(function(){var s=document.createElement('script');s.src='https://js.hcaptcha.com/1/api.js';s.async=true;s.defer=true;document.head.appendChild(s);})();";

            default:
                return <<<'HTML'
(function () {
    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest && ev.target.closest('[data-hcaptcha-refresh]');
        if (!btn || btn.disabled) { return; }
        ev.preventDefault();

        var box   = btn.closest('.hcaptcha-local');
        var img   = box && box.querySelector('.hcaptcha-image');
        var input = box && box.querySelector('input[name="code"]');
        if (!img) { return; }

        btn.disabled = true;
        fetch(btn.getAttribute('data-hcaptcha-refresh'), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) {
            if (d && d.image) {
                img.src = d.image;
                if (input) { input.value = ''; input.focus(); }
            }
        })
        .catch(function () {})
        .then(function () { setTimeout(function () { btn.disabled = false; }, 1000); });
    });
})();
HTML;
        }
    }

    /* ------------------------------------------------------------------
     * Local captcha generation + refresh
     * ---------------------------------------------------------------- */

    /**
     * Generates a new code, stores it in the session and returns the image as a data URI.
     */
    private function generateLocalImage(): string
    {
        $length = random_int(self::CODE_MIN, self::CODE_MAX);

        $builder = new CaptchaBuilder(null, new PhraseBuilder($length));
        $builder->build(160, 50);

        Http::setSession(self::SESSION_CODE, strtolower($builder->getPhrase()));
        Http::setSession(self::SESSION_TIME, time());

        return $builder->inline();
    }

    /**
     * Generates a fresh local captcha for the refresh button.
     * Returns ['image' => data URI], or null if not applicable or rate limited.
     */
    public function refreshChallenge(): ?array
    {
        if (!$this->isLocal()) {
            return null;
        }

        $last = Http::getSession(self::SESSION_TIME);
        if (is_numeric($last) && (time() - (int) $last) < self::REFRESH_MIN_INTERVAL) {
            return null;
        }

        return ['image' => $this->generateLocalImage()];
    }

    /**
     * Convenience for the refresh endpoint: sends the JSON response.
     * Call it from your route and return afterwards.
     */
    public function respondToRefresh(): never
    {
        $headers = ['Cache-Control' => 'no-store, max-age=0'];
        $result = $this->refreshChallenge();
        if ($result === null) {
            Http::json(['error' => 'too_many_requests'], 429, $headers);
        }

        Http::json($result, 200, $headers);
    }

    /* ------------------------------------------------------------------
     * Verification
     * ---------------------------------------------------------------- */

    public function verifyChallenge(mixed $token): bool
    {
        if (!is_string($token)) {
            return false;
        }

        $token = trim($token);
        if ($token === '' || strlen($token) > 4096) {
            return false;
        }

        return match ($this->driver()) {
            'turnstile' => $this->siteVerify(
                self::TURNSTILE_URL,
                (string) ($this->config['captcha_turnstile_secretkey'] ?? ''),
                $token,
                'Turnstile'
            ),
            'hcaptcha' => $this->siteVerify(
                self::HCAPTCHA_URL,
                (string) ($this->config['captcha_hcaptcha_secretkey'] ?? ''),
                $token,
                'hCaptcha'
            ),
            default => $this->verifyLocal($token),
        };
    }

    private function verifyLocal(string $input): bool
    {
        $code = Http::getSession(self::SESSION_CODE);
        $time = Http::getSession(self::SESSION_TIME);

        // Single use: always invalidate, whether the attempt succeeds or not.
        Http::setSession(self::SESSION_CODE, '');
        Http::setSession(self::SESSION_TIME, 0);

        if (!is_string($code) || $code === '') {
            return false;
        }

        if (!is_numeric($time) || (time() - (int) $time) > self::CODE_TTL) {
            return false;
        }

        return hash_equals(strtolower($code), strtolower($input));
    }

    private function siteVerify(string $url, string $secret, string $token, string $label): bool
    {
        if ($this->client === null || $secret === '') {
            error_log("{$label} verification skipped: secret key is not configured");
            return false;
        }

        try {
            // an array body is sent as application/x-www-form-urlencoded
            $response = $this->client->request('POST', $url, [
                'body' => [
                    'secret'   => $secret,
                    'response' => $token,
                    'remoteip' => N::getIP(),
                ],
            ]);

            // getContent() throws on 3xx/4xx/5xx; caught by the catch block below
            $data = json_decode($response->getContent(), true);

            if (!is_array($data) || ($data['success'] ?? false) !== true) {
                return false;
            }

            $expectedHost = (string) ($this->config['captcha_hostname'] ?? '');
            if ($expectedHost !== '') {
                $host = (string) ($data['hostname'] ?? '');
                if (!hash_equals(strtolower($expectedHost), strtolower($host))) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable $e) {
            error_log("{$label} verification failed: " . $e->getMessage());
            return false;
        }
    }
}
