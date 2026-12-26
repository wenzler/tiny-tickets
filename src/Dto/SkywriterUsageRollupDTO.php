<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Bounded tenant-scoped usage total grouped by project/site/resource/metric/
 * unit/period. External providers own the raw high-frequency usage ledger;
 * core stores these rollups for summaries, quotas, reports and tenant export.
 */
final class SkywriterUsageRollupDTO
{
    /** @param string[] $sources */
    public function __construct(
        public string $id,
        public string $tenantId,
        public ?string $projectId,
        public ?string $siteId,
        public string $resourceType,
        public string $resourceId,
        public string $metric,
        public string $unit,
        public string $periodStart,
        public string $periodEnd,
        public float $quantity = 0.0,
        public int $recordCount = 0,
        public bool $billableCandidate = false,
        public array $sources = [],
        public string $lastIngestedAt = '',
        public string $createdAt = '',
        public string $updatedAt = '',
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $quantity = is_numeric($data['quantity'] ?? null) ? (float) $data['quantity'] : 0.0;
        if (!is_finite($quantity) || $quantity < 0) {
            $quantity = 0.0;
        }
        $sources = [];
        foreach ((is_array($data['sources'] ?? null) ? $data['sources'] : []) as $source) {
            if (is_string($source) && $source !== '' && !in_array($source, $sources, true)) {
                $sources[] = $source;
            }
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            $nullable('projectId'),
            $nullable('siteId'),
            (string) ($data['resourceType'] ?? 'tenant'),
            (string) ($data['resourceId'] ?? ''),
            (string) ($data['metric'] ?? ''),
            (string) ($data['unit'] ?? ''),
            (string) ($data['periodStart'] ?? ''),
            (string) ($data['periodEnd'] ?? ''),
            $quantity,
            max(0, (int) ($data['recordCount'] ?? 0)),
            ($data['billableCandidate'] ?? false) === true,
            $sources,
            (string) ($data['lastIngestedAt'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    public function dimensionKey(): string
    {
        return self::keyFor(
            $this->tenantId,
            $this->projectId,
            $this->siteId,
            $this->resourceType,
            $this->resourceId,
            $this->metric,
            $this->unit,
            $this->periodStart,
            $this->periodEnd
        );
    }

    public static function keyFor(
        string $tenantId,
        ?string $projectId,
        ?string $siteId,
        string $resourceType,
        string $resourceId,
        string $metric,
        string $unit,
        string $periodStart,
        string $periodEnd,
    ): string {
        return (string) json_encode([
            $tenantId, $projectId ?? '', $siteId ?? '', $resourceType, $resourceId,
            $metric, $unit, $periodStart, $periodEnd,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
            'unit' => $this->unit,
            'periodStart' => $this->periodStart,
            'periodEnd' => $this->periodEnd,
            'quantity' => $this->quantity,
            'recordCount' => $this->recordCount,
            'billableCandidate' => $this->billableCandidate,
            'sources' => array_values($this->sources),
            'lastIngestedAt' => $this->lastIngestedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
