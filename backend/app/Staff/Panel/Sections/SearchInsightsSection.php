<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\CsvExporter;
use JH\Language;
use JH\Search\Search;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use JH\User\Permissions;

/**
 * Staff Search Insights: top trending queries and zero-result search queries from search_logs.
 */
final class SearchInsightsSection extends Section
{
    public function key(): string
    {
        return 'search-insights';
    }

    public function title(): string
    {
        return self::t('searchinsights.title');
    }

    public function icon(): string
    {
        return 'bi-graph-up-arrow';
    }

    public function order(): int
    {
        return 82;
    }

    public function permission(): string
    {
        return 'staff.search.insights';
    }

    public function canAccess(array $user): bool
    {
        return Permissions::can($user, 'staff.search.insights')
            || Permissions::can($user, 'staff.search.monitor');
    }

    public function group(): string
    {
        return self::t('group.operations');
    }

    public function description(): string
    {
        return self::t('searchinsights.description');
    }

    public function permissions(): array
    {
        return [$this->permission() => self::t('searchinsights.permission')];
    }

    public function summary(Context $ctx): ?string
    {
        try {
            $count = (int) $ctx->db->run(
                'SELECT COUNT(*) FROM search_logs WHERE searched_at >= (NOW() - INTERVAL 7 DAY)',
                null,
                'COUNT'
            );
            return self::t('searchinsights.summary', ['%count%' => number_format($count)]);
        } catch (\Throwable) {
            return null;
        }
    }

    public function handle(Context $ctx): Result
    {
        $days = (int) ($ctx->query['days'] ?? 7);
        if (!\in_array($days, [7, 14, 30], true)) {
            $days = 7;
        }

        $search = new Search('', '', true);
        $trending = $search->trending($days, 25);
        $zeroResults = $search->zeroResultQueries($days, 25);

        if ($ctx->action === 'export') {
            $rows = [];
            foreach ($trending as $r) {
                $rows[] = ['trending', (string) ($r['query'] ?? ''), (string) ($r['searches'] ?? 0)];
            }
            foreach ($zeroResults as $r) {
                $rows[] = ['zero_result', (string) ($r['query'] ?? ''), (string) ($r['searches'] ?? 0)];
            }
            $csv = CsvExporter::make(['Type', 'Query', 'Searches'], $rows);
            return Result::download($csv, "search-insights-{$days}d-" . date('Ymd-His') . '.csv');
        }
        if ($ctx->action !== null && $ctx->action !== 'list') {
            return Result::notFound();
        }

        return Result::view('sections/search-insights.latte', [
            'sectionTitle' => $this->title(),
            'sectionIcon'  => $this->icon(),
            'days'         => $days,
            'trending'     => $trending,
            'zeroResults'  => $zeroResults,
            'dailyChart'   => $search->dailyVolume($days),
        ]);
    }

    private static function t(string $key, array $params = []): string
    {
        return Language::service()->trans($key, $params, 'staff');
    }
}
