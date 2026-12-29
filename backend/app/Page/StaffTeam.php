<?php
declare(strict_types=1);

namespace JH\Page;

use JH\DB\Dbexec;

/**
 * Public staff listing (/staff/): staff members shown in one column per public role
 * (roles with staff_public = 'yes', ordered by staff_sort). Display only; it never changes permissions.
 * Needs database/033_staff_team.sql (created on demand by ensure()).
 */
final class StaffTeam
{
    public const NOTE_MAX = 200;
    public const DESCRIPTION_MAX = 500;

    private static bool $ready = false;

    public static function ensure(Dbexec $db): void
    {
        if (self::$ready) {
            return;
        }
        $db->run('CREATE TABLE IF NOT EXISTS `staff_members` (
            `user_id` INT UNSIGNED NOT NULL,
            `role_id` INT UNSIGNED NOT NULL,
            `sort` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `note` VARCHAR(200) NOT NULL DEFAULT \'\',
            `added_at` DATETIME DEFAULT NULL,
            PRIMARY KEY (`user_id`),
            KEY `role_sort` (`role_id`, `sort`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $db->run('CREATE TABLE IF NOT EXISTS `staff_role_info` (
            `role_id` INT UNSIGNED NOT NULL,
            `description` VARCHAR(500) NOT NULL DEFAULT \'\',
            PRIMARY KEY (`role_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        self::$ready = true;
    }

    /** @return list<array<string,mixed>> public roles (highest staff_sort first) with description and members */
    public static function columns(Dbexec $db, bool $includeEmpty = false): array
    {
        self::ensure($db);
        $roles = $db->run(
            "SELECT r.id, r.name, r.prefix, r.suffix, r.staff_sort, COALESCE(i.description, '') AS description
               FROM roles r LEFT JOIN staff_role_info i ON i.role_id = r.id
              WHERE r.staff_public = 'yes'
              ORDER BY r.staff_sort DESC, r.id",
            null,
            'ALL'
        ) ?: [];
        $members = $db->run(
            "SELECT m.user_id, m.role_id, m.sort, m.note, u.username, u.avatar, u.last_access
               FROM staff_members m JOIN users u ON u.id = m.user_id
              WHERE u.deleted = 0
              ORDER BY m.sort, u.username",
            null,
            'ALL'
        ) ?: [];

        $byRole = [];
        foreach ($members as $m) {
            $byRole[(int) $m['role_id']][] = $m;
        }
        $columns = [];
        foreach ($roles as $role) {
            $role['members'] = $byRole[(int) $role['id']] ?? [];
            if ($includeEmpty || $role['members'] !== [] || $role['description'] !== '') {
                $columns[] = $role;
            }
        }
        return $columns;
    }
}
