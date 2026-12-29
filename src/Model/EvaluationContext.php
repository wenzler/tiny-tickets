<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Versioned evaluation context envelope shared by capability RBAC, declarative
 * conditions, role slots, typed hooks and obligations. Context is assembled by
 * validated standard/app providers; audit snapshots expose identifiers and the
 * fingerprint only, never raw attribute/object values or secrets.
 */
final class EvaluationContext
{
    public const SCHEMA = 'tiny-tickets-evaluation-context-v1';
    public const VERSION = 1;
    public const ACTOR_KINDS = ['user', 'service_account', 'delegated_app', 'actorless_provider'];
    public const SECTIONS = ['actor', 'teams', 'app', 'object', 'operation', 'workflow', 'environment', 'scope'];

    /** @param array<string,mixed> $actor @param array<string,mixed> $teams @param array<string,mixed> $app @param array<string,mixed> $object @param array<string,mixed> $operation @param array<string,mixed> $workflow @param array<string,mixed> $environment @param array<string,mixed> $scope @param array<string,mixed> $attributes @param array<string,string[]> $relations @param string[] $providerIds @param array<string,mixed> $metadata */
    public function __construct(
        public readonly string $tenantId,
        public readonly array $actor,
        public readonly array $teams = [],
        public readonly array $app = [],
        public readonly array $object = [],
        public readonly array $operation = [],
        public readonly array $workflow = [],
        public readonly array $environment = [],
        public readonly array $scope = [],
        public readonly array $attributes = [],
        public readonly array $relations = [],
        public readonly array $providerIds = [],
        public readonly array $metadata = [],
    ) {
        if (trim($tenantId) === '') {
            throw new InvalidArgumentException('EvaluationContext requires tenantId.');
        }
        $actorId = isset($actor['id']) && is_scalar($actor['id']) ? trim((string) $actor['id']) : '';
        if ($actorId === '') {
            throw new InvalidArgumentException('EvaluationContext requires actor.id.');
        }
        $kind = strtolower(trim((string) ($actor['kind'] ?? '')));
        if (!in_array($kind, self::ACTOR_KINDS, true)) {
            throw new InvalidArgumentException('EvaluationContext actor.kind is invalid: ' . $kind);
        }
        foreach (['object', 'workflow', 'environment', 'teams', 'app', 'operation'] as $sectionName) {
            $this->assertNoForeignTenant($this->{$sectionName}, $tenantId, $sectionName);
        }
        foreach ($attributes as $id => $value) {
            if (!is_string($id) || trim($id) === '') {
                throw new InvalidArgumentException('EvaluationContext attribute ids must be non-empty strings.');
            }
        }
    }

