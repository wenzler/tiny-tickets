<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;

/**
 * Authorization policies for Skywriter.
 *
 * Fleet sites are platform infrastructure: they live in the platform control
 * store and only platform-authorized actors may create, change or delete them.
 * A redacted read projection is visible to tenant viewers so workload
 * operations can reference sites. Tenant workload operations and observed
 * projections always follow tenant isolation, read/work/approve separation and
 * read-only enforcement in the service layer.
 */
final class SkywriterPolicies
{
    public const ROLE_PLATFORM_ADMIN = 'app:skywriter:platform_admin';
    public const ROLE_PLATFORM_OPERATOR = 'app:skywriter:platform_operator';
    public const ROLE_SITE_OPERATOR = 'app:skywriter:site_operator';
    public const ROLE_TENANT_OPERATOR = 'app:skywriter:tenant_operator';
    public const ROLE_APPROVER = 'app:skywriter:approver';
    public const ROLE_VIEWER = 'app:skywriter:viewer';
    public const ROLE_PROVIDER_AGENT = 'app:skywriter:provider_agent';
    public const ROLE_BILLING_ADMIN = 'app:skywriter:billing_admin';
    public const ROLE_BILLING_APPROVER = 'app:skywriter:billing_approver';
    public const ROLE_TEAM_MANAGER = 'app:skywriter:team_manager';
    public const ROLE_TEAM_CONSUMER = 'app:skywriter:team_consumer';

    public const ROLE_LABELS = [
        self::ROLE_PLATFORM_ADMIN => 'Skywriter platform administrator',
        self::ROLE_PLATFORM_OPERATOR => 'Skywriter platform operator',
        self::ROLE_SITE_OPERATOR => 'Skywriter site operator',
        self::ROLE_TENANT_OPERATOR => 'Skywriter tenant operator',
        self::ROLE_APPROVER => 'Skywriter approver',
        self::ROLE_VIEWER => 'Skywriter viewer',
        self::ROLE_PROVIDER_AGENT => 'Skywriter provider agent',
        self::ROLE_BILLING_ADMIN => 'Skywriter billing administrator',
        self::ROLE_BILLING_APPROVER => 'Skywriter billing approver',
        self::ROLE_TEAM_MANAGER => 'Skywriter team manager',
        self::ROLE_TEAM_CONSUMER => 'Skywriter team consumer',
    ];

