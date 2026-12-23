<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\TicketFilterDTO;

/**
 * Optional row-level/query capabilities implemented by SQL stores. Repositories
 * fall back to whole-document StorageInterface reads on JSON, while SQL stores
 * use indexed queries, row-level writes, scoped search and archive lookups.
 */
interface RecordStoreInterface
{
    /** @return array<string, mixed>|null */
    public function findCollectionRow(string $tenantId, string $file, string $id): ?array;

    /** @return array<string, mixed>|null */
    public function findArchivedRow(string $tenantId, string $type, string $id): ?array;

    /** @param array<string, mixed> $row */
    public function saveCollectionRow(string $tenantId, string $file, array $row): void;

    /**
     * @param string[] $statusOrder
     * @param string[] $priorityOrder
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function searchTickets(TicketFilterDTO $filter, int $offset, int $limit, array $statusOrder = [], array $priorityOrder = []): array;

    /**
     * Bounded reporting query over a tenant table.
     *
     * @param array<string, mixed> $criteria
     * @return array<int, array<string, mixed>>
     */
    public function reportingRows(string $collectionFile, string $tenantId, array $criteria, int $limit, ?callable $filter = null): array;
}
