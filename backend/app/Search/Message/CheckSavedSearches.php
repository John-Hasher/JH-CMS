<?php
declare(strict_types=1);

namespace JH\Search\Message;

/** Periodically evaluate saved_searches for new matches and notify users (sent by scheduler). */
final class CheckSavedSearches
{
    public function __construct(public readonly int $limit = 200)
    {
    }
}
