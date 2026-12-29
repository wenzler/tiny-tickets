<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

final class GroupService
{
    public function __construct(
        private readonly GroupRepositoryInterface $groups,
        private readonly ItsmConfig $config,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?UserRepositoryInterface $users = null,
        private readonly ?DataListService $dataLists = null,
        private readonly ?TeamHierarchyService $teamHierarchy = null,
        private readonly ?RelationResolverService $relations = null,
    ) {
    }

    /** @return GroupDTO[] */
    public function list(AuthContextDTO $ctx): array
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_group', 'read')
            : ($ctx->can('app:tiny_tickets:tickets.update') || $ctx->canAny(['core:admin.groups', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']));
        if ($allowed && $ctx->can('core:delegated.groups') && !$ctx->isMasterAdmin() && !$ctx->tenantCan('core:admin.groups')
            && !$ctx->tenantCan('app:tiny_tickets:tickets.update') && !$ctx->tenantCan('app:tiny_tickets:data.manage') && !$ctx->tenantCan('app:tiny_tickets:data.approve')) {
            $allowed = CorePolicies::hasDelegatedArea($ctx, 'groups', 'core:delegated.groups');
        }
        if (!$allowed) {
            throw HttpException::forbidden('You do not have access to support groups.');
        }
        return $this->groups->forTenant($ctx->tenant->id);
    }

    public function create(AuthContextDTO $ctx, array $input): GroupDTO
    {
        $this->requireManage($ctx);
        $group = $this->persist($ctx, $input, null, Dates::now());
        $this->groups->save($group);
        $this->relations?->invalidate($ctx->tenant->id, ['team:' . $group->id], ['membership', 'teams'], 'team.created');
        return $group;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): GroupDTO
    {
        $this->requireManage($ctx);
        $existing = $this->groups->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Support group not found.', 'group_not_found');
        }
        $group = $this->persist($ctx, $input, $existing, Dates::now());
        $this->groups->save($group);
        $this->relations?->invalidate($ctx->tenant->id, ['team:' . $group->id], ['membership', 'teams'], 'team.updated');
        return $group;
    }

    /** Soft delete: groups are deactivated so historical incident references stay valid. */
    public function deactivate(AuthContextDTO $ctx, string $id): GroupDTO
    {
        $this->requireManage($ctx);
        $existing = $this->groups->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Support group not found.', 'group_not_found');
        }
        $existing->active = false;
        $existing->updatedAt = Dates::now();
        $this->groups->save($existing);
        $this->relations?->invalidate($ctx->tenant->id, ['team:' . $existing->id], ['membership', 'teams'], 'team.deactivated');
        return $existing;
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_group', 'manage')
            : $ctx->canAny(['core:admin.groups', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']);
        if ($allowed && $ctx->can('core:delegated.groups') && !$ctx->isMasterAdmin() && !$ctx->tenantCan('core:admin.groups')
            && !$ctx->tenantCan('app:tiny_tickets:data.manage') && !$ctx->tenantCan('app:tiny_tickets:data.approve')) {
            $allowed = CorePolicies::hasDelegatedArea($ctx, 'groups', 'core:delegated.groups');
        }
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to manage support groups.');
        }
    }

    private function persist(AuthContextDTO $ctx, array $input, ?GroupDTO $existing, string $now): GroupDTO
    {
        $isCreate = $existing === null;
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $others = array_values(array_filter(
            $this->groups->forTenant($tenantId),
            static fn (GroupDTO $g): bool => $g->id !== $existing?->id
        ));

        $name = Input::has($input, 'name') || $isCreate ? (Input::str($input, 'name', '') ?? '') : $existing->name;
        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            $errors['name'] = 'Group name must be between 2 and 80 characters.';
        } else {
            foreach ($others as $other) {
                if (mb_strtolower($other->name) === mb_strtolower($name)) {
                    $errors['name'] = 'A support group with this name already exists.';
                    break;
                }
            }
        }

        $providedCode = Input::has($input, 'code') || $isCreate;
        $rawCode = $providedCode ? (Input::str($input, 'code', '') ?? '') : $existing->code;
        $code = strtoupper(trim($rawCode));
        if ($providedCode && $rawCode !== '') {
            if (preg_match('/^[A-Z0-9][A-Z0-9-]{0,19}$/', $code) !== 1) {
                $errors['code'] = 'Use 1-20 letters, numbers or hyphens; start with a letter or number.';
            }
        }
        if ($code === '') {
            $base = strtoupper(Input::slugify($name, '-'));
            $code = substr($base !== '' ? $base : 'GROUP', 0, 20);
            // Auto-generated codes get a numeric suffix when they collide.
            $candidate = $code;
            $suffix = 2;
            while ($this->codeExists($others, $candidate)) {
                $tail = '-' . $suffix++;
                $candidate = substr($code, 0, 20 - strlen($tail)) . $tail;
            }
            $code = $candidate;
        } elseif (!isset($errors['code']) && $this->codeExists($others, $code)) {
            $errors['code'] = 'This short code is already used by another group.';
        }

        $description = Input::has($input, 'description') || $isCreate
            ? (Input::str($input, 'description', '') ?? '')
            : $existing->description;
        if (mb_strlen($description) > 500) {
            $errors['description'] = 'Description must be 500 characters or fewer.';
        }

        $email = $existing?->email;
        if (Input::has($input, 'email') || $isCreate) {
            $candidate = strtolower(Input::str($input, 'email', '') ?? '');
            if ($candidate === '') {
                $email = null;
            } elseif (!Input::isEmail($candidate)) {
                $errors['email'] = 'Enter a valid email address or leave this blank.';
            } else {
                $email = $candidate;
            }
        }

        $strategy = $existing?->routingStrategy ?? 'round_robin';
        if (Input::has($input, 'routingStrategy') || $isCreate) {
            $candidate = Input::str($input, 'routingStrategy', 'round_robin') ?? 'round_robin';
            if ($this->config->routingStrategy($candidate) === null) {
                $errors['routingStrategy'] = 'Select a valid assignment strategy.';
            } else {
                $strategy = $candidate;
            }
        }

        $active = $existing?->active ?? true;
        if (Input::has($input, 'active')) {
            $active = Input::bool($input['active'], $active);
        }

        $kind = $existing?->kind ?? 'team';
        if (Input::has($input, 'kind') || $isCreate) {
            $candidateKind = strtolower(trim(Input::str($input, 'kind', 'team') ?? 'team'));
            if ($candidateKind === '') {
                $candidateKind = 'team';
            }
            if (!$this->teamKindExists($tenantId, $candidateKind)) {
                $errors['kind'] = 'Select a valid team kind.';
            } else {
                $kind = $candidateKind;
            }
        }

        $groupsById = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $groupsById[$group->id] = $group;
        }
        $parentId = $existing?->parentId;
        if (Input::has($input, 'parentId') || $isCreate) {
            $rawParent = Input::str($input, 'parentId', '');
            $parentId = $rawParent !== null && trim($rawParent) !== '' ? trim($rawParent) : null;
            if ($parentId !== null) {
                $parentError = $this->teamHierarchy !== null
                    ? $this->teamHierarchy->parentError($tenantId, $existing?->id, $parentId, $groupsById)
                    : $this->fallbackParentError($tenantId, $existing?->id, $parentId, $groupsById);
                if ($parentError !== null) {
                    $errors['parentId'] = $parentError;
                }
            }
        }

