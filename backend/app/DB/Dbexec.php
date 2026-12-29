<?php
declare(strict_types=1);
//JH TT
namespace JH\DB;

use PDO;
use PDOStatement;
use PDOException;
use RuntimeException;
use InvalidArgumentException;
use JH\Log;

class Dbexec
{
    private const MAX_CACHED_STATEMENTS = 64;
    private const MAX_CACHEABLE_SQL_BYTES = 4096;

    /** @var \WeakMap<PDO, array<string, PDOStatement>>|null */
    private static ?\WeakMap $stmtCache = null;

    private ?PDO $db = null;
    private ?PDOStatement $stmt = null;
    private bool $status = false;
    private ?Log $log = null;

    /**
     * @param bool $throwOnError false = legacy behavior (log and return false),
     *                           true  = log and throw RuntimeException
     */
    public function __construct(
        private bool $throwOnError = false,
        ?PDO $db = null,
        ?Log $log = null
    )
    {
        $this->db  = $db;
        $this->log = $log;
    }

    public static function clearStatementCache(?PDO $pdo = null): void
    {
        if (self::$stmtCache === null) {
            return;
        }
        if ($pdo !== null) {
            unset(self::$stmtCache[$pdo]);
            return;
        }
        self::$stmtCache = new \WeakMap();
    }

    private static function prepareStatement(PDO $pdo, string $query, bool $cacheable): PDOStatement
    {
        if (!$cacheable || \strlen($query) > self::MAX_CACHEABLE_SQL_BYTES) {
            return $pdo->prepare($query);
        }

        self::$stmtCache ??= new \WeakMap();
        $pool = self::$stmtCache[$pdo] ?? [];
        if (isset($pool[$query])) {
            $stmt = $pool[$query];
            unset($pool[$query]);
            $pool[$query] = $stmt;
            self::$stmtCache[$pdo] = $pool;
            return $stmt;
        }

        $stmt = $pdo->prepare($query);
        if (!$stmt instanceof PDOStatement) {
            throw new RuntimeException('Failed to prepare statement');
        }
        if (\count($pool) >= self::MAX_CACHED_STATEMENTS) {
            array_shift($pool);
        }
        $pool[$query] = $stmt;
        self::$stmtCache[$pdo] = $pool;
        return $stmt;
    }

    private static function evictStatement(PDO $pdo, string $query): void
    {
        if (self::$stmtCache === null || !isset(self::$stmtCache[$pdo])) {
            return;
        }
        $pool = self::$stmtCache[$pdo];
        unset($pool[$query]);
        self::$stmtCache[$pdo] = $pool;
    }

    private function pdo(): PDO
    {
        return $this->db ??= Dbconn::getConnection();
    }

    private function log(): Log
    {
        return $this->log ??= Log::shared();
    }

    private function execute(string $query, ?array $bind = null, bool $retried = false, bool $cacheable = false): void
    {
        $this->status = false;
        $this->stmt = null;

        try {
            // Always prepare: also works when $bind is empty or contains no placeholders
            $pdo = $this->pdo();
            $this->stmt = self::prepareStatement($pdo, $query, $cacheable);
            $this->stmt->execute($bind ?? []);
            $this->status = true;
        } catch (PDOException $e) {
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($cacheable && $this->db !== null) {
                self::evictStatement($this->db, $query);
            }
            if (!$retried && $cacheable && $driverCode === 1615) {
                $this->execute($query, $bind, true, true);
                return;
            }
            // Reconnect once if MySQL closed an idle worker connection (2006 / 2013) outside a transaction
            if (!$retried && \in_array($driverCode, [2006, 2013], true) && ($this->db === null || !$this->db->inTransaction())) {
                if ($this->db !== null) {
                    self::clearStatementCache($this->db);
                }
                $this->db = Dbconn::reconnect();
                $this->execute($query, $bind, true, $cacheable);
                return;
            }
            $this->stmt = null;
            // Bound values are intentionally NOT logged (passwords, tokens, PII)
            $this->log()->error('database', 'Failed to execute query', [
                'sql'   => $query,
                'error' => $e->getMessage(),
                'code'  => $e->getCode(),
            ]);
            if ($this->throwOnError) {
                throw new RuntimeException('Database query failed');
            }
        }
    }

