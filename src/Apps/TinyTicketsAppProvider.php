<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Contracts\AppMetaContributorInterface;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Services\Context\TinyTicketsContextProvider;
use TinyTickets\Archive\TinyTicketsCustomerArchiveProvider;
use TinyTickets\Archive\TinyTicketsRecordsArchiveProvider;
use TinyTickets\Data\Json\JsonAssetRepository;
use TinyTickets\Data\Json\JsonChangeCalendarWindowRepository;
use TinyTickets\Data\Json\JsonChangeRepository;
use TinyTickets\Data\Json\JsonChangeTemplateRepository;
use TinyTickets\Data\Json\JsonContractRepository;
use TinyTickets\Data\Json\JsonCustomerContactRepository;
use TinyTickets\Data\Json\JsonCustomerOrganisationRepository;
use TinyTickets\Data\Json\JsonCustomerSiteRepository;
use TinyTickets\Data\Json\JsonFeedbackRepository;
use TinyTickets\Data\Json\JsonImprovementActionRepository;
use TinyTickets\Data\Json\JsonKnowledgeFeedbackRepository;
use TinyTickets\Data\Json\JsonKnowledgeRepository;
use TinyTickets\Data\Json\JsonKnowledgeVersionRepository;
use TinyTickets\Data\Json\JsonMajorIncidentUpdateRepository;
use TinyTickets\Data\Json\JsonPirRepository;
use TinyTickets\Data\Json\JsonProblemRepository;
use TinyTickets\Data\Json\JsonReleaseRepository;
use TinyTickets\Data\Json\JsonRoutingRuleRepository;
use TinyTickets\Data\Json\JsonServiceCatalogRepository;
use TinyTickets\Data\Json\JsonServiceRequestRepository;
use TinyTickets\Data\Json\JsonSlaAlertRepository;
use TinyTickets\Data\Json\JsonSlaCalendarRepository;
use TinyTickets\Data\Json\JsonSlaLevelRepository;
use TinyTickets\Data\Json\JsonSlaPolicyRepository;
use TinyTickets\Data\Json\JsonTicketRepository;
use TinyTickets\Data\Json\JsonViewRepository;
use TinyTickets\Data\Json\JsonVulnerabilityRepository;
use TinyTickets\Dto\ServiceCatalogItemDTO;
use TinyTickets\Dto\TicketFilterDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Privacy\TinyTicketsPrivacyProvider;
use TinyTickets\Routing\RoutingEngine;
use TinyTickets\Services\ApprovalService;
use TinyTickets\Services\AssetPolicies;
use TinyTickets\Services\AssetService;
use TinyTickets\Services\AttachmentService;
use TinyTickets\Services\CategoryService;
use TinyTickets\Services\ChangeCalendarWindowService;
use TinyTickets\Services\ChangeService;
use TinyTickets\Services\ChangeTemplateService;
use TinyTickets\Services\CustomerPolicies;
use TinyTickets\Services\CustomerService;
use TinyTickets\Services\FeedbackService;
use TinyTickets\Services\ImprovementActionService;
use TinyTickets\Services\KnowledgeService;
use TinyTickets\Services\LocalKnowledgeSearchProvider;
use TinyTickets\Services\MajorIncidentService;
use TinyTickets\Services\PirService;
use TinyTickets\Services\ProblemService;
use TinyTickets\Services\ReleaseService;
use TinyTickets\Services\ReportingReadModelService;
use TinyTickets\Services\ReportingQueryService;
use TinyTickets\Services\ReportingService;
use TinyTickets\Services\RoutingRuleService;
use TinyTickets\Services\ServiceCatalogService;
use TinyTickets\Services\ServiceProfileService;
use TinyTickets\Services\ServiceRequestService;
use TinyTickets\Services\SlaAlertService;
use TinyTickets\Services\SlaCalendarService;
use TinyTickets\Services\SlaLevelService;
use TinyTickets\Services\SlaPolicyService;
use TinyTickets\Services\SlaService;
use TinyTickets\Services\TaskService;
use TinyTickets\Services\TicketService;
use TinyTickets\Services\TinyTicketsCustomerApi;
use TinyTickets\Services\TinyTicketsPortalApi;
use TinyTickets\Services\UserNotificationService;
use TinyTickets\Services\ViewService;
use TinyTickets\Services\VulnerabilityService;
use TinyTickets\Services\WorkflowParentService;
use TinyTickets\Transformers\AssetInputTransformer;
use TinyTickets\Transformers\AssetTransformer;
use TinyTickets\Transformers\ChangeInputTransformer;
use TinyTickets\Transformers\ChangeTransformer;
use TinyTickets\Transformers\GroupTransformer;
use TinyTickets\Transformers\TicketInputTransformer;
use TinyTickets\Transformers\TicketTransformer;

/** Tiny Tickets ITSM app runtime ownership. */
final class TinyTicketsAppProvider extends AbstractAppRuntimeProvider implements \TinyTickets\Contracts\AppModelContributorInterface, AppMetaContributorInterface, DataAdminContributorInterface, AuthorizationPolicyContributorInterface
{
    private ?App $app = null;
    private ?TinyTicketsContextProvider $contextProvider = null;
    private ?TinyTicketsServiceDeskDispatcher $serviceDeskDispatcher = null;
    private ?TinyTicketsItsmDispatcher $itsmDispatcher = null;
    public function appId(): string
    {
        return 'tiny_tickets';
    }

    public function documents(): array
    {
        return [
            'assets.json' => $this->doc('assets.json', ['table' => 'assets', 'columns' => ['ci_number' => 'ciNumber', 'type' => 'type', 'name' => 'name', 'lifecycle_status' => 'lifecycleStatus', 'owner_id' => 'ownerId', 'support_group_id' => 'supportGroupId']]),
            'tickets.json' => $this->doc('tickets.json', ['table' => 'tickets', 'highVolume' => true, 'archiveType' => 'tickets', 'columns' => ['number' => 'number', 'title' => 'title', 'description' => 'description', 'priority' => 'priority', 'category' => 'category', 'group_id' => 'groupId', 'assignee_id' => 'assigneeId', 'reported_by_id' => 'reportedById', 'requester_name' => ['requester', 'name'], 'requester_email' => ['requester', 'email'], 'resolution_notes' => 'resolutionNotes', 'major_incident' => 'majorIncident', 'created_at' => 'createdAt', 'resolved_at' => 'resolvedAt', 'closed_at' => 'closedAt']]),
            'changes.json' => $this->doc('changes.json', ['table' => 'changes', 'highVolume' => true, 'archiveType' => 'changes', 'columns' => ['reference' => 'reference', 'title' => 'title', 'type' => 'type', 'risk' => 'risk', 'impact' => 'impact', 'category' => 'category', 'created_by_id' => 'createdById', 'created_at' => 'createdAt', 'actual_end_at' => 'actualEndAt']]),
            'problems.json' => $this->doc('problems.json', ['table' => 'problems', 'highVolume' => true, 'archiveType' => 'problems', 'columns' => ['reference' => 'reference', 'title' => 'title', 'priority' => 'priority', 'category' => 'category', 'owner_id' => 'ownerId', 'support_group_id' => 'supportGroupId', 'created_by_id' => 'createdById', 'created_at' => 'createdAt', 'closed_at' => 'closedAt']]),
            'service_requests.json' => $this->doc('service_requests.json', ['table' => 'service_requests', 'highVolume' => true, 'archiveType' => 'service_requests', 'columns' => ['reference' => 'reference', 'title' => 'title', 'priority' => 'priority', 'catalog_item' => 'catalogItem', 'requested_by_id' => 'requestedById', 'support_group_id' => 'supportGroupId', 'assignee_id' => 'assigneeId', 'created_at' => 'createdAt', 'fulfilled_at' => 'fulfilledAt']]),
            'service_catalog_items.json' => $this->doc('service_catalog_items.json', ['table' => 'service_catalog_items', 'columns' => ['code' => 'code', 'name' => 'name', 'category' => 'category', 'visibility' => 'visibility', 'active' => 'active']]),
            'knowledge.json' => $this->doc('knowledge.json', ['table' => 'knowledge_articles', 'columns' => ['reference' => 'reference', 'title' => 'title', 'category' => 'category']]),
            'knowledge_feedback.json' => $this->doc('knowledge_feedback.json', ['table' => 'knowledge_feedback', 'columns' => ['article_id' => 'articleId', 'source' => 'source', 'helpful' => 'helpful', 'submitted_by_id' => 'submittedById', 'created_at' => 'createdAt']]),
            'knowledge_versions.json' => $this->doc('knowledge_versions.json', ['table' => 'knowledge_versions', 'columns' => ['article_id' => 'articleId', 'version' => 'version', 'status' => 'status', 'source' => 'source', 'created_by_id' => 'createdById', 'created_at' => 'createdAt']]),
            'releases.json' => $this->doc('releases.json', ['table' => 'releases', 'columns' => ['reference' => 'reference', 'name' => 'name', 'version' => 'version', 'owner_id' => 'ownerId', 'support_group_id' => 'supportGroupId']]),
            'sla_levels.json' => $this->doc('sla_levels.json', ['table' => 'sla_levels', 'columns' => ['criticality' => 'criticality', 'environment' => 'environment']]),
            'sla_calendars.json' => $this->doc('sla_calendars.json', ['table' => 'sla_calendars', 'columns' => ['name' => 'name', 'timezone' => 'timezone', 'is_default' => 'isDefault', 'active' => 'active']]),
            'sla_policies.json' => $this->doc('sla_policies.json', ['table' => 'sla_policies', 'columns' => ['near_breach_percent' => 'nearBreachPercent']]),
            'sla_alerts.json' => $this->doc('sla_alerts.json', ['table' => 'sla_alerts', 'columns' => ['entity_type' => 'entityType', 'entity_id' => 'entityId', 'reference' => 'reference', 'clock' => 'clock', 'threshold' => 'threshold', 'triggered_at' => 'triggeredAt']]),
            'change_templates.json' => $this->doc('change_templates.json', ['table' => 'change_templates', 'columns' => ['name' => 'name', 'active' => 'active', 'version' => 'version']]),
            'change_calendar_windows.json' => $this->doc('change_calendar_windows.json', ['table' => 'change_calendar_windows', 'columns' => ['name' => 'name', 'type' => 'type', 'start_at' => 'start', 'end_at' => 'end', 'active' => 'active']]),
            'feedback.json' => $this->doc('feedback.json', ['table' => 'feedback', 'columns' => ['ticket_id' => 'ticketId', 'score' => 'score', 'created_at' => 'createdAt']]),
            'pirs.json' => $this->doc('pirs.json', ['table' => 'pirs', 'columns' => ['ticket_id' => 'ticketId', 'title' => 'title']]),
            'improvement_actions.json' => $this->doc('improvement_actions.json', ['table' => 'improvement_actions', 'columns' => ['priority' => 'priority', 'owner_id' => 'ownerId', 'source_type' => 'sourceType', 'source_id' => 'sourceId', 'due_date' => 'dueDate']]),
            'customer_organisations.json' => $this->doc('customer_organisations.json', ['table' => 'customer_organisations', 'archiveType' => 'customer_organisations', 'columns' => ['code' => 'code', 'name' => 'name', 'active' => 'active']]),
            'customer_contacts.json' => $this->doc('customer_contacts.json', ['table' => 'customer_contacts', 'archiveType' => 'customer_contacts', 'columns' => ['name' => 'name', 'email' => 'email', 'organisation_id' => 'organisationId']]),
            'customer_sites.json' => $this->doc('customer_sites.json', ['table' => 'customer_sites', 'archiveType' => 'customer_sites', 'columns' => ['code' => 'code', 'name' => 'name', 'organisation_id' => 'organisationId']]),
            'customer_contracts.json' => $this->doc('customer_contracts.json', ['table' => 'contracts', 'archiveType' => 'customer_contracts', 'columns' => ['reference' => 'reference', 'name' => 'name', 'organisation_id' => 'organisationId']]),
            'vulnerabilities.json' => $this->doc('vulnerabilities.json', ['table' => 'vulnerabilities', 'columns' => ['cve_id' => 'cveId', 'severity' => 'severity']]),
            'views.json' => $this->doc('views.json', ['namespace' => 'core', 'table' => 'views', 'columns' => ['name' => 'name', 'entity' => 'entity']]),
            'major_incident_updates.json' => $this->doc('major_incident_updates.json', ['table' => 'major_incident_updates', 'columns' => ['ticket_id' => 'ticketId', 'visibility' => 'visibility', 'channel' => 'channel', 'author_id' => 'authorId', 'next_update_due_at' => 'nextUpdateDueAt', 'created_at' => 'createdAt']]),
            'routing_rules.json' => $this->doc('routing_rules.json', ['namespace' => 'core', 'table' => 'routing_rules', 'columns' => ['name' => 'name', 'order' => 'order', 'active' => 'active']]),
        ];
    }

