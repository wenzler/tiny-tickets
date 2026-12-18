<?php
declare(strict_types=1);
namespace TinyTickets\Data\Sql;

use PDO;
use RuntimeException;

/** PDO SQLite connection with WAL, busy timeout and immediate transactions. */
final class SqlConnection
{
    public readonly PDO $pdo;
    private bool $inTransaction = false;

    public function __construct(public readonly string $path, public readonly bool $readOnly = false)
    {
        $isMemory = str_contains($path, ':');
        if (!$isMemory) {
            if ($readOnly) {
                if (!is_file($path)) {
                    throw new RuntimeException('SQLite database is missing: ' . $path);
                }
            } else {
                $dir = dirname($path);
                if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
                    throw new RuntimeException('Unable to create SQLite data directory: ' . $dir);
                }
            }
        }
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $this->pdo->exec('PRAGMA busy_timeout = 8000');
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        if (!$readOnly && !$isMemory) {
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->pdo->exec('PRAGMA synchronous = NORMAL');
            @chmod($path, 0660);
        } elseif ($readOnly) {
            $this->pdo->exec('PRAGMA query_only = ON');
        }
    }

    /** Run a callback inside an immediate-write SQLite transaction. */
    public function transaction(callable $callback): mixed
    {
        if ($this->readOnly) {
            throw new RuntimeException('The data store is read-only.');
        }
        if ($this->inTransaction) {
            return $callback($this->pdo);
        }
        $this->pdo->exec('BEGIN IMMEDIATE');
        $this->inTransaction = true;
        try {
            $result = $callback($this->pdo);
            $this->pdo->exec('COMMIT');
            $this->inTransaction = false;
            return $result;
        } catch (\Throwable $e) {
            if ($this->inTransaction) {
                try { $this->pdo->exec('ROLLBACK'); } catch (\Throwable) {}
                $this->inTransaction = false;
            }
            throw $e;
        }
    }
}
