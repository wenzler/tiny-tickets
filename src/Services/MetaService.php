<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\TenantDirectoryRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Transformers\AssetTransformer;
use TinyTickets\Transformers\GroupTransformer;

/**
 * Builds the metadata document the single-page UI needs after sign-in:
 * the data-driven ITSM definitions plus the support groups, assignable
 * users and (for staff) configuration items visible to the current actor.
 * Requesters receive no staff directory or asset inventory.
 */
final class MetaService
{
    public function __construct(
        private readonly ItsmConfig $config,
        private readonly GroupRepositoryInterface $groups,
        private readonly UserRepositoryInterface $users,
        private readonly AssetRepositoryInterface $assets,
        private readonly GroupTransformer $groupTransformer,
        private readonly AssetTransformer $assetTransformer,
        private readonly ?TenantDirectoryRepositoryInterface $directories = null,
        private readonly mixed $moduleMeta = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(AuthContextDTO $ctx): array
    {
        $meta = $this->config->all();
        $tenantId = $ctx->tenant->id;
        $canAny = static function (AuthContextDTO $ctx, array $permissions): bool {
            foreach ($permissions as $permission) {
                if ($ctx->can($permission)) {
                    return true;
                }
            }
            return false;
        };
        $canSeeGroups = $canAny($ctx, ['app:tiny_tickets:tickets.update', 'core:admin.groups', 'app:tiny_tickets:problems.create', 'app:tiny_tickets:problems.manage', 'app:tiny_tickets:problems.close', 'app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:service_requests.manage', 'app:tiny_tickets:service_requests.createOnBehalf', 'app:tiny_tickets:service_catalog.manage']);
        $canAssign = $ctx->can('app:tiny_tickets:tickets.assign') || $ctx->can('app:tiny_tickets:tickets.update');
        // Roles that use CI pickers (incident/change/problem/service request/knowledge
        // forms and the service owner report) get the shared CI option list.
        $canSeeAssets = $canAny($ctx, ['app:tiny_tickets:assets.view', 'app:tiny_tickets:assets.manage', 'app:tiny_tickets:tickets.update', 'app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:problems.viewAll', 'app:tiny_tickets:problems.create', 'app:tiny_tickets:problems.manage', 'app:tiny_tickets:problems.close', 'app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:service_requests.manage', 'app:tiny_tickets:service_requests.createOnBehalf', 'app:tiny_tickets:knowledge.viewAll', 'app:tiny_tickets:knowledge.create', 'app:tiny_tickets:knowledge.manage']);

        $tenantUsers = $this->users->forTenant($tenantId);

        $groups = [];
        if ($canSeeGroups) {
            foreach ($this->groups->forTenant($tenantId) as $group) {
                $count = 0;
                foreach ($tenantUsers as $user) {
                    if (!$user->active || !$user->isMemberOf($group->id)) {
                        continue;
                    }
                    $permissions = $this->config->permissionsForRoles($user->roles);
                    if (in_array('*', $permissions, true) || in_array('app:tiny_tickets:tickets.update', $permissions, true)) {
                        $count++;
                    }
                }
                $groups[] = $this->groupTransformer->toOption($group, $count);
            }
        }
        $meta['groups'] = $groups;

        $assignable = [];
        if ($canAssign) {
            foreach ($tenantUsers as $user) {
                $permissions = $this->config->permissionsForRoles($user->roles);
                if (!in_array('*', $permissions, true) && !in_array('app:tiny_tickets:tickets.update', $permissions, true)) {
                    continue;
                }
                $assignable[] = [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'active' => $user->active,
                    'groupIds' => array_values($user->groupIds),
                    'role' => $user->primaryRole(),
                    'roleLabel' => $this->config->roleLabel($user->primaryRole()),
                ];
            }
            usort($assignable, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        }
        $meta['assignableUsers'] = $assignable;

        // Asset form: only the non-decommissioned lifecycle statuses are selectable.
        $meta['assetEditStatuses'] = $this->config->editableAssetLifecycleStatuses();

        // Configuration items are exposed to staff (for linking incidents and
        // the asset register), never to requesters.
        $assetOptions = [];
        $ownedAssetOptions = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            if ($canSeeAssets) {
                $assetOptions[] = $this->assetTransformer->toOption($asset);
            }
            if ($asset->ownerId === $ctx->user->id) {
                $ownedAssetOptions[] = $this->assetTransformer->toOption($asset);
            }
        }
        $meta['assets'] = $assetOptions;
        $meta['ownedAssets'] = $ownedAssetOptions;

        // Owners available for asset records: all tenant users, with inactive
        // users marked so existing assignments stay visible and selectable.
        $assetOwners = [];
        if ($canAny($ctx, ['app:tiny_tickets:assets.view', 'app:tiny_tickets:assets.manage', 'app:tiny_tickets:problems.create', 'app:tiny_tickets:problems.manage', 'app:tiny_tickets:problems.close', 'app:tiny_tickets:service_catalog.manage'])) {
            foreach ($tenantUsers as $user) {
                $role = $user->primaryRole();
                $assetOwners[] = [
                    'id' => $user->id,
                    'name' => $user->name . ($user->active ? '' : ' (inactive)'),
                    'email' => $user->email,
                    'active' => $user->active,
                    'role' => $role,
                    'roleLabel' => $this->config->roleLabel($role),
                ];
            }
            usort($assetOwners, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        }
        $meta['assetOwners'] = $assetOwners;
        if (is_callable($this->moduleMeta)) {
            $meta = ($this->moduleMeta)($ctx, $meta);
        }
        $directory = $this->directories?->find($tenantId);
        $meta['tenantDirectory'] = [
            'configured' => $directory !== null,
            'enabled' => $directory?->enabled ?? false,
            'authSource' => $directory !== null ? 'ldap' : 'local',
        ];

        return $meta;
    }
}
