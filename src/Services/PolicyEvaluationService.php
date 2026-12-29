<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use Throwable;
use TinyTickets\Contracts\PolicyHookInterface;
use TinyTickets\Model\DependencyDefinition;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\PolicyCondition;
use TinyTickets\Model\PolicyDecisionResult;
use TinyTickets\Model\PolicyObligation;

/**
 * One context-aware policy evaluation entry point: capability RBAC over
 * EvaluationContext, declarative conditions, contextual role-slot decision
 * rights, typed domain hooks and standard obligations with explicit precedence
 * and dependency extraction. Hooks/conditions can only narrow allowed
 * decisions; malformed contracts fail closed.
 */
final class PolicyEvaluationService
{
    public const ALLOWED = 'allowed';
    public const DENIED_CONDITION = 'denied_condition';
    public const DENIED_HOOK = 'denied_hook';
    public const DENIED_HOOK_CONTRACT = 'denied_hook_contract';
    public const DENIED_OBLIGATION = 'denied_by_obligation';
    public const DENIED_READ_ONLY = 'denied_read_only';
    public const DENIED_ACTOR_KIND = 'denied_actor_kind';
    public const DENIED_WRITE_FIELDS = 'denied_write_fields';
    public const DENIED_FOUR_EYES = 'denied_four_eyes';
    public const DENIED_INVALID_OBLIGATION = 'denied_invalid_obligation';
    public const DENIED_INVALID_CONDITION = 'denied_invalid_condition';
    public const DENIED_DEFAULT = 'denied_default';

    public function __construct(
        private readonly CapabilityRbacService $rbac,
        private readonly AttributeRegistry $attributes,
        private readonly PolicyConditionEvaluator $conditions,
        private readonly RoleSlotService $roleSlots,
        private readonly ?AppModelRegistry $models = null,
        private readonly ?FieldAccessService $fields = null,
        ?callable $clock = null,
    ) {
        unset($clock);
    }

