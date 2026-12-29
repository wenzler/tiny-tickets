<?php

declare(strict_types=1);

namespace TinyTickets\Services\Relations;

use TinyTickets\Contracts\RelationResolverInterface;
use TinyTickets\Model\RelationDefinition;

/** Role-slot assignment resolver projected from canonical object role-slot records. */
final class RoleSlotRelationResolver implements RelationResolverInterface
{
    public function id(): string
    {
        return 'role_slots';
    }

    public function resolve(string $tenantId, RelationDefinition $relation, array $source, int $maxDepth): array
    {
        unset($tenantId, $maxDepth);
        $slotFilter = trim((string) ($relation->metadata['slotId'] ?? $relation->metadata['slot'] ?? ''));
        $assignments = $source['roleSlotAssignments'] ?? $source['roleSlots'] ?? [];
        $out = [];
        foreach (is_array($assignments) ? $assignments : [] as $assignment) {
            if (!is_array($assignment)) {
                continue;
            }
            $slotId = trim((string) ($assignment['slotId'] ?? $assignment['roleSlotId'] ?? ''));
            $principalId = trim((string) ($assignment['principalId'] ?? $assignment['userId'] ?? ''));
            if ($slotFilter !== '' && $slotId !== $slotFilter) {
                continue;
            }
            if ($principalId !== '') {
                $out[] = $principalId;
            }
        }
        sort($out, SORT_STRING);
        return array_values(array_unique($out));
    }

    public function reverse(string $tenantId, RelationDefinition $relation, array $target, int $maxDepth): array
    {
        unset($tenantId, $maxDepth);
        $principalId = isset($target['id']) && is_scalar($target['id']) ? trim((string) $target['id']) : '';
        if ($principalId === '' || !isset($target['resources']) || !is_array($target['resources'])) {
            return [];
        }
        $out = [];
        foreach ($target['resources'] as $resource) {
            if (!is_array($resource)) {
                continue;
            }
            if (in_array($principalId, $this->resolve('', $relation, $resource, 1), true)) {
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
