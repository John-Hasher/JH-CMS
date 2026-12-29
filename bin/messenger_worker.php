<?php
/**
 * Processes queued scrape jobs. Keep ONE copy running (Supervisor / systemd / Windows service).
 *   php bin/messenger_worker.php
 *
 * It exits by itself after an hour or at 256 MB, and the process manager starts it again.
 * That also picks up newly deployed code.
 */

use JH\Torrent\ScrapeQueue;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Worker;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Adjust to how your site boots (autoloader, plus whatever Config / Init / Dbexec need outside a web request).
require __DIR__ . '/../backend/bootstrap.php';

// A new torrent that no tracker knows yet is retried after 1, 2, 4 and 8 minutes, then dropped (and logged).
$retryStrategies = new ServiceLocator([
    ScrapeQueue::TRANSPORT => fn() => new MultiplierRetryStrategy(
        maxRetries: 4,
        delayMilliseconds: 60_000,
        multiplier: 2
    ),
]);

$dispatcher = new EventDispatcher();
$dispatcher->addSubscriber(new SendFailedMessageForRetryListener(
    ScrapeQueue::senders(),
    $retryStrategies,
    ScrapeQueue::logger()
));
// Stop after an hour or at 256 MB; systemd/Supervisor starts a fresh worker.
// WorkerRunningEvent fires after each handled message (or empty poll), so a job in progress is never cut off.
$endTime     = microtime(true) + 3600;
$memoryLimit = 256 * 1024 * 1024;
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
        $lastHeartbeat = microtime(true);
    }
    if (microtime(true) > $endTime || memory_get_usage(true) > $memoryLimit) {
        $event->getWorker()->stop();
    }
});

$worker = new Worker(
    [ScrapeQueue::TRANSPORT => ScrapeQueue::transport()],
    ScrapeQueue::bus(),
    $dispatcher,
    ScrapeQueue::logger()
);

try {
    $worker->run(['sleep' => 1_000_000]);   // poll the queue every second when it is empty
} finally {
    ScrapeQueue::clearWorkerHeartbeat();
}
