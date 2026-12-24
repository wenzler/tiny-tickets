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

    public function storageCollections(): array
    {
        return [
            'groups.json' => ['table' => 'groups', 'columns' => ['code' => 'code', 'name' => 'name', 'active' => 'active']],
            'access_grants.json' => ['table' => 'access_grants', 'columns' => ['app_id' => 'appId', 'object_type' => 'objectType', 'object_id' => 'objectId', 'principal_type' => 'principalType', 'principal_id' => 'principalId', 'role' => 'role']],
            'attachments.json' => ['table' => 'attachments', 'columns' => ['entity_type' => 'entityType', 'entity_id' => 'entityId', 'filename' => 'filename', 'sha256' => 'sha256', 'size_bytes' => 'sizeBytes']],
            'routing_rules.json' => ['table' => 'routing_rules', 'columns' => ['name' => 'name', 'order' => 'order', 'active' => 'active']],
            'outbox.json' => ['table' => 'outbox_messages', 'columns' => ['queue_id' => 'queueId', 'ticket_number' => 'ticketNumber', 'created_at' => 'createdAt', 'lease_expires_at' => 'leaseExpiresAt']],
            'mail_queues.json' => ['table' => 'mail_queues', 'columns' => ['email' => 'email', 'is_default' => 'isDefault', 'outbound_enabled' => 'outboundEnabled', 'inbound_enabled' => 'inboundEnabled']],
            'tenant_directories.json' => ['table' => 'tenant_directories', 'columns' => ['enabled' => 'enabled']],
            'tenant_categories.json' => ['table' => 'categories', 'columns' => ['object_type' => 'objectType', 'key' => 'key', 'name' => 'name', 'active' => 'active']],
            'tenant_value_lists.json' => ['table' => 'data_list_entries', 'columns' => ['list_key' => 'listKey', 'key' => 'key', 'label' => 'label', 'active' => 'active']],
            'mail_agents.json' => ['table' => 'mail_agents', 'columns' => ['email' => 'email', 'status' => 'status', 'last_seen_at' => 'lastSeenAt']],
            'tasks.json' => ['table' => 'tasks', 'columns' => ['parent_type' => 'parentType', 'parent_id' => 'parentId', 'title' => 'title', 'assignee_id' => 'assigneeId', 'group_id' => 'groupId', 'due_at' => 'dueAt', 'completed_at' => 'completedAt', 'completed_by_id' => 'completedById']],
            'approvals.json' => ['table' => 'approvals', 'columns' => ['parent_type' => 'parentType', 'parent_id' => 'parentId', 'title' => 'title', 'chain_name' => 'chainName', 'mode' => 'mode', 'requested_by_id' => 'requestedById', 'due_at' => 'dueAt']],
        ];
    }

    public function deletionFiles(): array
    {
        return [
            'groups.json',
            'access_grants.json',
            'attachments.json',
            'outbox.json',
            'mail_queues.json',
            'tenant_directories.json',
            'tenant_categories.json',
            'tenant_value_lists.json',
            'mail_agents.json',
            'view_preferences.json',
            'platform_preferences.json',
            'notification_settings.json',
            'data_changes.json',
            'data_management_log.json',
            'reporting_read_model.json',
            'workspace_plugins.json',
            'app_grants.json',
            'app_grant_audit.json',
            'app_credentials.json',
            'app_provider_endpoints.json',
            'webhook_subscriptions.json',
            'webhook_events.json',
            'webhook_deliveries.json',
            'auth_config.json',
            'auth_tokens.json',
            'tenant_quotas.json',
            'attachment_audit.json',
            'retention_runs.json',
            'report_subscriptions.json',
            'report_runs.json',
            'tasks.json',
            'approvals.json',
            'user_notifications.json',
        ];
    }

    public function layoutMigrationFiles(): array
    {
        return array_values(array_unique(array_merge($this->deletionFiles(), [
            'tenant_value_lists.json',
            'platform_preferences.json',
            'notification_settings.json',
            'app_provider_endpoints.json',
        ])));
    }
}
