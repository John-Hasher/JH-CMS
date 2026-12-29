<?php
declare(strict_types=1);

namespace JH\Mail;

use JH\Common\Mail;
use JH\Log;
use JH\Mail\Message\SendEmail;
use JH\Messenger\TransportFactory;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Queues outgoing emails on the Doctrine Messenger transport ("mail") when bin/process.php is online.
 * Falls back to synchronous Mail::sendNow() automatically when the worker is offline or queueing fails.
 */
final class MailQueue
{
    public const string TRANSPORT = 'mail';

    private static ?TransportInterface $transport = null;
    private static ?MessageBus $bus = null;

    /** True when bin/process.php (or messenger_worker.php) wrote a heartbeat within the last 30 seconds. */
    public static function isWorkerOnline(): bool
    {
        $path = dirname(__DIR__, 3) . '/cache/messenger_worker.status';
        if (!is_file($path)) {
            return false;
        }
        $raw = @file_get_contents($path);
        $heartbeat = is_string($raw) ? json_decode($raw, true) : null;
        $heartbeatTime = \is_array($heartbeat) ? (int) ($heartbeat['time'] ?? 0) : 0;
        return $heartbeatTime > 0 && (time() - $heartbeatTime) <= 30;
    }

    /**
     * Queues an email if the background worker is online.
     * Returns true when queued; false when offline or queueing failed (caller should fall back to sendNow).
     */
    public static function enqueue(SendEmail $message): bool
    {
        if (!self::isWorkerOnline()) {
            return false;
        }
        try {
            self::bus()->dispatch($message);
            return true;
        } catch (\Throwable $e) {
            (new Log())->warning('mail', 'Mail queue dispatch failed, falling back to direct send', [
                'error' => $e->getMessage(),
                'to'    => $message->toEmail,
            ]);
            return false;
        }
    }

    /** Worker handler: sends via PHPMailer and throws on failure so Messenger retries it. */
    public static function handle(SendEmail $message): void
    {
        $ok = Mail::sendNow(
            $message->toEmail,
            $message->toName,
            $message->subject,
            $message->htmlBody,
            $message->altBody,
            $message->attachments
        );
        if (!$ok) {
            $reason = Mail::lastError();
            throw new \RuntimeException(
                'Failed to send email to ' . $message->toEmail . ($reason ? ': ' . $reason : '')
            );
        }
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
                SendEmail::class => [self::TRANSPORT],
            ], self::senders())),
            new HandleMessageMiddleware(new HandlersLocator([
                SendEmail::class => [self::handle(...)],
            ])),
        ]);
    }
}
