<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/** Kernel-owned tenant lifecycle/storage metadata (not a manifest app). */
final class CoreAppRuntimeProvider extends AbstractAppRuntimeProvider
{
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
        return [
            new \TinyTickets\Modules\CoreModule(),
            new \TinyTickets\Modules\ScimModule(),
            new \TinyTickets\Modules\IntegrationModule(),
            new \TinyTickets\Modules\ControlModule(),
            new \TinyTickets\Modules\DataAdminModule(),
            new \TinyTickets\Modules\WorkflowModule(),
            new \TinyTickets\Modules\UserNotificationModule(),
            new \TinyTickets\Modules\PlatformModule(),
            new \TinyTickets\Modules\FederationModule(),
            new \TinyTickets\Modules\StandaloneModule(),
            new \TinyTickets\Modules\IdentityFederationModule(),
            new \TinyTickets\Modules\I18nModule(),
            new \TinyTickets\Modules\AdminModule(),
            new \TinyTickets\Modules\AttachmentModule(),
        ];
    }

}
