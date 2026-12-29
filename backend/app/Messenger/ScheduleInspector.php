<?php
declare(strict_types=1);

namespace JH\Messenger;

use Cron\CronExpression;

/**
 * Inspects recurring scheduler cron expressions (matching bin/scheduler.php)
 * to display human-readable intervals and upcoming run timestamps in Staff Panel.
 */
final class ScheduleInspector
{
    /** @var list<array{name: string, expression: string, interval: string, command: string}> */
    private const array JOBS = [
        [
            'name'       => 'Scrape Batch (640)',
            'expression' => '*/30 * * * *',
            'interval'   => 'Every 30 minutes',
            'command'    => 'ScrapeBatch(640)',
        ],
        [
            'name'       => 'Search Index Queue (200)',
            'expression' => '* * * * *',
            'interval'   => 'Every minute',
            'command'    => 'ProcessSearchQueue(200)',
        ],
        [
            'name'       => 'Saved Search Alerts (200)',
            'expression' => '*/15 * * * *',
            'interval'   => 'Every 15 minutes',
            'command'    => 'CheckSavedSearches(200)',
        ],
        [
            'name'       => 'Maintenance & Pruning',
            'expression' => '0 * * * *',
            'interval'   => 'Every hour at :00',
            'command'    => 'RunMaintenance()',
        ],
    ];

    /**
     * @return array{valid: bool, expression: string, nextRun: ?string, prevRun: ?string, nextRuns: list<string>}
     */
    public static function describe(string $expr, ?\DateTimeInterface $baseTime = null): array
    {
        $clean = trim($expr);
        if ($clean === '' || !CronExpression::isValidExpression($clean)) {
            return [
                'valid'      => false,
                'expression' => $clean,
                'nextRun'    => null,
                'prevRun'    => null,
                'nextRuns'   => [],
            ];
        }

        $cron = new CronExpression($clean);
        $now = $baseTime ?? new \DateTimeImmutable('now');
        $nextRuns = array_map(
            static fn(\DateTimeInterface $dt): string => $dt->format('Y-m-d H:i:s'),
            $cron->getMultipleRunDates(3, $now)
        );

        return [
            'valid'      => true,
            'expression' => $clean,
            'nextRun'    => $nextRuns[0] ?? null,
            'prevRun'    => $cron->getPreviousRunDate($now)->format('Y-m-d H:i:s'),
            'nextRuns'   => $nextRuns,
        ];
    }

    /**
     * @return list<array{name: string, expression: string, interval: string, command: string, valid: bool, nextRun: ?string, prevRun: ?string, nextRuns: list<string>}>
     */
    public static function jobs(?\DateTimeInterface $baseTime = null): array
    {
        $out = [];
        foreach (self::JOBS as $job) {
            $meta = self::describe($job['expression'], $baseTime);
            $out[] = $job + $meta;
        }
        return $out;
    }
}
