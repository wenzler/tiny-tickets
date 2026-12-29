<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\AccessGrantRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AccessGrantDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * Reusable additive object access grants for tenant-scoped app objects.
 *
 * Generic CRUD/read methods are gated by the dedicated
 * `core:access_grants.manage` permission unless an app registers a domain
 * gate. Apps register validation callbacks for editable roles, principals,
 * ceilings and caps, and may register preview hooks for merge, inheritance
 * and ownership previews. Domain policy hooks can look grants up directly or
 * use aclHook() from AuthorizationPolicyContributorInterface descriptors.
 */
final class AccessGrantService
{
    public const PERMISSION = 'core:access_grants.manage';
    public const MAX_GRANTS_PER_OBJECT = 200;
    private const MAX_METADATA_BYTES = 4096;

    /** @var array<string, callable> */
    private array $validators = [];
    /** @var array<string, callable> */
    private array $gates = [];
    /** @var array<string, array<string, callable>> */
    private array $previewHooks = [];

    public function __construct(
        private readonly AccessGrantRepositoryInterface $repo,
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly bool $readOnly = false,
        private readonly ?AccessPrincipalMatcher $matcher = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?RelationResolverService $relations = null,
    ) {
    }

    public function matcher(): AccessPrincipalMatcher
    {
        return $this->matcher ?? new AccessPrincipalMatcher();
    }

    /** @param callable(array<string,mixed>,AuthContextDTO,array<string,mixed>): array<string,mixed>|null $validator */
    public function registerValidator(string $appId, string $objectType, callable $validator): void
    {
        $this->validators[$this->key($appId, $objectType)] = $validator;
    }

    /** @param callable(AuthContextDTO,string,?string,?AccessGrantDTO): bool $gate */
    public function registerGate(string $appId, string $objectType, callable $gate): void
    {
        $this->gates[$this->key($appId, $objectType)] = $gate;
    }

    /** @param array<string, callable> $hooks keys: filter, merge, extra */
    public function registerPreviewHooks(string $appId, string $objectType, array $hooks): void
    {
        $clean = [];
        foreach (['filter', 'merge', 'extra'] as $name) {
            if (isset($hooks[$name]) && is_callable($hooks[$name])) {
                $clean[$name] = $hooks[$name];
            }
        }
        $this->previewHooks[$this->key($appId, $objectType)] = $clean;
    }

    /** @return AccessGrantDTO[] */
    public function listForContext(AuthContextDTO $ctx, array $filters = []): array
    {
        $appId = trim((string) ($filters['appId'] ?? $filters['app'] ?? ''));
        $objectType = strtolower(trim((string) ($filters['objectType'] ?? $filters['type'] ?? '')));
        $objectId = trim((string) ($filters['objectId'] ?? $filters['object'] ?? ''));
        if ($objectId !== '' && $appId !== '' && $objectType !== '') {
            return $this->listForObject($ctx, $appId, $objectType, $objectId);
        }
        $this->assertGate($ctx, 'read', $appId, $objectType, $objectId !== '' ? $objectId : null);
        $out = [];
        foreach ($this->repo->forTenant($ctx->tenant->id) as $grant) {
            if ($appId !== '' && $grant->appId !== $appId) {
                continue;
            }
            if ($objectType !== '' && $grant->objectType !== $objectType) {
                continue;
            }
            if ($objectId !== '' && $grant->objectId !== $objectId) {
                continue;
            }
            $out[] = $grant;
        }
        return $out;
    }

    /** @return AccessGrantDTO[] */
    public function listForObject(AuthContextDTO $ctx, string $appId, string $objectType, string $objectId): array
    {
        $appId = trim($appId);
        $objectType = strtolower(trim($objectType));
        $objectId = trim($objectId);
        if ($appId === '' || $objectType === '' || $objectId === '') {
            throw HttpException::validation(['objectId' => 'Provide the app, object type and object id to read access grants.']);
        }
        $this->assertGate($ctx, 'read', $appId, $objectType, $objectId);
        return $this->repo->forObject($ctx->tenant->id, $appId, $objectType, $objectId);
    }

    public function getGrant(AuthContextDTO $ctx, string $id): AccessGrantDTO
    {
        $grant = $this->repo->find($ctx->tenant->id, trim($id));
        if ($grant === null) {
            throw HttpException::notFound('Access grant not found.');
        }
        $this->assertGate($ctx, 'read', $grant->appId, $grant->objectType, $grant->objectId, $grant);
        return $grant;
    }

