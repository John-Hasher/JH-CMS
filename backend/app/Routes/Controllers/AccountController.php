<?php
declare(strict_types=1);

namespace JH\Routes\Controllers;

use JH\Routes\BaseController;
use JH\Routes\RateLimit;
use JH\Routes\Route;

final class AccountController extends BaseController
{
    #[Route('POST', '/user/{name}/follow[/]', name: 'user.follow')]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true)]
    public static function userFollow(string $name): void
    {
        self::requirePage('response/follow', ['name' => $name]);
    }

    #[Route(['GET', 'POST'], '/user/{name}/[{page}/[{pg:\d+}/]]', name: 'user.profile')]
    public static function user(string $name, ?string $page = null, ?int $pg = 1): void
    {
        self::requirePage('account/profile', [
            'usern' => $name,
            'pg'    => $page,
            'page'  => $pg,
        ]);
    }

    #[Route(['GET', 'POST'], '/account/email-confirm/{token}/', name: 'account.email_confirm')]
    public static function emailConfirm(string $token): void
    {
        self::requirePage('account/email-confirm', ['etkn' => $token]);
    }

    #[Route(['GET', 'POST'], '/accountsettings/', name: 'account.settings')]
    public static function accountSettings(): void
    {
        self::requirePage('account/account');
    }

    #[Route('GET', '/messages/', name: 'messages')]
    public static function messages(): void
    {
        self::requirePage('chat/chat');
    }

    #[Route(['GET', 'POST'], '/messages/{name}/', name: 'messages.view')]
    #[RateLimit(max: 20, window: 60, scope: 'user', postOnly: true)]
    #[RateLimit(max: 30, window: 60, scope: 'ip', postOnly: true)]
    public static function messagesView(string $name = ''): void
    {
        self::requirePage('chat/chat-view', ['cu' => $name]);
    }

    #[Route(['GET', 'POST'], '/account/update/wall/', name: 'account.wall.status')]
    #[RateLimit(max: 20, window: 60, scope: 'user', postOnly: true)]
    public static function userWall(): void
    {
        self::requirePage('response/account/wall');
    }

    #[Route(['GET', 'POST'], '/account/wall/', name: 'account.wall.comments')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function userWallComments(): void
    {
        self::requirePage('response/comment/wall');
    }

    #[Route(['GET', 'POST'], '/account/social/', name: 'account.social')]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true, postOnly: true)]
    public static function userSocial(): void
    {
        self::requirePage('response/account/social');
    }

    #[Route('GET', '/notifications/', name: 'notifications')]
    public static function notifications(): void
    {
        self::requirePage('account/notifications', ['action' => 'list']);
    }

    #[Route('POST', '/notifications/read/', name: 'notifications.read')]
    public static function notificationsRead(): void
    {
        self::requirePage('account/notifications', ['action' => 'read']);
    }

    #[Route('POST', '/notifications/read-all/', name: 'notifications.read_all')]
    public static function notificationsReadAll(): void
    {
        self::requirePage('account/notifications', ['action' => 'read-all']);
    }

    #[Route('GET', '/following[/]', name: 'account.following')]
    public static function following(): void
    {
        self::requirePage('account/following');
    }
}
