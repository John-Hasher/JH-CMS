<?php
declare(strict_types=1);
namespace JH\Search\Message;

/** Apply the pending search index changes from search_queue (sent by the scheduler). */
final class ProcessSearchQueue
{
    public function __construct(public readonly int $limit = 200)
    {
    }
}
