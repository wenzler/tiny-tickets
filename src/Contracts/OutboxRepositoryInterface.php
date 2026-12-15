<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\OutboxMessageDTO;

interface OutboxRepositoryInterface
{
    /**
     * @return array{items: OutboxMessageDTO[], total: int}
     */
    public function search(
        string $tenantId,
        ?string $search,
        string $sort,
        string $order,
        int $offset,
        int $limit,
    ): array;

    public function find(string $tenantId, string $id): ?OutboxMessageDTO;

    public function save(OutboxMessageDTO $message): void;
}
