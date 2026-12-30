<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/**
 * Declarative Skywriter fleet/compute/resource AppModel (#143): platform
 * fleet and tenant workload objects, capabilities, app-owned role pack,
 * ownership/context providers, queries, screens/custom slots and routes.
 * Runtime method handlers are bound by SkywriterAppProvider.
 */
final class SkywriterAppModel
{
    /** @param callable(string,string): mixed $handler */
    public static function definition(callable $handler): array
    {
        $tenantScopes = ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team'];
        $platformScopes = ['tenant', 'platform', 'team', 'team_subtree', 'owner', 'consuming_team'];
        $actors = ['user', 'service_account', 'delegated_app'];
        $field = static function (string $name, string $type = 'string', array $meta = []): array {
            if (!isset($meta['label'])) {
                $meta['label'] = ucfirst(trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $name) ?? $name)));
            }
            return ['name' => $name, 'type' => $type, 'metadata' => $meta];
        };
        $fields = static function (array $list) use ($field): array {
            $out = [];
            foreach ($list as $value) {
                if (is_array($value)) {
                    $name = (string) ($value['name'] ?? '');
                    unset($value['name']);
                    $out[] = $field($name, (string) ($value['type'] ?? 'string'), is_array($value['metadata'] ?? null) ? $value['metadata'] : array_diff_key($value, ['type' => true]));
                } else {
                    $nt = preg_match('/At$/', (string) $value) === 1 && !in_array((string) $value, ['format','state','status','count','limit','priority'], true) ? 'datetime' : 'string';
                    $out[] = $field((string) $value, $nt);
                }
            }
            return $out;
        };
        $query = static function (array $filters = [], array $search = [], array $sorts = [], ?string $defaultSort = 'updatedAt', string $defaultOrder = 'desc', int $defaultLimit = 50, array $scopeKinds = ['tenant']) use ($tenantScopes): array {
            $cleanFilters = [];
            foreach ($filters as $name => $field) {
                $cleanFilters[$name] = is_array($field) ? $field : ['field' => (string) $field, 'operators' => ['eq', 'in']];
            }
            return [
                'filters' => $cleanFilters,
                'search' => array_values($search),
                'sorts' => array_values($sorts),
                'defaultSort' => $defaultSort,
                'defaultOrder' => $defaultOrder,
                'defaultLimit' => $defaultLimit,
                'maxLimit' => 100,
                'scopeKinds' => $scopeKinds ?: $tenantScopes,
            ];
        };
        $objectId = static fn (string $name): string => 'app:skywriter:' . $name;
        $method = static function (string $objectId, string $operation, string $httpMethod, string $path, string $capability, string $controller, array $extra = []) use ($handler, $tenantScopes, $platformScopes): array {
            $base = [
                'operation' => $operation,
                'httpMethod' => $httpMethod,
                'path' => $path,
                'handler' => $handler($objectId, $operation, $controller),
                'capability' => $capability,
                'scopeKinds' => $extra['scopeKinds'] ?? $tenantScopes,
                'metadata' => ['target' => 'provider'],
            ];
            if (isset($extra['query'])) $base['query'] = $extra['query'];
            if (isset($extra['action'])) $base['action'] = $extra['action'];
            if (isset($extra['ownershipFields'])) $base['ownershipFields'] = $extra['ownershipFields'];
            return $base;
        };
        $providerTarget = ['metadata' => ['target' => 'provider']];

        $capabilities = [
            ['id' => 'app:skywriter:view', 'label' => 'View Skywriter resources', 'description' => 'Read platform fleet and tenant-owned compute/resource projections within scope.'],
            ['id' => 'app:skywriter:site.manage', 'label' => 'Manage Skywriter sites', 'description' => 'Manage platform sites, site snapshots and site cells.'],
            ['id' => 'app:skywriter:host.manage', 'label' => 'Manage Skywriter hosts', 'description' => 'Manage clusters, KVM hosts, host images, configurations and maintenance actions.'],
            ['id' => 'app:skywriter:storage.manage', 'label' => 'Manage Skywriter storage', 'description' => 'Manage storage clusters, pools, tenant volumes, snapshots and quotas.'],
            ['id' => 'app:skywriter:network.manage', 'label' => 'Manage Skywriter networks', 'description' => 'Manage fabric profiles, networks, subnets, IP allocations and ACLs.'],
            ['id' => 'app:skywriter:vm.manage', 'label' => 'Manage Skywriter VMs', 'description' => 'Manage tenant VM specs, pools, templates, ISOs, guest images and virtual machines.'],
            ['id' => 'app:skywriter:console.use', 'label' => 'Use Skywriter console', 'description' => 'Open, start and end audited one-time console sessions.'],
            ['id' => 'app:skywriter:cmdb.manage', 'label' => 'Manage Skywriter CMDB links', 'description' => 'Link, reconcile and unlink Skywriter hosts/VMs with CMDB configuration items.'],
            ['id' => 'app:skywriter:operation.manage', 'label' => 'Manage Skywriter operations', 'description' => 'Create and track typed infrastructure operations and observations.'],
            ['id' => 'app:skywriter:plan.manage', 'label' => 'Manage Skywriter plans', 'description' => 'Create, preview and control durable multi-step infrastructure plans.'],
            ['id' => 'app:skywriter:approve', 'label' => 'Approve Skywriter actions', 'description' => 'Decide high-risk Skywriter operations and approvals within assigned steps.'],
            ['id' => 'app:skywriter:settings.read', 'label' => 'Read Skywriter settings', 'description' => 'Read provider configuration, vocabulary and health status.'],
            ['id' => 'app:skywriter:settings.manage', 'label' => 'Manage Skywriter settings', 'description' => 'Change provider configuration and deployment/billing enablement.'],
            ['id' => 'app:skywriter:secret.manage', 'label' => 'Manage Skywriter secret references', 'description' => 'Maintain metadata-only secret references without storing secret values.'],
            ['id' => 'app:skywriter:healing.manage', 'label' => 'Manage Skywriter healing', 'description' => 'Configure and evaluate policy-bounded self-healing.'],
            ['id' => 'app:skywriter:recovery.manage', 'label' => 'Manage Skywriter recovery', 'description' => 'Configure backup, replication and disaster-recovery plans and runs.'],
            ['id' => 'app:skywriter:alerts.manage', 'label' => 'Manage Skywriter alerts', 'description' => 'Configure alert rules and act on observability alerts.'],
            ['id' => 'app:skywriter:enrollment.manage', 'label' => 'Manage Skywriter enrollment', 'description' => 'Issue, rotate and revoke site/host enrollment and identity metadata.'],
            ['id' => 'app:skywriter:billing.manage', 'label' => 'Manage Skywriter billing', 'description' => 'Maintain rate cards, billing accounts and invoice drafts metadata.'],
            ['id' => 'app:skywriter:billing.approve', 'label' => 'Approve Skywriter billing', 'description' => 'Four-eyes approval, export and void of billing drafts.'],
            ['id' => 'app:skywriter:provider.ingest', 'label' => 'Ingest Skywriter provider callbacks', 'description' => 'Accept fenced operation, observation and heartbeat callbacks.'],
            ['id' => 'app:skywriter:provider.usage', 'label' => 'Ingest Skywriter usage', 'description' => 'Accept bounded usage metering callbacks.'],
            ['id' => 'app:skywriter:provider.plans', 'label' => 'Ingest Skywriter plan callbacks', 'description' => 'Accept bounded plan/step progress callbacks.'],
        ];

        $allCaps = array_column($capabilities, 'id');
        $platformRoleCaps = ['app:skywriter:view','app:skywriter:site.manage','app:skywriter:host.manage','app:skywriter:storage.manage','app:skywriter:network.manage','app:skywriter:vm.manage','app:skywriter:console.use','app:skywriter:cmdb.manage','app:skywriter:operation.manage','app:skywriter:plan.manage','app:skywriter:approve','app:skywriter:settings.read','app:skywriter:settings.manage','app:skywriter:secret.manage','app:skywriter:healing.manage','app:skywriter:recovery.manage','app:skywriter:alerts.manage','app:skywriter:enrollment.manage','app:skywriter:billing.manage','app:skywriter:billing.approve','app:skywriter:provider.ingest','app:skywriter:provider.usage','app:skywriter:provider.plans'];
        $operatorCaps = ['app:skywriter:view','app:skywriter:site.manage','app:skywriter:host.manage','app:skywriter:storage.manage','app:skywriter:network.manage','app:skywriter:vm.manage','app:skywriter:console.use','app:skywriter:cmdb.manage','app:skywriter:operation.manage','app:skywriter:plan.manage','app:skywriter:healing.manage','app:skywriter:recovery.manage','app:skywriter:alerts.manage','app:skywriter:enrollment.manage','app:skywriter:settings.read'];
        $tenantOperatorCaps = ['app:skywriter:view','app:skywriter:operation.manage','app:skywriter:plan.manage','app:skywriter:settings.read','app:skywriter:storage.manage','app:skywriter:network.manage','app:skywriter:vm.manage','app:skywriter:console.use','app:skywriter:healing.manage','app:skywriter:recovery.manage','app:skywriter:alerts.manage','app:skywriter:cmdb.manage'];
        $rolePacks = [[
            'id' => 'app:skywriter:role_pack.core',
            'label' => 'Skywriter roles',
            'version' => '2026.12',
            'description' => 'App-owned Skywriter platform/tenant/team capability roles with tenant/team/owner/consuming and platform scopes.',
            'metadata' => [
                'capabilityRoleMappings' => [
                    'core:master_administrator' => ['roleId' => 'app:skywriter:tenant_admin', 'scopeType' => 'tenant'],
                    'core:tenant_administrator' => ['roleId' => 'app:skywriter:tenant_admin', 'scopeType' => 'tenant'],
                    'core:platform_administrator' => ['roleId' => 'app:skywriter:tenant_admin', 'scopeType' => 'tenant'],
                ],
            ],
            'roles' => [
                'app:skywriter:platform_admin' => [
                    'id' => 'app:skywriter:platform_admin', 'label' => 'Skywriter platform administrator',
                    'description' => 'Platform-scoped owner of Skywriter fleet sites, provider settings, approvals and secret-reference metadata; no tenant business data access unless separately granted.',
                    'capabilities' => $platformRoleCaps,
                    'allowedScopes' => ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'platform'],
                    'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 46, 'color' => 'danger', 'platformScoped' => true, 'landingRoutes' => ['skywriter' => '/skywriter']],
                ],
                'app:skywriter:platform_operator' => [
                    'id' => 'app:skywriter:platform_operator', 'label' => 'Skywriter platform operator',
                    'description' => 'Platform-scoped operator who manages Skywriter sites and operations and reads provider settings without editing them.',
                    'capabilities' => $operatorCaps,
                    'allowedScopes' => ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'platform'],
                    'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 36, 'color' => 'info', 'platformScoped' => true, 'landingRoutes' => ['skywriter' => '/skywriter']],
                ],
                'app:skywriter:site_operator' => [
                    'id' => 'app:skywriter:site_operator', 'label' => 'Skywriter site operator',
                    'description' => 'Operates sites and workload operations within granted site/team scopes; does not manage platform fleet or provider settings.',
                    'capabilities' => $tenantOperatorCaps,
                    'allowedScopes' => $tenantScopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 32, 'color' => 'info', 'landingRoutes' => ['skywriter' => '/skywriter']],
                ],
                'app:skywriter:tenant_operator' => [
                    'id' => 'app:skywriter:tenant_operator', 'label' => 'Skywriter tenant operator',
                    'description' => 'Creates and tracks tenant-scoped infrastructure resources and operations for enabled Skywriter sites.',
                    'capabilities' => $tenantOperatorCaps,
                    'allowedScopes' => $tenantScopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 28, 'color' => 'primary', 'landingRoutes' => ['skywriter' => '/skywriter/virtual-machines']],
                ],
                'app:skywriter:team_manager' => [
                    'id' => 'app:skywriter:team_manager', 'label' => 'Skywriter team manager',
                    'description' => 'Owns tenant workloads within managed teams and the ownership subtree: manages VMs, volumes, networks and CMDB links for team-owned resources.',
                    'capabilities' => ['app:skywriter:view','app:skywriter:storage.manage','app:skywriter:network.manage','app:skywriter:vm.manage','app:skywriter:console.use','app:skywriter:cmdb.manage'],
                    'allowedScopes' => ['tenant', 'team', 'team_subtree', 'owner'], 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 34, 'color' => 'info'],
                ],
                'app:skywriter:team_consumer' => [
                    'id' => 'app:skywriter:team_consumer', 'label' => 'Skywriter team consumer',
                    'description' => 'Consumes explicitly shared tenant workloads and opens console sessions within owner/shared-team scope.',
                    'capabilities' => ['app:skywriter:view','app:skywriter:console.use'],
                    'allowedScopes' => ['tenant', 'team', 'owner', 'consuming_team'], 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 22, 'color' => 'secondary'],
                ],
                'app:skywriter:approver' => [
                    'id' => 'app:skywriter:approver', 'label' => 'Skywriter approver',
                    'description' => 'Reviews and decides Skywriter high-risk operation approvals and reads desired/observed state.',
                    'capabilities' => ['app:skywriter:view','app:skywriter:approve'],
                    'allowedScopes' => $tenantScopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 34, 'color' => 'warning', 'landingRoutes' => ['skywriter' => '/skywriter/approvals']],
                ],
                'app:skywriter:viewer' => [
                    'id' => 'app:skywriter:viewer', 'label' => 'Skywriter viewer',
                    'description' => 'Read-only visibility of Skywriter sites, resources, operations, observations, audit entries and provider settings.',
                    'capabilities' => ['app:skywriter:view','app:skywriter:settings.read'],
                    'allowedScopes' => $tenantScopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 20, 'color' => 'secondary', 'landingRoutes' => ['skywriter' => '/skywriter']],
                ],
                'app:skywriter:provider_agent' => [
                    'id' => 'app:skywriter:provider_agent', 'label' => 'Skywriter provider agent',
                    'description' => 'External Skywriter control-plane service principal allowed to ingest observations, plan/operation progress and usage rollups; no interactive UI access.',
                    'capabilities' => ['app:skywriter:provider.ingest','app:skywriter:provider.usage','app:skywriter:provider.plans'],
                    'allowedScopes' => ['tenant'], 'allowedActorKinds' => ['user','service_account','delegated_app','actorless_provider'],
                    'metadata' => ['rank' => 12, 'color' => 'secondary'],
                ],
                'app:skywriter:billing_admin' => [
                    'id' => 'app:skywriter:billing_admin', 'label' => 'Skywriter billing administrator',
                    'description' => 'Maintains tenant rate cards, billing accounts and invoice drafts for showback/chargeback; does not approve finance drafts.',
                    'capabilities' => ['app:skywriter:view','app:skywriter:settings.read','app:skywriter:billing.manage'],
                    'allowedScopes' => $tenantScopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 30, 'color' => 'info', 'landingRoutes' => ['skywriter' => '/skywriter/billing']],
                ],
                'app:skywriter:billing_approver' => [
                    'id' => 'app:skywriter:billing_approver', 'label' => 'Skywriter billing approver',
                    'description' => 'Four-eyes finance approver for Skywriter rate cards and invoice drafts, including export and void actions; does not edit rate cards or accounts.',
                    'capabilities' => ['app:skywriter:view','app:skywriter:settings.read','app:skywriter:billing.approve'],
                    'allowedScopes' => $tenantScopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 35, 'color' => 'warning', 'landingRoutes' => ['skywriter' => '/skywriter/billing']],
                ],
                'app:skywriter:tenant_admin' => [
                    'id' => 'app:skywriter:tenant_admin', 'label' => 'Skywriter tenant administrator',
                    'description' => 'Derived administrator binding for tenant administrators; not directly assignable.',
                    'capabilities' => $allCaps,
                    'allowedScopes' => ['tenant', 'all_tenants', 'platform', 'global'],
                    'allowedActorKinds' => ['user', 'service_account'],
                    'metadata' => ['assignable' => false, 'rank' => 50, 'color' => 'primary'],
                ],
            ],
        ]];

        $objects = [];
        $objects[] = [
            'id' => $objectId('overview'), 'label' => 'Skywriter overview', 'icon' => 'bi-speedometer2', 'scope' => 'tenant',
            'fields' => $fields(['id', 'tenantId', 'counts', 'provider', 'controlPlane', 'sites', 'recentOperations', 'recentObservations', 'access', 'permissions']),
            'methods' => [
                $method($objectId('overview'), 'read', 'GET', '/api/skywriter/overview', 'app:skywriter:view', 'overview', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('site'), 'label' => 'Site', 'icon' => 'bi-geo-alt', 'scope' => 'platform',
            'forms' => ['create' => 'skywriter_site', 'edit' => 'skywriter_site'],
            'fields' => $fields(['id', 'name', 'location', 'description', 'status', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'fenced', 'fencingEpoch', 'fencingReason', 'access', 'permissions', 'redactedFields', 'clusters', 'hosts']),
            'methods' => [
                $method($objectId('site'), 'list', 'GET', '/api/skywriter/sites', 'app:skywriter:view', 'sites', ['query' => $query(['status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','location','description'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('site'), 'create', 'POST', '/api/skywriter/sites', 'app:skywriter:site.manage', 'createSite', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('site'), 'read', 'GET', '/api/skywriter/sites/{id}', 'app:skywriter:view', 'showSite', []),
                $method($objectId('site'), 'update', 'PATCH', '/api/skywriter/sites/{id}', 'app:skywriter:site.manage', 'updateSite', []),
                $method($objectId('site'), 'delete', 'DELETE', '/api/skywriter/sites/{id}', 'app:skywriter:site.manage', 'deleteSite', []),
                $method($objectId('site'), 'fence', 'POST', '/api/skywriter/sites/{id}/fence', 'app:skywriter:site.manage', 'fenceSite', ['action' => ['placement' => 'detail', 'label' => 'Run action']]),
                $method($objectId('site'), 'unfence', 'POST', '/api/skywriter/sites/{id}/unfence', 'app:skywriter:site.manage', 'unfenceSite', ['action' => ['placement' => 'detail', 'label' => 'Run action']]),
            ],
        ];        $objects[] = [
            'id' => $objectId('site_snapshot'), 'label' => 'Site snapshot', 'icon' => 'bi-camera', 'scope' => 'platform',
            'fields' => $fields(['id', 'siteId', 'generation', 'digest', 'manifest', 'resourceCounts', 'signingKeyRef', 'signingKeyId', 'signingAlgorithm', 'status', 'issuedAt', 'validUntil', 'verifiedAt', 'supersededBySnapshotId', 'metadata', 'createdBy', 'createdAt', 'updatedAt', 'access']),
            'methods' => [
                $method($objectId('site_snapshot'), 'list', 'GET', '/api/skywriter/sites/{id}/snapshots', 'app:skywriter:view', 'siteSnapshots', ['query' => $query(['search' => ['field' => 'digest', 'operators' => ['eq', 'like', 'prefix']]], ['digest'], ['updatedAt', 'createdAt', 'status'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('site_snapshot'), 'create', 'POST', '/api/skywriter/sites/{id}/snapshots', 'app:skywriter:site.manage', 'createSiteSnapshot', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('site_snapshot'), 'read', 'GET', '/api/skywriter/sites/{id}/snapshots/{snapshotId}', 'app:skywriter:view', 'showSiteSnapshot', []),
                $method($objectId('site_snapshot'), 'verify', 'POST', '/api/skywriter/sites/{id}/snapshots/{snapshotId}/verify', 'app:skywriter:site.manage', 'verifySiteSnapshot', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('site_cell'), 'label' => 'Site cell', 'icon' => 'bi-broadcast', 'scope' => 'platform',
            'forms' => ['create' => 'skywriter_site_cell', 'edit' => 'skywriter_site_cell'],
            'fields' => $fields(['id', 'siteId', 'name', 'role', 'status', 'agentVersion', 'apiVersion', 'apiContractVersion', 'protocol', 'autonomyMode', 'maxOfflineSeconds', 'upstreamCellId', 'rotationSerial', 'signingKeyRef', 'enrolledAt', 'rotatedAt', 'revokedAt', 'observedAt', 'lastLocalReconcileAt', 'bufferedEvents', 'lastRelayStatus', 'relayLagSeconds', 'autonomyActive', 'capabilities', 'sharedScopes', 'snapshotTargets', 'lastSnapshotId', 'lastSnapshotGeneration', 'lastError', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('site_cell'), 'list', 'GET', '/api/skywriter/site-cells', 'app:skywriter:view', 'siteCells', ['query' => $query(['siteId' => ['field' => 'siteId', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'role' => ['field' => 'role', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','siteId','role'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('site_cell'), 'create', 'POST', '/api/skywriter/site-cells', 'app:skywriter:site.manage', 'createSiteCell', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('site_cell'), 'read', 'GET', '/api/skywriter/site-cells/{id}', 'app:skywriter:view', 'showSiteCell', []),
                $method($objectId('site_cell'), 'update', 'PATCH', '/api/skywriter/site-cells/{id}', 'app:skywriter:site.manage', 'updateSiteCell', []),
                $method($objectId('site_cell'), 'enroll', 'POST', '/api/skywriter/site-cells/{id}/enroll', 'app:skywriter:site.manage', 'enrollSiteCell', []),
                $method($objectId('site_cell'), 'rotate', 'POST', '/api/skywriter/site-cells/{id}/rotate', 'app:skywriter:site.manage', 'rotateSiteCell', []),
                $method($objectId('site_cell'), 'revoke', 'POST', '/api/skywriter/site-cells/{id}/revoke', 'app:skywriter:site.manage', 'revokeSiteCell', []),
                $method($objectId('site_cell'), 'heartbeat', 'POST', '/api/skywriter/site-cells/{id}/heartbeat', 'app:skywriter:site.manage', 'heartbeatSiteCell', []),
                $method($objectId('site_cell'), 'refresh', 'POST', '/api/skywriter/site-cells/{id}/refresh', 'app:skywriter:site.manage', 'refreshSiteCellStatus', []),
                $method($objectId('site_cell'), 'sync', 'POST', '/api/skywriter/site-cells/{id}/sync', 'app:skywriter:site.manage', 'syncSiteCell', []),
                $method($objectId('site_cell'), 'relay_ack', 'POST', '/api/skywriter/site-cells/{id}/relay-ack', 'app:skywriter:site.manage', 'relayAckSiteCell', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('cluster'), 'label' => 'Cluster', 'icon' => 'bi-diagram-3-fill', 'scope' => 'platform',
            'forms' => ['create' => 'skywriter_cluster', 'edit' => 'skywriter_cluster'],
            'fields' => $fields(['id', 'siteId', 'siteName', 'name', 'description', 'status', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'hostCount', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('cluster'), 'list', 'GET', '/api/skywriter/clusters', 'app:skywriter:view', 'clusters', ['query' => $query(['status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'siteId' => ['field' => 'siteId', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('cluster'), 'create', 'POST', '/api/skywriter/clusters', 'app:skywriter:host.manage', 'createCluster', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('cluster'), 'read', 'GET', '/api/skywriter/clusters/{id}', 'app:skywriter:view', 'showCluster', []),
                $method($objectId('cluster'), 'update', 'PATCH', '/api/skywriter/clusters/{id}', 'app:skywriter:host.manage', 'updateCluster', []),
                $method($objectId('cluster'), 'delete', 'DELETE', '/api/skywriter/clusters/{id}', 'app:skywriter:host.manage', 'deleteCluster', []),
                $method($objectId('cluster'), 'rebalance', 'POST', '/api/skywriter/clusters/{id}/rebalance', 'app:skywriter:host.manage', 'rebalanceCluster', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('host'), 'label' => 'KVM host', 'icon' => 'bi-hdd-rack', 'scope' => 'platform',
            'forms' => ['create' => 'skywriter_host', 'edit' => 'skywriter_host'],
            'fields' => $fields(['id', 'name', 'siteId', 'clusterId', 'hostname', 'description', 'cpuCores', 'memoryGiB', 'state', 'observedState', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'observed', 'iloUrl', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'fenced', 'fencingEpoch', 'fencingReason', 'maintenanceWindow', 'drainState', 'drainTimeoutSeconds', 'drainStartedAt', 'drainedAt', 'maintenanceReason', 'replacesHostId', 'replacedByHostId', 'replacedAt', 'hostEpoch', 'ciId', 'siteName', 'clusterName', 'vms', 'cmdbLink', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('host'), 'list', 'GET', '/api/skywriter/hosts', 'app:skywriter:view', 'hosts', ['query' => $query(['siteId' => ['field' => 'siteId', 'operators' => ['eq', 'in']], 'clusterId' => ['field' => 'clusterId', 'operators' => ['eq', 'in']], 'state' => ['field' => 'state', 'operators' => ['eq', 'in']], 'observedState' => ['field' => 'observedState', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','hostname','description'], ['updatedAt', 'createdAt', 'name'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('host'), 'create', 'POST', '/api/skywriter/hosts', 'app:skywriter:host.manage', 'createHost', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('host'), 'read', 'GET', '/api/skywriter/hosts/{id}', 'app:skywriter:view', 'showHost', []),
                $method($objectId('host'), 'update', 'PATCH', '/api/skywriter/hosts/{id}', 'app:skywriter:host.manage', 'updateHost', []),
                $method($objectId('host'), 'delete', 'DELETE', '/api/skywriter/hosts/{id}', 'app:skywriter:host.manage', 'deleteHost', []),
                $method($objectId('host'), 'transition', 'POST', '/api/skywriter/hosts/{id}/transition', 'app:skywriter:host.manage', 'transitionHost', []),
                $method($objectId('host'), 'enroll', 'POST', '/api/skywriter/hosts/{id}/enroll', 'app:skywriter:host.manage', 'enrollHost', []),
                $method($objectId('host'), 'reimage', 'POST', '/api/skywriter/hosts/{id}/reimage', 'app:skywriter:host.manage', 'reimageHost', []),
                $method($objectId('host'), 'retire', 'POST', '/api/skywriter/hosts/{id}/retire', 'app:skywriter:host.manage', 'retireHost', []),
                $method($objectId('host'), 'drain', 'POST', '/api/skywriter/hosts/{id}/drain', 'app:skywriter:host.manage', 'drainHost', ['action' => ['placement' => 'detail', 'label' => 'Run action']]),
                $method($objectId('host'), 'evacuate', 'POST', '/api/skywriter/hosts/{id}/evacuate', 'app:skywriter:host.manage', 'evacuateHost', ['action' => ['placement' => 'detail', 'label' => 'Run action']]),
                $method($objectId('host'), 'resume', 'POST', '/api/skywriter/hosts/{id}/resume', 'app:skywriter:host.manage', 'resumeHost', ['action' => ['placement' => 'detail', 'label' => 'Run action']]),
                $method($objectId('host'), 'replace', 'POST', '/api/skywriter/hosts/{id}/replace', 'app:skywriter:host.manage', 'replaceHost', ['action' => ['placement' => 'detail', 'label' => 'Run action']]),
                $method($objectId('host'), 'fence', 'POST', '/api/skywriter/hosts/{id}/fence', 'app:skywriter:host.manage', 'fenceHost', ['action' => ['placement' => 'detail', 'label' => 'Run action']]),
                $method($objectId('host'), 'unfence', 'POST', '/api/skywriter/hosts/{id}/unfence', 'app:skywriter:host.manage', 'unfenceHost', ['action' => ['placement' => 'detail', 'label' => 'Run action']]),
                $method($objectId('host'), 'cmdb_link', 'POST', '/api/skywriter/hosts/{id}/cmdb-link', 'app:skywriter:cmdb.manage', 'linkHostCmdb', []),
                $method($objectId('host'), 'cmdb_unlink', 'DELETE', '/api/skywriter/hosts/{id}/cmdb-link', 'app:skywriter:cmdb.manage', 'unlinkHostCmdb', []),
                $method($objectId('host'), 'cmdb_reconcile', 'POST', '/api/skywriter/hosts/{id}/cmdb-reconcile', 'app:skywriter:cmdb.manage', 'reconcileHostCmdb', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('host_image'), 'label' => 'Host image', 'icon' => 'bi-disc', 'scope' => 'platform',
            'forms' => ['create' => 'skywriter_host_image', 'edit' => 'skywriter_host_image'],
            'fields' => $fields(['id', 'name', 'version', 'format', 'sourceUrl', 'checksum', 'sizeGiB', 'description', 'active', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'access', 'permissions']),
            'methods' => [
                $method($objectId('host_image'), 'list', 'GET', '/api/skywriter/host-images', 'app:skywriter:view', 'hostImages', ['query' => $query(['search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name'], ['updatedAt', 'createdAt', 'name'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('host_image'), 'create', 'POST', '/api/skywriter/host-images', 'app:skywriter:host.manage', 'createHostImage', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('host_image'), 'read', 'GET', '/api/skywriter/host-images/{id}', 'app:skywriter:view', 'showHostImage', []),
                $method($objectId('host_image'), 'update', 'PATCH', '/api/skywriter/host-images/{id}', 'app:skywriter:host.manage', 'updateHostImage', []),
                $method($objectId('host_image'), 'delete', 'DELETE', '/api/skywriter/host-images/{id}', 'app:skywriter:host.manage', 'deleteHostImage', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('host_config'), 'label' => 'Host configuration', 'icon' => 'bi-sliders', 'scope' => 'platform',
            'forms' => ['create' => 'skywriter_host_config', 'edit' => 'skywriter_host_config'],
            'fields' => $fields(['id', 'name', 'siteId', 'clusterId', 'hostId', 'imageId', 'bootMode', 'cpuCores', 'memoryGiB', 'numaEnabled', 'networkProfile', 'storageProfile', 'description', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'access', 'permissions']),
            'methods' => [
                $method($objectId('host_config'), 'list', 'GET', '/api/skywriter/host-configs', 'app:skywriter:view', 'hostConfigs', ['query' => $query(['search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name'], ['updatedAt', 'createdAt', 'name'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('host_config'), 'create', 'POST', '/api/skywriter/host-configs', 'app:skywriter:host.manage', 'createHostConfig', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('host_config'), 'read', 'GET', '/api/skywriter/host-configs/{id}', 'app:skywriter:view', 'showHostConfig', []),
                $method($objectId('host_config'), 'update', 'PATCH', '/api/skywriter/host-configs/{id}', 'app:skywriter:host.manage', 'updateHostConfig', []),
                $method($objectId('host_config'), 'delete', 'DELETE', '/api/skywriter/host-configs/{id}', 'app:skywriter:host.manage', 'deleteHostConfig', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('storage_cluster'), 'label' => 'Storage cluster', 'icon' => 'bi-hdd-stack', 'scope' => 'platform',
            'forms' => ['create' => 'skywriter_storage_cluster', 'edit' => 'skywriter_storage_cluster'],
            'fields' => $fields(['id', 'name', 'siteId', 'backend', 'description', 'status', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('storage_cluster'), 'list', 'GET', '/api/skywriter/storage-clusters', 'app:skywriter:view', 'storageClusters', ['query' => $query(['siteId' => ['field' => 'siteId', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('storage_cluster'), 'create', 'POST', '/api/skywriter/storage-clusters', 'app:skywriter:storage.manage', 'createStorageCluster', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('storage_cluster'), 'read', 'GET', '/api/skywriter/storage-clusters/{id}', 'app:skywriter:view', 'showStorageCluster', []),
                $method($objectId('storage_cluster'), 'update', 'PATCH', '/api/skywriter/storage-clusters/{id}', 'app:skywriter:storage.manage', 'updateStorageCluster', []),
                $method($objectId('storage_cluster'), 'delete', 'DELETE', '/api/skywriter/storage-clusters/{id}', 'app:skywriter:storage.manage', 'deleteStorageCluster', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('storage_pool'), 'label' => 'Storage pool', 'icon' => 'bi-hdd', 'scope' => 'platform',
            'forms' => ['create' => 'skywriter_storage_pool', 'edit' => 'skywriter_storage_pool'],
            'fields' => $fields(['id', 'name', 'storageClusterId', 'description', 'deviceClass', 'replication', 'capacityGiB', 'placementPolicy', 'status', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('storage_pool'), 'list', 'GET', '/api/skywriter/storage-pools', 'app:skywriter:view', 'storagePools', ['query' => $query(['storageClusterId' => ['field' => 'storageClusterId', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('storage_pool'), 'create', 'POST', '/api/skywriter/storage-pools', 'app:skywriter:storage.manage', 'createStoragePool', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('storage_pool'), 'read', 'GET', '/api/skywriter/storage-pools/{id}', 'app:skywriter:view', 'showStoragePool', []),
                $method($objectId('storage_pool'), 'update', 'PATCH', '/api/skywriter/storage-pools/{id}', 'app:skywriter:storage.manage', 'updateStoragePool', []),
                $method($objectId('storage_pool'), 'delete', 'DELETE', '/api/skywriter/storage-pools/{id}', 'app:skywriter:storage.manage', 'deleteStoragePool', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('fabric_profile'), 'label' => 'Fabric profile', 'icon' => 'bi-diagram-2', 'scope' => 'platform',
            'forms' => ['create' => 'skywriter_fabric_profile', 'edit' => 'skywriter_fabric_profile'],
            'fields' => $fields(['id', 'name', 'provider', 'description', 'status', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'access', 'permissions']),
            'methods' => [
                $method($objectId('fabric_profile'), 'list', 'GET', '/api/skywriter/fabric-profiles', 'app:skywriter:view', 'fabricProfiles', ['query' => $query(['search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('fabric_profile'), 'create', 'POST', '/api/skywriter/fabric-profiles', 'app:skywriter:network.manage', 'createFabricProfile', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('fabric_profile'), 'read', 'GET', '/api/skywriter/fabric-profiles/{id}', 'app:skywriter:view', 'showFabricProfile', []),
                $method($objectId('fabric_profile'), 'update', 'PATCH', '/api/skywriter/fabric-profiles/{id}', 'app:skywriter:network.manage', 'updateFabricProfile', []),
                $method($objectId('fabric_profile'), 'delete', 'DELETE', '/api/skywriter/fabric-profiles/{id}', 'app:skywriter:network.manage', 'deleteFabricProfile', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('network'), 'label' => 'Network', 'icon' => 'bi-diagram-3', 'scope' => 'platform',
            'forms' => ['create' => 'skywriter_network', 'edit' => 'skywriter_network'],
            'fields' => $fields(['id', 'name', 'siteId', 'fabricProfileId', 'description', 'vlan', 'mtu', 'status', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('network'), 'list', 'GET', '/api/skywriter/networks', 'app:skywriter:view', 'networks', ['query' => $query(['siteId' => ['field' => 'siteId', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('network'), 'create', 'POST', '/api/skywriter/networks', 'app:skywriter:network.manage', 'createNetwork', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('network'), 'read', 'GET', '/api/skywriter/networks/{id}', 'app:skywriter:view', 'showNetwork', []),
                $method($objectId('network'), 'update', 'PATCH', '/api/skywriter/networks/{id}', 'app:skywriter:network.manage', 'updateNetwork', []),
                $method($objectId('network'), 'delete', 'DELETE', '/api/skywriter/networks/{id}', 'app:skywriter:network.manage', 'deleteNetwork', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('subnet'), 'label' => 'Subnet', 'icon' => 'bi-bounding-box', 'scope' => 'platform',
            'forms' => ['create' => 'skywriter_subnet', 'edit' => 'skywriter_subnet'],
            'fields' => $fields(['id', 'networkId', 'name', 'cidr', 'gateway', 'dnsServers', 'allocationStart', 'allocationEnd', 'dhcpEnabled', 'description', 'status', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('subnet'), 'list', 'GET', '/api/skywriter/subnets', 'app:skywriter:view', 'subnets', ['query' => $query(['networkId' => ['field' => 'networkId', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','cidr'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $platformScopes)]),
                $method($objectId('subnet'), 'create', 'POST', '/api/skywriter/subnets', 'app:skywriter:network.manage', 'createSubnet', ['action' => ['placement' => 'global', 'label' => 'Create']]),
                $method($objectId('subnet'), 'read', 'GET', '/api/skywriter/subnets/{id}', 'app:skywriter:view', 'showSubnet', []),
                $method($objectId('subnet'), 'update', 'PATCH', '/api/skywriter/subnets/{id}', 'app:skywriter:network.manage', 'updateSubnet', []),
                $method($objectId('subnet'), 'delete', 'DELETE', '/api/skywriter/subnets/{id}', 'app:skywriter:network.manage', 'deleteSubnet', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('volume'), 'label' => 'Volume', 'icon' => 'bi-device-hdd', 'scope' => 'tenant',
            'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
            'forms' => ['create' => 'skywriter_volume', 'edit' => 'skywriter_volume'],
            'fields' => $fields(['id', 'tenantId', 'name', 'storagePoolId', 'siteId', 'sizeGiB', 'iops', 'encrypted', 'description', 'status', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'attachedVmIds', 'sourceVolumeId', 'sourceSnapshotId', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'ownerId', 'ownerTeamId', 'sharedWith', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('volume'), 'list', 'GET', '/api/skywriter/volumes', 'app:skywriter:view', 'volumes', ['query' => $query(['storagePoolId' => ['field' => 'storagePoolId', 'operators' => ['eq', 'in']], 'siteId' => ['field' => 'siteId', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $tenantScopes), 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('volume'), 'create', 'POST', '/api/skywriter/volumes', 'app:skywriter:storage.manage', 'createVolume', ['action' => ['placement' => 'global', 'label' => 'Create'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('volume'), 'read', 'GET', '/api/skywriter/volumes/{id}', 'app:skywriter:view', 'showVolume', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('volume'), 'update', 'PATCH', '/api/skywriter/volumes/{id}', 'app:skywriter:storage.manage', 'updateVolume', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('volume'), 'delete', 'DELETE', '/api/skywriter/volumes/{id}', 'app:skywriter:storage.manage', 'deleteVolume', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('volume'), 'clone', 'POST', '/api/skywriter/volumes/{id}/clone', 'app:skywriter:storage.manage', 'cloneVolume', ['action' => ['placement' => 'detail', 'label' => 'Run action'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
            ],
        ];        $objects[] = [
            'id' => $objectId('snapshot'), 'label' => 'Volume snapshot', 'icon' => 'bi-camera-reels', 'scope' => 'tenant',
            'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
            'fields' => $fields(['id', 'tenantId', 'name', 'volumeId', 'sizeGiB', 'description', 'status', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'ownerId', 'ownerTeamId', 'sharedWith', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('snapshot'), 'list', 'GET', '/api/skywriter/snapshots', 'app:skywriter:view', 'snapshots', ['query' => $query(['volumeId' => ['field' => 'volumeId', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $tenantScopes), 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('snapshot'), 'create', 'POST', '/api/skywriter/snapshots', 'app:skywriter:storage.manage', 'createSnapshot', ['action' => ['placement' => 'global', 'label' => 'Create'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('snapshot'), 'read', 'GET', '/api/skywriter/snapshots/{id}', 'app:skywriter:view', 'showSnapshot', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('snapshot'), 'delete', 'DELETE', '/api/skywriter/snapshots/{id}', 'app:skywriter:storage.manage', 'deleteSnapshot', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
            ],
        ];        $objects[] = [
            'id' => $objectId('quota'), 'label' => 'Quota', 'icon' => 'bi-speedometer', 'scope' => 'tenant',
            'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
            'forms' => ['create' => 'skywriter_quota', 'edit' => 'skywriter_quota'],
            'fields' => $fields(['id', 'tenantId', 'name', 'resourceType', 'limitValue', 'siteId', 'description', 'status', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'ownerId', 'ownerTeamId', 'sharedWith', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('quota'), 'list', 'GET', '/api/skywriter/quotas', 'app:skywriter:view', 'quotas', ['query' => $query(['resourceType' => ['field' => 'resourceType', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $tenantScopes), 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('quota'), 'create', 'POST', '/api/skywriter/quotas', 'app:skywriter:storage.manage', 'createQuota', ['action' => ['placement' => 'global', 'label' => 'Create'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('quota'), 'read', 'GET', '/api/skywriter/quotas/{id}', 'app:skywriter:view', 'showQuota', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('quota'), 'update', 'PATCH', '/api/skywriter/quotas/{id}', 'app:skywriter:storage.manage', 'updateQuota', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('quota'), 'delete', 'DELETE', '/api/skywriter/quotas/{id}', 'app:skywriter:storage.manage', 'deleteQuota', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('quota'), 'evaluate', 'POST', '/api/skywriter/quotas/{id}/evaluate', 'app:skywriter:storage.manage', 'evaluateQuota', ['action' => ['placement' => 'detail', 'label' => 'Run action'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
            ],
        ];        $objects[] = [
            'id' => $objectId('ip_allocation'), 'label' => 'IP allocation', 'icon' => 'bi-ethernet', 'scope' => 'tenant',
            'fields' => $fields(['id', 'tenantId', 'subnetId', 'networkId', 'address', 'resourceType', 'resourceId', 'label', 'status', 'releasedAt', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('ip_allocation'), 'list', 'GET', '/api/skywriter/ip-allocations', 'app:skywriter:view', 'ipAllocations', ['query' => $query(['subnetId' => ['field' => 'subnetId', 'operators' => ['eq', 'in']], 'networkId' => ['field' => 'networkId', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'address', 'operators' => ['eq', 'like', 'prefix']]], ['address','label'], ['updatedAt', 'createdAt', 'status'], 'updatedAt', 'desc', 100, $tenantScopes)]),
                $method($objectId('ip_allocation'), 'allocate', 'POST', '/api/skywriter/ip-allocations', 'app:skywriter:network.manage', 'allocateIp', []),
                $method($objectId('ip_allocation'), 'read', 'GET', '/api/skywriter/ip-allocations/{id}', 'app:skywriter:view', 'showIpAllocation', []),
                $method($objectId('ip_allocation'), 'delete', 'DELETE', '/api/skywriter/ip-allocations/{id}', 'app:skywriter:network.manage', 'deleteIpAllocation', []),
                $method($objectId('ip_allocation'), 'release', 'POST', '/api/skywriter/ip-allocations/{id}/release', 'app:skywriter:network.manage', 'releaseIp', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('network_acl'), 'label' => 'Network ACL', 'icon' => 'bi-shield-check', 'scope' => 'tenant',
            'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
            'forms' => ['create' => 'skywriter_network_acl', 'edit' => 'skywriter_network_acl'],
            'fields' => $fields(['id', 'tenantId', 'networkId', 'name', 'direction', 'action', 'protocol', 'cidr', 'portMin', 'portMax', 'priority', 'enabled', 'description', 'status', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'ownerId', 'ownerTeamId', 'sharedWith', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('network_acl'), 'list', 'GET', '/api/skywriter/network-acls', 'app:skywriter:view', 'networkAcls', ['query' => $query(['networkId' => ['field' => 'networkId', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description','cidr'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $tenantScopes), 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('network_acl'), 'create', 'POST', '/api/skywriter/network-acls', 'app:skywriter:network.manage', 'createNetworkAcl', ['action' => ['placement' => 'global', 'label' => 'Create'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('network_acl'), 'read', 'GET', '/api/skywriter/network-acls/{id}', 'app:skywriter:view', 'showNetworkAcl', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('network_acl'), 'update', 'PATCH', '/api/skywriter/network-acls/{id}', 'app:skywriter:network.manage', 'updateNetworkAcl', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('network_acl'), 'delete', 'DELETE', '/api/skywriter/network-acls/{id}', 'app:skywriter:network.manage', 'deleteNetworkAcl', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
            ],
        ];        $objects[] = [
            'id' => $objectId('vm_spec'), 'label' => 'VM spec', 'icon' => 'bi-cpu', 'scope' => 'tenant',
            'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
            'forms' => ['create' => 'skywriter_vm_spec', 'edit' => 'skywriter_vm_spec'],
            'fields' => $fields(['id', 'tenantId', 'name', 'description', 'siteId', 'clusterId', 'hostId', 'cpuCores', 'memoryGiB', 'numaEnabled', 'firmware', 'tpmEnabled', 'bootOrder', 'disks', 'nics', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'ownerId', 'ownerTeamId', 'sharedWith', 'access', 'permissions']),
            'methods' => [
                $method($objectId('vm_spec'), 'list', 'GET', '/api/skywriter/vm-specs', 'app:skywriter:view', 'vmSpecs', ['query' => $query(['siteId' => ['field' => 'siteId', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description'], ['updatedAt', 'createdAt', 'name'], 'updatedAt', 'desc', 100, $tenantScopes), 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('vm_spec'), 'create', 'POST', '/api/skywriter/vm-specs', 'app:skywriter:vm.manage', 'createVmSpec', ['action' => ['placement' => 'global', 'label' => 'Create'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('vm_spec'), 'read', 'GET', '/api/skywriter/vm-specs/{id}', 'app:skywriter:view', 'showVmSpec', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('vm_spec'), 'update', 'PATCH', '/api/skywriter/vm-specs/{id}', 'app:skywriter:vm.manage', 'updateVmSpec', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('vm_spec'), 'delete', 'DELETE', '/api/skywriter/vm-specs/{id}', 'app:skywriter:vm.manage', 'deleteVmSpec', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
            ],
        ];        $objects[] = [
            'id' => $objectId('vm_pool'), 'label' => 'VM pool', 'icon' => 'bi-collection', 'scope' => 'tenant',
            'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
            'forms' => ['create' => 'skywriter_vm_pool', 'edit' => 'skywriter_vm_pool'],
            'fields' => $fields(['id', 'tenantId', 'name', 'description', 'siteId', 'maxVms', 'vcpuLimit', 'memoryGiBLimit', 'storageGiBLimit', 'status', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'ownerId', 'ownerTeamId', 'sharedWith', 'access', 'permissions']),
            'methods' => [
                $method($objectId('vm_pool'), 'list', 'GET', '/api/skywriter/vm-pools', 'app:skywriter:view', 'vmPools', ['query' => $query(['siteId' => ['field' => 'siteId', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $tenantScopes), 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('vm_pool'), 'create', 'POST', '/api/skywriter/vm-pools', 'app:skywriter:vm.manage', 'createVmPool', ['action' => ['placement' => 'global', 'label' => 'Create'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('vm_pool'), 'read', 'GET', '/api/skywriter/vm-pools/{id}', 'app:skywriter:view', 'showVmPool', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('vm_pool'), 'update', 'PATCH', '/api/skywriter/vm-pools/{id}', 'app:skywriter:vm.manage', 'updateVmPool', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('vm_pool'), 'delete', 'DELETE', '/api/skywriter/vm-pools/{id}', 'app:skywriter:vm.manage', 'deleteVmPool', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
            ],
        ];        $objects[] = [
            'id' => $objectId('iso'), 'label' => 'ISO media', 'icon' => 'bi-file-earmark-binary', 'scope' => 'tenant',
            'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
            'forms' => ['create' => 'skywriter_iso', 'edit' => 'skywriter_iso'],
            'fields' => $fields(['id', 'tenantId', 'name', 'version', 'sourceUrl', 'checksum', 'sizeGiB', 'description', 'active', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'ownerId', 'ownerTeamId', 'sharedWith', 'access', 'permissions']),
            'methods' => [
                $method($objectId('iso'), 'list', 'GET', '/api/skywriter/isos', 'app:skywriter:view', 'isos', ['query' => $query(['active' => ['field' => 'active', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','version'], ['updatedAt', 'createdAt', 'name'], 'updatedAt', 'desc', 100, $tenantScopes), 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('iso'), 'create', 'POST', '/api/skywriter/isos', 'app:skywriter:vm.manage', 'createIso', ['action' => ['placement' => 'global', 'label' => 'Create'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('iso'), 'read', 'GET', '/api/skywriter/isos/{id}', 'app:skywriter:view', 'showIso', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('iso'), 'update', 'PATCH', '/api/skywriter/isos/{id}', 'app:skywriter:vm.manage', 'updateIso', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('iso'), 'delete', 'DELETE', '/api/skywriter/isos/{id}', 'app:skywriter:vm.manage', 'deleteIso', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
            ],
        ];        $objects[] = [
            'id' => $objectId('guest_image'), 'label' => 'Guest image', 'icon' => 'bi-disc-fill', 'scope' => 'tenant',
            'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
            'forms' => ['create' => 'skywriter_guest_image', 'edit' => 'skywriter_guest_image'],
            'fields' => $fields(['id', 'tenantId', 'scope', 'name', 'description', 'distro', 'version', 'release', 'architecture', 'format', 'sourceType', 'sourceLocator', 'registryDigest', 'checksum', 'sizeBytes', 'sizeGiB', 'firmwares', 'virtioEnabled', 'cloudInitEnabled', 'guestToolsEnabled', 'defaultUser', 'provisioningModes', 'status', 'metadata', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'preview', 'containsSecrets', 'access', 'permissions', 'redactedFields', 'ownerId', 'ownerTeamId', 'sharedWith']),
            'methods' => [
                $method($objectId('guest_image'), 'list', 'GET', '/api/skywriter/guest-images', 'app:skywriter:view', 'guestImages', ['query' => $query(['scope' => ['field' => 'scope', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description','distro'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $tenantScopes), 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('guest_image'), 'create', 'POST', '/api/skywriter/guest-images', 'app:skywriter:vm.manage', 'createGuestImage', ['action' => ['placement' => 'global', 'label' => 'Create'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('guest_image'), 'read', 'GET', '/api/skywriter/guest-images/{id}', 'app:skywriter:view', 'showGuestImage', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('guest_image'), 'update', 'PATCH', '/api/skywriter/guest-images/{id}', 'app:skywriter:vm.manage', 'updateGuestImage', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('guest_image'), 'delete', 'DELETE', '/api/skywriter/guest-images/{id}', 'app:skywriter:vm.manage', 'deleteGuestImage', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('guest_image'), 'preview_cloud_init', 'POST', '/api/skywriter/cloud-init/preview', 'app:skywriter:vm.manage', 'previewCloudInit', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
            ],
        ];        $objects[] = [
            'id' => $objectId('template'), 'label' => 'VM template', 'icon' => 'bi-file-earmark-richtext', 'scope' => 'tenant',
            'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
            'forms' => ['create' => 'skywriter_template', 'edit' => 'skywriter_template'],
            'fields' => $fields(['id', 'tenantId', 'name', 'description', 'siteId', 'sourceVmId', 'vmSpecId', 'config', 'status', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'guestImageId', 'cloudInit', 'ownerId', 'ownerTeamId', 'sharedWith', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('template'), 'list', 'GET', '/api/skywriter/templates', 'app:skywriter:view', 'templates', ['query' => $query(['siteId' => ['field' => 'siteId', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description'], ['updatedAt', 'createdAt', 'name', 'status'], 'updatedAt', 'desc', 100, $tenantScopes), 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('template'), 'create', 'POST', '/api/skywriter/templates', 'app:skywriter:vm.manage', 'createTemplate', ['action' => ['placement' => 'global', 'label' => 'Create'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('template'), 'read', 'GET', '/api/skywriter/templates/{id}', 'app:skywriter:view', 'showTemplate', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('template'), 'update', 'PATCH', '/api/skywriter/templates/{id}', 'app:skywriter:vm.manage', 'updateTemplate', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('template'), 'delete', 'DELETE', '/api/skywriter/templates/{id}', 'app:skywriter:vm.manage', 'deleteTemplate', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('template'), 'clone', 'POST', '/api/skywriter/templates/{id}/clone', 'app:skywriter:vm.manage', 'cloneVmFromTemplate', ['action' => ['placement' => 'detail', 'label' => 'Run action'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
            ],
        ];        $objects[] = [
            'id' => $objectId('virtual_machine'), 'label' => 'Virtual machine', 'icon' => 'bi-pc-display', 'scope' => 'tenant',
            'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith'],
            'forms' => ['create' => 'skywriter_vm', 'edit' => 'skywriter_vm'],
            'fields' => $fields(['id', 'tenantId', 'name', 'description', 'vmSpecId', 'vmPoolId', 'templateId', 'sourceVmId', 'siteId', 'clusterId', 'hostId', 'state', 'observedState', 'providerStatus', 'desiredGeneration', 'observedGeneration', 'lastObservedAt', 'lastError', 'cpuCores', 'memoryGiB', 'firmware', 'diskGiB', 'ipAddress', 'macAddress', 'attachedVolumeIds', 'attachedNetworkIds', 'consoleAvailable', 'consoleSessionId', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'ownerId', 'ownerTeamId', 'sharedWith', 'migration', 'placement', 'observedHostId', 'ciId', 'guestImageId', 'cloudInit', 'access', 'permissions', 'redactedFields']),
            'methods' => [
                $method($objectId('virtual_machine'), 'list', 'GET', '/api/skywriter/virtual-machines', 'app:skywriter:view', 'vms', ['query' => $query(['siteId' => ['field' => 'siteId', 'operators' => ['eq', 'in']], 'vmPoolId' => ['field' => 'vmPoolId', 'operators' => ['eq', 'in']], 'state' => ['field' => 'state', 'operators' => ['eq', 'in']], 'observedState' => ['field' => 'observedState', 'operators' => ['eq', 'in']], 'search' => ['field' => 'name', 'operators' => ['eq', 'like', 'prefix']]], ['name','description'], ['updatedAt', 'createdAt', 'name'], 'updatedAt', 'desc', 100, $tenantScopes), 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'create', 'POST', '/api/skywriter/virtual-machines', 'app:skywriter:vm.manage', 'createVm', ['action' => ['placement' => 'global', 'label' => 'Create'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'read', 'GET', '/api/skywriter/virtual-machines/{id}', 'app:skywriter:view', 'showVm', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'update', 'PATCH', '/api/skywriter/virtual-machines/{id}', 'app:skywriter:vm.manage', 'updateVm', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'delete', 'DELETE', '/api/skywriter/virtual-machines/{id}', 'app:skywriter:vm.manage', 'deleteVm', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'start', 'POST', '/api/skywriter/virtual-machines/{id}/start', 'app:skywriter:vm.manage', 'startVm', ['action' => ['placement' => 'detail', 'label' => 'Run action'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'migrate', 'POST', '/api/skywriter/virtual-machines/{id}/migrate', 'app:skywriter:vm.manage', 'migrateVm', ['action' => ['placement' => 'detail', 'label' => 'Run action'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'evacuate', 'POST', '/api/skywriter/virtual-machines/{id}/evacuate', 'app:skywriter:vm.manage', 'evacuateVm', ['action' => ['placement' => 'detail', 'label' => 'Run action'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'stop', 'POST', '/api/skywriter/virtual-machines/{id}/stop', 'app:skywriter:vm.manage', 'stopVm', ['action' => ['placement' => 'detail', 'label' => 'Run action'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'restart', 'POST', '/api/skywriter/virtual-machines/{id}/restart', 'app:skywriter:vm.manage', 'restartVm', ['action' => ['placement' => 'detail', 'label' => 'Run action'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'clone', 'POST', '/api/skywriter/virtual-machines/{id}/clone', 'app:skywriter:vm.manage', 'cloneVm', ['action' => ['placement' => 'detail', 'label' => 'Run action'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'snapshot', 'POST', '/api/skywriter/virtual-machines/{id}/snapshot', 'app:skywriter:vm.manage', 'snapshotVm', ['action' => ['placement' => 'detail', 'label' => 'Run action'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'console', 'POST', '/api/skywriter/virtual-machines/{id}/console', 'app:skywriter:console.use', 'requestConsole', ['action' => ['placement' => 'detail', 'label' => 'Run action'], 'ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'convert_template', 'POST', '/api/skywriter/virtual-machines/{id}/template', 'app:skywriter:vm.manage', 'convertVmToTemplate', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'attach_volume', 'POST', '/api/skywriter/virtual-machines/{id}/volumes', 'app:skywriter:vm.manage', 'attachVmVolume', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'detach_volume', 'DELETE', '/api/skywriter/virtual-machines/{id}/volumes/{volumeId}', 'app:skywriter:vm.manage', 'detachVmVolume', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'attach_network', 'POST', '/api/skywriter/virtual-machines/{id}/networks', 'app:skywriter:vm.manage', 'attachVmNetwork', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'detach_network', 'DELETE', '/api/skywriter/virtual-machines/{id}/networks/{networkId}', 'app:skywriter:vm.manage', 'detachVmNetwork', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'cmdb_link', 'POST', '/api/skywriter/virtual-machines/{id}/cmdb-link', 'app:skywriter:cmdb.manage', 'linkVmCmdb', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'cmdb_unlink', 'DELETE', '/api/skywriter/virtual-machines/{id}/cmdb-link', 'app:skywriter:cmdb.manage', 'unlinkVmCmdb', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
                $method($objectId('virtual_machine'), 'cmdb_reconcile', 'POST', '/api/skywriter/virtual-machines/{id}/cmdb-reconcile', 'app:skywriter:cmdb.manage', 'reconcileVmCmdb', ['ownershipFields' => ['ownerId', 'ownerTeamId', 'sharedWith']]),
            ],
        ];        $objects[] = [
            'id' => $objectId('console_session'), 'label' => 'Console session', 'icon' => 'bi-terminal', 'scope' => 'tenant',
            'fields' => $fields(['id', 'tenantId', 'vmId', 'siteId', 'protocol', 'gatewayUrl', 'tokenHash', 'status', 'issuedAt', 'expiresAt', 'startedAt', 'endedAt', 'usedAt', 'createdBy', 'createdByName', 'createdAt', 'updatedAt', 'signingKeyId', 'signingKeyVersion', 'access', 'permissions']),
            'methods' => [
                $method($objectId('console_session'), 'list', 'GET', '/api/skywriter/console-sessions', 'app:skywriter:view', 'consoleSessions', ['query' => $query(['search' => ['field' => 'vmId', 'operators' => ['eq', 'like', 'prefix']]], ['vmId'], ['updatedAt', 'createdAt', 'status'], 'updatedAt', 'desc', 100, $tenantScopes)]),
                $method($objectId('console_session'), 'read', 'GET', '/api/skywriter/console-sessions/{id}', 'app:skywriter:view', 'showConsoleSession', []),
                $method($objectId('console_session'), 'start', 'POST', '/api/skywriter/console-sessions/{id}/start', 'app:skywriter:console.use', 'startConsoleSession', ['action' => ['placement' => 'detail', 'label' => 'Run action']]),
                $method($objectId('console_session'), 'end', 'POST', '/api/skywriter/console-sessions/{id}/end', 'app:skywriter:console.use', 'endConsoleSession', []),
            ],
        ];        $objects[] = [
            'id' => $objectId('cmdb_link'), 'label' => 'CMDB link', 'icon' => 'bi-diagram-2-fill', 'scope' => 'tenant',
            'fields' => $fields(['id', 'tenantId', 'scope', 'resourceType', 'resourceId', 'externalIdentity', 'ciTenantId', 'ciId', 'ciNumber', 'ciName', 'ciLifecycleStatus', 'syncMode', 'status', 'errorCode', 'provenance', 'metadata', 'lastSyncedAt', 'createdBy', 'updatedBy', 'createdAt', 'updatedAt', 'sourceSystem', 'access', 'permissions']),
            'methods' => [
                $method($objectId('cmdb_link'), 'list', 'GET', '/api/skywriter/cmdb-links', 'app:skywriter:view', 'cmdbLinks', ['query' => $query(['resourceType' => ['field' => 'resourceType', 'operators' => ['eq', 'in']], 'status' => ['field' => 'status', 'operators' => ['eq', 'in']], 'search' => ['field' => 'resourceId', 'operators' => ['eq', 'like', 'prefix']]], ['resourceId','ciName','ciNumber'], ['updatedAt', 'createdAt', 'status'], 'updatedAt', 'desc', 100, $tenantScopes)]),
            ],
        ];

        $attributes = [
            ['id' => 'app:skywriter:attr.actor.team_ids', 'label' => 'Skywriter actor teams', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:skywriter:attr.actor.member_teams', 'label' => 'Skywriter member teams', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:skywriter:attr.actor.manager_teams', 'label' => 'Skywriter manager teams', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:skywriter:attr.actor.is_manager', 'label' => 'Skywriter team manager', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:skywriter:attr.actor.platform_scope', 'label' => 'Skywriter platform-scoped principal', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:skywriter:attr.workspace.scope', 'label' => 'Skywriter workspace scope', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:skywriter:attr.resource.site_id', 'label' => 'Skywriter resource site', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:skywriter:attr.resource.host_id', 'label' => 'Skywriter resource host', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:skywriter:attr.resource.type', 'label' => 'Skywriter resource type', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:skywriter:attr.resource.owner_id', 'label' => 'Skywriter workload owner', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:skywriter:attr.resource.owner_team_id', 'label' => 'Skywriter workload owner team', 'namespace' => 'resource', 'type' => 'reference', 'source' => 'context'],
            ['id' => 'app:skywriter:attr.resource.shared_team_ids', 'label' => 'Skywriter workload shared teams', 'namespace' => 'resource', 'type' => 'string_list', 'source' => 'context'],
        ];
        $relations = [
            ['id' => 'app:skywriter:rel.manager_teams', 'label' => 'Manager teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:skywriter:rel.member_teams', 'label' => 'Member teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:skywriter:rel.owner_teams', 'label' => 'Resource owner teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'owner', 'traversal' => 'direct', 'resolver' => 'ownership', 'maxDepth' => 1],
            ['id' => 'app:skywriter:rel.shared_teams', 'label' => 'Resource shared teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'consuming_team', 'traversal' => 'direct', 'resolver' => 'sharing', 'maxDepth' => 1],
        ];
        $contextProviders = [[
            'id' => 'app:skywriter:context.platform', 'label' => 'Skywriter platform/tenant/ownership context', 'source' => 'app',
            'description' => 'Supplies platform/tenant workspace, site/host resource and team ownership/sharing context.',
            'attributes' => array_column($attributes, 'id'),
            'relations' => array_column($relations, 'id'),
        ]];

        $screen = static function (string $id, string $object, string $kind, string $title, array $metadata, array $extra = []): array {
            return array_merge(['id' => 'app:skywriter:screen.' . $id, 'object' => $object, 'kind' => $kind, 'title' => $title, 'metadata' => $metadata], $extra);
        };
        $nav = static fn (string $group, string $key, string $label, string $icon, int $order): array => [
            'group' => $group, 'key' => $key, 'label' => $label, 'icon' => $icon, 'order' => $order,
        ];
        $slot = static fn (string $id, string $region, string $component, string $label): array => [
            'id' => $id, 'region' => $region, 'component' => $component, 'kind' => 'custom', 'label' => $label, 'metadata' => [],
        ];

        $screens = [
            $screen('overview', $objectId('overview'), 'custom', 'Overview', [
                'route' => '/skywriter', 'operation' => 'read',
                'nav' => $nav('fleet', 'overview', 'Overview', 'bi-speedometer2', 10),
            ], ['slots' => [$slot('overview_dashboard', 'main', 'skywriter-overview', 'Skywriter overview')]]),
            $screen('sites', $objectId('site'), 'list', 'Sites', [
                'route' => '/skywriter/sites', 'operation' => 'list',
                'nav' => $nav('fleet', 'sites', 'Sites', 'bi-geo-alt', 20),
            ], ['form' => 'skywriter_site', 'slots' => [$slot('sites_page', 'main', 'skywriter-sites', 'Sites')]]),
            $screen('site_detail', $objectId('site'), 'detail', 'Site', [
                'route' => '/skywriter/sites/:id', 'operation' => 'read',
            ], ['form' => 'skywriter_site', 'slots' => [$slot('site_detail_page', 'main', 'skywriter-site-detail', 'Site detail')]]),
            $screen('site_create', $objectId('site'), 'create', 'New site', ['route' => '/skywriter/sites/new', 'operation' => 'create'], ['form' => 'skywriter_site']),
            $screen('site_edit', $objectId('site'), 'edit', 'Edit site', ['route' => '/skywriter/sites/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_site']),
            $screen('site_cells', $objectId('site_cell'), 'list', 'Site cells', [
                'route' => '/skywriter/site-cells', 'operation' => 'list',
                'nav' => $nav('fleet', 'site-cells', 'Site cells', 'bi-broadcast', 30),
            ], ['form' => 'skywriter_site_cell', 'slots' => [$slot('site_cells_page', 'main', 'skywriter-site-cells', 'Site cells')]]),
            $screen('site_cell_detail', $objectId('site_cell'), 'detail', 'Site cell', [
                'route' => '/skywriter/site-cells/:id', 'operation' => 'read',
            ], ['form' => 'skywriter_site_cell', 'slots' => [$slot('site_cell_detail_page', 'main', 'skywriter-site-cell-detail', 'Site cell detail')]]),
            $screen('site_cell_create', $objectId('site_cell'), 'create', 'New site cell', ['route' => '/skywriter/site-cells/new', 'operation' => 'create'], ['form' => 'skywriter_site_cell']),
            $screen('site_cell_edit', $objectId('site_cell'), 'edit', 'Edit site cell', ['route' => '/skywriter/site-cells/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_site_cell']),
            $screen('hosts', $objectId('host'), 'list', 'Hosts', [
                'route' => '/skywriter/hosts', 'operation' => 'list',
                'nav' => $nav('fleet', 'hosts', 'Hosts', 'bi-hdd-rack', 40),
            ], ['form' => 'skywriter_host', 'slots' => [$slot('hosts_page', 'main', 'skywriter-hosts', 'Hosts')]]),
            $screen('host_detail', $objectId('host'), 'detail', 'Host', [
                'route' => '/skywriter/hosts/:id', 'operation' => 'read',
            ], ['form' => 'skywriter_host', 'slots' => [$slot('host_detail_page', 'main', 'skywriter-host-detail', 'Host detail')]]),
            $screen('host_create', $objectId('host'), 'create', 'New host', ['route' => '/skywriter/hosts/new', 'operation' => 'create'], ['form' => 'skywriter_host']),
            $screen('host_edit', $objectId('host'), 'edit', 'Edit host', ['route' => '/skywriter/hosts/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_host']),
            $screen('virtual_machines', $objectId('virtual_machine'), 'list', 'Virtual machines', [
                'route' => '/skywriter/virtual-machines', 'operation' => 'list',
                'nav' => $nav('fleet', 'virtual-machines', 'Virtual machines', 'bi-pc-display', 50),
            ], ['form' => 'skywriter_vm', 'slots' => [$slot('virtual_machines_page', 'main', 'skywriter-virtual-machines', 'Virtual machines')]]),
            $screen('virtual_machine_create', $objectId('virtual_machine'), 'create', 'New virtual machine', ['route' => '/skywriter/virtual-machines/new', 'operation' => 'create'], ['form' => 'skywriter_vm']),
            $screen('virtual_machine_edit', $objectId('virtual_machine'), 'edit', 'Edit virtual machine', ['route' => '/skywriter/virtual-machines/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_vm']),
            $screen('storage', $objectId('storage_cluster'), 'list', 'Storage', [
                'route' => '/skywriter/storage', 'operation' => 'list',
                'nav' => $nav('resources', 'storage', 'Storage', 'bi-hdd-stack', 10),
            ], ['form' => 'skywriter_storage_cluster', 'slots' => [$slot('storage_page', 'main', 'skywriter-storage', 'Storage')]]),
            $screen('networks', $objectId('network'), 'list', 'Networks', [
                'route' => '/skywriter/networks', 'operation' => 'list',
                'nav' => $nav('resources', 'networks', 'Networks', 'bi-diagram-3', 20),
            ], ['form' => 'skywriter_network', 'slots' => [$slot('networks_page', 'main', 'skywriter-networks', 'Networks')]]),
            $screen('templates', $objectId('template'), 'list', 'Templates', [
                'route' => '/skywriter/templates', 'operation' => 'list',
                'nav' => $nav('resources', 'templates', 'Templates', 'bi-file-earmark-richtext', 30),
            ], ['form' => 'skywriter_template']),
            $screen('template_create', $objectId('template'), 'create', 'New template', ['route' => '/skywriter/templates/new', 'operation' => 'create'], ['form' => 'skywriter_template']),
            $screen('template_edit', $objectId('template'), 'edit', 'Edit template', ['route' => '/skywriter/templates/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_template']),
            $screen('images', $objectId('guest_image'), 'list', 'Images', [
                'route' => '/skywriter/images', 'operation' => 'list',
                'nav' => $nav('resources', 'images', 'Images', 'bi-disc', 40),
            ], ['form' => 'skywriter_guest_image', 'slots' => [$slot('images_page', 'main', 'skywriter-guest-images', 'Guest images')]]),
            $screen('guest_image_create', $objectId('guest_image'), 'create', 'New guest image', ['route' => '/skywriter/images/new', 'operation' => 'create'], ['form' => 'skywriter_guest_image']),
            $screen('guest_image_edit', $objectId('guest_image'), 'edit', 'Edit guest image', ['route' => '/skywriter/images/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_guest_image']),
            $screen('cluster_create', $objectId('cluster'), 'create', 'New cluster', ['route' => '/skywriter/clusters/new', 'operation' => 'create'], ['form' => 'skywriter_cluster']),
            $screen('cluster_edit', $objectId('cluster'), 'edit', 'Edit cluster', ['route' => '/skywriter/clusters/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_cluster']),
            $screen('host_image_create', $objectId('host_image'), 'create', 'New host image', ['route' => '/skywriter/host-images/new', 'operation' => 'create'], ['form' => 'skywriter_host_image']),
            $screen('host_image_edit', $objectId('host_image'), 'edit', 'Edit host image', ['route' => '/skywriter/host-images/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_host_image']),
            $screen('host_config_create', $objectId('host_config'), 'create', 'New host configuration', ['route' => '/skywriter/host-configs/new', 'operation' => 'create'], ['form' => 'skywriter_host_config']),
            $screen('host_config_edit', $objectId('host_config'), 'edit', 'Edit host configuration', ['route' => '/skywriter/host-configs/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_host_config']),
            $screen('storage_cluster_create', $objectId('storage_cluster'), 'create', 'New storage cluster', ['route' => '/skywriter/storage/clusters/new', 'operation' => 'create'], ['form' => 'skywriter_storage_cluster']),
            $screen('storage_cluster_edit', $objectId('storage_cluster'), 'edit', 'Edit storage cluster', ['route' => '/skywriter/storage/clusters/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_storage_cluster']),
            $screen('storage_pool_create', $objectId('storage_pool'), 'create', 'New storage pool', ['route' => '/skywriter/storage/pools/new', 'operation' => 'create'], ['form' => 'skywriter_storage_pool']),
            $screen('storage_pool_edit', $objectId('storage_pool'), 'edit', 'Edit storage pool', ['route' => '/skywriter/storage/pools/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_storage_pool']),
            $screen('network_create', $objectId('network'), 'create', 'New network', ['route' => '/skywriter/networks/new', 'operation' => 'create'], ['form' => 'skywriter_network']),
            $screen('network_edit', $objectId('network'), 'edit', 'Edit network', ['route' => '/skywriter/networks/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_network']),
            $screen('subnet_create', $objectId('subnet'), 'create', 'New subnet', ['route' => '/skywriter/subnets/new', 'operation' => 'create'], ['form' => 'skywriter_subnet']),
            $screen('subnet_edit', $objectId('subnet'), 'edit', 'Edit subnet', ['route' => '/skywriter/subnets/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_subnet']),
            $screen('fabric_profile_create', $objectId('fabric_profile'), 'create', 'New fabric profile', ['route' => '/skywriter/fabric-profiles/new', 'operation' => 'create'], ['form' => 'skywriter_fabric_profile']),
            $screen('fabric_profile_edit', $objectId('fabric_profile'), 'edit', 'Edit fabric profile', ['route' => '/skywriter/fabric-profiles/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_fabric_profile']),
            $screen('volume_create', $objectId('volume'), 'create', 'New volume', ['route' => '/skywriter/volumes/new', 'operation' => 'create'], ['form' => 'skywriter_volume']),
            $screen('volume_edit', $objectId('volume'), 'edit', 'Edit volume', ['route' => '/skywriter/volumes/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_volume']),
            $screen('quota_create', $objectId('quota'), 'create', 'New quota', ['route' => '/skywriter/quotas/new', 'operation' => 'create'], ['form' => 'skywriter_quota']),
            $screen('quota_edit', $objectId('quota'), 'edit', 'Edit quota', ['route' => '/skywriter/quotas/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_quota']),
            $screen('network_acl_create', $objectId('network_acl'), 'create', 'New network ACL', ['route' => '/skywriter/network-acls/new', 'operation' => 'create'], ['form' => 'skywriter_network_acl']),
            $screen('network_acl_edit', $objectId('network_acl'), 'edit', 'Edit network ACL', ['route' => '/skywriter/network-acls/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_network_acl']),
            $screen('vm_spec_create', $objectId('vm_spec'), 'create', 'New VM spec', ['route' => '/skywriter/vm-specs/new', 'operation' => 'create'], ['form' => 'skywriter_vm_spec']),
            $screen('vm_spec_edit', $objectId('vm_spec'), 'edit', 'Edit VM spec', ['route' => '/skywriter/vm-specs/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_vm_spec']),
            $screen('vm_pool_create', $objectId('vm_pool'), 'create', 'New VM pool', ['route' => '/skywriter/vm-pools/new', 'operation' => 'create'], ['form' => 'skywriter_vm_pool']),
            $screen('vm_pool_edit', $objectId('vm_pool'), 'edit', 'Edit VM pool', ['route' => '/skywriter/vm-pools/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_vm_pool']),
            $screen('iso_create', $objectId('iso'), 'create', 'New ISO', ['route' => '/skywriter/isos/new', 'operation' => 'create'], ['form' => 'skywriter_iso']),
            $screen('iso_edit', $objectId('iso'), 'edit', 'Edit ISO', ['route' => '/skywriter/isos/:id/edit', 'operation' => 'update'], ['form' => 'skywriter_iso']),
        ];

        return [
            'appId' => 'skywriter',
            'schemaVersion' => 1,
            'modelVersion' => '2026.12',
            'objects' => $objects,
            'capabilities' => $capabilities,
            'rolePacks' => $rolePacks,
            'roleSlots' => [],
            'attributes' => $attributes,
            'relations' => $relations,
            'contextProviders' => $contextProviders,
            'screens' => $screens,
            'routes' => [],
            'metadata' => [
                'apiPrefix' => '/api/skywriter',
                'landing' => 'app:skywriter:screen.overview',
                'navigationGroups' => [
                    ['id' => 'fleet', 'label' => 'Fleet', 'icon' => 'bi-hdd-rack', 'order' => 10],
                    ['id' => 'resources', 'label' => 'Resources', 'icon' => 'bi-boxes', 'order' => 20],
                ],
            ],
        ];
    }
}
