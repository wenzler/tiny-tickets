<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Dto\DrawerNodeDTO;

/** Doc Drawer role-operation matrix, object helpers and governance-role preferences.
 *
 * Doc Drawer roles/capabilities are owned by the framework AppModel role pack;
 * this class supplies direct service-layer role matrices and object projections
 * used by DrawerAccessService and DrawerService without legacy route-policy descriptors. */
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


}
