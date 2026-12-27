<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/**
 * Provider seam between Tiny Tickets (desired intent, policy, approvals and
 * audit) and the external Skywriter control plane. Implementations translate
 * canonical desired snapshots and typed operations into provider calls; the
 * core never runs reconciliation or talks to hosts directly.
 */
interface SkywriterProviderInterface
{
    /** @return array<string, mixed> provider identity, protocol version and supported resource/operation capabilities */
    public function capabilities(): array;

    /** @return array<string, mixed> health summary suitable for projections */
    public function health(): array;

    /**
     * Hand off the current desired snapshot and return the accepted revision.
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public function syncDesired(array $snapshot): array;

    /**
     * Request bounded observed-state projections for a tenant/site/resource scope.
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function getObserved(array $scope): array;

    /**
     * Create or ensure one typed provider operation.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function createOperation(array $request): array;

    /** @return array<string, mixed> */
    public function getOperation(string $operationId): array;

    /** @return array<string, mixed> */
    public function cancelOperation(string $operationId): array;

    /**
     * Enroll/rotate a site-cell identity and return bounded enrollment metadata
     * (never certificate/key/token values).
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function enrollSiteCell(array $request): array;

    /**
     * Fetch a bounded site-cell status summary.
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function getSiteCellStatus(array $scope): array;

    /**
     * Fetch or sign the desired snapshot metadata for a site.
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function getDesiredSnapshot(array $scope): array;

    /**
     * Acknowledge relay snapshot distribution metadata.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function acknowledgeRelay(array $request): array;

    /**
     * Read bounded control-plane HA/leader/quorum/readiness metadata.
     *
     * @param array<string, mixed> $scope
     * @return array<string, mixed>
     */
    public function controlPlaneStatus(array $scope = []): array;

    /**
     * Request a managed single-leader failover through the provider/control plane.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function failoverControlPlane(array $request = []): array;
}
