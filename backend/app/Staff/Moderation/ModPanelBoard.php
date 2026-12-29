<?php
declare(strict_types=1);

namespace JH\Staff\Moderation;

use DateTimeImmutable;
use InvalidArgumentException;
use JH\DB\Dbexec;
use JH\Log;
use JH\Page\ViewFormat;

/**
 * Manages alerts and editable context guidelines displayed on /modpanel/.
 * Controlled by users holding the `mod.panel.control` permission.
 */
final class ModPanelBoard
{
    public const array LEVELS = ['info', 'warning', 'danger', 'success'];
    private const string DEFAULT_CONTEXT_TITLE = 'Moderation Guidelines & Context';

    private static bool $schemaChecked = false;
    private Dbexec $db;

    public function __construct(?Dbexec $db = null)
    {
        $this->db = $db ?? new Dbexec(throwOnError: true);
    }

    public static function normalizeLevel(string $level): string
    {
        $clean = strtolower(trim($level));
        return \in_array($clean, self::LEVELS, true) ? $clean : 'info';
    }

    public static function parseExpiresAt(?string $raw): ?string
    {
        $value = trim((string) ($raw ?? ''));
        if ($value === '') {
            return null;
        }
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $dt = DateTimeImmutable::createFromFormat('!' . $format, $value);
            if ($dt instanceof DateTimeImmutable && $dt->format($format) === $value) {
                return $dt->format('Y-m-d H:i:s');
            }
        }
        throw new InvalidArgumentException('Invalid expiration date/time.');
    }

    public function ensureSchema(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        $this->db->run(
            "CREATE TABLE IF NOT EXISTS `modpanel_alerts` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `title` VARCHAR(160) NOT NULL DEFAULT '',
                `message` TEXT NOT NULL,
                `level` ENUM('info','warning','danger','success') NOT NULL DEFAULT 'info',
                `pinned` TINYINT(1) NOT NULL DEFAULT 0,
                `active` TINYINT(1) NOT NULL DEFAULT 1,
                `expires_at` DATETIME NULL DEFAULT NULL,
                `created_by` INT UNSIGNED NOT NULL DEFAULT 0,
                `updated_by` INT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY `idx_modpanel_alerts_active` (`active`, `pinned`, `expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $this->db->run(
            "CREATE TABLE IF NOT EXISTS `modpanel_context` (
                `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                `title` VARCHAR(160) NOT NULL DEFAULT 'Moderation Guidelines & Context',
                `body` MEDIUMTEXT NOT NULL,
                `updated_by` INT UNSIGNED NOT NULL DEFAULT 0,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        self::$schemaChecked = true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function activeAlerts(bool $pinnedOnly = false): array
    {
        $this->ensureSchema();
        $pinSql = $pinnedOnly ? ' AND a.pinned = 1' : '';
        $rows = $this->db->run(
            "SELECT a.id, a.title, a.message, a.level, a.pinned, a.active, a.expires_at,
                    a.created_by, a.updated_by, a.created_at, a.updated_at,
                    u.username AS updated_by_name
               FROM modpanel_alerts a
               LEFT JOIN users u ON u.id = a.updated_by
              WHERE a.active = 1
                AND (a.expires_at IS NULL OR a.expires_at > NOW()){$pinSql}
              ORDER BY a.pinned DESC, a.id DESC",
            [],
            'ALL'
        ) ?: [];

        return array_map(fn(array $row): array => $this->decorateAlert($row), $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allAlerts(): array
    {
        $this->ensureSchema();
        $rows = $this->db->run(
            'SELECT a.id, a.title, a.message, a.level, a.pinned, a.active, a.expires_at,
                    a.created_by, a.updated_by, a.created_at, a.updated_at,
                    u.username AS updated_by_name
               FROM modpanel_alerts a
               LEFT JOIN users u ON u.id = a.updated_by
              ORDER BY a.active DESC, a.pinned DESC, a.id DESC',
            [],
            'ALL'
        ) ?: [];

        return array_map(fn(array $row): array => $this->decorateAlert($row), $rows);
    }

    public function saveAlert(int $actorId, array $input, ?int $id = null): int
    {
        $this->ensureSchema();
        $title = trim(is_string($input['title'] ?? null) ? $input['title'] : '');
        $title = mb_substr($title, 0, 160);
        $message = trim(is_string($input['message'] ?? null) ? $input['message'] : '');
        $len = mb_strlen($message, 'UTF-8');
        if ($len < 2 || $len > 5000) {
            throw new InvalidArgumentException('Alert message must be between 2 and 5,000 characters.');
        }

        $level = self::normalizeLevel(is_string($input['level'] ?? null) ? $input['level'] : 'info');
        $pinned = !empty($input['pinned']) ? 1 : 0;
        $active = !empty($input['active']) ? 1 : 0;
        $expiresAt = self::parseExpiresAt(is_string($input['expires_at'] ?? null) ? $input['expires_at'] : null);

        if ($id === null) {
            $newId = (int) $this->db->run(
                'INSERT INTO modpanel_alerts (title, message, level, pinned, active, expires_at, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$title, $message, $level, $pinned, $active, $expiresAt, $actorId, $actorId],
                'ID'
            );
            (new Log())->info('moderation', 'Moderation panel alert created', [
                'alert_id' => $newId,
                'actor_id' => $actorId,
                'level'    => $level,
                'pinned'   => $pinned,
            ]);
            return $newId;
        }

        if ($id < 1) {
            throw new InvalidArgumentException('Invalid alert ID.');
        }
        $exists = $this->db->run('SELECT id FROM modpanel_alerts WHERE id = ? LIMIT 1', [$id], 'FETCH');
        if (!\is_array($exists)) {
            throw new InvalidArgumentException('Alert not found.');
        }

        $this->db->run(
            'UPDATE modpanel_alerts
                SET title = ?, message = ?, level = ?, pinned = ?, active = ?, expires_at = ?, updated_by = ?, updated_at = NOW()
              WHERE id = ?',
            [$title, $message, $level, $pinned, $active, $expiresAt, $actorId, $id]
        );
        (new Log())->info('moderation', 'Moderation panel alert updated', [
            'alert_id' => $id,
            'actor_id' => $actorId,
            'level'    => $level,
            'pinned'   => $pinned,
            'active'   => $active,
        ]);
        return $id;
    }

    public function toggleAlert(int $actorId, int $id): bool
    {
        $this->ensureSchema();
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid alert ID.');
        }
        $exists = $this->db->run('SELECT id FROM modpanel_alerts WHERE id = ? LIMIT 1', [$id], 'FETCH');
        if (!\is_array($exists)) {
            throw new InvalidArgumentException('Alert not found.');
        }
        $this->db->run(
            'UPDATE modpanel_alerts SET active = IF(active = 1, 0, 1), updated_by = ?, updated_at = NOW() WHERE id = ?',
            [$actorId, $id]
        );
        (new Log())->info('moderation', 'Moderation panel alert toggled', ['alert_id' => $id, 'actor_id' => $actorId]);
        return true;
    }

    public function deleteAlert(int $actorId, int $id): bool
    {
        $this->ensureSchema();
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid alert ID.');
        }
        $deleted = $this->db->run('DELETE FROM modpanel_alerts WHERE id = ?', [$id], 'STATUS');
        if (!$deleted) {
            throw new InvalidArgumentException('Alert not found.');
        }
        (new Log())->info('moderation', 'Moderation panel alert deleted', ['alert_id' => $id, 'actor_id' => $actorId]);
        return true;
    }

    /**
     * @return array{title: string, body: string, html: string, updated_by: int, updated_by_name: string, updated_at: ?string}
     */
    public function getContext(): array
    {
        $this->ensureSchema();
        $row = $this->db->run(
            'SELECT c.title, c.body, c.updated_by, c.updated_at, u.username AS updated_by_name
               FROM modpanel_context c
               LEFT JOIN users u ON u.id = c.updated_by
              WHERE c.id = 1
              LIMIT 1',
            [],
            'FETCH'
        );

        if (!\is_array($row)) {
            return [
                'title'           => self::DEFAULT_CONTEXT_TITLE,
                'body'            => '',
                'html'            => '',
                'updated_by'      => 0,
                'updated_by_name' => '',
                'updated_at'      => null,
            ];
        }

        $body = trim((string) ($row['body'] ?? ''));
        return [
            'title'           => trim((string) ($row['title'] ?? '')) ?: self::DEFAULT_CONTEXT_TITLE,
            'body'            => $body,
            'html'            => $body !== '' ? ViewFormat::formatContent($body) : '',
            'updated_by'      => (int) ($row['updated_by'] ?? 0),
            'updated_by_name' => (string) ($row['updated_by_name'] ?? ''),
            'updated_at'      => $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        ];
    }

    public function saveContext(int $actorId, string $title, string $body): void
    {
        $this->ensureSchema();
        $cleanTitle = trim($title);
        $cleanTitle = $cleanTitle !== '' ? mb_substr($cleanTitle, 0, 160) : self::DEFAULT_CONTEXT_TITLE;
        $cleanBody = trim($body);
        if (mb_strlen($cleanBody, 'UTF-8') > 65535) {
            throw new InvalidArgumentException('Context body cannot exceed 65,535 characters.');
        }

        $this->db->run(
            'INSERT INTO modpanel_context (id, title, body, updated_by, updated_at)
             VALUES (1, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body), updated_by = VALUES(updated_by), updated_at = NOW()',
            [$cleanTitle, $cleanBody, $actorId]
        );
        (new Log())->info('moderation', 'Moderation panel context updated', ['actor_id' => $actorId]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decorateAlert(array $row): array
    {
        $expiresAt = $row['expires_at'] !== null && $row['expires_at'] !== '' ? (string) $row['expires_at'] : null;
        $expiresTs = $expiresAt !== null ? strtotime($expiresAt) : false;
        $row['level'] = self::normalizeLevel((string) ($row['level'] ?? 'info'));
        $row['pinned'] = (int) ($row['pinned'] ?? 0) === 1;
        $row['active'] = (int) ($row['active'] ?? 0) === 1;
        $row['html'] = ViewFormat::formatContent((string) ($row['message'] ?? ''));
        $row['is_expired'] = $expiresTs !== false && $expiresTs <= time();
        $row['expires_input'] = $expiresTs !== false ? date('Y-m-d\TH:i', $expiresTs) : '';
        return $row;
    }
}
