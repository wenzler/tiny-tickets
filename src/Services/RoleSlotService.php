<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use RuntimeException;
use Throwable;
use TinyTickets\Dto\RoleSlotAssignmentDTO;
use TinyTickets\Model\DependencyDefinition;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\PolicyDecisionResult;
use TinyTickets\Model\PolicyObligation;
use TinyTickets\Model\RoleSlotDefinition;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * App-owned contextual role-slot evaluator. Slot definitions/names/semantics
 * come from AppModels; the framework enforces object/workspace scope, occupant
 * bounds, principal-kind eligibility, declarative eligibility conditions,
 * role/slot incompatibilities, delegation/validity, four-eyes and decision
 * rights. Assignments never widen outside their owning object/workspace.
 */
final class RoleSlotService
{
    public const ALLOWED = 'allowed';
    public const DENIED_UNKNOWN_SLOT = 'denied_role_slot_unknown';
    public const DENIED_OBJECT_MISMATCH = 'denied_role_slot_object_mismatch';
    public const DENIED_WORKSPACE_MISMATCH = 'denied_role_slot_workspace_mismatch';
    public const DENIED_NOT_ASSIGNED = 'denied_role_slot_not_assigned';
    public const DENIED_INELIGIBLE = 'denied_role_slot_ineligible';
    public const DENIED_INCOMPATIBLE = 'denied_role_slot_incompatible';
    public const DENIED_UNDERSTAFFED = 'denied_role_slot_understaffed';
    public const DENIED_OVERSTAFFED = 'denied_role_slot_overstaffed';
    public const DENIED_EXPIRED = 'denied_role_slot_expired';
    public const DENIED_DELEGATION = 'denied_role_slot_delegation';
    public const DENIED_DECISION_RIGHT = 'denied_role_slot_decision_right';
    public const DENIED_FOUR_EYES = 'denied_role_slot_four_eyes';
    public const DENIED_INVALID_ASSIGNMENT = 'denied_role_slot_invalid_assignment';
    public const DENIED_DEFAULT = 'denied_role_slot_default';

    /** @var callable|null */
    private readonly mixed $clock;

    public function __construct(
        private readonly AppModelRegistry $models,
        private readonly AttributeRegistry $attributes,
        private readonly PolicyConditionEvaluator $conditions,
        private readonly ?CapabilityRegistry $capabilities = null,
        ?callable $clock = null,
    ) {
        $this->clock = $clock;
    }

    /** @return array<string,RoleSlotDefinition> */
    public function definitions(): array
    {
        return $this->models->roleSlots();
    }

    public function definition(string $slotId): ?RoleSlotDefinition
    {
        return $this->definitions()[trim($slotId)] ?? null;
    }

