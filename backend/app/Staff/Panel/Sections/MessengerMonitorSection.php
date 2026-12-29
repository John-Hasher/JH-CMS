<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Language;
use JH\Messenger\TransportFactory;
use JH\Search\SavedSearchService;
use JH\Search\Search;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use JH\Torrent\ScrapeQueue;

final class MessengerMonitorSection extends Section
{
    private const array WORKER_JOBS = ['search_queue', 'saved_searches', 'search_cache'];

    public function key(): string
    {
        return 'messenger-monitor';
    }

    public function title(): string
    {
        return Language::service()->trans('messenger.monitor.title', [], 'staff');
    }

    public function permission(): string
    {
        return 'staff.messenger.monitor';
    }

    public function group(): string
    {
        return Language::service()->trans('group.operations', [], 'staff');
    }

    public function description(): string
    {
        return Language::service()->trans('messenger.monitor.description', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-inboxes';
    }

    public function order(): int
    {
        return 86;
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'run') {
            return $ctx->isPost() ? $this->runJob($ctx) : Result::notFound();
        }
        if ($ctx->action === 'toggle-pause') {
            return $ctx->isPost() ? $this->togglePause($ctx) : Result::notFound();
        }
        if ($ctx->action !== null && $ctx->action !== 'list') {
            return Result::notFound();
        }

        return Result::view('sections/messenger-monitor.latte', [
            'monitor' => ScrapeQueue::monitoringInfo(),
            'queues' => self::queueSummary($ctx),
            'workerPaused' => ScrapeQueue::isWorkerPaused(),
            'scheduledJobs' => \JH\Messenger\ScheduleInspector::jobs(),
        ]);
    }

    private function togglePause(Context $ctx): Result
    {
        $paused = !ScrapeQueue::isWorkerPaused();
        $ok = ScrapeQueue::setWorkerPaused($paused);
        Audit::log($ctx, $paused ? 'messenger.worker.pause' : 'messenger.worker.resume', 'worker:process', ['ok' => $ok]);
        return Result::redirect(
            $ctx->baseUrl,
            $ok
                ? ($paused ? 'Background worker paused.' : 'Background worker resumed.')
                : 'Failed to update worker pause flag.',
            $ok ? 'success' : 'danger'
        );
    }

    private function runJob(Context $ctx): Result
    {
        $job = $ctx->str('job');
        if (!\in_array($job, self::WORKER_JOBS, true)) {
            return Result::notFound();
        }

        try {
            $count = 0;
            if ($job === 'search_queue') {
                $count = (new Search('', '', true))->processQueue(200);
            } elseif ($job === 'saved_searches') {
                $count = SavedSearchService::runAlerts(200);
            } else {
                (new Search('', '', true))->flushCache();
            }

            Audit::log($ctx, 'messenger.job', 'job:' . $job, ['count' => $count]);
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('messenger.actions.ran.' . $job, ['%count%' => $count], 'staff')
            );
        } catch (\Throwable $e) {
            return Result::redirect(
                $ctx->baseUrl,
                Language::service()->trans('messenger.actions.failed', ['%error%' => $e->getMessage()], 'staff'),
                'danger'
            );
        }
    }

    /**
     * Collects queue counts across Symfony Messenger queues, Manticore search queue, and saved searches.
     *
     * @return array<string, int>
     */
    private static function queueSummary(Context $ctx): array
    {
        $summary = [
            'mail' => 0,
            'push' => 0,
            'scrape' => 0,
            'failed' => 0,
            'search_queue' => 0,
            'saved_searches' => 0,
        ];

        try {
            $redisCounts = TransportFactory::redisStreamCounts(['mail', 'push', 'scrape', 'failed']);
            foreach ($redisCounts as $k => $cnt) {
                $summary[$k] += (int) $cnt;
            }
        } catch (\Throwable) {
        }

        try {
            $rows = $ctx->db->run(
                'SELECT queue_name, COUNT(*) AS cnt FROM messenger_messages GROUP BY queue_name',
                null,
                'ALL'
            ) ?: [];
            foreach ($rows as $row) {
                $q = strtolower((string) ($row['queue_name'] ?? ''));
                if (isset($summary[$q])) {
                    $summary[$q] += (int) ($row['cnt'] ?? 0);
                } elseif ($q === 'default') {
                    $summary['scrape'] += (int) ($row['cnt'] ?? 0);
                }
            }
        } catch (\Throwable) {
        }

        try {
            $summary['search_queue'] = (int) $ctx->db->run('SELECT COUNT(*) FROM search_queue', null, 'COUNT');
        } catch (\Throwable) {
        }

        try {
            $summary['saved_searches'] = (int) $ctx->db->run('SELECT COUNT(*) FROM saved_searches', null, 'COUNT');
        } catch (\Throwable) {
        }

        return $summary;
    }
}
