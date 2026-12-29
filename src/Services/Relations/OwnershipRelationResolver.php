<?php

declare(strict_types=1);

namespace TinyTickets\Services\Relations;

use TinyTickets\Contracts\RelationResolverInterface;
use TinyTickets\Model\RelationDefinition;
use TinyTickets\Support\ResourceOwnership;

/** Canonical resource owner/ownerTeam resolver over universal ownership metadata. */
final class OwnershipRelationResolver implements RelationResolverInterface
{
    public function id(): string
    {
        return 'ownership';
    }

    public function resolve(string $tenantId, RelationDefinition $relation, array $source, int $maxDepth): array
    {
        unset($tenantId, $maxDepth);
        $target = strtolower(trim((string) ($relation->metadata['target'] ?? '')));
        $metadataField = trim((string) ($relation->metadata['field'] ?? ''));
        if ($metadataField !== '' && isset($source[$metadataField]) && is_scalar($source[$metadataField])) {
            $value = trim((string) $source[$metadataField]);
            return $value !== '' ? [$value] : [];
        }
        $toType = strtolower($relation->toType);
        $out = [];
        if ($target === 'owner' || in_array($toType, ['user', 'principal'], true)) {
            $ownerId = ResourceOwnership::ownerId($source);
            if ($ownerId !== null) {
                $out[] = $ownerId;
            } else {
                $userId = isset($source['ownerUserId']) && is_scalar($source['ownerUserId']) ? trim((string) $source['ownerUserId']) : '';
                if ($userId !== '') {
                    $out[] = $userId;
                }
            }
        }
        if ($target === 'owner_team' || in_array($toType, ['team', 'group', 'team_or_user'], true) || $toType === '*') {
            $teamId = ResourceOwnership::ownerTeamId($source);
            if ($teamId !== null) {
                $out[] = $teamId;
            }
        }
        if ($target === '' && in_array($toType, ['user', 'principal'], true)) {
            return array_values(array_unique($out));
        }
        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);
        return $out;
    }

    public function reverse(string $tenantId, RelationDefinition $relation, array $target, int $maxDepth): array
    {
        unset($tenantId, $maxDepth);
        if (!isset($target['resources']) || !is_array($target['resources'])) {
            return [];
        }
        $owner = isset($target['id']) && is_scalar($target['id']) ? trim((string) $target['id']) : '';
        $out = [];
        foreach ($target['resources'] as $resource) {
            if (!is_array($resource)) {
                continue;
            }
            if ($owner !== '' && (ResourceOwnership::ownerId($resource) === $owner || ResourceOwnership::ownerTeamId($resource) === $owner)) {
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
