<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\GroupDTO;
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
        );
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
