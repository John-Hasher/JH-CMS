<?php
declare(strict_types=1);

namespace JH\Mail\Message;

/** Queued email message dispatched to the Messenger mail transport. */
final class SendEmail
{
    public function __construct(
        public readonly string $toEmail,
        public readonly string $toName,
        public readonly string $subject,
        public readonly string $htmlBody,
        public readonly string $altBody = '',
        public readonly array $attachments = [],
    )
    {
    }
}
