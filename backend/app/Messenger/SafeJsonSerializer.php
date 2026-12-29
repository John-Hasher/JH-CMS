<?php
declare(strict_types=1);

namespace JH\Messenger;

use JH\Mail\Message\SendEmail;
use JH\Push\Message\SendWebPush;
use JH\Torrent\Message\ScrapeBatch;
use JH\Torrent\Message\ScrapeTorrent;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * JSON serializer for Messenger queues with a strict message-class whitelist
 * (avoids PHP unserialize() object injection and keeps messenger_messages human-readable).
 */
final class SafeJsonSerializer implements SerializerInterface
{
    private const array ALLOWED_MESSAGES = [
        SendEmail::class,
        SendWebPush::class,
        ScrapeTorrent::class,
        ScrapeBatch::class,
    ];

    public function encode(Envelope $envelope): array
    {
        $message = $envelope->getMessage();
        if (!\in_array($message::class, self::ALLOWED_MESSAGES, true)) {
            throw new \InvalidArgumentException('Unsupported queued message class: ' . $message::class);
        }

        $stamps = [];
        foreach ($envelope->all() as $stampList) {
            foreach ($stampList as $stamp) {
                if ($stamp instanceof DelayStamp) {
                    $stamps[] = ['type' => 'delay', 'delay' => $stamp->getDelay()];
                } elseif ($stamp instanceof RedeliveryStamp) {
                    $stamps[] = ['type' => 'redelivery', 'retryCount' => $stamp->getRetryCount()];
                } elseif ($stamp instanceof ErrorDetailsStamp) {
                    $stamps[] = [
                        'type'    => 'error',
                        'class'   => $stamp->getExceptionClass(),
                        'code'    => $stamp->getExceptionCode(),
                        'message' => $stamp->getExceptionMessage(),
                    ];
                }
            }
        }

        $body = json_encode([
            'class'   => $message::class,
            'payload' => get_object_vars($message),
            'stamps'  => $stamps,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return [
            'body'    => $body,
            'headers' => ['Content-Type' => 'application/json', 'type' => $message::class],
        ];
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $raw = (string) ($encodedEnvelope['body'] ?? '');
        if ($raw === '') {
            throw new MessageDecodingFailedException('Empty message body.');
        }

        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new MessageDecodingFailedException('Invalid JSON message payload: ' . $e->getMessage(), 0, $e);
        }

        $class   = (string) ($data['class'] ?? '');
        $payload = $data['payload'] ?? null;
        if (!\in_array($class, self::ALLOWED_MESSAGES, true) || !\is_array($payload)) {
            throw new MessageDecodingFailedException('Disallowed or malformed message class: ' . $class);
        }

        try {
            $message = new $class(...$payload);
        } catch (\Throwable $e) {
            throw new MessageDecodingFailedException('Could not hydrate message ' . $class . ': ' . $e->getMessage(), 0, $e);
        }

        $stamps = [];
        foreach (\is_array($data['stamps'] ?? null) ? $data['stamps'] : [] as $s) {
            if (!\is_array($s)) continue;
            $stamps[] = match ($s['type'] ?? '') {
                'delay'      => new DelayStamp((int) ($s['delay'] ?? 0)),
                'redelivery' => new RedeliveryStamp((int) ($s['retryCount'] ?? 0)),
                'error'      => new ErrorDetailsStamp((string) ($s['class'] ?? \RuntimeException::class), $s['code'] ?? 0, (string) ($s['message'] ?? '')),
                default      => null,
            };
        }

        return new Envelope($message, array_values(array_filter($stamps)));
    }
}
