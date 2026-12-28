<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/**
 * Provider-neutral backup/object-store target adapter contract for external
 * Skywriter services. Core stores only bounded restore-point metadata and
 * never instantiates cloud/object-storage clients or handles secret values.
 * Implementations own transport, credentials, immutability enforcement and
 * restore execution; every request/response is metadata-only and secret-free.
 */
interface SkywriterBackupTargetInterface
{
    /** Stable adapter/provider identifier (e.g. object_store, s3_compatible, tape). */
    public function providerId(): string;

    /** @return array<string, mixed> bounded capabilities (kinds, operations, immutability/retention/staging flags, provenance) */
    public function capabilities(): array;

    /** @return array<string, mixed> bounded health/readiness metadata (never credentials) */
    public function health(): array;

    /**
     * Create restore-point metadata in the target and return its bounded
     * manifest/checksum/retention/verification projection.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function createRestorePoint(array $request): array;

    /**
     * Describe an existing restore-point metadata record by external id.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function describeRestorePoint(array $request): array;

    /**
     * Verify checksum/manifest metadata for an existing restore point.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function verifyRestorePoint(array $request): array;

    /**
     * Delete restore-point metadata from the target (honouring immutability/retention).
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function deleteRestorePoint(array $request): array;

    /**
     * Restore a verified restore point to an isolated staging/export location.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function restoreToStaging(array $request): array;

    /**
     * Return the bounded metadata-only manifest/provenance projection for export.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function exportRestorePoint(array $request): array;
}
