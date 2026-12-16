<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\MailQueueDTO;

interface MailQueueRepositoryInterface
{
    /** @return MailQueueDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?MailQueueDTO;

    public function findByEmail(string $tenantId, string $email): ?MailQueueDTO;

    public function save(MailQueueDTO $queue): void;
}
