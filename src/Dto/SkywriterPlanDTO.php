<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped durable Skywriter plan with ordered/compensating steps. */
final class SkywriterPlanDTO
{
    public const STATUSES = ['draft', 'planned', 'awaiting_approval', 'leased', 'running', 'paused', 'succeeded', 'failed', 'cancelled', 'rolling_back', 'rolled_back'];

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $result
     * @param array<string, mixed> $maintenanceWindow
     * @param SkywriterPlanStepDTO[] $steps
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $type,
        public string $siteId = '',
        public string $resourceType = 'site',
        public string $resourceId = '',
        public string $status = 'draft',
        public int $desiredGeneration = 0,
        public bool $dryRun = false,
        public string $approvalId = '',
        public string $leaseId = '',
        public int $epoch = 0,
        public string $requestedBy = '',
        public string $requestedByName = '',
        public array $input = [],
        public array $result = [],
        public bool $rollbackOnFailure = false,
        public array $maintenanceWindow = [],
        public array $steps = [],
        public string $error = '',
        public string $createdAt = '',
        public string $updatedAt = '',
        public ?string $startedAt = null,
        public ?string $completedAt = null,
        public ?string $pausedFromStatus = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $status = (string) ($data['status'] ?? 'draft');
        $steps = [];
        foreach ((is_array($data['steps'] ?? null) ? $data['steps'] : []) as $rawStep) {
            if (is_array($rawStep)) {
                $steps[] = SkywriterPlanStepDTO::fromArray($rawStep);
            }
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['type'] ?? ''),
            (string) ($data['siteId'] ?? ''),
            (string) ($data['resourceType'] ?? 'site'),
            (string) ($data['resourceId'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'draft',
            max(0, (int) ($data['desiredGeneration'] ?? 0)),
            (bool) ($data['dryRun'] ?? false),
            (string) ($data['approvalId'] ?? ''),
            (string) ($data['leaseId'] ?? ''),
            max(0, (int) ($data['epoch'] ?? 0)),
            (string) ($data['requestedBy'] ?? ''),
            (string) ($data['requestedByName'] ?? ''),
            is_array($data['input'] ?? null) ? $data['input'] : [],
            is_array($data['result'] ?? null) ? $data['result'] : [],
            (bool) ($data['rollbackOnFailure'] ?? false),
            is_array($data['maintenanceWindow'] ?? null) ? $data['maintenanceWindow'] : [],
            $steps,
            (string) ($data['error'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            $nullable('startedAt'),
            $nullable('completedAt'),
            $nullable('pausedFromStatus'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'type' => $this->type,
            'siteId' => $this->siteId,
            'resourceType' => $this->resourceType,
            'resourceId' => $this->resourceId,
            'status' => $this->status,
            'desiredGeneration' => $this->desiredGeneration,
            'dryRun' => $this->dryRun,
            'approvalId' => $this->approvalId,
            'leaseId' => $this->leaseId,
            'epoch' => $this->epoch,
            'requestedBy' => $this->requestedBy,
            'requestedByName' => $this->requestedByName,
            'input' => $this->input,
            'result' => $this->result,
            'rollbackOnFailure' => $this->rollbackOnFailure,
            'maintenanceWindow' => $this->maintenanceWindow,
            'steps' => array_map(static fn (SkywriterPlanStepDTO $step): array => $step->toArray(), $this->steps),
            'error' => $this->error,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'startedAt' => $this->startedAt,
            'completedAt' => $this->completedAt,
            'pausedFromStatus' => $this->pausedFromStatus,
        ];
    }

    public function findStep(string $idOrKey): ?SkywriterPlanStepDTO
    {
        $idOrKey = trim($idOrKey);
        if ($idOrKey === '') {
            return null;
        }
        foreach ($this->steps as $step) {
            if ($step->id === $idOrKey || $step->key === $idOrKey) {
                return $step;
            }
        }
        return null;
    }

    public function findStepByOperation(string $operationId): ?SkywriterPlanStepDTO
    {
        $operationId = trim($operationId);
        if ($operationId === '') {
            return null;
        }
        foreach ($this->steps as $step) {
            if ($step->operationId === $operationId) {
                return $step;
            }
        }
        return null;
    }
}