    /**
     * Validate a contextual assignment write (object/workspace/tenant/occupant/
     * eligibility/incompatibility/delegation/validity bounds).
     *
     * @param array<int, RoleSlotAssignmentDTO|array<string,mixed>> $existingAssignments
     */
    public function validateAssignment(RoleSlotAssignmentDTO|array $raw, EvaluationContext $context, array $existingAssignments = []): RoleSlotAssignmentDTO
    {
        try {
            $assignment = $raw instanceof RoleSlotAssignmentDTO ? $raw : RoleSlotAssignmentDTO::fromArray($raw);
        } catch (Throwable $e) {
            throw new RuntimeException('Invalid role-slot assignment: ' . $e->getMessage(), 0, $e);
        }
        $slot = $this->definition($assignment->slotId);
        if ($slot === null) {
            throw new RuntimeException('Unknown role slot: ' . $assignment->slotId);
        }
        $this->assertContextMatches($slot, $assignment, $context);
        if ($context->actorId() !== $assignment->principalId) {
            throw new RuntimeException('Role-slot assignment eligibility must be evaluated for the assigned principal.');
        }
        if (!in_array($assignment->principalKind, $slot->allowedPrincipalKinds, true) || $assignment->principalKind !== $context->actorKind()) {
            throw new RuntimeException('Principal kind is not allowed for role slot ' . $slot->id . '.');
        }
        $now = $this->now();
        if (!$assignment->active) {
            throw new RuntimeException('Role-slot assignment is inactive.');
        }
        if ($assignment->validUntil !== null && $now > new DateTimeImmutable($assignment->validUntil)) {
            throw new RuntimeException('Role-slot assignment validity has expired.');
        }
        $this->assertEligibility($slot, $context);
        $normalized = $this->normalizeAssignments($existingAssignments);
        if ($normalized['invalid']) {
            throw new RuntimeException('Existing role-slot assignments contain invalid entries.');
        }
        $tenantAssignments = array_values(array_filter($normalized['assignments'], static fn (RoleSlotAssignmentDTO $a): bool => $a->tenantId === $assignment->tenantId));
        $active = $this->activeAssignmentsFor($assignment->slotId, $assignment->objectType, $assignment->objectId, $tenantAssignments, $now);
        foreach ($active as $other) {
            if ($other->principalId === $assignment->principalId && ($assignment->id === '' || $other->id === '' || $other->id !== $assignment->id)) {
                throw new RuntimeException('Principal already occupies role slot ' . $slot->id . ' on this object.');
            }
        }
        if (count($active) >= $slot->maxOccupants) {
            throw new RuntimeException('Role slot ' . $slot->id . ' already has the maximum number of occupants.');
        }
        $this->assertIncompatibilities($slot, $assignment, $context, $tenantAssignments, $now);
        $this->assertDelegation($slot, $assignment);
        return $assignment->id !== ''
            ? $assignment
            : new RoleSlotAssignmentDTO(
                tenantId: $assignment->tenantId,
                slotId: $assignment->slotId,
                objectType: $assignment->objectType,
                objectId: $assignment->objectId,
                principalId: $assignment->principalId,
                principalKind: $assignment->principalKind,
                validFrom: $assignment->validFrom,
                validUntil: $assignment->validUntil,
                delegatedFrom: $assignment->delegatedFrom,
                workspaceId: $assignment->workspaceId,
                active: $assignment->active,
                metadata: $assignment->metadata,
                id: Ids::new('rsa'),
            );
    }

