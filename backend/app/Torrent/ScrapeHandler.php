<?php
declare(strict_types=1);
namespace JH\Torrent;

use JH\DB\Dbexec;
use JH\Torrent\Message\ScrapeBatch;
use JH\Torrent\Message\ScrapeTorrent;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

final class ScrapeHandler
{
    /**
     * A newly added torrent. Trackers only know it after the uploader's client has announced,
     * so a first scrape often finds nothing. Throwing a "recoverable" exception makes Messenger
     * retry later (see the retry strategy in bin/messenger_worker.php).
     */
    public function onTorrent(ScrapeTorrent $m): void
    {
        // Direct query instead of Torrent\View: View reads the web session, which doesn't exist in a worker.
        $row = (new Dbexec())->run(
            "SELECT protocol, info_hash, info_hash2_announce, trackerurls, del FROM torrents WHERE id = ? AND del = 'no'",
            [$m->torrentId],
            "FETCH"
        );

        if (!\is_array($row) || ($row['del'] ?? '') === 'yes') {
            throw new UnrecoverableMessageHandlingException("Torrent {$m->torrentId} not found or deleted");
        }

        $hash = ($row['protocol'] === 'v2') ? $row['info_hash2_announce'] : $row['info_hash'];

        $trackers = \JH\Misc\Misc::decodeStructured((string) ($row['trackerurls'] ?? '')) ?? [];

        // Scrape::run() stores the counts, clears the cache and logs failures itself.
        if (!(new Scrape())->run((string) $hash, $trackers, $m->torrentId)) {
            throw new RecoverableMessageHandlingException("No tracker knows torrent {$m->torrentId} yet");
        }
    }

    /** The recurring job: scrape the torrents tried longest ago. */
    public function onBatch(ScrapeBatch $m): void
    {
        Scrape::runBatch($m->limit);
    }
}
