<?php
declare(strict_types=1);

namespace JH\DB;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Lightweight SQL migration runner backed by the `schema_migrations` table.
 */
final class Migrator
{
    public function __construct(
        private PDO $pdo,
        private string $migrationsDir
    ) {
    }

    public function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS `schema_migrations` (
                `version` VARCHAR(191) NOT NULL,
                `checksum` CHAR(64) NOT NULL,
                `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`version`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    /**
     * @return list<string>
     */
    public function discover(): array
    {
        if (!is_dir($this->migrationsDir)) {
            return [];
        }

        $entries = scandir($this->migrationsDir);
        if ($entries === false) {
            return [];
        }

        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) !== 'sql') {
                continue;
            }
            $full = $this->migrationsDir . DIRECTORY_SEPARATOR . $entry;
            if (is_file($full)) {
                $files[] = $entry;
            }
        }

        sort($files, SORT_NATURAL | SORT_FLAG_CASE);
        return $files;
    }

    /**
     * @return array<string, string>
     */
    public function applied(): array
    {
        $this->ensureTable();
        $stmt = $this->pdo->query('SELECT `version`, `checksum` FROM `schema_migrations`');
        if ($stmt === false) {
            return [];
        }

        $map = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (isset($row['version'], $row['checksum'])) {
                $map[(string) $row['version']] = (string) $row['checksum'];
            }
        }

        return $map;
    }

    public static function migrationNumber(string $filename): ?int
    {
        if (preg_match('/^(\d+)/', $filename, $matches) === 1) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function pending(?string $fromPrefix = null): array
    {
        $applied = $this->applied();
        $minNum = ($fromPrefix !== null && $fromPrefix !== '') ? (int) $fromPrefix : null;

        $pending = [];
        foreach ($this->discover() as $file) {
            if (isset($applied[$file])) {
                continue;
            }
            if ($minNum !== null) {
                $num = self::migrationNumber($file);
                if ($num !== null && $num < $minNum) {
                    continue;
                }
            }
            $pending[] = $file;
        }

        return $pending;
    }

    /**
     * Mark migrations numbered <= $throughPrefix as applied without executing them.
     *
     * @return list<string>
     */
    public function baselineThrough(string $throughPrefix, bool $dryRun = false): array
    {
        $this->ensureTable();
        $applied = $this->applied();
        $maxNum = (int) $throughPrefix;
        $recorded = [];

        foreach ($this->discover() as $file) {
            if (isset($applied[$file])) {
                continue;
            }
            $num = self::migrationNumber($file);
            if ($num === null || $num > $maxNum) {
                continue;
            }
            if (!$dryRun) {
                $path = $this->migrationsDir . DIRECTORY_SEPARATOR . $file;
                $checksum = hash_file('sha256', $path);
                $this->recordVersion($file, $checksum !== false ? $checksum : '');
            }
            $recorded[] = $file;
        }

        return $recorded;
    }

    public function recordAllApplied(): int
    {
        $this->ensureTable();
        $applied = $this->applied();
        $count = 0;

        foreach ($this->discover() as $file) {
            if (isset($applied[$file])) {
                continue;
            }
            $path = $this->migrationsDir . DIRECTORY_SEPARATOR . $file;
            $checksum = hash_file('sha256', $path);
            $this->recordVersion($file, $checksum !== false ? $checksum : '');
            $count++;
        }

        return $count;
    }

    /**
     * Split a MySQL/MariaDB SQL script into individual statements while respecting
     * quotes, escapes, line comments, and block comments (preserving conditional comments).
     *
     * @return list<string>
     */
    public static function splitStatements(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $len = strlen($sql);
        $i = 0;
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $inConditionalComment = false;

        while ($i < $len) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                    $buffer .= $ch;
                }
                $i++;
                continue;
            }

            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    if ($inConditionalComment) {
                        $buffer .= '*/';
                        $inConditionalComment = false;
                    }
                    $i += 2;
                    continue;
                }
                if ($inConditionalComment) {
                    $buffer .= $ch;
                }
                $i++;
                continue;
            }

            if ($inSingle) {
                $buffer .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $buffer .= $next;
                    $i += 2;
                    continue;
                }
                if ($ch === "'") {
                    if ($next === "'") {
                        $buffer .= $next;
                        $i += 2;
                        continue;
                    }
                    $inSingle = false;
                }
                $i++;
                continue;
            }

            if ($inDouble) {
                $buffer .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $buffer .= $next;
                    $i += 2;
                    continue;
                }
                if ($ch === '"') {
                    if ($next === '"') {
                        $buffer .= $next;
                        $i += 2;
                        continue;
                    }
                    $inDouble = false;
                }
                $i++;
                continue;
            }

            if ($inBacktick) {
                $buffer .= $ch;
                if ($ch === '`') {
                    if ($next === '`') {
                        $buffer .= $next;
                        $i += 2;
                        continue;
                    }
                    $inBacktick = false;
                }
                $i++;
                continue;
            }

            // Line comments: "--" followed by whitespace/EOF, or "#"
            if ($ch === '#') {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($ch === '-' && $next === '-') {
                $after = ($i + 2 < $len) ? $sql[$i + 2] : '';
                if ($after === '' || $after === ' ' || $after === "\t" || $after === "\r" || $after === "\n") {
                    $inLineComment = true;
                    $i += 2;
                    continue;
                }
            }

            // Block comments: /* ... */ (keep MySQL conditional comments /*! ... */)
            if ($ch === '/' && $next === '*') {
                $after = ($i + 2 < $len) ? $sql[$i + 2] : '';
                $inBlockComment = true;
                if ($after === '!') {
                    $inConditionalComment = true;
                    $buffer .= '/*';
                }
                $i += 2;
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                $buffer .= $ch;
                $i++;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $buffer .= $ch;
                $i++;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                $buffer .= $ch;
                $i++;
                continue;
            }

            if ($ch === ';') {
                $trimmed = trim($buffer);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $buffer = '';
                $i++;
                continue;
            }

            $buffer .= $ch;
            $i++;
        }

        $trimmed = trim($buffer);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }

    public static function isIgnorableIdempotentError(PDOException $e): bool
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        return in_array($driverCode, [1050, 1060, 1061, 1091], true);
    }

    /**
     * @return array{version: string, statements: int, skipped_idempotent: int, dry_run: bool}
     */
    public function apply(string $filename, bool $dryRun = false): array
    {
        $path = $this->migrationsDir . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($path)) {
            throw new RuntimeException("Migration file not found: {$filename}");
        }

        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new RuntimeException("Could not read migration file: {$filename}");
        }

        $checksum = hash('sha256', $sql);
        $statements = self::splitStatements($sql);

        if ($dryRun) {
            return [
                'version' => $filename,
                'statements' => count($statements),
                'skipped_idempotent' => 0,
                'dry_run' => true,
            ];
        }

        $this->ensureTable();

        $originalSqlMode = null;
        $modeStmt = $this->pdo->query('SELECT @@SESSION.sql_mode');
        if ($modeStmt !== false) {
            $val = $modeStmt->fetchColumn();
            if (is_string($val)) {
                $originalSqlMode = $val;
            }
        }

        $skippedIdempotent = 0;

        try {
            if ($originalSqlMode !== null && $originalSqlMode !== '') {
                $modes = array_filter(
                    array_map('trim', explode(',', $originalSqlMode)),
                    static fn(string $m): bool => $m !== '' && !in_array(strtoupper($m), ['NO_ZERO_DATE', 'NO_ZERO_IN_DATE'], true)
                );
                $relaxed = implode(',', $modes);
                if ($relaxed !== $originalSqlMode) {
                    $this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote($relaxed));
                }
            }

            foreach ($statements as $index => $stmt) {
                try {
                    $this->pdo->exec($stmt);
                } catch (PDOException $e) {
                    if (self::isIgnorableIdempotentError($e)) {
                        $skippedIdempotent++;
                        continue;
                    }
                    $stmtNum = $index + 1;
                    throw new RuntimeException(
                        "Migration {$filename} failed on statement #{$stmtNum}: " . $e->getMessage(),
                        0,
                        $e
                    );
                }
            }
        } finally {
            if ($originalSqlMode !== null) {
                try {
                    $this->pdo->exec('SET SESSION sql_mode = ' . $this->pdo->quote($originalSqlMode));
                } catch (PDOException) {
                    // Best-effort restore
                }
            }
        }

        $this->recordVersion($filename, $checksum);

        return [
            'version' => $filename,
            'statements' => count($statements),
            'skipped_idempotent' => $skippedIdempotent,
            'dry_run' => false,
        ];
    }

    private function recordVersion(string $version, string $checksum): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO `schema_migrations` (`version`, `checksum`, `applied_at`)
             VALUES (?, ?, UTC_TIMESTAMP())'
        );
        $stmt->execute([$version, $checksum]);
    }
}
