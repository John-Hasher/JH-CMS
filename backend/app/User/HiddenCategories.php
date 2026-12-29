<?php
declare(strict_types=1);

namespace JH\User;

use JH\DB\Dbexec;
use JH\Init\Init;
use JH\Torrent\Category;

/**
 * Per-user hidden category preferences for browse and search filtering.
 */
final class HiddenCategories
{
    private const int CACHE_TTL = 3600;

    /**
     * Raw category IDs selected by the user (can include parent IDs or subcategory IDs).
     *
     * @return int[]
     */
    public static function getRawIds(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $cache = Init::cache();
        $key = "user_hidden_cats_{$userId}";
        $cached = $cache->get($key);
        if (is_array($cached)) {
            return array_values(array_map('intval', $cached));
        }

        try {
            $rows = (new Dbexec())->run(
                'SELECT category_id FROM user_hidden_categories WHERE user_id = ? ORDER BY category_id ASC',
                [$userId],
                'ALL'
            ) ?: [];
            $ids = array_values(array_unique(array_filter(
                array_map(static fn(array $r): int => (int) ($r['category_id'] ?? 0), $rows),
                static fn(int $id): bool => $id > 0
            )));
            $cache->set($key, $ids, self::CACHE_TTL);
            return $ids;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Expands parent category IDs into all leaf subcategory IDs for Manticore Search::setUserPreferences().
     *
     * @return int[]
     */
    public static function getExpandedLeafIds(int $userId): array
    {
        $raw = self::getRawIds($userId);
        if ($raw === []) {
            return [];
        }

        $cat = new Category();
        $expanded = [];
        foreach ($raw as $cid) {
            $row = $cat->cat($cid);
            if (!is_array($row)) {
                continue;
            }
            if ((int) ($row['parent_id'] ?? 0) === 0) {
                $subs = $cat->subCats($cid);
                if ($subs !== []) {
                    foreach ($subs as $sub) {
                        $sid = (int) ($sub['id'] ?? 0);
                        if ($sid > 0) {
                            $expanded[$sid] = true;
                        }
                    }
                } else {
                    $expanded[$cid] = true;
                }
            } else {
                $expanded[$cid] = true;
            }
        }
        return array_keys($expanded);
    }

    /**
     * Persist user's hidden category selections inside a transaction.
     *
     * @param array<int|string> $categoryIds
     */
    public static function save(int $userId, array $categoryIds): void
    {
        if ($userId <= 0) {
            return;
        }

        $cat = new Category();
        $valid = [];
        foreach ($categoryIds as $rawId) {
            $cid = (int) $rawId;
            if ($cid > 0 && is_array($cat->cat($cid))) {
                $valid[$cid] = true;
            }
        }
        $cleanIds = array_keys($valid);
        sort($cleanIds);

        $db = new Dbexec(true);
        if (!$db->begin()) {
            throw new \RuntimeException('Could not start hidden categories transaction');
        }
        try {
            $db->run('DELETE FROM user_hidden_categories WHERE user_id = ?', [$userId], 'EXEC');
            if ($cleanIds !== []) {
                $placeholders = implode(', ', array_fill(0, \count($cleanIds), '(?, ?, NOW())'));
                $params = [];
                foreach ($cleanIds as $cid) {
                    $params[] = $userId;
                    $params[] = $cid;
                }
                $db->run(
                    "INSERT INTO user_hidden_categories (user_id, category_id, created_at) VALUES {$placeholders}",
                    $params,
                    'EXEC'
                );
            }
            if (!$db->commit()) {
                throw new \RuntimeException('Could not commit hidden categories');
            }
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        Init::cache()->set("user_hidden_cats_{$userId}", $cleanIds, self::CACHE_TTL);
    }
}
