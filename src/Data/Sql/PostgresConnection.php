<?php

declare(strict_types=1);

namespace TinyTickets\Data\Sql;

use PDO;
use PDOException;
use RuntimeException;

/**
 * PDO PostgreSQL connection wrapper with UTC session settings, read-only
 * enforcement, safe error messages (no credentials) and nested transaction
 * support via savepoints for offline migration/import operations.
 */
final class PostgresConnection
{
    public readonly PDO $pdo;
    private int $depth = 0;

    public function __construct(
        public readonly string $dsn,
        ?string $username = null,
        ?string $password = null,
        public readonly bool $readOnly = false,
    ) {
        if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('PostgreSQL PDO driver (pdo_pgsql) is not available in this PHP runtime.');
        }
        try {
            $this->pdo = new PDO($this->dsn, $username, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $this->pdo->exec("SET TIME ZONE 'UTC'");
            $this->pdo->exec("SET application_name = 'tiny_tickets'");
            if ($readOnly) {
                $this->pdo->exec('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
            }
        } catch (PDOException $e) {
            throw new RuntimeException('PostgreSQL connection failed: ' . self::sanitizeMessage($e->getMessage()), (int) $e->getCode());
        }
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(array $config, bool $readOnly = false): self
    {
        $storage = is_array($config['storage'] ?? null) ? $config['storage'] : [];
        $pick = static function (string $key, ?string $nestedKey = null) use ($config, $storage): string {
            $values = [
                $storage[$nestedKey ?? $key] ?? null,
                $config[$key] ?? null,
            ];
            foreach ($values as $value) {
                if (is_string($value) && trim($value) !== '') {
                    return trim($value);
                }
            }
            return '';
        };
        $dsn = $pick('postgres_dsn', 'postgres_dsn');
        if ($dsn === '') {
            $dsn = $pick('postgres_dsn', 'dsn');
        }
        $user = $pick('postgres_user', 'postgres_user');
        if ($user === '') {
            $user = $pick('postgres_user', 'user');
        }
        $password = $pick('postgres_password', 'postgres_password');
        if ($password === '') {
            $password = $pick('postgres_password', 'password');
        }
        if ($dsn === '') {
            $host = $pick('postgres_host', 'postgres_host');
            if ($host === '') {
                $host = $pick('postgres_host', 'host');
            }
            if ($host === '') {
                $host = '127.0.0.1';
            }
            $portRaw = $pick('postgres_port', 'postgres_port');
            if ($portRaw === '') {
                $portRaw = $pick('postgres_port', 'port');
            }
            $port = (int) ($portRaw !== '' ? $portRaw : 5432);
            $dbname = $pick('postgres_dbname', 'postgres_dbname');
            if ($dbname === '') {
                $dbname = $pick('postgres_dbname', 'dbname');
            }
            if ($dbname === '') {
                throw new RuntimeException('PostgreSQL connection is not configured for this tenant storage profile: set a DSN or host and database name.');
            }
            $sslmode = $pick('postgres_sslmode', 'postgres_sslmode');
            if ($sslmode === '') {
                $sslmode = $pick('postgres_sslmode', 'sslmode');
            }
            if ($sslmode === '') {
                $sslmode = 'prefer';
            }
            $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port <= 0 ? 5432 : $port, $dbname);
            if ($sslmode !== '') {
                $dsn .= ';sslmode=' . $sslmode;
            }
        } elseif (!str_starts_with($dsn, 'pgsql:')) {
            $dsn = 'pgsql:' . $dsn;
        }
        $user = is_string($user) && $user !== '' ? $user : null;
        $password = is_string($password) && $password !== '' ? $password : null;
        return new self($dsn, $user, $password, $readOnly);
    }

    public function transaction(callable $callback): mixed
    {
        if ($this->readOnly) {
            throw new RuntimeException('The data store is read-only.');
        }
        if ($this->depth > 0) {
            $savepoint = 'tt_nested_' . $this->depth;
            $this->pdo->exec('SAVEPOINT ' . $savepoint);
            $this->depth++;
            try {
                $result = $callback($this->pdo);
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                $this->depth--;
                return $result;
            } catch (\Throwable $e) {
                $this->depth--;
                try {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                } catch (\Throwable) {
                }
                throw $e;
            }
        }
        $this->pdo->beginTransaction();
        $this->depth = 1;
        try {
            $result = $callback($this->pdo);
            $this->pdo->commit();
            $this->depth = 0;
            return $result;
        } catch (\Throwable $e) {
            $this->depth = 0;
            if ($this->pdo->inTransaction()) {
                try {
                    $this->pdo->rollBack();
                } catch (\Throwable) {
                }
            }
            throw $e;
        }
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    public static function sanitizeMessage(string $message): string
    {
        $message = preg_replace('/password\s*=\s*[^\s;]+/i', 'password=***', $message) ?? $message;
        $message = preg_replace('#(pgsql|postgres(?:ql)?)://[^@\s]+@#i', '$1://***@', $message) ?? $message;
        return preg_replace('/\b(password|passwd|secret)\b\s*[:=]\s*\S+/i', '$1=***', $message) ?? $message;
    }
}
