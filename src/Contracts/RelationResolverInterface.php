<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Model\RelationDefinition;

/**
 * Bounded relationship resolver over canonical domain records. Resolvers are
 * projected from existing stores (teams/users, ownership metadata, sharing,
 * access grants, role slots or app domain records), never a parallel tuple
 * store, and must respect maxDepth/cycle bounds.
 */
interface RelationResolverInterface
{
    /** Standard resolver id (membership, ownership, ...) or app:<appId>:<name>. */
    public function id(): string;

    /**
     * @param array<string,mixed> $source
     * @return string[] target ids
     */
    public function resolve(string $tenantId, RelationDefinition $relation, array $source, int $maxDepth): array;

    /**
     * @param array<string,mixed> $target
     * @return string[] source ids
     */
    public function reverse(string $tenantId, RelationDefinition $relation, array $target, int $maxDepth): array;
}
