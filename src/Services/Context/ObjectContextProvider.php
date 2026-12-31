<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use RuntimeException;
use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Services\ObjectContextLoaderRegistry;
use TinyTickets\Support\ResourceOwnership;

/** Standard target object loader/normalizer context provider. */
final class ObjectContextProvider implements ContextProviderInterface
{
    public function __construct(private readonly ?ObjectContextLoaderRegistry $loaders = null)
    {
    }

    public function id(): string { return 'core:context.object'; }
    public function appId(): string { return 'core'; }

    public function attributes(): array
    {
        return [
            'core.attr.resource.type',
            'core.attr.resource.id',
            'core.attr.resource.state',
            'core.attr.resource.version',
            'core.attr.resource.owner_id',
            'core.attr.resource.owner_team_id',
            'core.attr.resource.shared_team_ids',
            'core.attr.resource.parent_ids',
            'core.attr.resource.scope',
        ];
    }

    public function relations(): array
    {
        return ['core.rel.object_owner', 'core.rel.object_owner_team', 'core.rel.object_shared_teams', 'core.rel.object_parents'];
    }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        unset($base);
        $object = $request->object;
        if ($object === null && $this->loaders !== null && $request->objectType !== null && $request->objectId !== null) {
            $object = $this->loaders->load($ctx->tenant->id, $request->objectType, $request->objectId, $ctx);
        }
        $object = is_array($object) ? $object : [];
        $objectTenant = $object['tenantId'] ?? $object['tenant_id'] ?? null;
        if (is_string($objectTenant) && trim($objectTenant) !== '' && trim($objectTenant) !== $ctx->tenant->id) {
            throw new RuntimeException('Target object context belongs to another tenant.');
        }
        $type = is_string($request->objectType) && trim($request->objectType) !== '' ? trim($request->objectType) : null;
        $id = $request->objectId ?? null;
        $explicitType = $object['objectType'] ?? $object['object_type'] ?? null;
        $objectType = is_string($explicitType) && trim($explicitType) !== '' ? trim($explicitType) : null;
        $objectId = $object['id'] ?? $object['objectId'] ?? $object['object_id'] ?? null;
        if ($objectType !== null) {
            $businessObjectType = $type !== null
                && str_starts_with($type, 'app:')
                && !str_starts_with($objectType, 'app:');
            if ($type !== null && $type !== $objectType && !$businessObjectType) {
                throw new RuntimeException('Target object type does not match the loaded object.');
            }
            if (!$businessObjectType) {
                $type = $objectType;
            }
        } elseif ($type === null && isset($object['type']) && is_string($object['type']) && trim($object['type']) !== '') {
            // Domain objects may carry a business `type` field (for example an
            // operation type). Only treat it as object identity when the request
            // did not already supply an authoritative AppModel object type.
            $type = trim($object['type']);
        }
        if (is_string($objectId) && trim($objectId) !== '') {
            if ($id !== null && trim($id) !== '' && trim($id) !== trim($objectId)) {
                throw new RuntimeException('Target object id does not match the loaded object.');
            }
            $id = trim($objectId);
        }
        $type = is_string($type) && trim($type) !== '' ? trim($type) : null;
        $id = is_string($id) && trim($id) !== '' ? trim($id) : null;
        $stateRaw = $object['state'] ?? $object['status'] ?? $object['lifecycleStatus'] ?? null;
        $state = is_scalar($stateRaw) && trim((string) $stateRaw) !== '' ? trim((string) $stateRaw) : null;
        $version = null;
        $versionRaw = $object['version'] ?? null;
        if (is_int($versionRaw)) {
            $version = $versionRaw;
        } elseif (is_string($versionRaw) && preg_match('/^\d+$/', trim($versionRaw)) === 1) {
            $version = (int) trim($versionRaw);
        }
        $ownerId = ResourceOwnership::ownerId($object);
        $ownerTeamId = ResourceOwnership::ownerTeamId($object);
        $sharedTeams = ResourceOwnership::sharedTeams($object);
        $parentIds = [];
        foreach (['parentIds', 'parent_ids'] as $key) {
            if (isset($object[$key]) && is_array($object[$key])) {
                $parentIds = array_values(array_unique(array_filter(array_map(static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '', $object[$key]))));
            }
        }
        if ($parentIds === [] && isset($object['parentId']) && is_scalar($object['parentId']) && trim((string) $object['parentId']) !== '') {
            $parentIds = [trim((string) $object['parentId'])];
        }
        $scopeRaw = isset($object['scope']) && is_string($object['scope']) ? strtolower(trim($object['scope'])) : 'tenant';
        $scope = in_array($scopeRaw, ['tenant', 'platform'], true) ? $scopeRaw : 'tenant';
        $normalized = [
            'type' => $type,
            'id' => $id,
            'tenant_id' => $ctx->tenant->id,
            'parent_ids' => $parentIds,
            'tree_path' => array_values(array_map('strval', $request->objectPath)),
            'state' => $state,
            'version' => $version,
            'owner_id' => $ownerId,
            'owner_team_id' => $ownerTeamId,
            'shared_team_ids' => $sharedTeams,
            'scope' => $scope,
        ];
        $attributes = [];
        if ($type !== null) {
            $attributes['core.attr.resource.type'] = $type;
        }
        if ($id !== null) {
            $attributes['core.attr.resource.id'] = $id;
        }
        if ($state !== null) {
            $attributes['core.attr.resource.state'] = $state;
        }
        if ($version !== null) {
            $attributes['core.attr.resource.version'] = $version;
        }
        if ($ownerId !== null) {
            $attributes['core.attr.resource.owner_id'] = $ownerId;
        }
        if ($ownerTeamId !== null) {
            $attributes['core.attr.resource.owner_team_id'] = $ownerTeamId;
        }
        $attributes['core.attr.resource.shared_team_ids'] = $sharedTeams;
        $attributes['core.attr.resource.parent_ids'] = $parentIds;
        $attributes['core.attr.resource.scope'] = $scope;
        $relations = [];
        if ($ownerId !== null) {
            $relations['core.rel.object_owner'] = [$ownerId];
        }
        if ($ownerTeamId !== null) {
            $relations['core.rel.object_owner_team'] = [$ownerTeamId];
        }
        if ($sharedTeams !== []) {
            $relations['core.rel.object_shared_teams'] = $sharedTeams;
        }
        if ($parentIds !== []) {
            $relations['core.rel.object_parents'] = $parentIds;
        }
        return ['object' => $normalized, 'attributes' => $attributes, 'relations' => $relations];
    }
}
