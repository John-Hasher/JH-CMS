<?php
/**
 * Runs the recurring batch scrape. Keep exactly ONE copy running, next to the worker.
 *   php bin/scheduler.php
 *
 * The batch runs inside this process, one after another. If a batch takes longer than the
 * interval, the next one simply starts late and never overlaps.
 */

use JH\Maintenance\MaintenanceService;
use JH\Maintenance\RunMaintenance;
use JH\Search\Message\CheckSavedSearches;
use JH\Search\Message\ProcessSearchQueue;
use JH\Search\SavedSearchService;
use JH\Search\Search;
use JH\Torrent\Message\ScrapeBatch;
use JH\Torrent\ScrapeQueue;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\Scheduler;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Adjust to how your site boots (same as the worker).
require __DIR__ . '/../backend/bootstrap.php';

$schedule = (new Schedule())
    ->add(RecurringMessage::every('30 minutes', new ScrapeBatch(640)))
    // retries search index changes that could not be applied while Manticore was unavailable
    ->add(RecurringMessage::every('1 minute', new ProcessSearchQueue(200)))
    ->add(RecurringMessage::every('15 minutes', new CheckSavedSearches(200)))
    ->add(RecurringMessage::every('1 hour', new RunMaintenance()));

$scheduler = new Scheduler(
    handlers: [
        ScrapeBatch::class => ScrapeQueue::handler()->onBatch(...),
        ProcessSearchQueue::class => static fn(ProcessSearchQueue $m) => (new Search('', '', true))->processQueue($m->limit),
        CheckSavedSearches::class => static fn(CheckSavedSearches $m) => SavedSearchService::runAlerts($m->limit),
        RunMaintenance::class => static fn(RunMaintenance $m) => MaintenanceService::run(),
    ],
    schedules: [$schedule]
);

$scheduler->run();   // runs until the process is stopped
