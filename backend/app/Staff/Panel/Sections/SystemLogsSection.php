<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Log;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

final class SystemLogsSection extends Section
{
    private const int PAGE_SIZE = 50;

    public function key(): string
    {
        return 'system-logs';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('logs.title', [], 'staff');
    }

    public function permission(): string
    {
        return 'staff.logs.view';
    }

    public function permissions(): array
    {
        return [$this->permission() => \JH\Language::service()->trans('logs.permission', [], 'staff')];
    }

    public function group(): string
    {
        return \JH\Language::service()->trans('group.logs', [], 'staff');
    }

    public function description(): string
    {
        return \JH\Language::service()->trans('logs.description', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-file-earmark-text';
    }

    public function order(): int
    {
        return 91;
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->isPost() || ($ctx->action !== null && $ctx->action !== 'list')) {
            return Result::notFound();
        }

        $log = new Log();
        $channels = $log->channels();
        $channel = $ctx->query['channel'] ?? ($channels[0] ?? '');
        $query = $ctx->query['q'] ?? '';
        $pageInput = $ctx->query['page'] ?? '1';
        if (!is_string($channel) || ($channel !== '' && !in_array($channel, $channels, true))
            || ($channel === '' && $channels !== [])
            || !is_string($query) || mb_strlen($query, 'UTF-8') > 128
            || (!is_string($pageInput) && !is_int($pageInput))) {
            return Result::notFound();
        }
        $page = filter_var($pageInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($page === false) {
            return Result::notFound();
        }

        $files = $channel === '' ? [] : $log->files($channel);
        $filename = $ctx->query['file'] ?? ($files[0] ?? '');
        if (!is_string($filename) || ($filename !== '' && !in_array($filename, $files, true))
            || ($filename === '' && $files !== [])) {
            return Result::notFound();
        }

        $query = trim($query);
        $result = $filename === ''
            ? ['total' => 0, 'pages' => 1, 'page' => 1, 'results' => []]
            : $log->view($channel, $query, $page, self::PAGE_SIZE, $filename);

        return Result::view('sections/system-logs.latte', [
            'channels' => $channels,
            'channel' => $channel,
            'files' => $files,
            'filename' => $filename,
            'q' => $query,
            'logResult' => $result,
        ]);
    }
}