    /**
     * @param array<int, \TinyTickets\Dto\CapabilityAssignmentDTO|array<string,mixed>> $capabilityAssignments
     * @param array<string,mixed> $options conditions, obligations, decision_right, role_slot_assignments, slot_id, hook
     */
    public function evaluate(EvaluationContext $context, string $capabilityId, array $capabilityAssignments = [], array $options = []): PolicyDecisionResult
    {
        $fingerprint = $context->fingerprint();
        $contextDep = new DependencyDefinition('context', $context->tenantId . ':' . $fingerprint, true, $fingerprint);
        $rbac = $this->rbac->evaluateInContext($context, $capabilityId, $capabilityAssignments);
        if (!$rbac->allowed) {
            return new PolicyDecisionResult(
                allowed: false,
                reason: $rbac->reason,
                obligations: $rbac->obligations,
                dependencies: $this->uniqueDependencies(array_merge($rbac->dependencies, [$contextDep])),
                policyVersion: $rbac->policyVersion,
                rolePackVersion: $rbac->rolePackVersion,
                contextFingerprint: $fingerprint,
                metadata: $rbac->metadata,
                explanation: ['stage' => 'capability', 'rbacReason' => $rbac->reason],
            );
        }
        $deps = array_merge($rbac->dependencies, [$contextDep]);
        $obligations = $rbac->obligations;
        $explanation = [
            'stage' => 'complete',
            'capability' => $capabilityId,
            'stages' => ['capability' => 'allowed'],
        ];

        // Declarative bounded conditions over typed attributes/relations.
        $rawConditions = $options['conditions'] ?? [];
        $conditions = [];
        try {
            foreach (is_array($rawConditions) ? $rawConditions : [] as $rawCondition) {
                $condition = $rawCondition instanceof PolicyCondition ? $rawCondition : PolicyCondition::fromArray($rawCondition);
                $conditions[] = $condition;
                $deps = array_merge($deps, $this->conditions->dependencies($condition));
            }
        } catch (Throwable) {
            return $this->deny(self::DENIED_INVALID_CONDITION, $deps, $fingerprint, $explanation + ['condition' => 'invalid']);
        }
        if ($conditions !== []) {
            if (!$this->conditions->evaluateAll($conditions, $context)) {
                return $this->deny(self::DENIED_CONDITION, $deps, $fingerprint, $explanation + ['condition' => 'failed']);
            }
            $explanation['stages']['conditions'] = 'satisfied';
        }

        // Contextual role-slot decision right.
        $decisionRight = isset($options['decision_right']) && is_string($options['decision_right']) ? trim($options['decision_right']) : '';
        if ($decisionRight !== '') {
            $slotAssignments = is_array($options['role_slot_assignments'] ?? null) ? $options['role_slot_assignments'] : [];
            $slotOptions = [];
            if (isset($options['slot_id']) && is_string($options['slot_id'])) {
                $slotOptions['slot_id'] = $options['slot_id'];
            }
            $slotResult = $this->roleSlots->evaluateDecisionRight($context, $decisionRight, $slotAssignments, $slotOptions);
            $deps = array_merge($deps, $slotResult->dependencies);
            if (!$slotResult->allowed) {
                return $this->deny($slotResult->reason, $deps, $fingerprint, $explanation + ['stage' => 'role_slot', 'slot' => $slotResult->metadata]);
            }
            $obligations = array_merge($obligations, $slotResult->obligations);
            $explanation['stages']['role_slot'] = 'allowed';
            $explanation['slot'] = $slotResult->metadata;
        }

        // Typed domain hook: may deny or add obligations; never widens authority.
        $hook = $options['hook'] ?? null;
        if ($hook !== null) {
            if (!$hook instanceof PolicyHookInterface) {
                return $this->deny(self::DENIED_HOOK_CONTRACT, $deps, $fingerprint, $explanation + ['hook' => 'invalid']);
            }
            $contractError = $this->validateHookContract($hook);
            if ($contractError !== null) {
                return $this->deny(self::DENIED_HOOK_CONTRACT, $deps, $fingerprint, $explanation + ['hook' => $contractError]);
            }
            $deps = array_merge($deps, $this->hookDependencies($hook));
            try {
                $hookResult = $hook->evaluate($context, $options);
            } catch (Throwable) {
                return $this->deny(self::DENIED_HOOK, $deps, $fingerprint, $explanation + ['hook' => 'failed']);
            }
            $allowed = false;
            $hookReason = self::DENIED_HOOK;
            $hookObligations = [];
            $hookMetadata = [];
            if (is_bool($hookResult)) {
                $allowed = $hookResult;
            } elseif (is_array($hookResult)) {
                $allowed = !empty($hookResult['allowed']);
                if (isset($hookResult['reason']) && is_string($hookResult['reason']) && preg_match('/^[a-z][a-z0-9_.-]{1,127}$/', trim($hookResult['reason'])) === 1) {
                    $hookReason = trim($hookResult['reason']);
                }
                $rawHookObligations = is_array($hookResult['obligations'] ?? null) ? $hookResult['obligations'] : [];
                try {
                    foreach ($rawHookObligations as $rawObligation) {
                        $hookObligations[] = $rawObligation instanceof PolicyObligation ? $rawObligation : PolicyObligation::fromArray($rawObligation);
                    }
                } catch (Throwable) {
                    return $this->deny(self::DENIED_INVALID_OBLIGATION, $deps, $fingerprint, $explanation + ['hook' => 'invalid_obligation']);
                }
                $hookMetadata = is_array($hookResult['metadata'] ?? null) ? $hookResult['metadata'] : [];
            } else {
                return $this->deny(self::DENIED_HOOK_CONTRACT, $deps, $fingerprint, $explanation + ['hook' => 'invalid_result']);
            }
            if (!$allowed) {
                return $this->deny($hookReason, $deps, $fingerprint, $explanation + ['stage' => 'hook', 'hook' => $hook->id()], [], $hookMetadata);
            }
            $obligations = array_merge($obligations, $hookObligations);
            $explanation['stages']['hook'] = 'allowed';
            $explanation['hook'] = $hook->id();
        }

        // Standard obligations + precedence.
        $rawObligations = is_array($options['obligations'] ?? null) ? $options['obligations'] : [];
        try {
            foreach ($rawObligations as $rawObligation) {
                $obligations[] = $rawObligation instanceof PolicyObligation ? $rawObligation : PolicyObligation::fromArray($rawObligation);
            }
        } catch (Throwable) {
            return $this->deny(self::DENIED_INVALID_OBLIGATION, $deps, $fingerprint, $explanation + ['obligations' => 'invalid']);
        }
        $obligationDecision = $this->applyObligations($obligations, $context, $explanation);
        if ($obligationDecision !== null) {
            return new PolicyDecisionResult(
                allowed: false,
                reason: $obligationDecision,
                obligations: $obligations,
                dependencies: $this->uniqueDependencies($deps),
                policyVersion: $rbac->policyVersion,
                rolePackVersion: $rbac->rolePackVersion,
                contextFingerprint: $fingerprint,
                metadata: array_merge($rbac->metadata, ['obligationTypes' => array_map(static fn (PolicyObligation $o): string => $o->type, $obligations)]),
                explanation: $explanation + ['obligations' => array_map(static fn (PolicyObligation $o): string => $o->type, $obligations)],
            );
        }
        $obligationTypes = array_map(static fn (PolicyObligation $o): string => $o->type, $obligations);
        $explanation['obligations'] = $obligationTypes;
        return new PolicyDecisionResult(
            allowed: true,
            reason: self::ALLOWED,
            obligations: $obligations,
            dependencies: $this->uniqueDependencies($deps),
            policyVersion: $rbac->policyVersion,
            rolePackVersion: $rbac->rolePackVersion,
            contextFingerprint: $fingerprint,
            metadata: array_merge($rbac->metadata, ['obligationTypes' => $obligationTypes]),
            explanation: $explanation,
        );
    }

