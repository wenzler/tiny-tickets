<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\CapabilityAssignmentDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Contracts\CapabilityAssignmentContributorInterface;
use TinyTickets\Model\EvaluationContext;

/**
 * Resolves AppModel capability assignments from both live capability
 * assignments and persisted canonical user role assignments. Roles owned by an
 * app role pack are evaluated directly; role-pack metadata may map legacy
 * framework roles (for example tenant administrators or a message gateway) to
 * an app role and scope.
 */
final class FrameworkCapabilityAssignmentResolver
{
    /** @param array<int, CapabilityAssignmentContributorInterface> $contributors */
    public function __construct(
        private readonly CapabilityAssignmentService $assignments,
        private readonly RolePackRegistry $rolePacks,
        private readonly ?UserRepositoryInterface $users = null,
        private readonly array $contributors = [],
    ) {
    }

    /** @return array<int, CapabilityAssignmentDTO> */
    public function resolve(EvaluationContext $context): array
    {
        $out = $this->assignments->assignmentsForPrincipal($context->actorId(), $context->tenantId);
        $contributorRows = $this->contributorAssignments($context);
        if ($this->users === null) {
            return array_values(array_merge($out, $contributorRows));
        }
        $userId = isset($context->actor['user_id']) && is_scalar($context->actor['user_id'])
            ? trim((string) $context->actor['user_id'])
            : '';
        if ($userId === '') {
            $kind = $context->actorKind();
            if (in_array($kind, ['user', 'service_account'], true)) {
                $userId = $context->actorId();
            }
        }
        if ($userId === '') {
            return array_values(array_merge($out, $contributorRows));
        }
        $user = $this->users->findById($userId);
        if ($user === null) {
            return array_values(array_merge($out, $contributorRows));
        }
        $actorKind = $context->actorKind();
        $appId = is_array($context->app ?? null) && is_string($context->app['app_id'] ?? null) ? $context->app['app_id'] : null;
        [$mappings, $defaults] = $this->roleMappings($appId);
        foreach ($user->assignments as $assignment) {
            if (!$assignment instanceof RoleAssignmentDTO) {
                continue;
            }
            $target = $this->targetRole($assignment, $mappings, $defaults, $appId);
            if ($target === null) {
                continue;
            }
            [$roleId, $scopeType, $scopeId] = $target;
            if (!$this->rolePacks->hasRole($roleId)) {
                continue;
            }
            $record = $this->rolePacks->roleRecord($roleId);
            $role = $record['role'] ?? null;
            if ($role === null || !in_array($actorKind, $role->allowedActorKinds, true)) {
                continue;
            }
            if (!in_array($scopeType, $role->allowedScopes, true)) {
                if (in_array($assignment->scopeType, $role->allowedScopes, true)) {
                    $scopeType = $assignment->scopeType;
                    $scopeId = $assignment->scopeId;
                } else {
                    continue;
                }
            }
            if ($scopeType === 'tenant' || $scopeType === 'all_tenants') {
                if ($scopeType === 'all_tenants' && !in_array('all_tenants', $role->allowedScopes, true)) {
                    $scopeType = 'tenant';
                }
                $scopeId = null;
            } elseif (($scopeId === null || $scopeId === '') && !in_array($scopeType, ['platform', 'global'], true)) {
                continue;
            }
            if ($roleId === 'app:sale_sail:tenant_admin' && $assignment->scopeType !== RoleAssignmentDTO::SCOPE_TENANT) {
                $scopeType = 'tenant';
                $scopeId = null;
            }
            $out[] = new CapabilityAssignmentDTO(
                principalId: $context->actorId(),
                principalKind: $actorKind,
                roleId: $roleId,
                scopeType: $scopeType,
                scopeId: $scopeId,
                tenantId: $context->tenantId,
                rolePackVersion: $record['version'],
                metadata: ['source' => 'role-assignment', 'legacyRole' => $assignment->role],
                id: 'role:' . $userId . ':' . $assignment->key() . ':' . $roleId,
            );
            if ($scopeType === 'platform' && in_array('tenant', $role->allowedScopes, true)) {
                $out[] = new CapabilityAssignmentDTO(
                    principalId: $context->actorId(),
                    principalKind: $actorKind,
                    roleId: $roleId,
                    scopeType: 'tenant',
                    scopeId: null,
                    tenantId: $context->tenantId,
                    rolePackVersion: $record['version'],
                    metadata: ['source' => 'role-assignment-platform-tenant-projection', 'legacyRole' => $assignment->role],
                    id: 'role:' . $userId . ':' . $assignment->key() . ':' . $roleId . ':tenant',
                );
            }
        }
        foreach ($contributorRows as $row) {
            $out[] = $row;
        }
        return array_values($out);
    }