    /**
     * Evaluate a decision right held by a contextual role slot in this exact
     * object/workspace context.
     *
     * @param array<int, RoleSlotAssignmentDTO|array<string,mixed>> $assignments
     * @param array<string,mixed> $options optional slot_id restriction
     */
    public function evaluateDecisionRight(EvaluationContext $context, string $decisionRight, array $assignments = [], array $options = []): PolicyDecisionResult
    {
        $decisionRight = trim($decisionRight);
        $fingerprint = $context->fingerprint();
        $baseDeps = [
            new DependencyDefinition('principal', $context->actorId()),
            new DependencyDefinition('context', $context->tenantId . ':' . $fingerprint, true, $fingerprint),
        ];
        $objectType = $context->objectType();
        $objectId = $context->objectId();
        if ($decisionRight === '' || $objectType === null || $objectId === null) {
            return $this->deny(self::DENIED_DECISION_RIGHT, $baseDeps, $fingerprint);
        }
        $normalized = $this->normalizeAssignments($assignments);
        if ($normalized['invalid']) {
            return $this->deny(self::DENIED_INVALID_ASSIGNMENT, $baseDeps, $fingerprint);
        }
        $normalized['assignments'] = array_values(array_filter($normalized['assignments'], static fn (RoleSlotAssignmentDTO $a): bool => $a->tenantId === $context->tenantId));
        $slotFilter = isset($options['slot_id']) && is_string($options['slot_id']) ? trim($options['slot_id']) : '';
        if ($slotFilter !== '' && $this->definition($slotFilter) === null) {
            return $this->deny(self::DENIED_UNKNOWN_SLOT, $baseDeps, $fingerprint);
        }
        $candidateSlots = [];
        foreach ($this->definitions() as $slot) {
            if ($slotFilter !== '' && $slot->id !== $slotFilter) {
                continue;
            }
            if ($slot->objectType !== $objectType) {
                continue;
            }
            if ($this->slotHasDecisionRight($slot, $decisionRight)) {
                $candidateSlots[] = $slot;
            }
        }
        if ($candidateSlots === []) {
            return $this->deny(self::DENIED_DECISION_RIGHT, $baseDeps, $fingerprint, ['decisionRight' => $decisionRight]);
        }
        $now = $this->now();
        $reasons = [];
        foreach ($candidateSlots as $slot) {
            $deps = $baseDeps;
            $deps[] = new DependencyDefinition('role_slot', $slot->id);
            $deps[] = new DependencyDefinition('object', $objectType . ':' . $objectId);
            if (!$this->workspaceMatches($context, $slot->workspaceScope)) {
                $reasons[self::DENIED_WORKSPACE_MISMATCH] = true;
                continue;
            }
            $slotAssignments = $this->assignmentsFor($slot->id, $objectType, $objectId, $normalized['assignments']);
            $activeAssignments = $this->activeAssignmentsFor($slot->id, $objectType, $objectId, $normalized['assignments'], $now);
            if (count($activeAssignments) < $slot->minOccupants) {
                $reasons[self::DENIED_UNDERSTAFFED] = true;
                continue;
            }
            if (count($activeAssignments) > $slot->maxOccupants) {
                $reasons[self::DENIED_OVERSTAFFED] = true;
                continue;
            }
            $matching = [];
            $hadExpired = false;
            foreach ($slotAssignments as $assignment) {
                if ($assignment->principalId !== $context->actorId() || $assignment->principalKind !== $context->actorKind()) {
                    continue;
                }
                if (!$assignment->isActiveAt($now)) {
                    $hadExpired = true;
                    continue;
                }
                $matching[] = $assignment;
            }
            if ($matching === []) {
                $reasons[$hadExpired ? self::DENIED_EXPIRED : self::DENIED_NOT_ASSIGNED] = true;
                continue;
            }
            if (!in_array($context->actorKind(), $slot->allowedPrincipalKinds, true)) {
                $reasons[self::DENIED_INELIGIBLE] = true;
                continue;
            }
            $eligible = $this->eligibilityPasses($slot, $context);
            if (!$eligible) {
                $reasons[self::DENIED_INELIGIBLE] = true;
                continue;
            }
            foreach ($matching as $assignment) {
                if ($assignment->workspaceId !== null && $context->workspaceId() !== $assignment->workspaceId) {
                    $reasons[self::DENIED_WORKSPACE_MISMATCH] = true;
                    continue;
                }
                if (!$this->delegationValid($slot, $assignment)) {
                    $reasons[self::DENIED_DELEGATION] = true;
                    continue;
                }
                if (!$this->incompatibilitiesAllow($slot, $assignment, $context, $normalized['assignments'], $now)) {
                    $reasons[self::DENIED_INCOMPATIBLE] = true;
                    continue;
                }
                if ($this->fourEyesBlocks($slot, $context, $decisionRight)) {
                    $reasons[self::DENIED_FOUR_EYES] = true;
                    continue;
                }
                try {
                    $obligations = $this->obligationsFrom($slot->metadata);
                } catch (Throwable) {
                    $reasons[self::DENIED_INELIGIBLE] = true;
                    continue;
                }
                if ($assignment->validUntil !== null) {
                    $deps[] = new DependencyDefinition('time', 'until:' . $assignment->validUntil);
                }
                $metadata = [
                    'slotId' => $slot->id,
                    'objectType' => $objectType,
                    'objectId' => $objectId,
                    'principalId' => $context->actorId(),
                    'decisionRight' => $decisionRight,
                ];
                return new PolicyDecisionResult(
                    allowed: true,
                    reason: self::ALLOWED,
                    obligations: $obligations,
                    dependencies: $this->uniqueDependencies($deps),
                    policyVersion: isset($slot->metadata['version']) && is_scalar($slot->metadata['version']) ? (string) $slot->metadata['version'] : null,
                    rolePackVersion: null,
                    contextFingerprint: $fingerprint,
                    metadata: $metadata,
                    explanation: [
                        'stage' => 'role_slot',
                        'slotId' => $slot->id,
                        'occupants' => count($activeAssignments),
                        'principalKind' => $context->actorKind(),
                    ],
                );
            }
        }
        return $this->deny($this->pickDenialReason($reasons), $baseDeps, $fingerprint, ['decisionRight' => $decisionRight]);
    }

