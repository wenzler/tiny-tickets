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

    public function findByMessageId(string $tenantId, string $messageId): ?OutboxMessageDTO;

    public function save(OutboxMessageDTO $message): void;

    /**
     * Atomically lease queued (or lease-expired) messages for the given queue
     * ids. Returns the leased messages including their lease tokens.
     *
     * @param string[] $queueIds
     * @return OutboxMessageDTO[]
     */
    public function lease(string $tenantId, array $queueIds, int $limit, int $leaseSeconds): array;
}
