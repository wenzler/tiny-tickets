<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;

/**
 * Business-app archive/lifecycle provider. Providers declare one or more
 * lifecycle object types, move eligible active aggregates into stage-1
 * near-line storage, restore expired/restored packages and expose archive
 * payloads so the Governance lifecycle engine can advance them to stage 2,
 * expire, review or anonymise them without hard-coded object types.
 */
interface ArchiveObjectProviderInterface
{
    public function id(): string;

    /**
     * @return array<string, array{
     *   label:string,
     *   description:string,
     *   defaultAgeDays:int,
     *   supportsAnonymise?:bool,
     *   supportedExpireModes?:string[],
     *   archiveUnit?:string
     * }>
     */
    public function objectTypes(): array;

    public function activeCount(string $tenantId, string $objectType): int;

    public function stage1Count(string $tenantId, string $objectType): int;

    /**
     * Move eligible active aggregates into stage-1 near-line storage.
     *
     * @return array{moved:int, entries:array<int,array<string,mixed>>, errors:array<int,string>, archivedYears:array<int,string>}
     */
    public function archiveEligible(string $tenantId, string $objectType, int $ageDays, bool $dryRun): array;

    /**
     * @return array<int, array{
     *   id:string,
     *   objectType:string,
     *   objectId:string,
     *   label:string,
     *   archivedAt:string,
     *   stage1EnteredAt:string,
     *   archiveYear:string,
     *   checksum:string,
     *   anonymisedAt:?string,
     *   payload:array<string,mixed>
     * }>
     */
    public function stage1Entries(string $tenantId, string $objectType): array;

    /** @return array<string,mixed>|null */
    public function findStage1Entry(string $tenantId, string $objectType, string $entryId): ?array;

    /**
     * Write/replace a stage-1 entry. Used by restores, policy anonymisation and
     * cross-stage privacy transforms.
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $meta
     */
    public function saveStage1Entry(string $tenantId, string $objectType, string $entryId, array $payload, array $meta = []): void;

    public function removeStage1Entry(string $tenantId, string $objectType, string $entryId): void;

    /** @return array<string,mixed> */
    public function restoreStage1Entry(string $tenantId, string $objectType, string $entryId, bool $dryRun = false): array;

    /**
     * Build the provider-specific stage-2 package for a stage-1 entry.
     *
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    public function stage2Package(string $tenantId, string $objectType, array $entry): array;

    /**
     * Restore a stage-2 provider package back into stage-1 storage.
     *
     * @param array<string,mixed> $package
     */
    public function storeStage2Package(string $tenantId, string $objectType, array $package): void;

    /**
     * Anonymise a stage-1 payload according to the provider's record shape.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function anonymisePayload(string $tenantId, string $objectType, array $payload): array;

    /**
     * Anonymise a stage-2 provider package and re-seal provider-internal checksums.
     *
     * @param array<string,mixed> $package
     * @return array<string,mixed>
     */
    public function anonymisePackage(string $tenantId, string $objectType, array $package): array;

    /**
     * Recompute any provider-internal checksum after a generic privacy transform.
     *
     * @param array<string,mixed> $package
     * @return array<string,mixed>
     */
    public function resealPackage(string $tenantId, string $objectType, array $package): array;

    /**
     * Active payload snapshots scanned for embedded legal holds. Providers
     * without embedded hold fields may return an empty list; central holds
     * still apply through ArchiveHoldService.
     *
     * @return array<int,array<string,mixed>>
     */
    public function activePayloads(string $tenantId, string $objectType): array;
}
