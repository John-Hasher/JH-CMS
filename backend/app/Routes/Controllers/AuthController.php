<?php
declare(strict_types=1);

namespace JH\Routes\Controllers;

use JH\Routes\BaseController;
use JH\Routes\RateLimit;
use JH\Routes\Route;

final class AuthController extends BaseController
{
    #[Route(['GET', 'POST'], '/login/', name: 'login')]
    #[RateLimit(max: 15, window: 900, postOnly: true)]
    public static function login(): void
    {
        self::requirePage('auth/login');
    }

    #[Route(['GET', 'POST'], '/logout/', name: 'logout')]
    public static function logout(): void
    {
        self::requirePage('auth/logout');
    }

    #[Route(['GET', 'POST'], '/register/', name: 'register')]
    #[RateLimit(max: 10, window: 900, postOnly: true)]
    public static function register(): void
    {
        self::requirePage('auth/register');
    }

    #[Route('GET', '/account/verify/', name: 'account.verify')]
    public static function verify(): void
    {
        self::requirePage('auth/verify');
    }

    #[Route(['GET', 'POST'], '/account/recovery/', name: 'account.recovery')]
    #[RateLimit(max: 5, window: 900, postOnly: true)]
    public static function recover(): void
    {
        self::requirePage('auth/recovery');
    }

    #[Route(['GET', 'POST'], '/account/reset/[{token}/]', name: 'account.reset')]
    #[RateLimit(max: 10, window: 900, postOnly: true)]
    public static function recoverComplete(?string $token = null): void
    {
        self::requirePage('auth/reset', ['ptkn' => $token]);
    }

    #[Route(['GET', 'POST'], '/r/{sel}/', group: '/auth', name: 'passkey.register')]
    #[RateLimit(max: 20, window: 300, scope: 'ip', ajax: true)]
    public static function pkRegister(string $sel): void
    {
        self::requirePage('response/auth/pkRegister', ['sel' => $sel]);
    }

    #[Route(['GET', 'POST'], '/l/{sel}/', group: '/auth', name: 'passkey.login')]
    #[RateLimit(max: 20, window: 300, ajax: true)]
    public static function pkLogin(string $sel): void
    {
        self::requirePage('response/auth/pkLogin', ['sel' => $sel]);
    }

    #[Route('POST', '/register/check/', name: 'register.check')]
    #[RateLimit(max: 30, window: 60, ajax: true)]
    public static function nameCheck(): void
    {
        self::requirePage('response/auth/nameCheck');
    }

    #[Route('GET', '/captcha/refresh/', name: 'captcha.refresh')]
    #[RateLimit(max: 20, window: 60, scope: 'ip')]
    public static function captchaRefresh(): void
    {
        self::requirePage('response/auth/HVerify');
    }

    #[Route('POST', '/ping/', name: 'auth.ping')]
    public static function ping(): void
    {
        self::requirePage('response/auth/auth');
    }
}
