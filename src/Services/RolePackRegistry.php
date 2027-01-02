<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\CapabilityRoleResolverInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CapabilityAssignmentDTO;
use TinyTickets\Model\AppModelDefinition;
use TinyTickets\Model\RoleDefinition;
use TinyTickets\Model\RolePackDefinition;

/**
 * App-owned role pack catalogue and optional app role-resolver registry.
 * Role capabilities are validated against CapabilityRegistry; resolvers may
 * narrow a role's capabilities for a context but never exceed its ceiling or
 * return undeclared capabilities.
 */
final class RolePackRegistry
{
    /** @var array<string,RolePackDefinition> */
    private array $packs = [];
    /** @var array<string,array{packId:string,version:string,role:RoleDefinition}> */
    private array $roles = [];
    /** @var array<string,CapabilityRoleResolverInterface> appId => resolver */
    private array $resolvers = [];
    private ?string $snapshotVersionCache = null;

    public function __construct(private readonly CapabilityRegistry $capabilities)
    {
    }

    public function registerRolePack(RolePackDefinition $pack, string $source = 'descriptor'): void
    {
        $this->validatePack($pack, $source, array_fill_keys(array_keys($this->capabilities->definitions()), true));
        $this->commitPack($pack);
    }

    public function validateModelRolePacks(AppModelDefinition $model, string $source = 'descriptor'): void
    {
        $capabilityIds = array_fill_keys(array_keys($this->capabilities->definitions()), true);
        $aliasMap = $this->capabilities->aliases();
        foreach ($model->capabilities as $cap) {
            $capabilityIds[$cap->id] = true;
            foreach ($cap->aliases as $alias) {
                $aliasMap[$alias] = $cap->id;
            }
        }
        foreach ($model->rolePacks as $pack) {
            if (!str_starts_with($pack->id, 'app:' . $model->appId . ':')) {
                throw new RuntimeException(sprintf('Role pack id "%s" in %s must be namespaced under app:%s:.', $pack->id, $source, $model->appId));
            }
            $this->validatePack($pack, $source, $capabilityIds, $aliasMap);
            foreach ($pack->roles as $role) {
                if (!str_starts_with($role->id, 'app:' . $model->appId . ':')) {
                    throw new RuntimeException(sprintf('Role id "%s" in %s must be namespaced under app:%s:.', $role->id, $source, $model->appId));
                }
            }
        }
    }

    public function registerModelRolePacks(AppModelDefinition $model, string $source = 'descriptor'): void
    {
        $this->validateModelRolePacks($model, $source);
        foreach ($model->rolePacks as $pack) {
            $this->commitPack($pack);
        }
    }

    public function registerResolver(CapabilityRoleResolverInterface $resolver): void
    {
        $this->snapshotVersionCache = null;
        $appId = trim($resolver->appId());
        if ($appId === '' || preg_match('/^[a-z0-9_]+$/', $appId) !== 1) {
            throw new RuntimeException('Capability role resolver appId is invalid: ' . $appId);
        }
        if (isset($this->resolvers[$appId])) {
            throw new RuntimeException('Capability role resolver already registered for app: ' . $appId);
        }
        $this->resolvers[$appId] = $resolver;
    }

    /** @return array<string,RolePackDefinition> */
    public function packs(): array
    {
        return $this->packs;
    }

    /** @return array<string,RoleDefinition> */
    public function roleDefinitions(): array
    {
        $out = [];
        foreach ($this->roles as $roleId => $row) {
            $out[$roleId] = $row['role'];
        }
        return $out;
    }

    public function hasRole(string $roleId): bool
    {
        return isset($this->roles[$roleId]);
    }

    /** @return array{packId:string,version:string,role:RoleDefinition}|null */
    public function roleRecord(string $roleId): ?array
    {
        return $this->roles[$roleId] ?? null;
    }

    public function role(string $roleId): ?RoleDefinition
    {
        return $this->roles[$roleId]['role'] ?? null;
    }

    public function versionForRole(string $roleId): ?string
    {
        return $this->roles[$roleId]['version'] ?? null;
    }

    /**
     * Resolve the active capability ids for an assignment. App resolvers are
     * called when registered for the role's app namespace; their output is
     * validated against CapabilityRegistry and the role's declared capability
     * ceiling. Throws RuntimeException on invalid resolver output/unknown role.
     *
     * @param array<string,mixed> $context
     * @return string[]
     */
    public function resolveCapabilities(CapabilityAssignmentDTO $assignment, AuthContextDTO $ctx, array $context = []): array
    {
        $record = $this->roles[$assignment->roleId] ?? null;
        if ($record === null) {
            throw new RuntimeException('Unknown role: ' . $assignment->roleId);
        }
        $role = $record['role'];
        $appId = $this->roleAppId($assignment->roleId);
        $resolver = $this->resolvers[$appId] ?? null;
        if ($resolver === null) {
            foreach ($role->capabilities as $capabilityId) {
                if (!$this->capabilities->has($capabilityId)) {
                    throw new RuntimeException('Role ' . $role->id . ' references undeclared capability ' . $capabilityId);
                }
            }
            return array_values(array_unique($role->capabilities));
        }
        $resolved = $resolver->resolveCapabilities($assignment, $role, $ctx, $context);
        if (!is_array($resolved)) {
            throw new RuntimeException('Capability role resolver for ' . $appId . ' must return a capability list.');
        }
        $ceiling = array_fill_keys($role->capabilities, true);
        $out = [];
        foreach ($resolved as $capabilityId) {
            if (!is_string($capabilityId) || trim($capabilityId) === '') {
                throw new RuntimeException('Capability role resolver for ' . $appId . ' returned an invalid capability id.');
            }
            $canonical = $this->capabilities->resolveAlias(trim($capabilityId));
            if (!$this->capabilities->has($canonical)) {
                throw new RuntimeException('Capability role resolver for ' . $appId . ' returned undeclared capability ' . $capabilityId);
            }
            if (!isset($ceiling[trim($capabilityId)]) && !isset($ceiling[$canonical])) {
                throw new RuntimeException('Capability role resolver for ' . $appId . ' exceeds role capability ceiling for ' . $role->id . ' with ' . $capabilityId);
            }
            $out[$canonical] = true;
        }
        $ids = array_keys($out);
        sort($ids, SORT_STRING);
        return $ids;
    }

