<?php

declare(strict_types=1);

namespace TinyTickets\Data\Sql;

use PDO;
use PDOException;
use RuntimeException;

/**
 * PDO PostgreSQL connection wrapper with UTC session settings, read-only
 * enforcement, safe error messages (no credentials), nested transaction
 * savepoints, bounded retry on transient/serialization failures, configurable
 * transaction isolation and statement/lock/idle timeouts.
 */
final class PostgresConnection
{
    public readonly PDO $pdo;
    /** @var array<string, mixed> */
    public readonly array $options;
    private int $depth = 0;

    /** @param array<string, mixed> $options */
    public function __construct(
        public readonly string $dsn,
        ?string $username = null,
        ?string $password = null,
        public readonly bool $readOnly = false,
        array $options = [],
    ) {
        $this->options = self::normalizeOptions($options);
        if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('PostgreSQL PDO driver (pdo_pgsql) is not available in this PHP runtime.');
        }
        $pdo = null;
        $attempts = (int) $this->options['connectAttempts'];
        $backoffMs = (int) $this->options['connectBackoffMs'];
        $lastError = null;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $pdo = new PDO($this->dsn, $username, $password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
                break;
            } catch (PDOException $e) {
                $lastError = $e;
                if ($attempt >= $attempts || !self::isTransientError($e)) {
                    throw new RuntimeException('PostgreSQL connection failed: ' . self::sanitizeMessage($e->getMessage()), (int) $e->getCode());
                }
                usleep(max(0, $backoffMs * (2 ** ($attempt - 1))) * 1000);
            }
        }
        if (!$pdo instanceof PDO) {
            throw new RuntimeException('PostgreSQL connection failed: ' . self::sanitizeMessage($lastError?->getMessage() ?? 'unknown error'));
        }
        $this->pdo = $pdo;
        try {
            $this->pdo->exec("SET TIME ZONE 'UTC'");
            $appName = str_replace(["'", '\\'], '', (string) $this->options['applicationName']);
            if ($appName !== '') {
                $this->pdo->exec("SET application_name = '" . $appName . "'");
            }
            if ((int) $this->options['statementTimeoutMs'] > 0) {
                $this->pdo->exec('SET statement_timeout = ' . (int) $this->options['statementTimeoutMs']);
            }
            if ((int) $this->options['lockTimeoutMs'] > 0) {
                $this->pdo->exec('SET lock_timeout = ' . (int) $this->options['lockTimeoutMs']);
            }
            if ((int) $this->options['idleInTransactionTimeoutMs'] > 0) {
                $this->pdo->exec('SET idle_in_transaction_session_timeout = ' . (int) $this->options['idleInTransactionTimeoutMs']);
            }
            if ($readOnly) {
                $this->pdo->exec('SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY');
            }
        } catch (PDOException $e) {
            throw new RuntimeException('PostgreSQL session configuration failed: ' . self::sanitizeMessage($e->getMessage()), (int) $e->getCode());
        }
    }

    public function autoMigrate(): bool
    {
        return (bool) $this->options['autoMigrate'];
    }

    /** @return array<string, mixed> */
    private static function normalizeOptions(array $options): array
    {
        $isolation = strtoupper(str_replace('-', '_', trim((string) ($options['isolationLevel'] ?? $options['isolation_level'] ?? 'read_committed'))));
        if (!in_array($isolation, ['READ COMMITTED', 'REPEATABLE READ', 'SERIALIZABLE'], true)) {
            $isolation = 'READ COMMITTED';
        }
        $bool = static fn (mixed $value, bool $default): bool => is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
        return [
            'isolationLevel' => $isolation,
            'retryAttempts' => max(1, min(10, (int) ($options['retryAttempts'] ?? $options['retry_attempts'] ?? 3))),
            'retryBackoffMs' => max(0, min(10000, (int) ($options['retryBackoffMs'] ?? $options['retry_backoff_ms'] ?? 100))),
            'connectAttempts' => max(1, min(10, (int) ($options['connectAttempts'] ?? $options['connect_attempts'] ?? 3))),
            'connectBackoffMs' => max(0, min(10000, (int) ($options['connectBackoffMs'] ?? $options['connect_backoff_ms'] ?? 200))),
            'statementTimeoutMs' => max(0, min(600000, (int) ($options['statementTimeoutMs'] ?? $options['statement_timeout_ms'] ?? 30000))),
            'lockTimeoutMs' => max(0, min(600000, (int) ($options['lockTimeoutMs'] ?? $options['lock_timeout_ms'] ?? 10000))),
            'idleInTransactionTimeoutMs' => max(0, min(600000, (int) ($options['idleInTransactionTimeoutMs'] ?? $options['idle_in_transaction_timeout_ms'] ?? 60000))),
            'applicationName' => trim((string) ($options['applicationName'] ?? $options['application_name'] ?? 'tiny_tickets')) ?: 'tiny_tickets',
            'autoMigrate' => $bool($options['autoMigrate'] ?? $options['auto_migrate'] ?? true, true),
        ];
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(array $config, bool $readOnly = false, array $options = []): self
    {
        $storage = is_array($config['storage'] ?? null) ? $config['storage'] : [];
        $merged = array_merge($storage, $config);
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
        foreach (['isolation_level', 'retry_attempts', 'retry_backoff_ms', 'connect_attempts', 'connect_backoff_ms', 'statement_timeout_ms', 'lock_timeout_ms', 'idle_in_transaction_timeout_ms', 'auto_migrate'] as $key) {
            if (array_key_exists($key, $merged) && !array_key_exists($key, $options)) {
                $options[$key] = $merged[$key];
            }
        }
        $user = is_string($user) && $user !== '' ? $user : null;
        $password = is_string($password) && $password !== '' ? $password : null;
        return new self($dsn, $user, $password, $readOnly, $options);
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
        $isolation = (string) $this->options['isolationLevel'];
        $attempts = (int) $this->options['retryAttempts'];
        $backoff = (int) $this->options['retryBackoffMs'];
        return self::retryTransient(function () use ($callback, $isolation): mixed {
            $this->pdo->beginTransaction();
            $this->depth = 1;
            try {
                if ($isolation !== 'READ COMMITTED') {
                    $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL ' . $isolation);
                }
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
        }, $attempts, $backoff);
    }

    /**
     * Retry a callback on PostgreSQL serialization/deadlock/transient
     * connection failures with bounded exponential backoff.
     */
    public static function retryTransient(callable $callback, int $attempts = 3, int $backoffMs = 100, ?callable $sleep = null): mixed
    {
        $attempts = max(1, min(10, $attempts));
        $backoffMs = max(0, min(10000, $backoffMs));
        $last = null;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return $callback($attempt);
            } catch (\Throwable $e) {
                $last = $e;
                if ($attempt >= $attempts || !self::isTransientError($e)) {
                    throw $e;
                }
                $delay = $backoffMs * (2 ** ($attempt - 1));
                if ($sleep !== null) {
                    $sleep($delay);
                } elseif ($delay > 0) {
                    usleep($delay * 1000);
                }
            }
        }
        throw $last ?? new RuntimeException('Transient operation failed.');
    }

    public static function isTransientError(\Throwable $e): bool
    {
        $codes = [];
        if ($e instanceof PDOException) {
            $info = $e->errorInfo ?? null;
            if (is_array($info) && isset($info[0])) {
                $codes[] = (string) $info[0];
            }
        }
        $codes[] = (string) $e->getCode();
        foreach ($codes as $code) {
            if (in_array($code, ['40001', '40P01', '57P01', '57P02', '57P03', '08000', '08001', '08003', '08004', '08006', '08007'], true)) {
                return true;
            }
        }
        $message = strtolower($e->getMessage());
        foreach (['deadlock detected', 'could not serialize access', 'connection is not available', 'server closed the connection', 'connection reset by peer', 'terminating connection due to administrator command'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }
        return false;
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
