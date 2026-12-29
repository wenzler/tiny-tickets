<?php

declare(strict_types=1);

namespace TinyTickets\Services\Relations;

use TinyTickets\Contracts\AccessGrantRepositoryInterface;
use TinyTickets\Contracts\RelationResolverInterface;
use TinyTickets\Model\RelationDefinition;

/** Canonical ACL grant resolver backed by AccessGrantRepository records. */
final class AclRelationResolver implements RelationResolverInterface
{
    public function __construct(private readonly AccessGrantRepositoryInterface $grants)
    {
    }

    public function id(): string
    {
        return 'acl';
    }

    public function resolve(string $tenantId, RelationDefinition $relation, array $source, int $maxDepth): array
    {
        unset($maxDepth);
        $appId = trim((string) ($source['appId'] ?? $source['app'] ?? ''));
        $objectType = strtolower(trim((string) ($source['objectType'] ?? $source['type'] ?? '')));
        $objectId = trim((string) ($source['objectId'] ?? ''));
        if ($appId === '' || $objectType === '' || $objectId === '') {
            return [];
        }
        $toType = strtolower($relation->toType);
        $principalTypes = [];
        if (in_array($toType, ['group', 'team', 'team_or_user'], true) || $toType === '*') {
            $principalTypes[] = 'group';
        }
        if (in_array($toType, ['user', 'principal', 'team_or_user'], true) || $toType === '*') {
            $principalTypes[] = 'user';
        }
        $roles = [];
        foreach (['roles', 'role'] as $key) {
            if (!isset($relation->metadata[$key])) {
                continue;
            }
            $values = is_array($relation->metadata[$key]) ? $relation->metadata[$key] : [$relation->metadata[$key]];
            foreach ($values as $role) {
                if (is_scalar($role) && trim((string) $role) !== '') {
                    $roles[] = trim((string) $role);
                }
            }
        }
        $out = [];
        foreach ($this->grants->forObject($tenantId, $appId, $objectType, $objectId) as $grant) {
            if ($principalTypes !== [] && !in_array($grant->principalType, $principalTypes, true)) {
                continue;
            }
            if ($roles !== [] && !in_array($grant->role, $roles, true)) {
                continue;
            }
            $out[] = $grant->principalId;
        }
        sort($out, SORT_STRING);
        return array_values(array_unique($out));
    }

    public function reverse(string $tenantId, RelationDefinition $relation, array $target, int $maxDepth): array
    {
        unset($maxDepth);
        $targetId = isset($target['id']) && is_scalar($target['id']) ? trim((string) $target['id']) : '';
        if ($targetId === '') {
            return [];
        }
        $appId = isset($target['appId']) && is_scalar($target['appId']) ? trim((string) $target['appId']) : '';
        $objectType = isset($target['objectType']) && is_scalar($target['objectType']) ? strtolower(trim((string) $target['objectType'])) : '';
        $principalType = strtolower(trim((string) ($target['principalType'] ?? $target['type'] ?? '')));
        $roles = [];
        foreach (['roles', 'role'] as $key) {
            if (!isset($relation->metadata[$key])) {
                continue;
            }
            $values = is_array($relation->metadata[$key]) ? $relation->metadata[$key] : [$relation->metadata[$key]];
            foreach ($values as $role) {
                if (is_scalar($role) && trim((string) $role) !== '') {
                    $roles[] = trim((string) $role);
                }
            }
        }
        $out = [];
        foreach ($this->grants->forTenant($tenantId) as $grant) {
            if ($grant->principalId !== $targetId) {
                continue;
            }
            if ($principalType !== '' && $grant->principalType !== $principalType && !($principalType === 'team' && $grant->principalType === 'group')) {
                continue;
            }
            if ($appId !== '' && $grant->appId !== $appId) {
                continue;
            }
            if ($objectType !== '' && $grant->objectType !== $objectType) {
                continue;
            }
            if ($roles !== [] && !in_array($grant->role, $roles, true)) {
                continue;
            }
            $out[] = $grant->objectId;
        }
        sort($out, SORT_STRING);
        return array_values(array_unique($out));
    }
}
