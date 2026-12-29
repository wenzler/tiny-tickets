<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/**
 * Tenant-partitioned resolved-access/query cache adapter contract (#152).
 * Implementations are optimizations only: every cached entry is versioned,
 * tenant-scoped, bounded and invalidated by its declared dependency keys.
 */
interface AccessCacheInterface
{
    public function get(string $tenantId, string $key): mixed;

    /** @param string[] $dependencies */
    public function put(string $tenantId, string $key, mixed $value, array $dependencies = [], ?int $expiresAt = null, string $layer = 'general'): void;

    public function forget(string $tenantId, string $key): void;

    /** @param string[] $dependencyKeys @return int removed entry count */
    public function invalidate(string $tenantId, array $dependencyKeys): int;

    public function clear(?string $tenantId = null): void;

    /** @return array<string,mixed> */
    public function stats(): array;
}
