<?php
/**
 * Runs the Messenger worker (mail + scrape queues) and the recurring Scheduler in a single process.
 * Keep ONE copy running (Supervisor / systemd / Windows service / NSSM):
 *   php bin/process.php
 *
 * Do NOT run bin/messenger_worker.php or bin/scheduler.php at the same time as this script.
 *
 * It exits cleanly after 1 hour or at 256 MB, and the process manager starts a fresh copy.
 * That also picks up newly deployed code.
 */

use JH\Common\Config;
use JH\Common\JobLock;
use JH\Mail\MailQueue;
use JH\Mail\Message\SendEmail;
use JH\Maintenance\MaintenanceService;
use JH\Maintenance\RunMaintenance;
use JH\Push\Message\SendWebPush;
use JH\Push\PushQueue;
use JH\Search\Message\CheckSavedSearches;
use JH\Search\Message\ProcessSearchQueue;
use JH\Search\SavedSearchService;
use JH\Search\Search;
use JH\Torrent\Message\ScrapeBatch;
use JH\Torrent\Message\ScrapeTorrent;
use JH\Torrent\ScrapeQueue;
use JH\User\User;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../backend/bootstrap.php';

// 1. Recurring schedule (exposed as a Messenger transport so one Worker handles everything)
$schedule = (new Schedule())
    ->add(RecurringMessage::every('30 minutes', new ScrapeBatch(640)))
    // retries search index changes that could not be applied while Manticore was unavailable
    ->add(RecurringMessage::every('1 minute', new ProcessSearchQueue(200)))
    // checks saved searches and sends PM + Web Push alerts for new releases
    ->add(RecurringMessage::every('15 minutes', new CheckSavedSearches(200)))
    ->add(RecurringMessage::every('1 hour', new RunMaintenance()));

$schedulerTransport = new SchedulerTransport(
    new MessageGenerator($schedule, 'scheduler', new Clock())
);

// 2. Shared senders locator for queued transports (mail + scrape)
$senders = new ServiceLocator([
    MailQueue::TRANSPORT   => static fn() => MailQueue::transport(),
    PushQueue::TRANSPORT   => static fn() => PushQueue::transport(),
    ScrapeQueue::TRANSPORT => static fn() => ScrapeQueue::transport(),
]);

// 3. Combined message bus for emails, push alerts, queued scrape jobs, and scheduled tasks
$bus = new MessageBus([
    new SendMessageMiddleware(new SendersLocator([
        SendEmail::class     => [MailQueue::TRANSPORT],
        SendWebPush::class   => [PushQueue::TRANSPORT],
        ScrapeTorrent::class => [ScrapeQueue::TRANSPORT],
        ScrapeBatch::class   => [ScrapeQueue::TRANSPORT],
    ], $senders)),
    new HandleMessageMiddleware(new HandlersLocator([
        SendEmail::class          => [MailQueue::handle(...)],
        SendWebPush::class        => [PushQueue::handle(...)],
        ScrapeTorrent::class      => [ScrapeQueue::handler()->onTorrent(...)],
        ScrapeBatch::class        => [static fn(ScrapeBatch $m) => JobLock::runExclusive('job_scrape_batch', 1500.0, static fn() => ScrapeQueue::handler()->onBatch($m))],
        ProcessSearchQueue::class => [static fn(ProcessSearchQueue $m) => JobLock::runExclusive('job_search_queue', 55.0, static fn() => (new Search('', '', true))->processQueue($m->limit))],
        CheckSavedSearches::class => [static fn(CheckSavedSearches $m) => JobLock::runExclusive('job_saved_searches', 840.0, static fn() => SavedSearchService::runAlerts($m->limit))],
        RunMaintenance::class     => [static fn(RunMaintenance $m) => JobLock::runExclusive('job_maintenance', 600.0, static fn() => MaintenanceService::run())],
    ])),
]);

