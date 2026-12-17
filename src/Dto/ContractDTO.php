<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** A customer contract / entitlement (support hours, SLA overrides and covered CIs). */
final class ContractDTO
{
    /** @param string[] $coveredAssetIds */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $organisationId,
        public string $name,
        public string $reference,
        public string $status,
        public ?string $startDate,
        public ?string $endDate,
        public ?string $serviceHours,
        public ?string $availabilityTarget,
        public ?int $incidentResponseMinutes,
        public ?int $incidentResolutionMinutes,
        public array $coveredAssetIds,
        public ?string $ownerId,
        public string $notes,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $n = static fn (string $k): ?string => isset($data[$k]) && $data[$k] !== '' ? (string) $data[$k] : null;
        $covered = [];
        foreach (($data['coveredAssetIds'] ?? []) as $id) {
            if (is_string($id) && $id !== '' && !in_array($id, $covered, true)) {
                $covered[] = $id;
            }
        }
        $int = static fn (string $k): ?int => isset($data[$k]) && $data[$k] !== '' && $data[$k] !== null ? (int) $data[$k] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['organisationId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['reference'] ?? ''),
            in_array(($data['status'] ?? 'active'), ['draft', 'active', 'expired', 'cancelled'], true) ? (string) $data['status'] : 'active',
            $n('startDate'),
            $n('endDate'),
            $n('serviceHours'),
            $n('availabilityTarget'),
            $int('incidentResponseMinutes'),
            $int('incidentResolutionMinutes'),
            $covered,
            $n('ownerId'),
            (string) ($data['notes'] ?? ''),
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
            'organisationId' => $this->organisationId,
            'name' => $this->name,
            'reference' => $this->reference,
            'status' => $this->status,
            'startDate' => $this->startDate,
            'endDate' => $this->endDate,
            'serviceHours' => $this->serviceHours,
            'availabilityTarget' => $this->availabilityTarget,
            'incidentResponseMinutes' => $this->incidentResponseMinutes,
            'incidentResolutionMinutes' => $this->incidentResolutionMinutes,
            'coveredAssetIds' => array_values($this->coveredAssetIds),
            'ownerId' => $this->ownerId,
            'notes' => $this->notes,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }

    /** @return array{responseMinutes:?int,resolutionMinutes:?int} */
    public function slaOverride(): array
    {
        return [
            'responseMinutes' => $this->incidentResponseMinutes,
            'resolutionMinutes' => $this->incidentResolutionMinutes,
        ];
    }
}