        $managerIds = $existing?->managerIds ?? [];
        if (Input::has($input, 'managerIds') || $isCreate) {
            $managerIds = $this->validTeamUserIds(
                Input::stringList($input['managerIds'] ?? []),
                $ctx->tenant->id,
                $errors,
                'managerIds',
                $existing?->managerIds ?? [],
                'team managers'
            );
        }
        $deputyIds = $existing?->deputyIds ?? [];
        if (Input::has($input, 'deputyIds') || $isCreate) {
            $deputyIds = $this->validTeamUserIds(
                Input::stringList($input['deputyIds'] ?? []),
                $ctx->tenant->id,
                $errors,
                'deputyIds',
                $existing?->deputyIds ?? [],
                'team deputies'
            );
        }
        $overlap = array_values(array_intersect($managerIds, $deputyIds));
        if ($overlap !== [] && !isset($errors['deputyIds'])) {
            $errors['deputyIds'] = 'A user cannot be both manager and deputy of the same team.';
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        return new GroupDTO(
            id: $existing?->id ?? Ids::new('grp'),
            tenantId: $tenantId,
            name: $name,
            code: $code,
            description: $description,
            email: $email,
            routingStrategy: $strategy,
            routingCursor: $existing?->routingCursor ?? 0,
            active: $active,
            createdAt: $existing?->createdAt ?? $now,
            updatedAt: $now,
            externalId: $existing?->externalId,
            kind: $kind,
            parentId: $parentId,
            managerIds: $managerIds,
            deputyIds: $deputyIds,
        );
    }

