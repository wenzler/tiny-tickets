<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/** Long-term archive storage (stage 2) provider boundary. */
interface ArchiveStorageProviderInterface
{
    public function id(): string;

    /** @return array<string, mixed> */
    public function capabilities(): array;

    /**
     * Seal a platform package with its checksum and return provider receipt metadata.
     *
     * @param array<string, mixed> $package
     * @return array{providerId:string,packageId:string,storageKey:string,checksum:string,sizeBytes:int,storedAt:string}
     */
    public function seal(string $tenantId, string $packageId, array $package): array;

    /** Retrieve and verify a sealed package. @return array<string, mixed> */
    public function retrieve(string $tenantId, string $storageKey): array;

    public function verify(string $tenantId, string $storageKey): bool;

    public function destroy(string $tenantId, string $storageKey): bool;

    /** @return array<int, array<string, mixed>> */
    public function listForTenant(string $tenantId): array;

    public function purgeTenant(string $tenantId): int;
}
