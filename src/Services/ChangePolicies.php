<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\ChangeDTO;
use TinyTickets\Dto\ReleaseDTO;

/** Core policy descriptors for change management, templates, calendar windows and releases. */
final class ChangePolicies
{
    private const VIEW_PERMISSIONS = ['app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.manage'];

    /** @param array<string, AssetDTO> $assetsById */
    public static function changeObject(ChangeDTO $change, array $assetsById = []): array
    {
        $ownerIds = [];
        foreach ($change->assetIds as $assetId) {
            $asset = $assetsById[$assetId] ?? null;
            if ($asset !== null && $asset->ownerId !== null && $asset->ownerId !== '' && !in_array($asset->ownerId, $ownerIds, true)) {
                $ownerIds[] = $asset->ownerId;
            }
        }
        return self::changeScopeObject($change->assetIds, $assetsById) + [
            'id' => $change->id,
            'tenantId' => $change->tenantId,
            'status' => $change->status,
            'archived' => $change->archived,
            'createdById' => $change->createdById,
            'assetOwnerIds' => $ownerIds,
        ];
    }

    /** @param string[] $assetIds @param array<string, AssetDTO> $assetsById */
    public static function changeScopeObject(array $assetIds, array $assetsById = []): array
    {
        $queueIds = [];
        foreach ($assetIds as $assetId) {
            $asset = $assetsById[$assetId] ?? null;
            if ($asset !== null && $asset->supportGroupId !== null && $asset->supportGroupId !== '') {
                $queueIds[] = $asset->supportGroupId;
            }
        }
        return [
            'assetIds' => array_values($assetIds),
            'queueIds' => array_values(array_unique($queueIds)),
            'groupId' => $queueIds[0] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public static function changeTemplateObject(array $template): array
    {
        return [
            'id' => (string) ($template['id'] ?? ''),
            'tenantId' => (string) ($template['tenantId'] ?? ''),
            'active' => (bool) ($template['active'] ?? true),
        ];
    }

    /** @return array<string, mixed> */
    public static function calendarWindowObject(array $window): array
    {
        return [
            'id' => (string) ($window['id'] ?? ''),
            'tenantId' => (string) ($window['tenantId'] ?? ''),
            'type' => (string) ($window['type'] ?? ''),
            'assetIds' => array_values(is_array($window['assetIds'] ?? null) ? $window['assetIds'] : []),
        ];
    }

    /**
     * @param array<string, ChangeDTO> $changesById
     * @param array<string, AssetDTO> $assetsById
     * @return array<string, mixed>
     */
    public static function releaseObject(ReleaseDTO $release, array $changesById = [], array $assetsById = []): array
    {
        $assetIds = [];
        foreach ($release->changeIds as $changeId) {
            $change = $changesById[$changeId] ?? null;
            if ($change === null) {
                continue;
            }
            foreach ($change->assetIds as $assetId) {
                if (!in_array($assetId, $assetIds, true)) {
                    $assetIds[] = $assetId;
                }
            }
        }
        $supportGroups = [];
        foreach ($assetIds as $assetId) {
            $asset = $assetsById[$assetId] ?? null;
            $supportGroups[$assetId] = $asset?->supportGroupId;
        }
        return [
            'id' => $release->id,
            'tenantId' => $release->tenantId,
            'status' => $release->status,
            'archived' => $release->archived,
            'assetIds' => $assetIds,
            'assetSupportGroups' => $supportGroups,
            'supportGroupId' => $release->supportGroupId,
        ];
    }

    /** @return array<string, mixed> */
    public static function changePolicy(): array
    {
        $readHook = static fn ($ctx, $obj): bool => self::changeReadFullAllowed($ctx, is_array($obj) ? $obj : []);
        $basicHook = static fn ($ctx, $obj): bool => self::changeReadBasicAllowed($ctx, is_array($obj) ? $obj : []);
        $scoped = static fn (array $permissions): array => [
            'permissions' => $permissions,
            'tenantPermissions' => $permissions,
            'scopeTypes' => ['ci', 'queue'],
            'scopeFields' => ['ci' => ['assetIds'], 'queue' => ['queueIds', 'groupId']],
        ];

        return [
            'appId' => 'tiny_tickets',
            'objectTypes' => [
                'change' => [
                    'label' => 'Change',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['ci', 'queue'],
                    'operations' => [
                        'read_full' => [
                            'permissions' => ['app:tiny_tickets:changes.viewAll'],
                            'scopeTypes' => [],
                            'skipTokenCheck' => true,
                        ],
                        'read_basic' => [
                            'permissions' => [],
                            'scopeTypes' => [],
                            'skipTokenCheck' => true,
                        ],
                        'create' => [
                            'permissions' => ['app:tiny_tickets:changes.manage'],
                            'capabilityOnly' => true,
                        ],
                        'manage' => $scoped(['app:tiny_tickets:changes.manage']),
                        'update' => $scoped(['app:tiny_tickets:changes.manage']),
                        'submit' => $scoped(['app:tiny_tickets:changes.manage']),
                        'start' => $scoped(['app:tiny_tickets:changes.manage']),
                        'complete' => $scoped(['app:tiny_tickets:changes.manage']),
                        'cancel' => $scoped(['app:tiny_tickets:changes.manage']),
                        'approve' => $scoped(['app:tiny_tickets:changes.approve']),
                        'reject' => $scoped(['app:tiny_tickets:changes.approve']),
                    ],
                    'acl' => [
                        ['operations' => ['read_full'], 'grants' => $readHook],
                        ['operations' => ['read_basic'], 'grants' => $basicHook],
                    ],
                ],
                'change_template' => [
                    'label' => 'Change template',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => ['permissions' => self::VIEW_PERMISSIONS, 'capabilityOnly' => true],
                        'manage' => ['permissions' => ['app:tiny_tickets:changes.manage'], 'capabilityOnly' => true],
                    ],
                ],
                'change_calendar_window' => [
                    'label' => 'Change calendar window',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => ['permissions' => self::VIEW_PERMISSIONS, 'capabilityOnly' => true],
                        'manage' => ['permissions' => ['app:tiny_tickets:changes.manage'], 'capabilityOnly' => true],
                    ],
                ],
                'release' => [
                    'label' => 'Release',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['tenant'],
                    'operations' => [
                        'read' => [
                            'permissions' => self::VIEW_PERMISSIONS,
                            'scopeTypes' => [],
                            'skipTokenCheck' => true,
                        ],
                        'manage' => [
                            'permissions' => ['app:tiny_tickets:changes.manage'],
                            'scopeTypes' => [],
                            'skipTokenCheck' => true,
                        ],
                        'create' => [
                            'permissions' => ['app:tiny_tickets:changes.manage'],
                            'scopeTypes' => [],
                            'skipTokenCheck' => true,
                        ],
                        'update' => [
                            'permissions' => ['app:tiny_tickets:changes.manage'],
                            'scopeTypes' => [],
                            'skipTokenCheck' => true,
                        ],
                        'mark_ready' => [
                            'permissions' => ['app:tiny_tickets:changes.manage'],
                            'scopeTypes' => [],
                            'skipTokenCheck' => true,
                        ],
                        'start' => [
                            'permissions' => ['app:tiny_tickets:changes.manage'],
                            'scopeTypes' => [],
                            'skipTokenCheck' => true,
                        ],
                        'record_outcome' => [
                            'permissions' => ['app:tiny_tickets:changes.manage'],
                            'scopeTypes' => [],
                            'skipTokenCheck' => true,
                        ],
                        'cancel' => [
                            'permissions' => ['app:tiny_tickets:changes.manage'],
                            'scopeTypes' => [],
                            'skipTokenCheck' => true,
                        ],
                    ],
                    'acl' => [
                        ['operations' => ['read'], 'grants' => static fn ($ctx, $obj): bool => self::releaseViewAllowed($ctx, is_array($obj) ? $obj : [])],
                        ['operations' => ['manage', 'create', 'update', 'mark_ready', 'start', 'record_outcome', 'cancel'], 'grants' => static fn ($ctx, $obj): bool => self::releaseManageAllowed($ctx, is_array($obj) ? $obj : [])],
                    ],
                ],
            ],
        ];
    }

