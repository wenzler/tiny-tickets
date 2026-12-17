<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Explicit capability description for the active storage backend. Capabilities
 * describe scale/feature limits (never domain permissions) so integrations and
 * operators know what the current backend guarantees without backend checks in
 * pages or services.
 */
final class StorageCapabilitiesDTO
{
    public function __construct(
        public readonly string $driver,
        public readonly bool $tenantScopedTree,
        public readonly bool $archivePartitions,
        public readonly bool $transactions,
        public readonly bool $multiWriter,
        public readonly bool $fullTextHistorySearch,
        public readonly bool $materializedReadModels,
        public readonly bool $legacyLayoutDetected = false,
    ) {
    }

    /** @return array<string, bool|string> */
    public function toArray(): array
    {
        return [
            'driver' => $this->driver,
            'tenantScopedTree' => $this->tenantScopedTree,
            'archivePartitions' => $this->archivePartitions,
            'transactions' => $this->transactions,
            'multiWriter' => $this->multiWriter,
            'fullTextHistorySearch' => $this->fullTextHistorySearch,
            'materializedReadModels' => $this->materializedReadModels,
            'legacyLayoutDetected' => $this->legacyLayoutDetected,
        ];
    }
}
