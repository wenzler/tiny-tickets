<?php

declare(strict_types=1);

namespace TinyTickets\Services\Relations;

use TinyTickets\Contracts\RelationResolverInterface;
use TinyTickets\Model\RelationDefinition;
use TinyTickets\Support\ResourceOwnership;

/** Canonical shared/consuming team resolver projected from resource share metadata. */
final class SharingRelationResolver implements RelationResolverInterface
{
    public function id(): string
    {
        return 'sharing';
    }

    public function resolve(string $tenantId, RelationDefinition $relation, array $source, int $maxDepth): array
    {
        unset($tenantId, $maxDepth);
        $capability = isset($relation->metadata['capability']) && is_string($relation->metadata['capability'])
            ? trim($relation->metadata['capability'])
            : null;
        return ResourceOwnership::sharedTeams($source, $capability === '' ? null : $capability);
    }

    public function reverse(string $tenantId, RelationDefinition $relation, array $target, int $maxDepth): array
    {
        unset($tenantId, $relation, $maxDepth);
        $teamId = isset($target['id']) && is_scalar($target['id']) ? trim((string) $target['id']) : '';
        if ($teamId === '' || !isset($target['resources']) || !is_array($target['resources'])) {
            return [];
        }
        $out = [];
        foreach ($target['resources'] as $resource) {
            if (!is_array($resource)) {
                continue;
            }
            if (in_array($teamId, ResourceOwnership::sharedTeams($resource), true)) {
                $id = isset($resource['id']) && is_scalar($resource['id']) ? trim((string) $resource['id']) : '';
                if ($id !== '') {
                    $out[] = $id;
                }
            }
        }
        sort($out, SORT_STRING);
        return array_values(array_unique($out));
    }
}
