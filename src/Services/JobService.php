<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\JobHandlerInterface;
use TinyTickets\Contracts\JobRepositoryInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\JobDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * Durable background job service: validates/redacts payloads, enqueues with
 * idempotency, dispatches leased jobs to registered handlers and applies
 * exponential backoff / dead-lettering on failures.
 */
final class JobService
{
    public const BACKOFF_CAP_SECONDS = 3600;
    private const PAYLOAD_MAX_BYTES = 65536;

    public function __construct(
        private readonly JobRepositoryInterface $repo,
        private readonly JobHandlerRegistry $handlers,
        private readonly ?TenantRepositoryInterface $tenants = null,
        private readonly int $backoffBaseSeconds = 30,
        private readonly int $defaultLeaseSeconds = 60,
        private readonly int $defaultMaxAttempts = 5,
    ) {
    }

    /**
     * Enqueue a durable job. Input keys: type, payload (array), tenantId or
     * tenant slug, idempotencyKey, maxAttempts, availableAt.
     *
     * @return array{job:JobDTO,created:bool}
     */
    public function enqueue(array $input): array
    {
        $errors = [];
        $type = strtolower(trim((string) ($input['type'] ?? '')));
        if ($type === '' || preg_match('/^[a-z0-9][a-z0-9_.:-]{0,99}$/', $type) !== 1) {
            $errors['type'] = 'Enter a valid job type (letters, digits, _ . : -; maximum 100 characters).';
        }
        $payloadInput = $input['payload'] ?? [];
        if (is_string($payloadInput)) {
            $decoded = $payloadInput === '' ? [] : json_decode($payloadInput, true);
            if (!is_array($decoded)) {
                $errors['payload'] = 'Job payload must be a JSON object.';
                $payloadInput = [];
            } else {
                $payloadInput = $decoded;
            }
        }
        if (!is_array($payloadInput)) {
            $errors['payload'] = 'Job payload must be an object/array.';
            $payloadInput = [];
        }
        $payload = self::sanitizePayload($payloadInput);
        $encodedPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encodedPayload)) {
            $errors['payload'] = 'Job payload is not JSON-serialisable.';
        } elseif (strlen($encodedPayload) > self::PAYLOAD_MAX_BYTES) {
            $errors['payload'] = 'Job payload must be 64 KiB or smaller after secret redaction.';
        }

        $tenantId = null;
        $tenantRef = trim((string) ($input['tenantId'] ?? $input['tenant'] ?? ''));
        if ($tenantRef !== '') {
            if ($this->tenants !== null) {
                $tenant = $this->tenants->find($tenantRef) ?? $this->tenants->findBySlug($tenantRef);
                if ($tenant === null) {
                    $errors['tenantId'] = 'Select a valid tenant or leave blank for a global job.';
                } else {
                    $tenantId = $tenant->id;
                }
            } else {
                $tenantId = $tenantRef;
            }
        }

        $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? ''));
        if ($idempotencyKey !== '' && (strlen($idempotencyKey) > 200 || preg_match('/[\x00-\x1F\x7F]/', $idempotencyKey) === 1)) {
            $errors['idempotencyKey'] = 'Idempotency key must be a single line of 200 characters or fewer.';
        }
        $maxAttempts = $input['maxAttempts'] ?? $this->defaultMaxAttempts;
        if (!is_numeric($maxAttempts) || (int) $maxAttempts < 1 || (int) $maxAttempts > 50) {
            $errors['maxAttempts'] = 'Maximum attempts must be between 1 and 50.';
            $maxAttempts = $this->defaultMaxAttempts;
        }
        $now = Dates::now();
        $availableAt = $now;
        $rawAvailable = trim((string) ($input['availableAt'] ?? ''));
        if ($rawAvailable !== '') {
            $ts = strtotime($rawAvailable);
            if ($ts === false) {
                $errors['availableAt'] = 'Available-at must be a valid date/time.';
            } else {
                $availableAt = Dates::normalize($rawAvailable);
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $job = new JobDTO(
            Ids::new('job'),
            $tenantId,
            $type,
            $payload,
            JobDTO::STATUS_QUEUED,
            0,
            (int) $maxAttempts,
            $availableAt,
            null,
            null,
            null,
            $idempotencyKey !== '' ? $idempotencyKey : null,
            [],
            $now,
            $now,
            null,
        );
        return $this->repo->create($job);
    }

    /** Convenience wrapper returning only the job DTO. */
    public function enqueueJob(
        string $type,
        array $payload = [],
        ?string $tenantId = null,
        ?string $idempotencyKey = null,
        array $options = [],
    ): JobDTO {
        $input = array_merge($options, [
            'type' => $type,
            'payload' => $payload,
            'idempotencyKey' => $idempotencyKey,
        ]);
        if ($tenantId !== null && $tenantId !== '') {
            $input['tenantId'] = $tenantId;
        }
        return $this->enqueue($input)['job'];
    }

    public function find(string $id): ?JobDTO
    {
        return $this->repo->find($id);
    }

    /** @return array{items:JobDTO[],total:int} */
    public function listJobs(array $filters = []): array
    {
        $filters['limit'] = max(1, min(500, (int) ($filters['limit'] ?? 100)));
        $filters['offset'] = max(0, (int) ($filters['offset'] ?? 0));
        return $this->repo->list($filters);
    }

    /** @return string[] */
    public function handlerTypes(): array
    {
        return $this->handlers->types();
    }

    /**
     * Claim one bounded batch and execute handlers. Safe to call from multiple
     * processes; repository claims are atomic and lease-bound.
     *
     * @param string[] $types
     * @return array{worker:string,claimed:int,succeeded:int,retried:int,deadLettered:int,jobs:array<int,array<string,mixed>>}
     */
    public function dispatchOnce(string $workerId, int $limit = 10, ?int $leaseSeconds = null, array $types = [], ?string $tenantId = null): array
    {
        $workerId = trim($workerId);
        if ($workerId === '' || preg_match('/^[A-Za-z0-9_.:@-]{1,100}$/', $workerId) !== 1) {
            throw new \InvalidArgumentException('Worker id must use 1-100 letters, digits or _ . : @ -.');
        }
        $limit = max(1, min(200, $limit));
        $lease = max(1, min(86400, $leaseSeconds ?? $this->defaultLeaseSeconds));
        $types = array_values(array_filter(array_map(static fn (string $t): string => strtolower(trim($t)), $types), static fn (string $t): bool => $t !== ''));
        $claimed = $this->repo->claim($workerId, $limit, $lease, $types, $tenantId);
        $summary = ['worker' => $workerId, 'claimed' => count($claimed), 'succeeded' => 0, 'retried' => 0, 'deadLettered' => 0, 'jobs' => []];
        foreach ($claimed as $job) {
            $updated = $this->processClaimed($job, $workerId);
            if ($updated->status === JobDTO::STATUS_SUCCEEDED) {
                $summary['succeeded']++;
            } elseif ($updated->status === JobDTO::STATUS_DEAD_LETTER) {
                $summary['deadLettered']++;
            } else {
                $summary['retried']++;
            }
            $summary['jobs'][] = [
                'id' => $updated->id,
                'type' => $updated->type,
                'tenantId' => $updated->tenantId,
                'status' => $updated->status,
                'attempts' => $updated->attempts,
                'availableAt' => $updated->availableAt,
                'error' => $updated->lastError,
            ];
        }
        return $summary;
    }

    private function processClaimed(JobDTO $job, string $workerId): JobDTO
    {
        $now = Dates::now();
        try {
            $handler = $this->handlers->get($job->type);
            if (!$handler instanceof JobHandlerInterface) {
                throw new \RuntimeException('No handler registered for job type: ' . $job->type);
            }
            $result = self::sanitizePayload($handler->handle($job));
            $encoded = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($encoded) || strlen($encoded) > self::PAYLOAD_MAX_BYTES) {
                throw new \RuntimeException('Job handler result is not JSON-serialisable or exceeds 64 KiB.');
            }
            $job->status = JobDTO::STATUS_SUCCEEDED;
            $job->result = $result;
            $job->lastError = null;
            $job->leasedBy = null;
            $job->leasedUntil = null;
            $job->finishedAt = $now;
            $job->updatedAt = $now;
        } catch (\Throwable $e) {
            $job->lastError = self::sanitizeError($e->getMessage() !== '' ? $e->getMessage() : get_class($e));
            $job->result = [];
            $job->leasedBy = null;
            $job->leasedUntil = null;
            $job->updatedAt = $now;
            if ($job->attempts >= $job->maxAttempts) {
                $job->status = JobDTO::STATUS_DEAD_LETTER;
                $job->finishedAt = $now;
            } else {
                $job->status = JobDTO::STATUS_QUEUED;
                $job->availableAt = Dates::addSeconds($now, $this->backoffSeconds($job->attempts));
                $job->finishedAt = null;
            }
        }
        $this->repo->save($job);
        return $job;
    }

    public function backoffSeconds(int $attempts): int
    {
        $attempt = max(1, $attempts);
        $delay = max(1, $this->backoffBaseSeconds) * (2 ** min(20, $attempt - 1));
        return (int) min(self::BACKOFF_CAP_SECONDS, $delay);
    }

    /**
     * Redact secret-like keys recursively and normalise payload to JSON-safe
     * scalars/arrays with bounded depth.
     *
     * @return array<string|int, mixed>
     */
    public static function sanitizePayload(array $payload, int $depth = 0): array
    {
        if ($depth > 10) {
            return ['_truncated' => true];
        }
        $out = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && preg_match('/pass(word|wd)?|secret|token|api[_-]?key|authorization|cookie|credential|private[_-]?key/i', $key) === 1) {
                $out[$key] = '[redacted]';
                continue;
            }
            if (is_array($value)) {
                $out[$key] = self::sanitizePayload($value, $depth + 1);
            } elseif (is_bool($value) || is_int($value) || is_float($value) || $value === null || is_string($value)) {
                $out[$key] = $value;
            } else {
                $out[$key] = '[unsupported]';
            }
        }
        return $out;
    }

    public static function sanitizeError(string $message): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? $message);
        $message = preg_replace('/(password|passwd|secret|token|api[_-]?key|authorization|cookie|credential)\s*[:=]\s*\S+/i', '$1=[redacted]', $message) ?? $message;
        return mb_substr($message, 0, 500);
    }
}
