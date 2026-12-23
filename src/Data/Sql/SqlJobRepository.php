<?php

declare(strict_types=1);

namespace TinyTickets\Data\Sql;

use PDO;
use TinyTickets\Contracts\JobRepositoryInterface;
use TinyTickets\Dto\JobDTO;
use TinyTickets\Support\Dates;

/**
 * SQLite durable job repository over the indexed jobs table. Lease claims and
 * idempotent creates run inside BEGIN IMMEDIATE transactions so multiple
 * worker processes cannot claim the same due job twice.
 */
final class SqlJobRepository implements JobRepositoryInterface
{
    public function __construct(private readonly SqlDocumentStore $store)
    {
    }

    private function connection(): SqlConnection
    {
        return $this->store->connection();
    }

    public function find(string $id): ?JobDTO
    {
        $stmt = $this->connection()->pdo->prepare('SELECT * FROM jobs WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function create(JobDTO $job): array
    {
        return $this->connection()->transaction(function (PDO $pdo) use ($job): array {
            if ($job->idempotencyKey !== null && $job->idempotencyKey !== '') {
                $stmt = $pdo->prepare("SELECT * FROM jobs WHERE COALESCE(tenant_id, '') = ? AND idempotency_key = ? LIMIT 1");
                $stmt->execute([$job->tenantId ?? '', $job->idempotencyKey]);
                $existing = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($existing)) {
                    return ['job' => $this->hydrate($existing), 'created' => false];
                }
            }
            $this->insert($pdo, $job);
            return ['job' => $job, 'created' => true];
        });
    }

    public function save(JobDTO $job): void
    {
        $this->connection()->transaction(function (PDO $pdo) use ($job): void {
            $stmt = $pdo->prepare('UPDATE jobs SET tenant_id = ?, type = ?, status = ?, attempts = ?, max_attempts = ?, available_at = ?, leased_by = ?, leased_until = ?, idempotency_key = ?, last_error = ?, payload = ?, result = ?, created_at = ?, updated_at = ?, finished_at = ? WHERE id = ?');
            $values = array_values($this->rowValues($job));
            $values[] = $job->id;
            $stmt->execute($values);
            if ($stmt->rowCount() === 0) {
                $this->insert($pdo, $job);
            }
        });
    }

    public function delete(string $id): bool
    {
        $pdo = $this->connection()->pdo;
        $stmt = $pdo->prepare('DELETE FROM jobs WHERE id = ?');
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
        $pdo = $this->connection()->pdo;
        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM jobs' . $whereSql);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $limit = max(1, min(500, (int) ($filters['limit'] ?? 100)));
        $stmt = $pdo->prepare('SELECT * FROM jobs' . $whereSql . ' ORDER BY created_at DESC, id ASC LIMIT ' . $limit . ' OFFSET ' . $offset);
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
        return $this->connection()->transaction(function (PDO $pdo) use ($workerId, $limit, $leaseSeconds, $types, $tenantId): array {
            $now = Dates::now();
            $expireStmt = $pdo->prepare("UPDATE jobs SET status = ?, leased_by = NULL, leased_until = NULL, last_error = ?, updated_at = ?, finished_at = ? WHERE status = ? AND leased_until IS NOT NULL AND leased_until <= ? AND attempts >= max_attempts");
            $expireStmt->execute([JobDTO::STATUS_DEAD_LETTER, 'Lease expired after maximum attempts.', $now, $now, JobDTO::STATUS_LEASED, $now]);
            $where = "((status = ? AND available_at <= ?) OR (status = ? AND leased_until IS NOT NULL AND leased_until <= ?)) AND attempts < max_attempts";
            $params = [JobDTO::STATUS_QUEUED, $now, JobDTO::STATUS_LEASED, $now];
            if ($types !== []) {
                $where .= ' AND type IN (' . implode(', ', array_fill(0, count($types), '?')) . ')';
                $params = array_merge($params, $types);
            }
            if ($tenantId !== null && trim($tenantId) !== '') {
                $where .= ' AND tenant_id = ?';
                $params[] = trim($tenantId);
            }
            $select = $pdo->prepare('SELECT * FROM jobs WHERE ' . $where . ' ORDER BY available_at ASC, created_at ASC, id ASC LIMIT ' . $limit);
            $select->execute($params);
            $leased = [];
            foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $attempts = (int) ($row['attempts'] ?? 0) + 1;
                $leasedUntil = Dates::addSeconds($now, $leaseSeconds);
                $update = $pdo->prepare("UPDATE jobs SET status = ?, attempts = ?, leased_by = ?, leased_until = ?, updated_at = ? WHERE id = ? AND ((status = ? AND available_at <= ?) OR (status = ? AND leased_until IS NOT NULL AND leased_until <= ?))");
                $update->execute([JobDTO::STATUS_LEASED, $attempts, $workerId, $leasedUntil, $now, (string) $row['id'], JobDTO::STATUS_QUEUED, $now, JobDTO::STATUS_LEASED, $now]);
                if ($update->rowCount() !== 1) {
                    continue;
                }
                $row['status'] = JobDTO::STATUS_LEASED;
                $row['attempts'] = $attempts;
                $row['leased_by'] = $workerId;
                $row['leased_until'] = $leasedUntil;
                $row['updated_at'] = $now;
                $leased[] = $this->hydrate($row);
            }
            return $leased;
        });
    }

    public function purgeTenant(string $tenantId): int
    {
        $pdo = $this->connection()->pdo;
        $stmt = $pdo->prepare('DELETE FROM jobs WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);
        return $stmt->rowCount();
    }

    private function insert(PDO $pdo, JobDTO $job): void
    {
        $columns = ['id', 'tenant_id', 'type', 'status', 'attempts', 'max_attempts', 'available_at', 'leased_by', 'leased_until', 'idempotency_key', 'last_error', 'payload', 'result', 'created_at', 'updated_at', 'finished_at'];
        $stmt = $pdo->prepare('INSERT INTO jobs (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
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
