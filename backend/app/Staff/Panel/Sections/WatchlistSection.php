<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Init\Init;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use JH\User\AccountControl;

/** Users on the watch list and the log of everything they do. Users are added from their profile (staff tab). */
final class WatchlistSection extends Section
{
    private const int LOG_LIMIT = 200;

    public function key(): string
    {
        return 'watchlist';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('watchlist.title', [], 'staff');
    }

    public function permission(): string
    {
        return 'staff.watchlist.manage';
    }

    public function group(): string
    {
        return \JH\Language::service()->trans('group.community', [], 'staff');
    }

    public function description(): string
    {
        return \JH\Language::service()->trans('watchlist.description', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-eye-fill';
    }

    public function order(): int
    {
        return 60;
    }

    public function permissions(): array
    {
        return [$this->permission() => \JH\Language::service()->trans('watchlist.permission', [], 'staff')];
    }

    public function summary(Context $ctx): ?string
    {
        try {
            return (int) $ctx->db->run('SELECT COUNT(*) FROM user_watch', null, 'COUNT') . ' watched';
        } catch (\Throwable) {
            return null;
        }
    }

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list' => $this->dashboard($ctx),
            'log' => $this->log($ctx),
            'remove' => $ctx->isPost() ? $this->remove($ctx) : Result::notFound(),
            'clear' => $ctx->isPost() ? $this->clear($ctx) : Result::notFound(),
            default => Result::notFound(),
        };
    }

    private function dashboard(Context $ctx): Result
    {
        $rows = $ctx->db->run(
            'SELECT w.user_id, w.reason, w.created_at, u.username, u.deleted, u.banned, a.username AS added_by_name,
                    (SELECT COUNT(*) FROM user_watch_log l WHERE l.user_id = w.user_id) AS actions,
                    (SELECT MAX(l.created_at) FROM user_watch_log l WHERE l.user_id = w.user_id) AS last_action
               FROM user_watch w
               LEFT JOIN users u ON u.id = w.user_id
               LEFT JOIN users a ON a.id = w.added_by
              ORDER BY w.created_at DESC',
            null,
            'ALL'
        );
        return Result::view('sections/watchlist.latte', ['watched' => \is_array($rows) ? $rows : []]);
    }

    private function log(Context $ctx): Result
    {
        $id = (int) ($ctx->id ?? 0);
        $user = $ctx->db->run('SELECT w.user_id, u.username FROM user_watch w LEFT JOIN users u ON u.id = w.user_id WHERE w.user_id = ?', [$id], 'FETCH');
        if (!\is_array($user)) {
            return Result::notFound();
        }
        return Result::view('sections/watchlist_log.latte', [
            'watchedUser' => $user,
            'entries' => (new AccountControl($ctx->db))->recentActivity($id, self::LOG_LIMIT),
            'limit' => self::LOG_LIMIT,
        ]);
    }

    private function remove(Context $ctx): Result
    {
        $id = (int) ($ctx->id ?? 0);
        (new AccountControl($ctx->db))->unwatch($id);
        Audit::log($ctx, 'watchlist.remove', $this->key(), ['user' => $id]);
        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('watchlist.removed', [], 'staff'));
    }

    private function clear(Context $ctx): Result
    {
        $id = (int) ($ctx->id ?? 0);
        $ctx->db->run('DELETE FROM user_watch_log WHERE user_id = ?', [$id]);
        Audit::log($ctx, 'watchlist.clear', $this->key(), ['user' => $id]);
        return Result::redirect($ctx->baseUrl . 'log/' . $id . '/', \JH\Language::service()->trans('watchlist.cleared', [], 'staff'));
    }
}
