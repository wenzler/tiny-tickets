<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Dto\DrawerNodeDTO;

/** Core policy descriptors for Doc Drawer spaces, nodes, revisions, comments, manifests, connectors and archives. */
final class DrawerPolicies
{
    public const ROLE_READER = 'app:doc_drawer:drawer_reader';
    public const ROLE_AUTHOR = 'app:doc_drawer:drawer_author';
    public const ROLE_REVIEWER = 'app:doc_drawer:drawer_reviewer';
    public const ROLE_PUBLISHER = 'app:doc_drawer:drawer_publisher';
    public const ROLE_ADMIN = 'app:doc_drawer:drawer_admin';

    public const CORE_OPERATIONS = ['view', 'edit', 'review', 'publish', 'manage'];

    public const CORE_OPERATION_PERMISSIONS = [
        'view' => 'app:doc_drawer:drawer.view',
        'edit' => 'app:doc_drawer:drawer.edit',
        'review' => 'app:doc_drawer:drawer.review',
        'publish' => 'app:doc_drawer:drawer.publish',
        'manage' => 'app:doc_drawer:drawer.manage',
    ];

    public const DRAWER_OPERATIONS = [
        'view',
        'edit',
        'review',
        'publish',
        'manage',
        'comment',
        'resolve',
        'upload',
        'download',
        'create',
        'withdraw',
        'approve',
        'reject',
        'archive',
        'restore',
        'manage_access',
        'template_manage',
        'connector_manage',
        'connector_invoke',
        'manifest_create',
        'manifest_sign',
        'manifest_revoke',
        'manifest_verify',
        'view_restricted',
        'manage_drawers',
        'edit_any',
    ];

    public const NODE_OPERATIONS = [
        'view',
        'edit',
        'review',
        'publish',
        'manage',
        'comment',
        'resolve',
        'upload',
        'download',
        'create',
        'withdraw',
        'approve',
        'reject',
        'archive',
        'restore',
        'manifest_create',
        'manifest_sign',
        'manifest_revoke',
        'manifest_verify',
        'connector_invoke',
        'sign',
        'revoke',
        'verify',
    ];

    /**
     * Single role -> operation grant definition for Doc Drawer drawer roles.
     * The policy descriptor exposes this through the JSON security catalog and
     * DrawerAccessService derives legacy short permissions from it.
     *
     * @var array<string, string[]>
     */
    private const ROLE_GRANTS = [
        self::ROLE_READER => ['view', 'comment', 'download', 'manifest_verify', 'verify'],
        self::ROLE_AUTHOR => ['view', 'edit', 'comment', 'resolve', 'upload', 'download', 'create', 'withdraw', 'manifest_verify', 'verify'],
        self::ROLE_REVIEWER => ['view', 'review', 'comment', 'resolve', 'download', 'manifest_verify', 'verify'],
        self::ROLE_PUBLISHER => ['view', 'edit', 'review', 'publish', 'comment', 'resolve', 'upload', 'download', 'create', 'withdraw', 'approve', 'reject', 'manifest_create', 'manifest_sign', 'manifest_revoke', 'manifest_verify', 'connector_invoke', 'sign', 'revoke', 'verify'],
        self::ROLE_ADMIN => self::DRAWER_OPERATIONS,
    ];

    public const GOVERNANCE_ROLE_PREFERENCES = [
        'core:governance_manager' => [self::ROLE_ADMIN, 5],
        'core:tenant_administrator' => [self::ROLE_ADMIN, 5],
        'core:governance_board' => [self::ROLE_REVIEWER, 4],
        'core:governance_reviewer' => [self::ROLE_REVIEWER, 3],
        'core:governance_risk_manager' => [self::ROLE_REVIEWER, 3],
        'core:governance_auditor' => [self::ROLE_READER, 2],
    ];

    public const ROLE_LABELS = [
        self::ROLE_READER => 'Reader',
        self::ROLE_AUTHOR => 'Author',
        self::ROLE_REVIEWER => 'Reviewer',
        self::ROLE_PUBLISHER => 'Publisher',
        self::ROLE_ADMIN => 'Admin',
    ];

    /** @return array<string, string[]> */
    public static function roleOperationGrants(): array
    {
        return self::ROLE_GRANTS;
    }

    /** @return string[] */
    public static function roleGrants(): array
    {
        return array_keys(self::ROLE_GRANTS);
    }