    private function teamKindExists(string $tenantId, string $kind): bool
    {
        $options = [];
        if ($this->dataLists !== null) {
            $options = $this->dataLists->optionsFor($tenantId, 'team_kinds');
        }
        if ($options === []) {
            $base = $this->config->get('optionLists', [])['team_kinds']['base'] ?? [];
            foreach (is_array($base) ? $base : [] as $item) {
                if (is_array($item) && isset($item['id'])) {
                    $options[] = ['id' => (string) $item['id']];
                }
            }
        }
        foreach ($options as $option) {
            if (is_array($option) && (string) ($option['id'] ?? '') === $kind) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,GroupDTO> $groupsById */
    private function fallbackParentError(string $tenantId, ?string $teamId, string $parentId, array $groupsById): ?string
    {
        if ($teamId !== null && $teamId === $parentId) {
            return 'A team cannot be its own parent.';
        }
        $parent = $groupsById[$parentId] ?? null;
        if ($parent === null || $parent->tenantId !== $tenantId) {
            return 'Select an existing parent team from this tenant.';
        }
        if (!$parent->active) {
            return 'Select an active parent team.';
        }
        $seen = $teamId !== null ? [$teamId => true] : [];
        $cursor = $parent;
        $guard = 0;
        while ($cursor !== null && $guard <= count($groupsById) + 1) {
            if (isset($seen[$cursor->id])) {
                return 'Team hierarchy cannot contain a cycle.';
            }
            $seen[$cursor->id] = true;
            if ($cursor->parentId === null) {
                break;
            }
            $cursor = $groupsById[$cursor->parentId] ?? null;
            $guard++;
        }
        return null;
    }

    /**
     * @param string[] $ids
     * @param string[] $existingIds
     * @return string[]
     */
    private function validTeamUserIds(array $ids, string $tenantId, array &$errors, string $field, array $existingIds, string $label): array
    {
        $users = [];
        foreach (($this->users?->forTenant($tenantId) ?? []) as $user) {
            if ($user instanceof UserDTO) {
                $users[$user->id] = $user;
            }
        }
        $out = [];
        foreach ($ids as $id) {
            $user = $users[$id] ?? null;
            if ($user === null || ($user->tenantId !== null && $user->tenantId !== $tenantId)) {
                $errors[$field] = 'Select ' . $label . ' from this tenant.';
                break;
            }
            if ($user->accountType === 'service' || $user->apiOnly) {
                $errors[$field] = 'Service accounts cannot be ' . $label . '.';
                break;
            }
            if (!$user->active && !in_array($id, $existingIds, true)) {
                $errors[$field] = 'Select active users as ' . $label . '.';
                break;
            }
            if (!in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** @param GroupDTO[] $groups */
    private function codeExists(array $groups, string $code): bool
    {
        foreach ($groups as $group) {
            if (strcasecmp($group->code, $code) === 0) {
                return true;
            }
        }
        return false;
    }
}