// 4. Retry strategies for queued transports (scheduled tasks recur on their own)
$retryStrategies = new ServiceLocator([
    // Failed emails retry after 30 s, 1 min, and 2 min, then drop (and log).
    MailQueue::TRANSPORT => static fn() => new MultiplierRetryStrategy(
        maxRetries: 3,
        delayMilliseconds: 30_000,
        multiplier: 2
    ),
    // Failed web push alerts retry after 15 s and 30 s, then drop.
    PushQueue::TRANSPORT => static fn() => new MultiplierRetryStrategy(
        maxRetries: 2,
        delayMilliseconds: 15_000,
        multiplier: 2
    ),
    // A new torrent that no tracker knows yet is retried after 1, 2, 4, and 8 minutes, then dropped.
    ScrapeQueue::TRANSPORT => static fn() => new MultiplierRetryStrategy(
        maxRetries: 4,
        delayMilliseconds: 60_000,
        multiplier: 2
    ),
]);

$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new SendFailedMessageForRetryListener(
    $senders,
    $retryStrategies,
    ScrapeQueue::logger()
));

// Stop after an hour or at 256 MB; systemd/Supervisor/NSSM starts a fresh worker.
// WorkerRunningEvent fires after each handled message (or empty poll), so a job in progress is never cut off.
$endTime       = microtime(true) + 3600;
$memoryLimit   = 256 * 1024 * 1024;
$lastHeartbeat = 0.0;

$dispatcher->addListener(WorkerStartedEvent::class, static function (): void {
    ScrapeQueue::updateWorkerHeartbeat();
});
$dispatcher->addListener(WorkerStoppedEvent::class, static function (): void {
    ScrapeQueue::clearWorkerHeartbeat();
});

$dispatcher->addListener(WorkerRunningEvent::class, function (WorkerRunningEvent $event) use ($endTime, $memoryLimit, &$lastHeartbeat): void {
    if (microtime(true) - $lastHeartbeat >= 10) {
        ScrapeQueue::updateWorkerHeartbeat();
        // Refresh in-memory config & user caches so staff panel edits take effect immediately
        Config::reset();
        User::clearMemoryCache();
        \JH\Init\Init::cache()->clearMemoryCache();
        \JH\Cache\TaggedCache::resetInstance();
        $lastHeartbeat = microtime(true);
    }
    while (ScrapeQueue::isWorkerPaused()) {
        if (microtime(true) > $endTime || memory_get_usage(true) > $memoryLimit) {
            $event->getWorker()->stop();
            return;
        }
        if (microtime(true) - $lastHeartbeat >= 10) {
            ScrapeQueue::updateWorkerHeartbeat();
            $lastHeartbeat = microtime(true);
        }
        sleep(2);
    }
    if (microtime(true) > $endTime || memory_get_usage(true) > $memoryLimit) {
        $event->getWorker()->stop();
    }
});

// 5. Worker polling mode: --queue=all (default), --queue=fast (mail+push), or --queue=slow (scrape+scheduler)
$queueMode = 'all';
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--queue=')) {
        $candidate = strtolower(substr($arg, 8));
        if (\in_array($candidate, ['fast', 'slow', 'all'], true)) {
            $queueMode = $candidate;
        }
    }
}

$receivers = match ($queueMode) {
    'fast' => [
        MailQueue::TRANSPORT => MailQueue::transport(),
        PushQueue::TRANSPORT => PushQueue::transport(),
    ],
    'slow' => [
        ScrapeQueue::TRANSPORT => ScrapeQueue::transport(),
        'scheduler'            => $schedulerTransport,
    ],
    default => [
        MailQueue::TRANSPORT   => MailQueue::transport(),
        PushQueue::TRANSPORT   => PushQueue::transport(),
        ScrapeQueue::TRANSPORT => ScrapeQueue::transport(),
        'scheduler'            => $schedulerTransport,
    ],
};

$worker = new Worker(
    $receivers,
    $bus,
    $dispatcher,
    ScrapeQueue::logger()
);

try {
    while (ScrapeQueue::isWorkerPaused()) {
        if (microtime(true) > $endTime || memory_get_usage(true) > $memoryLimit) {
            exit(0);
        }
        if (microtime(true) - $lastHeartbeat >= 10) {
            ScrapeQueue::updateWorkerHeartbeat();
            $lastHeartbeat = microtime(true);
        }
        sleep(2);
    }
    $worker->run(['sleep' => 1_000_000]);   // poll every second when idle
} finally {
    ScrapeQueue::clearWorkerHeartbeat();
}
