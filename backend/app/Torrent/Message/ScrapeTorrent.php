<?php
declare(strict_types=1);
namespace JH\Torrent\Message;

/** Scrape one torrent (sent when a torrent is added). */
final class ScrapeTorrent
{
    public function __construct(public readonly int $torrentId)
    {
    }
}
