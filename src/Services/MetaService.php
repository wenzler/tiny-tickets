<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\TenantDirectoryRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\AssetDTO;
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
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?FieldAccessService $fields = null,
        private readonly ?RolePackRegistry $rolePacks = null,
    ) {
    }

    /** @return string[] */
    private function permissionsForRoles(array $roles): array
    {
        $out = [];
        foreach ($roles as $roleId) {
            $permissions = $this->config->permissionsForRole((string) $roleId);
            if ($this->rolePacks !== null) {
                foreach ($this->rolePacks->roleDefinitions() as $id => $role) {
                    if ($id !== (string) $roleId) {
                        continue;
                    }
                    foreach (array_merge($role->capabilities, is_array($role->metadata['authContextPermissions'] ?? null) ? $role->metadata['authContextPermissions'] : []) as $permission) {
                        if (is_string($permission) && trim($permission) !== '' && !in_array(trim($permission), $permissions, true)) {
                            $permissions[] = trim($permission);
                        }
                    }
                }
                foreach ($this->rolePacks->mappedCapabilitiesForRole((string) $roleId) as $permission) {
                    if (!in_array($permission, $permissions, true)) {
                        $permissions[] = $permission;
                    }
                }
            }
            foreach ($permissions as $permission) {
                if (!in_array($permission, $out, true)) {
                    $out[] = $permission;
                }
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function build(AuthContextDTO $ctx): array
    {
        $meta = $this->config->all();
        $tenantId = $ctx->tenant->id;
        if ($this->rolePacks !== null) {
            $roles = is_array($meta['roles'] ?? null) ? $meta['roles'] : [];
            $knownRoles = [];
            foreach ($roles as $role) {
                if (is_array($role) && is_string($role['id'] ?? null)) {
                    $knownRoles[$role['id']] = true;
                }
            }
            $permissions = is_array($meta['permissions'] ?? null) ? $meta['permissions'] : [];
            foreach ($this->rolePacks->roleDefinitions() as $roleId => $role) {
                if (!isset($knownRoles[$roleId])) {
                    $roles[] = [
                        'id' => $roleId,
                        'label' => $role->label,
                        'description' => $role->description,
                        'rank' => (int) ($role->metadata['rank'] ?? 0),
                        'color' => (string) ($role->metadata['color'] ?? 'secondary'),
                        'permission' => $role->capabilities[0] ?? '',
                    ];
                }
                $permissions[$roleId] = $this->permissionsForRoles([$roleId]);
            }
            $meta['roles'] = array_values($roles);
            $meta['permissions'] = $permissions;
        }
        $canAny = static function (AuthContextDTO $ctx, array $permissions): bool {
            foreach ($permissions as $permission) {
                if ($ctx->can($permission)) {
                    return true;
                }
            }
            return false;
        };
        $canSeeGroups = $canAny($ctx, ['app:tiny_tickets:tickets.update', 'core:admin.groups', 'core:admin.users', 'core:delegated.groups', 'core:delegated.users', 'app:tiny_tickets:problems.create', 'app:tiny_tickets:problems.manage', 'app:tiny_tickets:problems.close', 'app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:service_requests.manage', 'app:tiny_tickets:service_requests.createOnBehalf', 'app:tiny_tickets:service_catalog.manage']);
        $canAssign = $ctx->can('app:tiny_tickets:tickets.assign') || $ctx->can('app:tiny_tickets:tickets.update');
        $tenantUsers = $this->users->forTenant($tenantId);

        $groups = [];
        if ($canSeeGroups) {
            foreach ($this->groups->forTenant($tenantId) as $group) {
                $count = 0;
                foreach ($tenantUsers as $user) {
                    if (!$user->active || !$user->isMemberOf($group->id)) {
                        continue;
                    }
                    $permissions = $this->permissionsForRoles($user->roles);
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
                $permissions = $this->permissionsForRoles($user->roles);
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
                ];
            }
            usort($assignable, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        }
        $meta['assignableUsers'] = $assignable;

        $teamCandidates = [];
        if ($canSeeGroups) {
            foreach ($tenantUsers as $user) {
                if ($user->accountType === 'service' || $user->apiOnly) {
                    continue;
                }
                $teamCandidates[] = [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'active' => $user->active,
                    'role' => $user->primaryRole(),
                ];
            }
            usort($teamCandidates, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        }
        $meta['teamCandidates'] = $teamCandidates;

        // Asset form: only the non-decommissioned lifecycle statuses are selectable.
        $meta['assetEditStatuses'] = $this->config->editableAssetLifecycleStatuses();

        // Configuration items are exposed to staff (for linking incidents and
        // the asset register), never to requesters.
        $assetOptions = [];
        $ownedAssetOptions = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            $object = AssetPolicies::assetObject($asset);
            $access = $this->authorization !== null
                ? $this->authorization->accessMap($ctx, 'asset', $object, AssetPolicies::ACCESS_OPERATIONS)
                : ['read' => true, 'update' => false, 'decommission' => false, 'reactivate' => false, 'upload_attachment' => false, 'delete_attachment' => false];
            $canReference = $this->authorization === null
                ? $canAny($ctx, ['app:tiny_tickets:assets.view', 'app:tiny_tickets:assets.manage'])
                : $this->authorization->isVisible($ctx, 'asset', $object, 'reference');
            if ($canReference) {
                $assetOptions[] = $this->assetTransformer->toOption($asset) + ['access' => $access];
            }
            if ($asset->ownerId === $ctx->user->id) {
                $ownedAssetOptions[] = $this->assetTransformer->toOption($asset) + ['access' => $access];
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
                ];
            }
            usort($assetOwners, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        }
        $meta['assetOwners'] = $assetOwners;
        if (is_callable($this->moduleMeta)) {
            $meta = ($this->moduleMeta)($ctx, $meta);
        }
        $delegated = $this->config->get('delegatedAdministration', []);
        $meta['delegatedAdminAreas'] = is_array($delegated) && is_array($delegated['areas'] ?? null) ? array_values($delegated['areas']) : [];
        if ($this->fields !== null) {
            $meta['fieldPermissions'] = $this->fields->metadata($ctx);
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