    public const SITE_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'fence', 'unfence'];
    public const CLUSTER_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'rebalance'];
    public const HOST_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'transition', 'enroll', 'reimage', 'retire', 'fence', 'unfence', 'drain', 'evacuate', 'resume', 'replace'];
    public const HOST_IMAGE_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage'];
    public const HOST_CONFIG_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage'];
    public const STORAGE_FLEET_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage'];
    public const NETWORK_FLEET_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage'];
    public const VOLUME_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'clone'];
    public const SNAPSHOT_OPERATIONS = ['read', 'create', 'delete', 'manage'];
    public const QUOTA_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'evaluate'];
    public const IP_ALLOCATION_OPERATIONS = ['read', 'create', 'delete', 'manage', 'release'];
    public const NETWORK_ACL_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage'];
    public const VM_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'start', 'stop', 'restart', 'clone', 'snapshot', 'console', 'attach_volume', 'detach_volume', 'attach_network', 'detach_network', 'migrate', 'evacuate'];
    public const VM_SIMPLE_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage'];
    public const TEMPLATE_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'clone', 'convert'];
    public const CONSOLE_SESSION_OPERATIONS = ['read', 'create', 'start', 'end', 'manage'];
    public const LEASE_OPERATIONS = ['read', 'manage', 'acquire', 'renew', 'release'];
    public const SECRET_REF_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'deactivate'];
    public const USAGE_OPERATIONS = ['read', 'ingest'];
    public const RATE_CARD_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'approve'];
    public const BILLING_ACCOUNT_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage'];
    public const INVOICE_DRAFT_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'approve', 'export', 'void'];
    public const BILLING_REPORT_OPERATIONS = ['read', 'export'];
    public const OPERATION_OPERATIONS = ['read', 'create', 'manage', 'update', 'delete', 'cancel', 'retry'];
    public const PLAN_OPERATIONS = ['read', 'create', 'manage', 'update', 'delete', 'cancel', 'retry', 'rollback', 'pause', 'resume', 'approve'];
    public const SITE_CELL_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'enroll', 'rotate', 'revoke', 'heartbeat', 'refresh', 'sync', 'relay_ack'];
    public const SITE_SNAPSHOT_OPERATIONS = ['read', 'create', 'verify', 'delete', 'manage'];
    public const CONTROL_PLANE_OPERATIONS = ['read', 'manage', 'refresh', 'failover', 'fence', 'unfence'];
    public const HEALING_POLICY_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'pause', 'resume', 'evaluate', 'kill_switch'];
    public const HEALING_ACTION_OPERATIONS = ['read'];
    public const ROLLOUT_OPERATIONS = ['read', 'create', 'update', 'manage', 'pause', 'resume', 'abort', 'rollback', 'approve', 'delete'];
    public const BACKUP_POLICY_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'backup'];
    public const REPLICATION_POLICY_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'sync'];
    public const RESTORE_POINT_OPERATIONS = ['read', 'verify', 'delete'];
    public const RECOVERY_PLAN_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage', 'drill', 'failover', 'failback', 'execute', 'approve'];
    public const ALERT_RULE_OPERATIONS = ['read', 'create', 'update', 'delete', 'manage'];
    public const ALERT_OPERATIONS = ['read', 'acknowledge', 'resolve', 'suppress'];
    public const HEALTH_OPERATIONS = ['read', 'evaluate', 'scan'];
    public const CMDB_LINK_OPERATIONS = ['read', 'link', 'unlink', 'reconcile', 'manage'];
    public const ENROLLMENT_OPERATIONS = ['read', 'issue', 'claim', 'rotate', 'revoke', 'delete'];
    public const IDENTITY_CREDENTIAL_OPERATIONS = ['read', 'rotate', 'revoke'];
    public const CONSOLE_SIGNING_KEY_OPERATIONS = ['read', 'rotate', 'revoke'];
    public const PRODUCTION_READINESS_OPERATIONS = ['read'];
    public const OBSERVATION_OPERATIONS = ['read'];
    public const AUDIT_OPERATIONS = ['read'];
    public const SETTINGS_OPERATIONS = ['read', 'manage'];
    public const PROVIDER_OPERATIONS = ['health', 'capabilities', 'ingest', 'observed', 'operations', 'plans', 'usage', 'heartbeat'];
    public const WORKSPACE_OPERATIONS = ['read', 'operate', 'manage_sites', 'manage_hosts', 'manage_storage', 'manage_networks', 'manage_vms', 'console_use', 'manage_plans', 'manage_site_cells', 'manage_control_plane', 'manage_healing', 'manage_rollouts', 'manage_recovery', 'manage_alerts', 'manage_cmdb', 'manage_enrollment', 'manage_billing', 'approve_billing', 'manage_settings', 'approve', 'view_audit', 'provider_health'];

    public static function roleLabel(string $role): string
    {
        if (isset(self::ROLE_LABELS[$role])) {
            return self::ROLE_LABELS[$role];
        }
        $tail = str_contains($role, ':') ? substr($role, strrpos($role, ':') + 1) : $role;
        return ucfirst(str_replace('_', ' ', $tail));
    }

    /**
     * Platform-scoped authority check. Permission lists are flattened on the
     * AuthContext, so platform object mutations must verify a platform/global
     * scope rather than relying on `$ctx->can()` alone.
     */
    public static function platformPermission(AuthContextDTO $ctx, string $permission): bool
    {
        if (!$ctx->tokenAllows($permission)) {
            return false;
        }
        if ($ctx->isPlatformAdmin()) {
            return true;
        }
        foreach (($ctx->user?->assignments ?? []) as $assignment) {
            if ($assignment->scopeType !== RoleAssignmentDTO::SCOPE_PLATFORM) {
                continue;
            }
            if ($ctx->roleAllows($assignment->role, $permission)) {
                return true;
            }
        }
        return false;
    }

    public static function siteReadable(AuthContextDTO $ctx): bool
    {
        if (!$ctx->tokenAllows('app:skywriter:view')) {
            return false;
        }
        return $ctx->isPlatformAdmin()
            || $ctx->can('app:skywriter:view')
            || self::platformPermission($ctx, 'app:skywriter:view');
    }

    public static function siteMutable(AuthContextDTO $ctx): bool
    {
        return self::platformPermission($ctx, 'app:skywriter:site.manage')
            || ($ctx->isPlatformAdmin() && $ctx->tokenAllows('app:skywriter:site.manage'));
    }

    public static function fleetReadable(AuthContextDTO $ctx): bool
    {
        return self::siteReadable($ctx);
    }

    public static function controlPlaneMutable(AuthContextDTO $ctx): bool
    {
        return self::platformPermission($ctx, 'app:skywriter:site.manage')
            || ($ctx->isPlatformAdmin() && $ctx->tokenAllows('app:skywriter:site.manage'));
    }

    public static function fleetMutable(AuthContextDTO $ctx): bool
    {
        return self::platformPermission($ctx, 'app:skywriter:host.manage')
            || ($ctx->isPlatformAdmin() && $ctx->tokenAllows('app:skywriter:host.manage'));
    }

    public static function storageFleetMutable(AuthContextDTO $ctx): bool
    {
        return self::platformPermission($ctx, 'app:skywriter:storage.manage')
            || ($ctx->isPlatformAdmin() && $ctx->tokenAllows('app:skywriter:storage.manage'));
    }

    public static function networkFleetMutable(AuthContextDTO $ctx): bool
    {
        return self::platformPermission($ctx, 'app:skywriter:network.manage')
            || ($ctx->isPlatformAdmin() && $ctx->tokenAllows('app:skywriter:network.manage'));
    }

    public static function vmTenantMutable(AuthContextDTO $ctx): bool
    {
        return $ctx->tokenAllows('app:skywriter:vm.manage') && $ctx->can('app:skywriter:vm.manage');
    }

    public static function consoleUsable(AuthContextDTO $ctx): bool
    {
        return $ctx->tokenAllows('app:skywriter:console.use') && $ctx->can('app:skywriter:console.use');
    }

    /** @return array<string, mixed> */
    public static function fleetObject(array $row, string $id = 'fleet'): array
    {
        return [
            'id' => (string) ($row['id'] ?? $id),
            'scope' => 'platform',
            'siteId' => (string) ($row['siteId'] ?? ''),
            'state' => (string) ($row['state'] ?? ($row['status'] ?? '')),
        ];
    }

    /** @return array<string, mixed> */
    public static function siteObject(array $site): array
    {
        return [
            'id' => (string) ($site['id'] ?? 'site'),
            'scope' => 'platform',
            'name' => (string) ($site['name'] ?? ''),
            'status' => (string) ($site['status'] ?? 'requested'),
        ];
    }

    /** @return array<string, mixed> */
    public static function operationObject(array $operation): array
    {
        return [
            'id' => (string) ($operation['id'] ?? 'operation'),
            'tenantId' => (string) ($operation['tenantId'] ?? ''),
            'siteId' => (string) ($operation['siteId'] ?? ''),
            'type' => (string) ($operation['type'] ?? ''),
            'status' => (string) ($operation['status'] ?? 'queued'),
        ];
    }

    /** @return array<string, mixed> */
    public static function siteCellObject(array $cell): array
    {
        return [
            'id' => (string) ($cell['id'] ?? 'site_cell'),
            'siteId' => (string) ($cell['siteId'] ?? ''),
            'status' => (string) ($cell['status'] ?? 'pending'),
            'scope' => 'platform',
        ];
    }

    /** @return array<string, mixed> */
    public static function siteSnapshotObject(array $snapshot): array
    {
        return [
            'id' => (string) ($snapshot['id'] ?? 'site_snapshot'),
            'siteId' => (string) ($snapshot['siteId'] ?? ''),
            'scope' => 'platform',
        ];
    }

    /** @return array<string, mixed> */
    public static function planObject(array $plan): array
    {
        return [
            'id' => (string) ($plan['id'] ?? 'plan'),
            'tenantId' => (string) ($plan['tenantId'] ?? ''),
            'siteId' => (string) ($plan['siteId'] ?? ''),
            'type' => (string) ($plan['type'] ?? ''),
            'status' => (string) ($plan['status'] ?? 'draft'),
        ];
    }

    /** @return array<string, mixed> */
    public static function observationObject(array $observation): array
    {
        return [
            'id' => (string) ($observation['id'] ?? 'observation'),
            'tenantId' => (string) ($observation['tenantId'] ?? ''),
            'siteId' => (string) ($observation['siteId'] ?? ''),
            'resourceType' => (string) ($observation['resourceType'] ?? 'site'),
            'resourceId' => (string) ($observation['resourceId'] ?? ''),
        ];
    }

    /** @return array<string, mixed> */
    public static function workspaceObject(string $tenantId): array
    {
        return ['id' => 'skywriter', 'tenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function settingsObject(string $tenantId): array
    {
        return ['id' => 'skywriter_settings', 'tenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function providerObject(string $tenantId): array
    {
        return ['id' => 'skywriter_provider', 'tenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function policy(): array
    {
        $siteConstraint = static function ($ctx, $obj, $operation = null): bool {
            return $ctx instanceof AuthContextDTO && self::siteMutable($ctx) ? true : false;
        };
        $siteReadConstraint = static function ($ctx, $obj, $operation = null): ?bool {
            return $ctx instanceof AuthContextDTO && self::siteReadable($ctx) ? true : null;
        };
        $fleetConstraint = static function ($ctx, $obj, $operation = null): bool {
            return $ctx instanceof AuthContextDTO && self::fleetMutable($ctx) ? true : false;
        };
        $fleetReadConstraint = static function ($ctx, $obj, $operation = null): ?bool {
            return $ctx instanceof AuthContextDTO && self::fleetReadable($ctx) ? true : null;
        };
        $storageFleetConstraint = static function ($ctx, $obj, $operation = null): bool {
            return $ctx instanceof AuthContextDTO && self::storageFleetMutable($ctx) ? true : false;
        };
        $networkFleetConstraint = static function ($ctx, $obj, $operation = null): bool {
            return $ctx instanceof AuthContextDTO && self::networkFleetMutable($ctx) ? true : false;
        };
        $fleetReadOnlyGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read'],
            self::ROLE_PLATFORM_OPERATOR => ['read'],
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read'],
            self::ROLE_TEAM_CONSUMER => ['read'],
        ];
        $fleetManageGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read'],
            self::ROLE_TEAM_CONSUMER => ['read'],
        ];
        $hostManageGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'update', 'delete', 'manage', 'transition', 'enroll', 'reimage', 'retire', 'fence', 'unfence', 'drain', 'evacuate', 'resume', 'replace'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'transition', 'enroll', 'reimage', 'retire', 'fence', 'unfence', 'drain', 'evacuate', 'resume', 'replace'],
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $tenantStorageGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'update', 'delete', 'manage', 'clone'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'clone'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'clone'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'clone'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read', 'create', 'update', 'delete', 'manage', 'clone'],
            self::ROLE_TEAM_CONSUMER => ['read'],
        ];
        $tenantNetworkGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'update', 'delete', 'manage', 'release'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'release'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'release'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'release'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read', 'create', 'update', 'delete', 'manage', 'release'],
            self::ROLE_TEAM_CONSUMER => ['read'],
        ];
        $snapshotGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'delete', 'manage'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'delete', 'manage'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'delete', 'manage'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'delete', 'manage'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read', 'create', 'delete', 'manage'],
            self::ROLE_TEAM_CONSUMER => ['read'],
        ];
        $quotaGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'update', 'delete', 'manage', 'evaluate'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'evaluate'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'evaluate'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'evaluate'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read', 'create', 'update', 'delete', 'manage', 'evaluate'],
            self::ROLE_TEAM_CONSUMER => ['read'],
        ];
        $networkAclGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_TEAM_CONSUMER => ['read'],
        ];
        $ipAllocationGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'delete', 'manage', 'release'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'delete', 'manage', 'release'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'delete', 'manage', 'release'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'delete', 'manage', 'release'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read', 'create', 'delete', 'manage', 'release'],
            self::ROLE_TEAM_CONSUMER => ['read'],
        ];
        $vmGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'update', 'delete', 'manage', 'start', 'stop', 'restart', 'clone', 'snapshot', 'console', 'attach_volume', 'detach_volume', 'attach_network', 'detach_network', 'migrate', 'evacuate'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'start', 'stop', 'restart', 'clone', 'snapshot', 'console', 'attach_volume', 'detach_volume', 'attach_network', 'detach_network', 'migrate', 'evacuate'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'start', 'stop', 'restart', 'clone', 'snapshot', 'console', 'attach_volume', 'detach_volume', 'attach_network', 'detach_network', 'migrate', 'evacuate'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'start', 'stop', 'restart', 'clone', 'snapshot', 'console', 'attach_volume', 'detach_volume', 'attach_network', 'detach_network', 'migrate', 'evacuate'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read', 'create', 'update', 'delete', 'manage', 'start', 'stop', 'restart', 'clone', 'snapshot', 'console', 'attach_volume', 'detach_volume', 'attach_network', 'detach_network', 'migrate', 'evacuate'],
            self::ROLE_TEAM_CONSUMER => ['read', 'console'],
        ];
        $vmSimpleGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_TEAM_CONSUMER => ['read'],
        ];
        $templateGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'update', 'delete', 'manage', 'clone', 'convert'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'clone', 'convert'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'clone', 'convert'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'clone', 'convert'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read', 'create', 'update', 'delete', 'manage', 'clone', 'convert'],
            self::ROLE_TEAM_CONSUMER => ['read'],
        ];
        $consoleSessionGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'start', 'end', 'manage'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'start', 'end', 'manage'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'start', 'end', 'manage'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'start', 'end', 'manage'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read', 'create', 'start', 'end', 'manage'],
            self::ROLE_TEAM_CONSUMER => ['read', 'create', 'start', 'end'],
        ];
        $leaseGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'manage', 'acquire', 'renew', 'release'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'manage', 'acquire', 'renew', 'release'],
            self::ROLE_SITE_OPERATOR => ['read', 'manage', 'acquire', 'renew', 'release'],
            self::ROLE_TENANT_OPERATOR => ['read', 'manage', 'acquire', 'renew', 'release'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $usageGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'ingest'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'ingest'],
            self::ROLE_SITE_OPERATOR => ['read', 'ingest'],
            self::ROLE_TENANT_OPERATOR => ['read', 'ingest'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_BILLING_ADMIN => ['read'],
            self::ROLE_BILLING_APPROVER => ['read'],
        ];
        $rateCardGrants = [
            self::ROLE_PLATFORM_ADMIN => self::RATE_CARD_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => ['read'],
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_BILLING_ADMIN => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_BILLING_APPROVER => ['read', 'approve'],
        ];
        $billingAccountGrants = [
            self::ROLE_PLATFORM_ADMIN => self::BILLING_ACCOUNT_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => ['read'],
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_BILLING_ADMIN => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_BILLING_APPROVER => ['read'],
        ];
        $invoiceDraftGrants = [
            self::ROLE_PLATFORM_ADMIN => self::INVOICE_DRAFT_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => ['read'],
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_BILLING_ADMIN => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_BILLING_APPROVER => ['read', 'approve', 'export', 'void'],
        ];
        $billingReportGrants = [
            self::ROLE_PLATFORM_ADMIN => self::BILLING_REPORT_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => ['read', 'export'],
            self::ROLE_SITE_OPERATOR => ['read', 'export'],
            self::ROLE_TENANT_OPERATOR => ['read', 'export'],
            self::ROLE_APPROVER => ['read', 'export'],
            self::ROLE_VIEWER => ['read', 'export'],
            self::ROLE_BILLING_ADMIN => ['read', 'export'],
            self::ROLE_BILLING_APPROVER => ['read', 'export'],
        ];
        $secretRefGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'update', 'delete', 'manage', 'deactivate'],
            self::ROLE_PLATFORM_OPERATOR => ['read'],
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $operationGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'manage', 'update', 'delete', 'cancel', 'retry'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'manage', 'update', 'delete', 'cancel', 'retry'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'manage', 'update', 'cancel', 'retry'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'manage', 'update', 'cancel', 'retry'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $planGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'manage', 'update', 'delete', 'cancel', 'retry', 'rollback', 'pause', 'resume', 'approve'],
            self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'manage', 'update', 'delete', 'cancel', 'retry', 'rollback', 'pause', 'resume', 'approve'],
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'manage', 'cancel', 'retry', 'rollback', 'pause', 'resume'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'manage', 'cancel', 'retry', 'rollback', 'pause', 'resume'],
            self::ROLE_APPROVER => ['read', 'approve'],
            self::ROLE_VIEWER => ['read'],
        ];
        $siteCellGrants = [
            self::ROLE_PLATFORM_ADMIN => self::SITE_CELL_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::SITE_CELL_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $siteSnapshotGrants = [
            self::ROLE_PLATFORM_ADMIN => self::SITE_SNAPSHOT_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::SITE_SNAPSHOT_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $controlPlaneGrants = [
            self::ROLE_PLATFORM_ADMIN => self::CONTROL_PLANE_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::CONTROL_PLANE_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $healingPolicyGrants = [
            self::ROLE_PLATFORM_ADMIN => self::HEALING_POLICY_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::HEALING_POLICY_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'pause', 'resume', 'evaluate'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'pause', 'resume', 'evaluate'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $healingActionGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read'],
            self::ROLE_PLATFORM_OPERATOR => ['read'],
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $rolloutGrants = [
            self::ROLE_PLATFORM_ADMIN => self::ROLLOUT_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::ROLLOUT_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read', 'approve'],
            self::ROLE_VIEWER => ['read'],
        ];
        $backupPolicyGrants = [
            self::ROLE_PLATFORM_ADMIN => self::BACKUP_POLICY_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::BACKUP_POLICY_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'backup'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'backup'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $replicationPolicyGrants = [
            self::ROLE_PLATFORM_ADMIN => self::REPLICATION_POLICY_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::REPLICATION_POLICY_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'sync'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'sync'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $restorePointGrants = [
            self::ROLE_PLATFORM_ADMIN => self::RESTORE_POINT_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::RESTORE_POINT_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read', 'verify'],
            self::ROLE_TENANT_OPERATOR => ['read', 'verify'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $recoveryPlanGrants = [
            self::ROLE_PLATFORM_ADMIN => self::RECOVERY_PLAN_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::RECOVERY_PLAN_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'drill', 'execute'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'drill', 'failover', 'failback', 'execute'],
            self::ROLE_APPROVER => ['read', 'approve'],
            self::ROLE_VIEWER => ['read'],
        ];
        $recoveryRunGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read'],
            self::ROLE_PLATFORM_OPERATOR => ['read'],
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $alertRuleGrants = [
            self::ROLE_PLATFORM_ADMIN => self::ALERT_RULE_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::ALERT_RULE_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_TENANT_OPERATOR => ['read', 'create', 'update', 'delete', 'manage'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $alertGrants = [
            self::ROLE_PLATFORM_ADMIN => self::ALERT_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::ALERT_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read', 'acknowledge', 'resolve', 'suppress'],
            self::ROLE_TENANT_OPERATOR => ['read', 'acknowledge', 'resolve', 'suppress'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $enrollmentGrants = [
            self::ROLE_PLATFORM_ADMIN => self::ENROLLMENT_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::ENROLLMENT_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $identityCredentialGrants = [
            self::ROLE_PLATFORM_ADMIN => self::IDENTITY_CREDENTIAL_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::IDENTITY_CREDENTIAL_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $consoleSigningKeyGrants = [
            self::ROLE_PLATFORM_ADMIN => self::CONSOLE_SIGNING_KEY_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::CONSOLE_SIGNING_KEY_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $readinessGrants = [
            self::ROLE_PLATFORM_ADMIN => ['read'],
            self::ROLE_PLATFORM_OPERATOR => ['read'],
            self::ROLE_SITE_OPERATOR => ['read'],
            self::ROLE_TENANT_OPERATOR => ['read'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $enrollmentConstraint = static function ($ctx, $obj, $operation = null): bool {
            if (!$ctx instanceof AuthContextDTO) return false;
            return self::platformPermission($ctx, 'app:skywriter:enrollment.manage')
                || ($ctx->isPlatformAdmin() && $ctx->tokenAllows('app:skywriter:enrollment.manage'));
        };
        $healthGrants = [
            self::ROLE_PLATFORM_ADMIN => self::HEALTH_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::HEALTH_OPERATIONS,
            self::ROLE_SITE_OPERATOR => self::HEALTH_OPERATIONS,
            self::ROLE_TENANT_OPERATOR => self::HEALTH_OPERATIONS,
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
        ];
        $observabilityScopeConstraint = static function ($ctx, $obj, $operation = null): bool {
            if (!$ctx instanceof AuthContextDTO) return false;
            if (!$ctx->tokenAllows('app:skywriter:alerts.manage') || !$ctx->can('app:skywriter:alerts.manage')) return false;
            $scope = (string) ($obj['scope'] ?? 'tenant');
            if (in_array($scope, ['platform', 'site'], true)) return self::fleetMutable($ctx);
            return true;
        };
        $healthManageConstraint = static function ($ctx, $obj, $operation = null): bool {
            return $ctx instanceof AuthContextDTO && $ctx->tokenAllows('app:skywriter:alerts.manage') && $ctx->can('app:skywriter:alerts.manage');
        };
        $guestImageConstraint = static function ($ctx, $obj, $operation = null): bool {
            if (!$ctx instanceof AuthContextDTO) return false;
            if (($obj['scope'] ?? 'tenant') === 'platform') {
                return self::fleetMutable($ctx) && $ctx->tokenAllows('app:skywriter:vm.manage') && $ctx->can('app:skywriter:vm.manage');
            }
            return $ctx->tokenAllows('app:skywriter:vm.manage') && $ctx->can('app:skywriter:vm.manage');
        };
        $cmdbLinkScopeConstraint = static function ($ctx, $obj, $operation = null): bool {
            if (!$ctx instanceof AuthContextDTO) return false;
            if (!$ctx->tokenAllows('app:skywriter:cmdb.manage') || !$ctx->can('app:skywriter:cmdb.manage')) return false;
            if (($obj['scope'] ?? 'tenant') === 'platform') return self::fleetMutable($ctx);
            return true;
        };
        $cmdbLinkReadConstraint = static function ($ctx, $obj, $operation = null): ?bool {
            if (!$ctx instanceof AuthContextDTO) return false;
            if (($obj['scope'] ?? 'tenant') === 'platform') return self::fleetMutable($ctx);
            return true;
        };
        $cmdbLinkGrants = [
            self::ROLE_PLATFORM_ADMIN => self::CMDB_LINK_OPERATIONS,
            self::ROLE_PLATFORM_OPERATOR => self::CMDB_LINK_OPERATIONS,
            self::ROLE_SITE_OPERATOR => ['read', 'link', 'unlink', 'reconcile'],
            self::ROLE_TENANT_OPERATOR => ['read', 'link', 'unlink', 'reconcile'],
            self::ROLE_APPROVER => ['read'],
            self::ROLE_VIEWER => ['read'],
            self::ROLE_BILLING_ADMIN => ['read'],
            self::ROLE_BILLING_APPROVER => ['read'],
            self::ROLE_TEAM_MANAGER => ['read', 'link', 'unlink', 'reconcile', 'manage'],
            self::ROLE_TEAM_CONSUMER => ['read'],
        ];
        $recoveryScopeConstraint = static function ($ctx, $obj, $operation = null): bool {
            if (!$ctx instanceof AuthContextDTO) return false;
            if (!$ctx->tokenAllows('app:skywriter:recovery.manage') || !$ctx->can('app:skywriter:recovery.manage')) return false;
            $scope = (string) ($obj['scope'] ?? 'tenant');
            if (in_array($scope, ['platform', 'site'], true)) return self::fleetMutable($ctx);
            return true;
        };
        $healingScopeConstraint = static function ($ctx, $obj, $operation = null): bool {
            if (!$ctx instanceof AuthContextDTO) return false;
            if (!$ctx->tokenAllows('app:skywriter:healing.manage') || !$ctx->can('app:skywriter:healing.manage')) return false;
            $scope = (string) ($obj['scope'] ?? '');
            if (in_array($scope, ['platform', 'site', 'cluster', 'host'], true) || $operation === 'kill_switch') return self::fleetMutable($ctx);
            return true;
        };
        $objectTypes = [
            'skywriter_site' => [
                'label' => 'Skywriter site',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:site.manage'],
                    'update' => ['permission' => 'app:skywriter:site.manage'],
                    'delete' => ['permission' => 'app:skywriter:site.manage'],
                    'manage' => ['permission' => 'app:skywriter:site.manage'],
                    'fence' => ['permission' => 'app:skywriter:site.manage'],
                    'unfence' => ['permission' => 'app:skywriter:site.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $siteReadConstraint],
                    ['operations' => ['create', 'update', 'delete', 'manage', 'fence', 'unfence'], 'check' => $siteConstraint],
                ],
                'roleGrants' => [
                    self::ROLE_PLATFORM_ADMIN => self::SITE_OPERATIONS,
                    self::ROLE_PLATFORM_OPERATOR => self::SITE_OPERATIONS,
                    self::ROLE_SITE_OPERATOR => ['read'],
                    self::ROLE_TENANT_OPERATOR => ['read'],
                    self::ROLE_APPROVER => ['read'],
                    self::ROLE_VIEWER => ['read'],

                    self::ROLE_TEAM_MANAGER => ['read'],
                    self::ROLE_TEAM_CONSUMER => ['read'],                ],
            ],
            'skywriter_cluster' => [
                'label' => 'Skywriter cluster',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:host.manage'],
                    'update' => ['permission' => 'app:skywriter:host.manage'],
                    'delete' => ['permission' => 'app:skywriter:host.manage'],
                    'manage' => ['permission' => 'app:skywriter:host.manage'],
                    'rebalance' => ['permission' => 'app:skywriter:host.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $fleetReadConstraint],
                    ['operations' => ['create', 'update', 'delete', 'manage', 'rebalance'], 'check' => $fleetConstraint],
                ],
                'roleGrants' => [
                    self::ROLE_PLATFORM_ADMIN => ['read', 'create', 'update', 'delete', 'manage', 'rebalance'],
                    self::ROLE_PLATFORM_OPERATOR => ['read', 'create', 'update', 'delete', 'manage', 'rebalance'],
                    self::ROLE_SITE_OPERATOR => ['read'],
                    self::ROLE_TENANT_OPERATOR => ['read'],
                    self::ROLE_APPROVER => ['read'],
                    self::ROLE_VIEWER => ['read'],

                    self::ROLE_TEAM_MANAGER => ['read'],
                    self::ROLE_TEAM_CONSUMER => ['read'],                ],
            ],
            'skywriter_kvm_host' => [
                'label' => 'Skywriter KVM host',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:host.manage'],
                    'update' => ['permission' => 'app:skywriter:host.manage'],
                    'delete' => ['permission' => 'app:skywriter:host.manage'],
                    'manage' => ['permission' => 'app:skywriter:host.manage'],
                    'transition' => ['permission' => 'app:skywriter:host.manage'],
                    'enroll' => ['permission' => 'app:skywriter:host.manage'],
                    'reimage' => ['permission' => 'app:skywriter:host.manage'],
                    'retire' => ['permission' => 'app:skywriter:host.manage'],
                    'fence' => ['permission' => 'app:skywriter:host.manage'],
                    'unfence' => ['permission' => 'app:skywriter:host.manage'],
                    'drain' => ['permission' => 'app:skywriter:host.manage'],
                    'evacuate' => ['permission' => 'app:skywriter:host.manage'],
                    'resume' => ['permission' => 'app:skywriter:host.manage'],
                    'replace' => ['permission' => 'app:skywriter:host.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $fleetReadConstraint],
                    ['operations' => ['create', 'update', 'delete', 'manage', 'transition', 'enroll', 'reimage', 'retire', 'fence', 'unfence', 'drain', 'evacuate', 'resume', 'replace'], 'check' => $fleetConstraint],
                ],
                'roleGrants' => $hostManageGrants,
            ],
            'skywriter_host_image' => [
                'label' => 'Skywriter host image',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:host.manage'],
                    'update' => ['permission' => 'app:skywriter:host.manage'],
                    'delete' => ['permission' => 'app:skywriter:host.manage'],
                    'manage' => ['permission' => 'app:skywriter:host.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $fleetReadConstraint],
                    ['operations' => ['create', 'update', 'delete', 'manage'], 'check' => $fleetConstraint],
                ],
                'roleGrants' => $fleetManageGrants,
            ],
            'skywriter_host_config' => [
                'label' => 'Skywriter host configuration',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:host.manage'],
                    'update' => ['permission' => 'app:skywriter:host.manage'],
                    'delete' => ['permission' => 'app:skywriter:host.manage'],
                    'manage' => ['permission' => 'app:skywriter:host.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $fleetReadConstraint],
                    ['operations' => ['create', 'update', 'delete', 'manage'], 'check' => $fleetConstraint],
                ],
                'roleGrants' => $fleetManageGrants,
            ],
            'skywriter_storage_cluster' => [
                'label' => 'Skywriter storage cluster',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:storage.manage'],
                    'update' => ['permission' => 'app:skywriter:storage.manage'],
                    'delete' => ['permission' => 'app:skywriter:storage.manage'],
                    'manage' => ['permission' => 'app:skywriter:storage.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $fleetReadConstraint],
                    ['operations' => ['create', 'update', 'delete', 'manage'], 'check' => $storageFleetConstraint],
                ],
                'roleGrants' => $fleetManageGrants,
            ],
            'skywriter_storage_pool' => [
                'label' => 'Skywriter storage pool',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:storage.manage'],
                    'update' => ['permission' => 'app:skywriter:storage.manage'],
                    'delete' => ['permission' => 'app:skywriter:storage.manage'],
                    'manage' => ['permission' => 'app:skywriter:storage.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $fleetReadConstraint],
                    ['operations' => ['create', 'update', 'delete', 'manage'], 'check' => $storageFleetConstraint],
                ],
                'roleGrants' => $fleetManageGrants,
            ],
            'skywriter_network' => [
                'label' => 'Skywriter network',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:network.manage'],
                    'update' => ['permission' => 'app:skywriter:network.manage'],
                    'delete' => ['permission' => 'app:skywriter:network.manage'],
                    'manage' => ['permission' => 'app:skywriter:network.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $fleetReadConstraint],
                    ['operations' => ['create', 'update', 'delete', 'manage'], 'check' => $networkFleetConstraint],
                ],
                'roleGrants' => $fleetManageGrants,
            ],
            'skywriter_subnet' => [
                'label' => 'Skywriter subnet',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:network.manage'],
                    'update' => ['permission' => 'app:skywriter:network.manage'],
                    'delete' => ['permission' => 'app:skywriter:network.manage'],
                    'manage' => ['permission' => 'app:skywriter:network.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $fleetReadConstraint],
                    ['operations' => ['create', 'update', 'delete', 'manage'], 'check' => $networkFleetConstraint],
                ],
                'roleGrants' => $fleetManageGrants,
            ],
            'skywriter_fabric_profile' => [
                'label' => 'Skywriter fabric profile',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:network.manage'],
                    'update' => ['permission' => 'app:skywriter:network.manage'],
                    'delete' => ['permission' => 'app:skywriter:network.manage'],
                    'manage' => ['permission' => 'app:skywriter:network.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $fleetReadConstraint],
                    ['operations' => ['create', 'update', 'delete', 'manage'], 'check' => $networkFleetConstraint],
                ],
                'roleGrants' => $fleetManageGrants,
            ],
            'skywriter_volume' => [
                'label' => 'Skywriter volume',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:storage.manage'],
                    'update' => ['permission' => 'app:skywriter:storage.manage'],
                    'delete' => ['permission' => 'app:skywriter:storage.manage'],
                    'manage' => ['permission' => 'app:skywriter:storage.manage'],
                    'clone' => ['permission' => 'app:skywriter:storage.manage'],
                ],
                'roleGrants' => $tenantStorageGrants,
            ],
            'skywriter_snapshot' => [
                'label' => 'Skywriter snapshot',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:storage.manage'],
                    'delete' => ['permission' => 'app:skywriter:storage.manage'],
                    'manage' => ['permission' => 'app:skywriter:storage.manage'],
                ],
                'roleGrants' => $snapshotGrants,
            ],
            'skywriter_quota' => [
                'label' => 'Skywriter quota',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:storage.manage'],
                    'update' => ['permission' => 'app:skywriter:storage.manage'],
                    'delete' => ['permission' => 'app:skywriter:storage.manage'],
                    'manage' => ['permission' => 'app:skywriter:storage.manage'],
                    'evaluate' => ['permission' => 'app:skywriter:storage.manage'],
                ],
                'roleGrants' => $quotaGrants,
            ],
            'skywriter_ip_allocation' => [
                'label' => 'Skywriter IP allocation',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:network.manage'],
                    'delete' => ['permission' => 'app:skywriter:network.manage'],
                    'manage' => ['permission' => 'app:skywriter:network.manage'],
                    'release' => ['permission' => 'app:skywriter:network.manage'],
                ],
                'roleGrants' => $ipAllocationGrants,
            ],
            'skywriter_network_acl' => [
                'label' => 'Skywriter network ACL',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:network.manage'],
                    'update' => ['permission' => 'app:skywriter:network.manage'],
                    'delete' => ['permission' => 'app:skywriter:network.manage'],
                    'manage' => ['permission' => 'app:skywriter:network.manage'],
                ],
                'roleGrants' => $networkAclGrants,
            ],
            'skywriter_vm_spec' => [
                'label' => 'Skywriter VM spec',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:vm.manage'],
                    'update' => ['permission' => 'app:skywriter:vm.manage'],
                    'delete' => ['permission' => 'app:skywriter:vm.manage'],
                    'manage' => ['permission' => 'app:skywriter:vm.manage'],
                ],
                'roleGrants' => $vmSimpleGrants,
            ],
            'skywriter_vm_pool' => [
                'label' => 'Skywriter VM pool',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:vm.manage'],
                    'update' => ['permission' => 'app:skywriter:vm.manage'],
                    'delete' => ['permission' => 'app:skywriter:vm.manage'],
                    'manage' => ['permission' => 'app:skywriter:vm.manage'],
                ],
                'roleGrants' => $vmSimpleGrants,
            ],
            'skywriter_virtual_machine' => [
                'label' => 'Skywriter virtual machine',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:vm.manage'],
                    'update' => ['permission' => 'app:skywriter:vm.manage'],
                    'delete' => ['permission' => 'app:skywriter:vm.manage'],
                    'manage' => ['permission' => 'app:skywriter:vm.manage'],
                    'start' => ['permission' => 'app:skywriter:vm.manage'],
                    'stop' => ['permission' => 'app:skywriter:vm.manage'],
                    'restart' => ['permission' => 'app:skywriter:vm.manage'],
                    'clone' => ['permission' => 'app:skywriter:vm.manage'],
                    'snapshot' => ['permission' => 'app:skywriter:vm.manage'],
                    'console' => ['permission' => 'app:skywriter:console.use'],
                    'attach_volume' => ['permission' => 'app:skywriter:vm.manage'],
                    'detach_volume' => ['permission' => 'app:skywriter:vm.manage'],
                    'attach_network' => ['permission' => 'app:skywriter:vm.manage'],
                    'detach_network' => ['permission' => 'app:skywriter:vm.manage'],
                    'migrate' => ['permission' => 'app:skywriter:vm.manage'],
                    'evacuate' => ['permission' => 'app:skywriter:vm.manage'],
                ],
                'roleGrants' => $vmGrants,
            ],
            'skywriter_template' => [
                'label' => 'Skywriter VM template',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:vm.manage'],
                    'update' => ['permission' => 'app:skywriter:vm.manage'],
                    'delete' => ['permission' => 'app:skywriter:vm.manage'],
                    'manage' => ['permission' => 'app:skywriter:vm.manage'],
                    'clone' => ['permission' => 'app:skywriter:vm.manage'],
                    'convert' => ['permission' => 'app:skywriter:vm.manage'],
                ],
                'roleGrants' => $templateGrants,
            ],
            'skywriter_iso' => [
                'label' => 'Skywriter ISO media',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:vm.manage'],
                    'update' => ['permission' => 'app:skywriter:vm.manage'],
                    'delete' => ['permission' => 'app:skywriter:vm.manage'],
                    'manage' => ['permission' => 'app:skywriter:vm.manage'],
                ],
                'roleGrants' => $vmSimpleGrants,
            ],
            'skywriter_console_session' => [
                'label' => 'Skywriter console session',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:console.use'],
                    'start' => ['permission' => 'app:skywriter:console.use'],
                    'end' => ['permission' => 'app:skywriter:console.use'],
                    'manage' => ['permission' => 'app:skywriter:console.use'],
                ],
                'roleGrants' => $consoleSessionGrants,
            ],
            'skywriter_lease' => [
                'label' => 'Skywriter operation lease',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'manage' => ['permission' => 'app:skywriter:operation.manage'],
                    'acquire' => ['permission' => 'app:skywriter:operation.manage'],
                    'renew' => ['permission' => 'app:skywriter:operation.manage'],
                    'release' => ['permission' => 'app:skywriter:operation.manage'],
                ],
                'roleGrants' => $leaseGrants,
            ],
            'skywriter_usage' => [
                'label' => 'Skywriter usage summary',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'ingest' => ['permission' => 'app:skywriter:operation.manage'],
                ],
                'roleGrants' => $usageGrants,
            ],
            'skywriter_rate_card' => [
                'label' => 'Skywriter rate card',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:billing.manage'],
                    'update' => ['permission' => 'app:skywriter:billing.manage'],
                    'delete' => ['permission' => 'app:skywriter:billing.manage'],
                    'manage' => ['permission' => 'app:skywriter:billing.manage'],
                    'approve' => ['permission' => 'app:skywriter:billing.approve'],
                ],
                'roleGrants' => $rateCardGrants,
            ],
            'skywriter_billing_account' => [
                'label' => 'Skywriter billing account',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:billing.manage'],
                    'update' => ['permission' => 'app:skywriter:billing.manage'],
                    'delete' => ['permission' => 'app:skywriter:billing.manage'],
                    'manage' => ['permission' => 'app:skywriter:billing.manage'],
                ],
                'roleGrants' => $billingAccountGrants,
            ],
            'skywriter_invoice_draft' => [
                'label' => 'Skywriter invoice draft',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:billing.manage'],
                    'update' => ['permission' => 'app:skywriter:billing.manage'],
                    'delete' => ['permission' => 'app:skywriter:billing.manage'],
                    'manage' => ['permission' => 'app:skywriter:billing.manage'],
                    'approve' => ['permission' => 'app:skywriter:billing.approve'],
                    'export' => ['permission' => 'app:skywriter:billing.approve'],
                    'void' => ['permission' => 'app:skywriter:billing.approve'],
                ],
                'roleGrants' => $invoiceDraftGrants,
            ],
            'skywriter_billing_report' => [
                'label' => 'Skywriter billing showback report',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'export' => ['permission' => 'app:skywriter:view'],
                ],
                'roleGrants' => $billingReportGrants,
            ],
            'skywriter_secret_ref' => [
                'label' => 'Skywriter secret reference',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'platform'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:secret.manage'],
                    'update' => ['permission' => 'app:skywriter:secret.manage'],
                    'delete' => ['permission' => 'app:skywriter:secret.manage'],
                    'manage' => ['permission' => 'app:skywriter:secret.manage'],
                    'deactivate' => ['permission' => 'app:skywriter:secret.manage'],
                ],
                'roleGrants' => $secretRefGrants,
            ],
            'skywriter_operation' => [
                'label' => 'Skywriter operation',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:operation.manage'],
                    'manage' => ['permission' => 'app:skywriter:operation.manage'],
                    'update' => ['permission' => 'app:skywriter:operation.manage'],
                    'delete' => ['permission' => 'app:skywriter:operation.manage'],
                    'cancel' => ['permission' => 'app:skywriter:operation.manage'],
                    'retry' => ['permission' => 'app:skywriter:operation.manage'],
                ],
                'roleGrants' => $operationGrants,
            ],
            'skywriter_site_cell' => [
                'label' => 'Skywriter site cell',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:site.manage'],
                    'update' => ['permission' => 'app:skywriter:site.manage'],
                    'delete' => ['permission' => 'app:skywriter:site.manage'],
                    'manage' => ['permission' => 'app:skywriter:site.manage'],
                    'enroll' => ['permission' => 'app:skywriter:site.manage'],
                    'rotate' => ['permission' => 'app:skywriter:site.manage'],
                    'revoke' => ['permission' => 'app:skywriter:site.manage'],
                    'heartbeat' => ['permission' => 'app:skywriter:site.manage'],
                    'refresh' => ['permission' => 'app:skywriter:site.manage'],
                    'sync' => ['permission' => 'app:skywriter:site.manage'],
                    'relay_ack' => ['permission' => 'app:skywriter:site.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $siteReadConstraint],
                    ['operations' => ['create', 'update', 'delete', 'manage', 'enroll', 'rotate', 'revoke', 'heartbeat', 'refresh', 'sync', 'relay_ack'], 'check' => $siteConstraint],
                ],
                'roleGrants' => $siteCellGrants,
            ],
            'skywriter_site_snapshot' => [
                'label' => 'Skywriter site snapshot',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:site.manage'],
                    'verify' => ['permission' => 'app:skywriter:view'],
                    'delete' => ['permission' => 'app:skywriter:site.manage'],
                    'manage' => ['permission' => 'app:skywriter:site.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read', 'verify'], 'check' => $siteReadConstraint],
                    ['operations' => ['create', 'delete', 'manage'], 'check' => $siteConstraint],
                ],
                'roleGrants' => $siteSnapshotGrants,
            ],
            'skywriter_control_plane' => [
                'label' => 'Skywriter control plane',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'manage' => ['permission' => 'app:skywriter:site.manage'],
                    'refresh' => ['permission' => 'app:skywriter:site.manage'],
                    'failover' => ['permission' => 'app:skywriter:site.manage'],
                    'fence' => ['permission' => 'app:skywriter:site.manage'],
                    'unfence' => ['permission' => 'app:skywriter:site.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $siteReadConstraint],
                    ['operations' => ['manage', 'refresh', 'failover', 'fence', 'unfence'], 'check' => $siteConstraint],
                ],
                'roleGrants' => $controlPlaneGrants,
            ],
            'skywriter_rollout' => [
                'label' => 'Skywriter rollout',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:host.manage'],
                    'update' => ['permission' => 'app:skywriter:host.manage'],
                    'manage' => ['permission' => 'app:skywriter:host.manage'],
                    'pause' => ['permission' => 'app:skywriter:host.manage'],
                    'resume' => ['permission' => 'app:skywriter:host.manage'],
                    'abort' => ['permission' => 'app:skywriter:host.manage'],
                    'rollback' => ['permission' => 'app:skywriter:host.manage'],
                    'delete' => ['permission' => 'app:skywriter:host.manage'],
                    'approve' => ['permission' => 'app:skywriter:approve'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $fleetReadConstraint],
                    ['operations' => ['create', 'update', 'manage', 'pause', 'resume', 'abort', 'rollback', 'delete'], 'check' => $fleetConstraint],
                ],
                'roleGrants' => $rolloutGrants,
            ],
            'skywriter_backup_policy' => [
                'label' => 'Skywriter backup policy',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:recovery.manage'],
                    'update' => ['permission' => 'app:skywriter:recovery.manage'],
                    'delete' => ['permission' => 'app:skywriter:recovery.manage'],
                    'manage' => ['permission' => 'app:skywriter:recovery.manage'],
                    'backup' => ['permission' => 'app:skywriter:recovery.manage'],
                ],
                'constraints' => [
                    ['operations' => ['create', 'update', 'delete', 'manage', 'backup'], 'check' => $recoveryScopeConstraint],
                ],
                'roleGrants' => $backupPolicyGrants,
            ],
            'skywriter_replication_policy' => [
                'label' => 'Skywriter replication policy',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:recovery.manage'],
                    'update' => ['permission' => 'app:skywriter:recovery.manage'],
                    'delete' => ['permission' => 'app:skywriter:recovery.manage'],
                    'manage' => ['permission' => 'app:skywriter:recovery.manage'],
                    'sync' => ['permission' => 'app:skywriter:recovery.manage'],
                ],
                'constraints' => [
                    ['operations' => ['create', 'update', 'delete', 'manage', 'sync'], 'check' => $recoveryScopeConstraint],
                ],
                'roleGrants' => $replicationPolicyGrants,
            ],
            'skywriter_restore_point' => [
                'label' => 'Skywriter restore point',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'verify' => ['permission' => 'app:skywriter:recovery.manage'],
                    'delete' => ['permission' => 'app:skywriter:recovery.manage'],
                ],
                'constraints' => [
                    ['operations' => ['verify', 'delete'], 'check' => $recoveryScopeConstraint],
                ],
                'roleGrants' => $restorePointGrants,
            ],
            'skywriter_recovery_plan' => [
                'label' => 'Skywriter recovery plan',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:recovery.manage'],
                    'update' => ['permission' => 'app:skywriter:recovery.manage'],
                    'delete' => ['permission' => 'app:skywriter:recovery.manage'],
                    'manage' => ['permission' => 'app:skywriter:recovery.manage'],
                    'drill' => ['permission' => 'app:skywriter:recovery.manage'],
                    'failover' => ['permission' => 'app:skywriter:recovery.manage'],
                    'failback' => ['permission' => 'app:skywriter:recovery.manage'],
                    'execute' => ['permission' => 'app:skywriter:recovery.manage'],
                    'approve' => ['permission' => 'app:skywriter:approve'],
                ],
                'constraints' => [
                    ['operations' => ['create', 'update', 'delete', 'manage', 'drill', 'failover', 'failback', 'execute'], 'check' => $recoveryScopeConstraint],
                ],
                'roleGrants' => $recoveryPlanGrants,
            ],
            'skywriter_recovery_run' => [
                'label' => 'Skywriter recovery run',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                ],
                'roleGrants' => $recoveryRunGrants,
            ],
            'skywriter_alert_rule' => [
                'label' => 'Skywriter alert rule',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:alerts.manage'],
                    'update' => ['permission' => 'app:skywriter:alerts.manage'],
                    'delete' => ['permission' => 'app:skywriter:alerts.manage'],
                    'manage' => ['permission' => 'app:skywriter:alerts.manage'],
                ],
                'constraints' => [
                    ['operations' => ['create', 'update', 'delete', 'manage'], 'check' => $observabilityScopeConstraint],
                ],
                'roleGrants' => $alertRuleGrants,
            ],
            'skywriter_alert' => [
                'label' => 'Skywriter alert',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'acknowledge' => ['permission' => 'app:skywriter:alerts.manage'],
                    'resolve' => ['permission' => 'app:skywriter:alerts.manage'],
                    'suppress' => ['permission' => 'app:skywriter:alerts.manage'],
                ],
                'constraints' => [
                    ['operations' => ['acknowledge', 'resolve', 'suppress'], 'check' => $observabilityScopeConstraint],
                ],
                'roleGrants' => $alertGrants,
            ],
            'skywriter_enrollment' => [
                'label' => 'Skywriter enrollment',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'issue' => ['permission' => 'app:skywriter:enrollment.manage'],
                    'claim' => ['permission' => 'app:skywriter:enrollment.manage'],
                    'rotate' => ['permission' => 'app:skywriter:enrollment.manage'],
                    'revoke' => ['permission' => 'app:skywriter:enrollment.manage'],
                    'delete' => ['permission' => 'app:skywriter:enrollment.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $siteReadConstraint],
                    ['operations' => ['issue', 'claim', 'rotate', 'revoke', 'delete'], 'check' => $enrollmentConstraint],
                ],
                'roleGrants' => $enrollmentGrants,
            ],
            'skywriter_identity_credential' => [
                'label' => 'Skywriter identity credential',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'rotate' => ['permission' => 'app:skywriter:enrollment.manage'],
                    'revoke' => ['permission' => 'app:skywriter:enrollment.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $siteReadConstraint],
                    ['operations' => ['rotate', 'revoke'], 'check' => $enrollmentConstraint],
                ],
                'roleGrants' => $identityCredentialGrants,
            ],
            'skywriter_console_signing_key' => [
                'label' => 'Skywriter console signing key',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'rotate' => ['permission' => 'app:skywriter:enrollment.manage'],
                    'revoke' => ['permission' => 'app:skywriter:enrollment.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $siteReadConstraint],
                    ['operations' => ['rotate', 'revoke'], 'check' => $enrollmentConstraint],
                ],
                'roleGrants' => $consoleSigningKeyGrants,
            ],
            'skywriter_production_readiness' => [
                'label' => 'Skywriter production readiness',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $siteReadConstraint],
                ],
                'roleGrants' => $readinessGrants,
            ],
            'skywriter_health' => [
                'label' => 'Skywriter observability health',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'evaluate' => ['permission' => 'app:skywriter:alerts.manage'],
                    'scan' => ['permission' => 'app:skywriter:alerts.manage'],
                ],
                'constraints' => [
                    ['operations' => ['evaluate', 'scan'], 'check' => $healthManageConstraint],
                ],
                'roleGrants' => $healthGrants,
            ],
            'skywriter_healing_policy' => [
                'label' => 'Skywriter healing policy',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'platform'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:healing.manage'],
                    'update' => ['permission' => 'app:skywriter:healing.manage'],
                    'delete' => ['permission' => 'app:skywriter:healing.manage'],
                    'manage' => ['permission' => 'app:skywriter:healing.manage'],
                    'pause' => ['permission' => 'app:skywriter:healing.manage'],
                    'resume' => ['permission' => 'app:skywriter:healing.manage'],
                    'evaluate' => ['permission' => 'app:skywriter:healing.manage'],
                    'kill_switch' => ['permission' => 'app:skywriter:healing.manage'],
                ],
                'constraints' => [
                    ['operations' => ['create', 'update', 'delete', 'manage', 'pause', 'resume', 'evaluate', 'kill_switch'], 'check' => $healingScopeConstraint],
                ],
                'roleGrants' => $healingPolicyGrants,
            ],
            'skywriter_healing_action' => [
                'label' => 'Skywriter healing action',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant'],
                'operations' => ['read' => ['permission' => 'app:skywriter:view']],
                'roleGrants' => $healingActionGrants,
            ],
            'skywriter_plan' => [
                'label' => 'Skywriter plan',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:plan.manage'],
                    'manage' => ['permission' => 'app:skywriter:plan.manage'],
                    'update' => ['permission' => 'app:skywriter:plan.manage'],
                    'delete' => ['permission' => 'app:skywriter:plan.manage'],
                    'cancel' => ['permission' => 'app:skywriter:plan.manage'],
                    'retry' => ['permission' => 'app:skywriter:plan.manage'],
                    'rollback' => ['permission' => 'app:skywriter:plan.manage'],
                    'pause' => ['permission' => 'app:skywriter:plan.manage'],
                    'resume' => ['permission' => 'app:skywriter:plan.manage'],
                    'approve' => ['permission' => 'app:skywriter:approve'],
                ],
                'roleGrants' => $planGrants,
            ],
            'skywriter_observation' => [
                'label' => 'Skywriter observed state',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'team'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                ],
                'roleGrants' => [
                    self::ROLE_PLATFORM_ADMIN => ['read'],
                    self::ROLE_PLATFORM_OPERATOR => ['read'],
                    self::ROLE_SITE_OPERATOR => ['read'],
                    self::ROLE_TENANT_OPERATOR => ['read'],
                    self::ROLE_APPROVER => ['read'],
                    self::ROLE_VIEWER => ['read'],
                ],
            ],
            'skywriter_audit_log' => [
                'label' => 'Skywriter audit log',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                ],
                'roleGrants' => [
                    self::ROLE_PLATFORM_ADMIN => ['read'],
                    self::ROLE_PLATFORM_OPERATOR => ['read'],
                    self::ROLE_SITE_OPERATOR => ['read'],
                    self::ROLE_TENANT_OPERATOR => ['read'],
                    self::ROLE_APPROVER => ['read'],
                    self::ROLE_VIEWER => ['read'],
                ],
            ],
            'skywriter_settings' => [
                'label' => 'Skywriter settings',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:settings.read'],
                    'manage' => ['permission' => 'app:skywriter:settings.manage'],
                ],
                'roleGrants' => [
                    self::ROLE_PLATFORM_ADMIN => ['read', 'manage'],
                    self::ROLE_PLATFORM_OPERATOR => ['read'],
                    self::ROLE_SITE_OPERATOR => ['read'],
                    self::ROLE_TENANT_OPERATOR => ['read'],
                    self::ROLE_VIEWER => ['read'],
                ],
            ],
            'skywriter_provider' => [
                'label' => 'Skywriter provider endpoint',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant', 'platform'],
                'operations' => [
                    'health' => ['permission' => 'app:skywriter:view'],
                    'capabilities' => ['permission' => 'app:skywriter:view'],
                    'ingest' => ['permission' => 'app:skywriter:provider.ingest'],
                    'observed' => ['permission' => 'app:skywriter:provider.ingest'],
                    'operations' => ['permission' => 'app:skywriter:provider.ingest'],
                    'plans' => ['permission' => 'app:skywriter:provider.plans'],
                    'usage' => ['permission' => 'app:skywriter:provider.usage'],
                    'heartbeat' => ['permission' => 'app:skywriter:provider.ingest'],
                ],
                'roleGrants' => [
                    self::ROLE_PLATFORM_ADMIN => ['health', 'capabilities', 'ingest', 'observed', 'operations', 'plans', 'usage', 'heartbeat'],
                    self::ROLE_PLATFORM_OPERATOR => ['health', 'capabilities'],
                    self::ROLE_SITE_OPERATOR => ['health', 'capabilities'],
                    self::ROLE_TENANT_OPERATOR => ['health', 'capabilities'],
                    self::ROLE_APPROVER => ['health', 'capabilities'],
                    self::ROLE_VIEWER => ['health', 'capabilities'],
                    self::ROLE_PROVIDER_AGENT => ['ingest', 'observed', 'operations', 'plans', 'usage', 'heartbeat'],
                ],
            ],
            'skywriter_guest_image' => [
                'label' => 'Skywriter guest image',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'create' => ['permission' => 'app:skywriter:vm.manage'],
                    'update' => ['permission' => 'app:skywriter:vm.manage'],
                    'delete' => ['permission' => 'app:skywriter:vm.manage'],
                    'manage' => ['permission' => 'app:skywriter:vm.manage'],
                ],
                'constraints' => [
                    ['operations' => ['create', 'update', 'delete', 'manage'], 'check' => $guestImageConstraint],
                ],
                'roleGrants' => $vmSimpleGrants,
            ],
            'skywriter_cmdb_link' => [
                'label' => 'Skywriter CMDB link',
                'allowMasterOverride' => true,
                'scopeTypes' => ['platform', 'tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'link' => ['permission' => 'app:skywriter:cmdb.manage'],
                    'unlink' => ['permission' => 'app:skywriter:cmdb.manage'],
                    'reconcile' => ['permission' => 'app:skywriter:cmdb.manage'],
                    'manage' => ['permission' => 'app:skywriter:cmdb.manage'],
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $cmdbLinkReadConstraint],
                    ['operations' => ['link', 'unlink', 'reconcile', 'manage'], 'check' => $cmdbLinkScopeConstraint],
                ],
                'roleGrants' => $cmdbLinkGrants,
            ],
            'skywriter' => [
                'label' => 'Skywriter workspace',
                'allowMasterOverride' => true,
                'scopeTypes' => ['tenant'],
                'operations' => [
                    'read' => ['permission' => 'app:skywriter:view'],
                    'operate' => ['permission' => 'app:skywriter:operation.manage'],
                    'manage_sites' => ['permission' => 'app:skywriter:site.manage'],
                    'manage_hosts' => ['permission' => 'app:skywriter:host.manage'],
                    'manage_storage' => ['permission' => 'app:skywriter:storage.manage'],
                    'manage_networks' => ['permission' => 'app:skywriter:network.manage'],
                    'manage_secrets' => ['permission' => 'app:skywriter:secret.manage'],
                    'manage_vms' => ['permission' => 'app:skywriter:vm.manage'],
                    'console_use' => ['permission' => 'app:skywriter:console.use'],
                    'manage_plans' => ['permission' => 'app:skywriter:plan.manage'],
                    'manage_site_cells' => ['permission' => 'app:skywriter:site.manage'],
                    'manage_control_plane' => ['permission' => 'app:skywriter:site.manage'],
                    'manage_healing' => ['permission' => 'app:skywriter:healing.manage'],
                    'manage_rollouts' => ['permission' => 'app:skywriter:host.manage'],
                    'manage_recovery' => ['permission' => 'app:skywriter:recovery.manage'],
                    'manage_alerts' => ['permission' => 'app:skywriter:alerts.manage'],
                    'manage_cmdb' => ['permission' => 'app:skywriter:cmdb.manage'],
                    'manage_enrollment' => ['permission' => 'app:skywriter:enrollment.manage'],
                    'manage_billing' => ['permission' => 'app:skywriter:billing.manage'],
                    'approve_billing' => ['permission' => 'app:skywriter:billing.approve'],
                    'manage_settings' => ['permission' => 'app:skywriter:settings.manage'],
                    'approve' => ['permission' => 'app:skywriter:approve'],
                    'view_audit' => ['permission' => 'app:skywriter:view'],
                    'provider_health' => ['permission' => 'app:skywriter:view'],
                ],
                'roleGrants' => [
                    self::ROLE_PLATFORM_ADMIN => self::WORKSPACE_OPERATIONS,
                    self::ROLE_PLATFORM_OPERATOR => ['read', 'operate', 'manage_sites', 'manage_hosts', 'manage_storage', 'manage_networks', 'manage_vms', 'console_use', 'manage_plans', 'manage_site_cells', 'manage_control_plane', 'manage_healing', 'manage_rollouts', 'manage_recovery', 'manage_alerts', 'manage_cmdb', 'manage_enrollment', 'provider_health'],
                    self::ROLE_SITE_OPERATOR => ['read', 'operate', 'manage_storage', 'manage_networks', 'manage_vms', 'console_use', 'manage_plans', 'manage_healing', 'manage_recovery', 'manage_alerts', 'manage_cmdb', 'provider_health'],
                    self::ROLE_TENANT_OPERATOR => ['read', 'operate', 'manage_storage', 'manage_networks', 'manage_vms', 'console_use', 'manage_plans', 'manage_healing', 'manage_recovery', 'manage_alerts', 'manage_cmdb', 'provider_health'],
                    self::ROLE_APPROVER => ['read', 'approve', 'provider_health'],
                    self::ROLE_VIEWER => ['read', 'view_audit', 'provider_health'],
                    self::ROLE_BILLING_ADMIN => ['read', 'manage_billing', 'provider_health'],
                    self::ROLE_BILLING_APPROVER => ['read', 'approve_billing', 'provider_health'],

                    self::ROLE_TEAM_MANAGER => ['read'],
                    self::ROLE_TEAM_CONSUMER => ['read'],                ],
            ],
        ];
        return ['appId' => 'skywriter', 'objectTypes' => $objectTypes];
    }
}
