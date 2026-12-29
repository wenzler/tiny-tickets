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
        $mappings = $this->roleMappings();
        foreach ($user->assignments as $assignment) {
            if (!$assignment instanceof RoleAssignmentDTO) {
                continue;
            }
            $target = $this->targetRole($assignment, $mappings);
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
            } elseif ($scopeId === null || $scopeId === '') {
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
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $mappings
     * @return array{0:string,1:string,2:?string}|null
     */
    private function targetRole(RoleAssignmentDTO $assignment, array $mappings): ?array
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
        return null;
    }

    /** @return array<string,mixed> */
    private function roleMappings(): array
    {
        $out = [];
        foreach ($this->rolePacks->packs() as $pack) {
            $raw = $pack->metadata['capabilityRoleMappings'] ?? $pack->metadata['legacyRoleMappings'] ?? null;
            if (!is_array($raw)) {
                continue;
            }
            foreach ($raw as $legacyRole => $target) {
                if (is_string($legacyRole) && trim($legacyRole) !== '' && (is_string($target) || is_array($target))) {
                    $out[trim($legacyRole)] = $target;
                }
            }
        }
        return $out;
    }
}