    private static function changeReadFullAllowed($ctx, array $object): bool
    {
        if (!$ctx->can('app:tiny_tickets:changes.viewAll')) {
            return false;
        }
        if ($ctx->tenantCan('app:tiny_tickets:changes.viewAll')) {
            return true;
        }
        $assetIds = array_values(is_array($object['assetIds'] ?? null) ? $object['assetIds'] : []);
        $queueIds = array_values(is_array($object['queueIds'] ?? null) ? $object['queueIds'] : []);
        if ($assetIds !== [] && $ctx->allowsScoped('app:tiny_tickets:changes.viewAll', 'ci', $assetIds)) {
            return true;
        }
        return $queueIds !== [] && $ctx->allowsScoped('app:tiny_tickets:changes.viewAll', 'queue', $queueIds);
    }

    private static function changeReadBasicAllowed($ctx, array $object): bool
    {
        if (!in_array((string) ($object['status'] ?? ''), ['approved', 'in_progress', 'completed', 'failed'], true)) {
            return false;
        }
        $ownerIds = array_values(is_array($object['assetOwnerIds'] ?? null) ? $object['assetOwnerIds'] : []);
        return $ownerIds !== [] && in_array((string) ($ctx->user->id ?? ''), $ownerIds, true);
    }

    private static function releaseViewAllowed($ctx, array $object): bool
    {
        foreach (self::VIEW_PERMISSIONS as $permission) {
            if ($ctx->tenantCan($permission)) {
                return true;
            }
        }
        $assetIds = array_values(is_array($object['assetIds'] ?? null) ? $object['assetIds'] : []);
        $supportGroupId = $object['supportGroupId'] ?? null;
        $assetGroups = is_array($object['assetSupportGroups'] ?? null) ? $object['assetSupportGroups'] : [];
        return self::scopeCovers($ctx, self::VIEW_PERMISSIONS, $assetIds, $assetGroups, is_string($supportGroupId) ? $supportGroupId : null, true);
    }