    /**
     * @param array<int, RoleSlotAssignmentDTO|array<string,mixed>> $assignments
     * @return array{slotId:string,objectType:string,objectId:string,count:int,min:int,max:int,withinBounds:bool}
     */
    public function occupancy(string $slotId, string $objectType, string $objectId, array $assignments, ?DateTimeImmutable $now = null): array
    {
        $slot = $this->definition($slotId);
        if ($slot === null) {
            throw new RuntimeException('Unknown role slot: ' . $slotId);
        }
        $normalized = $this->normalizeAssignments($assignments);
        $count = count($this->activeAssignmentsFor($slotId, $objectType, $objectId, $normalized['assignments'], $now ?? $this->now()));
        return [
            'slotId' => $slotId,
            'objectType' => $objectType,
            'objectId' => $objectId,
            'count' => $count,
            'min' => $slot->minOccupants,
            'max' => $slot->maxOccupants,
            'withinBounds' => $count >= $slot->minOccupants && $count <= $slot->maxOccupants,
        ];
    }

    private function assertContextMatches(RoleSlotDefinition $slot, RoleSlotAssignmentDTO $assignment, EvaluationContext $context): void
    {
        if ($assignment->tenantId !== $context->tenantId) {
            throw new RuntimeException('Role-slot assignment tenant does not match the evaluation context.');
        }
        if ($context->objectType() !== $assignment->objectType || $context->objectId() !== $assignment->objectId) {
            throw new RuntimeException('Role-slot assignment must match the owning object context.');
        }
        if ($slot->objectType !== $assignment->objectType) {
            throw new RuntimeException('Role-slot assignment object type does not match slot definition.');
        }
        if (!$this->workspaceMatches($context, $slot->workspaceScope)) {
            throw new RuntimeException('Role-slot assignment does not match the slot workspace scope.');
        }
        if ($assignment->workspaceId !== null && $context->workspaceId() !== $assignment->workspaceId) {
            throw new RuntimeException('Role-slot assignment workspace does not match the evaluation context.');
        }
    }

    private function assertEligibility(RoleSlotDefinition $slot, EvaluationContext $context): void
    {
        if (!$this->eligibilityPasses($slot, $context)) {
            throw new RuntimeException('Principal is not eligible for role slot ' . $slot->id . ' in this context.');
        }
    }

    private function eligibilityPasses(RoleSlotDefinition $slot, EvaluationContext $context): bool
    {
        return $this->conditions->evaluateAll($slot->eligibility, $context);
    }

    private function assertDelegation(RoleSlotDefinition $slot, RoleSlotAssignmentDTO $assignment): void
    {
        if (!$this->delegationValid($slot, $assignment)) {
            throw new RuntimeException('Role-slot delegation is not allowed or exceeds bounds for ' . $slot->id . '.');
        }
    }

    private function delegationValid(RoleSlotDefinition $slot, RoleSlotAssignmentDTO $assignment): bool
    {
        if ($assignment->delegatedFrom === null) {
            return true;
        }
        if (!$slot->delegable || $assignment->delegatedFrom === $assignment->principalId) {
            return false;
        }
        $depth = isset($assignment->metadata['delegationDepth']) && is_numeric($assignment->metadata['delegationDepth'])
            ? (int) $assignment->metadata['delegationDepth']
            : 1;
        return $depth >= 1 && $depth <= $slot->maxDelegationDepth;
    }

