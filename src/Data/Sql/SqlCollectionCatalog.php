<?php

declare(strict_types=1);

namespace TinyTickets\Data\Sql;

/**
 * Shared relational collection catalog used by SQLite and PostgreSQL stores.
 * Every logical tenant JSON document maps to one table; explicit columns are
 * derived from the same definitions for both SQL dialects.
 */
final class SqlCollectionCatalog
{
    /** High-volume tables partitioned by created time in PostgreSQL. */
    public const HIGH_VOLUME_TABLES = ['tickets', 'changes', 'problems', 'service_requests'];

    /** @return array<string, array{table:string,columns:array<string,mixed>}> */
    public static function specs(): array
    {
        return [
            'groups.json' => ['table' => 'groups', 'columns' => ['code' => 'code', 'name' => 'name', 'active' => 'active']],
            'access_grants.json' => ['table' => 'access_grants', 'columns' => ['app_id' => 'appId', 'object_type' => 'objectType', 'object_id' => 'objectId', 'principal_type' => 'principalType', 'principal_id' => 'principalId', 'role' => 'role']],
            'assets.json' => ['table' => 'assets', 'columns' => ['ci_number' => 'ciNumber', 'type' => 'type', 'name' => 'name', 'lifecycle_status' => 'lifecycleStatus', 'owner_id' => 'ownerId', 'support_group_id' => 'supportGroupId']],
            'tickets.json' => ['table' => 'tickets', 'columns' => ['number' => 'number', 'title' => 'title', 'description' => 'description', 'priority' => 'priority', 'category' => 'category', 'group_id' => 'groupId', 'assignee_id' => 'assigneeId', 'reported_by_id' => 'reportedById', 'requester_name' => ['requester', 'name'], 'requester_email' => ['requester', 'email'], 'resolution_notes' => 'resolutionNotes', 'major_incident' => 'majorIncident', 'created_at' => 'createdAt', 'resolved_at' => 'resolvedAt', 'closed_at' => 'closedAt']],
            'changes.json' => ['table' => 'changes', 'columns' => ['reference' => 'reference', 'title' => 'title', 'type' => 'type', 'risk' => 'risk', 'impact' => 'impact', 'category' => 'category', 'created_by_id' => 'createdById', 'created_at' => 'createdAt', 'actual_end_at' => 'actualEndAt']],
            'problems.json' => ['table' => 'problems', 'columns' => ['reference' => 'reference', 'title' => 'title', 'priority' => 'priority', 'category' => 'category', 'owner_id' => 'ownerId', 'support_group_id' => 'supportGroupId', 'created_by_id' => 'createdById', 'created_at' => 'createdAt', 'closed_at' => 'closedAt']],
            'service_requests.json' => ['table' => 'service_requests', 'columns' => ['reference' => 'reference', 'title' => 'title', 'priority' => 'priority', 'catalog_item' => 'catalogItem', 'requested_by_id' => 'requestedById', 'support_group_id' => 'supportGroupId', 'assignee_id' => 'assigneeId', 'created_at' => 'createdAt', 'fulfilled_at' => 'fulfilledAt']],
            'service_catalog_items.json' => ['table' => 'service_catalog_items', 'columns' => ['code' => 'code', 'name' => 'name', 'category' => 'category', 'visibility' => 'visibility', 'active' => 'active']],
            'knowledge.json' => ['table' => 'knowledge_articles', 'columns' => ['reference' => 'reference', 'title' => 'title', 'category' => 'category']],
            'knowledge_feedback.json' => ['table' => 'knowledge_feedback', 'columns' => ['article_id' => 'articleId', 'source' => 'source', 'helpful' => 'helpful', 'submitted_by_id' => 'submittedById', 'created_at' => 'createdAt']],
            'knowledge_versions.json' => ['table' => 'knowledge_versions', 'columns' => ['article_id' => 'articleId', 'version' => 'version', 'status' => 'status', 'source' => 'source', 'created_by_id' => 'createdById', 'created_at' => 'createdAt']],
            'attachments.json' => ['table' => 'attachments', 'columns' => ['entity_type' => 'entityType', 'entity_id' => 'entityId', 'filename' => 'filename', 'sha256' => 'sha256', 'size_bytes' => 'sizeBytes']],
            'routing_rules.json' => ['table' => 'routing_rules', 'columns' => ['name' => 'name', 'order' => 'order', 'active' => 'active']],
            'outbox.json' => ['table' => 'outbox_messages', 'columns' => ['queue_id' => 'queueId', 'ticket_number' => 'ticketNumber', 'created_at' => 'createdAt', 'lease_expires_at' => 'leaseExpiresAt']],
            'mail_queues.json' => ['table' => 'mail_queues', 'columns' => ['email' => 'email', 'is_default' => 'isDefault', 'outbound_enabled' => 'outboundEnabled', 'inbound_enabled' => 'inboundEnabled']],
            'tenant_directories.json' => ['table' => 'tenant_directories', 'columns' => ['enabled' => 'enabled']],
            'tenant_categories.json' => ['table' => 'categories', 'columns' => ['object_type' => 'objectType', 'key' => 'key', 'name' => 'name', 'active' => 'active']],
            'tenant_value_lists.json' => ['table' => 'data_list_entries', 'columns' => ['list_key' => 'listKey', 'key' => 'key', 'label' => 'label', 'active' => 'active']],
            'sla_levels.json' => ['table' => 'sla_levels', 'columns' => ['criticality' => 'criticality', 'environment' => 'environment']],
            'change_templates.json' => ['table' => 'change_templates', 'columns' => ['name' => 'name', 'active' => 'active', 'version' => 'version']],
            'change_calendar_windows.json' => ['table' => 'change_calendar_windows', 'columns' => ['name' => 'name', 'type' => 'type', 'start_at' => 'start', 'end_at' => 'end', 'active' => 'active']],
            'releases.json' => ['table' => 'releases', 'columns' => ['reference' => 'reference', 'name' => 'name', 'version' => 'version', 'owner_id' => 'ownerId', 'support_group_id' => 'supportGroupId']],
            'sla_calendars.json' => ['table' => 'sla_calendars', 'columns' => ['name' => 'name', 'timezone' => 'timezone', 'is_default' => 'isDefault', 'active' => 'active']],
            'sla_policies.json' => ['table' => 'sla_policies', 'columns' => ['near_breach_percent' => 'nearBreachPercent']],
            'sla_alerts.json' => ['table' => 'sla_alerts', 'columns' => ['entity_type' => 'entityType', 'entity_id' => 'entityId', 'reference' => 'reference', 'clock' => 'clock', 'threshold' => 'threshold', 'triggered_at' => 'triggeredAt']],
            'feedback.json' => ['table' => 'feedback', 'columns' => ['ticket_id' => 'ticketId', 'score' => 'score', 'created_at' => 'createdAt']],
            'pirs.json' => ['table' => 'pirs', 'columns' => ['ticket_id' => 'ticketId', 'title' => 'title']],
            'improvement_actions.json' => ['table' => 'improvement_actions', 'columns' => ['priority' => 'priority', 'owner_id' => 'ownerId', 'source_type' => 'sourceType', 'source_id' => 'sourceId', 'due_date' => 'dueDate']],
            'customer_organisations.json' => ['table' => 'customer_organisations', 'columns' => ['code' => 'code', 'name' => 'name', 'active' => 'active']],
            'customer_contacts.json' => ['table' => 'customer_contacts', 'columns' => ['name' => 'name', 'email' => 'email', 'organisation_id' => 'organisationId']],
            'customer_sites.json' => ['table' => 'customer_sites', 'columns' => ['code' => 'code', 'name' => 'name', 'organisation_id' => 'organisationId']],
            'customer_contracts.json' => ['table' => 'contracts', 'columns' => ['reference' => 'reference', 'name' => 'name', 'organisation_id' => 'organisationId']],
            'vulnerabilities.json' => ['table' => 'vulnerabilities', 'columns' => ['cve_id' => 'cveId', 'severity' => 'severity']],
            'views.json' => ['table' => 'views', 'columns' => ['name' => 'name', 'entity' => 'entity']],
            'projects.json' => ['table' => 'projects', 'columns' => ['key' => 'key', 'name' => 'name', 'type' => 'type']],
            'work_items.json' => ['table' => 'work_items', 'columns' => ['reference' => 'reference', 'project_id' => 'projectId', 'type' => 'type', 'priority' => 'priority', 'assignee_id' => 'assigneeId']],
            'sprints.json' => ['table' => 'sprints', 'columns' => ['project_id' => 'projectId', 'name' => 'name']],
            'standups.json' => ['table' => 'standups', 'columns' => ['project_id' => 'projectId', 'user_id' => 'userId', 'date' => 'date']],
            'standup_sessions.json' => ['table' => 'standup_sessions', 'columns' => ['project_id' => 'projectId', 'date' => 'date']],
            'ceremony_sessions.json' => ['table' => 'ceremony_sessions', 'columns' => ['project_id' => 'projectId', 'ceremony_id' => 'ceremonyId']],
            'drawer_drawers.json' => ['table' => 'drawer_drawers', 'columns' => ['key' => 'key', 'name' => 'name', 'visibility' => 'visibility']],
            'drawer_nodes.json' => ['table' => 'drawer_nodes', 'columns' => ['drawer_id' => 'drawerId', 'parent_id' => 'parentId', 'type' => 'type', 'title' => 'title', 'restricted' => 'restricted']],
            'drawer_revisions.json' => ['table' => 'drawer_revisions', 'columns' => ['drawer_id' => 'drawerId', 'node_id' => 'nodeId', 'revision_number' => 'revisionNumber', 'hash' => 'hash', 'created_at' => 'createdAt']],
            'drawer_files.json' => ['table' => 'drawer_files', 'columns' => ['drawer_id' => 'drawerId', 'node_id' => 'nodeId', 'filename' => 'filename', 'mime' => 'mime', 'sha256' => 'sha256', 'size_bytes' => 'sizeBytes']],
            'mail_agents.json' => ['table' => 'mail_agents', 'columns' => ['email' => 'email', 'status' => 'status', 'last_seen_at' => 'lastSeenAt']],
            'tasks.json' => ['table' => 'tasks', 'columns' => ['parent_type' => 'parentType', 'parent_id' => 'parentId', 'title' => 'title', 'assignee_id' => 'assigneeId', 'group_id' => 'groupId', 'due_at' => 'dueAt', 'completed_at' => 'completedAt', 'completed_by_id' => 'completedById']],
            'approvals.json' => ['table' => 'approvals', 'columns' => ['parent_type' => 'parentType', 'parent_id' => 'parentId', 'title' => 'title', 'chain_name' => 'chainName', 'mode' => 'mode', 'requested_by_id' => 'requestedById', 'due_at' => 'dueAt']],
            'major_incident_updates.json' => ['table' => 'major_incident_updates', 'columns' => ['ticket_id' => 'ticketId', 'visibility' => 'visibility', 'channel' => 'channel', 'author_id' => 'authorId', 'next_update_due_at' => 'nextUpdateDueAt', 'created_at' => 'createdAt']],
        ];
    }
}
