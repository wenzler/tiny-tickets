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

    /**
     * Direct capability/scope decision map. Replaces the legacy
     * AuthorizationPolicyRegistry descriptors with the same service-layer
     * constraints while reading app-owned role-pack capabilities.
     *
     * @return array<string,string> operation => capability suffix
     */
    private static function operationCapabilities(string $type): array
    {
        $type = strtolower(trim($type));
        $read = ['read' => 'view'];
        $site = ['read' => 'view', 'create' => 'site.manage', 'update' => 'site.manage', 'delete' => 'site.manage', 'manage' => 'site.manage', 'fence' => 'site.manage', 'unfence' => 'site.manage'];
        $fleet = ['read' => 'view', 'create' => 'host.manage', 'update' => 'host.manage', 'delete' => 'host.manage', 'manage' => 'host.manage'];
        $storage = ['read' => 'view', 'create' => 'storage.manage', 'update' => 'storage.manage', 'delete' => 'storage.manage', 'manage' => 'storage.manage'];
        $network = ['read' => 'view', 'create' => 'network.manage', 'update' => 'network.manage', 'delete' => 'network.manage', 'manage' => 'network.manage'];
        $vmSimple = ['read' => 'view', 'create' => 'vm.manage', 'update' => 'vm.manage', 'delete' => 'vm.manage', 'manage' => 'vm.manage'];
        $recovery = ['read' => 'view', 'create' => 'recovery.manage', 'update' => 'recovery.manage', 'delete' => 'recovery.manage', 'manage' => 'recovery.manage'];
        $alerts = ['read' => 'view', 'create' => 'alerts.manage', 'update' => 'alerts.manage', 'delete' => 'alerts.manage', 'manage' => 'alerts.manage'];
        return match ($type) {
            'skywriter' => [
                'read' => 'view', 'operate' => 'operation.manage', 'manage_sites' => 'site.manage',
                'manage_hosts' => 'host.manage', 'manage_storage' => 'storage.manage', 'manage_networks' => 'network.manage',
                'manage_secrets' => 'secret.manage', 'manage_vms' => 'vm.manage', 'console_use' => 'console.use',
                'manage_plans' => 'plan.manage', 'manage_site_cells' => 'site.manage', 'manage_control_plane' => 'site.manage',
                'manage_healing' => 'healing.manage', 'manage_rollouts' => 'host.manage', 'manage_recovery' => 'recovery.manage',
                'manage_alerts' => 'alerts.manage', 'manage_cmdb' => 'cmdb.manage', 'manage_enrollment' => 'enrollment.manage',
                'manage_billing' => 'billing.manage', 'approve_billing' => 'billing.approve', 'manage_settings' => 'settings.manage',
                'approve' => 'approve', 'view_audit' => 'view', 'provider_health' => 'view',
            ],
            'skywriter_site' => $site,
            'skywriter_cluster' => $fleet + ['rebalance' => 'host.manage'],
            'skywriter_kvm_host' => $fleet + ['transition' => 'host.manage', 'enroll' => 'host.manage', 'reimage' => 'host.manage', 'retire' => 'host.manage', 'fence' => 'host.manage', 'unfence' => 'host.manage', 'drain' => 'host.manage', 'evacuate' => 'host.manage', 'resume' => 'host.manage', 'replace' => 'host.manage'],
            'skywriter_host_image', 'skywriter_host_config' => $fleet,
            'skywriter_storage_cluster', 'skywriter_storage_pool' => $storage,
            'skywriter_network', 'skywriter_subnet', 'skywriter_fabric_profile' => $network,
            'skywriter_volume' => $storage + ['clone' => 'storage.manage'],
            'skywriter_snapshot' => ['read' => 'view', 'create' => 'storage.manage', 'delete' => 'storage.manage', 'manage' => 'storage.manage'],
            'skywriter_quota' => $storage + ['evaluate' => 'storage.manage'],
            'skywriter_ip_allocation' => ['read' => 'view', 'create' => 'network.manage', 'delete' => 'network.manage', 'manage' => 'network.manage', 'release' => 'network.manage'],
            'skywriter_network_acl' => $network,
            'skywriter_vm_spec', 'skywriter_vm_pool', 'skywriter_iso' => $vmSimple,
            'skywriter_virtual_machine' => $vmSimple + ['start' => 'vm.manage', 'stop' => 'vm.manage', 'restart' => 'vm.manage', 'clone' => 'vm.manage', 'snapshot' => 'vm.manage', 'console' => 'console.use', 'attach_volume' => 'vm.manage', 'detach_volume' => 'vm.manage', 'attach_network' => 'vm.manage', 'detach_network' => 'vm.manage', 'migrate' => 'vm.manage', 'evacuate' => 'vm.manage'],
            'skywriter_template' => $vmSimple + ['clone' => 'vm.manage', 'convert' => 'vm.manage'],
            'skywriter_guest_image' => $vmSimple,
            'skywriter_cmdb_link' => ['read' => 'view', 'link' => 'cmdb.manage', 'unlink' => 'cmdb.manage', 'reconcile' => 'cmdb.manage', 'manage' => 'cmdb.manage'],
            'skywriter_console_session' => ['read' => 'view', 'create' => 'console.use', 'start' => 'console.use', 'end' => 'console.use', 'manage' => 'console.use'],
            'skywriter_lease' => ['read' => 'view', 'manage' => 'operation.manage', 'acquire' => 'operation.manage', 'renew' => 'operation.manage', 'release' => 'operation.manage'],
            'skywriter_usage' => ['read' => 'view', 'ingest' => 'operation.manage'],
            'skywriter_rate_card' => ['read' => 'view', 'create' => 'billing.manage', 'update' => 'billing.manage', 'delete' => 'billing.manage', 'manage' => 'billing.manage', 'approve' => 'billing.approve'],
            'skywriter_billing_account' => ['read' => 'view', 'create' => 'billing.manage', 'update' => 'billing.manage', 'delete' => 'billing.manage', 'manage' => 'billing.manage'],
            'skywriter_invoice_draft' => ['read' => 'view', 'create' => 'billing.manage', 'update' => 'billing.manage', 'delete' => 'billing.manage', 'manage' => 'billing.manage', 'approve' => 'billing.approve', 'export' => 'billing.approve', 'void' => 'billing.approve'],
            'skywriter_billing_report' => ['read' => 'view', 'export' => 'view'],
            'skywriter_secret_ref' => ['read' => 'view', 'create' => 'secret.manage', 'update' => 'secret.manage', 'delete' => 'secret.manage', 'manage' => 'secret.manage', 'deactivate' => 'secret.manage'],
            'skywriter_operation' => ['read' => 'view', 'create' => 'operation.manage', 'manage' => 'operation.manage', 'update' => 'operation.manage', 'delete' => 'operation.manage', 'cancel' => 'operation.manage', 'retry' => 'operation.manage'],
            'skywriter_plan' => ['read' => 'view', 'create' => 'plan.manage', 'manage' => 'plan.manage', 'update' => 'plan.manage', 'delete' => 'plan.manage', 'cancel' => 'plan.manage', 'retry' => 'plan.manage', 'rollback' => 'plan.manage', 'pause' => 'plan.manage', 'resume' => 'plan.manage', 'approve' => 'approve'],
            'skywriter_site_cell' => ['read' => 'view', 'create' => 'site.manage', 'update' => 'site.manage', 'delete' => 'site.manage', 'manage' => 'site.manage', 'enroll' => 'site.manage', 'rotate' => 'site.manage', 'revoke' => 'site.manage', 'heartbeat' => 'site.manage', 'refresh' => 'site.manage', 'sync' => 'site.manage', 'relay_ack' => 'site.manage'],
            'skywriter_site_snapshot' => ['read' => 'view', 'verify' => 'view', 'create' => 'site.manage', 'delete' => 'site.manage', 'manage' => 'site.manage'],
            'skywriter_control_plane' => ['read' => 'view', 'manage' => 'site.manage', 'refresh' => 'site.manage', 'failover' => 'site.manage', 'fence' => 'site.manage', 'unfence' => 'site.manage'],
            'skywriter_rollout' => ['read' => 'view', 'create' => 'host.manage', 'update' => 'host.manage', 'manage' => 'host.manage', 'pause' => 'host.manage', 'resume' => 'host.manage', 'abort' => 'host.manage', 'rollback' => 'host.manage', 'delete' => 'host.manage', 'approve' => 'approve'],
            'skywriter_backup_policy' => $recovery + ['backup' => 'recovery.manage'],
            'skywriter_replication_policy' => $recovery + ['sync' => 'recovery.manage'],
            'skywriter_restore_point' => ['read' => 'view', 'verify' => 'recovery.manage', 'delete' => 'recovery.manage'],
            'skywriter_recovery_plan' => $recovery + ['drill' => 'recovery.manage', 'failover' => 'recovery.manage', 'failback' => 'recovery.manage', 'execute' => 'recovery.manage', 'approve' => 'approve'],
            'skywriter_recovery_run' => $read,
            'skywriter_alert_rule' => $alerts,
            'skywriter_alert' => ['read' => 'view', 'acknowledge' => 'alerts.manage', 'resolve' => 'alerts.manage', 'suppress' => 'alerts.manage'],
            'skywriter_enrollment' => ['read' => 'view', 'issue' => 'enrollment.manage', 'claim' => 'enrollment.manage', 'rotate' => 'enrollment.manage', 'revoke' => 'enrollment.manage', 'delete' => 'enrollment.manage'],
            'skywriter_identity_credential' => ['read' => 'view', 'rotate' => 'enrollment.manage', 'revoke' => 'enrollment.manage'],
            'skywriter_console_signing_key' => ['read' => 'view', 'rotate' => 'enrollment.manage', 'revoke' => 'enrollment.manage'],
            'skywriter_production_readiness' => $read,
            'skywriter_health' => ['read' => 'view', 'evaluate' => 'alerts.manage', 'scan' => 'alerts.manage'],
            'skywriter_healing_policy' => ['read' => 'view', 'create' => 'healing.manage', 'update' => 'healing.manage', 'delete' => 'healing.manage', 'manage' => 'healing.manage', 'pause' => 'healing.manage', 'resume' => 'healing.manage', 'evaluate' => 'healing.manage', 'kill_switch' => 'healing.manage'],
            'skywriter_healing_action' => $read,
            'skywriter_observation' => $read,
            'skywriter_audit_log' => $read,
            'skywriter_settings' => ['read' => 'settings.read', 'manage' => 'settings.manage'],
            'skywriter_provider' => ['health' => 'view', 'capabilities' => 'view', 'ingest' => 'provider.ingest', 'observed' => 'provider.ingest', 'operations' => 'provider.ingest', 'plans' => 'provider.plans', 'usage' => 'provider.usage', 'heartbeat' => 'provider.ingest'],
            default => [],
        };
    }

    /** @param array<string,mixed>|object $object @return array<string,mixed> */
    private static function policyObject(mixed $object): array
    {
        if (is_array($object)) {
            return $object;
        }
        if (is_object($object) && method_exists($object, 'toArray')) {
            $data = $object->toArray();
            return is_array($data) ? $data : [];
        }
        return [];
    }

    private static function tenantMatches(AuthContextDTO $ctx, array $object): bool
    {
        $tenantId = $object['tenantId'] ?? null;
        return !is_scalar($tenantId) || trim((string) $tenantId) === '' || (string) $tenantId === $ctx->tenant->id;
    }

    /** @param array<string,mixed> $object */
    public static function can(AuthContextDTO $ctx, string $objectType, string $operation, mixed $object = null): bool
    {
        $type = strtolower(trim($objectType));
        $op = strtolower(trim($operation));
        $row = self::policyObject($object);
        if (!self::tenantMatches($ctx, $row)) {
            return false;
        }
        $capability = self::operationCapabilities($type)[$op] ?? null;
        if ($capability === null) {
            return false;
        }
        $permission = 'app:skywriter:' . $capability;
        if (!$ctx->tokenAllows($permission)) {
            return false;
        }
        if ($ctx->isMasterAdmin()) {
            return true;
        }
        if (!$ctx->can($permission) && !self::platformPermission($ctx, $permission)) {
            return false;
        }
        $scope = (string) ($row['scope'] ?? 'tenant');
        return match ($type) {
            'skywriter_site', 'skywriter_site_cell' => $op === 'read' ? self::siteReadable($ctx) : self::siteMutable($ctx),
            'skywriter_site_snapshot' => in_array($op, ['read', 'verify'], true) ? self::siteReadable($ctx) : self::siteMutable($ctx),
            'skywriter_cluster', 'skywriter_kvm_host', 'skywriter_host_image', 'skywriter_host_config' => $op === 'read' ? self::fleetReadable($ctx) : self::fleetMutable($ctx),
            'skywriter_storage_cluster', 'skywriter_storage_pool' => $op === 'read' ? self::fleetReadable($ctx) : self::storageFleetMutable($ctx),
            'skywriter_network', 'skywriter_subnet', 'skywriter_fabric_profile' => $op === 'read' ? self::fleetReadable($ctx) : self::networkFleetMutable($ctx),
            'skywriter_control_plane' => $op === 'read' ? self::siteReadable($ctx) : self::siteMutable($ctx),
            'skywriter_rollout' => $op === 'read' ? self::fleetReadable($ctx) : ($op === 'approve' ? true : self::fleetMutable($ctx)),
            'skywriter_enrollment', 'skywriter_identity_credential', 'skywriter_console_signing_key' => $op === 'read' ? self::siteReadable($ctx) : self::platformPermission($ctx, 'app:skywriter:enrollment.manage'),
            'skywriter_production_readiness' => self::siteReadable($ctx),
            'skywriter_guest_image' => $op !== 'read' && $scope === 'platform' ? self::fleetMutable($ctx) : true,
            'skywriter_cmdb_link' => $scope === 'platform' ? self::fleetMutable($ctx) : true,
            'skywriter_backup_policy', 'skywriter_replication_policy', 'skywriter_restore_point', 'skywriter_recovery_plan' => in_array($op, ['read', 'approve'], true) ? true : (!in_array($scope, ['platform', 'site'], true) || self::fleetMutable($ctx)),
            'skywriter_alert_rule', 'skywriter_alert' => $op === 'read' ? true : (!in_array($scope, ['platform', 'site'], true) || self::fleetMutable($ctx)),
            'skywriter_healing_policy' => $op === 'read' ? true : ($op === 'kill_switch' || in_array($scope, ['platform', 'site', 'cluster', 'host'], true) ? self::fleetMutable($ctx) : true),
            default => true,
        };
    }

    /**
     * @param array<string,mixed>|object|null $object
     * @param string[]|null $operations
     * @return array<string,bool>
     */
    public static function accessMap(AuthContextDTO $ctx, string $objectType, mixed $object = null, ?array $operations = null): array
    {
        $ops = $operations ?? array_keys(self::operationCapabilities(strtolower(trim($objectType))));
        $out = [];
        foreach ($ops as $op) {
            $out[(string) $op] = self::can($ctx, $objectType, (string) $op, $object);
        }
        return $out;
    }
}
