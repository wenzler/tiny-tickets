<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\AssetDTO;

/** Core policy descriptors and object projections for CMDB configuration items. */
final class AssetPolicies
{
    public const ACCESS_OPERATIONS = [
        'read',
        'update',
        'decommission',
        'reactivate',
        'upload_attachment',
        'delete_attachment',
    ];

    private const READ_PERMISSIONS = [
        'app:tiny_tickets:assets.view',
        'app:tiny_tickets:assets.manage',
        'app:tiny_tickets:ci.updateAny',
    ];

    private const REFERENCE_PERMISSIONS = [
        'app:tiny_tickets:assets.view',
        'app:tiny_tickets:assets.manage',
        'app:tiny_tickets:tickets.update',
        'app:tiny_tickets:changes.viewAll',
        'app:tiny_tickets:problems.viewAll',
        'app:tiny_tickets:problems.create',
        'app:tiny_tickets:problems.manage',
        'app:tiny_tickets:problems.close',
        'app:tiny_tickets:service_requests.viewAll',
        'app:tiny_tickets:service_requests.manage',
        'app:tiny_tickets:service_requests.createOnBehalf',
        'app:tiny_tickets:knowledge.viewAll',
        'app:tiny_tickets:knowledge.create',
        'app:tiny_tickets:knowledge.manage',
    ];

    /** @return array<string, mixed> */
    public static function assetObject(AssetDTO $asset): array
    {
        return [
            'id' => $asset->id,
            'tenantId' => $asset->tenantId,
            'type' => $asset->type,
            'lifecycleStatus' => $asset->lifecycleStatus,
            'ownerId' => $asset->ownerId,
            'supportGroupId' => $asset->supportGroupId,
            'groupId' => $asset->supportGroupId,
            'assetIds' => [$asset->id],
            'queueIds' => $asset->supportGroupId !== null ? [$asset->supportGroupId] : [],
        ];
    }

    /** @return array<string, mixed> */
    public static function assetPolicy(): array
    {
        $scopeTypes = ['ci', 'queue'];
        $scopeFields = [
            'ci' => ['id', 'assetId', 'assetIds'],
            'queue' => ['groupId', 'supportGroupId', 'queueIds'],
        ];
        $scopedManage = [
            'permissions' => ['app:tiny_tickets:assets.manage'],
            'tenantPermissions' => ['app:tiny_tickets:assets.manage'],
            'scopeTypes' => $scopeTypes,
            'scopeFields' => $scopeFields,
            'skipTokenCheck' => true,
        ];
        $scopedUpdate = [
            'permissions' => ['app:tiny_tickets:assets.manage'],
            'tenantPermissions' => ['app:tiny_tickets:assets.manage', 'app:tiny_tickets:ci.updateAny'],
            'scopeTypes' => $scopeTypes,
            'scopeFields' => $scopeFields,
            'skipTokenCheck' => true,
        ];
        $capability = static fn (array $permissions): array => [
            'permissions' => $permissions,
            'capabilityOnly' => true,
        ];

        return [
            'appId' => 'tiny_tickets',
            'objectTypes' => [
                'asset' => [
                    'label' => 'Configuration item',
                    'allowMasterOverride' => true,
                    'scopeTypes' => $scopeTypes,
                    'operations' => [
                        'read' => [
                            'permissions' => self::READ_PERMISSIONS,
                            'tenantPermissions' => self::READ_PERMISSIONS,
                            'scopeTypes' => $scopeTypes,
                            'scopeFields' => $scopeFields,
                            'skipTokenCheck' => true,
                        ],
                        'reference' => [
                            'permissions' => self::REFERENCE_PERMISSIONS,
                            'tenantPermissions' => self::REFERENCE_PERMISSIONS,
                            'scopeTypes' => $scopeTypes,
                            'scopeFields' => $scopeFields,
                            'skipTokenCheck' => true,
                        ],
                        'admin_reference' => [
                            'permissions' => ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'],
                            'capabilityOnly' => true,
                        ],
                        'create' => $capability(['app:tiny_tickets:assets.manage', 'app:tiny_tickets:ci.register']),
                        'manage_capability' => $capability(['app:tiny_tickets:assets.manage', 'app:tiny_tickets:ci.updateAny']),
                        'manage_asset_capability' => $capability(['app:tiny_tickets:assets.manage']),
                        'manage' => $scopedUpdate,
                        'manage_asset' => $scopedManage,
                        'update' => $scopedUpdate,
                        'decommission' => $scopedManage,
                        'reactivate' => $scopedManage,
                        'upload_attachment' => $capability(['app:tiny_tickets:assets.manage', 'app:tiny_tickets:ci.updateAny']),
                        'delete_attachment' => $capability(['app:tiny_tickets:assets.manage', 'app:tiny_tickets:ci.updateAny']),
                    ],
                    'ownership' => [
                        [
                            'operations' => ['read'],
                            'matches' => static fn ($ctx, $obj): bool => is_array($obj)
                                && ($obj['ownerId'] ?? null) !== null
                                && (string) $obj['ownerId'] === (string) ($ctx->user->id ?? ''),
                        ],
                    ],
                    'constraints' => [
                        [
                            'operations' => ['update', 'decommission'],
                            'check' => static function ($ctx, $obj) {
                                if (!is_array($obj)) {
                                    return null;
                                }
                                return (string) ($obj['lifecycleStatus'] ?? '') !== 'decommissioned' ? null : false;
                            },
                        ],
                        [
                            'operations' => ['reactivate'],
                            'check' => static function ($ctx, $obj) {
                                if (!is_array($obj)) {
                                    return null;
                                }
                                return (string) ($obj['lifecycleStatus'] ?? '') === 'decommissioned' ? null : false;
                            },
                        ],
                    ],
                ],
            ],
        ];
    }
}
