<?php

declare(strict_types=1);

namespace TinyTickets\Resources;

/** Declarative scoped resource metadata for reusable CRUD/query/policy helpers. */
final class ScopedResourceDefinition
{
    public const SCOPE_KINDS = ['platform', 'tenant', 'owner', 'queue', 'ci', 'project', 'drawer', 'team', 'team_subtree', 'consuming_team', 'service', 'resource'];
    private const SCOPE_FIELD_DEFAULTS = [
        'owner' => ['ownerId', 'assigneeId', 'createdById', 'requestedById', 'uploadedById'],
        'queue' => ['queueId', 'groupId', 'supportGroupId'],
        'ci' => ['assetId', 'ciId', 'assetIds', 'ciIds'],
        'project' => ['projectId', 'projectIds'],
        'drawer' => ['drawerId', 'drawerIds'],
        'team' => ['teamId', 'teamIds', 'ownerTeamId'],
        'team_subtree' => ['teamId', 'ownerTeamId'],
        'consuming_team' => ['sharedWith', 'sharedWithTeams', 'consumingTeamIds', 'consumingTeams'],
        'service' => ['serviceId', 'serviceIds'],
        'resource' => ['resourceId', 'resourceIds'],
    ];

    /**
     * @param string[] $operations
     * @param array<string,string|string[]> $permissions operation => permission(s)
     * @param string[] $scopeKinds
     * @param array<string,string[]> $scopeFields scope kind => candidate object fields
     * @param array<string,string|callable> $filters filter name => field path or closure(row,value,ctx): bool
     * @param array<string,string|callable> $sorts sort key => field path or closure(row): mixed
     * @param string[] $searchFields
     * @param array<string,mixed> $metadata
     */
    public function __construct(
        public readonly string $id,
        public readonly string $entityType,
        public readonly ?string $policyType = null,
        public readonly string $appId = 'tiny_tickets',
        public readonly array $operations = ['read', 'update', 'delete'],
        public readonly array $permissions = [],
        public readonly array $scopeKinds = ['tenant'],
        public readonly array $scopeFields = [],
        public readonly array $filters = [],
        public readonly array $sorts = [],
        public readonly string $defaultSort = 'updatedAt',
        public readonly string $defaultOrder = 'desc',
        public readonly int $defaultLimit = 25,
        public readonly int $maxLimit = 100,
        public readonly string $idField = 'id',
        public readonly string $tenantField = 'tenantId',
        public readonly string $versionField = 'version',
        public readonly array $searchFields = ['title', 'name', 'reference'],
        public readonly ?\Closure $objectBuilder = null,
        public readonly ?\Closure $loader = null,
        public readonly array $metadata = [],
        /** @var array<string, \TinyTickets\Model\RelationDefinition> scope kind => bounded relation */
        public readonly array $scopeRelations = [],
    ) {
        if (trim($id) === '' || trim($entityType) === '') {
            throw new \InvalidArgumentException('Scoped resource requires an id and entity type.');
        }
        foreach ($scopeKinds as $kind) {
            if (!in_array($kind, self::SCOPE_KINDS, true) && preg_match('/^[a-z][a-z0-9_]{1,40}$/', $kind) !== 1) {
                throw new \InvalidArgumentException('Unsupported scope kind: ' . $kind);
            }
            if (!in_array($kind, self::SCOPE_KINDS, true) && !isset($scopeFields[$kind]) && !isset($scopeRelations[$kind])) {
                throw new \InvalidArgumentException('Custom scope kind ' . $kind . ' requires scopeFields or scopeRelations.');
            }
        }
        foreach ($scopeRelations as $kind => $relation) {
            if (!in_array($kind, $scopeKinds, true)) {
                throw new \InvalidArgumentException('Scope relation kind must be declared in scopeKinds: ' . $kind);
            }
            if (!$relation instanceof \TinyTickets\Model\RelationDefinition) {
                throw new \InvalidArgumentException('Scope relation for ' . $kind . ' must be a RelationDefinition.');
            }
        }
        if ($defaultLimit < 1 || $maxLimit < $defaultLimit) {
            throw new \InvalidArgumentException('Scoped resource pagination limits are invalid.');
        }
        if (!in_array($defaultOrder, ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException('Scoped resource default order must be asc or desc.');
        }
    }

    /** @return string[] */
    public function permissionsFor(string $operation): array
    {
        $value = $this->permissions[$operation] ?? [];
        $list = is_array($value) ? $value : [$value];
        return array_values(array_filter(array_map('strval', $list), static fn (string $p): bool => $p !== ''));
    }

    /** @return string[] */
    public function fieldsForScope(string $kind): array
    {
        if ($kind === 'tenant') {
            return [$this->tenantField];
        }
        return array_values($this->scopeFields[$kind] ?? self::SCOPE_FIELD_DEFAULTS[$kind] ?? []);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    public function objectFor(array $row): array
    {
        if ($this->objectBuilder !== null) {
            $object = ($this->objectBuilder)($row);
            return is_array($object) ? $object : $row;
        }
        return $row;
    }

    public function relationForScope(string $kind): ?\TinyTickets\Model\RelationDefinition
    {
        return $this->scopeRelations[$kind] ?? null;
    }

    /** @return array<string,string|callable> */
    public function allowedFilters(): array
    {
        $filters = $this->filters;
        if ($this->searchFields !== []) {
            $filters['search'] ??= 'search';
        }
        foreach (['parentType', 'parentId', 'status', 'assigneeId', 'groupId'] as $field) {
            if (array_key_exists($field, $this->filters) && is_array($this->filters[$field])) {
                $filters[$field] = $this->filters[$field];
            }
        }
        return $filters;
    }
}