    protected function extraArchiveTypes(): array
    {
        return ['customers', 'contracts'];
    }
    public function operations(): array
    {
        $portal = static fn (string $method): \Closure => static function (\TinyTickets\App $app, AuthContextDTO $ctx, string $calling, array $params) use ($method): array {
            $clean = self::operationParams($params);
            $id = (string) ($params['id'] ?? $params['projectId'] ?? '');
            return match ($method) {
                'overview' => $app->tinyTicketsPortalApi->overview($ctx, $calling),
                'categories' => $app->tinyTicketsPortalApi->categories($ctx, $calling),
                'ci_references' => $app->tinyTicketsPortalApi->ciReferences($ctx, $calling, $clean),
                'catalogue_list' => $app->tinyTicketsPortalApi->catalogueList($ctx, $calling, $clean),
                'catalogue_show' => $app->tinyTicketsPortalApi->catalogueShow($ctx, $calling, $id),
                'request_list' => $app->tinyTicketsPortalApi->requestList($ctx, $calling),
                'request_create' => $app->tinyTicketsPortalApi->submitRequest($ctx, $calling, $clean),
                'request_show' => $app->tinyTicketsPortalApi->requestShow($ctx, $calling, $id),
                'request_action' => $app->tinyTicketsPortalApi->requestAction($ctx, $calling, $id, self::withoutKeys($clean, ['id'])),
                'request_message' => $app->tinyTicketsPortalApi->requestMessage($ctx, $calling, $id, self::withoutKeys($clean, ['id'])),
                'incident_list' => $app->tinyTicketsPortalApi->incidentList($ctx, $calling),
                'incident_show' => $app->tinyTicketsPortalApi->incidentShow($ctx, $calling, $id),
                'incident_reply' => $app->tinyTicketsPortalApi->incidentReply($ctx, $calling, $id, self::withoutKeys($clean, ['id'])),
                'feedback_list' => $app->tinyTicketsPortalApi->feedbackList($ctx, $calling),
                'approval_inbox' => $app->tinyTicketsPortalApi->approvalInbox($ctx, $calling),
                'approval_decide' => $app->tinyTicketsPortalApi->decideApproval($ctx, $calling, $id, self::withoutKeys($clean, ['id'])),
                'help_list' => $app->tinyTicketsPortalApi->helpList($ctx, $calling, $clean),
                'help_show' => $app->tinyTicketsPortalApi->helpShow($ctx, $calling, $id),
                'customers_organisations' => $app->tinyTicketsCustomerApi->organisations($ctx, $calling, $clean),
                'customers_contacts' => $app->tinyTicketsCustomerApi->contacts($ctx, $calling, $clean),
                'customers_contracts' => $app->tinyTicketsCustomerApi->contracts($ctx, $calling, $clean),
                'customers_transfer' => $app->tinyTicketsCustomerApi->transfer($ctx, $calling, $clean),
                default => throw new \TinyTickets\Core\HttpException(404, 'provider_operation_not_found', 'Unknown provider operation: ' . $method),
            };
        };
        $base = '/api/tiny-tickets/v1/portal';
        $op = static fn (string $name, \Closure $handler, array $scopes = [], bool $actorless = false, bool $mutating = false, array $aliases = [], int $status = 200, ?string $description = null): \TinyTickets\Apps\AppProviderOperation
            => new \TinyTickets\Apps\AppProviderOperation(
                provider: 'tiny_tickets', name: $name, handler: $handler,
                scopes: $scopes, actorless: $actorless, mutating: $mutating,
                aliases: $aliases, successStatus: $status, description: $description,
            );
        return [
            $op('overview', $portal('overview'), [], false, false, [['method' => 'GET', 'path' => $base . '/overview']], 200, 'Portal overview and capability flags.'),
            $op('catalogue.categories', $portal('categories'), ['service_catalog:read'], true, false, [['method' => 'GET', 'path' => $base . '/categories']], 200, 'Eligible catalogue categories.'),
            $op('cmdb.reference', $portal('ci_references'), ['cmdb:reference'], true, false, [['method' => 'GET', 'path' => $base . '/cis']], 200, 'Minimal configuration item reference labels.'),
            $op('catalogue.list', $portal('catalogue_list'), ['service_catalog:read'], true, false, [['method' => 'GET', 'path' => $base . '/catalogue']], 200, 'Eligible catalogue offerings.'),
            $op('catalogue.show', $portal('catalogue_show'), ['service_catalog:read'], true, false, [['method' => 'GET', 'path' => $base . '/catalogue/{id}']], 200, 'Eligible catalogue offering detail.'),
            $op('request.list', $portal('request_list'), ['service_requests:read'], false, false, [['method' => 'GET', 'path' => $base . '/requests']], 200, 'Own service requests.'),
            $op('request.create', $portal('request_create'), ['service_requests:write', 'service_catalog:read'], false, true, [['method' => 'POST', 'path' => $base . '/requests']], 201, 'Submit a catalogue request.'),
            $op('request.show', $portal('request_show'), ['service_requests:read'], false, false, [['method' => 'GET', 'path' => $base . '/requests/{id}']], 200, 'Own service request detail.'),
            $op('request.action', $portal('request_action'), ['service_requests:write'], false, true, [['method' => 'POST', 'path' => $base . '/requests/{id}/action']], 200, 'Cancel or reopen an own service request.'),
            $op('request.message', $portal('request_message'), ['service_requests:write'], false, true, [['method' => 'POST', 'path' => $base . '/requests/{id}/messages']], 201, 'Add a requester follow-up message.'),
            $op('incident.list', $portal('incident_list'), ['incidents:read'], false, false, [['method' => 'GET', 'path' => $base . '/incidents']], 200, 'Own incidents.'),
            $op('incident.show', $portal('incident_show'), ['incidents:read'], false, false, [['method' => 'GET', 'path' => $base . '/incidents/{id}']], 200, 'Own incident detail.'),
            $op('incident.reply', $portal('incident_reply'), ['incidents:write'], false, true, [['method' => 'POST', 'path' => $base . '/incidents/{id}/replies']], 201, 'Public reply to an own incident.'),
            $op('feedback.list', $portal('feedback_list'), ['feedback:read'], false, false, [['method' => 'GET', 'path' => $base . '/feedback']], 200, 'Own closure feedback.'),
            $op('approval.inbox', $portal('approval_inbox'), ['approvals:read'], false, false, [['method' => 'GET', 'path' => $base . '/approvals']], 200, 'Pending approvals assigned to the acting user.'),
            $op('approval.decide', $portal('approval_decide'), ['approvals:write'], false, true, [['method' => 'POST', 'path' => $base . '/approvals/{id}/decision']], 200, 'Decide or delegate an assigned approval step.'),
            $op('help.list', $portal('help_list'), ['knowledge:read'], true, false, [['method' => 'GET', 'path' => $base . '/help']], 200, 'Published end-user help articles.'),
            $op('help.show', $portal('help_show'), ['knowledge:read'], true, false, [['method' => 'GET', 'path' => $base . '/help/{id}']], 200, 'Published end-user help article detail.'),
            $op('customers.organisations', $portal('customers_organisations'), ['customers:read'], false, false, [], 200, 'Customer organisation projection for Sale Sail.'),
            $op('customers.contacts', $portal('customers_contacts'), ['customers:read'], false, false, [], 200, 'Customer contact projection for Sale Sail.'),
            $op('customers.contracts', $portal('customers_contracts'), ['contracts:read'], false, false, [], 200, 'Customer contract projection for Sale Sail.'),
            $op('customers.transfer', $portal('customers_transfer'), ['customers:write'], false, true, [], 200, 'Create Tiny Tickets customer records from a converted Sale Sail lead.'),
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'tiny_tickets',
                name: 'incidents.search',
                handler: static fn (\TinyTickets\App $app, AuthContextDTO $ctx, string $calling, array $params): array => $app->tinyTicketsIncidentFederationApi->search($ctx, $calling, self::operationParams($params)),
                scopes: ['incidents:read'],
                actorless: true,
                description: 'Search incidents through a trusted install peer boundary and return minimal non-PII projections.',
                response: ['shape' => 'incident_search_page'],
            ),
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'tiny_tickets',
                name: 'incidents.read',
                handler: static fn (\TinyTickets\App $app, AuthContextDTO $ctx, string $calling, array $params): array => $app->tinyTicketsIncidentFederationApi->read($ctx, $calling, (string) ($params['incidentId'] ?? $params['ticketId'] ?? $params['id'] ?? $params['reference'] ?? $params['number'] ?? '')),
                scopes: ['incidents:read'],
                actorless: true,
                description: 'Read one incident through a trusted install peer boundary with minimal non-PII fields.',
                response: ['shape' => 'incident_projection'],
            ),
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'tiny_tickets',
                name: 'incidents.lookup',
                handler: static fn (\TinyTickets\App $app, AuthContextDTO $ctx, string $calling, array $params): array => $app->tinyTicketsIncidentFederationApi->read($ctx, $calling, (string) ($params['incidentId'] ?? $params['ticketId'] ?? $params['id'] ?? $params['reference'] ?? $params['number'] ?? '')),
                scopes: ['incidents:read'],
                actorless: true,
                description: 'Look up one incident by id, number or reference through the trusted peer boundary.',
                response: ['shape' => 'incident_projection'],
            ),
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'tiny_tickets',
                name: 'incidents.references',
                handler: static fn (\TinyTickets\App $app, AuthContextDTO $ctx, string $calling, array $params): array => $app->tinyTicketsIncidentFederationApi->references($ctx, $calling, (string) ($params['incidentId'] ?? $params['ticketId'] ?? $params['id'] ?? ''), $ctx->peerId),
                scopes: ['incidents:read'],
                actorless: true,
                description: 'List external references linked to an incident (scoped to the calling peer for actorless callers).',
                response: ['shape' => 'incident_references'],
            ),
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'tiny_tickets',
                name: 'incidents.link',
                handler: static fn (\TinyTickets\App $app, AuthContextDTO $ctx, string $calling, array $params): array => $app->tinyTicketsIncidentFederationApi->link($ctx, $calling, $params),
                scopes: ['incidents:link'],
                actorless: true,
                mutating: true,
                idempotent: true,
                httpMethod: 'POST',
                description: 'Idempotently link a remote installation object to an incident with a safe cached projection.',
                response: ['shape' => 'incident_link'],
            ),
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'tiny_tickets',
                name: 'incidents.unlink',
                handler: static fn (\TinyTickets\App $app, AuthContextDTO $ctx, string $calling, array $params): array => $app->tinyTicketsIncidentFederationApi->unlink($ctx, $calling, $params),
                scopes: ['incidents:link'],
                actorless: true,
                mutating: true,
                idempotent: true,
                httpMethod: 'POST',
                description: 'Idempotently unlink a remote installation object from an incident.',
                response: ['shape' => 'incident_unlink'],
            ),
            // Singular compatibility aliases with explicit deprecation metadata.
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'tiny_tickets',
                name: 'incident.search',
                handler: static fn (\TinyTickets\App $app, AuthContextDTO $ctx, string $calling, array $params): array => $app->tinyTicketsIncidentFederationApi->search($ctx, $calling, self::operationParams($params)),
                scopes: ['incidents:read'], actorless: true, deprecated: true, deprecatedSince: '1.9.0', replacement: 'incidents.search',
                description: 'Deprecated alias of incidents.search.',
            ),
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'tiny_tickets',
                name: 'incident.read',
                handler: static fn (\TinyTickets\App $app, AuthContextDTO $ctx, string $calling, array $params): array => $app->tinyTicketsIncidentFederationApi->read($ctx, $calling, (string) ($params['incidentId'] ?? $params['ticketId'] ?? $params['id'] ?? $params['reference'] ?? $params['number'] ?? '')),
                scopes: ['incidents:read'], actorless: true, deprecated: true, deprecatedSince: '1.9.0', replacement: 'incidents.read',
                description: 'Deprecated alias of incidents.read.',
            ),
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'tiny_tickets',
                name: 'incident.link',
                handler: static fn (\TinyTickets\App $app, AuthContextDTO $ctx, string $calling, array $params): array => $app->tinyTicketsIncidentFederationApi->link($ctx, $calling, $params),
                scopes: ['incidents:link'], actorless: true, mutating: true, idempotent: true, httpMethod: 'POST',
                deprecated: true, deprecatedSince: '1.9.0', replacement: 'incidents.link',
                description: 'Deprecated alias of incidents.link.',
            ),
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'tiny_tickets',
                name: 'incident.unlink',
                handler: static fn (\TinyTickets\App $app, AuthContextDTO $ctx, string $calling, array $params): array => $app->tinyTicketsIncidentFederationApi->unlink($ctx, $calling, $params),
                scopes: ['incidents:link'], actorless: true, mutating: true, idempotent: true, httpMethod: 'POST',
                deprecated: true, deprecatedSince: '1.9.0', replacement: 'incidents.unlink',
                description: 'Deprecated alias of incidents.unlink.',
            ),
        ];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private static function operationParams(array $params): array
    {
        $clean = [];
        foreach ($params as $key => $value) {
            if (is_string($key) && str_starts_with($key, '_')) {
                continue;
            }
            $clean[$key] = $value;
        }
        return $clean;
    }

    /** @param array<string,mixed> $params @param string[] $keys @return array<string,mixed> */
    private static function withoutKeys(array $params, array $keys): array
    {
        foreach ($keys as $key) {
            unset($params[$key]);
        }
        return $params;
    }

    public function scopedResources(): array
    {
        return [
            new \TinyTickets\Resources\ScopedResourceDefinition(
                id: 'tasks',
                entityType: 'task',
                policyType: 'task',
                appId: 'tiny_tickets',
                operations: ['read', 'manage', 'update', 'complete'],
                scopeKinds: ['tenant'],
                filters: [
                    'parentType' => 'parentType',
                    'parentId' => 'parentId',
                    'status' => 'status',
                    'assigneeId' => 'assigneeId',
                    'groupId' => 'groupId',
                ],
                sorts: [
                    'order' => 'order',
                    'title' => 'title',
                    'status' => 'status',
                    'dueAt' => 'dueAt',
                    'createdAt' => 'createdAt',
                    'updatedAt' => 'updatedAt',
                    'assigneeId' => 'assigneeId',
                ],
                defaultSort: 'order',
                defaultOrder: 'asc',
                defaultLimit: 500,
                maxLimit: 500,
                searchFields: ['title', 'description', 'status'],
            ),
            new \TinyTickets\Resources\ScopedResourceDefinition(
                id: 'approvals',
                entityType: 'approval',
                policyType: 'approval',
                appId: 'tiny_tickets',
                operations: ['read', 'request', 'cancel', 'decide'],
                scopeKinds: ['tenant'],
                filters: [
                    'parentType' => 'parentType',
                    'parentId' => 'parentId',
                    'status' => 'status',
                    'mode' => 'mode',
                ],
                sorts: [
                    'title' => 'title',
                    'status' => 'status',
                    'dueAt' => 'dueAt',
                    'createdAt' => 'createdAt',
                    'updatedAt' => 'updatedAt',
                ],
                defaultSort: 'createdAt',
                defaultOrder: 'desc',
                defaultLimit: 500,
                maxLimit: 500,
                searchFields: ['title', 'chainName', 'status'],
            ),
        ];
    }

    public function domainEvents(): array
    {
        $defs = [];
        $entities = [
            'ticket.created' => ['ticket', 'ticketId', 'reference', ['status', 'priority', 'groupId', 'version']],
            'ticket.updated' => ['ticket', 'ticketId', 'reference', ['status', 'previousStatus', 'version', 'commentId', 'visibility']],
            'ticket.closed' => ['ticket', 'ticketId', 'reference', ['status', 'previousStatus', 'version']],
            'ticket.status_changed' => ['ticket', 'ticketId', 'reference', ['status', 'fromStatus', 'toStatus', 'version']],
            'ticket.comment_added' => ['ticket', 'ticketId', 'reference', ['status', 'version', 'commentId', 'visibility']],
            'service_request.created' => ['service_request', 'serviceRequestId', 'reference', ['status', 'priority', 'catalogueItemId']],
            'service_request.approved' => ['service_request', 'serviceRequestId', 'reference', ['status', 'priority', 'catalogueItemId']],
            'service_request.rejected' => ['service_request', 'serviceRequestId', 'reference', ['status', 'priority', 'catalogueItemId']],
            'service_request.fulfilled' => ['service_request', 'serviceRequestId', 'reference', ['status', 'priority', 'catalogueItemId']],
            'service_request.cancelled' => ['service_request', 'serviceRequestId', 'reference', ['status', 'priority', 'catalogueItemId']],
            'task.created' => ['task', 'taskId', 'title', ['parentType', 'parentId', 'status', 'assigneeId', 'dueAt']],
            'task.updated' => ['task', 'taskId', 'title', ['parentType', 'parentId', 'status', 'assigneeId', 'dueAt']],
            'task.assigned' => ['task', 'taskId', 'title', ['parentType', 'parentId', 'status', 'assigneeId', 'dueAt']],
            'task.due' => ['task', 'taskId', 'title', ['parentType', 'parentId', 'status', 'assigneeId', 'dueAt']],
            'approval.created' => ['approval', 'approvalId', 'title', ['parentType', 'parentId', 'mode', 'status']],
            'approval.decided' => ['approval', 'approvalId', 'title', ['parentType', 'parentId', 'status', 'selfApproved']],
            'approval.delegated' => ['approval', 'approvalId', 'title', ['parentType', 'parentId', 'stepId', 'toUserId']],
            'approval.cancelled' => ['approval', 'approvalId', 'title', ['parentType', 'parentId', 'status']],
            'approval.expired' => ['approval', 'approvalId', 'title', ['parentType', 'parentId', 'status', 'dueAt']],
        ];
        foreach ($entities as $type => [$entityType, $idKey, $refKey, $detailKeys]) {
            $defs[] = \TinyTickets\Domain\DomainDefinitionFactory::event('tiny_tickets', $type, $entityType, $idKey, $refKey);
            $defs[] = \TinyTickets\Domain\DomainDefinitionFactory::audit('tiny_tickets', $type, $entityType, $idKey, $refKey, $detailKeys, $type === 'ticket.closed' ? 'info' : 'success');
        }
        $notificationTypes = [
            'tiny_tickets' => [
                'ticket_assigned', 'ticket_queue', 'ticket_status', 'ticket_reply',
                'task_assigned', 'task_due',
                'approval_requested', 'approval_approved', 'approval_rejected',
                'approval_cancelled', 'approval_expired', 'approval_delegated',
            ],
            'work_plaza' => [
                'approval_requested', 'approval_approved', 'approval_rejected',
                'approval_cancelled', 'approval_expired', 'approval_delegated',
                'service_request_approved', 'service_request_rejected', 'service_request_status',
                'service_request_follow_up', 'service_request_approval_requested',
            ],
            'governance' => [
                'task_assigned', 'task_due',
                'approval_requested', 'approval_approved', 'approval_rejected',
                'approval_cancelled', 'approval_expired', 'approval_delegated',
            ],
        ];
        foreach ($notificationTypes as $appId => $types) {
            foreach ($types as $type) {
                $defs[] = \TinyTickets\Domain\DomainDefinitionFactory::notification($appId, $type);
            }
        }
        return $defs;
    }

    public function modules(): array
    {
        return [];
    }

    public function appModel(): array
    {
        return TinyTicketsItsmAppModel::extend(
            TinyTicketsServiceDeskAppModel::definition(
                fn (string $objectId, string $operation, string $kind): mixed => $this->serviceDeskMethodBinding($objectId, $operation, $kind),
                fn (string $id): mixed => $this->serviceDeskRouteBinding($id)
            ),
            fn (string $objectId, string $operation, string $kind): mixed => $this->serviceDeskMethodBinding($objectId, $operation, $kind),
            fn (string $id): mixed => $this->serviceDeskRouteBinding($id)
        );
    }

    private function serviceDeskMethodBinding(string $objectId, string $operation, string $kind): mixed
    {
        unset($objectId, $operation);
        $itsm = TinyTicketsItsmDispatcher::handles($kind);
        if ($itsm ? $this->itsmDispatcher === null : $this->serviceDeskDispatcher === null) {
            return ($itsm ? 'tiny_tickets.itsm.' : 'tiny_tickets.service_desk.') . $kind;
        }
        return function (array $params, \TinyTickets\Core\Request $request, \TinyTickets\Model\EvaluationContext $context, \TinyTickets\Model\PolicyDecisionResult $decision) use ($kind, $itsm): \TinyTickets\Core\Response {
            unset($context, $decision);
            return $itsm
                ? $this->itsmDispatcher->dispatchMethod($kind, $request, $params)
                : $this->serviceDeskDispatcher->dispatchMethod($kind, $request, $params);
        };
    }

    private function serviceDeskRouteBinding(string $id): mixed
    {
        $itsm = TinyTicketsItsmDispatcher::handlesRoute($id);
        if ($itsm ? $this->itsmDispatcher === null : $this->serviceDeskDispatcher === null) {
            return ($itsm ? 'tiny_tickets.itsm.route.' : 'tiny_tickets.service_desk.route.') . $id;
        }
        return function (array $params, \TinyTickets\Core\Request $request, ?\TinyTickets\Dto\AuthContextDTO $ctx, $definition, $model) use ($id, $itsm): \TinyTickets\Core\Response {
            unset($ctx, $definition, $model);
            return $itsm
                ? $this->itsmDispatcher->dispatchExplicit($id, $request, $params)
                : $this->serviceDeskDispatcher->dispatchExplicit($id, $request, $params);
        };
    }

    public function contextProviders(): array
    {
        return $this->contextProvider !== null ? [$this->contextProvider] : [];
    }

    public function authorizationPolicy(): array
    {
        $objectTypes = [];
        foreach ([
            \TinyTickets\Services\IncidentPolicies::incidentPolicy(),
            \TinyTickets\Services\IncidentPolicies::serviceRequestPolicy(),
            \TinyTickets\Services\IncidentPolicies::workflowPolicy(),
            \TinyTickets\Services\KnowledgePolicies::knowledgePolicy(),
            \TinyTickets\Services\ViewPolicies::viewPolicy(),
            AssetPolicies::assetPolicy(),
            \TinyTickets\Services\ChangePolicies::changePolicy(),
            \TinyTickets\Services\ProblemPolicies::problemPolicy(),
            \TinyTickets\Services\ImprovementPolicies::improvementPolicy(),
            CustomerPolicies::customerPolicy(),
            \TinyTickets\Services\ReportPolicies::reportPolicy(),
        ] as $descriptor) {
            foreach (($descriptor['objectTypes'] ?? []) as $id => $definition) {
                $objectTypes[$id] = $definition;
            }
        }
        return ['appId' => 'tiny_tickets', 'objectTypes' => $objectTypes];
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        if (!$app->workspacePlugins->isEnabled($ctx->tenant->id, 'tiny_tickets')) {
            return $meta;
        }
        if ($ctx->can('app:tiny_tickets:major_incidents.manage')) {
            $users = [];
            foreach ($app->usersRepo->forTenant($ctx->tenant->id) as $user) {
                if (!$user->active) {
                    continue;
                }
                $users[] = ['id' => $user->id, 'label' => $user->name, 'name' => $user->name, 'email' => $user->email, 'active' => true];
            }
            usort($users, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
            $meta['majorIncidentUsers'] = $users;
        }
        $meta['workflowParentTypes'] = [
            ['id' => 'ticket', 'label' => 'Incident'],
            ['id' => 'change', 'label' => 'Change'],
            ['id' => 'problem', 'label' => 'Problem'],
            ['id' => 'service_request', 'label' => 'Service request'],
            ['id' => 'pir', 'label' => 'Post-incident review'],
            ['id' => 'governance_finding', 'label' => 'Governance finding'],
            ['id' => 'governance_assessment', 'label' => 'Governance assessment'],
        ];
        $meta['taskStatuses'] = [
            ['id' => 'todo', 'label' => 'To do'],
            ['id' => 'in_progress', 'label' => 'In progress'],
            ['id' => 'blocked', 'label' => 'Blocked'],
            ['id' => 'done', 'label' => 'Done'],
            ['id' => 'cancelled', 'label' => 'Cancelled'],
        ];
        $meta['approvalModes'] = [
            ['id' => 'single', 'label' => 'Single approver'],
            ['id' => 'all', 'label' => 'All approvers must approve'],
            ['id' => 'any', 'label' => 'Any one approver'],
            ['id' => 'ordered', 'label' => 'Ordered chain'],
        ];
        $governanceTaskAccess = $ctx->canAny(['app:governance:manage', 'app:governance:risk.manage', 'app:governance:review', 'app:governance:approve']);
        $meta['taskPermissions'] = [
            'view' => $ctx->canAny(['app:tiny_tickets:tasks.view', 'app:tiny_tickets:tasks.manage']) || $governanceTaskAccess,
            'manage' => $ctx->can('app:tiny_tickets:tasks.manage') || $ctx->canAny(['app:governance:manage', 'app:governance:risk.manage', 'app:governance:review']),
        ];
        $governanceApprovalAccess = $ctx->canAny(['app:governance:view', 'app:governance:manage', 'app:governance:review', 'app:governance:approve', 'app:governance:risk.manage', 'app:governance:respond']);
        $meta['approvalPermissions'] = [
            'view' => $ctx->canAny(['app:tiny_tickets:approvals.view', 'app:tiny_tickets:approvals.request', 'app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage']) || $governanceApprovalAccess,
            'request' => $ctx->can('app:tiny_tickets:approvals.request') || $ctx->canAny(['app:governance:manage', 'app:governance:review', 'app:governance:risk.manage']),
            'decide' => $ctx->can('app:tiny_tickets:approvals.decide') || $ctx->canAny(['app:governance:manage', 'app:governance:review', 'app:governance:approve']),
            'manage' => $ctx->can('app:tiny_tickets:approvals.manage') || $ctx->can('app:governance:manage'),
        ];
        if ($ctx->canAny([
            'app:tiny_tickets:knowledge.viewAll',
            'app:tiny_tickets:knowledge.viewPublished',
            'app:tiny_tickets:knowledge.create',
            'app:tiny_tickets:knowledge.manage',
        ])) {
            $articles = [];
            foreach ($app->knowledgeRepo->forTenant($ctx->tenant->id) as $article) {
                if ($article->status !== 'published' || $article->archivedAt !== null) {
                    continue;
                }
                if (!$app->authorization->isVisible($ctx, 'knowledge_article', \TinyTickets\Services\KnowledgePolicies::articleObject($article), 'read')) {
                    continue;
                }
                $articles[] = [
                    'id' => $article->id, 'reference' => $article->reference, 'title' => $article->title,
                    'audience' => $article->audience, 'category' => $article->category,
                ];
            }
            usort($articles, static fn (array $a, array $b): int => strnatcasecmp($a['reference'], $b['reference']));
            $meta['knowledgeArticles'] = $articles;
        }
        // CMDB/DCIM pickers derived from the base asset options.
        $assetRows = $meta['assets'] ?? [];
        $pickAssets = static function (array $types) use ($assetRows): array {
            return array_values(array_filter($assetRows, static fn (array $a): bool => in_array($a['type'] ?? '', $types, true)));
        };
        $meta['assetRooms'] = $pickAssets(['room']);
        $meta['assetRacks'] = $pickAssets(['rack']);
        $meta['assetNetworks'] = $pickAssets(['network']);
        $meta['assetSwitches'] = $pickAssets(['switch']);

        // Release creation pickers (change roles only).
        if ($ctx->can('app:tiny_tickets:changes.viewAll') || $ctx->can('app:tiny_tickets:changes.manage')) {
            $tenantId = $ctx->tenant->id;
            $tenantWide = $ctx->tenantCan('app:tiny_tickets:changes.viewAll') || $ctx->tenantCan('app:tiny_tickets:changes.manage');
            $permissions = ['app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.manage'];
            $assetsById = [];
            foreach ($app->assetsRepo->forTenant($tenantId) as $asset) {
                $assetsById[$asset->id] = $asset;
            }
            $groupAllowed = static function (string $groupId) use ($ctx, $permissions, $tenantWide): bool {
                if ($tenantWide) {
                    return true;
                }
                foreach ($permissions as $permission) {
                    if ($ctx->can($permission) && $ctx->allowsScoped($permission, 'queue', [$groupId])) {
                        return true;
                    }
                }
                return false;
            };
            $scopeCovers = static function (array $assetIds, ?string $supportGroupId = null, bool $requireGroup = false) use ($ctx, $permissions, $tenantWide, $assetsById, $groupAllowed): bool {
                if ($tenantWide) {
                    return true;
                }
                if ($assetIds === []) {
                    return $supportGroupId !== null && $supportGroupId !== '' && $groupAllowed($supportGroupId);
                }
                foreach ($permissions as $permission) {
                    if (!$ctx->can($permission)) {
                        continue;
                    }
                    $allCovered = true;
                    foreach ($assetIds as $assetId) {
                        $covered = $ctx->allowsScoped($permission, 'ci', [$assetId]);
                        $asset = $assetsById[$assetId] ?? null;
                        if (!$covered && $asset !== null && $asset->supportGroupId !== null) {
                            $covered = $ctx->allowsScoped($permission, 'queue', [$asset->supportGroupId]);
                        }
                        if (!$covered) {
                            $allCovered = false;
                            break;
                        }
                    }
                    if (!$allCovered) {
                        continue;
                    }
                    if ($requireGroup && $supportGroupId !== null && $supportGroupId !== '' && !$ctx->allowsScoped($permission, 'queue', [$supportGroupId])) {
                        continue;
                    }
                    return true;
                }
                return false;
            };
            $owners = [];
            foreach ($app->usersRepo->forTenant($tenantId) as $user) {
                if (!$user->active && $user->id !== $ctx->user->id) {
                    continue;
                }
                $rolePermissions = $app->itsm->permissionsForRoles($user->roles);
                $canOwn = $user->id === $ctx->user->id
                    || in_array('*', $rolePermissions, true)
                    || array_intersect(['app:tiny_tickets:changes.manage', 'app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.approve'], $rolePermissions) !== [];
                if (!$canOwn) {
                    continue;
                }
                $owners[] = ['id' => $user->id, 'name' => $user->name, 'active' => $user->active];
            }
            usort($owners, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
            $meta['releaseOwners'] = $owners;

            $groups = [];
            foreach ($app->groupsRepo->forTenant($tenantId) as $group) {
                if (!$groupAllowed($group->id)) {
                    continue;
                }
                $groups[] = ['id' => $group->id, 'name' => $group->name, 'active' => $group->active];
            }
            usort($groups, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
            $meta['releaseSupportGroups'] = $groups;

            $changes = [];
            foreach ($app->changesRepo->forTenant($tenantId) as $change) {
                if (!$scopeCovers($change->assetIds)) {
                    continue;
                }
                $changes[] = [
                    'id' => $change->id,
                    'reference' => $change->reference,
                    'title' => $change->title,
                    'status' => $change->status,
                ];
            }
            $meta['releaseChanges'] = $changes;

            $windows = [];
            foreach ($app->calendarWindowService->allForTenant($tenantId, true) as $window) {
                if ($window->type !== 'maintenance') {
                    continue;
                }
                $allowed = $window->assetIds === [] ? $tenantWide : $scopeCovers($window->assetIds);
                if (!$allowed) {
                    continue;
                }
                $windows[] = [
                    'id' => $window->id,
                    'name' => $window->name,
                    'start' => $window->start,
                    'end' => $window->end,
                ];
            }
            $meta['releaseMaintenanceWindows'] = $windows;

            $incidents = [];
            foreach ($app->ticketsRepo->search(new TicketFilterDTO(tenantId: $tenantId, scope: 'all'), 0, 500)->items as $ticket) {
                $allowed = $tenantWide
                    ? true
                    : (($ticket->assetIds !== [] && $scopeCovers($ticket->assetIds)) || ($ticket->groupId !== null && $groupAllowed($ticket->groupId)));
                if (!$allowed) {
                    continue;
                }
                $incidents[] = [
                    'id' => $ticket->id,
                    'number' => $ticket->number,
                    'title' => $ticket->title,
                    'status' => $ticket->status,
                ];
            }
            $meta['releaseIncidents'] = $incidents;
            $meta['releaseVerificationResults'] = [
                ['id' => 'verified', 'label' => 'Verified / passed'],
                ['id' => 'failed', 'label' => 'Verification failed'],
                ['id' => 'not_verified', 'label' => 'Not verified yet'],
            ];
            $meta['releaseOutcomes'] = [
                ['id' => 'deployed', 'label' => 'Deployed successfully'],
                ['id' => 'rolled_back', 'label' => 'Rolled back'],
                ['id' => 'failed', 'label' => 'Failed and rolled back'],
            ];
        }

        // Customer and contract pickers.
        $customerOptions = static function (string $type, array $rows, callable $object, callable $label) use ($app, $ctx): array {
            $out = [];
            foreach ($rows as $row) {
                $payload = $object($row);
                if ($app->authorization->isVisible($ctx, $type, $payload, 'reference')) {
                    $out[] = $label($row) + [
                        'access' => $app->authorization->accessMap($ctx, $type, $payload, CustomerPolicies::ACCESS_OPERATIONS),
                    ];
                }
            }
            return $out;
        };
        $meta['customerOrganisations'] = $customerOptions(
            'customer_organisation',
            $app->customerService->organisations($ctx->tenant->id, true),
            static fn ($o): array => CustomerPolicies::organisationObject($o),
            static fn ($o): array => ['id' => $o->id, 'label' => $o->name . ($o->code !== '' ? ' (' . $o->code . ')' : '')]
        );
        $meta['customerContacts'] = $customerOptions(
            'customer_contact',
            $app->customerService->contacts($ctx->tenant->id, true),
            static fn ($c): array => CustomerPolicies::contactObject($c),
            static fn ($c): array => ['id' => $c->id, 'label' => $c->name . ' - ' . $c->email]
        );
        $meta['customerSites'] = $customerOptions(
            'customer_site',
            $app->customerService->sites($ctx->tenant->id, true),
            static fn ($s): array => CustomerPolicies::siteObject($s),
            static fn ($s): array => ['id' => $s->id, 'label' => $s->name . (($s->location ?? '') !== '' ? ' - ' . $s->location : '')]
        );
        $meta['contracts'] = $customerOptions(
            'contract',
            $app->customerService->contracts($ctx->tenant->id, false),
            static fn ($c): array => CustomerPolicies::contractObject($c),
            static fn ($c): array => ['id' => $c->id, 'label' => $c->reference . ' - ' . $c->name . ' (' . $c->status . ')']
        );

        // SLA and report pickers.
        if ($ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:reports.view', 'app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:tickets.viewAll'])) {
            $tenantId = $ctx->tenant->id;
            $canManage = $ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']);
            $meta['slaSupportGroups'] = [];
            $meta['slaAssets'] = [];
            $meta['slaContracts'] = [];
            if ($canManage) {
                $groups = [];
                foreach ($app->groupsRepo->forTenant($tenantId) as $group) {
                    $groups[] = ['id' => $group->id, 'label' => $group->name . ($group->active ? '' : ' (inactive)'), 'name' => $group->name, 'active' => $group->active];
                }
                usort($groups, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
                $meta['slaSupportGroups'] = $groups;

                $assets = [];
                foreach ($app->assetsRepo->forTenant($tenantId) as $asset) {
                    $object = AssetPolicies::assetObject($asset);
                    if (!$app->authorization->isVisible($ctx, 'asset', $object, 'admin_reference')) {
                        continue;
                    }
                    $assets[] = [
                        'id' => $asset->id,
                        'label' => $asset->ciNumber . ' - ' . $asset->name,
                        'name' => $asset->name,
                        'active' => !$asset->isDecommissioned(),
                        'access' => $app->authorization->accessMap($ctx, 'asset', $object, AssetPolicies::ACCESS_OPERATIONS),
                    ];
                }
                usort($assets, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
                $meta['slaAssets'] = $assets;

                $contracts = [];
                foreach ($app->contractsRepo->forTenant($tenantId) as $contract) {
                    $contracts[] = ['id' => $contract->id, 'label' => $contract->reference . ' - ' . $contract->name, 'name' => $contract->name];
                }
                usort($contracts, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
                $meta['slaContracts'] = $contracts;
            }
            if ($ctx->can('app:tiny_tickets:reports.view')) {
                $reportOrgs = [];
                foreach ($app->customerOrganisationsRepo->forTenant($tenantId) as $org) {
                    if ($app->authorization->isVisible($ctx, 'customer_organisation', CustomerPolicies::organisationObject($org), 'read')) {
                        $reportOrgs[] = ['id' => $org->id, 'name' => $org->name, 'code' => $org->code];
                    }
                }
                usort($reportOrgs, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
                $meta['reportCustomerOrganisations'] = $reportOrgs;
                $reportContracts = [];
                foreach ($app->contractsRepo->forTenant($tenantId) as $contract) {
                    if ($app->authorization->isVisible($ctx, 'contract', CustomerPolicies::contractObject($contract), 'read')) {
                        $reportContracts[] = ['id' => $contract->id, 'name' => $contract->name, 'reference' => $contract->reference, 'organisationId' => $contract->organisationId];
                    }
                }
                usort($reportContracts, static fn (array $a, array $b): int => strnatcasecmp($a['reference'] . ' ' . $a['name'], $b['reference'] . ' ' . $b['name']));
                $meta['reportContracts'] = $reportContracts;
                $meta['reportServices'] = $meta['reportServices'] ?? [];
                foreach ($app->assetsRepo->forTenant($tenantId) as $asset) {
                    if ($asset->type !== 'service') {
                        continue;
                    }
                    $meta['reportServices'][] = ['id' => $asset->id, 'name' => $asset->name, 'ciNumber' => $asset->ciNumber];
                }
                usort($meta['reportServices'], static fn (array $a, array $b): int => strnatcasecmp($a['ciNumber'] . ' ' . $a['name'], $b['ciNumber'] . ' ' . $b['name']));
            }
            $meta['slaPriorities'] = array_map(static fn (array $p): array => ['id' => (string) $p['id'], 'label' => (string) ($p['label'] ?? $p['id'])], $app->itsm->priorities());
            $meta['slaChangeTypes'] = array_map(static fn (array $t): array => ['id' => (string) $t['id'], 'label' => (string) ($t['label'] ?? $t['id'])], $app->itsm->changeTypes());
            $meta['slaRequestStatuses'] = array_map(
                static fn (string $status): array => ['id' => $status, 'label' => ucfirst(str_replace('_', ' ', $status))],
                SlaPolicyService::REQUEST_STATUSES
            );
        }
        return $meta;
    }

    public function contributeDataAdmin(App $app): array
    {
        $optionLists = [];
        $configured = $app->itsm->get('optionLists', []);
        if (is_array($configured)) {
            foreach ($configured as $key => $definition) {
                if (is_array($definition)) {
                    $optionLists[(string) $key] = $definition;
                }
            }
        }
        $optionLists['environments'] = [
            'label' => 'Environments',
            'description' => 'Deployment environments offered for configuration items and the SLA level matrix.',
            'base' => array_map(static fn (array $e): array => [
                'id' => (string) $e['id'], 'label' => (string) $e['label'], 'description' => 'Deployment environment',
            ], $app->itsm->environments()),
            'group' => 'Tiny Tickets',
        ];
        $optionLists['service_catalog'] = [
            'label' => 'Service catalogue items',
            'description' => 'Items offered on the service request form and catalogue.',
            'base' => array_map(static fn (array $c): array => [
                'id' => (string) $c['id'], 'label' => (string) $c['label'], 'description' => (string) ($c['description'] ?? ''),
            ], $app->itsm->get('serviceCatalog', [])),
            'group' => 'Tiny Tickets',
        ];
        return ['optionLists' => $optionLists, 'resources' => [
            [
                'id' => 'categories',
                'label' => 'Categories',
                'description' => 'Incident, change, problem, asset, service request and knowledge categories (base catalogue plus tenant entries).',
                'kind' => 'resource',
                'group' => 'Tiny Tickets',
                'area' => 'categories',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/categories'],
                    'create' => ['method' => 'POST', 'path' => '/api/categories'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/categories/{id}'],
                    'deactivate' => ['method' => 'DELETE', 'path' => '/api/categories/{id}'],
                ],
                'route' => '/data?tab=categories',
                'approval' => true,
            ],
            [
                'id' => 'service_catalog',
                'label' => 'Service catalogue',
                'description' => 'Service catalogue offerings, request forms, eligibility, pricing and fulfilment metadata.',
                'group' => 'Tiny Tickets',
                'area' => 'service_catalog',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/service-catalog'],
                    'create' => ['method' => 'POST', 'path' => '/api/service-catalog'],
                    'show' => ['method' => 'GET', 'path' => '/api/service-catalog/{id}'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/service-catalog/{id}'],
                    'deactivate' => ['method' => 'DELETE', 'path' => '/api/service-catalog/{id}'],
                ],
                'route' => '/data?tab=catalogue',
                'approval' => true,
                'submitPermissions' => ['core:data.manage', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:service_catalog.manage', 'app:tiny_tickets:service_catalog.manageOwn'],
                'viewPermissions' => ['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:service_catalog.manage', 'app:tiny_tickets:service_catalog.manageOwn'],
            ],
            [
                'id' => 'support_queues',
                'label' => 'Support queues',
                'description' => 'Support queue routing strategy, operators and availability settings.',
                'group' => 'Tiny Tickets',
                'area' => 'support_queues',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/support-queues'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/support-queues/{id}'],
                ],
                'route' => '/data/support-queues',
                'approval' => true,
            ],
            [
                'id' => 'routing_rules',
                'label' => 'Routing rules',
                'description' => 'Ordered incident routing conditions, targets and assignment strategies.',
                'group' => 'Tiny Tickets',
                'area' => 'routing_rules',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/routing-rules'],
                    'create' => ['method' => 'POST', 'path' => '/api/routing-rules'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/routing-rules/{id}'],
                    'deactivate' => ['method' => 'DELETE', 'path' => '/api/routing-rules/{id}'],
                ],
                'excludePaths' => ['/api/routing-rules/test'],
                'route' => '/data/routing',
                'approval' => true,
            ],
            [
                'id' => 'customers',
                'label' => 'Customers & contracts',
                'description' => 'Customer organisations, contacts, sites and contracts/entitlements.',
                'group' => 'Tiny Tickets',
                'area' => 'customers',
                'areaPrefixes' => [
                    '/api/customers/organisations' => 'customers.organisations',
                    '/api/customers/contacts' => 'customers.contacts',
                    '/api/customers/sites' => 'customers.sites',
                    '/api/customers/contracts' => 'customers.contracts',
                ],
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/customers/{section}'],
                    'create' => ['method' => 'POST', 'path' => '/api/customers/{section}'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/customers/{section}/{id}'],
                ],
                'route' => '/customers',
                'approval' => true,
            ],
            [
                'id' => 'sla_levels',
                'label' => 'SLA levels',
                'description' => 'Response/resolution targets, criticality/environment mapping and availability targets.',
                'group' => 'Tiny Tickets',
                'area' => 'sla_levels',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/sla-levels'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/sla-levels/{id}'],
                ],
                'route' => '/data?tab=sla',
                'approval' => true,
            ],
            [
                'id' => 'sla_calendars',
                'label' => 'SLA calendars',
                'description' => 'Business calendars, working hours and holiday exceptions used by SLA calculations.',
                'group' => 'Tiny Tickets',
                'area' => 'sla_calendars',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/sla-calendars'],
                    'create' => ['method' => 'POST', 'path' => '/api/sla-calendars'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/sla-calendars/{id}'],
                    'deactivate' => ['method' => 'DELETE', 'path' => '/api/sla-calendars/{id}'],
                ],
                'route' => '/sla',
                'approval' => false,
                'auditOnly' => true,
            ],
            [
                'id' => 'sla_policy',
                'label' => 'SLA policy',
                'description' => 'Tenant SLA pause/alerts and near-breach policy configuration.',
                'group' => 'Tiny Tickets',
                'area' => 'sla_policy',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/sla-policy'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/sla-policy'],
                ],
                'route' => '/sla',
                'approval' => false,
                'auditOnly' => true,
            ],
        ]];
    }

    public function registerRepositories(App $app): void
    {
        $app->assetsRepo = new JsonAssetRepository($app->store);
        $app->rulesRepo = new JsonRoutingRuleRepository($app->store);
        $app->ticketsRepo = new JsonTicketRepository($app->store, $app->itsm, $app->archiveStore);
        $app->majorIncidentUpdatesRepo = new JsonMajorIncidentUpdateRepository($app->store);
        $app->changesRepo = new JsonChangeRepository($app->store, $app->archiveStore);
        $app->releasesRepo = new JsonReleaseRepository($app->store);
        $app->changeTemplatesRepo = new JsonChangeTemplateRepository($app->store);
        $app->calendarWindowsRepo = new JsonChangeCalendarWindowRepository($app->store);
        $app->feedbackRepo = new JsonFeedbackRepository($app->store);
        $app->pirRepo = new JsonPirRepository($app->store);
        $app->improvementActionsRepo = new JsonImprovementActionRepository($app->store);
        $app->customerOrganisationsRepo = new JsonCustomerOrganisationRepository($app->store);
        $app->customerContactsRepo = new JsonCustomerContactRepository($app->store);
        $app->customerSitesRepo = new JsonCustomerSiteRepository($app->store);
        $app->contractsRepo = new JsonContractRepository($app->store);
        $app->viewsRepo = new JsonViewRepository($app->store);
        $app->vulnerabilitiesRepo = new JsonVulnerabilityRepository($app->store);
        $app->problemsRepo = new JsonProblemRepository($app->store, $app->archiveStore);
        $app->serviceRequestsRepo = new JsonServiceRequestRepository($app->store, $app->archiveStore);
        $app->knowledgeRepo = new JsonKnowledgeRepository($app->store);
        $app->knowledgeFeedbackRepo = new JsonKnowledgeFeedbackRepository($app->store);
        $app->knowledgeVersionRepo = new JsonKnowledgeVersionRepository($app->store);
        $app->serviceCatalogRepo = new JsonServiceCatalogRepository($app->store);
        $app->slaLevelsRepo = new JsonSlaLevelRepository($app->store);
        $app->slaCalendarsRepo = new JsonSlaCalendarRepository($app->store);
        $app->slaPoliciesRepo = new JsonSlaPolicyRepository($app->store);
        $app->slaAlertsRepo = new JsonSlaAlertRepository($app->store);
        $app->appContracts->register('tiny_tickets.references', new \TinyTickets\Services\TinyTicketsContractAdapter($app->ticketsRepo, $app->changesRepo, $app->releasesRepo, $app->problemsRepo));
    }

    public function registerSupportServices(App $app): void
    {
        $app->customerService = new CustomerService(
            $app->customerOrganisationsRepo,
            $app->customerContactsRepo,
            $app->customerSitesRepo,
            $app->contractsRepo,
            $app->usersRepo,
            $app->assetsRepo,
            $app->itsm,
            $app->dataListService,
            $app->authorization,
            $app->fieldAccess
        );
        $app->slaCalendarService = new SlaCalendarService($app->slaCalendarsRepo, $app->assetsRepo, $app->groupsRepo, $app->contractsRepo);
        $app->slaPolicyService = new SlaPolicyService($app->slaPoliciesRepo, $app->itsm);
        $app->routingEngine = new RoutingEngine($app->rulesRepo, $app->groupsRepo, $app->usersRepo, $app->ticketsRepo, $app->itsm);
    }

    public function registerServices(App $app): void
    {
        $this->app = $app;
        $this->contextProvider = new TinyTicketsContextProvider($app->teamHierarchy);
        $this->serviceDeskDispatcher = new TinyTicketsServiceDeskDispatcher($app);
        $this->itsmDispatcher = new TinyTicketsItsmDispatcher($app);
        $app->categoryService = new CategoryService($app->categoriesRepo, $app->itsm);
        $app->slaLevelService = new SlaLevelService($app->slaLevelsRepo, $app->itsm, $app->dataListService);
        $app->sla = new SlaService($app->itsm, $app->slaCalendarService, $app->slaPolicyService, $app->slaLevelService, $app->assetsRepo);
        $app->assetService = new AssetService(
            $app->assetsRepo,
            $app->sequenceRepo,
            $app->usersRepo,
            $app->groupsRepo,
            $app->ticketsRepo,
            new AssetInputTransformer(),
            $app->itsm,
            $app->dataListService,
            $app->customerService,
            $app->authorization
        );
        $changeTransformer = new ChangeTransformer($app->itsm, $app->sla);
        $app->changeTemplateService = new ChangeTemplateService($app->changeTemplatesRepo, $app->itsm, $app->categoryService, $app->authorization);
        $app->calendarWindowService = new ChangeCalendarWindowService($app->calendarWindowsRepo, $app->assetsRepo, $app->authorization);
        $app->changeService = new ChangeService(
            $app->changesRepo,
            $app->sequenceRepo,
            $app->assetsRepo,
            $app->usersRepo,
            $app->itsm,
            new ChangeInputTransformer(),
            $changeTransformer,
            $app->categoryService,
            $app->changeTemplateService,
            $app->calendarWindowService,
            $app->customerService,
            $app->releasesRepo,
            $app->sla,
            $app->approvalPolicyService,
            $app->authorization,
            $app->appEvents
        );
        $app->releaseService = new ReleaseService(
            $app->releasesRepo,
            $app->sequenceRepo,
            $app->changesRepo,
            $app->changeService,
            $app->assetsRepo,
            $app->usersRepo,
            $app->groupsRepo,
            $app->calendarWindowService,
            $app->ticketsRepo,
            $app->pirRepo,
            $app->improvementActionsRepo,
            $app->itsm,
            $app->authorization,
            $app->appEvents
        );
        $app->feedbackService = new FeedbackService($app->feedbackRepo, $app->ticketsRepo, $app->usersRepo, $app->authorization, $app->appEvents);
        $app->pirService = new PirService($app->pirRepo, $app->ticketsRepo, $app->usersRepo, $app->changesRepo, $app->releasesRepo, $app->authorization);
        $app->improvementActionService = new ImprovementActionService($app->improvementActionsRepo, $app->usersRepo, $app->authorization);
        $app->routingRuleService = new RoutingRuleService($app->rulesRepo, $app->groupsRepo, $app->itsm, $app->routingEngine);
        $app->ticketService = new TicketService(
            $app->ticketsRepo,
            $app->groupsRepo,
            $app->usersRepo,
            $app->assetsRepo,
            $app->sequenceRepo,
            $app->routingEngine,
            new TicketInputTransformer($app->itsm),
            new TicketTransformer($app->itsm, $app->sla),
            $app->sla,
            $app->notifications,
            $app->itsm,
            $app->categoryService,
            $app->feedbackService,
            $app->pirService,
            $app->customerService,
            $app->directoryProvisioning,
            $app->appContracts->require('scope_crepe.references', \TinyTickets\Contracts\ProjectReferenceContractInterface::class),
            $app->authorization,
            $app->appEvents,
            $app->tenantQuotas,
            $app->fieldAccess,
            $app->knowledgeRepo,
            $app->userNotificationService,
            $app->domainEvents
        );
        $app->majorIncidentService = new MajorIncidentService(
            $app->ticketsRepo,
            $app->ticketService,
            $app->majorIncidentUpdatesRepo,
            $app->usersRepo,
            $app->assetsRepo,
            $app->problemsRepo,
            $app->changesRepo,
            $app->calendarWindowService,
            $app->notifications,
            $app->itsm,
            $app->pirService,
            $app->authorization
        );
        $app->slaAlertService = new SlaAlertService(
            $app->slaAlertsRepo,
            $app->sla,
            $app->ticketsRepo,
            $app->serviceRequestsRepo,
            $app->changesRepo,
            $app->usersRepo,
            $app->groupsRepo,
            $app->tenantsRepo,
            $app->notifications,
            $app->itsm,
            $app->assetsRepo
        );
        $app->problemService = new ProblemService($app->problemsRepo, $app->sequenceRepo, $app->assetsRepo, $app->usersRepo, $app->groupsRepo, $app->ticketsRepo, $app->changesRepo, $app->itsm, $app->categoryService, $app->customerService, $app->appContracts->require('scope_crepe.references', \TinyTickets\Contracts\ProjectReferenceContractInterface::class), $app->authorization, $app->appEvents);
        $app->serviceCatalogService = new ServiceCatalogService($app->serviceCatalogRepo, $app->usersRepo, $app->groupsRepo, $app->customerContactsRepo, $app->contractsRepo, $app->itsm, $app->dataListService, $app->assetsRepo);
        $app->serviceRequestService = new ServiceRequestService($app->serviceRequestsRepo, $app->sequenceRepo, $app->assetsRepo, $app->usersRepo, $app->groupsRepo, $app->itsm, $app->categoryService, $app->dataListService, $app->customerService, $app->directoryProvisioning, $app->serviceCatalogService, $app->approvalsRepo, $app->sla, $app->fulfilmentHooks, $app->approvalPolicyService, $app->authorization, $app->appEvents, $app->fieldAccess, $app->userNotificationService, $app->domainEvents);
        $app->knowledgeService = new KnowledgeService(
            $app->knowledgeRepo,
            $app->sequenceRepo,
            $app->assetsRepo,
            $app->usersRepo,
            $app->itsm,
            $app->categoryService,
            $app->authorization,
            $app->appEvents,
            $app->knowledgeFeedbackRepo,
            $app->knowledgeVersionRepo,
            $app->ticketsRepo,
            new LocalKnowledgeSearchProvider()
        );
        $app->workflowParents = new WorkflowParentService(
            $app->ticketsRepo, $app->changesRepo, $app->problemsRepo, $app->serviceRequestsRepo, $app->pirRepo,
            $app->ticketService, $app->changeService, $app->problemService, $app->serviceRequestService, $app->pirService
        );
        $app->taskService = new TaskService($app->tasksRepo, $app->workflowParents, $app->usersRepo, $app->groupsRepo, $app->authorization, $app->userNotificationService, $app->domainEvents, $app->scopedResourceService);
        $app->approvalService = new ApprovalService($app->approvalsRepo, $app->workflowParents, $app->usersRepo, $app->groupsRepo, $app->itsm, $app->approvalPolicyService, $app->authorization, $app->userNotificationService, $app->domainEvents, $app->scopedResourceService);
        $app->tinyTicketsPortalApi = new TinyTicketsPortalApi(
            $app->ticketsRepo,
            $app->ticketService,
            $app->serviceRequestsRepo,
            $app->serviceRequestService,
            $app->serviceCatalogService,
            $app->approvalsRepo,
            $app->approvalService,
            $app->feedbackRepo,
            $app->feedbackService,
            $app->knowledgeRepo,
            $app->notifications,
            $app->itsm,
            $app->appGrants,
            $app->authorization,
            $app->userNotificationService,
            $app->domainEvents
        );
        $app->tinyTicketsCustomerApi = new TinyTicketsCustomerApi($app->customerService, $app->appGrants);
        $app->tinyTicketsIncidentFederationApi = new \TinyTickets\Services\TinyTicketsIncidentFederationApi(
            $app->ticketsRepo,
            $app->ticketService,
            $app->appGrants,
            $app->externalReferences,
            $app->authorization,
            $app->itsm
        );
        $app->viewService = new ViewService(
            $app->viewsRepo,
            $app->ticketService,
            $app->changeService,
            $app->problemService,
            $app->serviceRequestService,
            $app->knowledgeService,
            $app->assetService,
            $app->assetsRepo,
            $app->groupsRepo,
            $app->itsm,
            $app->store,
            $app->authorization
        );
        $app->vulnerabilityService = new VulnerabilityService($app->vulnerabilitiesRepo, $app->assetsRepo, $app->dataListService);
        $app->serviceProfileService = new ServiceProfileService(
            $app->assetsRepo,
            $app->ticketsRepo,
            $app->changesRepo,
            $app->problemsRepo,
            $app->serviceRequestsRepo,
            $app->knowledgeRepo,
            $app->feedbackRepo,
            $app->usersRepo,
            $app->groupsRepo,
            $app->customerOrganisationsRepo,
            $app->customerSitesRepo,
            $app->contractsRepo,
            $app->improvementActionsRepo,
            $app->pirRepo,
            $app->slaLevelService,
            $app->assetService,
            $app->vulnerabilityService,
            $app->dataListService,
            $app->sla,
            $app->authorization
        );
        $app->reportingService = new ReportingService($app->assetsRepo, $app->serviceProfileService, $app->vulnerabilityService, new ReportingQueryService($app->store, $app->itsm), $app->itsm, $app->sla, $app->authorization, $app->changesRepo, $app->knowledgeService);
        $app->reportingReadModelService = new ReportingReadModelService($app->store, $app->reportingService);
        $app->attachmentService = new AttachmentService($app->attachmentsRepo, $app->attachmentStorage, $app->itsm, $app->ticketService, $app->changeService, $app->problemService, $app->serviceRequestService, $app->knowledgeService, $app->assetService, $app->appContracts->require('sale_sail.attachment_entities', \TinyTickets\Contracts\AttachmentEntityContractInterface::class), $app->authorization, $app->appEvents, $app->tenantQuotas, $app->attachmentScanner, $app->attachmentAudit);
    }

    public function archiveProviders(App $app): array
    {
        return [
            new TinyTicketsRecordsArchiveProvider($app->store, $app->archiveService),
            new TinyTicketsCustomerArchiveProvider(
                $app->customerOrganisationsRepo,
                $app->customerContactsRepo,
                $app->customerSitesRepo,
                $app->contractsRepo,
                new \TinyTickets\Archive\Stage1PackageStore($app->store)
            ),
        ];
    }

    public function privacyProviders(App $app): array
    {
        return [
            new TinyTicketsPrivacyProvider(
                $app->ticketsRepo,
                $app->serviceRequestsRepo,
                $app->outboxRepo,
                $app->feedbackRepo,
                $app->customerContactsRepo,
                $app->attachmentsRepo,
                $app->attachmentStorage
            ),
        ];
    }

    public function exportTransferBlueprint(App $app, string $tenantId): \TinyTickets\Services\AppTransferExport
    {
        $sections = [
            'routingRules' => array_map(static fn (\TinyTickets\Dto\RoutingRuleDTO $r): array => $r->toArray(), $app->rulesRepo->forTenant($tenantId)),
            'serviceCatalogItems' => array_map(static fn (\TinyTickets\Dto\ServiceCatalogItemDTO $i): array => $i->toArray(), $app->serviceCatalogRepo->forTenant($tenantId)),
            'assets' => array_map(static fn (\TinyTickets\Dto\AssetDTO $a): array => $a->toArray(), $app->assetsRepo->forTenant($tenantId)),
            'customerOrganisations' => array_map(static fn (\TinyTickets\Dto\CustomerOrganisationDTO $o): array => $o->toArray(), $app->customerOrganisationsRepo->forTenant($tenantId)),
            'customerContacts' => array_map(static fn (\TinyTickets\Dto\CustomerContactDTO $c): array => $c->toArray(), $app->customerContactsRepo->forTenant($tenantId)),
            'customerSites' => array_map(static fn (\TinyTickets\Dto\CustomerSiteDTO $s): array => $s->toArray(), $app->customerSitesRepo->forTenant($tenantId)),
            'customerContracts' => array_map(static fn (\TinyTickets\Dto\ContractDTO $c): array => $c->toArray(), $app->contractsRepo->forTenant($tenantId)),
            'categories' => array_values(array_map(static fn (\TinyTickets\Dto\CategoryDTO $c): array => $c->toArray(), array_filter(
                $app->categoriesRepo->forTenant($tenantId),
                static fn (\TinyTickets\Dto\CategoryDTO $c): bool => !$c->base
            ))),
            'valueLists' => array_map(static fn (\TinyTickets\Dto\DataListEntryDTO $v): array => $v->toArray(), $app->dataListsRepo->forTenant($tenantId)),
            'slaLevels' => array_map(static fn (\TinyTickets\Dto\SlaLevelDTO $s): array => $s->toArray(), $app->slaLevelsRepo->forTenant($tenantId)),
            'slaCalendars' => array_map(static fn (\TinyTickets\Dto\SlaCalendarDTO $c): array => $c->toArray(), $app->slaCalendarsRepo->forTenant($tenantId)),
            'slaPolicies' => array_values(array_map(static fn (\TinyTickets\Dto\SlaPolicyDTO $p): array => $p->toArray(), array_filter([$app->slaPoliciesRepo->findForTenant($tenantId)]))),
            'knowledge' => array_map(static fn (\TinyTickets\Dto\KnowledgeArticleDTO $k): array => $k->toArray(), $app->knowledgeRepo->forTenant($tenantId)),
            'knowledgeVersions' => array_map(static fn (\TinyTickets\Dto\KnowledgeVersionDTO $v): array => $v->toArray(), $app->knowledgeVersionRepo->forTenant($tenantId)),
            'changeTemplates' => array_map(static fn (\TinyTickets\Dto\ChangeTemplateDTO $t): array => $t->toArray(), $app->changeTemplatesRepo->forTenant($tenantId)),
            'calendarWindows' => array_map(static fn (\TinyTickets\Dto\ChangeCalendarWindowDTO $w): array => $w->toArray(), $app->calendarWindowsRepo->forTenant($tenantId)),
            'releases' => array_map(static fn (\TinyTickets\Dto\ReleaseDTO $r): array => $r->toArray(), $app->releasesRepo->forTenant($tenantId)),
            'views' => array_map(static fn ($v): array => $v->toArray(), $app->viewsRepo->forTenant($tenantId)),
            'vulnerabilities' => array_map(static fn ($v): array => $v->toArray(), $app->vulnerabilitiesRepo->forTenant($tenantId)),
        ];
        return new \TinyTickets\Services\AppTransferExport($sections, []);
    }

    public function exportTransferFull(App $app, string $tenantId, bool $includeAttachments): \TinyTickets\Services\AppTransferExport
    {
        return new \TinyTickets\Services\AppTransferExport([
            'tickets' => array_map(static fn (\TinyTickets\Dto\TicketDTO $t): array => $t->toArray(), $app->ticketsRepo->forTenant($tenantId)),
            'changes' => array_map(static fn (\TinyTickets\Dto\ChangeDTO $c): array => $c->toArray(), $app->changesRepo->forTenant($tenantId)),
            'problems' => array_map(static fn (\TinyTickets\Dto\ProblemDTO $p): array => $p->toArray(), $app->problemsRepo->forTenant($tenantId)),
            'serviceRequests' => array_map(static fn (\TinyTickets\Dto\ServiceRequestDTO $s): array => $s->toArray(), $app->serviceRequestsRepo->forTenant($tenantId)),
            'feedback' => array_map(static fn (\TinyTickets\Dto\FeedbackDTO $f): array => $f->toArray(), $app->feedbackRepo->forTenant($tenantId)),
            'knowledgeFeedback' => array_map(static fn (\TinyTickets\Dto\KnowledgeFeedbackDTO $f): array => $f->toArray(), $app->knowledgeFeedbackRepo->forTenant($tenantId)),
            'pirs' => array_map(static fn (\TinyTickets\Dto\PirDTO $p): array => $p->toArray(), $app->pirRepo->forTenant($tenantId)),
            'improvementActions' => array_map(static fn (\TinyTickets\Dto\ImprovementActionDTO $a): array => $a->toArray(), $app->improvementActionsRepo->forTenant($tenantId)),
            'majorIncidentUpdates' => array_map(static fn (\TinyTickets\Dto\MajorIncidentUpdateDTO $u): array => $u->toArray(), $app->majorIncidentUpdatesRepo->forTenant($tenantId)),
        ], []);
    }


    public function planTransferImport(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $maps = &$ctx->maps;
        $rows = &$ctx->rows;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $isDryPlaceholder = $ctx->isDryPlaceholder();
        $userMap = &$maps['user'];
        $groupMap = &$maps['group'];

        $existingAssetsByCi = [];
        $existingAssetIds = [];
        if (!$isDryPlaceholder) {
            foreach ($app->assetsRepo->forTenant($realTarget) as $a) {
                $existingAssetsByCi[strtolower($a->ciNumber)] = $a;
                $existingAssetIds[$a->id] = true;
            }
        }
        $assetMap = &$maps['asset'];
        $assetRows = [];
        foreach (($sections['assets'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $oldId = (string) $raw['id'];
            $ciNumber = (string) ($raw['ciNumber'] ?? '');
            $existing = $ciNumber !== '' ? ($existingAssetsByCi[strtolower($ciNumber)] ?? null) : null;
            $newId = $existing?->id ?? \TinyTickets\Support\Ids::new('ast');
            $assetMap[$oldId] = $newId;
            $assetRows[] = ['oldId' => $oldId, 'newId' => $newId, 'existing' => $existing, 'raw' => $raw];
        }
        $rows['asset'] = $assetRows;

        $existingOrgsByKey = [];
        $existingContactsByEmail = [];
        $existingSitesByKey = [];
        $existingContractsByKey = [];
        if (!$isDryPlaceholder) {
            foreach ($app->customerOrganisationsRepo->forTenant($realTarget) as $o) {
                $existingOrgsByKey[mb_strtolower($o->code !== '' ? $o->code : $o->name)] = $o;
                $existingOrgsByKey['name:' . mb_strtolower($o->name)] = $o;
            }
            foreach ($app->customerContactsRepo->forTenant($realTarget) as $c) {
                $existingContactsByEmail[mb_strtolower($c->email)] = $c;
            }
            foreach ($app->customerSitesRepo->forTenant($realTarget) as $site) {
                $existingSitesByKey[$site->organisationId . '|' . mb_strtolower($site->name)] = $site;
            }
            foreach ($app->contractsRepo->forTenant($realTarget) as $contract) {
                $existingContractsByKey[mb_strtolower($contract->reference)] = $contract;
                $existingContractsByKey['org:' . $contract->organisationId . '|' . mb_strtolower($contract->name)] = $contract;
            }
        }
        $orgMap = [];
        $orgRows = [];
        foreach (($sections['customerOrganisations'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $oldId = $raw['id'];
            $code = trim((string) ($raw['code'] ?? ''));
            $name = trim((string) ($raw['name'] ?? ''));
            $existing = $existingOrgsByKey[mb_strtolower($code !== '' ? $code : $name)] ?? $existingOrgsByKey['name:' . mb_strtolower($name)] ?? null;
            $newId = $existing?->id ?? \TinyTickets\Support\Ids::new('org');
            $orgMap[$oldId] = $newId;
            $orgRows[] = ['raw' => $raw, 'newId' => $newId, 'existing' => $existing];
        }
        $maps['org'] = $orgMap;
        $rows['org'] = $orgRows;
        $contactMap = [];
        $contactRows = [];
        foreach (($sections['customerContacts'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $email = strtolower(trim((string) ($raw['email'] ?? '')));
            if ($email === '') {
                continue;
            }
            $existing = $existingContactsByEmail[$email] ?? null;
            $newId = $existing?->id ?? \TinyTickets\Support\Ids::new('ctc');
            $contactMap[$raw['id']] = $newId;
            $contactRows[] = ['raw' => $raw, 'newId' => $newId, 'existing' => $existing, 'email' => $email];
        }
        $maps['contact'] = $contactMap;
        $rows['contact'] = $contactRows;
        $siteMap = [];
        $siteRows = [];
        foreach (($sections['customerSites'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $mappedOrg = $orgMap[$raw['organisationId'] ?? ''] ?? '';
            $key = $mappedOrg . '|' . mb_strtolower((string) ($raw['name'] ?? ''));
            $existing = $existingSitesByKey[$key] ?? null;
            $newId = $existing?->id ?? \TinyTickets\Support\Ids::new('site');
            $siteMap[$raw['id']] = $newId;
            $siteRows[] = ['raw' => $raw, 'newId' => $newId, 'existing' => $existing, 'organisationId' => $mappedOrg];
        }
        $maps['site'] = $siteMap;
        $rows['site'] = $siteRows;
        $contractMap = [];
        $contractRows = [];
        foreach (($sections['customerContracts'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $mappedOrg = $orgMap[$raw['organisationId'] ?? ''] ?? '';
            $reference = trim((string) ($raw['reference'] ?? ''));
            $existing = ($reference !== '' ? ($existingContractsByKey[mb_strtolower($reference)] ?? null) : null)
                ?? ($existingContractsByKey['org:' . $mappedOrg . '|' . mb_strtolower((string) ($raw['name'] ?? ''))] ?? null);
            $newId = $existing?->id ?? \TinyTickets\Support\Ids::new('ctr');
            $contractMap[$raw['id']] = $newId;
            $contractRows[] = ['raw' => $raw, 'newId' => $newId, 'existing' => $existing, 'organisationId' => $mappedOrg];
        }
        $maps['contract'] = $contractMap;
        $rows['contract'] = $contractRows;
    }

    public function importTransferBlueprint(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $maps = &$ctx->maps;
        $rows = &$ctx->rows;
        $counts = &$ctx->counts;
        $warnings = &$ctx->warnings;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $isDryPlaceholder = $ctx->isDryPlaceholder();
        $ctxAuth = $ctx->auth;
        $userMap = &$maps['user'];
        $groupMap = &$maps['group'];
        $assetMap = &$maps['asset'];
        $orgMap = &$maps['org'];
        $contactMap = &$maps['contact'];
        $siteMap = &$maps['site'];
        $contractMap = &$maps['contract'];

        $counts['assets'] = 0;
        foreach ($rows['asset'] as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['ciNumber'] = $existing?->ciNumber ?? (string) ($raw['ciNumber'] ?? '');
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
            $raw['supportGroupId'] = $this->mapId($raw['supportGroupId'] ?? null, $groupMap);
            $raw['roomId'] = $this->mapId($raw['roomId'] ?? null, $assetMap);
            $raw['rackId'] = $this->mapId($raw['rackId'] ?? null, $assetMap);
            $raw['networkId'] = $this->mapId($raw['networkId'] ?? null, $assetMap);
            $raw['decommissionedById'] = $this->mapId($raw['decommissionedById'] ?? null, $userMap);
            $raw['customerOrganisationId'] = $this->mapId($raw['customerOrganisationId'] ?? null, $orgMap);
            $raw['siteId'] = $this->mapId($raw['siteId'] ?? null, $siteMap);
            $raw['contractId'] = $this->mapId($raw['contractId'] ?? null, $contractMap);
            $deps = [];
            foreach (($raw['dependsOnIds'] ?? []) as $dep) {
                if (is_string($dep) && isset($assetMap[$dep]) && !in_array($assetMap[$dep], $deps, true)) {
                    $deps[] = $assetMap[$dep];
                }
            }
            $raw['dependsOnIds'] = $deps;
            if ($existing !== null && $realTarget !== '') {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['assets']++;
            if (!$dry) {
                $app->assetsRepo->save(\TinyTickets\Dto\AssetDTO::fromArray($raw));
            }
        }

        $counts['customerOrganisations'] = 0;
        foreach ($rows['org'] as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['accountManagerId'] = $this->mapId($raw['accountManagerId'] ?? null, $userMap);
            $raw['directoryId'] = null;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
                $raw['code'] = $existing->code;
            }
            $counts['customerOrganisations']++;
            if (!$dry) {
                $app->customerOrganisationsRepo->save(\TinyTickets\Dto\CustomerOrganisationDTO::fromArray($raw));
            }
        }
        $counts['customerContacts'] = 0;
        foreach ($rows['contact'] as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['email'] = $entry['email'];
            $raw['organisationId'] = $this->mapId($raw['organisationId'] ?? null, $orgMap) ?? ($existing?->organisationId ?? '');
            $raw['userId'] = $this->mapId($raw['userId'] ?? null, $userMap);
            if ($raw['organisationId'] === '') {
                $warnings[] = sprintf('Skipped customer contact %s: owning organisation was not imported.', $entry['email']);
                continue;
            }
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['customerContacts']++;
            if (!$dry) {
                $app->customerContactsRepo->save(\TinyTickets\Dto\CustomerContactDTO::fromArray($raw));
            }
        }
        $counts['customerSites'] = 0;
        foreach ($rows['site'] as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            if ($entry['organisationId'] === '') {
                continue;
            }
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['organisationId'] = $entry['organisationId'];
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['customerSites']++;
            if (!$dry) {
                $app->customerSitesRepo->save(\TinyTickets\Dto\CustomerSiteDTO::fromArray($raw));
            }
        }
        $counts['customerContracts'] = 0;
        foreach ($rows['contract'] as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            if ($entry['organisationId'] === '') {
                continue;
            }
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['organisationId'] = $entry['organisationId'];
            $raw['coveredAssetIds'] = $this->mapList($raw['coveredAssetIds'] ?? [], $assetMap);
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['customerContracts']++;
            if (!$dry) {
                $app->contractsRepo->save(\TinyTickets\Dto\ContractDTO::fromArray($raw));
            }
        }

        $counts['categories'] = 0;
        $existingCategories = [];
        if (!$isDryPlaceholder) {
            foreach ($app->categoriesRepo->forTenant($realTarget) as $c) {
                $existingCategories[$c->objectType . '|' . $c->id] = $c;
            }
        }
        foreach (($sections['categories'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $objectType = (string) ($raw['objectType'] ?? '');
            $existing = $existingCategories[$objectType . '|' . $raw['id']] ?? null;
            $raw['tenantId'] = $realTarget;
            $raw['base'] = false;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['categories']++;
            if (!$dry) {
                $app->categoriesRepo->save(\TinyTickets\Dto\CategoryDTO::fromArray($raw));
            }
        }

        $counts['valueLists'] = 0;
        $existingValues = [];
        $validListKeys = $app->dataListService->listKeys();
        if (!$isDryPlaceholder) {
            foreach ($app->dataListsRepo->forTenant($realTarget) as $v) {
                $existingValues[$v->listKey . '|' . $v->id] = $v;
            }
        }
        foreach (($sections['valueLists'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $listKey = (string) ($raw['listKey'] ?? '');
            if (!in_array($listKey, $validListKeys, true)) {
                $warnings[] = sprintf('Skipped value-list entry %s: unknown list %s.', (string) $raw['id'], $listKey);
                continue;
            }
            $reserved = false;
            foreach ($app->dataListService->baseEntries($listKey) as $base) {
                if ($base->id === $raw['id']) {
                    $reserved = true;
                    break;
                }
            }
            if ($reserved) {
                $warnings[] = sprintf('Skipped value-list entry %s/%s: id is reserved by the immutable base list.', $listKey, (string) $raw['id']);
                continue;
            }
            $existing = $existingValues[$listKey . '|' . $raw['id']] ?? null;
            $raw['tenantId'] = $realTarget;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['valueLists']++;
            if (!$dry) {
                $app->dataListsRepo->save(\TinyTickets\Dto\DataListEntryDTO::fromArray($raw));
            }
        }

        $counts['slaLevels'] = 0;
        $existingSla = [];
        if (!$isDryPlaceholder) {
            foreach ($app->slaLevelsRepo->forTenant($realTarget) as $s) {
                $existingSla[$s->criticality . '|' . $s->environment] = $s;
            }
        }
        foreach (($sections['slaLevels'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $key = ((string) ($raw['criticality'] ?? 'medium')) . '|' . ((string) ($raw['environment'] ?? 'production'));
            $existing = $existingSla[$key] ?? null;
            $raw['id'] = $existing?->id ?? \TinyTickets\Support\Ids::new('sla');
            $raw['tenantId'] = $realTarget;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['slaLevels']++;
            if (!$dry) {
                $app->slaLevelsRepo->save(\TinyTickets\Dto\SlaLevelDTO::fromArray($raw));
            }
        }

        $counts['routingRules'] = 0;
        $existingRules = [];
        if (!$isDryPlaceholder) {
            foreach ($app->rulesRepo->forTenant($realTarget) as $r) {
                $existingRules[$r->name] = $r;
            }
        }
        foreach (($sections['routingRules'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $groupId = $this->mapId($raw['groupId'] ?? null, $groupMap);
            if ($groupId === null) {
                $warnings[] = sprintf('Skipped routing rule "%s": target support group was not imported.', (string) ($raw['name'] ?? ''));
                continue;
            }
            $existing = $existingRules[(string) ($raw['name'] ?? '')] ?? null;
            $raw['id'] = $existing?->id ?? \TinyTickets\Support\Ids::new('rule');
            $raw['tenantId'] = $realTarget;
            $raw['groupId'] = $groupId;
            $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctxAuth->user->id;
            $raw['routingCursor'] = 0;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['routingRules']++;
            if (!$dry) {
                $app->rulesRepo->save(\TinyTickets\Dto\RoutingRuleDTO::fromArray($raw));
            }
        }

        $counts['serviceCatalogItems'] = 0;
        $existingCatalog = [];
        if (!$isDryPlaceholder) {
            foreach ($app->serviceCatalogRepo->forTenant($realTarget) as $item) {
                $existingCatalog[strtolower($item->code)] = $item;
            }
        }
        $catalogMap = [];
        foreach (($sections['serviceCatalogItems'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $code = strtolower(trim((string) ($raw['code'] ?? '')));
            if ($code === '') {
                $warnings[] = 'Skipped a service catalogue item without a code.';
                continue;
            }
            $existing = $existingCatalog[$code] ?? null;
            $oldCatalogId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
            $raw['id'] = $existing?->id ?? \TinyTickets\Support\Ids::new('cat');
            if ($oldCatalogId !== null) {
                $catalogMap[$oldCatalogId] = (string) $raw['id'];
            }
            $raw['tenantId'] = $realTarget;
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
            $raw['supportGroupId'] = $this->mapId($raw['supportGroupId'] ?? null, $groupMap);
            if (is_array($raw['eligibility'] ?? null)) {
                $elig = $raw['eligibility'];
                if (isset($elig['groups']) && is_array($elig['groups'])) {
                    $elig['groups'] = array_values(array_unique(array_filter(array_map(fn ($id) => is_string($id) ? ($groupMap[$id] ?? $id) : null, $elig['groups']))));
                }
                if (isset($elig['organisations']) && is_array($elig['organisations'])) {
                    $elig['organisations'] = array_values(array_unique(array_filter(array_map(fn ($id) => is_string($id) ? ($orgMap[$id] ?? $id) : null, $elig['organisations']))));
                }
                if (isset($elig['contracts']) && is_array($elig['contracts'])) {
                    $elig['contracts'] = array_values(array_unique(array_filter(array_map(fn ($id) => is_string($id) ? ($contractMap[$id] ?? $id) : null, $elig['contracts']))));
                }
                $raw['eligibility'] = $elig;
            }
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            } else {
                $raw['createdAt'] = (string) ($raw['createdAt'] ?? \TinyTickets\Support\Dates::now());
            }
            $counts['serviceCatalogItems']++;
            if (!$dry) {
                $app->serviceCatalogRepo->save(\TinyTickets\Dto\ServiceCatalogItemDTO::fromArray($raw));
            }
        }
        $maps['catalog'] = $catalogMap;

        $counts['changeTemplates'] = 0;
        $existingTemplates = [];
        if (!$isDryPlaceholder) {
            foreach ($app->changeTemplatesRepo->forTenant($realTarget) as $t) {
                $existingTemplates[mb_strtolower($t->name)] = $t;
            }
        }
        $templateMap = [];
        foreach (($sections['changeTemplates'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $existing = $existingTemplates[mb_strtolower($name)] ?? null;
            $newId = $existing?->id ?? \TinyTickets\Support\Ids::new('ctpl');
            if (is_string($raw['id'] ?? null)) {
                $templateMap[$raw['id']] = $newId;
            }
            $raw['id'] = $newId;
            $raw['tenantId'] = $realTarget;
            $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctxAuth->user->id;
            $raw['updatedById'] = $this->mapId($raw['updatedById'] ?? null, $userMap) ?? $ctxAuth->user->id;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['changeTemplates']++;
            if (!$dry) {
                $app->changeTemplatesRepo->save(\TinyTickets\Dto\ChangeTemplateDTO::fromArray($raw));
            }
        }
        $maps['template'] = $templateMap;

        $counts['calendarWindows'] = 0;
        $windowMap = [];
        $existingWindows = [];
        if (!$isDryPlaceholder) {
            foreach ($app->calendarWindowsRepo->forTenant($realTarget) as $w) {
                $existingWindows[$w->name . '|' . $w->start] = $w;
            }
        }
        foreach (($sections['calendarWindows'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $key = ((string) ($raw['name'] ?? '')) . '|' . ((string) ($raw['start'] ?? ''));
            $existing = $existingWindows[$key] ?? null;
            $oldWindowId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
            $raw['id'] = $existing?->id ?? \TinyTickets\Support\Ids::new('cw');
            if ($oldWindowId !== null) {
                $windowMap[$oldWindowId] = $raw['id'];
            }
            $raw['tenantId'] = $realTarget;
            $assetIds = [];
            foreach (($raw['assetIds'] ?? []) as $oldAssetId) {
                if (is_string($oldAssetId) && isset($assetMap[$oldAssetId]) && !in_array($assetMap[$oldAssetId], $assetIds, true)) {
                    $assetIds[] = $assetMap[$oldAssetId];
                }
            }
            $raw['assetIds'] = $assetIds;
            $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctxAuth->user->id;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['calendarWindows']++;
            if (!$dry) {
                $app->calendarWindowsRepo->save(\TinyTickets\Dto\ChangeCalendarWindowDTO::fromArray($raw));
            }
        }
        $maps['window'] = $windowMap;

        $counts['slaCalendars'] = 0;
        $existingCalendars = [];
        if (!$isDryPlaceholder) {
            foreach ($app->slaCalendarsRepo->forTenant($realTarget) as $calendar) {
                $existingCalendars[mb_strtolower($calendar->name)] = $calendar;
            }
        }
        foreach (($sections['slaCalendars'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $existing = $existingCalendars[mb_strtolower($name)] ?? null;
            $raw['id'] = $existing?->id ?? \TinyTickets\Support\Ids::new('slacal');
            $raw['tenantId'] = $realTarget;
            $raw['supportGroupIds'] = $this->mapList($raw['supportGroupIds'] ?? [], $groupMap);
            $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
            $raw['contractIds'] = $this->mapList($raw['contractIds'] ?? [], $contractMap);
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['slaCalendars']++;
            if (!$dry) {
                $app->slaCalendarsRepo->save(\TinyTickets\Dto\SlaCalendarDTO::fromArray($raw));
            }
        }
        $counts['slaPolicies'] = 0;
        foreach (($sections['slaPolicies'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $existingPolicy = $isDryPlaceholder ? null : $app->slaPoliciesRepo->findForTenant($realTarget);
            $raw['id'] = $existingPolicy?->id ?? \TinyTickets\Support\Ids::new('slapol');
            $raw['tenantId'] = $realTarget;
            if ($existingPolicy !== null) {
                $raw['createdAt'] = $existingPolicy->createdAt;
            }
            $counts['slaPolicies']++;
            if (!$dry) {
                $app->slaPoliciesRepo->save(\TinyTickets\Dto\SlaPolicyDTO::fromArray($raw));
            }
        }

        $counts['vulnerabilities'] = 0;
        $vulnRows = array_values(array_filter($sections['vulnerabilities'] ?? [], 'is_array'));
        if ($vulnRows !== []) {
            $counts['vulnerabilities'] = count($vulnRows);
            if (!$dry) {
                $app->vulnerabilityService->importVulnerabilities($realTarget, $vulnRows);
            }
        }

        $counts['views'] = 0;
        $existingViews = [];
        if (!$isDryPlaceholder) {
            foreach ($app->viewsRepo->forTenant($realTarget) as $v) {
                $existingViews[mb_strtolower($v->name) . '|' . $v->visibility] = $v;
            }
        }
        foreach (($sections['views'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['name'] ?? null)) {
                continue;
            }
            $visibility = in_array(($raw['visibility'] ?? 'shared'), ['shared', 'private'], true) ? (string) $raw['visibility'] : 'shared';
            if ($visibility === 'private') {
                continue;
            }
            $existing = $existingViews[mb_strtolower((string) $raw['name']) . '|' . $visibility] ?? null;
            $raw['id'] = $existing?->id ?? \TinyTickets\Support\Ids::new('view');
            $raw['tenantId'] = $realTarget;
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap) ?? $ctxAuth->user->id;
            $raw['visibility'] = 'shared';
            $raw['isDefault'] = false;
            if ($existing !== null) {
                $raw['createdAt'] = $existing->createdAt;
            }
            $counts['views']++;
            if (!$dry) {
                $app->viewsRepo->save(\TinyTickets\Dto\ViewDTO::fromArray($raw));
            }
        }

        $counts['knowledge'] = 0;
        $knowledgeMap = [];
        foreach (($sections['knowledge'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $newId = \TinyTickets\Support\Ids::new('kb');
            if (is_string($raw['id'] ?? null)) {
                $knowledgeMap[$raw['id']] = $newId;
            }
            $raw['id'] = $newId;
            $raw['tenantId'] = $realTarget;
            $raw['reference'] = $dry ? (string) ($raw['reference'] ?? 'KB-000000') : $app->sequenceRepo->nextKnowledgeNumber($realTarget);
            $raw['authorId'] = $this->mapId($raw['authorId'] ?? null, $userMap) ?? $ctxAuth->user->id;
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap) ?? $raw['authorId'];
            $raw['reviewerId'] = $this->mapId($raw['reviewerId'] ?? null, $userMap);
            $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
            $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
            $counts['knowledge']++;
            if (!$dry) {
                $app->knowledgeRepo->save(\TinyTickets\Dto\KnowledgeArticleDTO::fromArray($raw));
            }
        }
        $maps['knowledge'] = $knowledgeMap;
        $counts['knowledgeVersions'] = 0;
        foreach (($sections['knowledgeVersions'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $oldArticleId = is_string($raw['articleId'] ?? null) ? $raw['articleId'] : '';
            $newArticleId = $knowledgeMap[$oldArticleId] ?? null;
            if ($newArticleId === null) {
                continue;
            }
            $raw['id'] = \TinyTickets\Support\Ids::new('kbv');
            $raw['tenantId'] = $realTarget;
            $raw['articleId'] = $newArticleId;
            $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
            $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap);
            $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
            $counts['knowledgeVersions']++;
            if (!$dry) {
                $app->knowledgeVersionRepo->save(\TinyTickets\Dto\KnowledgeVersionDTO::fromArray($raw));
            }
        }

    }

    public function importTransferTransactions(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $maps = &$ctx->maps;
        $counts = &$ctx->counts;
        $warnings = &$ctx->warnings;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $ctxAuth = $ctx->auth;
        $userMap = &$maps['user'];
        $groupMap = &$maps['group'];
        $assetMap = &$maps['asset'];
        $orgMap = &$maps['org'];
        $contactMap = &$maps['contact'];
        $siteMap = &$maps['site'];
        $contractMap = &$maps['contract'];
        $templateMap = &$maps['template'];
        $windowMap = &$maps['window'];
        $knowledgeMap = &$maps['knowledge'];
        $projectMap = &$maps['project'];
        $workItemMap = &$maps['workItem'];
        $sprintMap = &$maps['sprint'];

        $ticketMap = [];
        $ticketNumberMap = [];
        $changeMap = [];
        $problemMap = [];
        $serviceRequestMap = [];
        $feedbackMap = [];
        $pirMap = [];
        $deferredDuplicateLinks = [];
        $releaseMap = [];
        $full = $ctx->full;
        $includeTransactions = $ctx->includeTransactions;

        $counts['knowledgeFeedback'] = 0;
        if ($full && $includeTransactions) {
            foreach (($sections['knowledgeFeedback'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $oldArticleId = is_string($raw['articleId'] ?? null) ? $raw['articleId'] : '';
                $newArticleId = $knowledgeMap[$oldArticleId] ?? null;
                if ($newArticleId === null) {
                    continue;
                }
                $raw['id'] = \TinyTickets\Support\Ids::new('kbf');
                $raw['tenantId'] = $realTarget;
                $raw['articleId'] = $newArticleId;
                $raw['submittedById'] = $this->mapId($raw['submittedById'] ?? null, $userMap);
                $counts['knowledgeFeedback']++;
                if (!$dry) {
                    $app->knowledgeFeedbackRepo->save(\TinyTickets\Dto\KnowledgeFeedbackDTO::fromArray($raw));
                }
            }
        }

        $importReleases = function () use ($sections, $realTarget, $dry, $ctxAuth, $userMap, $groupMap, $windowMap, &$changeMap, &$ticketMap, &$counts, &$releaseMap, $app): void {
            $counts['releases'] = 0;
            foreach (($sections['releases'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $oldReleaseId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
                $newReleaseId = \TinyTickets\Support\Ids::new('rel');
                if ($oldReleaseId !== null) {
                    $releaseMap[$oldReleaseId] = $newReleaseId;
                }
                $raw['id'] = $newReleaseId;
                $raw['tenantId'] = $realTarget;
                $raw['reference'] = $dry ? (string) ($raw['reference'] ?? 'REL-000000') : $app->sequenceRepo->nextReleaseNumber($realTarget);
                $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
                $raw['supportGroupId'] = $this->mapId($raw['supportGroupId'] ?? null, $groupMap);
                $raw['maintenanceWindowId'] = $this->mapId($raw['maintenanceWindowId'] ?? null, $windowMap);
                $raw['changeIds'] = $this->mapList($raw['changeIds'] ?? [], $changeMap);
                $raw['incidentIds'] = $this->mapList($raw['incidentIds'] ?? [], $ticketMap);
                $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctxAuth->user->id;
                $raw['cancelledById'] = $this->mapId($raw['cancelledById'] ?? null, $userMap);
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $goNoGo = [];
                foreach (($raw['goNoGo'] ?? []) as $item) {
                    if (is_string($item)) {
                        $label = trim($item);
                        if ($label !== '') {
                            $goNoGo[] = ['id' => \TinyTickets\Support\Ids::new('gng'), 'label' => $label, 'done' => false, 'notes' => ''];
                        }
                        continue;
                    }
                    if (!is_array($item)) {
                        continue;
                    }
                    $label = trim((string) ($item['label'] ?? $item['title'] ?? $item['name'] ?? ''));
                    if ($label === '') {
                        continue;
                    }
                    $goNoGo[] = [
                        'id' => \TinyTickets\Support\Ids::new('gng'),
                        'label' => $label,
                        'done' => (bool) ($item['done'] ?? false),
                        'notes' => trim((string) ($item['notes'] ?? '')),
                    ];
                }
                $raw['goNoGo'] = $goNoGo;
                $raw['archived'] = false;
                $counts['releases']++;
                if (!$dry) {
                    $app->releasesRepo->save(\TinyTickets\Dto\ReleaseDTO::fromArray($raw));
                }
            }
        };

        if ($full && $includeTransactions) {
            $counts['tickets'] = 0;
            foreach (($sections['tickets'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $oldId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
                $newId = \TinyTickets\Support\Ids::new('tkt');
                $newNumber = $dry ? (string) ($raw['number'] ?? 'INC-000000') : $app->sequenceRepo->nextTicketNumber($realTarget);
                if ($oldId !== null) {
                    $ticketMap[$oldId] = $newId;
                    $ticketNumberMap[$oldId] = $newNumber;
                }
                $raw['id'] = $newId;
                $raw['tenantId'] = $realTarget;
                $raw['number'] = $newNumber;
                $raw['reportedById'] = $this->mapId($raw['reportedById'] ?? null, $userMap);
                $raw['groupId'] = $this->mapId($raw['groupId'] ?? null, $groupMap);
                $raw['assigneeId'] = $this->mapId($raw['assigneeId'] ?? null, $userMap);
                $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
                $raw['knowledgeArticleIds'] = $this->mapList($raw['knowledgeArticleIds'] ?? [], $knowledgeMap);
                $raw['customerOrganisationId'] = $this->mapId($raw['customerOrganisationId'] ?? null, $orgMap);
                $raw['customerContactId'] = $this->mapId($raw['customerContactId'] ?? null, $contactMap);
                $raw['siteId'] = $this->mapId($raw['siteId'] ?? null, $siteMap);
                $raw['contractId'] = $this->mapId($raw['contractId'] ?? null, $contractMap);
                $raw['projectId'] = $this->mapId($raw['projectId'] ?? null, $projectMap);
                $raw['workItemId'] = $this->mapId($raw['workItemId'] ?? null, $workItemMap);
                $raw['majorIncidentDeclaredById'] = $this->mapId($raw['majorIncidentDeclaredById'] ?? null, $userMap);
                $raw['incidentCommanderId'] = $this->mapId($raw['incidentCommanderId'] ?? null, $userMap);
                $raw['commsLeadId'] = $this->mapId($raw['commsLeadId'] ?? null, $userMap);
                $raw['scribeId'] = $this->mapId($raw['scribeId'] ?? null, $userMap);
                $oldDuplicateId = is_string($raw['duplicateOfTicketId'] ?? null) && $raw['duplicateOfTicketId'] !== '' ? (string) $raw['duplicateOfTicketId'] : null;
                $raw['duplicateOfTicketId'] = null;
                if ($oldDuplicateId !== null) {
                    $deferredDuplicateLinks[$newId] = $oldDuplicateId;
                }
                if (is_array($raw['comments'] ?? null)) {
                    foreach ($raw['comments'] as &$comment) {
                        if (is_array($comment)) {
                            $comment['authorId'] = $this->mapId($comment['authorId'] ?? null, $userMap) ?? (string) ($comment['authorId'] ?? '');
                        }
                    }
                    unset($comment);
                }
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $raw['archived'] = false;
                $counts['tickets']++;
                if (!$dry) {
                    $app->ticketsRepo->save(\TinyTickets\Dto\TicketDTO::fromArray($raw));
                }
            }
            foreach ($deferredDuplicateLinks as $newTicketId => $oldDuplicateId) {
                if (!isset($ticketMap[$oldDuplicateId])) {
                    continue;
                }
                if (!$dry) {
                    $linkedTicket = $app->ticketsRepo->find($realTarget, $newTicketId);
                    if ($linkedTicket !== null) {
                        $linkedTicket->duplicateOfTicketId = $ticketMap[$oldDuplicateId];
                        $app->ticketsRepo->save($linkedTicket);
                    }
                }
            }

            $counts['changes'] = 0;
            foreach (($sections['changes'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $newId = \TinyTickets\Support\Ids::new('chg');
                if (is_string($raw['id'] ?? null)) {
                    $changeMap[$raw['id']] = $newId;
                }
                $raw['id'] = $newId;
                $raw['tenantId'] = $realTarget;
                $raw['reference'] = $dry ? (string) ($raw['reference'] ?? 'CHG-000000') : $app->sequenceRepo->nextChangeNumber($realTarget);
                foreach (['createdById', 'submittedById', 'decidedById', 'startedById', 'cancelledById'] as $key) {
                    $raw[$key] = $this->mapId($raw[$key] ?? null, $userMap);
                }
                $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
                $raw['templateId'] = $this->mapId($raw['templateId'] ?? null, $templateMap);
                $raw['customerOrganisationId'] = $this->mapId($raw['customerOrganisationId'] ?? null, $orgMap);
                $raw['contractId'] = $this->mapId($raw['contractId'] ?? null, $contractMap);
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $raw['archived'] = false;
                $counts['changes']++;
                if (!$dry) {
                    $app->changesRepo->save(\TinyTickets\Dto\ChangeDTO::fromArray($raw));
                }
            }

            $importReleases();

            $counts['problems'] = 0;
            foreach (($sections['problems'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $newId = \TinyTickets\Support\Ids::new('prb');
                if (is_string($raw['id'] ?? null)) {
                    $problemMap[$raw['id']] = $newId;
                }
                $raw['id'] = $newId;
                $raw['tenantId'] = $realTarget;
                $raw['reference'] = $dry ? (string) ($raw['reference'] ?? 'PRB-000000') : $app->sequenceRepo->nextProblemNumber($realTarget);
                $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
                $raw['supportGroupId'] = $this->mapId($raw['supportGroupId'] ?? null, $groupMap);
                $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctxAuth->user->id;
                $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
                $raw['incidentIds'] = $this->mapList($raw['incidentIds'] ?? [], $ticketMap);
                $raw['changeIds'] = $this->mapList($raw['changeIds'] ?? [], $changeMap);
                $raw['customerOrganisationId'] = $this->mapId($raw['customerOrganisationId'] ?? null, $orgMap);
                $raw['contractId'] = $this->mapId($raw['contractId'] ?? null, $contractMap);
                $raw['projectId'] = $this->mapId($raw['projectId'] ?? null, $projectMap);
                $raw['workItemId'] = $this->mapId($raw['workItemId'] ?? null, $workItemMap);
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $raw['archived'] = false;
                $counts['problems']++;
                if (!$dry) {
                    $app->problemsRepo->save(\TinyTickets\Dto\ProblemDTO::fromArray($raw));
                }
            }

            $counts['serviceRequests'] = 0;
            foreach (($sections['serviceRequests'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $newId = \TinyTickets\Support\Ids::new('srv');
                if (is_string($raw['id'] ?? null)) {
                    $serviceRequestMap[$raw['id']] = $newId;
                }
                $raw['id'] = $newId;
                $raw['tenantId'] = $realTarget;
                $raw['reference'] = $dry ? (string) ($raw['reference'] ?? 'SR-000000') : $app->sequenceRepo->nextServiceRequestNumber($realTarget);
                $raw['requestedById'] = $this->mapId($raw['requestedById'] ?? null, $userMap) ?? '';
                $raw['supportGroupId'] = $this->mapId($raw['supportGroupId'] ?? null, $groupMap);
                $raw['assigneeId'] = $this->mapId($raw['assigneeId'] ?? null, $userMap);
                $raw['assetIds'] = $this->mapList($raw['assetIds'] ?? [], $assetMap);
                $raw['customerOrganisationId'] = $this->mapId($raw['customerOrganisationId'] ?? null, $orgMap);
                $raw['customerContactId'] = $this->mapId($raw['customerContactId'] ?? null, $contactMap);
                $raw['siteId'] = $this->mapId($raw['siteId'] ?? null, $siteMap);
                $raw['contractId'] = $this->mapId($raw['contractId'] ?? null, $contractMap);
                $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
                $raw['archived'] = false;
                $counts['serviceRequests']++;
                if (!$dry) {
                    $app->serviceRequestsRepo->save(\TinyTickets\Dto\ServiceRequestDTO::fromArray($raw));
                }
            }

            $counts['feedback'] = 0;
            foreach (($sections['feedback'] ?? []) as $raw) {
                if (!is_array($raw) || !is_string($raw['ticketId'] ?? null) || !isset($ticketMap[$raw['ticketId']])) {
                    continue;
                }
                $oldFeedbackId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
                $newFeedbackId = \TinyTickets\Support\Ids::new('fbk');
                if ($oldFeedbackId !== null) {
                    $feedbackMap[$oldFeedbackId] = $newFeedbackId;
                }
                $raw['id'] = $newFeedbackId;
                $raw['tenantId'] = $realTarget;
                $raw['ticketId'] = $ticketMap[$raw['ticketId']];
                $raw['ticketNumber'] = $ticketNumberMap[$raw['ticketId']] ?? (string) ($raw['ticketNumber'] ?? '');
                $counts['feedback']++;
                if (!$dry) {
                    $app->feedbackRepo->save(\TinyTickets\Dto\FeedbackDTO::fromArray($raw));
                }
            }

            $counts['pirs'] = 0;
            foreach (($sections['pirs'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $newId = \TinyTickets\Support\Ids::new('pir');
                if (is_string($raw['id'] ?? null)) {
                    $pirMap[$raw['id']] = $newId;
                }
                $raw['id'] = $newId;
                $raw['tenantId'] = $realTarget;
                $oldPirTicketId = is_string($raw['ticketId'] ?? null) ? $raw['ticketId'] : null;
                $raw['ticketId'] = $this->mapId($raw['ticketId'] ?? null, $ticketMap);
                if ($oldPirTicketId !== null && isset($ticketNumberMap[$oldPirTicketId])) {
                    $raw['ticketNumber'] = $ticketNumberMap[$oldPirTicketId];
                }
                $raw['facilitatorId'] = $this->mapId($raw['facilitatorId'] ?? null, $userMap);
                $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctxAuth->user->id;
                $raw['releaseId'] = $this->mapId($raw['releaseId'] ?? null, $releaseMap);
                $raw['changeId'] = $this->mapId($raw['changeId'] ?? null, $changeMap);
                $counts['pirs']++;
                if (!$dry) {
                    $app->pirRepo->save(\TinyTickets\Dto\PirDTO::fromArray($raw));
                }
            }

            $counts['improvementActions'] = 0;
            foreach (($sections['improvementActions'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $raw['id'] = \TinyTickets\Support\Ids::new('imp');
                $raw['tenantId'] = $realTarget;
                $raw['ownerId'] = $this->mapId($raw['ownerId'] ?? null, $userMap);
                $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? $ctxAuth->user->id;
                $sourceMap = match ((string) ($raw['sourceType'] ?? '')) {
                    'pir' => $pirMap,
                    'problem' => $problemMap,
                    'change_failure' => $changeMap,
                    'release_failure' => $releaseMap,
                    'feedback' => $feedbackMap,
                    default => [],
                };
                $raw['sourceId'] = $this->mapId($raw['sourceId'] ?? null, $sourceMap);
                $counts['improvementActions']++;
                if (!$dry) {
                    $app->improvementActionsRepo->save(\TinyTickets\Dto\ImprovementActionDTO::fromArray($raw));
                }
            }

            $counts['majorIncidentUpdates'] = 0;
            foreach (($sections['majorIncidentUpdates'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $oldTicketId = is_string($raw['ticketId'] ?? null) ? (string) $raw['ticketId'] : '';
                if ($oldTicketId === '' || !isset($ticketMap[$oldTicketId])) {
                    continue;
                }
                $raw['id'] = \TinyTickets\Support\Ids::new('miu');
                $raw['tenantId'] = $realTarget;
                $raw['ticketId'] = $ticketMap[$oldTicketId];
                $raw['authorId'] = $this->mapId($raw['authorId'] ?? null, $userMap) ?? $ctxAuth->user->id;
                $counts['majorIncidentUpdates']++;
                if (!$dry) {
                    $app->majorIncidentUpdatesRepo->save(\TinyTickets\Dto\MajorIncidentUpdateDTO::fromArray($raw));
                }
            }
        } elseif ($full && !$includeTransactions) {
            $counts['transactionsSkipped'] = 1;
        }
        if (!($full && $includeTransactions)) {
            $importReleases();
        }

        $maps['ticket'] = $ticketMap;
        $maps['ticketNumber'] = $ticketNumberMap;
        $maps['change'] = $changeMap;
        $maps['problem'] = $problemMap;
        $maps['serviceRequest'] = $serviceRequestMap;
        $maps['feedback'] = $feedbackMap;
        $maps['pir'] = $pirMap;
        $maps['release'] = $releaseMap;
    }

    public function transferObjectMaps(\TinyTickets\Services\AppTransferContext $ctx): array
    {
        $maps = $ctx->maps;
        return [
            'tiny_tickets:ticket' => $maps['ticket'] ?? [],
            'ticket' => $maps['ticket'] ?? [],
            'tiny_tickets:change' => $maps['change'] ?? [],
            'change' => $maps['change'] ?? [],
            'tiny_tickets:problem' => $maps['problem'] ?? [],
            'problem' => $maps['problem'] ?? [],
            'tiny_tickets:service_request' => $maps['serviceRequest'] ?? [],
            'service_request' => $maps['serviceRequest'] ?? [],
            'tiny_tickets:asset' => $maps['asset'] ?? [],
            'asset' => $maps['asset'] ?? [],
            'tiny_tickets:knowledge' => $maps['knowledge'] ?? [],
            'knowledge' => $maps['knowledge'] ?? [],
            'tiny_tickets:release' => $maps['release'] ?? [],
            'release' => $maps['release'] ?? [],
        ];
    }

}
