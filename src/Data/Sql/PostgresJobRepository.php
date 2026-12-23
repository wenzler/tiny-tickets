<?php

declare(strict_types=1);

namespace TinyTickets\Data\Sql;

use PDO;
use PDOException;
use TinyTickets\Contracts\JobRepositoryInterface;
use TinyTickets\Dto\JobDTO;
use TinyTickets\Support\Dates;

/**
 * PostgreSQL durable job repository for the jobs table defined in
 * config/sql/postgres_jobs.sql. Uses SELECT ... FOR UPDATE SKIP LOCKED inside
 * a transaction so concurrent workers claim disjoint rows without polling
 * locks or double-leasing a job. Wire this repository when the PostgreSQL
 * storage adapter (#18) is selected as the application store.
 */
final class PostgresJobRepository implements JobRepositoryInterface
{
    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    /** @return string[] migration DDL matching config/sql/postgres_jobs.sql */
    public static function migrationStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS jobs (id TEXT PRIMARY KEY, tenant_id TEXT, type TEXT NOT NULL, status TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 5, available_at TEXT NOT NULL, leased_by TEXT, leased_until TEXT, idempotency_key TEXT, last_error TEXT, payload TEXT NOT NULL, result TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, finished_at TEXT)",
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_jobs_idempotency ON jobs ((COALESCE(tenant_id, '')), idempotency_key) WHERE idempotency_key IS NOT NULL",
            "CREATE INDEX IF NOT EXISTS idx_jobs_claim ON jobs (status, available_at, leased_until)",
            "CREATE INDEX IF NOT EXISTS idx_jobs_tenant_status ON jobs (tenant_id, status)",
            "CREATE INDEX IF NOT EXISTS idx_jobs_type_status ON jobs (type, status)",
        ];
    }

    public function find(string $id): ?JobDTO
    {
        $stmt = $this->pdo->prepare('SELECT * FROM jobs WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function create(JobDTO $job): array
    {
        $this->pdo->beginTransaction();
        try {
            if ($job->idempotencyKey !== null && $job->idempotencyKey !== '') {
                $stmt = $this->pdo->prepare("SELECT * FROM jobs WHERE COALESCE(tenant_id, '') = ? AND idempotency_key = ? LIMIT 1");
                $stmt->execute([$job->tenantId ?? '', $job->idempotencyKey]);
                $existing = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($existing)) {
                    $this->pdo->commit();
                    return ['job' => $this->hydrate($existing), 'created' => false];
                }
            }
            $this->insert($job);
            $this->pdo->commit();
            return ['job' => $job, 'created' => true];
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ((string) $e->getCode() === '23505' && $job->idempotencyKey !== null && $job->idempotencyKey !== '') {
                $stmt = $this->pdo->prepare("SELECT * FROM jobs WHERE COALESCE(tenant_id, '') = ? AND idempotency_key = ? LIMIT 1");
                $stmt->execute([$job->tenantId ?? '', $job->idempotencyKey]);
                $existing = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($existing)) {
                    return ['job' => $this->hydrate($existing), 'created' => false];
                }
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function save(JobDTO $job): void
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('UPDATE jobs SET tenant_id = ?, type = ?, status = ?, attempts = ?, max_attempts = ?, available_at = ?, leased_by = ?, leased_until = ?, idempotency_key = ?, last_error = ?, payload = ?, result = ?, created_at = ?, updated_at = ?, finished_at = ? WHERE id = ?');
            $values = array_values($this->rowValues($job));
            $values[] = $job->id;
            $stmt->execute($values);
            if ($stmt->rowCount() === 0) {
                $this->insert($job);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function delete(string $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM jobs WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    public function list(array $filters = []): array
    {
        $where = [];
        $params = [];
        $tenantId = trim((string) ($filters['tenantId'] ?? ''));
        if ($tenantId !== '') {
            $where[] = 'tenant_id = ?';
            $params[] = $tenantId;
        }
        $type = trim((string) ($filters['type'] ?? ''));
        if ($type !== '') {
            $where[] = 'type = ?';
            $params[] = $type;
        }
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $where[] = 'status = ?';
            $params[] = $status;
        }
        $whereSql = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM jobs' . $whereSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $limit = max(1, min(500, (int) ($filters['limit'] ?? 100)));
        $stmt = $this->pdo->prepare('SELECT * FROM jobs' . $whereSql . ' ORDER BY created_at DESC, id ASC LIMIT ' . $limit . ' OFFSET ' . $offset);
        $stmt->execute($params);
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $items[] = $this->hydrate($row);
            }
        }
        return ['items' => $items, 'total' => $total];
    }

    public function claim(string $workerId, int $limit, int $leaseSeconds, array $types = [], ?string $tenantId = null): array
    {
        $limit = max(1, min(200, $limit));
        $leaseSeconds = max(1, min(86400, $leaseSeconds));
        $types = array_values(array_filter(array_map('strval', $types), static fn (string $type): bool => $type !== ''));
        $this->pdo->beginTransaction();
        try {
            $now = Dates::now();
            $expireStmt = $this->pdo->prepare('UPDATE jobs SET status = ?, leased_by = NULL, leased_until = NULL, last_error = ?, updated_at = ?, finished_at = ? WHERE status = ? AND leased_until IS NOT NULL AND leased_until <= ? AND attempts >= max_attempts');
            $expireStmt->execute([JobDTO::STATUS_DEAD_LETTER, 'Lease expired after maximum attempts.', $now, $now, JobDTO::STATUS_LEASED, $now]);
            $where = '((status = ? AND available_at <= ?) OR (status = ? AND leased_until IS NOT NULL AND leased_until <= ?)) AND attempts < max_attempts';
            $params = [JobDTO::STATUS_QUEUED, $now, JobDTO::STATUS_LEASED, $now];
            if ($types !== []) {
                $where .= ' AND type IN (' . implode(', ', array_fill(0, count($types), '?')) . ')';
                $params = array_merge($params, $types);
            }
            if ($tenantId !== null && trim($tenantId) !== '') {
                $where .= ' AND tenant_id = ?';
                $params[] = trim($tenantId);
            }
            $select = $this->pdo->prepare('SELECT * FROM jobs WHERE ' . $where . ' ORDER BY available_at ASC, created_at ASC, id ASC LIMIT ' . $limit . ' FOR UPDATE SKIP LOCKED');
            $select->execute($params);
            $leased = [];
            foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $attempts = (int) ($row['attempts'] ?? 0) + 1;
                $leasedUntil = Dates::addSeconds($now, $leaseSeconds);
                $update = $this->pdo->prepare('UPDATE jobs SET status = ?, attempts = ?, leased_by = ?, leased_until = ?, updated_at = ? WHERE id = ?');
                $update->execute([JobDTO::STATUS_LEASED, $attempts, $workerId, $leasedUntil, $now, (string) $row['id']]);
                $row['status'] = JobDTO::STATUS_LEASED;
                $row['attempts'] = $attempts;
                $row['leased_by'] = $workerId;
                $row['leased_until'] = $leasedUntil;
                $row['updated_at'] = $now;
                $leased[] = $this->hydrate($row);
            }
            $this->pdo->commit();
            return $leased;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function purgeTenant(string $tenantId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM jobs WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);
        return $stmt->rowCount();
    }

    private function insert(JobDTO $job): void
    {
        $columns = ['id', 'tenant_id', 'type', 'status', 'attempts', 'max_attempts', 'available_at', 'leased_by', 'leased_until', 'idempotency_key', 'last_error', 'payload', 'result', 'created_at', 'updated_at', 'finished_at'];
        $stmt = $this->pdo->prepare('INSERT INTO jobs (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
        $stmt->execute(array_merge([$job->id], array_values($this->rowValues($job))));
    }

    /** @return array<string, mixed> */
    private function rowValues(JobDTO $job): array
    {
        return [
            'tenant_id' => $job->tenantId,
            'type' => $job->type,
            'status' => $job->status,
            'attempts' => $job->attempts,
            'max_attempts' => $job->maxAttempts,
            'available_at' => $job->availableAt,
            'leased_by' => $job->leasedBy,
            'leased_until' => $job->leasedUntil,
            'idempotency_key' => $job->idempotencyKey,
            'last_error' => $job->lastError,
            'payload' => (string) json_encode($job->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'result' => (string) json_encode($job->result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => $job->createdAt,
            'updated_at' => $job->updatedAt,
            'finished_at' => $job->finishedAt,
        ];
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): JobDTO
    {
        $payload = json_decode((string) ($row['payload'] ?? '{}'), true);
        $result = json_decode((string) ($row['result'] ?? '{}'), true);
        return JobDTO::fromArray([
            'id' => $row['id'] ?? '',
            'tenantId' => $row['tenant_id'] ?? null,
            'type' => $row['type'] ?? '',
            'payload' => is_array($payload) ? $payload : [],
            'status' => $row['status'] ?? JobDTO::STATUS_QUEUED,
            'attempts' => $row['attempts'] ?? 0,
            'maxAttempts' => $row['max_attempts'] ?? 5,
            'availableAt' => $row['available_at'] ?? '',
            'leasedBy' => $row['leased_by'] ?? null,
            'leasedUntil' => $row['leased_until'] ?? null,
            'lastError' => $row['last_error'] ?? null,
            'idempotencyKey' => $row['idempotency_key'] ?? null,
            'result' => is_array($result) ? $result : [],
            'createdAt' => $row['created_at'] ?? '',
            'updatedAt' => $row['updated_at'] ?? '',
            'finishedAt' => $row['finished_at'] ?? null,
        ]);
    }
}
