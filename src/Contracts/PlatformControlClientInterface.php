<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\TenantDTO;

/**
 * Platform control-plane client seam. The local JSON implementation is the
 * single-node bootstrap mode; an HA control service can implement the same
 * contract later without changing tenant resolution or storage routing.
 */
interface PlatformControlClientInterface extends TenantRepositoryInterface
{
    /** @param array<string, mixed> $default @return array<string, mixed> */
    public function readControl(string $file, array $default = []): array;

    /** @param array<string, mixed> $default */
    public function mutateControl(string $file, callable $mutator, array $default = []): mixed;

    public function saveTenant(TenantDTO $tenant): void;

    public function deleteTenant(string $id): void;
}
