<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

use TinyTickets\Support\Roles;

/**
 * A user record from secrets.json. `passwordHash` and token hashes are part of
 * the persistence DTO and must never be passed to API transformers or logged.
 */
final class UserDTO
{
    /**
     * @param string[] $roles canonical distinct roles derived from assignments
     * @param string[] $groupIds
     * @param RoleAssignmentDTO[] $assignments
     * @param ApiTokenDTO[] $apiTokens
     */
    public function __construct(
        public string $id,
        public ?string $tenantId,
        public string $name,
        public string $email,
        public string $title,
        public string $passwordHash,
        public array $roles,
        public array $groupIds,
        public bool $active,
        public string $createdAt,
        public string $updatedAt,
        public ?string $lastLoginAt = null,
        public array $assignments = [],
        public string $authSource = 'local',
        public ?string $externalId = null,
        public ?string $directoryId = null,
        public array $apiTokens = [],
        public string $accountType = 'person',
        public bool $apiOnly = false,
        public ?string $phone = null,
        public ?string $location = null,
        /** @var string[] assignment keys last applied from LDAP/AD group-role mappings */
        public array $directoryRoleKeys = [],
        /** @var string[] directory group DNs/names from the last LDAP/AD sync */
        public array $directoryGroups = [],
        public ?string $directoryGroupsSyncedAt = null,
        public ?string $directoryGroupsSyncError = null,
    ) {
        if (!in_array($this->accountType, ['person', 'service'], true)) {
            $this->accountType = 'person';
        }
        if ($this->accountType === 'service') {
            $this->apiOnly = true;
        }
        if ($this->assignments === []) {
            foreach (Roles::canonicalList($this->roles) as $role) {
                $this->assignments[] = new RoleAssignmentDTO($role, RoleAssignmentDTO::SCOPE_TENANT, null);
            }
        }
        $this->roles = self::rolesFromAssignments($this->assignments);
    }

