<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * SCIM 2.0 Users/Groups provisioning scoped to the bearer token's tenant.
 * Users/groups are matched by id or externalId within one tenant; DELETE
 * deactivates accounts/groups and revokes sessions instead of hard-deleting
 * identity history.
 */
final class ScimService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly ItsmConfig $config,
        private readonly AuthSecurityService $security,
        private readonly ?TenantQuotaService $quotas = null,
    ) {
    }

    private function config(): array
    {
        $cfg = $this->config->get('scim', []);
        return is_array($cfg) ? $cfg : [];
    }

    private function requireProvisioner(AuthContextDTO $ctx): void
    {
        if (!$ctx->isTokenAuth() || !$ctx->can('core:scim.provision')) {
            throw HttpException::forbidden('A tenant-scoped API token with core:scim.provision is required for SCIM.', 'scim_token_required');
        }
    }

    private function maxPage(): int
    {
        return max(1, min(500, (int) ($this->config()['maxPageSize'] ?? 200)));
    }

    /** @return array<string,mixed> */
    public function listUsers(AuthContextDTO $ctx, array $query = []): array
    {
        $this->requireProvisioner($ctx);
        $filter = $this->parseFilter(isset($query['filter']) ? (string) $query['filter'] : '', ['id', 'userName', 'externalId', 'displayName']);
        $rows = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            if (!$this->matchesUser($user, $filter)) {
                continue;
            }
            $rows[] = $this->userResource($user, $ctx->tenant->id);
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a['userName'] ?? ''), (string) ($b['userName'] ?? '')));
        return $this->listResponse($rows, $query);
    }

    /** @return array<string,mixed> */
    public function getUser(AuthContextDTO $ctx, string $id): array
    {
        $this->requireProvisioner($ctx);
        $user = $this->findUserOrFail($ctx, $id);
        return $this->userResource($user, $ctx->tenant->id);
    }

    /** @param array<string,mixed> $input @return array{resource:array<string,mixed>,created:bool} */
    public function createUser(AuthContextDTO $ctx, array $input): array
    {
        $this->requireProvisioner($ctx);
        $tenantId = $ctx->tenant->id;
        $email = $this->userEmail($input);
        $externalId = trim((string) ($input['externalId'] ?? ''));
        $name = $this->displayName($input) ?? $email;
        $active = array_key_exists('active', $input) ? Input::bool($input['active'], true) : true;
        $errors = [];
        if (!Input::isEmail($email)) {
            $errors['userName'] = 'Enter a valid email address.';
        }
        if (mb_strlen($name) < 1 || mb_strlen($name) > 100) {
            $errors['displayName'] = 'Display name must be between 1 and 100 characters.';
        }
        if ($errors !== []) {
            throw new HttpException(400, 'scim_invalid_value', (string) reset($errors));
        }
        if ($externalId !== '') {
            foreach ($this->users->forTenant($tenantId) as $existing) {
                if ($existing->externalId === $externalId) {
                    $this->applyUserInput($ctx, $existing, $input, false);
                    $this->users->save($existing);
                    if (!$existing->active) {
                        $this->security->revokeAllForUser($existing->id);
                    }
                    $this->security->recordEvent($tenantId, $ctx->user->id, 'scim_user_updated', 'success', ['targetUserId' => $existing->id], null);
                    return ['resource' => $this->userResource($existing, $tenantId), 'created' => false];
                }
            }
        }
        if ($this->users->findByTenantEmail($tenantId, $email) !== null) {
            throw new HttpException(409, 'scim_uniqueness', 'A user with this userName already exists in the tenant.');
        }
        $this->quotas?->assertCanCreateUser($tenantId);
        $now = Dates::now();
        $defaultRole = Roles::canonical((string) ($this->config()['defaultRole'] ?? Roles::SERVICE_REQUESTER));
        if (!in_array($defaultRole, ['app:tiny_tickets:service_requester', 'app:tiny_tickets:support_agent', 'app:tiny_tickets:incident_coordinator'], true)) {
            $defaultRole = Roles::SERVICE_REQUESTER;
        }
        $user = new UserDTO(
            id: Ids::new('usr'),
            tenantId: $tenantId,
            name: $name,
            email: $email,
            title: '',
            passwordHash: password_hash('scim!' . bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            roles: [$defaultRole],
            groupIds: [],
            active: $active,
            createdAt: $now,
            updatedAt: $now,
            lastLoginAt: null,
            assignments: [new RoleAssignmentDTO($defaultRole, RoleAssignmentDTO::SCOPE_TENANT, null)],
            authSource: 'local',
            externalId: $externalId !== '' ? $externalId : null,
            directoryId: null,
            accountType: 'person',
            apiOnly: false,
        );
        $this->users->save($user);
        $this->security->recordEvent($tenantId, $ctx->user->id, 'scim_user_created', 'success', ['targetUserId' => $user->id], $email);
        return ['resource' => $this->userResource($user, $tenantId), 'created' => true];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function replaceUser(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireProvisioner($ctx);
        $user = $this->findUserOrFail($ctx, $id);
        $this->applyUserInput($ctx, $user, $input, true);
        $this->users->save($user);
        if (!$user->active) {
            $this->security->revokeAllForUser($user->id);
        }
        $this->security->recordEvent($ctx->tenant->id, $ctx->user->id, 'scim_user_updated', 'success', ['targetUserId' => $user->id], null);
        return $this->userResource($user, $ctx->tenant->id);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function patchUser(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireProvisioner($ctx);
        $user = $this->findUserOrFail($ctx, $id);
        $operations = $input['Operations'] ?? $input['operations'] ?? null;
        if (!is_array($operations)) {
            throw new HttpException(400, 'scim_invalid_request', 'PATCH requires an Operations array.');
        }
        foreach ($operations as $operation) {
            if (!is_array($operation)) {
                continue;
            }
            $op = strtolower(trim((string) ($operation['op'] ?? 'replace')));
            if (!in_array($op, ['add', 'replace', 'remove'], true)) {
                throw new HttpException(400, 'scim_invalid_value', 'Unsupported SCIM PATCH operation.');
            }
            $path = trim((string) ($operation['path'] ?? ''));
            $value = $operation['value'] ?? null;
            if ($path === '' && is_array($value)) {
                foreach ($value as $key => $val) {
                    $this->applyPatchValue($ctx, $user, (string) $key, $op, $val);
                }
                continue;
            }
            $this->applyPatchValue($ctx, $user, $path, $op, $value);
        }
        $user->updatedAt = Dates::now();
        $this->users->save($user);
        if (!$user->active) {
            $this->security->revokeAllForUser($user->id);
        }
        $this->security->recordEvent($ctx->tenant->id, $ctx->user->id, 'scim_user_updated', 'success', ['targetUserId' => $user->id], null);
        return $this->userResource($user, $ctx->tenant->id);
    }

    public function deleteUser(AuthContextDTO $ctx, string $id): void
    {
        $this->requireProvisioner($ctx);
        $user = $this->findUserOrFail($ctx, $id);
        $user->active = false;
        $user->updatedAt = Dates::now();
        $this->users->save($user);
        $this->security->revokeAllForUser($user->id);
        $this->security->recordEvent($ctx->tenant->id, $ctx->user->id, 'scim_user_deactivated', 'success', ['targetUserId' => $user->id], $user->email);
    }

    /** @return array<string,mixed> */
    public function listGroups(AuthContextDTO $ctx, array $query = []): array
    {
        $this->requireProvisioner($ctx);
        $filter = $this->parseFilter(isset($query['filter']) ? (string) $query['filter'] : '', ['id', 'displayName', 'externalId']);
        $rows = [];
        foreach ($this->groups->forTenant($ctx->tenant->id) as $group) {
            if (!$group->active) {
                continue;
            }
            if (!$this->matchesGroup($group, $filter)) {
                continue;
            }
            $rows[] = $this->groupResource($group, $ctx->tenant->id);
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a['displayName'] ?? ''), (string) ($b['displayName'] ?? '')));
        return $this->listResponse($rows, $query);
    }

    /** @return array<string,mixed> */
    public function getGroup(AuthContextDTO $ctx, string $id): array
    {
        $this->requireProvisioner($ctx);
        $group = $this->findGroupOrFail($ctx, $id);
        return $this->groupResource($group, $ctx->tenant->id);
    }

    /** @param array<string,mixed> $input @return array{resource:array<string,mixed>,created:bool} */
    public function createGroup(AuthContextDTO $ctx, array $input): array
    {
        $this->requireProvisioner($ctx);
        $tenantId = $ctx->tenant->id;
        $displayName = trim((string) ($input['displayName'] ?? ''));
        $externalId = trim((string) ($input['externalId'] ?? ''));
        if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 80) {
            throw new HttpException(400, 'scim_invalid_value', 'Group displayName must be between 2 and 80 characters.');
        }
        $memberIds = $this->memberIds($input, $tenantId);
        if ($externalId !== '') {
            foreach ($this->groups->forTenant($tenantId) as $existing) {
                if ($existing->active && $existing->externalId === $externalId) {
                    if (mb_strtolower($existing->name) !== mb_strtolower($displayName)) {
                        $this->assertGroupNameUnique($ctx, $displayName, $existing->id);
                        $existing->name = $displayName;
                        $existing->updatedAt = Dates::now();
                        $this->groups->save($existing);
                    }
                    $this->syncGroupMembers($ctx, $existing->id, $memberIds);
                    return ['resource' => $this->groupResource($this->findGroupOrFail($ctx, $existing->id), $tenantId), 'created' => false];
                }
            }
        }
        $this->assertGroupNameUnique($ctx, $displayName, null);
        $code = $this->uniqueGroupCode($tenantId, $displayName);
        $now = Dates::now();
        $group = new GroupDTO(
            id: Ids::new('grp'),
            tenantId: $tenantId,
            name: $displayName,
            code: $code,
            description: 'Provisioned via SCIM 2.0',
            email: null,
            routingStrategy: 'round_robin',
            routingCursor: 0,
            active: true,
            createdAt: $now,
            updatedAt: $now,
            externalId: $externalId !== '' ? $externalId : null,
        );
        $this->groups->save($group);
        $this->syncGroupMembers($ctx, $group->id, $memberIds);
        $this->security->recordEvent($tenantId, $ctx->user->id, 'scim_group_created', 'success', ['groupCode' => $group->code], null);
        return ['resource' => $this->groupResource($this->findGroupOrFail($ctx, $group->id), $tenantId), 'created' => true];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function replaceGroup(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireProvisioner($ctx);
        $group = $this->findGroupOrFail($ctx, $id);
        $displayName = trim((string) ($input['displayName'] ?? $group->name));
        if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 80) {
            throw new HttpException(400, 'scim_invalid_value', 'Group displayName must be between 2 and 80 characters.');
        }
        $this->assertGroupNameUnique($ctx, $displayName, $group->id);
        $group->name = $displayName;
        if (array_key_exists('externalId', $input)) {
            $group->externalId = trim((string) $input['externalId']) !== '' ? trim((string) $input['externalId']) : null;
        }
        $group->updatedAt = Dates::now();
        $this->groups->save($group);
        $this->syncGroupMembers($ctx, $group->id, $this->memberIds($input, $ctx->tenant->id));
        return $this->groupResource($this->findGroupOrFail($ctx, $id), $ctx->tenant->id);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function patchGroup(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireProvisioner($ctx);
        $group = $this->findGroupOrFail($ctx, $id);
        $operations = $input['Operations'] ?? $input['operations'] ?? null;
        if (!is_array($operations)) {
            throw new HttpException(400, 'scim_invalid_request', 'PATCH requires an Operations array.');
        }
        $members = array_keys($this->groupMemberIds($ctx->tenant->id, $group->id));
        $members = array_map('strval', $members);
        foreach ($operations as $operation) {
            if (!is_array($operation)) {
                continue;
            }
            $op = strtolower(trim((string) ($operation['op'] ?? 'replace')));
            $path = trim((string) ($operation['path'] ?? ''));
            $value = $operation['value'] ?? null;
            if ($path === '' && is_array($value)) {
                if (array_key_exists('displayName', $value)) {
                    $displayName = trim((string) $value['displayName']);
                    if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 80) {
                        throw new HttpException(400, 'scim_invalid_value', 'Group displayName must be between 2 and 80 characters.');
                    }
                    $this->assertGroupNameUnique($ctx, $displayName, $group->id);
                    $group->name = $displayName;
                }
                if (array_key_exists('members', $value)) {
                    $incoming = $this->extractMemberValues($value['members']);
                    $members = $op === 'add' ? array_values(array_unique(array_merge($members, $incoming))) : $incoming;
                }
                continue;
            }
            if (strtolower($path) === 'displayname') {
                $displayName = trim((string) $value);
                if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 80) {
                    throw new HttpException(400, 'scim_invalid_value', 'Group displayName must be between 2 and 80 characters.');
                }
                $this->assertGroupNameUnique($ctx, $displayName, $group->id);
                $group->name = $displayName;
            } elseif (strtolower($path) === 'externalid') {
                $group->externalId = is_string($value) && trim($value) !== '' ? trim($value) : null;
            } elseif (strtolower($path) === 'members' || str_contains(strtolower($path), 'members[')) {
                $incoming = $this->extractMemberValues($value);
                if ($op === 'remove') {
                    $target = $path !== '' && preg_match('/value\s+eq\s+"([^"]+)"/i', $path, $m) === 1 ? [$m[1]] : $incoming;
                    $members = array_values(array_diff($members, $target));
                } elseif ($op === 'add') {
                    $members = array_values(array_unique(array_merge($members, $incoming)));
                } else {
                    $members = $incoming;
                }
            } else {
                throw new HttpException(400, 'scim_invalid_request', 'Unsupported SCIM PATCH path: ' . $path);
            }
        }
        $group->updatedAt = Dates::now();
        $this->groups->save($group);
        $this->syncGroupMembers($ctx, $group->id, $members);
        return $this->groupResource($this->findGroupOrFail($ctx, $id), $ctx->tenant->id);
    }

    public function deleteGroup(AuthContextDTO $ctx, string $id): void
    {
        $this->requireProvisioner($ctx);
        $group = $this->findGroupOrFail($ctx, $id);
        $group->active = false;
        $group->updatedAt = Dates::now();
        $this->groups->save($group);
        $this->syncGroupMembers($ctx, $group->id, []);
        $this->security->recordEvent($ctx->tenant->id, $ctx->user->id, 'scim_group_deleted', 'success', ['groupCode' => $group->code], null);
    }

    /** @param array<int,array<string,mixed>> $rows @param array<string,mixed> $query @return array<string,mixed> */
    private function listResponse(array $rows, array $query): array
    {
        $total = count($rows);
        $startIndex = max(1, (int) ($query['startIndex'] ?? 1));
        $count = isset($query['count']) && is_numeric($query['count']) ? (int) $query['count'] : (int) ($this->config()['defaultPageSize'] ?? 100);
        $count = max(0, min($this->maxPage(), $count));
        $slice = $count === 0 ? [] : array_slice($rows, $startIndex - 1, $count);
        return [
            'schemas' => ['urn:ietf:params:scim:api:messages:2.0:ListResponse'],
            'totalResults' => $total,
            'startIndex' => $startIndex,
            'itemsPerPage' => count($slice),
            'Resources' => array_values($slice),
        ];
    }

    /** @return array{attr:string,value:string}|null */
    private function parseFilter(string $filter, array $allowed): ?array
    {
        $filter = trim($filter);
        if ($filter === '') {
            return null;
        }
        if (preg_match('/^\s*([A-Za-z][A-Za-z0-9_.-]*)\s+eq\s+"((?:[^"\\\\]|\\\\.)*)"\s*$/i', $filter, $m) !== 1) {
            throw new HttpException(400, 'scim_invalid_filter', 'Only simple attribute eq "value" filters are supported.');
        }
        $attr = strtolower($m[1]);
        if (!in_array($attr, array_map('strtolower', $allowed), true)) {
            throw new HttpException(400, 'scim_invalid_filter', 'Unsupported SCIM filter attribute: ' . $m[1]);
        }
        $value = stripcslashes($m[2]);
        return ['attr' => $attr, 'value' => $value];
    }

    private function matchesUser(UserDTO $user, ?array $filter): bool
    {
        if ($filter === null) {
            return true;
        }
        $expected = strtolower($filter['value']);
        return match ($filter['attr']) {
            'id' => strtolower($user->id) === $expected,
            'username' => strtolower($user->email) === $expected,
            'externalid' => strtolower((string) $user->externalId) === $expected,
            'displayname' => strtolower($user->name) === $expected,
            default => false,
        };
    }

    private function matchesGroup(GroupDTO $group, ?array $filter): bool
    {
        if ($filter === null) {
            return true;
        }
        $expected = strtolower($filter['value']);
        return match ($filter['attr']) {
            'id' => strtolower($group->id) === $expected,
            'displayname' => strtolower($group->name) === $expected,
            'externalid' => strtolower((string) $group->externalId) === $expected,
            default => false,
        };
    }

    private function findUserOrFail(AuthContextDTO $ctx, string $id): UserDTO
    {
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            if ($user->id === $id) {
                return $user;
            }
        }
        throw new HttpException(404, 'scim_not_found', 'User not found.');
    }

    private function findGroupOrFail(AuthContextDTO $ctx, string $id): GroupDTO
    {
        foreach ($this->groups->forTenant($ctx->tenant->id) as $group) {
            if ($group->id === $id && $group->active) {
                return $group;
            }
        }
        throw new HttpException(404, 'scim_not_found', 'Group not found.');
    }

    private function userEmail(array $input): string
    {
        $email = trim((string) ($input['userName'] ?? ''));
        if ($email === '' && is_array($input['emails'] ?? null)) {
            foreach ($input['emails'] as $row) {
                if (is_array($row) && is_string($row['value'] ?? null) && trim((string) $row['value']) !== '') {
                    $email = trim((string) $row['value']);
                    break;
                }
            }
        }
        return Input::normalizeEmail($email);
    }

    private function displayName(array $input): ?string
    {
        foreach (['displayName'] as $key) {
            if (is_string($input[$key] ?? null) && trim((string) $input[$key]) !== '') {
                return trim((string) $input[$key]);
            }
        }
        $name = is_array($input['name'] ?? null) ? $input['name'] : [];
        foreach (['formatted', 'givenName'] as $key) {
            if (is_string($name[$key] ?? null) && trim((string) $name[$key]) !== '') {
                $given = trim((string) ($name['givenName'] ?? ''));
                $family = trim((string) ($name['familyName'] ?? ''));
                if ($key === 'givenName' && $family !== '') {
                    return trim($given . ' ' . $family);
                }
                return trim((string) $name[$key]);
            }
        }
        return null;
    }

    private function applyUserInput(AuthContextDTO $ctx, UserDTO $user, array $input, bool $replace): void
    {
        $tenantId = $ctx->tenant->id;
        if ($replace || array_key_exists('userName', $input) || array_key_exists('emails', $input)) {
            $email = $this->userEmail($input);
            if (!Input::isEmail($email)) {
                throw new HttpException(400, 'scim_invalid_value', 'Enter a valid email address.');
            }
            $existing = $this->users->findByTenantEmail($tenantId, $email);
            if ($existing !== null && $existing->id !== $user->id) {
                throw new HttpException(409, 'scim_uniqueness', 'A user with this userName already exists in the tenant.');
            }
            $user->email = $email;
        }
        if ($replace || array_key_exists('displayName', $input) || array_key_exists('name', $input)) {
            $name = $this->displayName($input) ?? $user->name;
            if (mb_strlen($name) < 1 || mb_strlen($name) > 100) {
                throw new HttpException(400, 'scim_invalid_value', 'Display name must be between 1 and 100 characters.');
            }
            $user->name = $name;
        }
        if (array_key_exists('externalId', $input)) {
            $user->externalId = trim((string) $input['externalId']) !== '' ? trim((string) $input['externalId']) : null;
        }
        if (array_key_exists('active', $input)) {
            $user->active = Input::bool($input['active'], true);
        }
        $user->updatedAt = Dates::now();
    }

    private function applyPatchValue(AuthContextDTO $ctx, UserDTO $user, string $path, string $op, mixed $value): void
    {
        $path = strtolower(trim($path));
        if ($path === 'active') {
            $user->active = Input::bool($value, true);
            return;
        }
        if ($path === 'displayname' || $path === 'name.formatted') {
            $name = trim((string) $value);
            if (mb_strlen($name) < 1 || mb_strlen($name) > 100) {
                throw new HttpException(400, 'scim_invalid_value', 'Display name must be between 1 and 100 characters.');
            }
            $user->name = $name;
            return;
        }
        if ($path === 'name.givenname' || $path === 'name.familyname') {
            $user->name = trim($user->name . ' ' . trim((string) $value));
            return;
        }
        if ($path === 'username' || str_starts_with($path, 'emails')) {
            $email = Input::normalizeEmail((string) $value);
            if (!Input::isEmail($email)) {
                throw new HttpException(400, 'scim_invalid_value', 'Enter a valid email address.');
            }
            $existing = $this->users->findByTenantEmail($ctx->tenant->id, $email);
            if ($existing !== null && $existing->id !== $user->id) {
                throw new HttpException(409, 'scim_uniqueness', 'A user with this userName already exists in the tenant.');
            }
            $user->email = $email;
            return;
        }
        if ($path === 'externalid') {
            $user->externalId = $op === 'remove' ? null : (trim((string) $value) !== '' ? trim((string) $value) : null);
            return;
        }
        throw new HttpException(400, 'scim_invalid_request', 'Unsupported SCIM PATCH path: ' . $path);
    }

    /** @param array<string,mixed> $input @return string[] */
    private function memberIds(array $input, string $tenantId): array
    {
        if (!array_key_exists('members', $input)) {
            return [];
        }
        return $this->extractMemberValues($input['members']);
    }

    /** @return string[] */
    private function extractMemberValues(mixed $members): array
    {
        if (!is_array($members)) {
            return [];
        }
        $out = [];
        foreach ($members as $member) {
            $value = is_array($member) ? ($member['value'] ?? null) : $member;
            if (is_string($value) && trim($value) !== '' && !in_array(trim($value), $out, true)) {
                $out[] = trim($value);
            }
        }
        return $out;
    }

    /** @param string[] $userIds */
    private function syncGroupMembers(AuthContextDTO $ctx, string $groupId, array $userIds): void
    {
        $tenantUsers = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            $tenantUsers[$user->id] = $user;
        }
        $desired = [];
        foreach ($userIds as $id) {
            if (!isset($tenantUsers[$id])) {
                throw new HttpException(400, 'scim_invalid_value', 'One or more SCIM group members do not exist in this tenant.');
            }
            $desired[$id] = true;
        }
        foreach ($tenantUsers as $user) {
            $has = in_array($groupId, $user->groupIds, true);
            $shouldHave = isset($desired[$user->id]);
            if ($has === $shouldHave) {
                continue;
            }
            if ($shouldHave) {
                $user->groupIds[] = $groupId;
            } else {
                $user->groupIds = array_values(array_filter($user->groupIds, static fn (string $id): bool => $id !== $groupId));
            }
            $user->updatedAt = Dates::now();
            $this->users->save($user);
        }
    }

    /** @return array<string,true> */
    private function groupMemberIds(string $tenantId, string $groupId): array
    {
        $out = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if (in_array($groupId, $user->groupIds, true)) {
                $out[$user->id] = true;
            }
        }
        return $out;
    }

    private function assertGroupNameUnique(AuthContextDTO $ctx, string $displayName, ?string $exceptId): void
    {
        foreach ($this->groups->forTenant($ctx->tenant->id) as $group) {
            if ($group->active && $group->id !== $exceptId && strcasecmp($group->name, $displayName) === 0) {
                throw new HttpException(409, 'scim_uniqueness', 'A group with this displayName already exists in the tenant.');
            }
        }
    }

    private function uniqueGroupCode(string $tenantId, string $displayName): string
    {
        $base = strtoupper(Input::slugify($displayName, '-'));
        $base = substr($base !== '' ? $base : 'SCIM-GROUP', 0, 20);
        $used = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $used[$group->code] = true;
        }
        $candidate = $base;
        $suffix = 2;
        while (isset($used[$candidate])) {
            $tail = '-' . $suffix++;
            $candidate = substr($base, 0, 20 - strlen($tail)) . $tail;
        }
        return $candidate;
    }

    /** @return array<string,mixed> */
    private function userResource(UserDTO $user, string $tenantId): array
    {
        $groups = [];
        $byId = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $byId[$group->id] = $group;
        }
        foreach ($user->groupIds as $groupId) {
            if (isset($byId[$groupId]) && $byId[$groupId]->active) {
                $groups[] = [
                    'value' => $groupId,
                    'display' => $byId[$groupId]->name,
                    '$ref' => '/api/scim/v2/Groups/' . $groupId,
                    'type' => 'direct',
                ];
            }
        }
        return [
            'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:User'],
            'id' => $user->id,
            'externalId' => $user->externalId,
            'userName' => $user->email,
            'name' => ['formatted' => $user->name, 'givenName' => $user->name],
            'displayName' => $user->name,
            'active' => $user->active,
            'emails' => [['value' => $user->email, 'type' => 'work', 'primary' => true]],
            'groups' => $groups,
            'meta' => [
                'resourceType' => 'User',
                'created' => $user->createdAt,
                'lastModified' => $user->updatedAt,
                'location' => '/api/scim/v2/Users/' . $user->id,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function groupResource(GroupDTO $group, string $tenantId): array
    {
        $members = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if (in_array($group->id, $user->groupIds, true)) {
                $members[] = [
                    'value' => $user->id,
                    'display' => $user->name,
                    '$ref' => '/api/scim/v2/Users/' . $user->id,
                    'type' => 'User',
                ];
            }
        }
        return [
            'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:Group'],
            'id' => $group->id,
            'externalId' => $group->externalId,
            'displayName' => $group->name,
            'members' => $members,
            'meta' => [
                'resourceType' => 'Group',
                'created' => $group->createdAt,
                'lastModified' => $group->updatedAt,
                'location' => '/api/scim/v2/Groups/' . $group->id,
            ],
        ];
    }
}
