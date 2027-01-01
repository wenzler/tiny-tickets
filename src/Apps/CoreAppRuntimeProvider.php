<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Contracts\AppMetaContributorInterface;
use TinyTickets\Contracts\AppModelContributorInterface;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\Context\CoreContextProvider;
use TinyTickets\Services\CorePolicies;

/** Kernel-owned core identity/admin/platform/integration AppModel and storage metadata. */
final class CoreAppRuntimeProvider extends AbstractAppRuntimeProvider implements AppModelContributorInterface, AppMetaContributorInterface, AuthorizationPolicyContributorInterface, DataAdminContributorInterface
{
    private ?App $app = null;
    private ?CoreDispatcher $dispatcher = null;
    private ?CoreContextProvider $contextProvider = null;

    public function appId(): string
    {
        return 'core';
    }

    public function documents(): array
    {
        return [
            'groups.json' => $this->doc('groups.json', ['namespace' => 'core', 'table' => 'groups', 'columns' => ['code' => 'code', 'name' => 'name', 'active' => 'active']]),
            'access_grants.json' => $this->doc('access_grants.json', ['namespace' => 'core', 'table' => 'access_grants', 'columns' => ['app_id' => 'appId', 'object_type' => 'objectType', 'object_id' => 'objectId', 'principal_type' => 'principalType', 'principal_id' => 'principalId', 'role' => 'role']]),
            'attachments.json' => $this->doc('attachments.json', ['namespace' => 'core', 'table' => 'attachments', 'columns' => ['entity_type' => 'entityType', 'entity_id' => 'entityId', 'filename' => 'filename', 'sha256' => 'sha256', 'size_bytes' => 'sizeBytes']]),
            'outbox.json' => $this->doc('outbox.json', ['namespace' => 'core', 'table' => 'outbox_messages', 'columns' => ['queue_id' => 'queueId', 'ticket_number' => 'ticketNumber', 'created_at' => 'createdAt', 'lease_expires_at' => 'leaseExpiresAt']]),
            'mail_queues.json' => $this->doc('mail_queues.json', ['namespace' => 'core', 'table' => 'mail_queues', 'columns' => ['email' => 'email', 'is_default' => 'isDefault', 'outbound_enabled' => 'outboundEnabled', 'inbound_enabled' => 'inboundEnabled']]),
            'tenant_directories.json' => $this->doc('tenant_directories.json', ['namespace' => 'core', 'table' => 'tenant_directories', 'columns' => ['enabled' => 'enabled']]),
            'tenant_categories.json' => $this->doc('tenant_categories.json', ['namespace' => 'core', 'table' => 'categories', 'columns' => ['object_type' => 'objectType', 'key' => 'key', 'name' => 'name', 'active' => 'active']]),
            'tenant_value_lists.json' => $this->doc('tenant_value_lists.json', ['namespace' => 'core', 'table' => 'data_list_entries', 'columns' => ['list_key' => 'listKey', 'key' => 'key', 'label' => 'label', 'active' => 'active']]),
            'mail_agents.json' => $this->doc('mail_agents.json', ['namespace' => 'core', 'table' => 'mail_agents', 'columns' => ['email' => 'email', 'status' => 'status', 'last_seen_at' => 'lastSeenAt']]),
            'tasks.json' => $this->doc('tasks.json', ['namespace' => 'core', 'table' => 'tasks', 'columns' => ['parent_type' => 'parentType', 'parent_id' => 'parentId', 'title' => 'title', 'assignee_id' => 'assigneeId', 'group_id' => 'groupId', 'due_at' => 'dueAt', 'completed_at' => 'completedAt', 'completed_by_id' => 'completedById']]),
            'approvals.json' => $this->doc('approvals.json', ['namespace' => 'core', 'table' => 'approvals', 'columns' => ['parent_type' => 'parentType', 'parent_id' => 'parentId', 'title' => 'title', 'chain_name' => 'chainName', 'mode' => 'mode', 'requested_by_id' => 'requestedById', 'due_at' => 'dueAt']]),
            'view_preferences.json' => $this->doc('view_preferences.json', ['namespace' => 'core']),
            'platform_preferences.json' => $this->doc('platform_preferences.json', ['namespace' => 'core']),
            'notification_settings.json' => $this->doc('notification_settings.json', ['namespace' => 'core']),
            'data_changes.json' => $this->doc('data_changes.json', ['namespace' => 'core']),
            'data_management_log.json' => $this->doc('data_management_log.json', ['namespace' => 'core']),
            'reporting_read_model.json' => $this->doc('reporting_read_model.json', ['namespace' => 'core']),
            'workspace_plugins.json' => $this->doc('workspace_plugins.json', ['namespace' => 'core']),
            'app_grants.json' => $this->doc('app_grants.json', ['namespace' => 'core']),
            'app_grant_audit.json' => $this->doc('app_grant_audit.json', ['namespace' => 'core']),
            'app_credentials.json' => $this->doc('app_credentials.json', ['namespace' => 'core']),
            'app_provider_endpoints.json' => $this->doc('app_provider_endpoints.json', ['namespace' => 'core']),
            'federation_peers.json' => $this->doc('federation_peers.json', ['namespace' => 'core']),
            'federation_external_references.json' => $this->doc('federation_external_references.json', ['namespace' => 'core']),
            'provider_idempotency.json' => $this->doc('provider_idempotency.json', ['namespace' => 'core']),
            'webhook_subscriptions.json' => $this->doc('webhook_subscriptions.json', ['namespace' => 'core']),
            'webhook_events.json' => $this->doc('webhook_events.json', ['namespace' => 'core']),
            'webhook_deliveries.json' => $this->doc('webhook_deliveries.json', ['namespace' => 'core']),
            'auth_config.json' => $this->doc('auth_config.json', ['namespace' => 'core']),
            'auth_tokens.json' => $this->doc('auth_tokens.json', ['namespace' => 'core']),
            'standalone_auth_codes.json' => $this->doc('standalone_auth_codes.json', ['namespace' => 'core']),
            'standalone_auth_refresh.json' => $this->doc('standalone_auth_refresh.json', ['namespace' => 'core']),
            'identity_federation_replay.json' => $this->doc('identity_federation_replay.json', ['namespace' => 'core']),
            'tenant_quotas.json' => $this->doc('tenant_quotas.json', ['namespace' => 'core']),
            'attachment_audit.json' => $this->doc('attachment_audit.json', ['namespace' => 'core']),
            'retention_runs.json' => $this->doc('retention_runs.json', ['namespace' => 'core']),
            'report_subscriptions.json' => $this->doc('report_subscriptions.json', ['namespace' => 'core']),
            'report_runs.json' => $this->doc('report_runs.json', ['namespace' => 'core']),
            'user_notifications.json' => $this->doc('user_notifications.json', ['namespace' => 'core']),
            'domain_audit.json' => $this->doc('domain_audit.json', ['namespace' => 'core']),
        ];
    }