    public static function roleLabel(string $role): string
    {
        if (isset(self::ROLE_LABELS[$role])) {
            return self::ROLE_LABELS[$role];
        }
        $tail = str_contains($role, ':') ? substr($role, strrpos($role, ':') + 1) : $role;
        return ucfirst(str_replace('drawer_', '', $tail));
    }

    public static function operationPermission(string $operation): string
    {
        return self::CORE_OPERATION_PERMISSIONS[$operation] ?? '';
    }

    public static function nodeObjectType(string $type): string
    {
        return match ($type) {
            'folder' => 'drawer_folder',
            'file' => 'drawer_file',
            default => 'drawer_page',
        };
    }

    /** @return array<string, mixed> */
    public static function drawerObject(DrawerDTO $drawer, array $effective = []): array
    {
        return [
            'id' => $drawer->id,
            'tenantId' => $drawer->tenantId,
            'drawerId' => $drawer->id,
            'key' => $drawer->key,
            'visibility' => $drawer->visibility,
            'archived' => $drawer->archived,
            'createdBy' => $drawer->createdBy,
            'effectivePermissions' => $effective,
        ];
    }

    /** @return array<string, mixed> */
    public static function nodeObject(DrawerNodeDTO $node, DrawerDTO $drawer, array $effective = []): array
    {
        return [
            'id' => $node->id,
            'tenantId' => $node->tenantId,
            'drawerId' => $node->drawerId,
            'parentId' => $node->parentId,
            'type' => $node->type,
            'archived' => $node->archived,
            'restricted' => $node->restricted,
            'inheritAccess' => $node->inheritAccess,
            'effectivePermissions' => $effective,
        ];
    }

    /** @return array<string, mixed> */
    public static function revisionObject(string $id, string $tenantId, string $drawerId, string $nodeId, array $effective = []): array
    {
        return ['id' => $id, 'tenantId' => $tenantId, 'drawerId' => $drawerId, 'nodeId' => $nodeId, 'effectivePermissions' => $effective];
    }

    /** @return array<string, mixed> */
    public static function commentObject(string $id, string $tenantId, string $drawerId, string $nodeId, array $effective = []): array
    {
        return ['id' => $id, 'tenantId' => $tenantId, 'drawerId' => $drawerId, 'nodeId' => $nodeId, 'effectivePermissions' => $effective];
    }

    /** @return array<string, mixed> */
    public static function manifestObject(string $id, string $tenantId, string $drawerId, string $nodeId, array $effective = []): array
    {
        return ['id' => $id, 'tenantId' => $tenantId, 'drawerId' => $drawerId, 'nodeId' => $nodeId, 'effectivePermissions' => $effective];
    }

    /** @return array<string, mixed> */
    public static function connectorObject(string $tenantId, ?string $id = null, array $effective = []): array
    {
        return ['id' => $id ?? 'connectors', 'tenantId' => $tenantId, 'effectivePermissions' => $effective];
    }

    /** @return array<string, mixed> */
    public static function archivePackageObject(string $tenantId, string $drawerId, array $effective = []): array
    {
        return ['id' => $drawerId, 'tenantId' => $tenantId, 'drawerId' => $drawerId, 'effectivePermissions' => $effective];
    }

