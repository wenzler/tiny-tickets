<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use Throwable;
use TinyTickets\Dto\CapabilityAssignmentDTO;
use TinyTickets\Model\DependencyDefinition;
use TinyTickets\Support\Ids;

/**
 * Validating write boundary for scoped capability assignments. Assignments are
 * pinned to the current role-pack version and every write/revoke emits an
 * invalidation signal with dependency versions so #152's resolved-access cache
 * can invalidate affected principals, roles and scopes. Offline conversion of
 * legacy role assignments to app-owned capability roles is handled by
 * FrameworkModelMigrationService/bin/migrate-framework-model (#140); live
 * assignment persistence follows app ports.
 */
final class CapabilityAssignmentService
{
    /** @var array<string,CapabilityAssignmentDTO> */
    private array $assignments = [];
    private int $revision = 0;
    /** @var callable(array<string,mixed>):void|null */
    private $invalidationSink = null;
    /** @var array<int,callable(array<string,mixed>):void> */
    private array $invalidationListeners = [];

    public function __construct(
        private readonly CapabilityRegistry $capabilities,
        private readonly RolePackRegistry $rolePacks,
        ?callable $invalidationSink = null,
    ) {
        if ($invalidationSink !== null) {
            $this->setInvalidationSink($invalidationSink);
        }
    }

    /** @param callable(array<string,mixed>):void|null $sink */
    public function setInvalidationSink(?callable $sink): void
    {
        if ($sink !== null && !is_callable($sink)) {
            throw new RuntimeException('Capability assignment invalidation sink must be callable.');
        }
        $this->invalidationSink = $sink;
    }

    /** @param callable(array<string,mixed>):void $listener */
    public function addInvalidationListener(callable $listener): void
    {
        $this->invalidationListeners[] = $listener;
    }

    /**
     * Validate, store and version an assignment. Returns the stored assignment,
     * incremented principal/role revision and dependency invalidation list.
     *
     * @param CapabilityAssignmentDTO|array<string,mixed> $raw
     * @return array{event:string,assignment:CapabilityAssignmentDTO,version:int,dependencies:DependencyDefinition[]}
     */
    public function assign(CapabilityAssignmentDTO|array $raw): array
    {
        $assignment = $raw instanceof CapabilityAssignmentDTO ? $raw : CapabilityAssignmentDTO::fromArray($raw);
        $this->validate($assignment);
        $record = $this->rolePacks->roleRecord($assignment->roleId);
        if ($record === null) {
            throw new RuntimeException('Unknown role: ' . $assignment->roleId);
        }
        $pinned = new CapabilityAssignmentDTO(
            principalId: $assignment->principalId,
            principalKind: $assignment->principalKind,
            roleId: $assignment->roleId,
            scopeType: $assignment->scopeType,
            scopeId: $assignment->scopeId,
            tenantId: $assignment->tenantId,
            validFrom: $assignment->validFrom,
            validUntil: $assignment->validUntil,
            rolePackVersion: $assignment->rolePackVersion ?? $record['version'],
            metadata: $assignment->metadata,
            id: $assignment->id !== '' ? $assignment->id : Ids::new('casgn'),
        );
        $this->assignments[$pinned->id] = $pinned;
        $version = ++$this->revision;
        $dependencies = $this->dependencies($pinned, $record['packId'], $record['version'], $version);
        $result = [
            'event' => 'capability_assignment.assigned',
            'assignment' => $pinned,
            'version' => $version,
            'dependencies' => $dependencies,
        ];
        $this->notify($result);
        return $result;
    }

    /** @return array{event:string,assignment:CapabilityAssignmentDTO,version:int,dependencies:DependencyDefinition[]}|null */
    public function revoke(string $assignmentId): ?array
    {
        $existing = $this->assignments[$assignmentId] ?? null;
        if ($existing === null) {
            return null;
        }
        unset($this->assignments[$assignmentId]);
        $version = ++$this->revision;
        $record = $this->rolePacks->roleRecord($existing->roleId);
        $dependencies = $this->dependencies(
            $existing,
            $record['packId'] ?? $existing->roleId,
            $record['version'] ?? (string) $existing->rolePackVersion,
            $version
        );
        $result = [
            'event' => 'capability_assignment.revoked',
            'assignment' => $existing,
            'version' => $version,
            'dependencies' => $dependencies,
        ];
        $this->notify($result);
        return $result;
    }