    public function modules(): array
    {
        return [];
    }

    public function registerSupportServices(App $app): void
    {
        $this->app = $app;
        $this->dispatcher = new CoreDispatcher($app);
        $this->contextProvider = new CoreContextProvider($app->teamHierarchy);
    }

    public function contextProviders(): array
    {
        return $this->contextProvider !== null ? [$this->contextProvider] : [];
    }

    public function appModel(): array
    {
        return CoreAppModel::definition(
            fn (string $objectId, string $operation, string $kind): mixed => $this->methodBinding($kind),
            fn (string $id): mixed => $this->explicitBinding($id)
        );
    }

    private function methodBinding(string $kind): mixed
    {
        if ($this->dispatcher === null) {
            return 'core.method.' . $kind;
        }
        return function (array $params, \TinyTickets\Core\Request $request, \TinyTickets\Model\EvaluationContext $context, \TinyTickets\Model\PolicyDecisionResult $decision) use ($kind): \TinyTickets\Core\Response {
            unset($context, $decision);
            return $this->dispatcher->dispatchMethod($kind, $request, $params);
        };
    }

    private function explicitBinding(string $id): mixed
    {
        if ($this->dispatcher === null) {
            return 'core.route.' . $id;
        }
        return function (array $params, \TinyTickets\Core\Request $request, ?AuthContextDTO $ctx, $definition, $model) use ($id): \TinyTickets\Core\Response {
            unset($ctx, $definition, $model);
            return $this->dispatcher->dispatchExplicit($id, $request, $params);
        };
    }

    public function authorizationPolicy(): array
    {
        return CorePolicies::policy();
    }

