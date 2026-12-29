<?php
declare(strict_types=1);

namespace JH\Push;

use JH\Log;
use JH\Mail\MailQueue;
use JH\Messenger\TransportFactory;
use JH\Push\Message\SendWebPush;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Queues Web Push notifications on Doctrine Messenger ("push") when bin/process.php is online,
 * or falls back cleanly to direct sendNow() when offline.
 */
final class PushQueue
{
    public const string TRANSPORT = 'push';

    private static ?TransportInterface $transport = null;
    private static ?MessageBus $bus = null;

    public static function sendToUser(int $userId, string $title, string $body, string $url = '/', ?string $tag = null): void
    {
        if ($userId <= 0 || !PushService::isEnabled()) {
            return;
        }
        $msg = new SendWebPush($userId, $title, $body, $url, $tag);
        if (MailQueue::isWorkerOnline()) {
            try {
                self::bus()->dispatch($msg);
                return;
            } catch (\Throwable $e) {
                (new Log())->warning('push', 'Push queue dispatch failed, falling back to direct send', [
                    'error'   => $e->getMessage(),
                    'user_id' => $userId,
                ]);
            }
        }
        (new PushService())->sendNow($userId, $title, $body, $url, $tag);
    }

    public static function handle(SendWebPush $message): void
    {
        (new PushService())->sendNow(
            $message->userId,
            $message->title,
            $message->body,
            $message->url,
            $message->tag
        );
    }

    public static function transport(): TransportInterface
    {
        if (self::$transport !== null) {
            return self::$transport;
        }
        return self::$transport = TransportFactory::create(self::TRANSPORT, 300);
    }

    public static function senders(): ServiceLocator
    {
        return new ServiceLocator([self::TRANSPORT => static fn() => self::transport()]);
    }

    public static function bus(): MessageBus
    {
        return self::$bus ??= new MessageBus([
            new SendMessageMiddleware(new SendersLocator([
                SendWebPush::class => [self::TRANSPORT],
            ], self::senders())),
            new HandleMessageMiddleware(new HandlersLocator([
                SendWebPush::class => [self::handle(...)],
            ])),
        ]);
    }
}
