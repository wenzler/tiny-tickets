<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\SkywriterObservationDTO;
use TinyTickets\Dto\SkywriterOperationDTO;
use TinyTickets\Dto\SkywriterSiteDTO;

/**
 * Skywriter persistence boundary. Platform fleet records use the platform
 * control store; tenant operations and observations use app-owned tenant
 * documents so tenant export/deletion never touches platform infrastructure.
 */
interface SkywriterRepositoryInterface
{
    /** @return SkywriterSiteDTO[] */
    public function sites(): array;

    public function findSite(string $id): ?SkywriterSiteDTO;

    public function saveSite(SkywriterSiteDTO $site): void;

    public function deleteSite(string $id): void;

    /** @return SkywriterOperationDTO[] newest first */
    public function operationsForTenant(string $tenantId): array;

    public function findOperation(string $tenantId, string $id): ?SkywriterOperationDTO;

    public function findOperationByIdempotencyKey(string $tenantId, string $idempotencyKey): ?SkywriterOperationDTO;

    public function saveOperation(SkywriterOperationDTO $operation): void;

    /** @param array<string, string> $filters @return SkywriterObservationDTO[] newest first */
    public function observationsForTenant(string $tenantId, array $filters = []): array;

    public function findObservation(string $tenantId, string $id): ?SkywriterObservationDTO;

    public function findLatestObservationForResource(string $tenantId, string $resourceType, string $resourceId): ?SkywriterObservationDTO;

    public function saveObservation(SkywriterObservationDTO $observation): void;
}
