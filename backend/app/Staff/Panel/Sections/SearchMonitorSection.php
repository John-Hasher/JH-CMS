<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Search\ContentSearch;
use JH\Search\Search;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\ConfigGroupSection;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;

/**
 * Search settings (search_host / search_port / search_index), Manticore monitoring
 * and index management (create table, index all, rebuild, purge).
 *
 * Section access:  staff.search.monitor
 * Edit settings:   staff.config.search
 * Index controls:  staff.search.manage
 */
final class SearchMonitorSection extends ConfigGroupSection
{
    private const string CONFIG_PERMISSION = 'staff.config.search';
    private const string MANAGE_PERMISSION = 'staff.search.manage';
    private const array INDEX_OPERATIONS = ['create', 'add', 'reindex', 'purge'];
    private const array DESTRUCTIVE_OPERATIONS = ['reindex', 'purge'];

    protected function groupKey(): string
    {
        return 'search';
    }

    public function title(): string
    {
        return self::t('search.monitor.title');
    }

    public function description(): string
    {
        return self::t('search.monitor.description');
    }

    public function permissions(): array
    {
        return [
            $this->permission() => self::t('search.monitor.description'),
            self::CONFIG_PERMISSION => self::t('search.permission.config'),
            self::MANAGE_PERMISSION => self::t('search.permission.manage'),
        ];
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'index') {
            return $ctx->isPost() ? $this->manageIndex($ctx) : Result::notFound();
        }
        if ($ctx->action === 'save' && !$ctx->can(self::CONFIG_PERMISSION)) {
            return Result::redirect($ctx->baseUrl, self::t('search.manage.denied'));
        }

        // list + save (including validation errors) are handled by ConfigGroupSection.
        $result = parent::handle($ctx);
        if ($result->kind !== 'view' || $result->target !== 'sections/config.latte') {
            return $result;
        }

        $search = new Search('', '', true);
        $contentSearch = new ContentSearch($ctx->db);

        return Result::view('sections/search-monitor.latte', \array_merge($result->data, [
            'monitor' => $search->monitoringInfo(),
            'consistency' => self::consistency($search),
            'contentIndex' => [
                'name' => $contentSearch->indexName(),
                'tableExists' => $contentSearch->tableExists(),
                'consistency' => self::contentConsistency($contentSearch),
            ],
            'canEditSettings' => $ctx->can(self::CONFIG_PERMISSION),
            'canManageIndex' => $ctx->can(self::MANAGE_PERMISSION),
        ]));
    }

    private function manageIndex(Context $ctx): Result
    {
        if (!$ctx->can(self::MANAGE_PERMISSION)) {
            return Result::redirect($ctx->baseUrl, self::t('search.manage.denied'));
        }

        $operation = \is_string($ctx->post['operation'] ?? null) ? $ctx->post['operation'] : '';
        if (!\in_array($operation, self::INDEX_OPERATIONS, true)) {
            return Result::notFound();
        }
        if (\in_array($operation, self::DESTRUCTIVE_OPERATIONS, true) && ($ctx->post['confirm'] ?? '') !== '1') {
            return Result::redirect($ctx->baseUrl, self::t('search.manage.confirm.required'));
        }

        // Indexing a large catalogue can take longer than the default request limit.
        @\set_time_limit(0);

        try {
            $search = new Search('', '', true);
            if (!$search->checkConnection()) {
                throw new \RuntimeException((string) $search->checkError());
            }

            $contentSearch = new ContentSearch($ctx->db);
            switch ($operation) {
                case 'create':
                    $search->createTable();
                    $contentSearch->createTable();
                    $message = self::t('search.manage.created');
                    break;
                case 'add':
                    $search->addAll();
                    $contentSearch->createTable();
                    $contentSearch->addAll();
                    $message = self::t('search.manage.indexed', ['%count%' => $search->count() + $contentSearch->count()]);
                    break;
                case 'reindex':
                    $torrentCount = $search->reindexAll();
                    $contentCount = $contentSearch->reindexAll();
                    $message = self::t('search.manage.reindexed', ['%count%' => $torrentCount + $contentCount]);
                    break;
                default: // purge
                    $search->dropAll(true);
                    $contentSearch->dropAll(true);
                    $message = self::t('search.manage.purged');
                    break;
            }
        } catch (\Throwable) {
            Audit::log($ctx, 'search.index.failed', $this->key(), ['operation' => $operation]);

            return Result::redirect($ctx->baseUrl, self::t('search.manage.failed'));
        }

        Audit::log($ctx, 'search.index.' . $operation, $this->key(), ['operation' => $operation]);

        return Result::redirect($ctx->baseUrl, $message);
    }

    private static function consistency(Search $search): ?array
    {
        try {
            return $search->consistencyCheck();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function contentConsistency(ContentSearch $search): ?array
    {
        try {
            return $search->consistencyCheck();
        } catch (\Throwable) {
            return null;
        }
    }

    private static function t(string $key, array $params = []): string
    {
        return \JH\Language::service()->trans($key, $params, 'staff');
    }
}
