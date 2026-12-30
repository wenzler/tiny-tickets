<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\CapabilityAssignmentDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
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
    public function __construct(
        private readonly CapabilityAssignmentService $assignments,
        private readonly RolePackRegistry $rolePacks,
        private readonly ?UserRepositoryInterface $users = null,
    ) {
    }

    /** @return array<int, CapabilityAssignmentDTO> */
    public function resolve(EvaluationContext $context): array
    {
        $out = $this->assignments->assignmentsForPrincipal($context->actorId(), $context->tenantId);
        if ($this->users === null) {
            return $out;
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
            return $out;
        }
        $user = $this->users->findById($userId);
        if ($user === null) {
            return $out;
        }
        $actorKind = $context->actorKind();
        $appId = is_array($context->app ?? null) && is_string($context->app['app_id'] ?? null) ? $context->app['app_id'] : null;
        [$mappings, $defaults] = $this->roleMappings($appId);
        foreach ($user->assignments as $assignment) {
            if (!$assignment instanceof RoleAssignmentDTO) {
                continue;
            }
            $target = $this->targetRole($assignment, $mappings, $defaults);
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
        return $out;
    }

    /**
     * @param array<string,mixed> $mappings
     * @return array{0:string,1:string,2:?string}|null
     */
    /** @param array<string,mixed> $mappings @param array<string,mixed>|null $defaultMapping */
    private function targetRole(RoleAssignmentDTO $assignment, array $mappings, ?array $defaultMapping = null): ?array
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
        if ($this->rolePacks->hasRole($assignment->role)) {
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
