<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\JobRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\JobDTO;
use TinyTickets\Support\Dates;

/**
 * JSON-backed durable job repository. The global jobs.json document is mutated
 * under the store file lock, providing single-node atomic enqueue/idempotency
 * and lease claims; SQLite uses an indexed dedicated jobs table.
 */
final class JsonJobRepository implements JobRepositoryInterface
{
    private const FILE = 'jobs.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function find(string $id): ?JobDTO
    {
        $doc = $this->store->read(self::FILE, self::DEFAULT_DOC);
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['id'] ?? null) === $id) {
                return JobDTO::fromArray($row);
            }
        }
        return null;
    }

    public function create(JobDTO $job): array
    {
        $result = null;
        $this->store->mutate(self::FILE, function (array &$doc) use ($job, &$result): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            if ($job->idempotencyKey !== null && $job->idempotencyKey !== '') {
                foreach ($items as $row) {
                    if (!is_array($row) || ($row['idempotencyKey'] ?? null) !== $job->idempotencyKey) {
                        continue;
                    }
                    $existingTenant = isset($row['tenantId']) && $row['tenantId'] !== '' ? (string) $row['tenantId'] : null;
                    if ($existingTenant === $job->tenantId) {
                        $result = ['job' => JobDTO::fromArray($row), 'created' => false];
                        return;
                    }
                }
            }
            $items[] = $job->toArray();
            $doc['items'] = array_values($items);
            $result = ['job' => $job, 'created' => true];
        }, self::DEFAULT_DOC);
        return $result;
    }

    public function save(JobDTO $job): void
    {
        $this->store->mutate(self::FILE, static function (array &$doc) use ($job): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $found = false;
            foreach ($items as $index => $row) {
                if (is_array($row) && ($row['id'] ?? null) === $job->id) {
                    $items[$index] = $job->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $items[] = $job->toArray();
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function delete(string $id): bool
    {
        $deleted = false;
        $this->store->mutate(self::FILE, static function (array &$doc) use ($id, &$deleted): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $kept = [];
            foreach ($items as $row) {
                if (is_array($row) && ($row['id'] ?? null) === $id) {
                    $deleted = true;
                    continue;
                }
                $kept[] = $row;
            }
            $doc['items'] = array_values($kept);
        }, self::DEFAULT_DOC);
        return $deleted;
    }

    public function list(array $filters = []): array
    {
        $doc = $this->store->read(self::FILE, self::DEFAULT_DOC);
        $tenantId = trim((string) ($filters['tenantId'] ?? ''));
        $type = trim((string) ($filters['type'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $rows = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($tenantId !== '') {
                $rowTenant = isset($row['tenantId']) && $row['tenantId'] !== '' ? (string) $row['tenantId'] : null;
                if ($rowTenant !== $tenantId) {
                    continue;
                }
            }
            if ($type !== '' && ($row['type'] ?? null) !== $type) {
                continue;
            }
            if ($status !== '' && ($row['status'] ?? null) !== $status) {
                continue;
            }
            $rows[] = JobDTO::fromArray($row);
        }
        usort($rows, static fn (JobDTO $a, JobDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($a->id, $b->id));
        $total = count($rows);
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $limit = max(1, min(500, (int) ($filters['limit'] ?? 100)));
        return ['items' => array_slice($rows, $offset, $limit), 'total' => $total];
    }

    public function claim(string $workerId, int $limit, int $leaseSeconds, array $types = []): array
    {
        $limit = max(1, min(200, $limit));
        $leaseSeconds = max(1, min(86400, $leaseSeconds));
        $types = array_values(array_filter(array_map('strval', $types), static fn (string $type): bool => $type !== ''));
        $leased = [];
        $this->store->mutate(self::FILE, static function (array &$doc) use ($workerId, $limit, $leaseSeconds, $types, &$leased): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $now = Dates::now();
            $candidates = [];
            foreach ($items as $index => $row) {
                if (!is_array($row)) {
                    continue;
                }
                $status = (string) ($row['status'] ?? JobDTO::STATUS_QUEUED);
                $attempts = (int) ($row['attempts'] ?? 0);
                $maxAttempts = max(1, (int) ($row['maxAttempts'] ?? 5));
                $leasedUntil = (string) ($row['leasedUntil'] ?? '');
                if ($status === JobDTO::STATUS_LEASED && $leasedUntil !== '' && $leasedUntil <= $now && $attempts >= $maxAttempts) {
                    $row['status'] = JobDTO::STATUS_DEAD_LETTER;
                    $row['leasedBy'] = null;
                    $row['leasedUntil'] = null;
                    $row['lastError'] = 'Lease expired after maximum attempts.';
                    $row['updatedAt'] = $now;
                    $row['finishedAt'] = $now;
                    $items[$index] = $row;
                    continue;
                }
                $dueQueued = $status === JobDTO::STATUS_QUEUED && (string) ($row['availableAt'] ?? '') <= $now;
                $expiredLease = $status === JobDTO::STATUS_LEASED && $leasedUntil !== '' && $leasedUntil <= $now;
                if (!$dueQueued && !$expiredLease) {
                    continue;
                }
                if ($attempts >= $maxAttempts) {
                    continue;
                }
                if ($types !== [] && !in_array((string) ($row['type'] ?? ''), $types, true)) {
                    continue;
                }
                $candidates[] = [
                    'index' => $index,
                    'availableAt' => (string) ($row['availableAt'] ?? ''),
                    'createdAt' => (string) ($row['createdAt'] ?? ''),
                    'id' => (string) ($row['id'] ?? ''),
                ];
            }
            usort($candidates, static fn (array $a, array $b): int => strcmp($a['availableAt'], $b['availableAt']) ?: strcmp($a['createdAt'], $b['createdAt']) ?: strcmp($a['id'], $b['id']));
            foreach (array_slice($candidates, 0, $limit) as $candidate) {
                $index = $candidate['index'];
                $row = $items[$index];
                $row['status'] = JobDTO::STATUS_LEASED;
                $row['attempts'] = (int) ($row['attempts'] ?? 0) + 1;
                $row['leasedBy'] = $workerId;
                $row['leasedUntil'] = Dates::addSeconds($now, $leaseSeconds);
                $row['updatedAt'] = $now;
                $items[$index] = $row;
                $leased[] = JobDTO::fromArray($row);
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
        return $leased;
    }

    public function purgeTenant(string $tenantId): int
    {
        $count = 0;
        $this->store->mutate(self::FILE, static function (array &$doc) use ($tenantId, &$count): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $kept = [];
            foreach ($items as $row) {
                if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId) {
                    $count++;
                    continue;
                }
                $kept[] = $row;
            }
            $doc['items'] = array_values($kept);
        }, self::DEFAULT_DOC);
        return $count;
    }
}
