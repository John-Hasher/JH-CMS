<?php
declare(strict_types=1);
namespace JH\Page;

use JH\DB\Dbexec;
use JH\Http;

class ViewCount
{
    private const array ALLOWED_TABLES = ['blog', 'torrents', 'thread', 'forum_topics'];

    /**
     * Checks per-session view marker and increments the views counter once per session.
     */
    public static function checkView(string $table, int $id): bool
    {
        if (!\in_array($table, self::ALLOWED_TABLES, true) || $id < 1) {
            return false;
        }
        $key = "pv_{$table}_{$id}";
        if (Http::getSession($key, false)) {
            return false;
        }
        $r = (new Dbexec())->run("UPDATE `{$table}` SET views = views + 1 WHERE id = ?", [$id], 'STATUS');
        if ($r) {
            Http::setSession($key, true);
        }
        return (bool) $r;
    }
}
