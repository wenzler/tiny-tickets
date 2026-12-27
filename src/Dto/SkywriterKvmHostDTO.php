<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Platform-scoped KVM host desired record. Observed provider fields
 * (`observedState`, `providerStatus`, `observedGeneration`, `observed`,
 * `lastObservedAt`, `lastError`) stay separate from desired intent and are
 * never overwritten by callbacks.
 */
final class SkywriterKvmHostDTO
{
    public const STATES = ['discovered', 'quarantined', 'enrolled', 'available', 'assigned', 'ready', 'maintenance', 'retired'];
    public const OBSERVED_STATES = ['unknown', 'pending', 'provisioning', 'discovered', 'quarantined', 'enrolled', 'available', 'assigned', 'ready', 'running', 'stopped', 'maintenance', 'failed', 'retired'];

    /**
     * @param array<string, mixed> $observed
     * @param array<string, mixed>|null $ilaRef
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $siteId,
        public ?string $clusterId = null,
        public string $hostname = '',
        public string $description = '',
        public int $cpuCores = 0,
        public int $memoryGiB = 0,
        public string $state = 'quarantined',
        public string $observedState = 'discovered',
        public string $providerStatus = 'discovered',
        public int $desiredGeneration = 1,
        public int $observedGeneration = 0,
        public ?string $lastObservedAt = null,
        public ?string $lastError = null,
        public array $observed = [],
        public ?array $ilaRef = null,
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
        public bool $fenced = false,
        public int $fencingEpoch = 0,
        public ?string $fencingReason = null,
        public array $maintenanceWindow = [],
        public string $drainState = 'none',
        public int $drainTimeoutSeconds = 300,
        public ?string $drainStartedAt = null,
        public ?string $drainedAt = null,
        public string $maintenanceReason = '',
        public ?string $replacesHostId = null,
        public ?string $replacedByHostId = null,
        public ?string $replacedAt = null,
        public int $hostEpoch = 1,
        public ?string $ciId = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $state = (string) ($data['state'] ?? 'quarantined');
        if (!in_array($state, self::STATES, true)) {
            $state = 'quarantined';
        }
        $observedState = (string) ($data['observedState'] ?? 'discovered');
        if (!in_array($observedState, self::OBSERVED_STATES, true)) {
            $observedState = 'unknown';
        }
        $ilaRef = null;
        if (is_array($data['ilaRef'] ?? null) && trim((string) ($data['ilaRef']['id'] ?? '')) !== '') {
            $source = $data['ilaRef'];
            $ilaRef = ['id' => trim((string) $source['id'])];
            foreach (['url', 'label', 'lastResolvedAt'] as $key) {
                if (isset($source[$key]) && is_scalar($source[$key]) && trim((string) $source[$key]) !== '') {
                    $ilaRef[$key] = trim((string) $source[$key]);
                }
            }
        }
        $window = [];
        if (is_array($data['maintenanceWindow'] ?? null)) {
            foreach (['mode', 'startAt', 'endAt', 'timezone', 'reason'] as $key) {
                if (isset($data['maintenanceWindow'][$key]) && is_scalar($data['maintenanceWindow'][$key]) && trim((string) $data['maintenanceWindow'][$key]) !== '') {
                    $window[$key] = trim((string) $data['maintenanceWindow'][$key]);
                }
            }
        }
        $drainState = (string) ($data['drainState'] ?? 'none');
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['siteId'] ?? ''),
            $nullable('clusterId'),
            (string) ($data['hostname'] ?? ''),
            (string) ($data['description'] ?? ''),
            max(0, (int) ($data['cpuCores'] ?? 0)),
            max(0, (int) ($data['memoryGiB'] ?? 0)),
            $state,
            $observedState,
            (string) ($data['providerStatus'] ?? 'discovered'),
            max(1, (int) ($data['desiredGeneration'] ?? 1)),
            max(0, (int) ($data['observedGeneration'] ?? 0)),
            $nullable('lastObservedAt'),
            $nullable('lastError'),
            is_array($data['observed'] ?? null) ? $data['observed'] : [],
            $ilaRef,
            (string) ($data['createdBy'] ?? ''),
            (string) ($data['updatedBy'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            (bool) ($data['fenced'] ?? false),
            max(0, (int) ($data['fencingEpoch'] ?? 0)),
            $nullable('fencingReason'),
            $window,
            in_array($drainState, ['none', 'draining', 'drained', 'evacuating', 'evacuated', 'failed'], true) ? $drainState : 'none',
            max(1, (int) ($data['drainTimeoutSeconds'] ?? 300)),
            $nullable('drainStartedAt'),
            $nullable('drainedAt'),
            (string) ($data['maintenanceReason'] ?? ''),
            $nullable('replacesHostId'),
            $nullable('replacedByHostId'),
            $nullable('replacedAt'),
            max(1, (int) ($data['hostEpoch'] ?? 1)),
            $nullable('ciId'),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'siteId' => $this->siteId,
            'clusterId' => $this->clusterId,
            'hostname' => $this->hostname,
            'description' => $this->description,
            'cpuCores' => $this->cpuCores,
            'memoryGiB' => $this->memoryGiB,
            'state' => $this->state,
            'observedState' => $this->observedState,
            'providerStatus' => $this->providerStatus,
            'desiredGeneration' => $this->desiredGeneration,
            'observedGeneration' => $this->observedGeneration,
            'lastObservedAt' => $this->lastObservedAt,
            'lastError' => $this->lastError,
            'observed' => $this->observed,
            'ilaRef' => $this->ilaRef,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'fenced' => $this->fenced,
            'fencingEpoch' => $this->fencingEpoch,
            'fencingReason' => $this->fencingReason,
            'maintenanceWindow' => $this->maintenanceWindow,
            'drainState' => $this->drainState,
            'drainTimeoutSeconds' => $this->drainTimeoutSeconds,
            'drainStartedAt' => $this->drainStartedAt,
            'drainedAt' => $this->drainedAt,
            'maintenanceReason' => $this->maintenanceReason,
            'replacesHostId' => $this->replacesHostId,
            'replacedByHostId' => $this->replacedByHostId,
            'replacedAt' => $this->replacedAt,
            'hostEpoch' => $this->hostEpoch,
            'ciId' => $this->ciId,
        ];
    }
}