    public function contributeDataAdmin(App $app): array
    {
        unset($app);
        return ['resources' => [
            [
                'id' => 'groups',
                'label' => 'Teams/groups',
                'description' => 'Support groups and teams used for routing, assignment and notifications.',
                'group' => 'Core',
                'area' => 'groups',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/groups'],
                    'create' => ['method' => 'POST', 'path' => '/api/groups'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/groups/{id}'],
                    'deactivate' => ['method' => 'DELETE', 'path' => '/api/groups/{id}'],
                ],
                'route' => '/data/groups',
                'approval' => true,
            ],
            [
                'id' => 'lists',
                'label' => 'Option lists',
                'description' => 'Shared tenant option lists and controlled vocabularies used by forms across built-in apps and plugins.',
                'kind' => 'option_lists',
                'group' => 'Core',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/lists'],
                    'create' => ['method' => 'POST', 'path' => '/api/lists'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/lists/{listKey}/{id}'],
                    'deactivate' => ['method' => 'DELETE', 'path' => '/api/lists/{listKey}/{id}'],
                ],
                'route' => '/data?tab=lists',
                'approval' => true,
            ],
        ]];
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $tenantId = $ctx->tenant->id;
        $categories = [];
        foreach (($meta['categories'] ?? []) as $cat) {
            $categories[] = $cat;
        }
        foreach ($app->categoryService->listFor($ctx, 'incident') as $cat) {
            if (!$cat['base']) {
                $categories[] = ['id' => $cat['id'], 'label' => $cat['label'], 'subcategories' => []];
            }
        }
        $meta['categories'] = $categories;
        $meta['changeCategories'] = $app->categoryService->optionsFor($tenantId, 'change');
        $meta['problemCategories'] = $app->categoryService->optionsFor($tenantId, 'problem');
        $meta['serviceRequestCategories'] = $app->categoryService->optionsFor($tenantId, 'service_request');
        $meta['knowledgeCategories'] = $app->categoryService->optionsFor($tenantId, 'knowledge');
        $meta['assetCategories'] = $app->categoryService->optionsFor($tenantId, 'asset');
        $listOptions = $app->dataListService->optionsAll($tenantId);
        foreach ([
            'asset_locations' => 'assetLocations', 'asset_countries' => 'assetCountries', 'service_hours' => 'serviceHours',
            'availability_targets' => 'availabilityTargets', 'asset_vendors' => 'assetVendors',
            'asset_operating_systems' => 'operatingSystems', 'environments' => 'environments',
            'service_catalog' => 'serviceCatalog', 'service_catalog_categories' => 'serviceCatalogCategories',
            'team_kinds' => 'teamKinds',
        ] as $listKey => $metaKey) {
            $meta[$metaKey] = $listOptions[$listKey] ?? [];
        }
        $meta['dataListKeys'] = array_map(
            static fn (array $d): array => [
                'id' => $d['key'], 'key' => $d['key'], 'label' => $d['label'],
                'actions' => $d['actions'] ?? [], 'allowedActions' => $d['allowedActions'] ?? [],
            ],
            array_values($app->dataListService->descriptors($ctx))
        );

        $catalog = $app->dataAdminRegistry->catalogForContext($ctx);
        $meta['dataAdmin'] = $catalog;
        $meta['dataAdminResources'] = $catalog['resources'];
        $appDataAdmin = [];
        foreach ($app->dataAdminRegistry->appIdsWithContributions($ctx->tenant->id) as $appId) {
            $appCatalog = $app->dataAdminRegistry->catalogForContext($ctx, $appId, false);
            if ($appCatalog['resources'] === [] && $appCatalog['optionLists'] === []) {
                continue;
            }
            $manifest = $app->pluginCatalog->find($appId);
            $appDataAdmin[$appId] = [
                'app' => $appId,
                'label' => (string) ($manifest['label'] ?? ucfirst(str_replace('_', ' ', $appId))),
                'brand' => (string) ($manifest['brand'] ?? $manifest['label'] ?? ucfirst(str_replace('_', ' ', $appId))),
                'catalog' => $appCatalog,
            ];
        }
        $meta['appDataAdmin'] = $appDataAdmin;

        $events = [['id' => '*', 'label' => 'All events (*)']];
        foreach ($app->webhooks->eventCatalog() as $entry) {
            $events[] = ['id' => $entry['id'], 'label' => $entry['id']];
        }
        $meta['webhookEvents'] = $events;

        $meta['platform'] = [
            'mainApp' => $app->platformService->mainApp($ctx),
            'canAccessSetup' => $app->platformService->canAccessSetup($ctx),
            'setupRoute' => '/admin/overview',
            'adminSections' => $app->platformService->adminSectionsFor($ctx),
            'manifestCatalog' => 'config/plugins.json',
            'access' => $app->authorization->accessMap($ctx, 'core_platform', CorePolicies::tenantObject($ctx->tenant->id)),
        ];
        return $meta;
    }
}
