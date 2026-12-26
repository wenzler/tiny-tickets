<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Validated, bounded tenant usage record received from an external Skywriter
 * provider/site. Core keeps the raw high-frequency ledger externally and only
 * stores a bounded dedupe/audit window of normalized records plus rollups.
 */
final class SkywriterUsageRecordDTO
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public string $id,
        public string $tenantId,
        public ?string $projectId,
        public ?string $siteId,
        public string $resourceType,
        public string $resourceId,
        public string $metric,
        public float $quantity,
        public string $unit,
        public string $periodStart,
        public string $periodEnd,
        public string $source = 'provider',
        public string $idempotencyKey = '',
        public bool $billableCandidate = false,
        public array $metadata = [],
        public string $ingestedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $quantity = is_numeric($data['quantity'] ?? null) ? (float) $data['quantity'] : 0.0;
        if (!is_finite($quantity) || $quantity < 0) {
            $quantity = 0.0;
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            $nullable('projectId'),
            $nullable('siteId'),
            (string) ($data['resourceType'] ?? 'tenant'),
            (string) ($data['resourceId'] ?? ''),
            (string) ($data['metric'] ?? ''),
            $quantity,
            (string) ($data['unit'] ?? ''),
            (string) ($data['periodStart'] ?? ''),
            (string) ($data['periodEnd'] ?? ''),
            (string) ($data['source'] ?? 'provider'),
            (string) ($data['idempotencyKey'] ?? ''),
            ($data['billableCandidate'] ?? false) === true,
            is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            (string) ($data['ingestedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'projectId' => $this->projectId,
            'siteId' => $this->siteId,
            'resourceType' => $this->resourceType,
            'resourceId' => $this->resourceId,
            'metric' => $this->metric,
            'quantity' => $this->quantity,
            'unit' => $this->unit,
            'periodStart' => $this->periodStart,
            'periodEnd' => $this->periodEnd,
            'source' => $this->source,
            'idempotencyKey' => $this->idempotencyKey,
            'billableCandidate' => $this->billableCandidate,
            'metadata' => $this->metadata,
            'ingestedAt' => $this->ingestedAt,
        ];
    }
}