    /** @return CapabilityAssignmentDTO[] */
    public function all(): array
    {
        return array_values($this->assignments);
    }

    /** @return CapabilityAssignmentDTO[] */
    public function assignmentsForPrincipal(string $principalId, ?string $tenantId = null): array
    {
        $out = [];
        foreach ($this->assignments as $assignment) {
            if ($assignment->principalId !== $principalId) {
                continue;
            }
            if ($tenantId !== null && $assignment->tenantId !== null && $assignment->tenantId !== $tenantId) {
                continue;
            }
            $out[] = $assignment;
        }
        return $out;
    }

    public function revision(): int
    {
        return $this->revision;
    }

    private function validate(CapabilityAssignmentDTO $assignment): void
    {
        $record = $this->rolePacks->roleRecord($assignment->roleId);
        if ($record === null) {
            throw new RuntimeException('Unknown role: ' . $assignment->roleId);
        }
        $role = $record['role'];
        if (!in_array($assignment->principalKind, $role->allowedActorKinds, true)) {
            throw new RuntimeException(sprintf('Role "%s" does not allow actor kind "%s".', $role->id, $assignment->principalKind));
        }
        if ($role->allowedScopes !== [] && !in_array($assignment->scopeType, $role->allowedScopes, true)) {
            throw new RuntimeException(sprintf('Role "%s" does not allow scope "%s".', $role->id, $assignment->scopeType));
        }
        if ($assignment->rolePackVersion !== null && $assignment->rolePackVersion !== $record['version']) {
            throw new RuntimeException(sprintf('Role pack version "%s" does not match current version "%s" for role "%s".', $assignment->rolePackVersion, $record['version'], $role->id));
        }
        if ($assignment->tenantId === null && in_array($assignment->scopeType, ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'project', 'drawer', 'queue', 'ci', 'service', 'resource'], true)) {
            throw new RuntimeException('Tenant-scoped capability assignments require tenantId.');
        }
        foreach ($role->capabilities as $capabilityId) {
            if (!$this->capabilities->has($capabilityId)) {
                throw new RuntimeException('Role "' . $role->id . '" references undeclared capability "' . $capabilityId . '".');
            }
        }
    }

    /** @return DependencyDefinition[] */
    private function dependencies(CapabilityAssignmentDTO $assignment, string $packId, string $packVersion, int $version): array
    {
        $deps = [
            new DependencyDefinition('principal', $assignment->principalId, true, (string) $version),
            new DependencyDefinition('role', $assignment->roleId, true, (string) $version),
            new DependencyDefinition('role_pack', $packId, true, $packVersion),
        ];
        if ($assignment->tenantId !== null) {
            $deps[] = new DependencyDefinition('context', 'tenant:' . $assignment->tenantId, true, (string) $version);
        }
        if ($assignment->scopeId !== null) {
            $type = match ($assignment->scopeType) {
                'team' => 'team',
                'team_subtree' => 'team',
                'owner', 'consuming_team' => 'ownership',
                'project', 'drawer', 'queue', 'ci', 'service', 'resource' => 'object',
                'platform', 'all_tenants' => 'context',
                default => 'context',
            };
            $key = in_array($type, ['team', 'ownership'], true)
                ? $assignment->scopeId
                : $assignment->scopeType . ':' . $assignment->scopeId;
            $deps[] = new DependencyDefinition($type, $key, true, (string) $version);
        }
        return $deps;
    }

    /** @param array<string,mixed> $result */
    private function notify(array $result): void
    {
        foreach ($this->invalidationListeners as $listener) {
            try {
                $listener($result);
            } catch (Throwable $e) {
                error_log('[tiny-tickets] Capability assignment invalidation listener failed: ' . $e->getMessage());
            }
        }
        if ($this->invalidationSink === null) {
            return;
        }
        try {
            ($this->invalidationSink)($result);
        } catch (Throwable $e) {
            error_log('[tiny-tickets] Capability assignment invalidation sink failed: ' . $e->getMessage());
        }
    }
}
