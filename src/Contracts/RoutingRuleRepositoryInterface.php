<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\RoutingRuleDTO;

interface RoutingRuleRepositoryInterface
{
    /** Rules ordered by ascending `order`, then creation time. @return RoutingRuleDTO[] */
    public function forTenant(string $tenantId): array;

    public function find(string $tenantId, string $id): ?RoutingRuleDTO;

    public function save(RoutingRuleDTO $rule): void;

    public function delete(string $tenantId, string $id): void;
}