    /** @param array<string, mixed> $input */
    public function createGrant(AuthContextDTO $ctx, array $input, array $context = []): AccessGrantDTO
    {
        $this->assertWritable();
        $candidate = $this->normalizeCandidate($ctx, $input, null);
        $this->assertGate($ctx, 'create', $candidate['appId'], $candidate['objectType'], $candidate['objectId']);
        $existing = $this->repo->forObject($ctx->tenant->id, $candidate['appId'], $candidate['objectType'], $candidate['objectId']);
        if (count($existing) >= self::MAX_GRANTS_PER_OBJECT) {
            throw HttpException::validation(['objectId' => sprintf('A maximum of %d access grants per object is supported.', self::MAX_GRANTS_PER_OBJECT)]);
        }
        $context += ['operation' => 'create', 'existing' => $existing];
        $candidate = $this->runValidator($candidate['appId'], $candidate['objectType'], $candidate, $ctx, $context);
        $candidate = $this->normalizeCandidate($ctx, $candidate, null);
        $this->assertUnique($existing, $candidate, null);
        $now = Dates::now();
        $grant = new AccessGrantDTO(
            Ids::new('agr'),
            $ctx->tenant->id,
            $candidate['appId'],
            $candidate['objectType'],
            $candidate['objectId'],
            $candidate['principalType'],
            $candidate['principalId'],
            $candidate['role'],
            $now,
            $now,
            $candidate['metadata'],
        );
        $this->repo->save($grant);
        $this->relations?->invalidate($ctx->tenant->id, ['acl:' . $grant->objectType . ':' . $grant->objectId], ['acl'], 'access_grant.created');
        return $grant;
    }

    /** @param array<string, mixed> $input */
    public function updateGrant(AuthContextDTO $ctx, string $id, array $input, array $context = []): AccessGrantDTO
    {
        $this->assertWritable();
        $existing = $this->repo->find($ctx->tenant->id, trim($id));
        if ($existing === null) {
            throw HttpException::notFound('Access grant not found.');
        }
        $this->assertGate($ctx, 'update', $existing->appId, $existing->objectType, $existing->objectId, $existing);
        foreach (['appId' => $existing->appId, 'objectType' => $existing->objectType, 'objectId' => $existing->objectId] as $field => $locked) {
            if (array_key_exists($field, $input) && trim((string) $input[$field]) !== '' && trim((string) $input[$field]) !== $locked) {
                throw HttpException::validation([$field => 'Access grants cannot be moved to another tenant, app or object; create a new grant instead.']);
            }
        }
        $candidate = $this->normalizeCandidate($ctx, array_merge($existing->toArray(), $input), $existing);
        $siblings = array_values(array_filter(
            $this->repo->forObject($ctx->tenant->id, $existing->appId, $existing->objectType, $existing->objectId),
            static fn (AccessGrantDTO $grant): bool => $grant->id !== $existing->id
        ));
        $context += ['operation' => 'update', 'existing' => $siblings];
        $candidate = $this->runValidator($candidate['appId'], $candidate['objectType'], $candidate, $ctx, $context);
        $candidate = $this->normalizeCandidate($ctx, $candidate, $existing);
        $this->assertUnique($siblings, $candidate, $existing->id);
        $updated = new AccessGrantDTO(
            $existing->id,
            $existing->tenantId,
            $candidate['appId'],
            $candidate['objectType'],
            $candidate['objectId'],
            $candidate['principalType'],
            $candidate['principalId'],
            $candidate['role'],
            $existing->createdAt,
            Dates::now(),
            $candidate['metadata'],
        );
        $this->repo->save($updated);
        $this->relations?->invalidate($ctx->tenant->id, ['acl:' . $updated->objectType . ':' . $updated->objectId], ['acl'], 'access_grant.updated');
        return $updated;
    }