    /**
     * Capability ids inherited by a legacy/config role through app role-pack
     * capabilityRoleMappings (or defaultRoleMapping). Used to align flattened
     * AuthContext permissions with AppModel capability-role mappings.
     *
     * @return string[]
     */
    public function mappedCapabilitiesForRole(string $roleId): array
    {
        $roleId = trim($roleId);
        if ($roleId === '') {
            return [];
        }
        $out = [];
        foreach ($this->packs as $pack) {
            $mappings = $pack->metadata['capabilityRoleMappings'] ?? [];
            if (!is_array($mappings)) {
                $mappings = [];
            }
            if (isset($pack->metadata['defaultRoleMapping'])) {
                $mappings['*'] = $pack->metadata['defaultRoleMapping'];
            }
            foreach (['*', $roleId] as $source) {
                $target = $mappings[$source] ?? null;
                $targetRole = is_string($target) ? trim($target) : (is_array($target) ? trim((string) ($target['roleId'] ?? $target['role'] ?? '')) : '');
                if ($targetRole === '' || !isset($this->roles[$targetRole])) {
                    continue;
                }
                foreach ($this->roles[$targetRole]['role']->capabilities as $capabilityId) {
                    $out[$capabilityId] = true;
                }
            }
        }
        return array_keys($out);
    }

    public function snapshotVersion(): string
    {
        if ($this->snapshotVersionCache !== null) {
            return $this->snapshotVersionCache;
        }
        return $this->snapshotVersionCache = hash('sha256', (string) json_encode($this->catalogMetadata(), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** @return array<string,mixed> */
    public function catalogMetadata(): array
    {
        $roles = [];
        foreach ($this->roles as $roleId => $row) {
            $roles[$roleId] = $row['role']->toArray() + ['version' => $row['version'], 'packId' => $row['packId']];
        }
        return [
            'schema' => 'tiny-tickets-role-pack-catalog-v1',
            'schemaVersion' => 1,
            'packs' => array_map(static fn (RolePackDefinition $p): array => $p->toArray(), array_values($this->packs)),
            'roles' => $roles,
            'resolvers' => array_keys($this->resolvers),
        ];
    }

    /** @param array<string,true> $capabilityIds @param array<string,string> $aliasMap */
    private function validatePack(RolePackDefinition $pack, string $source, array $capabilityIds, array $aliasMap = []): void
    {
        if (preg_match('/^(app:[a-z0-9_]+|core):/', $pack->id) !== 1) {
            throw new RuntimeException(sprintf('Role pack "%s" must be namespaced under app:<appId>: in %s.', $pack->id, $source));
        }
        if (trim($pack->version) === '') {
            throw new RuntimeException(sprintf('Role pack "%s" requires a version in %s.', $pack->id, $source));
        }
        if (isset($this->packs[$pack->id])) {
            throw new RuntimeException(sprintf('Duplicate role pack id "%s" in %s.', $pack->id, $source));
        }
        foreach ($pack->roles as $role) {
            if (isset($this->roles[$role->id])) {
                throw new RuntimeException(sprintf('Duplicate role id "%s" in %s.', $role->id, $source));
            }
            foreach ($role->capabilities as $capabilityId) {
                $canonical = $this->capabilities->resolveAlias($capabilityId);
                if ($this->capabilities->has($canonical)) {
                    continue;
                }
                $canonical = $aliasMap[$capabilityId] ?? $canonical;
                if (!isset($capabilityIds[$capabilityId]) && !isset($capabilityIds[$canonical])) {
                    throw new RuntimeException(sprintf('Role "%s" references unknown capability "%s" in %s.', $role->id, $capabilityId, $source));
                }
            }
            foreach ($role->allowedScopes as $scope) {
                if (!in_array($scope, CapabilityRegistry::STANDARD_SCOPES, true)) {
                    throw new RuntimeException(sprintf('Role "%s" references unknown scope "%s" in %s.', $role->id, $scope, $source));
                }
            }
            foreach ($role->allowedActorKinds as $actorKind) {
                if (!in_array($actorKind, CapabilityRegistry::ACTOR_KINDS, true)) {
                    throw new RuntimeException(sprintf('Role "%s" references unknown actor kind "%s" in %s.', $role->id, $actorKind, $source));
                }
            }
        }
    }

    private function commitPack(RolePackDefinition $pack): void
    {
        $this->snapshotVersionCache = null;
        $this->packs[$pack->id] = $pack;
        foreach ($pack->roles as $role) {
            $this->roles[$role->id] = ['packId' => $pack->id, 'version' => $pack->version, 'role' => $role];
        }
    }

    private function roleAppId(string $roleId): string
    {
        if (preg_match('/^app:([a-z0-9_]+):/', $roleId, $m) === 1) {
            return $m[1];
        }
        return 'core';
    }
}
