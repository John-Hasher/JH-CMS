<?php
declare(strict_types=1);
namespace JH\Torrent\Message;

/** Scrape the torrents that were tried longest ago (sent by the scheduler). */
final class ScrapeBatch
{
    public function __construct(public readonly int $limit = 640)
    {
    }
}
