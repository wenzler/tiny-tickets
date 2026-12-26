<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Tenant-scoped observed-state projection reported by a Skywriter provider.
 * Desired state stays on the authored records and is never overwritten here.
 */
final class SkywriterObservationDTO
{
    public const STATES = ['unknown', 'pending', 'provisioning', 'discovered', 'quarantined', 'enrolled', 'available', 'assigned', 'ready', 'running', 'stopped', 'maintenance', 'failed', 'retired', 'attached', 'reserved', 'allocated', 'released', 'deleted', 'cloning', 'active', 'defined', 'deleting'];

    /** @param array<string, mixed> $observed */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $siteId = '',
        public string $resourceType = 'site',
        public string $resourceId = '',
        public int $desiredGeneration = 0,
        public int $observedGeneration = 0,
        public string $state = 'unknown',
        public string $providerStatus = '',
        public array $observed = [],
        public ?string $lastError = null,
        public ?string $operationId = null,
        public string $observedAt = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $state = (string) ($data['state'] ?? 'unknown');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['siteId'] ?? ''),
            (string) ($data['resourceType'] ?? 'site'),
            (string) ($data['resourceId'] ?? ''),
            max(0, (int) ($data['desiredGeneration'] ?? 0)),
            max(0, (int) ($data['observedGeneration'] ?? 0)),
            in_array($state, self::STATES, true) ? $state : 'unknown',
            (string) ($data['providerStatus'] ?? ''),
            is_array($data['observed'] ?? null) ? $data['observed'] : [],
            $nullable('lastError'),
            $nullable('operationId'),
            (string) ($data['observedAt'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'siteId' => $this->siteId,
            'resourceType' => $this->resourceType,
            'resourceId' => $this->resourceId,
            'desiredGeneration' => $this->desiredGeneration,
            'observedGeneration' => $this->observedGeneration,
            'state' => $this->state,
            'providerStatus' => $this->providerStatus,
            'observed' => $this->observed,
            'lastError' => $this->lastError,
            'operationId' => $this->operationId,
            'observedAt' => $this->observedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