    /** @return array<int, CapabilityAssignmentDTO> */
    private function contributorAssignments(EvaluationContext $context): array
    {
        if ($this->contributors === []) {
            return [];
        }
        $appId = is_array($context->app ?? null) && is_string($context->app['app_id'] ?? null) ? $context->app['app_id'] : null;
        $out = [];
        $seen = [];
        foreach ($this->contributors as $contributor) {
            if (!$contributor instanceof CapabilityAssignmentContributorInterface) {
                continue;
            }
            if ($appId !== null && $appId !== '' && $contributor->appId() !== $appId) {
                continue;
            }
            try {
                $rows = $contributor->capabilityAssignments($context);
            } catch (\Throwable) {
                continue;
            }
            foreach (is_array($rows) ? $rows : [] as $raw) {
                try {
                    $row = $raw instanceof CapabilityAssignmentDTO ? $raw : CapabilityAssignmentDTO::fromArray(is_array($raw) ? $raw : []);
                } catch (\Throwable) {
                    continue;
                }
                if ($row->tenantId !== null && $row->tenantId !== '' && $row->tenantId !== $context->tenantId) {
                    continue;
                }
                $key = $row->id !== '' ? $row->id : ($row->principalId . ':' . $row->roleId . ':' . $row->scopeType . ':' . ($row->scopeId ?? ''));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $mappings
     * @return array{0:string,1:string,2:?string}|null
     */
    /** @param array<string,mixed> $mappings @param array<string,mixed>|null $defaultMapping */
    private function targetRole(RoleAssignmentDTO $assignment, array $mappings, ?array $defaultMapping = null, ?string $appId = null): ?array
    {
        $mapping = $mappings[$assignment->role] ?? null;
        if (is_string($mapping) && trim($mapping) !== '') {
            return [trim($mapping), $assignment->scopeType, $assignment->scopeId];
        }
        if (is_array($mapping)) {
            $roleId = trim((string) ($mapping['roleId'] ?? $mapping['role'] ?? ''));
            if ($roleId !== '') {
                $scopeType = strtolower(trim((string) ($mapping['scopeType'] ?? $assignment->scopeType)));
                $scopeId = $scopeType === 'tenant' ? null : $assignment->scopeId;
                return [$roleId, $scopeType, $scopeId];
            }
        }
        $directRoleAllowed = $appId === null || $appId === '' || str_starts_with($assignment->role, 'app:' . $appId . ':');
        if ($directRoleAllowed && $this->rolePacks->hasRole($assignment->role)) {
            return [$assignment->role, $assignment->scopeType, $assignment->scopeId];
        }
        if ($defaultMapping !== null) {
            $roleId = trim((string) ($defaultMapping['roleId'] ?? $defaultMapping['role'] ?? ''));
            if ($roleId !== '') {
                $scopeType = strtolower(trim((string) ($defaultMapping['scopeType'] ?? 'tenant')));
                $scopeId = $scopeType === 'tenant' ? null : $assignment->scopeId;
                return [$roleId, $scopeType, $scopeId];
            }
        }
        return null;
    }

    /** @return array{0:array<string,mixed>,1:array<string,mixed>|null} */
    private function roleMappings(?string $appId = null): array
    {
        $out = [];
        $default = null;
        foreach ($this->rolePacks->packs() as $pack) {
            if ($appId !== null && $appId !== '') {
                $prefix = 'app:' . $appId . ':';
                if (!str_starts_with($pack->id, $prefix)) {
                    continue;
                }
            }
            $raw = $pack->metadata['capabilityRoleMappings'] ?? $pack->metadata['legacyRoleMappings'] ?? null;
            if (is_array($raw)) {
                foreach ($raw as $legacyRole => $target) {
                    if (is_string($legacyRole) && trim($legacyRole) !== '' && trim($legacyRole) !== '*' && (is_string($target) || is_array($target))) {
                        $out[trim($legacyRole)] = $target;
                    }
                }
            }
            if (isset($pack->metadata['defaultRoleMapping']) && (is_string($pack->metadata['defaultRoleMapping']) || is_array($pack->metadata['defaultRoleMapping']))) {
                $rawDefault = $pack->metadata['defaultRoleMapping'];
                $default = is_string($rawDefault)
                    ? ['roleId' => $rawDefault, 'scopeType' => 'tenant']
                    : $rawDefault;
            }
        }
        return [$out, $default];
    }
}
