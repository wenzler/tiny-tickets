<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use Throwable;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CapabilityAssignmentDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Model\DependencyDefinition;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\PolicyDecisionResult;
use TinyTickets\Model\PolicyObligation;
use TinyTickets\Support\Dates;

/**
 * Scoped capability RBAC evaluator: principal + app-owned role + scope +
 * validity, with actor-kind restrictions, token-ability ceilings, app role
 * resolver ceilings, obligations and versioned dependency metadata.
 */
final class CapabilityRbacService
{
    public const ALLOWED = 'allowed';
    public const DENIED_UNKNOWN_CAPABILITY = 'denied_unknown_capability';
    public const DENIED_TOKEN_ABILITY = 'denied_token_ability';
    public const DENIED_ACTOR_KIND = 'denied_actor_kind';
    public const DENIED_TENANT_MISMATCH = 'denied_tenant_mismatch';
    public const DENIED_UNKNOWN_ROLE = 'denied_unknown_role';
    public const DENIED_ROLE_PACK_VERSION_MISMATCH = 'denied_role_pack_version_mismatch';
    public const DENIED_ASSIGNMENT_INACTIVE = 'denied_assignment_inactive';
    public const DENIED_ASSIGNMENT_INVALID = 'denied_assignment_invalid';
    public const DENIED_SCOPE_MISMATCH = 'denied_scope_mismatch';
    public const DENIED_RESOLVER_INVALID = 'denied_resolver_invalid';
    public const DENIED_CAPABILITY_NOT_GRANTED = 'denied_capability_not_granted';
    public const DENIED_INVALID_OBLIGATION = 'denied_invalid_obligation';
    public const DENIED_NO_MATCHING_ASSIGNMENT = 'denied_no_matching_assignment';
    public const DENIED_DEFAULT = 'denied_default';
    public const TENANT_BOUND_SCOPES = ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'project', 'drawer', 'queue', 'ci', 'service', 'resource'];

    /** @var callable|null */
    private readonly mixed $clock;

    public function __construct(
        private readonly CapabilityRegistry $capabilities,
        private readonly RolePackRegistry $rolePacks,
        ?callable $clock = null,
    ) {
        $this->clock = $clock;
    }

    /**
     * @param array<int, CapabilityAssignmentDTO|array<string,mixed>> $assignments
     * @param array<string,mixed> $context
     */
    public function evaluate(AuthContextDTO $ctx, string $capabilityId, array $assignments, array $context = [], ?string $fingerprintOverride = null): PolicyDecisionResult
    {
        $capabilityId = trim($capabilityId);
        $fingerprint = $fingerprintOverride ?? $this->contextFingerprint($ctx, $context);
        $actorId = $this->actorIdentity($ctx);
        $actorKind = $this->principalKind($ctx);
        $baseDeps = [new DependencyDefinition('principal', $actorId !== '' ? $actorId : 'anonymous')];

        $capability = $this->capabilities->get($capabilityId);
        if ($capability === null) {
            $baseDeps[] = new DependencyDefinition('policy', $capabilityId);
            return $this->deny(self::DENIED_UNKNOWN_CAPABILITY, $baseDeps, null, $fingerprint);
        }
        $canonicalCapability = $capability->id;
        $baseDeps[] = new DependencyDefinition('policy', $canonicalCapability, true, isset($capability->metadata['version']) ? (string) $capability->metadata['version'] : null);
        $tokenAllowed = false;
        foreach (array_merge([$capabilityId, $canonicalCapability], $capability->aliases) as $tokenAbilityId) {
            if ($ctx->tokenAllows((string) $tokenAbilityId)) {
                $tokenAllowed = true;
                break;
            }
        }
        if (!$tokenAllowed) {
            return $this->deny(self::DENIED_TOKEN_ABILITY, $baseDeps, null, $fingerprint);
        }
        if ($capability->actorKinds !== [] && !in_array($actorKind, $capability->actorKinds, true)) {
            return $this->deny(self::DENIED_ACTOR_KIND, $baseDeps, null, $fingerprint);
        }
        if ($capability->scopeKinds !== [] && !$this->scopeKindsOverlap($capability->scopeKinds, $context)) {
            return $this->deny(self::DENIED_SCOPE_MISMATCH, $baseDeps, null, $fingerprint, ['capabilityScopes' => $capability->scopeKinds]);
        }

        $normalized = $this->normalizeAssignments($assignments);
        if ($normalized['invalid']) {
            return $this->deny(self::DENIED_ASSIGNMENT_INVALID, $baseDeps, null, $fingerprint);
        }
        $now = $this->now();
        $reasons = [];
        $matchedPrincipal = false;
        foreach ($normalized['assignments'] as $assignment) {
            if ($assignment->principalId !== $actorId) {
                continue;
            }
            $matchedPrincipal = true;
            if ($assignment->principalKind !== $actorKind) {
                $reasons[self::DENIED_ACTOR_KIND] = true;
                continue;
            }
            if (in_array($assignment->scopeType, self::TENANT_BOUND_SCOPES, true)
                && ($assignment->tenantId === null || trim($assignment->tenantId) === '')) {
                $reasons[self::DENIED_ASSIGNMENT_INVALID] = true;
                continue;
            }
            if ($assignment->tenantId !== null && $assignment->tenantId !== '' && $assignment->tenantId !== $ctx->tenant->id) {
                $reasons[self::DENIED_TENANT_MISMATCH] = true;
                continue;
            }
            if (!$assignment->isActiveAt($now)) {
                $reasons[self::DENIED_ASSIGNMENT_INACTIVE] = true;
                continue;
            }
            $record = $this->rolePacks->roleRecord($assignment->roleId);
            if ($record === null) {
                $reasons[self::DENIED_UNKNOWN_ROLE] = true;
                continue;
            }
            if ($assignment->rolePackVersion !== null && $assignment->rolePackVersion !== $record['version']) {
                $reasons[self::DENIED_ROLE_PACK_VERSION_MISMATCH] = true;
                continue;
            }
            $role = $record['role'];
            if (!in_array($actorKind, $role->allowedActorKinds, true)) {
                $reasons[self::DENIED_ACTOR_KIND] = true;
                continue;
            }
            if ($role->allowedScopes !== [] && !in_array($assignment->scopeType, $role->allowedScopes, true)) {
                $reasons[self::DENIED_SCOPE_MISMATCH] = true;
                continue;
            }
            if ($capability->scopeKinds !== [] && !in_array($assignment->scopeType, $capability->scopeKinds, true)) {
                $reasons[self::DENIED_SCOPE_MISMATCH] = true;
                continue;
            }
            if (!$this->scopeMatches($assignment, $ctx, $context)) {
                $reasons[self::DENIED_SCOPE_MISMATCH] = true;
                continue;
            }
            try {
                $resolved = $this->rolePacks->resolveCapabilities($assignment, $ctx, $context);
            } catch (Throwable) {
                $reasons[self::DENIED_RESOLVER_INVALID] = true;
                continue;
            }
            $effective = $this->capabilities->effectiveCapabilities($resolved);
            if (!in_array($canonicalCapability, $effective, true)) {
                $reasons[self::DENIED_CAPABILITY_NOT_GRANTED] = true;
                continue;
            }
            try {
                $obligations = $this->obligationsFrom($role->metadata, $assignment->metadata);
            } catch (Throwable) {
                $reasons[self::DENIED_INVALID_OBLIGATION] = true;
                continue;
            }
            $deps = $baseDeps;
            $deps[] = new DependencyDefinition('role', $role->id);
            $deps[] = new DependencyDefinition('role_pack', $record['packId'], true, $record['version']);
            $deps[] = new DependencyDefinition('context', $this->scopeDependencyKey($assignment, $ctx, $context));
            if ($assignment->validUntil !== null) {
                $deps[] = new DependencyDefinition('time', 'until:' . $assignment->validUntil);
            }
            $deps = $this->uniqueDependencies($deps);
            $metadata = array_merge($capability->metadata, $role->metadata, $assignment->metadata);
            unset($metadata['obligations']);
            $metadata['capabilityId'] = $capability->id;
            $metadata['roleId'] = $role->id;
            $metadata['assignmentScopeType'] = $assignment->scopeType;
            $metadata['assignmentScopeId'] = $assignment->scopeId;
            return new PolicyDecisionResult(
                allowed: true,
                reason: self::ALLOWED,
                obligations: $obligations,
                dependencies: $deps,
                policyVersion: isset($capability->metadata['version']) ? (string) $capability->metadata['version'] : null,
                rolePackVersion: $record['version'],
                contextFingerprint: $fingerprint,
                metadata: $metadata,
            );
        }

        $reason = $this->pickDenialReason($reasons, $matchedPrincipal);
        return $this->deny($reason, $baseDeps, null, $fingerprint);
    }

    /**
     * Evaluate a capability against a validated EvaluationContext. A sanitized
     * AuthContext view is built from validated actor/tenant fields (no secrets)
     * and the context's target-aware scope sets drive scope matching.
     *
     * @param array<int, CapabilityAssignmentDTO|array<string,mixed>> $assignments
     */
    public function evaluateInContext(EvaluationContext $context, string $capabilityId, array $assignments = []): PolicyDecisionResult
    {
        $ctx = $this->authContextFromEvaluationContext($context);
        return $this->evaluate($ctx, $capabilityId, $assignments, $context->capabilityScopeContext(), $context->fingerprint());
    }

    /** @param array<int, CapabilityAssignmentDTO|array<string,mixed>> $assignments @param array<string,mixed> $context */
    public function allows(AuthContextDTO $ctx, string $capabilityId, array $assignments, array $context = []): bool
    {
        return $this->evaluate($ctx, $capabilityId, $assignments, $context)->allowed;
    }

    /**
     * Evaluate the effective capability set for a principal in one context.
     * Every capability still passes the same scoped assignment, actor-kind,
     * token-ability, role-resolver and capability-scope checks as evaluate().
     *
     * @param array<int, CapabilityAssignmentDTO|array<string,mixed>> $assignments
     * @param array<string,mixed> $context
     * @return string[] sorted canonical capability ids
     */
    public function effectiveCapabilities(AuthContextDTO $ctx, array $assignments, array $context = []): array
    {
        $normalized = $this->normalizeAssignments($assignments);
        if ($normalized['invalid']) {
            return [];
        }
        $actorId = $this->actorIdentity($ctx);
        $candidates = [];
        foreach ($normalized['assignments'] as $assignment) {
            if ($assignment->principalId !== $actorId) {
                continue;
            }
            $record = $this->rolePacks->roleRecord($assignment->roleId);
            if ($record === null) {
                continue;
            }
            foreach ($record['role']->capabilities as $capabilityId) {
                foreach ($this->capabilities->effectiveCapabilities([$capabilityId]) as $expanded) {
                    $candidates[$expanded] = true;
                }
            }
        }
        $out = [];
        foreach (array_keys($candidates) as $capabilityId) {
            if ($this->evaluate($ctx, (string) $capabilityId, $normalized['assignments'], $context)->allowed) {
                $out[] = (string) $capabilityId;
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    private function authContextFromEvaluationContext(EvaluationContext $context): AuthContextDTO
    {
        $actor = $context->actor;
        $kind = $context->actorKind();
        $id = $context->actorId();
        $tenant = new TenantDTO(
            id: $context->tenantId,
            name: (string) ($context->attributes['core.attr.tenant.name'] ?? $context->tenantId),
            slug: $context->tenantId,
            supportEmail: null,
            timezone: (string) ($context->environment['timezone'] ?? 'UTC'),
            brandColor: '#4f8cff',
            createdAt: '',
            updatedAt: '',
        );
        $tokenAbilities = array_key_exists('token_abilities', $actor) && is_array($actor['token_abilities'])
            ? array_values(array_map('strval', $actor['token_abilities']))
            : null;
        $roles = is_array($actor['roles'] ?? null) ? array_values(array_map('strval', $actor['roles'])) : [];
        if ($kind === 'actorless_provider') {
            return new AuthContextDTO(
                user: null,
                tenant: $tenant,
                permissions: [],
                tokenAbilities: $tokenAbilities,
                callingApp: is_string($actor['calling_app'] ?? null) ? $actor['calling_app'] : null,
                appScopes: is_array($actor['app_scopes'] ?? null) ? array_values(array_map('strval', $actor['app_scopes'])) : null,
                actorType: 'app',
                credentialId: is_string($actor['credential_id'] ?? null) && $actor['credential_id'] !== '' ? $actor['credential_id'] : $id,
                actorLabel: $id,
                actorless: true,
            );
        }
        $service = $kind === 'service_account';
        $user = new UserDTO(
            id: $id,
            tenantId: $context->tenantId,
            name: $id,
            email: $id,
            title: '',
            passwordHash: '',
            roles: $roles,
            groupIds: [],
            active: true,
            createdAt: '',
            updatedAt: '',
            accountType: $service ? 'service' : 'person',
            apiOnly: $service,
        );
        $callingApp = $kind === 'delegated_app'
            ? (is_string($actor['calling_app'] ?? null) && $actor['calling_app'] !== '' ? $actor['calling_app'] : 'delegated_app')
            : null;
        return new AuthContextDTO(
            user: $user,
            tenant: $tenant,
            permissions: array_merge($roles, [$context->capability() ?? '']),
            tokenAbilities: $tokenAbilities,
            callingApp: $callingApp,
            appScopes: is_array($actor['app_scopes'] ?? null) ? array_values(array_map('strval', $actor['app_scopes'])) : null,
            actorType: $service ? 'service_principal' : (string) ($actor['actor_type'] ?? 'user'),
            credentialId: is_string($actor['credential_id'] ?? null) ? $actor['credential_id'] : null,
            actorless: false,
        );
    }

    public function principalKind(AuthContextDTO $ctx): string
    {
        if ($ctx->isActorless() || $ctx->user === null) {
            return 'actorless_provider';
        }
        if ($ctx->user->accountType === 'service' || $ctx->actorType === 'service_principal') {
            return 'service_account';
        }
        if ($ctx->callingApp !== null && $ctx->callingApp !== '') {
            return 'delegated_app';
        }
        return 'user';
    }

    public function actorIdentity(AuthContextDTO $ctx): string
    {
        if ($ctx->user !== null) {
            return $ctx->user->id;
        }
        if ($ctx->credentialId !== null && $ctx->credentialId !== '') {
            return $ctx->credentialId;
        }
        if ($ctx->actorLabel !== null && $ctx->actorLabel !== '') {
            return $ctx->actorLabel;
        }
        return $ctx->callingApp ?? '';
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

    /** @param array<int, CapabilityAssignmentDTO|array<string,mixed>> $assignments @return array{assignments:array<int,CapabilityAssignmentDTO>,invalid:bool} */
    private function normalizeAssignments(array $assignments): array
    {
        $out = [];
        $invalid = false;
        foreach ($assignments as $raw) {
            try {
                if ($raw instanceof CapabilityAssignmentDTO) {
                    $out[] = $raw;
                } elseif (is_array($raw)) {
                    $out[] = CapabilityAssignmentDTO::fromArray($raw);
                } else {
                    $invalid = true;
                }
            } catch (Throwable) {
                $invalid = true;
            }
        }
        return ['assignments' => $out, 'invalid' => $invalid];
    }

    /** @param string[] $capabilityScopes @param array<string,mixed> $context */
    private function scopeKindsOverlap(array $capabilityScopes, array $context): bool
    {
        $scope = $this->contextScope($context);
        if (in_array($scope['type'], $capabilityScopes, true)) {
            return true;
        }
        foreach (array_keys($scope['ids']) as $type) {
            if (in_array($type, $capabilityScopes, true)) {
                return true;
            }
        }
        if ($scope['type'] !== 'platform' && $scope['type'] !== 'global' && in_array('tenant', $capabilityScopes, true)) {
            return true;
        }
        return false;
    }

    /** @param array<string,mixed> $context @return array{type:string,id:?string,explicit:bool,ids:array<string,string[]>} */
    private function contextScope(array $context): array
    {
        $type = strtolower(trim((string) ($context['scopeType'] ?? '')));
        $id = isset($context['scopeId']) && is_scalar($context['scopeId']) ? trim((string) $context['scopeId']) : null;
        if ($id === '') {
            $id = null;
        }
        $explicit = $type !== '' || $id !== null;
        $ids = [];
        $rawScopeIds = is_array($context['scopeIds'] ?? null) ? $context['scopeIds'] : [];
        foreach ($rawScopeIds as $key => $value) {
            if (is_string($key)) {
                $k = strtolower(trim($key));
                $list = [];
                foreach (is_array($value) ? $value : [$value] as $item) {
                    if (is_scalar($item) && trim((string) $item) !== '') {
                        $list[] = trim((string) $item);
                    }
                }
                if ($list !== []) {
                    $ids[$k] = array_values(array_unique($list));
                }
            }
        }
        foreach (CapabilityRegistry::STANDARD_SCOPES as $scopeType) {
            $key = $scopeType . 'Ids';
            if (is_array($context[$key] ?? null)) {
                $list = [];
                foreach ($context[$key] as $item) {
                    if (is_scalar($item) && trim((string) $item) !== '') {
                        $list[] = trim((string) $item);
                    }
                }
                if ($list !== []) {
                    $ids[$scopeType] = array_values(array_unique(array_merge($ids[$scopeType] ?? [], $list)));
                }
            }
            $singleKey = $scopeType === 'team' ? 'teamId' : ($scopeType === 'owner' ? 'ownerId' : ($scopeType === 'consuming_team' ? 'consumingTeamId' : $scopeType . 'Id'));
            if (isset($context[$singleKey]) && is_scalar($context[$singleKey]) && trim((string) $context[$singleKey]) !== '') {
                $ids[$scopeType] = array_values(array_unique(array_merge($ids[$scopeType] ?? [], [trim((string) $context[$singleKey])])));
            }
        }
        if ($type === '' && $id === null && $ids !== []) {
            $first = array_key_first($ids);
            $type = (string) $first;
        }
        if ($type === '') {
            $type = 'tenant';
        }
        return ['type' => $type, 'id' => $id, 'explicit' => $explicit || $ids !== [], 'ids' => $ids];
    }

    /** @param array<string,mixed> $context */
    private function scopeMatches(CapabilityAssignmentDTO $assignment, AuthContextDTO $ctx, array $context): bool
    {
        $scope = $this->contextScope($context);
        $aType = $assignment->scopeType;
        $aId = $assignment->scopeId;
        if ($aType === 'global') {
            return $scope['type'] === 'global';
        }
        if ($aType === 'platform') {
            return $scope['type'] === 'platform';
        }
        if ($scope['type'] === 'platform' || $scope['type'] === 'global') {
            return false;
        }
        if ($aType === 'tenant' || $aType === 'all_tenants') {
            if ($aType === 'tenant' && $aId !== null && $aId !== '' && $aId !== $ctx->tenant->id) {
                return false;
            }
            return true;
        }
        if ($aId === null || $aId === '') {
            return false;
        }
        if (isset($scope['ids'][$aType]) && in_array($aId, $scope['ids'][$aType], true)) {
            return true;
        }
        if ($scope['type'] === $aType) {
            return $scope['id'] !== null && $scope['id'] !== '' && $scope['id'] === $aId;
        }
        return false;
    }

    /** @param array<string,mixed> $context */
    private function scopeDependencyKey(CapabilityAssignmentDTO $assignment, AuthContextDTO $ctx, array $context): string
    {
        $scope = $this->contextScope($context);
        $id = $scope['id'] ?? null;
        if ($id === null && $scope['ids'] !== []) {
            $parts = [];
            foreach ($scope['ids'] as $type => $ids) {
                $parts[] = $type . ':' . implode(',', $ids);
            }
            $id = implode('|', $parts);
        }
        return $scope['type'] . ':' . ($id ?? $ctx->tenant->id);
    }

    /** @param array<string,mixed> $metadata @param array<string,mixed> $assignmentMetadata @return PolicyObligation[] */
    private function obligationsFrom(array $roleMetadata, array $assignmentMetadata): array
    {
        $obligations = [];
        foreach ([$roleMetadata['obligations'] ?? null, $assignmentMetadata['obligations'] ?? null] as $rawList) {
            if ($rawList === null) {
                continue;
            }
            if (!is_array($rawList)) {
                throw new \RuntimeException('Invalid obligation metadata.');
            }
            foreach ($rawList as $raw) {
                $obligations[] = $raw instanceof PolicyObligation ? $raw : PolicyObligation::fromArray($raw);
            }
        }
        return $obligations;
    }

    /** @param array<string,true> $reasons */
    private function pickDenialReason(array $reasons, bool $matchedPrincipal): string
    {
        $order = [
            self::DENIED_ASSIGNMENT_INVALID,
            self::DENIED_TENANT_MISMATCH,
            self::DENIED_ACTOR_KIND,
            self::DENIED_UNKNOWN_ROLE,
            self::DENIED_ROLE_PACK_VERSION_MISMATCH,
            self::DENIED_ASSIGNMENT_INACTIVE,
            self::DENIED_SCOPE_MISMATCH,
            self::DENIED_RESOLVER_INVALID,
            self::DENIED_INVALID_OBLIGATION,
            self::DENIED_CAPABILITY_NOT_GRANTED,
        ];
        foreach ($order as $reason) {
            if (isset($reasons[$reason])) {
                return $reason;
            }
        }
        return $matchedPrincipal ? self::DENIED_NO_MATCHING_ASSIGNMENT : self::DENIED_DEFAULT;
    }

    /** @param DependencyDefinition[] $deps @return DependencyDefinition[] */
    private function uniqueDependencies(array $deps): array
    {
        $out = [];
        $seen = [];
        foreach ($deps as $dep) {
            $key = $dep->type . '|' . $dep->key . '|' . (string) $dep->version;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $dep;
        }
        return $out;
    }

    /** @param DependencyDefinition[] $deps */
    private function deny(string $reason, array $deps, ?string $policyVersion, string $fingerprint, array $metadata = []): PolicyDecisionResult
    {
        return new PolicyDecisionResult(
            allowed: false,
            reason: $reason,
            obligations: [],
            dependencies: $this->uniqueDependencies($deps),
            policyVersion: $policyVersion,
            rolePackVersion: null,
            contextFingerprint: $fingerprint,
            metadata: $metadata,
        );
    }

    /** @param array<string,mixed> $context */
    private function contextFingerprint(AuthContextDTO $ctx, array $context): string
    {
        $payload = [
            'tenantId' => $ctx->tenant->id,
            'principalId' => $this->actorIdentity($ctx),
            'principalKind' => $this->principalKind($ctx),
            'context' => $context,
        ];
        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }
}
