CREATE TABLE IF NOT EXISTS app_settings (name TEXT PRIMARY KEY, payload JSONB NOT NULL);

CREATE TABLE IF NOT EXISTS tenants (id TEXT PRIMARY KEY, slug TEXT UNIQUE NOT NULL, name TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, updated_at TIMESTAMPTZ, payload JSONB NOT NULL);

CREATE TABLE IF NOT EXISTS users (id TEXT PRIMARY KEY, tenant_id TEXT, email TEXT UNIQUE NOT NULL, name TEXT, active BOOLEAN NOT NULL DEFAULT TRUE, updated_at TIMESTAMPTZ, seq BIGINT NOT NULL DEFAULT 0, payload JSONB NOT NULL);

CREATE INDEX IF NOT EXISTS idx_users_tenant ON users(tenant_id);

CREATE TABLE IF NOT EXISTS global_documents (scope TEXT NOT NULL, name TEXT NOT NULL, payload JSONB NOT NULL, PRIMARY KEY (scope, name));

CREATE TABLE IF NOT EXISTS tenant_documents (tenant_id TEXT NOT NULL, name TEXT NOT NULL, payload JSONB NOT NULL, updated_at TIMESTAMPTZ, PRIMARY KEY (tenant_id, name));

CREATE TABLE IF NOT EXISTS sequence_counters (kind TEXT NOT NULL, tenant_id TEXT NOT NULL, value BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (kind, tenant_id));

CREATE TABLE IF NOT EXISTS archive_records (tenant_id TEXT NOT NULL, year TEXT NOT NULL, type TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, reference TEXT, search_vector TSVECTOR, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, year, type, id)) PARTITION BY LIST (year);

CREATE INDEX IF NOT EXISTS idx_archive_lookup ON archive_records(tenant_id, type, year);

CREATE INDEX IF NOT EXISTS idx_archive_id_lookup ON archive_records(tenant_id, type, id);

CREATE INDEX IF NOT EXISTS idx_archive_reference ON archive_records(tenant_id, type, reference);

CREATE INDEX IF NOT EXISTS idx_archive_search_gin ON archive_records USING GIN (search_vector);