    private function result(string $rtype, int $fetchMethod = PDO::FETCH_ASSOC): mixed
    {
        if (!$this->status || !$this->stmt) {
            return false;
        }

        if ($rtype === '') {
            return $this->stmt;
        }

        $stmt = $this->stmt;
        try {
            return match ($rtype) {
                'ID'             => $this->pdo()->lastInsertId(),
                'STATUS'         => $stmt->rowCount() > 0,
                'EXEC'           => true,
                'FETCH'          => $stmt->fetch($fetchMethod),
                'FETCH_ALL',
                'ALL'            => $stmt->fetchAll($fetchMethod),
                'COUNT'          => $stmt->fetchColumn(),
                'COL',
                'COLUMN'         => $stmt->fetchAll(PDO::FETCH_COLUMN),
                'PAIRS'          => $stmt->fetchAll(PDO::FETCH_KEY_PAIR),
                default          => throw new InvalidArgumentException("Unknown return type: {$rtype}"),
            };
        } finally {
            $stmt->closeCursor();
            $this->stmt = null;
        }
    }

    public function run(string $query, ?array $bind = null, ?string $return = null, int $fetchMethod = PDO::FETCH_ASSOC): mixed
    {
        $rtype = strtoupper((string) $return);
        $this->execute($query, $bind, false, $rtype !== '');
        return $this->result($rtype, $fetchMethod);
    }

    /**
     * Multi-row batched INSERT helper.
     *
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     */
    public function batchInsert(string $table, array $columns, array $rows, bool $ignore = false, int $chunkSize = 250): int
    {
        if ($columns === [] || $rows === []) {
            return 0;
        }
        $identPattern = '/\A[a-zA-Z_][a-zA-Z0-9_]*\z/';
        if (preg_match($identPattern, $table) !== 1) {
            throw new InvalidArgumentException("Invalid table identifier: {$table}");
        }
        foreach ($columns as $col) {
            if (preg_match($identPattern, $col) !== 1) {
                throw new InvalidArgumentException('Invalid column identifier in batchInsert');
            }
        }

        $chunkSize = max(1, $chunkSize);
        $colCount = \count($columns);
        $quotedCols = '`' . implode('`, `', $columns) . '`';
        $rowPh = '(' . implode(', ', array_fill(0, $colCount, '?')) . ')';
        $prefix = ($ignore ? 'INSERT IGNORE INTO ' : 'INSERT INTO ') . "`{$table}` ({$quotedCols}) VALUES ";

        $inserted = 0;
        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            $ph = implode(', ', array_fill(0, \count($chunk), $rowPh));
            $params = [];
            foreach ($chunk as $row) {
                if (\count($row) !== $colCount) {
                    throw new InvalidArgumentException('Row column count mismatch in batchInsert');
                }
                foreach ($row as $value) {
                    $params[] = $value;
                }
            }
            $this->execute($prefix . $ph, $params, false, false);
            if ($this->status && $this->stmt !== null) {
                $stmt = $this->stmt;
                try {
                    $inserted += $stmt->rowCount();
                } finally {
                    $stmt->closeCursor();
                    $this->stmt = null;
                }
            }
        }

        return $inserted;
    }

    public function transaction(callable $fn): mixed
    {
        $this->begin();
        try {
            $result = $fn($this);
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    public function getCount(): mixed
    {
        return $this->stmt ? $this->stmt->fetchColumn() : false;
    }

    public function fetchAll(mixed $q = null, int $fetchMethod = PDO::FETCH_ASSOC): array
    {
        $target = ($q instanceof PDOStatement) ? $q : $this->stmt;
        return $target ? $target->fetchAll($fetchMethod) : [];
    }

    public function begin(): bool
    { return $this->pdo()->beginTransaction(); }
    public function commit(): bool
    { return $this->pdo()->commit(); }
    public function rollBack(): bool
    { return $this->db !== null && $this->db->inTransaction() && $this->db->rollBack(); }
}
