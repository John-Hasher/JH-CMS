<?php
declare(strict_types=1);

namespace JH\Push\Message;

/** Queued Web Push notification payload (JSON-serializable via SafeJsonSerializer). */
final class SendWebPush
{
    public function __construct(
        public readonly int $userId,
        public readonly string $title,
        public readonly string $body,
        public readonly string $url = '/',
        public readonly ?string $tag = null
    )
    {
    }
}