    /** @param array<string,mixed> $data */
    public static function fromArray(array $data): self
    {
        $tenantId = trim((string) ($data['tenantId'] ?? $data['tenant_id'] ?? ''));
        $actor = is_array($data['actor'] ?? null) ? $data['actor'] : [];
        $actor['id'] = isset($actor['id']) && is_scalar($actor['id']) ? trim((string) $actor['id']) : '';
        $actor['kind'] = strtolower(trim((string) ($actor['kind'] ?? 'user')));
        $actor['roles'] = self::stringList($actor['roles'] ?? []);
        $actor['token_abilities'] = array_key_exists('token_abilities', $actor) && $actor['token_abilities'] !== null
            ? self::stringList($actor['token_abilities'])
            : null;
        $actor['actorless'] = (bool) ($actor['actorless'] ?? false);
        $relations = [];
        foreach (is_array($data['relations'] ?? null) ? $data['relations'] : [] as $id => $value) {
            if (!is_string($id) || trim($id) === '') {
                throw new InvalidArgumentException('EvaluationContext relation ids must be non-empty strings.');
            }
            if (is_string($value)) {
                $value = [$value];
            }
            if (!is_array($value)) {
                throw new InvalidArgumentException('EvaluationContext relation values must be lists of ids: ' . $id);
            }
            $relations[trim($id)] = self::stringList($value);
        }
        $scope = is_array($data['scope'] ?? null) ? $data['scope'] : [];
        foreach (['team_ids', 'team_subtree_ids', 'owner_ids', 'consuming_team_ids'] as $key) {
            if (isset($scope[$key])) {
                $scope[$key] = self::stringList($scope[$key]);
            }
        }
        return new self(
            tenantId: $tenantId,
            actor: $actor,
            teams: is_array($data['teams'] ?? null) ? $data['teams'] : [],
            app: is_array($data['app'] ?? null) ? $data['app'] : [],
            object: is_array($data['object'] ?? null) ? $data['object'] : [],
            operation: is_array($data['operation'] ?? null) ? $data['operation'] : [],
            workflow: is_array($data['workflow'] ?? null) ? $data['workflow'] : [],
            environment: is_array($data['environment'] ?? null) ? $data['environment'] : [],
            scope: $scope,
            attributes: is_array($data['attributes'] ?? null) ? $data['attributes'] : [],
            relations: $relations,
            providerIds: self::stringList($data['providerIds'] ?? $data['provider_ids'] ?? []),
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    public function actorId(): string
    {
        return (string) ($this->actor['id'] ?? '');
    }

    public function actorKind(): string
    {
        return strtolower((string) ($this->actor['kind'] ?? 'user'));
    }

    public function objectType(): ?string
    {
        $value = $this->object['type'] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function objectId(): ?string
    {
        $value = $this->object['id'] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function capability(): ?string
    {
        $value = $this->operation['capability'] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function operationName(): string
    {
        $value = $this->operation['name'] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : 'read';
    }

    public function workspaceId(): ?string
    {
        $value = $this->app['workspace_id'] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function workspaceType(): ?string
    {
        $value = $this->app['workspace_type'] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function activeTeamId(): ?string
    {
        $value = $this->teams['active_team_id'] ?? null;
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function isReadOnly(): bool
    {
        return (bool) ($this->environment['read_only'] ?? false);
    }

    public function hasAttribute(string $id): bool
    {
        return array_key_exists($id, $this->attributes);
    }

    public function attribute(string $id, mixed $default = null): mixed
    {
        return array_key_exists($id, $this->attributes) ? $this->attributes[$id] : $default;
    }

    /** @return string[] */
    public function relation(string $id): array
    {
        return $this->relations[$id] ?? [];
    }

    public function hasRelation(string $id): bool
    {
        return array_key_exists($id, $this->relations) && $this->relations[$id] !== [];
    }

    public function section(string $name): array
    {
        return match ($name) {
            'actor', 'teams', 'app', 'object', 'operation', 'workflow', 'environment', 'scope' => $this->{$name},
            default => [],
        };
    }

    /** Resolve a bounded reference token such as $actor.id or $object.owner_team_id. */
    public function reference(string $path, mixed $default = null): mixed
    {
        $path = ltrim(trim($path), '$');
        if ($path === '') {
            return $default;
        }
        $parts = explode('.', $path);
        $section = array_shift($parts);
        $value = $this->section((string) $section);
        foreach ($parts as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }

    /**
     * Scope context consumed by CapabilityRbacService. All scope arrays are
     * derived from validated providers/target context, never raw caller input.
     *
     * @return array<string,mixed>
     */
    public function capabilityScopeContext(): array
    {
        $out = [];
        $scopeType = $this->scope['type'] ?? null;
        $scopeId = $this->scope['id'] ?? null;
        if (is_string($scopeType) && trim($scopeType) !== '') {
            $out['scopeType'] = trim($scopeType);
        }
        if (is_string($scopeId) && trim($scopeId) !== '') {
            $out['scopeId'] = trim($scopeId);
        }
        $teamIds = $this->scope['team_ids'] ?? $this->teams['team_ids'] ?? $this->teams['teamIds'] ?? [];
        $teamSubtreeIds = $this->scope['team_subtree_ids'] ?? $this->teams['team_subtree_ids'] ?? $this->teams['teamSubtreeIds'] ?? [];
        $ownerIds = $this->scope['owner_ids'] ?? [];
        if ($ownerIds === [] && isset($this->object['owner_id']) && is_scalar($this->object['owner_id']) && trim((string) $this->object['owner_id']) !== '') {
            $ownerIds = [trim((string) $this->object['owner_id'])];
        }
        $consumingIds = $this->scope['consuming_team_ids']
            ?? $this->teams['consuming_team_ids']
            ?? $this->teams['consumingTeamIds']
            ?? ($this->object['shared_team_ids'] ?? []);
        if (is_array($teamIds) && $teamIds !== []) {
            $out['teamIds'] = array_values(array_map('strval', $teamIds));
        }
        if (is_array($teamSubtreeIds) && $teamSubtreeIds !== []) {
            $out['teamSubtreeIds'] = array_values(array_map('strval', $teamSubtreeIds));
            $out['team_subtreeIds'] = $out['teamSubtreeIds'];
        }
        if (is_array($ownerIds) && $ownerIds !== []) {
            $out['ownerIds'] = array_values(array_map('strval', $ownerIds));
        }
        if (is_array($consumingIds) && $consumingIds !== []) {
            $out['consumingTeamIds'] = array_values(array_map('strval', $consumingIds));
            $out['consuming_teamIds'] = $out['consumingTeamIds'];
        }
        return $out;
    }

    public function fingerprint(): string
    {
        $payload = [
            'schema' => self::SCHEMA,
            'version' => self::VERSION,
            'tenantId' => $this->tenantId,
            'actor' => $this->actor,
            'teams' => $this->teams,
            'app' => $this->app,
            'object' => $this->object,
            'operation' => $this->operation,
            'workflow' => $this->workflow,
            'environment' => $this->environment,
            'scope' => $this->scope,
            'attributes' => $this->attributes,
            'relations' => $this->relations,
            'providerIds' => $this->providerIds,
        ];
        $canonical = self::canonicalize($payload);
        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Stable cache/projection fingerprint excluding wall-clock values; TTL and
     * validity-window expiry bound time-dependent decisions.
     */
    public function cacheFingerprint(): string
    {
        $environment = $this->environment;
        unset($environment['now']);
        $attributes = $this->attributes;
        unset($attributes['core.attr.environment.now']);
        $payload = [
            'schema' => self::SCHEMA,
            'version' => self::VERSION,
            'tenantId' => $this->tenantId,
            'actor' => $this->actor,
            'teams' => $this->teams,
            'app' => $this->app,
            'object' => $this->object,
            'operation' => $this->operation,
            'workflow' => $this->workflow,
            'environment' => $environment,
            'scope' => $this->scope,
            'attributes' => $attributes,
            'relations' => $this->relations,
            'providerIds' => $this->providerIds,
        ];
        return hash('sha256', (string) json_encode(self::canonicalize($payload), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** @return array<string,mixed> */
    public function auditSnapshot(): array
    {
        $attributeIds = array_keys($this->attributes);
        sort($attributeIds, SORT_STRING);
        $relationIds = array_keys($this->relations);
        sort($relationIds, SORT_STRING);
        return [
            'schema' => self::SCHEMA,
            'version' => self::VERSION,
            'tenantId' => $this->tenantId,
            'fingerprint' => $this->fingerprint(),
            'actor' => [
                'id' => $this->actorId(),
                'kind' => $this->actorKind(),
                'actorless' => (bool) ($this->actor['actorless'] ?? false),
                'calling_app' => $this->actor['calling_app'] ?? null,
                'credential_id' => $this->actor['credential_id'] ?? null,
                'on_behalf_of' => $this->actor['on_behalf_of'] ?? null,
                'token_restricted' => (bool) ($this->actor['token_restricted'] ?? false),
            ],
            'teams' => [
                'active_team_id' => $this->activeTeamId(),
                'member_team_ids' => $this->stringList($this->teams['member_team_ids'] ?? []),
                'manager_team_ids' => $this->stringList($this->teams['manager_team_ids'] ?? []),
                'managed_team_ids' => $this->stringList($this->teams['managed_team_ids'] ?? []),
                'managed_subtree_ids' => $this->stringList($this->teams['managed_subtree_ids'] ?? []),
                'team_ids' => $this->stringList($this->teams['team_ids'] ?? []),
            ],
            'app' => [
                'app_id' => $this->app['app_id'] ?? null,
                'enabled' => (bool) ($this->app['enabled'] ?? false),
                'workspace_id' => $this->workspaceId(),
                'workspace_type' => $this->workspaceType(),
            ],
            'object' => [
                'type' => $this->objectType(),
                'id' => $this->objectId(),
                'state' => $this->object['state'] ?? null,
                'version' => $this->object['version'] ?? null,
                'owner_id' => $this->object['owner_id'] ?? null,
                'owner_team_id' => $this->object['owner_team_id'] ?? null,
                'scope' => $this->object['scope'] ?? null,
            ],
            'operation' => [
                'name' => $this->operationName(),
                'capability' => $this->capability(),
                'http_method' => $this->operation['http_method'] ?? null,
                'scope_type' => $this->scope['type'] ?? null,
                'scope_id' => $this->scope['id'] ?? null,
            ],
            'workflow' => [
                'approval_id' => $this->workflow['approval_id'] ?? null,
                'step_id' => $this->workflow['step_id'] ?? null,
                'state' => $this->workflow['state'] ?? null,
                'role_slot_id' => $this->workflow['role_slot_id'] ?? null,
                'requester_id' => $this->workflow['requester_id'] ?? null,
                'approver_id' => $this->workflow['approver_id'] ?? null,
                'four_eyes_required' => (bool) ($this->workflow['four_eyes_required'] ?? false),
                'self_approval' => (bool) ($this->workflow['self_approval'] ?? false),
                'delegated_from' => $this->workflow['delegated_from'] ?? null,
            ],
            'environment' => [
                'read_only' => $this->isReadOnly(),
                'timezone' => $this->environment['timezone'] ?? null,
                'now' => $this->environment['now'] ?? null,
                'app_enabled' => (bool) ($this->environment['app_enabled'] ?? ($this->app['enabled'] ?? false)),
            ],
            'provider_ids' => $this->providerIds,
            'attribute_ids' => $attributeIds,
            'relation_ids' => $relationIds,
        ];
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'version' => self::VERSION,
            'tenantId' => $this->tenantId,
            'fingerprint' => $this->fingerprint(),
            'actor' => $this->actor,
            'teams' => $this->teams,
            'app' => $this->app,
            'object' => $this->object,
            'operation' => $this->operation,
            'workflow' => $this->workflow,
            'environment' => $this->environment,
            'scope' => $this->scope,
            'attributes' => $this->attributes,
            'relations' => $this->relations,
            'providerIds' => $this->providerIds,
            'metadata' => $this->metadata,
        ];
    }

    /** @param array<mixed> $value */
    private function assertNoForeignTenant(array $value, string $tenantId, string $path): void
    {
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array($key, ['tenantId', 'tenant_id'], true) && is_string($item) && trim($item) !== '' && trim($item) !== $tenantId) {
                throw new InvalidArgumentException('EvaluationContext section ' . $path . ' contains cross-tenant data.');
            }
            if (is_array($item)) {
                $this->assertNoForeignTenant($item, $tenantId, $path . '.' . (string) $key);
            }
        }
    }

    /** @return string[] */
    private static function stringList(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $id = trim((string) $item);
                if (!in_array($id, $out, true)) {
                    $out[] = $id;
                }
            }
        }
        return $out;
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonicalize($item), $value);
        }
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = self::canonicalize($item);
        }
        return $out;
    }
}
