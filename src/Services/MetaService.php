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
        private readonly ?CategoryService $categoryService = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(AuthContextDTO $ctx): array
    {
        $meta = $this->config->all();
        $tenantId = $ctx->tenant->id;
        $canSeeGroups = $ctx->can('tickets.update') || $ctx->can('admin.groups');
        $canAssign = $ctx->can('tickets.assign') || $ctx->can('tickets.update');
        // Change roles need CI options for the change form even if they are not
        // incident agents; owners always get a small ownedAssets list for "My CIs".
        $canSeeAssets = $ctx->can('assets.view') || $ctx->can('tickets.update') || $ctx->can('changes.viewAll');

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
                    if (in_array('*', $permissions, true) || in_array('tickets.update', $permissions, true)) {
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
                if (!in_array('*', $permissions, true) && !in_array('tickets.update', $permissions, true)) {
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
        if ($ctx->can('assets.view') || $ctx->can('assets.manage')) {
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
        if ($this->categoryService !== null) {
            $customIncident = array_values(array_filter($this->categoryService->listFor($ctx, 'incident'), static fn($c) => !$c['base']));
            $categories = [];
            foreach (($meta['categories'] ?? []) as $cat) { $categories[] = $cat; }
            foreach ($customIncident as $cat) { $categories[] = ['id' => $cat['id'], 'label' => $cat['label'], 'subcategories' => []]; }
            $meta['categories'] = $categories;
            $meta['changeCategories'] = $this->categoryService->optionsFor($tenantId, 'change');
            $meta['problemCategories'] = $this->categoryService->optionsFor($tenantId, 'problem');
            $meta['serviceRequestCategories'] = $this->categoryService->optionsFor($tenantId, 'service_request');
            $meta['knowledgeCategories'] = $this->categoryService->optionsFor($tenantId, 'knowledge');
            $meta['assetCategories'] = $this->categoryService->optionsFor($tenantId, 'asset');
        }
        $assetOptionsList = $meta['assets'] ?? [];
        $pick = static function (array $rows, array $types): array {
            return array_map(static fn($a) => ['id' => $a['id'], 'label' => $a['label']], array_values(array_filter($rows, static fn($a) => in_array($a['type'] ?? '', $types, true))));
        };
        $meta['assetRooms'] = $pick($assetOptionsList, ['room']);
        $meta['assetRacks'] = $pick($assetOptionsList, ['rack']);
        $meta['assetNetworks'] = $pick($assetOptionsList, ['network']);
        $meta['assetSwitches'] = $pick($assetOptionsList, ['switch']);
        $directory = $this->directories?->find($tenantId);
        $meta['tenantDirectory'] = [
            'configured' => $directory !== null,
            'enabled' => $directory?->enabled ?? false,
            'authSource' => $directory !== null ? 'ldap' : 'local',
        ];

        return $meta;
    }
}