    private function validateHookContract(PolicyHookInterface $hook): ?string
    {
        if (trim($hook->id()) === '') {
            return 'missing_id';
        }
        foreach ($hook->attributes() as $attributeId) {
            if (!is_string($attributeId) || !$this->attributes->has($attributeId)) {
                return 'unknown_attribute:' . (string) $attributeId;
            }
        }
        $knownRelations = $this->models?->relations() ?? [];
        foreach ($hook->relations() as $relationId) {
            if (!is_string($relationId) || trim($relationId) === '') {
                return 'invalid_relation';
            }
            if (!str_starts_with($relationId, 'core.rel.') && $this->models !== null && !isset($knownRelations[$relationId])) {
                return 'unknown_relation:' . $relationId;
            }
            if ($this->models === null && preg_match('/^[A-Za-z0-9_.:-]+$/', $relationId) !== 1) {
                return 'invalid_relation:' . $relationId;
            }
        }
        return null;
    }

    /** @return DependencyDefinition[] */
    private function hookDependencies(PolicyHookInterface $hook): array
    {
        $deps = [];
        foreach ($hook->attributes() as $attributeId) {
            $deps[] = new DependencyDefinition('attribute', (string) $attributeId);
        }
        foreach ($hook->relations() as $relationId) {
            $deps[] = new DependencyDefinition('relation', (string) $relationId);
        }
        return $deps;
    }

    /** @param PolicyObligation[] $obligations @param array<string,mixed> $explanation */
    private function applyObligations(array $obligations, EvaluationContext $context, array &$explanation): ?string
    {
        $operation = $context->operationName();
        $mutating = !$this->isReadOperation($operation) && !$this->isReadOperation((string) $context->capability());
        $requestedFields = [];
        foreach (is_array($context->operation['fields'] ?? null) ? $context->operation['fields'] : [] as $field) {
            if (is_string($field) && trim($field) !== '') {
                $requestedFields[] = trim($field);
            }
        }
        if (is_array($context->operation['input'] ?? null)) {
            foreach (array_keys($context->operation['input']) as $key) {
                if (is_string($key) && trim($key) !== '') {
                    $requestedFields[] = trim($key);
                }
            }
        }
        $requestedFields = array_values(array_unique($requestedFields));
        foreach ($obligations as $obligation) {
            if ($obligation->type === 'deny') {
                $explanation['deniedObligation'] = 'deny';
                return self::DENIED_OBLIGATION;
            }
            if ($obligation->type === 'actor_kind_restriction'
                && $obligation->actorKinds !== []
                && !in_array($context->actorKind(), $obligation->actorKinds, true)) {
                $explanation['deniedObligation'] = 'actor_kind_restriction';
                return self::DENIED_ACTOR_KIND;
            }
            if ($obligation->type === 'read_only' && $mutating) {
                $explanation['deniedObligation'] = 'read_only';
                return self::DENIED_READ_ONLY;
            }
            if ($obligation->type === 'deny_write_fields' && $mutating && $obligation->fields !== [] && $requestedFields !== []
                && array_intersect($obligation->fields, $requestedFields) !== []) {
                $explanation['deniedObligation'] = 'deny_write_fields';
                return self::DENIED_WRITE_FIELDS;
            }
            if ($obligation->type === 'four_eyes') {
                $requester = is_string($context->workflow['requester_id'] ?? null) ? trim((string) $context->workflow['requester_id']) : '';
                $approvalAction = preg_match('/(approve|approval|decide|decision|stage_gate|sign_off)/i', $operation . ' ' . (string) $context->capability()) === 1;
                $approvalState = strtolower(trim((string) ($context->workflow['state'] ?? '')));
                $approvalSatisfied = in_array($approvalState, ['approved', 'completed', 'complete'], true);
                if (!$approvalSatisfied && $requester !== '' && $requester === $context->actorId() && $approvalAction && (bool) ($context->workflow['four_eyes_required'] ?? false)) {
                    $explanation['deniedObligation'] = 'four_eyes';
                    return self::DENIED_FOUR_EYES;
                }
            }
        }
        return null;
    }

    private function isReadOperation(string $operation): bool
    {
        $operation = strtolower(trim($operation));
        if ($operation === '') {
            return true;
        }
        foreach (['read', 'list', 'view', 'search', 'count', 'export', 'download', 'reference', 'consume', 'get'] as $token) {
            if (str_contains($operation, $token)) {
                return true;
            }
        }
        foreach (['primary', 'none'] as $suffix) {
            if (str_ends_with($operation, '.' . $suffix)) {
                return true;
            }
        }
        return false;
    }

    /** @param DependencyDefinition[] $deps @param array<string,mixed> $explanation @param array<string,mixed> $metadata */
    private function deny(string $reason, array $deps, string $fingerprint, array $explanation, array $obligations = [], array $metadata = []): PolicyDecisionResult
    {
        return new PolicyDecisionResult(
            allowed: false,
            reason: $reason,
            obligations: $obligations,
            dependencies: $this->uniqueDependencies($deps),
            policyVersion: null,
            rolePackVersion: null,
            contextFingerprint: $fingerprint,
            metadata: $metadata,
            explanation: $explanation + ['reason' => $reason],
        );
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
}
