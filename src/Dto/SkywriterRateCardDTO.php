<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Tenant-scoped metered rate card with deterministic pricing lines. */
final class SkywriterRateCardDTO
{
    public const SCOPES = ['tenant', 'project', 'site'];
    public const APPROVAL_STATES = ['pending_approval', 'approved', 'rejected'];

    /** @param array<int, array<string, mixed>> $pricing */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description = '',
        public string $scope = 'tenant',
        public ?string $projectId = null,
        public ?string $siteId = null,
        public string $resourceClass = '',
        public string $metric = '',
        public array $pricing = [],
        public bool $active = true,
        public string $approvalState = 'pending_approval',
        public string $approvalId = '',
        public string $approvedBy = '',
        public string $approvedAt = '',
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $scope = (string) ($data['scope'] ?? 'tenant');
        if (!in_array($scope, self::SCOPES, true)) $scope = 'tenant';
        $state = (string) ($data['approvalState'] ?? 'pending_approval');
        if (!in_array($state, self::APPROVAL_STATES, true)) $state = 'pending_approval';
        $pricing = [];
        foreach ((is_array($data['pricing'] ?? null) ? $data['pricing'] : []) as $line) {
            if (is_array($line)) $pricing[] = $line;
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''),
            $scope,
            isset($data['projectId']) && $data['projectId'] !== '' ? (string) $data['projectId'] : null,
            isset($data['siteId']) && $data['siteId'] !== '' ? (string) $data['siteId'] : null,
            (string) ($data['resourceClass'] ?? ''),
            (string) ($data['metric'] ?? ''),
            $pricing,
            ($data['active'] ?? true) !== false,
            $state,
            (string) ($data['approvalId'] ?? ''),
            (string) ($data['approvedBy'] ?? ''),
            (string) ($data['approvedAt'] ?? ''),
            (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId, 'name' => $this->name, 'description' => $this->description,
            'scope' => $this->scope, 'projectId' => $this->projectId, 'siteId' => $this->siteId,
            'resourceClass' => $this->resourceClass, 'metric' => $this->metric,
            'pricing' => array_values($this->pricing), 'active' => $this->active,
            'approvalState' => $this->approvalState, 'approvalId' => $this->approvalId,
            'approvedBy' => $this->approvedBy, 'approvedAt' => $this->approvedAt,
            'createdBy' => $this->createdBy, 'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