CREATE TABLE IF NOT EXISTS groups (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "code" TEXT, "name" TEXT, "active" BOOLEAN, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_groups_tenant_status ON groups(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_groups_tenant_updated ON groups(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_groups_tenant_id_lookup ON groups(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_groups_code ON groups(tenant_id, "code");

CREATE INDEX IF NOT EXISTS idx_groups_name ON groups(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_groups_active ON groups(tenant_id, "active");

CREATE TABLE IF NOT EXISTS access_grants (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "app_id" TEXT, "object_type" TEXT, "object_id" TEXT, "principal_type" TEXT, "principal_id" TEXT, "role" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_access_grants_tenant_status ON access_grants(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_access_grants_tenant_updated ON access_grants(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_access_grants_tenant_id_lookup ON access_grants(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_access_grants_app_id ON access_grants(tenant_id, "app_id");

CREATE INDEX IF NOT EXISTS idx_access_grants_object_type ON access_grants(tenant_id, "object_type");

CREATE INDEX IF NOT EXISTS idx_access_grants_object_id ON access_grants(tenant_id, "object_id");

CREATE INDEX IF NOT EXISTS idx_access_grants_principal_type ON access_grants(tenant_id, "principal_type");

CREATE INDEX IF NOT EXISTS idx_access_grants_principal_id ON access_grants(tenant_id, "principal_id");

CREATE INDEX IF NOT EXISTS idx_access_grants_role ON access_grants(tenant_id, "role");

CREATE TABLE IF NOT EXISTS assets (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "ci_number" TEXT, "type" TEXT, "name" TEXT, "lifecycle_status" TEXT, "owner_id" TEXT, "support_group_id" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_assets_tenant_status ON assets(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_assets_tenant_updated ON assets(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_assets_tenant_id_lookup ON assets(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_assets_ci_number ON assets(tenant_id, "ci_number");

CREATE INDEX IF NOT EXISTS idx_assets_type ON assets(tenant_id, "type");

CREATE INDEX IF NOT EXISTS idx_assets_name ON assets(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_assets_lifecycle_status ON assets(tenant_id, "lifecycle_status");

CREATE INDEX IF NOT EXISTS idx_assets_owner_id ON assets(tenant_id, "owner_id");

CREATE INDEX IF NOT EXISTS idx_assets_support_group_id ON assets(tenant_id, "support_group_id");

CREATE TABLE IF NOT EXISTS tickets (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "number" TEXT, "title" TEXT, "description" TEXT, "priority" TEXT, "category" TEXT, "group_id" TEXT, "assignee_id" TEXT, "reported_by_id" TEXT, "requester_name" TEXT, "requester_email" TEXT, "resolution_notes" TEXT, "major_incident" BOOLEAN, "created_at" TIMESTAMPTZ NOT NULL, "resolved_at" TIMESTAMPTZ, "closed_at" TIMESTAMPTZ, search_vector TSVECTOR, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id, created_at)) PARTITION BY RANGE (created_at);

CREATE INDEX IF NOT EXISTS idx_tickets_tenant_status ON tickets(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_tickets_tenant_updated ON tickets(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_tickets_tenant_id_lookup ON tickets(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_tickets_number ON tickets(tenant_id, "number");

CREATE INDEX IF NOT EXISTS idx_tickets_title ON tickets(tenant_id, "title");

CREATE INDEX IF NOT EXISTS idx_tickets_description ON tickets(tenant_id, "description");

CREATE INDEX IF NOT EXISTS idx_tickets_priority ON tickets(tenant_id, "priority");

CREATE INDEX IF NOT EXISTS idx_tickets_category ON tickets(tenant_id, "category");

CREATE INDEX IF NOT EXISTS idx_tickets_group_id ON tickets(tenant_id, "group_id");

CREATE INDEX IF NOT EXISTS idx_tickets_assignee_id ON tickets(tenant_id, "assignee_id");

CREATE INDEX IF NOT EXISTS idx_tickets_reported_by_id ON tickets(tenant_id, "reported_by_id");

CREATE INDEX IF NOT EXISTS idx_tickets_requester_name ON tickets(tenant_id, "requester_name");

CREATE INDEX IF NOT EXISTS idx_tickets_requester_email ON tickets(tenant_id, "requester_email");

CREATE INDEX IF NOT EXISTS idx_tickets_resolution_notes ON tickets(tenant_id, "resolution_notes");

CREATE INDEX IF NOT EXISTS idx_tickets_major_incident ON tickets(tenant_id, "major_incident");

CREATE INDEX IF NOT EXISTS idx_tickets_created_at ON tickets(tenant_id, "created_at");

CREATE INDEX IF NOT EXISTS idx_tickets_resolved_at ON tickets(tenant_id, "resolved_at");

CREATE INDEX IF NOT EXISTS idx_tickets_closed_at ON tickets(tenant_id, "closed_at");

CREATE INDEX IF NOT EXISTS idx_tickets_tenant_created ON tickets(tenant_id, created_at);

CREATE INDEX IF NOT EXISTS idx_tickets_search_gin ON tickets USING GIN (search_vector);

CREATE INDEX IF NOT EXISTS idx_tickets_tenant_group_status_created ON tickets(tenant_id, group_id, status, created_at);

CREATE INDEX IF NOT EXISTS idx_tickets_tenant_assignee_status ON tickets(tenant_id, assignee_id, status);

CREATE INDEX IF NOT EXISTS idx_tickets_tenant_status_created ON tickets(tenant_id, status, created_at);

CREATE INDEX IF NOT EXISTS idx_tickets_tenant_number ON tickets(tenant_id, number);

CREATE INDEX IF NOT EXISTS idx_tickets_tenant_requester_updated ON tickets(tenant_id, requester_email, updated_at);

CREATE TABLE IF NOT EXISTS changes (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "reference" TEXT, "title" TEXT, "type" TEXT, "risk" TEXT, "impact" TEXT, "category" TEXT, "created_by_id" TEXT, "created_at" TIMESTAMPTZ NOT NULL, "actual_end_at" TIMESTAMPTZ, search_vector TSVECTOR, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id, created_at)) PARTITION BY RANGE (created_at);

CREATE INDEX IF NOT EXISTS idx_changes_tenant_status ON changes(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_changes_tenant_updated ON changes(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_changes_tenant_id_lookup ON changes(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_changes_reference ON changes(tenant_id, "reference");

CREATE INDEX IF NOT EXISTS idx_changes_title ON changes(tenant_id, "title");

CREATE INDEX IF NOT EXISTS idx_changes_type ON changes(tenant_id, "type");

CREATE INDEX IF NOT EXISTS idx_changes_risk ON changes(tenant_id, "risk");

CREATE INDEX IF NOT EXISTS idx_changes_impact ON changes(tenant_id, "impact");

CREATE INDEX IF NOT EXISTS idx_changes_category ON changes(tenant_id, "category");

CREATE INDEX IF NOT EXISTS idx_changes_created_by_id ON changes(tenant_id, "created_by_id");

CREATE INDEX IF NOT EXISTS idx_changes_created_at ON changes(tenant_id, "created_at");

CREATE INDEX IF NOT EXISTS idx_changes_actual_end_at ON changes(tenant_id, "actual_end_at");

CREATE INDEX IF NOT EXISTS idx_changes_tenant_created ON changes(tenant_id, created_at);

CREATE INDEX IF NOT EXISTS idx_changes_search_gin ON changes USING GIN (search_vector);

CREATE INDEX IF NOT EXISTS idx_changes_tenant_status_created ON changes(tenant_id, status, created_at);

CREATE TABLE IF NOT EXISTS problems (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "reference" TEXT, "title" TEXT, "priority" TEXT, "category" TEXT, "owner_id" TEXT, "support_group_id" TEXT, "created_by_id" TEXT, "created_at" TIMESTAMPTZ NOT NULL, "closed_at" TIMESTAMPTZ, search_vector TSVECTOR, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id, created_at)) PARTITION BY RANGE (created_at);

CREATE INDEX IF NOT EXISTS idx_problems_tenant_status ON problems(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_problems_tenant_updated ON problems(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_problems_tenant_id_lookup ON problems(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_problems_reference ON problems(tenant_id, "reference");

CREATE INDEX IF NOT EXISTS idx_problems_title ON problems(tenant_id, "title");

CREATE INDEX IF NOT EXISTS idx_problems_priority ON problems(tenant_id, "priority");

CREATE INDEX IF NOT EXISTS idx_problems_category ON problems(tenant_id, "category");

CREATE INDEX IF NOT EXISTS idx_problems_owner_id ON problems(tenant_id, "owner_id");

CREATE INDEX IF NOT EXISTS idx_problems_support_group_id ON problems(tenant_id, "support_group_id");

CREATE INDEX IF NOT EXISTS idx_problems_created_by_id ON problems(tenant_id, "created_by_id");

CREATE INDEX IF NOT EXISTS idx_problems_created_at ON problems(tenant_id, "created_at");

CREATE INDEX IF NOT EXISTS idx_problems_closed_at ON problems(tenant_id, "closed_at");

CREATE INDEX IF NOT EXISTS idx_problems_tenant_created ON problems(tenant_id, created_at);

CREATE INDEX IF NOT EXISTS idx_problems_search_gin ON problems USING GIN (search_vector);

CREATE INDEX IF NOT EXISTS idx_problems_tenant_group_status_created ON problems(tenant_id, support_group_id, status, created_at);

CREATE INDEX IF NOT EXISTS idx_problems_tenant_status_created ON problems(tenant_id, status, created_at);

CREATE TABLE IF NOT EXISTS service_requests (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "reference" TEXT, "title" TEXT, "priority" TEXT, "catalog_item" TEXT, "requested_by_id" TEXT, "support_group_id" TEXT, "assignee_id" TEXT, "created_at" TIMESTAMPTZ NOT NULL, "fulfilled_at" TIMESTAMPTZ, search_vector TSVECTOR, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id, created_at)) PARTITION BY RANGE (created_at);

CREATE INDEX IF NOT EXISTS idx_service_requests_tenant_status ON service_requests(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_service_requests_tenant_updated ON service_requests(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_service_requests_tenant_id_lookup ON service_requests(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_service_requests_reference ON service_requests(tenant_id, "reference");

CREATE INDEX IF NOT EXISTS idx_service_requests_title ON service_requests(tenant_id, "title");

CREATE INDEX IF NOT EXISTS idx_service_requests_priority ON service_requests(tenant_id, "priority");

CREATE INDEX IF NOT EXISTS idx_service_requests_catalog_item ON service_requests(tenant_id, "catalog_item");

CREATE INDEX IF NOT EXISTS idx_service_requests_requested_by_id ON service_requests(tenant_id, "requested_by_id");

CREATE INDEX IF NOT EXISTS idx_service_requests_support_group_id ON service_requests(tenant_id, "support_group_id");

CREATE INDEX IF NOT EXISTS idx_service_requests_assignee_id ON service_requests(tenant_id, "assignee_id");

CREATE INDEX IF NOT EXISTS idx_service_requests_created_at ON service_requests(tenant_id, "created_at");

CREATE INDEX IF NOT EXISTS idx_service_requests_fulfilled_at ON service_requests(tenant_id, "fulfilled_at");

CREATE INDEX IF NOT EXISTS idx_service_requests_tenant_created ON service_requests(tenant_id, created_at);

CREATE INDEX IF NOT EXISTS idx_service_requests_search_gin ON service_requests USING GIN (search_vector);

CREATE INDEX IF NOT EXISTS idx_service_requests_tenant_group_status_created ON service_requests(tenant_id, support_group_id, status, created_at);

CREATE INDEX IF NOT EXISTS idx_service_requests_tenant_status_created ON service_requests(tenant_id, status, created_at);

CREATE TABLE IF NOT EXISTS service_catalog_items (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "code" TEXT, "name" TEXT, "category" TEXT, "visibility" TEXT, "active" BOOLEAN, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_service_catalog_items_tenant_status ON service_catalog_items(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_service_catalog_items_tenant_updated ON service_catalog_items(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_service_catalog_items_tenant_id_lookup ON service_catalog_items(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_service_catalog_items_code ON service_catalog_items(tenant_id, "code");

CREATE INDEX IF NOT EXISTS idx_service_catalog_items_name ON service_catalog_items(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_service_catalog_items_category ON service_catalog_items(tenant_id, "category");

CREATE INDEX IF NOT EXISTS idx_service_catalog_items_visibility ON service_catalog_items(tenant_id, "visibility");

CREATE INDEX IF NOT EXISTS idx_service_catalog_items_active ON service_catalog_items(tenant_id, "active");

CREATE TABLE IF NOT EXISTS knowledge_articles (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "reference" TEXT, "title" TEXT, "category" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_knowledge_articles_tenant_status ON knowledge_articles(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_knowledge_articles_tenant_updated ON knowledge_articles(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_knowledge_articles_tenant_id_lookup ON knowledge_articles(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_knowledge_articles_reference ON knowledge_articles(tenant_id, "reference");

CREATE INDEX IF NOT EXISTS idx_knowledge_articles_title ON knowledge_articles(tenant_id, "title");

CREATE INDEX IF NOT EXISTS idx_knowledge_articles_category ON knowledge_articles(tenant_id, "category");

CREATE TABLE IF NOT EXISTS attachments (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "entity_type" TEXT, "entity_id" TEXT, "filename" TEXT, "sha256" TEXT, "size_bytes" BIGINT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_attachments_tenant_status ON attachments(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_attachments_tenant_updated ON attachments(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_attachments_tenant_id_lookup ON attachments(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_attachments_entity_type ON attachments(tenant_id, "entity_type");

CREATE INDEX IF NOT EXISTS idx_attachments_entity_id ON attachments(tenant_id, "entity_id");

CREATE INDEX IF NOT EXISTS idx_attachments_filename ON attachments(tenant_id, "filename");

CREATE INDEX IF NOT EXISTS idx_attachments_sha256 ON attachments(tenant_id, "sha256");

CREATE INDEX IF NOT EXISTS idx_attachments_size_bytes ON attachments(tenant_id, "size_bytes");

CREATE TABLE IF NOT EXISTS routing_rules (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "name" TEXT, "order" BIGINT, "active" BOOLEAN, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_routing_rules_tenant_status ON routing_rules(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_routing_rules_tenant_updated ON routing_rules(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_routing_rules_tenant_id_lookup ON routing_rules(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_routing_rules_name ON routing_rules(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_routing_rules_order ON routing_rules(tenant_id, "order");

CREATE INDEX IF NOT EXISTS idx_routing_rules_active ON routing_rules(tenant_id, "active");

CREATE TABLE IF NOT EXISTS outbox_messages (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "queue_id" TEXT, "ticket_number" TEXT, "created_at" TIMESTAMPTZ, "lease_expires_at" TIMESTAMPTZ, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_outbox_messages_tenant_status ON outbox_messages(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_outbox_messages_tenant_updated ON outbox_messages(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_outbox_messages_tenant_id_lookup ON outbox_messages(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_outbox_messages_queue_id ON outbox_messages(tenant_id, "queue_id");

CREATE INDEX IF NOT EXISTS idx_outbox_messages_ticket_number ON outbox_messages(tenant_id, "ticket_number");

CREATE INDEX IF NOT EXISTS idx_outbox_messages_created_at ON outbox_messages(tenant_id, "created_at");

CREATE INDEX IF NOT EXISTS idx_outbox_messages_lease_expires_at ON outbox_messages(tenant_id, "lease_expires_at");

CREATE TABLE IF NOT EXISTS mail_queues (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "email" TEXT, "is_default" BOOLEAN, "outbound_enabled" BOOLEAN, "inbound_enabled" BOOLEAN, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_mail_queues_tenant_status ON mail_queues(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_mail_queues_tenant_updated ON mail_queues(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_mail_queues_tenant_id_lookup ON mail_queues(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_mail_queues_email ON mail_queues(tenant_id, "email");

CREATE INDEX IF NOT EXISTS idx_mail_queues_is_default ON mail_queues(tenant_id, "is_default");

CREATE INDEX IF NOT EXISTS idx_mail_queues_outbound_enabled ON mail_queues(tenant_id, "outbound_enabled");

CREATE INDEX IF NOT EXISTS idx_mail_queues_inbound_enabled ON mail_queues(tenant_id, "inbound_enabled");

CREATE TABLE IF NOT EXISTS tenant_directories (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "enabled" BOOLEAN, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_tenant_directories_tenant_status ON tenant_directories(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_tenant_directories_tenant_updated ON tenant_directories(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_tenant_directories_tenant_id_lookup ON tenant_directories(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_tenant_directories_enabled ON tenant_directories(tenant_id, "enabled");

CREATE TABLE IF NOT EXISTS categories (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "object_type" TEXT, "key" TEXT, "name" TEXT, "active" BOOLEAN, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_categories_tenant_status ON categories(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_categories_tenant_updated ON categories(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_categories_tenant_id_lookup ON categories(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_categories_object_type ON categories(tenant_id, "object_type");

CREATE INDEX IF NOT EXISTS idx_categories_key ON categories(tenant_id, "key");

CREATE INDEX IF NOT EXISTS idx_categories_name ON categories(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_categories_active ON categories(tenant_id, "active");

CREATE TABLE IF NOT EXISTS data_list_entries (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "list_key" TEXT, "key" TEXT, "label" TEXT, "active" BOOLEAN, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_data_list_entries_tenant_status ON data_list_entries(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_data_list_entries_tenant_updated ON data_list_entries(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_data_list_entries_tenant_id_lookup ON data_list_entries(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_data_list_entries_list_key ON data_list_entries(tenant_id, "list_key");

CREATE INDEX IF NOT EXISTS idx_data_list_entries_key ON data_list_entries(tenant_id, "key");

CREATE INDEX IF NOT EXISTS idx_data_list_entries_label ON data_list_entries(tenant_id, "label");

CREATE INDEX IF NOT EXISTS idx_data_list_entries_active ON data_list_entries(tenant_id, "active");

CREATE TABLE IF NOT EXISTS sla_levels (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "criticality" TEXT, "environment" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_sla_levels_tenant_status ON sla_levels(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_sla_levels_tenant_updated ON sla_levels(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_sla_levels_tenant_id_lookup ON sla_levels(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_sla_levels_criticality ON sla_levels(tenant_id, "criticality");

CREATE INDEX IF NOT EXISTS idx_sla_levels_environment ON sla_levels(tenant_id, "environment");

CREATE TABLE IF NOT EXISTS change_templates (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "name" TEXT, "active" BOOLEAN, "version" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_change_templates_tenant_status ON change_templates(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_change_templates_tenant_updated ON change_templates(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_change_templates_tenant_id_lookup ON change_templates(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_change_templates_name ON change_templates(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_change_templates_active ON change_templates(tenant_id, "active");

CREATE INDEX IF NOT EXISTS idx_change_templates_version ON change_templates(tenant_id, "version");

CREATE TABLE IF NOT EXISTS change_calendar_windows (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "name" TEXT, "type" TEXT, "start_at" TIMESTAMPTZ, "end_at" TIMESTAMPTZ, "active" BOOLEAN, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_change_calendar_windows_tenant_status ON change_calendar_windows(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_change_calendar_windows_tenant_updated ON change_calendar_windows(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_change_calendar_windows_tenant_id_lookup ON change_calendar_windows(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_change_calendar_windows_name ON change_calendar_windows(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_change_calendar_windows_type ON change_calendar_windows(tenant_id, "type");

CREATE INDEX IF NOT EXISTS idx_change_calendar_windows_start_at ON change_calendar_windows(tenant_id, "start_at");

CREATE INDEX IF NOT EXISTS idx_change_calendar_windows_end_at ON change_calendar_windows(tenant_id, "end_at");

CREATE INDEX IF NOT EXISTS idx_change_calendar_windows_active ON change_calendar_windows(tenant_id, "active");

CREATE TABLE IF NOT EXISTS releases (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "reference" TEXT, "name" TEXT, "version" TEXT, "owner_id" TEXT, "support_group_id" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_releases_tenant_status ON releases(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_releases_tenant_updated ON releases(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_releases_tenant_id_lookup ON releases(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_releases_reference ON releases(tenant_id, "reference");

CREATE INDEX IF NOT EXISTS idx_releases_name ON releases(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_releases_version ON releases(tenant_id, "version");

CREATE INDEX IF NOT EXISTS idx_releases_owner_id ON releases(tenant_id, "owner_id");

CREATE INDEX IF NOT EXISTS idx_releases_support_group_id ON releases(tenant_id, "support_group_id");

CREATE TABLE IF NOT EXISTS sla_calendars (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "name" TEXT, "timezone" TEXT, "is_default" BOOLEAN, "active" BOOLEAN, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_sla_calendars_tenant_status ON sla_calendars(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_sla_calendars_tenant_updated ON sla_calendars(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_sla_calendars_tenant_id_lookup ON sla_calendars(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_sla_calendars_name ON sla_calendars(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_sla_calendars_timezone ON sla_calendars(tenant_id, "timezone");

CREATE INDEX IF NOT EXISTS idx_sla_calendars_is_default ON sla_calendars(tenant_id, "is_default");

CREATE INDEX IF NOT EXISTS idx_sla_calendars_active ON sla_calendars(tenant_id, "active");

CREATE TABLE IF NOT EXISTS sla_policies (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "near_breach_percent" BIGINT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_sla_policies_tenant_status ON sla_policies(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_sla_policies_tenant_updated ON sla_policies(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_sla_policies_tenant_id_lookup ON sla_policies(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_sla_policies_near_breach_percent ON sla_policies(tenant_id, "near_breach_percent");

CREATE TABLE IF NOT EXISTS sla_alerts (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "entity_type" TEXT, "entity_id" TEXT, "reference" TEXT, "clock" TEXT, "threshold" TEXT, "triggered_at" TIMESTAMPTZ, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_sla_alerts_tenant_status ON sla_alerts(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_sla_alerts_tenant_updated ON sla_alerts(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_sla_alerts_tenant_id_lookup ON sla_alerts(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_sla_alerts_entity_type ON sla_alerts(tenant_id, "entity_type");

CREATE INDEX IF NOT EXISTS idx_sla_alerts_entity_id ON sla_alerts(tenant_id, "entity_id");

CREATE INDEX IF NOT EXISTS idx_sla_alerts_reference ON sla_alerts(tenant_id, "reference");

CREATE INDEX IF NOT EXISTS idx_sla_alerts_clock ON sla_alerts(tenant_id, "clock");

CREATE INDEX IF NOT EXISTS idx_sla_alerts_threshold ON sla_alerts(tenant_id, "threshold");

CREATE INDEX IF NOT EXISTS idx_sla_alerts_triggered_at ON sla_alerts(tenant_id, "triggered_at");

CREATE TABLE IF NOT EXISTS feedback (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "ticket_id" TEXT, "score" BIGINT, "created_at" TIMESTAMPTZ, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_feedback_tenant_status ON feedback(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_feedback_tenant_updated ON feedback(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_feedback_tenant_id_lookup ON feedback(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_feedback_ticket_id ON feedback(tenant_id, "ticket_id");

CREATE INDEX IF NOT EXISTS idx_feedback_score ON feedback(tenant_id, "score");

CREATE INDEX IF NOT EXISTS idx_feedback_created_at ON feedback(tenant_id, "created_at");

CREATE TABLE IF NOT EXISTS pirs (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "ticket_id" TEXT, "title" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_pirs_tenant_status ON pirs(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_pirs_tenant_updated ON pirs(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_pirs_tenant_id_lookup ON pirs(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_pirs_ticket_id ON pirs(tenant_id, "ticket_id");

CREATE INDEX IF NOT EXISTS idx_pirs_title ON pirs(tenant_id, "title");

CREATE TABLE IF NOT EXISTS improvement_actions (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "priority" TEXT, "owner_id" TEXT, "source_type" TEXT, "source_id" TEXT, "due_date" TIMESTAMPTZ, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_improvement_actions_tenant_status ON improvement_actions(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_improvement_actions_tenant_updated ON improvement_actions(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_improvement_actions_tenant_id_lookup ON improvement_actions(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_improvement_actions_priority ON improvement_actions(tenant_id, "priority");

CREATE INDEX IF NOT EXISTS idx_improvement_actions_owner_id ON improvement_actions(tenant_id, "owner_id");

CREATE INDEX IF NOT EXISTS idx_improvement_actions_source_type ON improvement_actions(tenant_id, "source_type");

CREATE INDEX IF NOT EXISTS idx_improvement_actions_source_id ON improvement_actions(tenant_id, "source_id");

CREATE INDEX IF NOT EXISTS idx_improvement_actions_due_date ON improvement_actions(tenant_id, "due_date");

CREATE TABLE IF NOT EXISTS customer_organisations (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "code" TEXT, "name" TEXT, "active" BOOLEAN, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_customer_organisations_tenant_status ON customer_organisations(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_customer_organisations_tenant_updated ON customer_organisations(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_customer_organisations_tenant_id_lookup ON customer_organisations(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_customer_organisations_code ON customer_organisations(tenant_id, "code");

CREATE INDEX IF NOT EXISTS idx_customer_organisations_name ON customer_organisations(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_customer_organisations_active ON customer_organisations(tenant_id, "active");

CREATE TABLE IF NOT EXISTS customer_contacts (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "name" TEXT, "email" TEXT, "organisation_id" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_customer_contacts_tenant_status ON customer_contacts(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_customer_contacts_tenant_updated ON customer_contacts(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_customer_contacts_tenant_id_lookup ON customer_contacts(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_customer_contacts_name ON customer_contacts(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_customer_contacts_email ON customer_contacts(tenant_id, "email");

CREATE INDEX IF NOT EXISTS idx_customer_contacts_organisation_id ON customer_contacts(tenant_id, "organisation_id");

CREATE TABLE IF NOT EXISTS customer_sites (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "code" TEXT, "name" TEXT, "organisation_id" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_customer_sites_tenant_status ON customer_sites(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_customer_sites_tenant_updated ON customer_sites(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_customer_sites_tenant_id_lookup ON customer_sites(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_customer_sites_code ON customer_sites(tenant_id, "code");

CREATE INDEX IF NOT EXISTS idx_customer_sites_name ON customer_sites(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_customer_sites_organisation_id ON customer_sites(tenant_id, "organisation_id");

CREATE TABLE IF NOT EXISTS contracts (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "reference" TEXT, "name" TEXT, "organisation_id" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_contracts_tenant_status ON contracts(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_contracts_tenant_updated ON contracts(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_contracts_tenant_id_lookup ON contracts(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_contracts_reference ON contracts(tenant_id, "reference");

CREATE INDEX IF NOT EXISTS idx_contracts_name ON contracts(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_contracts_organisation_id ON contracts(tenant_id, "organisation_id");

CREATE TABLE IF NOT EXISTS vulnerabilities (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "cve_id" TEXT, "severity" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_vulnerabilities_tenant_status ON vulnerabilities(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_vulnerabilities_tenant_updated ON vulnerabilities(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_vulnerabilities_tenant_id_lookup ON vulnerabilities(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_vulnerabilities_cve_id ON vulnerabilities(tenant_id, "cve_id");

CREATE INDEX IF NOT EXISTS idx_vulnerabilities_severity ON vulnerabilities(tenant_id, "severity");

CREATE TABLE IF NOT EXISTS views (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "name" TEXT, "entity" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_views_tenant_status ON views(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_views_tenant_updated ON views(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_views_tenant_id_lookup ON views(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_views_name ON views(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_views_entity ON views(tenant_id, "entity");

CREATE TABLE IF NOT EXISTS projects (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "key" TEXT, "name" TEXT, "type" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_projects_tenant_status ON projects(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_projects_tenant_updated ON projects(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_projects_tenant_id_lookup ON projects(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_projects_key ON projects(tenant_id, "key");

CREATE INDEX IF NOT EXISTS idx_projects_name ON projects(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_projects_type ON projects(tenant_id, "type");

CREATE TABLE IF NOT EXISTS work_items (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "reference" TEXT, "project_id" TEXT, "type" TEXT, "priority" TEXT, "assignee_id" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_work_items_tenant_status ON work_items(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_work_items_tenant_updated ON work_items(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_work_items_tenant_id_lookup ON work_items(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_work_items_reference ON work_items(tenant_id, "reference");

CREATE INDEX IF NOT EXISTS idx_work_items_project_id ON work_items(tenant_id, "project_id");

CREATE INDEX IF NOT EXISTS idx_work_items_type ON work_items(tenant_id, "type");

CREATE INDEX IF NOT EXISTS idx_work_items_priority ON work_items(tenant_id, "priority");

CREATE INDEX IF NOT EXISTS idx_work_items_assignee_id ON work_items(tenant_id, "assignee_id");

CREATE TABLE IF NOT EXISTS sprints (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "project_id" TEXT, "name" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_sprints_tenant_status ON sprints(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_sprints_tenant_updated ON sprints(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_sprints_tenant_id_lookup ON sprints(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_sprints_project_id ON sprints(tenant_id, "project_id");

CREATE INDEX IF NOT EXISTS idx_sprints_name ON sprints(tenant_id, "name");

CREATE TABLE IF NOT EXISTS standups (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "project_id" TEXT, "user_id" TEXT, "date" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_standups_tenant_status ON standups(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_standups_tenant_updated ON standups(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_standups_tenant_id_lookup ON standups(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_standups_project_id ON standups(tenant_id, "project_id");

CREATE INDEX IF NOT EXISTS idx_standups_user_id ON standups(tenant_id, "user_id");

CREATE INDEX IF NOT EXISTS idx_standups_date ON standups(tenant_id, "date");

CREATE TABLE IF NOT EXISTS standup_sessions (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "project_id" TEXT, "date" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_standup_sessions_tenant_status ON standup_sessions(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_standup_sessions_tenant_updated ON standup_sessions(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_standup_sessions_tenant_id_lookup ON standup_sessions(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_standup_sessions_project_id ON standup_sessions(tenant_id, "project_id");

CREATE INDEX IF NOT EXISTS idx_standup_sessions_date ON standup_sessions(tenant_id, "date");

CREATE TABLE IF NOT EXISTS ceremony_sessions (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "project_id" TEXT, "ceremony_id" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_ceremony_sessions_tenant_status ON ceremony_sessions(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_ceremony_sessions_tenant_updated ON ceremony_sessions(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_ceremony_sessions_tenant_id_lookup ON ceremony_sessions(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_ceremony_sessions_project_id ON ceremony_sessions(tenant_id, "project_id");

CREATE INDEX IF NOT EXISTS idx_ceremony_sessions_ceremony_id ON ceremony_sessions(tenant_id, "ceremony_id");

CREATE TABLE IF NOT EXISTS drawer_drawers (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "key" TEXT, "name" TEXT, "visibility" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_drawer_drawers_tenant_status ON drawer_drawers(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_drawer_drawers_tenant_updated ON drawer_drawers(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_drawer_drawers_tenant_id_lookup ON drawer_drawers(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_drawer_drawers_key ON drawer_drawers(tenant_id, "key");

CREATE INDEX IF NOT EXISTS idx_drawer_drawers_name ON drawer_drawers(tenant_id, "name");

CREATE INDEX IF NOT EXISTS idx_drawer_drawers_visibility ON drawer_drawers(tenant_id, "visibility");

CREATE TABLE IF NOT EXISTS drawer_nodes (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "drawer_id" TEXT, "parent_id" TEXT, "type" TEXT, "title" TEXT, "restricted" BOOLEAN, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_drawer_nodes_tenant_status ON drawer_nodes(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_drawer_nodes_tenant_updated ON drawer_nodes(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_drawer_nodes_tenant_id_lookup ON drawer_nodes(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_drawer_nodes_drawer_id ON drawer_nodes(tenant_id, "drawer_id");

CREATE INDEX IF NOT EXISTS idx_drawer_nodes_parent_id ON drawer_nodes(tenant_id, "parent_id");

CREATE INDEX IF NOT EXISTS idx_drawer_nodes_type ON drawer_nodes(tenant_id, "type");

CREATE INDEX IF NOT EXISTS idx_drawer_nodes_title ON drawer_nodes(tenant_id, "title");

CREATE INDEX IF NOT EXISTS idx_drawer_nodes_restricted ON drawer_nodes(tenant_id, "restricted");

CREATE TABLE IF NOT EXISTS drawer_revisions (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "drawer_id" TEXT, "node_id" TEXT, "revision_number" BIGINT, "hash" TEXT, "created_at" TIMESTAMPTZ, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_drawer_revisions_tenant_status ON drawer_revisions(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_drawer_revisions_tenant_updated ON drawer_revisions(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_drawer_revisions_tenant_id_lookup ON drawer_revisions(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_drawer_revisions_drawer_id ON drawer_revisions(tenant_id, "drawer_id");

CREATE INDEX IF NOT EXISTS idx_drawer_revisions_node_id ON drawer_revisions(tenant_id, "node_id");

CREATE INDEX IF NOT EXISTS idx_drawer_revisions_revision_number ON drawer_revisions(tenant_id, "revision_number");

CREATE INDEX IF NOT EXISTS idx_drawer_revisions_hash ON drawer_revisions(tenant_id, "hash");

CREATE INDEX IF NOT EXISTS idx_drawer_revisions_created_at ON drawer_revisions(tenant_id, "created_at");

CREATE TABLE IF NOT EXISTS drawer_files (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "drawer_id" TEXT, "node_id" TEXT, "filename" TEXT, "mime" TEXT, "sha256" TEXT, "size_bytes" BIGINT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_drawer_files_tenant_status ON drawer_files(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_drawer_files_tenant_updated ON drawer_files(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_drawer_files_tenant_id_lookup ON drawer_files(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_drawer_files_drawer_id ON drawer_files(tenant_id, "drawer_id");

CREATE INDEX IF NOT EXISTS idx_drawer_files_node_id ON drawer_files(tenant_id, "node_id");

CREATE INDEX IF NOT EXISTS idx_drawer_files_filename ON drawer_files(tenant_id, "filename");

CREATE INDEX IF NOT EXISTS idx_drawer_files_mime ON drawer_files(tenant_id, "mime");

CREATE INDEX IF NOT EXISTS idx_drawer_files_sha256 ON drawer_files(tenant_id, "sha256");

CREATE INDEX IF NOT EXISTS idx_drawer_files_size_bytes ON drawer_files(tenant_id, "size_bytes");

CREATE TABLE IF NOT EXISTS mail_agents (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "email" TEXT, "last_seen_at" TIMESTAMPTZ, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_mail_agents_tenant_status ON mail_agents(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_mail_agents_tenant_updated ON mail_agents(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_mail_agents_tenant_id_lookup ON mail_agents(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_mail_agents_email ON mail_agents(tenant_id, "email");

CREATE INDEX IF NOT EXISTS idx_mail_agents_last_seen_at ON mail_agents(tenant_id, "last_seen_at");

CREATE TABLE IF NOT EXISTS tasks (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "parent_type" TEXT, "parent_id" TEXT, "title" TEXT, "assignee_id" TEXT, "group_id" TEXT, "due_at" TIMESTAMPTZ, "completed_at" TIMESTAMPTZ, "completed_by_id" TEXT, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_tasks_tenant_status ON tasks(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_tasks_tenant_updated ON tasks(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_tasks_tenant_id_lookup ON tasks(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_tasks_parent_type ON tasks(tenant_id, "parent_type");

CREATE INDEX IF NOT EXISTS idx_tasks_parent_id ON tasks(tenant_id, "parent_id");

CREATE INDEX IF NOT EXISTS idx_tasks_title ON tasks(tenant_id, "title");

CREATE INDEX IF NOT EXISTS idx_tasks_assignee_id ON tasks(tenant_id, "assignee_id");

CREATE INDEX IF NOT EXISTS idx_tasks_group_id ON tasks(tenant_id, "group_id");

CREATE INDEX IF NOT EXISTS idx_tasks_due_at ON tasks(tenant_id, "due_at");

CREATE INDEX IF NOT EXISTS idx_tasks_completed_at ON tasks(tenant_id, "completed_at");

CREATE INDEX IF NOT EXISTS idx_tasks_completed_by_id ON tasks(tenant_id, "completed_by_id");

CREATE TABLE IF NOT EXISTS approvals (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "parent_type" TEXT, "parent_id" TEXT, "title" TEXT, "chain_name" TEXT, "mode" TEXT, "requested_by_id" TEXT, "due_at" TIMESTAMPTZ, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_approvals_tenant_status ON approvals(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_approvals_tenant_updated ON approvals(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_approvals_tenant_id_lookup ON approvals(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_approvals_parent_type ON approvals(tenant_id, "parent_type");

CREATE INDEX IF NOT EXISTS idx_approvals_parent_id ON approvals(tenant_id, "parent_id");

CREATE INDEX IF NOT EXISTS idx_approvals_title ON approvals(tenant_id, "title");

CREATE INDEX IF NOT EXISTS idx_approvals_chain_name ON approvals(tenant_id, "chain_name");

CREATE INDEX IF NOT EXISTS idx_approvals_mode ON approvals(tenant_id, "mode");

CREATE INDEX IF NOT EXISTS idx_approvals_requested_by_id ON approvals(tenant_id, "requested_by_id");

CREATE INDEX IF NOT EXISTS idx_approvals_due_at ON approvals(tenant_id, "due_at");

CREATE TABLE IF NOT EXISTS major_incident_updates (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "ticket_id" TEXT, "visibility" TEXT, "channel" TEXT, "author_id" TEXT, "next_update_due_at" TIMESTAMPTZ, "created_at" TIMESTAMPTZ, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id));

CREATE INDEX IF NOT EXISTS idx_major_incident_updates_tenant_status ON major_incident_updates(tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_major_incident_updates_tenant_updated ON major_incident_updates(tenant_id, updated_at);

CREATE INDEX IF NOT EXISTS idx_major_incident_updates_tenant_id_lookup ON major_incident_updates(tenant_id, id);

CREATE INDEX IF NOT EXISTS idx_major_incident_updates_ticket_id ON major_incident_updates(tenant_id, "ticket_id");

CREATE INDEX IF NOT EXISTS idx_major_incident_updates_visibility ON major_incident_updates(tenant_id, "visibility");

CREATE INDEX IF NOT EXISTS idx_major_incident_updates_channel ON major_incident_updates(tenant_id, "channel");

CREATE INDEX IF NOT EXISTS idx_major_incident_updates_author_id ON major_incident_updates(tenant_id, "author_id");

CREATE INDEX IF NOT EXISTS idx_major_incident_updates_next_update_due_at ON major_incident_updates(tenant_id, "next_update_due_at");

CREATE INDEX IF NOT EXISTS idx_major_incident_updates_created_at ON major_incident_updates(tenant_id, "created_at");

CREATE TABLE IF NOT EXISTS jobs (id TEXT PRIMARY KEY, tenant_id TEXT, type TEXT NOT NULL, status TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 5, available_at TEXT NOT NULL, leased_by TEXT, leased_until TEXT, idempotency_key TEXT, last_error TEXT, payload TEXT NOT NULL, result TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, finished_at TEXT);

CREATE UNIQUE INDEX IF NOT EXISTS idx_jobs_idempotency ON jobs ((COALESCE(tenant_id, '')), idempotency_key) WHERE idempotency_key IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_jobs_claim ON jobs (status, available_at, leased_until);

CREATE INDEX IF NOT EXISTS idx_jobs_tenant_status ON jobs (tenant_id, status);

CREATE INDEX IF NOT EXISTS idx_jobs_type_status ON jobs (type, status);

CREATE TABLE IF NOT EXISTS knowledge_feedback (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "article_id" TEXT, "source" TEXT, "helpful" TEXT, "submitted_by_id" TEXT, "created_at" TIMESTAMPTZ, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id))
CREATE INDEX IF NOT EXISTS idx_knowledge_feedback_tenant_status ON knowledge_feedback(tenant_id, status)
CREATE INDEX IF NOT EXISTS idx_knowledge_feedback_tenant_updated ON knowledge_feedback(tenant_id, updated_at)
CREATE INDEX IF NOT EXISTS idx_knowledge_feedback_tenant_id_lookup ON knowledge_feedback(tenant_id, id)
CREATE INDEX IF NOT EXISTS idx_knowledge_feedback_article_id ON knowledge_feedback(tenant_id, "article_id")
CREATE INDEX IF NOT EXISTS idx_knowledge_feedback_source ON knowledge_feedback(tenant_id, "source")
CREATE INDEX IF NOT EXISTS idx_knowledge_feedback_helpful ON knowledge_feedback(tenant_id, "helpful")
CREATE INDEX IF NOT EXISTS idx_knowledge_feedback_submitted_by_id ON knowledge_feedback(tenant_id, "submitted_by_id")
CREATE INDEX IF NOT EXISTS idx_knowledge_feedback_created_at ON knowledge_feedback(tenant_id, "created_at")
CREATE TABLE IF NOT EXISTS knowledge_versions (tenant_id TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, archived BOOLEAN NOT NULL DEFAULT FALSE, status TEXT, updated_at TIMESTAMPTZ, "article_id" TEXT, "version" TEXT, "source" TEXT, "created_by_id" TEXT, "created_at" TIMESTAMPTZ, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, id))
CREATE INDEX IF NOT EXISTS idx_knowledge_versions_tenant_status ON knowledge_versions(tenant_id, status)
CREATE INDEX IF NOT EXISTS idx_knowledge_versions_tenant_updated ON knowledge_versions(tenant_id, updated_at)
CREATE INDEX IF NOT EXISTS idx_knowledge_versions_tenant_id_lookup ON knowledge_versions(tenant_id, id)
CREATE INDEX IF NOT EXISTS idx_knowledge_versions_article_id ON knowledge_versions(tenant_id, "article_id")
CREATE INDEX IF NOT EXISTS idx_knowledge_versions_version ON knowledge_versions(tenant_id, "version")
CREATE INDEX IF NOT EXISTS idx_knowledge_versions_source ON knowledge_versions(tenant_id, "source")
CREATE INDEX IF NOT EXISTS idx_knowledge_versions_created_by_id ON knowledge_versions(tenant_id, "created_by_id")
CREATE INDEX IF NOT EXISTS idx_knowledge_versions_created_at ON knowledge_versions(tenant_id, "created_at")
