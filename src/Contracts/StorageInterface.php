<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;

use TinyTickets\Dto\StorageCapabilitiesDTO;

/** Persistence boundary shared by the JSON file store and the SQLite store. */
interface StorageInterface
{
    public function directory(): string;
    public function capabilities(): StorageCapabilitiesDTO;
    public function legacyLayoutDetected(): bool;
    /** @param array<string, mixed> $default @return array<string, mixed> */
    public function read(string $file, array $default = []): array;
    /** @param array<string, mixed> $default */
    public function mutate(string $file, callable $mutator, array $default = []): mixed;
    public function appendLine(string $file, string $line, int $mode = 0660): void;
    public function restrict(string $file, int $mode): void;
    public function tenantDirectory(string $tenantId): string;
    /** @param array<string, mixed> $default @return array<string, mixed> */
    public function readTenant(string $tenantId, string $file, array $default = []): array;
    /** @param array<string, mixed> $default */
    public function mutateTenant(string $tenantId, string $file, callable $mutator, array $default = []): mixed;
    public function tenantFileExists(string $tenantId, string $file): bool;
    /** @return string[] */
    public function tenantIds(): array;
    public function deleteTenantDirectory(string $tenantId): bool;
    public function isReadOnly(): bool;
    /** @return string[] relative archive document paths for one tenant/type, newest year first */
    public function tenantArchiveFiles(string $tenantId, string $type): array;
}