    /** @param array<int,RoleSlotAssignmentDTO> $existing */
    private function assertIncompatibilities(RoleSlotDefinition $slot, RoleSlotAssignmentDTO $assignment, EvaluationContext $context, array $existing, DateTimeImmutable $now): void
    {
        if (!$this->incompatibilitiesAllow($slot, $assignment, $context, $existing, $now)) {
            throw new RuntimeException('Role-slot assignment violates an incompatibility/separation-of-duties rule for ' . $slot->id . '.');
        }
    }

    /** @param array<int,RoleSlotAssignmentDTO> $existing */
    private function incompatibilitiesAllow(RoleSlotDefinition $slot, RoleSlotAssignmentDTO $assignment, EvaluationContext $context, array $existing, DateTimeImmutable $now): bool
    {
        $roles = [];
        foreach (is_array($context->actor['roles'] ?? null) ? $context->actor['roles'] : [] as $roleId) {
            if (is_string($roleId) && trim($roleId) !== '') {
                $roles[trim($roleId)] = true;
            }
        }
        foreach ($slot->incompatibleWith as $incompatible) {
            if (isset($roles[$incompatible])) {
                return false;
            }
            if ($this->definition($incompatible) !== null) {
                foreach ($this->activeAssignmentsFor($incompatible, $assignment->objectType, $assignment->objectId, $existing, $now) as $other) {
                    if ($other->principalId === $assignment->principalId && $other->slotId !== $slot->id) {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    private function fourEyesBlocks(RoleSlotDefinition $slot, EvaluationContext $context, string $decisionRight): bool
    {
        $requesterId = is_string($context->workflow['requester_id'] ?? null) ? trim((string) $context->workflow['requester_id']) : '';
        $approvalState = strtolower(trim((string) ($context->workflow['state'] ?? '')));
        if (in_array($approvalState, ['approved', 'completed', 'complete'], true)) {
            return false;
        }
        if ($requesterId === '' || $requesterId !== $context->actorId()) {
            return false;
        }
        $slotFourEyes = (bool) ($slot->metadata['four_eyes'] ?? $slot->metadata['requireFourEyes'] ?? false);
        $workflowFourEyes = (bool) ($context->workflow['four_eyes_required'] ?? false);
        $approvalDecision = preg_match('/(approve|approval|decide|decision|stage_gate|sign_off)/i', $decisionRight) === 1
            || preg_match('/(approve|approval|decide|decision|stage_gate|sign_off)/i', (string) $context->capability()) === 1;
        return ($slotFourEyes || $workflowFourEyes) && $approvalDecision;
    }

    private function slotHasDecisionRight(RoleSlotDefinition $slot, string $decisionRight): bool
    {
        $wanted = $this->canonicalCapability($decisionRight);
        foreach ($slot->decisionRights as $right) {
            if ($right === $decisionRight || $this->canonicalCapability($right) === $wanted) {
                return true;
            }
        }
        return false;
    }

    private function canonicalCapability(string $capability): string
    {
        $capability = trim($capability);
        if ($capability === '') {
            return '';
        }
        return $this->capabilities !== null ? $this->capabilities->resolveAlias($capability) : $capability;
    }

    private function workspaceMatches(EvaluationContext $context, ?string $workspaceScope): bool
    {
        if ($workspaceScope === null || trim($workspaceScope) === '') {
            return true;
        }
        $scope = trim($workspaceScope);
        if ($context->workspaceType() === $scope || $context->workspaceId() === $scope) {
            return true;
        }
        $path = is_array($context->app['object_path'] ?? null) ? $context->app['object_path'] : [];
        return in_array($scope, $path, true);
    }

    /** @param array<int,RoleSlotAssignmentDTO|array<string,mixed>> $assignments @return array{assignments:array<int,RoleSlotAssignmentDTO>,invalid:bool} */
    private function normalizeAssignments(array $assignments): array
    {
        $out = [];
        $invalid = false;
        foreach ($assignments as $raw) {
            try {
                if ($raw instanceof RoleSlotAssignmentDTO) {
                    $out[] = $raw;
                } elseif (is_array($raw)) {
                    $out[] = RoleSlotAssignmentDTO::fromArray($raw);
                } else {
                    $invalid = true;
                }
            } catch (Throwable) {
                $invalid = true;
            }
        }
        return ['assignments' => $out, 'invalid' => $invalid];
    }

    /** @param array<int,RoleSlotAssignmentDTO> $assignments @return RoleSlotAssignmentDTO[] */
    private function assignmentsFor(string $slotId, string $objectType, string $objectId, array $assignments): array
    {
        return array_values(array_filter($assignments, static fn (RoleSlotAssignmentDTO $a): bool =>
            $a->slotId === $slotId && $a->objectType === $objectType && $a->objectId === $objectId
        ));
    }

    /** @param array<int,RoleSlotAssignmentDTO> $assignments @return RoleSlotAssignmentDTO[] */
    private function activeAssignmentsFor(string $slotId, string $objectType, string $objectId, array $assignments, DateTimeImmutable $now): array
    {
        return array_values(array_filter($this->assignmentsFor($slotId, $objectType, $objectId, $assignments), static fn (RoleSlotAssignmentDTO $a): bool => $a->isActiveAt($now)));
    }

    /** @param array<string,mixed> $metadata @return PolicyObligation[] */
    private function obligationsFrom(array $metadata): array
    {
        $out = [];
        $rawList = $metadata['obligations'] ?? [];
        if (!is_array($rawList)) {
            throw new RuntimeException('Invalid role-slot obligation metadata.');
        }
        foreach ($rawList as $raw) {
            $out[] = $raw instanceof PolicyObligation ? $raw : PolicyObligation::fromArray($raw);
        }
        return $out;
    }

    /** @param array<string,true> $reasons */
    private function pickDenialReason(array $reasons): string
    {
        foreach ([
            self::DENIED_INVALID_ASSIGNMENT,
            self::DENIED_WORKSPACE_MISMATCH,
            self::DENIED_EXPIRED,
            self::DENIED_DELEGATION,
            self::DENIED_INCOMPATIBLE,
            self::DENIED_FOUR_EYES,
            self::DENIED_INELIGIBLE,
            self::DENIED_OVERSTAFFED,
            self::DENIED_UNDERSTAFFED,
            self::DENIED_NOT_ASSIGNED,
            self::DENIED_UNKNOWN_SLOT,
            self::DENIED_OBJECT_MISMATCH,
            self::DENIED_DECISION_RIGHT,
        ] as $reason) {
            if (isset($reasons[$reason])) {
                return $reason;
            }
        }
        return self::DENIED_DEFAULT;
    }

    private function now(): DateTimeImmutable
    {
        $value = $this->clock !== null ? ($this->clock)() : Dates::now();
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }
        try {
            return new DateTimeImmutable((string) $value);
        } catch (Throwable) {
            return new DateTimeImmutable('now', new \DateTimeZone('UTC'));
        }
    }

    /** @param DependencyDefinition[] $deps @return DependencyDefinition[] */
    private function uniqueDependencies(array $deps): array
    {
        $out = [];
        $seen = [];
        foreach ($deps as $dep) {
            $key = $dep->type . '|' . $dep->key . '|' . (string) $dep->version;
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $dep;
            }
        }
        return $out;
    }

    /** @param DependencyDefinition[] $deps @param array<string,mixed> $metadata */
    private function deny(string $reason, array $deps, string $fingerprint, array $metadata = []): PolicyDecisionResult
    {
        return new PolicyDecisionResult(
            allowed: false,
            reason: $reason,
            obligations: [],
            dependencies: $this->uniqueDependencies($deps),
            policyVersion: null,
            rolePackVersion: null,
            contextFingerprint: $fingerprint,
            metadata: $metadata,
            explanation: ['stage' => 'role_slot', 'reason' => $reason],
        );
    }
}