    public function deleteGrant(AuthContextDTO $ctx, string $id): bool
    {
        $this->assertWritable();
        $existing = $this->repo->find($ctx->tenant->id, trim($id));
        if ($existing === null) {
            throw HttpException::notFound('Access grant not found.');
        }
        $this->assertGate($ctx, 'delete', $existing->appId, $existing->objectType, $existing->objectId, $existing);
        $deleted = $this->repo->delete($ctx->tenant->id, $existing->id);
        if ($deleted) {
            $this->relations?->invalidate($ctx->tenant->id, ['acl:' . $existing->objectType . ':' . $existing->objectId], ['acl'], 'access_grant.deleted');
        }
        return $deleted;
    }

    /**
     * Atomically replace all grants for one object while preserving IDs for
     * unchanged principal+role entries.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return AccessGrantDTO[]
     */
    public function replaceObjectGrants(
        AuthContextDTO $ctx,
        string $appId,
        string $objectType,
        string $objectId,
        array $entries,
        array $context = [],
    ): array {
        $this->assertWritable();
        $appId = trim($appId);
        $objectType = strtolower(trim($objectType));
        $objectId = trim($objectId);
        if ($appId === '' || $objectType === '' || $objectId === '') {
            throw HttpException::validation(['objectId' => 'Provide the app, object type and object id.']);
        }
        $this->assertGate($ctx, 'replace', $appId, $objectType, $objectId);
        if (!array_is_list($entries)) {
            throw HttpException::validation(['entries' => 'Access grants must be a list.']);
        }
        $existing = $this->repo->forObject($ctx->tenant->id, $appId, $objectType, $objectId);
        $now = Dates::now();
        $clean = [];
        $seen = [];
        foreach ($entries as $index => $entry) {
            if (!is_array($entry)) {
                throw HttpException::validation(['entries' => sprintf('Access grant row %d is invalid.', $index + 1)]);
            }
            $raw = $entry;
            $raw['appId'] = $appId;
            $raw['objectType'] = $objectType;
            $raw['objectId'] = $objectId;
            $candidate = $this->normalizeCandidate($ctx, $raw, null);
            $candidate = $this->runValidator($appId, $objectType, $candidate, $ctx, $context + [
                'operation' => 'replace',
                'existing' => $existing,
                'all' => $entries,
                'index' => $index,
            ]);
            $candidate = $this->normalizeCandidate($ctx, $candidate, null);
            $key = $candidate['principalType'] . '|' . mb_strtolower($candidate['principalId']) . '|' . $candidate['role'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $clean[] = $candidate;
            if (count($clean) > self::MAX_GRANTS_PER_OBJECT) {
                throw HttpException::validation(['entries' => sprintf('A maximum of %d access grants per object is supported.', self::MAX_GRANTS_PER_OBJECT)]);
            }
        }
        $byKey = [];
        foreach ($existing as $grant) {
            $byKey[$grant->key()] = $grant;
        }
        $grants = [];
        foreach ($clean as $candidate) {
            $key = $candidate['principalType'] . '|' . mb_strtolower($candidate['principalId']) . '|' . $candidate['role'];
            $prior = $byKey[$key] ?? null;
            $grants[] = new AccessGrantDTO(
                $prior?->id ?? Ids::new('agr'),
                $ctx->tenant->id,
                $appId,
                $objectType,
                $objectId,
                $candidate['principalType'],
                $candidate['principalId'],
                $candidate['role'],
                $prior?->createdAt ?? $now,
                $now,
                $candidate['metadata'],
            );
        }
        $this->repo->replaceForObject($ctx->tenant->id, $appId, $objectType, $objectId, $grants);
        $this->relations?->invalidate($ctx->tenant->id, ['acl:' . $objectType . ':' . $objectId], ['acl'], 'access_grant.replaced');
        return $grants;
    }

    /** @return AccessGrantDTO[] */
    public function grantsForObject(string $tenantId, string $appId, string $objectType, string $objectId): array
    {
        return $this->repo->forObject($tenantId, trim($appId), strtolower(trim($objectType)), trim($objectId));
    }

    /** @return string[] */
    public function rolesForObject(string $tenantId, string $appId, string $objectType, string $objectId): array
    {
        $roles = [];
        foreach ($this->grantsForObject($tenantId, $appId, $objectType, $objectId) as $grant) {
            if (!in_array($grant->role, $roles, true)) {
                $roles[] = $grant->role;
            }
        }
        sort($roles, SORT_STRING);
        return $roles;
    }

    /** @return string[] */
    public function rolesForUser(UserDTO $user, string $tenantId, string $appId, string $objectType, string $objectId): array
    {
        $matcher = $this->matcher();
        $roles = [];
        foreach ($this->grantsForObject($tenantId, $appId, $objectType, $objectId) as $grant) {
            if ($matcher->matchesUser($user, $grant) && !in_array($grant->role, $roles, true)) {
                $roles[] = $grant->role;
            }
        }
        sort($roles, SORT_STRING);
        return $roles;
    }

    /** @param string|string[] $roles */
    public function userHasRole(UserDTO $user, string $appId, string $objectType, string $objectId, string|array $roles = []): bool
    {
        $tenantId = trim((string) ($user->tenantId ?? ''));
        if ($tenantId === '') {
            return false;
        }
        $allowed = is_array($roles) ? array_values(array_filter(array_map('strval', $roles), static fn (string $r): bool => $r !== '')) : [trim($roles)];
        $userRoles = $this->rolesForUser($user, $tenantId, $appId, $objectType, $objectId);
        if ($userRoles === []) {
            return false;
        }
        return $allowed === [] || array_intersect($allowed, $userRoles) !== [];
    }

    /**
     * Build a policy contributor ACL hook backed by stored core grants.
     * Usage: `'acl' => [['operations' => ['view'], 'grants' => $grants->aclHook('doc_drawer', 'drawer', ['role'])]]`.
     *
     * @param string|string[] $allowedRoles empty means any granted role
     */
    public function aclHook(string $appId, string $objectType, string|array $allowedRoles = []): callable
    {
        return function (AuthContextDTO $ctx, mixed $objectOrId, string $operation = '', array $context = []) use ($appId, $objectType, $allowedRoles): bool {
            $objectId = '';
            if (is_array($objectOrId)) {
                $objectId = trim((string) ($objectOrId['id'] ?? $objectOrId['objectId'] ?? ''));
            } elseif ($objectOrId instanceof AccessGrantDTO) {
                $objectId = $objectOrId->objectId;
            } elseif (is_string($objectOrId) || is_int($objectOrId)) {
                $objectId = trim((string) $objectOrId);
            }
            if ($objectId === '') {
                return false;
            }
            return $this->userHasRole($ctx->user, $appId, $objectType, $objectId, $allowedRoles);
        };
    }

    /**
     * Effective grants for one user after principal matching and optional
     * app hooks. Hook keys: `filter` (user, grant, row):bool,
     * `extra` (user, context):rows, `merge` (rows, user, context):rows.
     *
     * @param iterable<AccessGrantDTO> $grants
     * @param array<string, mixed> $context
     * @return array<int, array<string, mixed>>
     */
    public function effectiveGrantsForUser(UserDTO $user, iterable $grants, array $hooks = [], array $context = []): array
    {
        $matcher = $this->matcher();
        $rows = [];
        foreach ($grants as $grant) {
            if (!$grant instanceof AccessGrantDTO || !$matcher->matchesUser($user, $grant)) {
                continue;
            }
            $row = $grant->toArray();
            $row['matchedBy'] = $grant->principalType;
            if (isset($hooks['filter']) && is_callable($hooks['filter']) && !($hooks['filter'])($user, $grant, $row, $context)) {
                continue;
            }
            $rows[] = $row;
        }
        if (isset($hooks['extra']) && is_callable($hooks['extra'])) {
            foreach (($hooks['extra'])($user, $context) as $extraRow) {
                if (is_array($extraRow)) {
                    $rows[] = $extraRow;
                }
            }
        }
        if (isset($hooks['merge']) && is_callable($hooks['merge'])) {
            $merged = ($hooks['merge'])($rows, $user, $context);
            if (is_array($merged)) {
                $rows = array_values(array_filter($merged, 'is_array'));
            }
        }
        usort($rows, static function (array $a, array $b): int {
            return [(string) ($a['objectType'] ?? ''), (string) ($a['objectId'] ?? ''), (string) ($a['role'] ?? '')]
                <=> [(string) ($b['objectType'] ?? ''), (string) ($b['objectId'] ?? ''), (string) ($b['role'] ?? '')];
        });
        return array_values($rows);
    }

    /**
     * Effective access preview rows for a set of users and grants. Apps can
     * supply merge/inheritance/ownership hooks per call or via
     * registerPreviewHooks().
     *
     * @param iterable<UserDTO> $users
     * @param iterable<AccessGrantDTO> $grants
     * @return array<int, array<string, mixed>>
     */
    public function effectivePreview(iterable $users, iterable $grants, array $hooks = [], array $context = []): array
    {
        $grantList = [];
        foreach ($grants as $grant) {
            if ($grant instanceof AccessGrantDTO) {
                $grantList[] = $grant;
            }
        }
        $out = [];
        foreach ($users as $user) {
            if (!$user instanceof UserDTO) {
                continue;
            }
            $rows = $this->effectiveGrantsForUser($user, $grantList, $hooks, $context);
            $roles = [];
            foreach ($rows as $row) {
                $role = trim((string) ($row['role'] ?? ''));
                if ($role !== '' && !in_array($role, $roles, true)) {
                    $roles[] = $role;
                }
            }
            sort($roles, SORT_STRING);
            $out[] = [
                'userId' => $user->id,
                'userName' => $user->name,
                'email' => $user->email,
                'active' => $user->active,
                'roles' => $roles,
                'grants' => $rows,
            ];
        }
        return $out;
    }

    /**
     * Effective grants for one object/user with registered domain preview hooks.
     *
     * @return array<int, array<string, mixed>>
     */
    public function previewForObject(UserDTO $user, string $tenantId, string $appId, string $objectType, string $objectId, array $hooks = []): array
    {
        $key = $this->key($appId, $objectType);
        $mergedHooks = array_merge($this->previewHooks[$key] ?? [], $hooks);
        return $this->effectiveGrantsForUser($user, $this->grantsForObject($tenantId, $appId, $objectType, $objectId), $mergedHooks, [
            'tenantId' => $tenantId,
            'appId' => $appId,
            'objectType' => $objectType,
            'objectId' => $objectId,
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function exportForTenant(string $tenantId): array
    {
        return array_map(static fn (AccessGrantDTO $grant): array => $grant->toArray(), $this->repo->forTenant($tenantId));
    }

    /**
     * Import exported grants with principal and object id remapping. Missing
     * mapped users/groups/objects are skipped with a warning; directory-group
     * principal strings are preserved.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, string> $userMap
     * @param array<string, string> $groupMap
     * @param array<string, array<string, string>|callable> $objectMaps
     * @param array<int, string> $warnings
     */
    public function importForTenant(
        array $rows,
        string $tenantId,
        array $userMap,
        array $groupMap,
        array $objectMaps = [],
        bool $dry = false,
        array &$warnings = [],
    ): int {
        if ($tenantId === '' && !$dry) {
            return 0;
        }
        $targetTenantId = $tenantId !== '' ? $tenantId : 'dry-run';
        $existingKeys = [];
        if (!$dry) {
            foreach ($this->repo->forTenant($tenantId) as $grant) {
                $existingKeys[$grant->appId . '|' . $grant->objectType . '|' . $grant->objectId . '|' . $grant->key()] = true;
            }
        }
        $count = 0;
        $now = Dates::now();
        foreach ($rows as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $appId = trim((string) ($raw['appId'] ?? ''));
            $objectType = strtolower(trim((string) ($raw['objectType'] ?? '')));
            $oldObjectId = trim((string) ($raw['objectId'] ?? ''));
            $type = strtolower(trim((string) ($raw['principalType'] ?? '')));
            $principalId = trim((string) ($raw['principalId'] ?? ''));
            $role = trim((string) ($raw['role'] ?? ''));
            if ($appId === '' || $objectType === '' || $oldObjectId === '' || $role === '' || !in_array($type, AccessGrantDTO::PRINCIPAL_TYPES, true)) {
                continue;
            }
            if ($type === AccessGrantDTO::PRINCIPAL_USER) {
                $principalId = $userMap[$principalId] ?? '';
                if ($principalId === '') {
                    $warnings[] = sprintf('Skipped access grant for a user that was not imported into the target tenant (%s %s).', $objectType, $oldObjectId);
                    continue;
                }
            } elseif ($type === AccessGrantDTO::PRINCIPAL_GROUP) {
                $principalId = $groupMap[$principalId] ?? '';
                if ($principalId === '') {
                    $warnings[] = sprintf('Skipped access grant for a support group that was not imported into the target tenant (%s %s).', $objectType, $oldObjectId);
                    continue;
                }
            } else {
                $principalId = mb_substr($principalId, 0, 500);
                if ($principalId === '') {
                    continue;
                }
            }
            $objectId = $this->mapImportedObjectId($appId, $objectType, $oldObjectId, $objectMaps);
            if ($objectId === null) {
                $warnings[] = sprintf('Skipped access grant for an object that was not imported into the target tenant (%s %s).', $objectType, $oldObjectId);
                continue;
            }
            $dedupeKey = $appId . '|' . $objectType . '|' . $objectId . '|' . $type . '|' . mb_strtolower($principalId) . '|' . $role;
            if (isset($existingKeys[$dedupeKey])) {
                continue;
            }
            $existingKeys[$dedupeKey] = true;
            $metadata = is_array($raw['metadata'] ?? null) && $this->metadataIsBounded($raw['metadata']) ? $raw['metadata'] : [];
            $grant = new AccessGrantDTO(
                Ids::new('agr'),
                $targetTenantId,
                $appId,
                $objectType,
                $objectId,
                $type,
                $principalId,
                $role,
                is_string($raw['createdAt'] ?? null) && $raw['createdAt'] !== '' ? $raw['createdAt'] : $now,
                $now,
                $metadata,
            );
            $count++;
            if (!$dry) {
                $this->repo->save($grant);
            }
        }
        return $count;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function normalizeCandidate(AuthContextDTO $ctx, array $input, ?AccessGrantDTO $existing): array
    {
        $tenantId = $ctx->tenant->id;
        $inputTenant = trim((string) ($input['tenantId'] ?? ''));
        if ($inputTenant !== '' && $inputTenant !== $tenantId) {
            throw HttpException::validation(['tenantId' => 'Access grants can only be created in the active tenant.']);
        }
        $appId = trim((string) ($input['appId'] ?? $existing?->appId ?? ''));
        $objectType = strtolower(trim((string) ($input['objectType'] ?? $existing?->objectType ?? '')));
        $objectId = trim((string) ($input['objectId'] ?? $existing?->objectId ?? ''));
        if ($appId === '' || preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $appId) !== 1) {
            throw HttpException::validation(['appId' => 'Select a valid app identifier.']);
        }
        if ($objectType === '' || preg_match('/^[a-z][a-z0-9_.-]{0,79}$/', $objectType) !== 1) {
            throw HttpException::validation(['objectType' => 'Select a valid object type.']);
        }
        if ($objectId === '' || mb_strlen($objectId) > 200 || preg_match('/[\x00-\x1F\x7F]/', $objectId) === 1) {
            throw HttpException::validation(['objectId' => 'Select a valid object id.']);
        }
        $principalType = strtolower(trim((string) ($input['principalType'] ?? $existing?->principalType ?? '')));
        $principalId = trim((string) ($input['principalId'] ?? $existing?->principalId ?? ''));
        $role = trim((string) ($input['role'] ?? $existing?->role ?? ''));
        if (!in_array($principalType, AccessGrantDTO::PRINCIPAL_TYPES, true)) {
            throw HttpException::validation(['principalType' => 'Select user, support group or directory group.']);
        }
        if ($principalId === '' || preg_match('/[\x00-\x1F\x7F]/', $principalId) === 1) {
            throw HttpException::validation(['principalId' => 'Choose a principal.']);
        }
        if ($principalType === AccessGrantDTO::PRINCIPAL_DIRECTORY_GROUP) {
            if (mb_strlen($principalId) > 500) {
                throw HttpException::validation(['principalId' => 'Directory group entries must be 500 characters or fewer.']);
            }
        } else {
            if (mb_strlen($principalId) > 200) {
                throw HttpException::validation(['principalId' => 'Principal ids must be 200 characters or fewer.']);
            }
            if ($principalType === AccessGrantDTO::PRINCIPAL_USER) {
                $user = $this->users->findById($principalId);
                if ($user === null || $user->tenantId !== $tenantId || !$user->active) {
                    throw HttpException::validation(['principalId' => 'Select an active user from this tenant.']);
                }
                $principalId = $user->id;
            } else {
                $group = $this->groups->find($tenantId, $principalId);
                if ($group === null || !$group->active) {
                    throw HttpException::validation(['principalId' => 'Select an active support group from this tenant.']);
                }
                $principalId = $group->id;
            }
        }
        if ($role === '' || mb_strlen($role) > 200 || preg_match('/^[A-Za-z0-9_.:-]+$/', $role) !== 1) {
            throw HttpException::validation(['role' => 'Select a valid access role.']);
        }
        $metadata = $input['metadata'] ?? ($existing?->metadata ?? []);
        if (!is_array($metadata) || !$this->metadataIsBounded($metadata)) {
            throw HttpException::validation(['metadata' => 'Grant metadata must be a bounded JSON object.']);
        }
        return [
            'tenantId' => $tenantId,
            'appId' => $appId,
            'objectType' => $objectType,
            'objectId' => $objectId,
            'principalType' => $principalType,
            'principalId' => $principalId,
            'role' => $role,
            'metadata' => $metadata,
        ];
    }

    /** @param array<string, mixed> $candidate @return array<string, mixed> */
    private function runValidator(string $appId, string $objectType, array $candidate, AuthContextDTO $ctx, array $context): array
    {
        $validator = $this->validators[$this->key($appId, $objectType)] ?? $this->validators[$this->key($appId, '*')] ?? null;
        if ($validator === null) {
            return $candidate;
        }
        try {
            $result = $validator($candidate, $ctx, $context);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw HttpException::validation(['grant' => $e->getMessage()]);
        }
        if (is_array($result)) {
            return array_merge($candidate, $result);
        }
        return $candidate;
    }

    /** @param AccessGrantDTO[] $existing @param array<string, mixed> $candidate */
    private function assertUnique(array $existing, array $candidate, ?string $exceptId): void
    {
        foreach ($existing as $grant) {
            if ($exceptId !== null && $grant->id === $exceptId) {
                continue;
            }
            if ($grant->principalType === $candidate['principalType']
                && mb_strtolower($grant->principalId) === mb_strtolower($candidate['principalId'])
                && $grant->role === $candidate['role']) {
                throw HttpException::conflict('An access grant for this principal and role already exists.');
            }
        }
    }

    private function assertGate(AuthContextDTO $ctx, string $operation, string $appId, string $objectType, ?string $objectId, ?AccessGrantDTO $grant = null): void
    {
        $gate = $this->gates[$this->key($appId, $objectType)] ?? $this->gates[$this->key($appId, '*')] ?? null;
        if ($gate !== null) {
            if (!(bool) $gate($ctx, $operation, $objectId, $grant)) {
                throw HttpException::forbidden('You do not have permission to manage access grants for this object.');
            }
            return;
        }
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_access_grant', $operation, CorePolicies::tenantObject($ctx->tenant->id, $objectId !== null && $objectId !== '' ? $objectId : (string) $appId))
            : $ctx->tenantCan(self::PERMISSION);
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to manage access grants.');
        }
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) {
            throw HttpException::forbidden('This deployment is read-only. Access grants cannot be changed.', 'read_only');
        }
    }

    /** @param array<string, mixed> $metadata */
    private function metadataIsBounded(array $metadata): bool
    {
        $check = static function (mixed $value, int $depth) use (&$check): bool {
            if ($depth > 4) {
                return false;
            }
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    if (!is_string($key) && !is_int($key)) {
                        return false;
                    }
                    if (!$check($item, $depth + 1)) {
                        return false;
                    }
                }
                return true;
            }
            return $value === null || is_scalar($value);
        };
        if (!$check($metadata, 0)) {
            return false;
        }
        try {
            $encoded = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return false;
        }
        return strlen($encoded) <= self::MAX_METADATA_BYTES;
    }

    /**
     * @param array<string, array<string, string>|callable> $objectMaps
     */
    private function mapImportedObjectId(string $appId, string $objectType, string $objectId, array $objectMaps): ?string
    {
        $candidates = [$appId . ':' . $objectType, $appId . ':*', $objectType, '*'];
        foreach ($candidates as $key) {
            if (!array_key_exists($key, $objectMaps)) {
                continue;
            }
            $mapping = $objectMaps[$key];
            if (is_callable($mapping)) {
                $mapped = $mapping($objectId, $appId, $objectType);
            } else {
                $mapped = $mapping[$objectId] ?? null;
            }
            return is_string($mapped) && $mapped !== '' ? $mapped : null;
        }
        return $objectId;
    }

    private function key(string $appId, string $objectType): string
    {
        return strtolower(trim($appId)) . ':' . strtolower(trim($objectType));
    }
}