    private static function releaseManageAllowed($ctx, array $object): bool
    {
        if (!$ctx->can('app:tiny_tickets:changes.manage')) {
            return false;
        }
        if ($ctx->tenantCan('app:tiny_tickets:changes.manage')) {
            return true;
        }
        $assetIds = array_values(is_array($object['assetIds'] ?? null) ? $object['assetIds'] : []);
        $supportGroupId = $object['supportGroupId'] ?? null;
        $assetGroups = is_array($object['assetSupportGroups'] ?? null) ? $object['assetSupportGroups'] : [];
        return self::scopeCovers($ctx, ['app:tiny_tickets:changes.manage'], $assetIds, $assetGroups, is_string($supportGroupId) ? $supportGroupId : null, true);
    }

    /**
     * @param string[] $permissions
     * @param string[] $assetIds
     * @param array<string, ?string> $assetGroups
     */
    private static function scopeCovers($ctx, array $permissions, array $assetIds, array $assetGroups, ?string $supportGroupId, bool $requireGroup): bool
    {
        foreach ($permissions as $permission) {
            if ($ctx->tenantCan($permission)) {
                return true;
            }
        }
        if ($assetIds === []) {
            if ($supportGroupId === null || $supportGroupId === '') {
                return false;
            }
            foreach ($permissions as $permission) {
                if ($ctx->can($permission) && $ctx->allowsScoped($permission, 'queue', [$supportGroupId])) {
                    return true;
                }
            }
            return false;
        }
        foreach ($permissions as $permission) {
            if (!$ctx->can($permission)) {
                continue;
            }
            $allCovered = true;
            foreach ($assetIds as $assetId) {
                $covered = $ctx->allowsScoped($permission, 'ci', [$assetId]);
                $groupId = $assetGroups[$assetId] ?? null;
                if (!$covered && is_string($groupId) && $groupId !== '') {
                    $covered = $ctx->allowsScoped($permission, 'queue', [$groupId]);
                }
                if (!$covered) {
                    $allCovered = false;
                    break;
                }
            }
            if (!$allCovered) {
                continue;
            }
            if ($requireGroup && $supportGroupId !== null && $supportGroupId !== '' && !$ctx->allowsScoped($permission, 'queue', [$supportGroupId])) {
                continue;
            }
            return true;
        }
        return false;
    }
}
