<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Platform-scoped Skywriter site record. Sites live in the platform control
 * store so they are shared infrastructure, never tenant-exportable records.
 */
final class SkywriterSiteDTO
{
    public const STATUSES = ['requested', 'provisioning', 'ready', 'maintenance', 'failed', 'retired'];

    public function __construct(
        public string $id,
        public string $name,
        public string $location = '',
        public string $description = '',
        public string $status = 'requested',
        public string $providerStatus = 'pending',
        public int $desiredGeneration = 1,
        public int $observedGeneration = 0,
        public ?string $lastObservedAt = null,
        public ?string $lastError = null,
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
        public bool $fenced = false,
        public int $fencingEpoch = 0,
        public ?string $fencingReason = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $status = (string) ($data['status'] ?? 'requested');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['location'] ?? ''),
            (string) ($data['description'] ?? ''),
            in_array($status, self::STATUSES, true) ? $status : 'requested',
            (string) ($data['providerStatus'] ?? 'pending'),
            max(1, (int) ($data['desiredGeneration'] ?? 1)),
            max(0, (int) ($data['observedGeneration'] ?? 0)),
            $nullable('lastObservedAt'),
            $nullable('lastError'),
            (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            (bool) ($data['fenced'] ?? false),
            max(0, (int) ($data['fencingEpoch'] ?? 0)),
            $nullable('fencingReason'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'location' => $this->location,
            'description' => $this->description,
            'status' => $this->status,
            'providerStatus' => $this->providerStatus,
            'desiredGeneration' => $this->desiredGeneration,
            'observedGeneration' => $this->observedGeneration,
            'lastObservedAt' => $this->lastObservedAt,
            'lastError' => $this->lastError,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'fenced' => $this->fenced,
            'fencingEpoch' => $this->fencingEpoch,
            'fencingReason' => $this->fencingReason,
        ];
    }
}