    /** @return array<string, mixed> */
    public static function drawerPolicy(): array
    {
        $roleGrantsFor = static function (array $operations): array {
            $out = [];
            foreach (self::ROLE_GRANTS as $role => $granted) {
                $filtered = array_values(array_intersect($granted, $operations));
                if ($filtered !== []) {
                    $out[$role] = $filtered;
                }
            }
            return $out;
        };
        $acl = static fn (array $operations) => [[
            'operations' => $operations,
            'grants' => static function ($ctx, $obj, $operation = ''): bool {
                return is_array($obj) && !empty($obj['effectivePermissions'][$operation]);
            },
        ]];
        $aclOperationConfig = ['permissions' => [], 'scopeTypes' => ['tenant'], 'capabilityOnly' => true, 'skipTokenCheck' => true];
        $drawerOps = [];
        foreach (self::DRAWER_OPERATIONS as $operation) {
            if ($operation === 'manage_drawers') {
                $drawerOps[$operation] = ['permissions' => ['app:doc_drawer:drawer.manage'], 'scopeTypes' => ['tenant'], 'allowMasterOverride' => true];
            } elseif ($operation === 'edit_any') {
                $drawerOps[$operation] = ['permissions' => ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'], 'scopeTypes' => ['tenant'], 'allowMasterOverride' => true];
            } else {
                $drawerOps[$operation] = $aclOperationConfig;
            }
        }
        $nodeOps = [];
        foreach (self::NODE_OPERATIONS as $operation) {
            $nodeOps[$operation] = $aclOperationConfig;
        }

        $nodeObject = [
            'label' => 'Doc Drawer node',
            'operations' => $nodeOps,
            'acl' => $acl(self::NODE_OPERATIONS),
            'roleGrants' => $roleGrantsFor(self::NODE_OPERATIONS),
        ];

        return [
            'appId' => 'doc_drawer',
            'objectTypes' => [
                'drawer' => [
                    'label' => 'Doc Drawer drawer',
                    'operations' => $drawerOps,
                    'acl' => $acl(array_values(array_diff(self::DRAWER_OPERATIONS, ['manage_drawers', 'edit_any']))),
                    'roleGrants' => $roleGrantsFor(self::DRAWER_OPERATIONS),
                ],
                'drawer_node' => ['label' => 'Doc Drawer node (generic)'] + $nodeObject,
                'drawer_folder' => ['label' => 'Doc Drawer folder'] + $nodeObject,
                'drawer_page' => ['label' => 'Doc Drawer page'] + $nodeObject,
                'drawer_file' => ['label' => 'Doc Drawer file'] + $nodeObject,
                'drawer_revision' => [
                    'label' => 'Doc Drawer revision',
                    'operations' => array_fill_keys(['view', 'create', 'withdraw', 'approve', 'reject', 'publish'], $aclOperationConfig),
                    'acl' => $acl(['view', 'create', 'withdraw', 'approve', 'reject', 'publish']),
                    'roleGrants' => $roleGrantsFor(['view', 'create', 'withdraw', 'approve', 'reject', 'publish']),
                ],
                'drawer_comment' => [
                    'label' => 'Doc Drawer comment',
                    'operations' => array_fill_keys(['view', 'comment', 'resolve', 'delete'], $aclOperationConfig),
                    'acl' => $acl(['view', 'comment', 'resolve', 'delete']),
                    'roleGrants' => $roleGrantsFor(['view', 'comment', 'resolve']),
                ],
                'drawer_manifest' => [
                    'label' => 'Doc Drawer snapshot manifest',
                    'operations' => array_fill_keys(['view', 'manifest_create', 'manifest_sign', 'manifest_revoke', 'manifest_verify', 'sign', 'revoke', 'verify', 'download'], $aclOperationConfig),
                    'acl' => $acl(['view', 'manifest_create', 'manifest_sign', 'manifest_revoke', 'manifest_verify', 'sign', 'revoke', 'verify', 'download']),
                    'roleGrants' => $roleGrantsFor(['view', 'manifest_create', 'manifest_sign', 'manifest_revoke', 'manifest_verify', 'sign', 'revoke', 'verify']),
                ],
                'drawer_connector' => [
                    'label' => 'Doc Drawer connector',
                    'operations' => [
                        'view' => ['permissions' => ['app:doc_drawer:drawer.view', 'app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.review', 'app:doc_drawer:drawer.publish', 'app:doc_drawer:drawer.manage'], 'capabilityOnly' => true],
                        'manage' => ['permissions' => ['app:doc_drawer:drawer.manage'], 'scopeTypes' => ['tenant'], 'allowMasterOverride' => true],
                        'connector_invoke' => $aclOperationConfig,
                    ],
                    'acl' => $acl(['connector_invoke']),
                    'roleGrants' => $roleGrantsFor(['view', 'manage', 'connector_invoke']),
                ],
                'drawer_archive_package' => [
                    'label' => 'Doc Drawer archive package',
                    'operations' => [
                        'view' => ['permissions' => ['app:doc_drawer:drawer.manage', 'core:governance.manage', 'core:governance.view'], 'allowMasterOverride' => true],
                        'download' => ['permissions' => ['app:doc_drawer:drawer.manage', 'core:governance.manage', 'core:governance.view'], 'allowMasterOverride' => true],
                        'restore' => ['permissions' => ['app:doc_drawer:drawer.manage', 'core:governance.manage'], 'allowMasterOverride' => true],
                        'manage' => ['permissions' => ['app:doc_drawer:drawer.manage', 'core:governance.manage'], 'allowMasterOverride' => true],
                    ],
                ],
            ],
        ];
    }
}
