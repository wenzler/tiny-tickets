<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AssetDTO;

/**
 * Persistence boundary for configuration items (assets). The JSON
 * implementation stores them in data/assets.json.
 */
interface AssetRepositoryInterface
{
    /** @return AssetDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?AssetDTO;

    public function save(AssetDTO $asset): void;
}