    public static function fromArray(array $data): self
    {
        $assignments = [];
        if (isset($data['assignments']) && is_array($data['assignments'])) {
            foreach ($data['assignments'] as $rawAssignment) {
                $assignment = RoleAssignmentDTO::fromArray($rawAssignment);
                if ($assignment !== null) {
                    $assignments[$assignment->key()] = $assignment;
                }
            }
        }
        if ($assignments === []) {
            $roles = [];
            if (isset($data['roles']) && is_array($data['roles'])) {
                $roles = $data['roles'];
            } elseif (isset($data['role']) && is_string($data['role'])) {
                $roles = [$data['role']];
            }
            foreach (Roles::canonicalList($roles) as $role) {
                $assignments[$role . '|tenant|'] = new RoleAssignmentDTO($role, RoleAssignmentDTO::SCOPE_TENANT, null);
            }
        }

        $groupIds = [];
        foreach (($data['groupIds'] ?? []) as $groupId) {
            if (is_string($groupId) && $groupId !== '' && !in_array($groupId, $groupIds, true)) {
                $groupIds[] = $groupId;
            }
        }

        $apiTokens = [];
        if (isset($data['apiTokens']) && is_array($data['apiTokens'])) {
            foreach ($data['apiTokens'] as $rawToken) {
                if (is_array($rawToken)) {
                    $apiTokens[] = ApiTokenDTO::fromArray($rawToken);
                }
            }
        }

        $authSource = strtolower((string) ($data['authSource'] ?? 'local'));
        if (!in_array($authSource, ['local', 'ldap', 'oidc'], true)) {
            $authSource = 'local';
        }

        $assignmentList = array_values($assignments);
        $hasMasterRole = false;
        $hasPlatformRole = false;
        foreach ($assignmentList as $assignment) {
            if ($assignment->role === Roles::MASTER) {
                $hasMasterRole = true;
            }
            if ($assignment->role === Roles::PLATFORM_ADMIN) {
                $hasPlatformRole = true;
            }
        }
        $tenantId = isset($data['tenantId']) && $data['tenantId'] !== '' ? (string) $data['tenantId'] : null;
        $externalId = isset($data['externalId']) && $data['externalId'] !== '' ? (string) $data['externalId'] : null;
        $directoryId = isset($data['directoryId']) && $data['directoryId'] !== '' ? (string) $data['directoryId'] : null;
        if ($hasMasterRole) {
            // Master administrators always live globally above tenants; normalise
            // older records that were stored tenant-bound.
            $tenantId = null;
            $groupIds = [];
            $assignmentList = [new RoleAssignmentDTO(Roles::MASTER, RoleAssignmentDTO::SCOPE_GLOBAL, null)];
            $authSource = 'local';
            $externalId = null;
            $directoryId = null;
        } elseif ($hasPlatformRole) {
            // Platform principals are control-plane identities, not tenant users;
            // tenant administrator grants remain as explicit assignments.
            $tenantId = null;
            $groupIds = [];
            $authSource = 'local';
            $externalId = null;
            $directoryId = null;
        }

        return new self(
            (string) ($data['id'] ?? ''),
            $tenantId,
            (string) ($data['name'] ?? ''),
            strtolower((string) ($data['email'] ?? '')),
            (string) ($data['title'] ?? ''),
            (string) ($data['passwordHash'] ?? ''),
            [],
            $groupIds,
            (bool) ($data['active'] ?? true),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            isset($data['lastLoginAt']) && $data['lastLoginAt'] !== '' ? (string) $data['lastLoginAt'] : null,
            $assignmentList,
            $authSource,
            $externalId,
            $directoryId,
            $apiTokens,
            (string) ($data['accountType'] ?? 'person'),
            (bool) ($data['apiOnly'] ?? false),
            isset($data['phone']) && $data['phone'] !== '' ? (string) $data['phone'] : null,
            isset($data['location']) && $data['location'] !== '' ? (string) $data['location'] : null,
            array_values(array_filter(array_map('strval', is_array($data['directoryRoleKeys'] ?? null) ? $data['directoryRoleKeys'] : []))),
            array_values(array_filter(array_map('strval', is_array($data['directoryGroups'] ?? null) ? $data['directoryGroups'] : []))),
            isset($data['directoryGroupsSyncedAt']) && $data['directoryGroupsSyncedAt'] !== '' ? (string) $data['directoryGroupsSyncedAt'] : null,
            isset($data['directoryGroupsSyncError']) && $data['directoryGroupsSyncError'] !== '' ? (string) $data['directoryGroupsSyncError'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'email' => $this->email,
            'title' => $this->title,
            'passwordHash' => $this->passwordHash,
            'roles' => array_values($this->roles),
            'assignments' => array_map(static fn (RoleAssignmentDTO $a): array => $a->toArray(), $this->assignments),
            'groupIds' => array_values($this->groupIds),
            'authSource' => $this->authSource,
            'externalId' => $this->externalId,
            'directoryId' => $this->directoryId,
            'active' => $this->active,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'lastLoginAt' => $this->lastLoginAt,
            'apiTokens' => array_map(static fn (ApiTokenDTO $t): array => $t->toArray(), $this->apiTokens),
            'accountType' => $this->accountType,
            'apiOnly' => $this->apiOnly,
            'phone' => $this->phone,
            'location' => $this->location,
            'directoryRoleKeys' => array_values($this->directoryRoleKeys),
            'directoryGroups' => array_values($this->directoryGroups),
            'directoryGroupsSyncedAt' => $this->directoryGroupsSyncedAt,
            'directoryGroupsSyncError' => $this->directoryGroupsSyncError,
        ];
    }

    public function hasRole(string $role): bool
    {
        return in_array(Roles::canonical($role), $this->roles, true);
    }

    public function primaryRole(): string
    {
        return $this->roles[0] ?? Roles::SERVICE_REQUESTER;
    }

    public function isMemberOf(string $groupId): bool
    {
        return in_array($groupId, $this->groupIds, true);
    }

    /** @return RoleAssignmentDTO[] */
    public function assignmentsForRole(string $role): array
    {
        $role = Roles::canonical($role);
        return array_values(array_filter($this->assignments, static fn (RoleAssignmentDTO $a): bool => $a->role === $role));
    }

    public function findApiTokenByHash(string $hash): ?ApiTokenDTO
    {
        foreach ($this->apiTokens as $token) {
            if ($token->tokenHash !== '' && hash_equals($token->tokenHash, $hash)) {
                return $token;
            }
        }
        return null;
    }

    /** @param RoleAssignmentDTO[] $assignments @return string[] */
    private static function rolesFromAssignments(array $assignments): array
    {
        $roles = [];
        foreach ($assignments as $assignment) {
            if ($assignment instanceof RoleAssignmentDTO && !in_array($assignment->role, $roles, true)) {
                $roles[] = $assignment->role;
            }
        }
        return $roles;
    }
}
