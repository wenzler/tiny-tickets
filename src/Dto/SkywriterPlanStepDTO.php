<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** One durable step in a tenant-scoped Skywriter plan DAG. */
final class SkywriterPlanStepDTO
{
    public const STATUSES = ['pending', 'ready', 'running', 'succeeded', 'failed', 'skipped', 'compensating', 'compensated', 'cancelled'];

    /** @param string[] $dependsOn @param array<string, mixed> $input @param array<string, mixed> $result @param array<string, mixed> $checkpoint */
    public function __construct(
        public string $id,
        public string $key = '',
        public string $type = 'operation',
        public int $sequence = 0,
        public array $dependsOn = [],
        public string $resourceType = '',
        public string $resourceId = '',
        public string $siteId = '',
        public string $operationId = '',
        public string $operationType = '',
        public string $status = 'pending',
        public int $attempts = 0,
        public int $maxAttempts = 1,
        public int $timeoutSeconds = 300,
        public bool $retryable = false,
        public string $compensationForStepId = '',
        public array $input = [],
        public array $result = [],
        public string $error = '',
        public array $checkpoint = [],
        public string $createdAt = '',
        public string $updatedAt = '',
        public ?string $startedAt = null,
        public ?string $completedAt = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $status = (string) ($data['status'] ?? 'pending');
        $dependsOn = [];
        foreach ((is_array($data['dependsOn'] ?? null) ? $data['dependsOn'] : []) as $dep) {
            if (is_scalar($dep) && trim((string) $dep) !== '') {
                $dependsOn[] = trim((string) $dep);
            }
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['key'] ?? ''),
            (string) ($data['type'] ?? 'operation'),
            max(1, (int) ($data['sequence'] ?? 1)),
            array_values(array_unique($dependsOn)),
            (string) ($data['resourceType'] ?? ''),
            (string) ($data['resourceId'] ?? ''),
            (string) ($data['siteId'] ?? ''),
            (string) ($data['operationId'] ?? ''),
            (string) ($data['operationType'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'pending',
            max(0, (int) ($data['attempts'] ?? 0)),
            max(1, (int) ($data['maxAttempts'] ?? 1)),
            max(1, (int) ($data['timeoutSeconds'] ?? 300)),
            (bool) ($data['retryable'] ?? false),
            (string) ($data['compensationForStepId'] ?? ''),
            is_array($data['input'] ?? null) ? $data['input'] : [],
            is_array($data['result'] ?? null) ? $data['result'] : [],
            (string) ($data['error'] ?? ''),
            is_array($data['checkpoint'] ?? null) ? $data['checkpoint'] : [],
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            $nullable('startedAt'),
            $nullable('completedAt'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'type' => $this->type,
            'sequence' => $this->sequence,
            'dependsOn' => array_values($this->dependsOn),
            'resourceType' => $this->resourceType,
            'resourceId' => $this->resourceId,
            'siteId' => $this->siteId,
            'operationId' => $this->operationId,
            'operationType' => $this->operationType,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'maxAttempts' => $this->maxAttempts,
            'timeoutSeconds' => $this->timeoutSeconds,
            'retryable' => $this->retryable,
            'compensationForStepId' => $this->compensationForStepId,
            'input' => $this->input,
            'result' => $this->result,
            'error' => $this->error,
            'checkpoint' => $this->checkpoint,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'startedAt' => $this->startedAt,
            'completedAt' => $this->completedAt,
        ];
    }
}
