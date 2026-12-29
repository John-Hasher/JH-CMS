<?php
declare(strict_types=1);

use JH\Http;
use JH\Init\Init;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\User\NotificationService;

Init::loggedIn();

$user = Http::getSession('CURUSER', []);
$userId = (int) ($user['id'] ?? 0);
$service = new NotificationService();
$csrfKey = 'notif_token';
$csrf = new Csrf($csrfKey);
$action = (string) Http::attribute('action', 'list');

if (Http::method() === 'POST') {
    if (!$csrf->verifyRequest()) {
        Http::redirect('/notifications/', 303);
    }
    if ($action === 'read') {
        $id = (int) Http::post('id', 0);
        $service->markRead($userId, $id);
    } elseif ($action === 'read-all') {
        $service->markAllRead($userId);
    }
    $redirect = (string) Http::post('redirect', '/notifications/');
    if (!preg_match('#^/(?![/\\\\])#', $redirect)) {
        $redirect = '/notifications/';
    }
    Http::redirect($redirect, 303);
}

$filter = (string) Http::query('filter', 'all');
$unreadOnly = $filter === 'unread';
$items = $service->listForUser($userId, $unreadOnly, 60, 0);
$unreadCount = $service->unreadCount($userId);

Http::response(View::render('account/notifications.latte', [
    'title'       => 'Notifications',
    'items'       => $items,
    'filter'      => $unreadOnly ? 'unread' : 'all',
    'unreadCount' => $unreadCount,
    'csrfKey'     => $csrfKey,
    'csrfToken'   => $csrf->getToken(),
]));
