<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/**
 * Declarative Tiny Tickets service-desk and request-workflow AppModel (#148):
 * incidents/timeline/comments, shared tasks/approvals, service catalogue and
 * requests, support queues/routing, SLA policies/calendars/alerts, service
 * profiles/operations, knowledge articles/feedback, saved views and shared
 * attachments, with app-owned Tiny Tickets role pack and service-desk context.
 */
final class TinyTicketsServiceDeskAppModel
{
    /** @param callable(string,string,string): mixed $handler @param callable(string): mixed $routeHandler */
    public static function definition(callable $handler, callable $routeHandler): array
    {
        $scopes = ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'project', 'queue', 'ci', 'service', 'resource'];
        $actors = ['user', 'service_account', 'delegated_app'];
        $json = ['type' => 'json'];
        $field = static function (string $name, string $type = 'string', array $meta = []): array {
            if (!isset($meta['label'])) {
                $meta['label'] = ucfirst(trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $name) ?? $name)));
            }
            return ['name' => $name, 'type' => $type, 'metadata' => $meta];
        };
        $fields = static function (array $list) use ($field, $json): array {
            $out = [];
            foreach ($list as $key => $value) {
                if (is_array($value)) {
                    $name = is_string($key) ? $key : (string) ($value['name'] ?? '');
                    unset($value['name']);
                    $out[] = $field($name, (string) ($value['type'] ?? 'string'), is_array($value['metadata'] ?? null) ? $value['metadata'] : array_diff_key($value, ['type' => true]));
                } elseif (is_string($value)) {
                    $name = $value;
                    $type = 'string';
                    if (substr($name, -2) === 'At' && !in_array($name, ['format', 'state', 'status', 'count', 'limit', 'priority'], true)) {
                        $type = 'datetime';
                    } elseif (in_array($name, ['active', 'archived', 'majorIncident', 'breached', 'atRisk', 'overdue', 'done', 'manage', 'read', 'request', 'decide', 'cancel', 'default', 'isDefault', 'internal', 'helpful', 'canManage', 'canManageOwn', 'canRequest', 'canDecide', 'canCancel', 'deleted', 'enabled'], true)) {
                        $type = 'boolean';
                    } elseif (in_array($name, ['limit', 'offset', 'total', 'version', 'score', 'priority', 'likelihood', 'impact', 'reviewIntervalDays', 'responseMinutes', 'resolutionMinutes', 'durationMinutes', 'agentCount', 'memberCount', 'checklistTotal', 'checklistDone', 'order'], true)) {
                        $type = 'integer';
                    }
                    $out[] = $field($name, $type);
                } else {
                    $out[] = $field((string) $key, 'string');
                }
            }
            return $out;
        };
        $query = static function (array $filters = [], array $search = [], array $sorts = [], ?string $defaultSort = null, string $defaultOrder = 'desc', int $defaultLimit = 25, int $maxLimit = 100) use ($scopes): array {
            $cleanFilters = [];
            foreach ($filters as $name => $fieldName) {
                $cleanFilters[$name] = is_array($fieldName) ? $fieldName : ['field' => (string) $fieldName, 'operators' => ['eq', 'in']];
            }
            return [
                'filters' => $cleanFilters,
                'search' => array_values($search),
                'sorts' => array_values($sorts),
                'defaultSort' => $defaultSort,
                'defaultOrder' => $defaultOrder,
                'defaultLimit' => $defaultLimit,
                'maxLimit' => $maxLimit,
                'scopeKinds' => $scopes,
            ];
        };
        $method = static function (string $objectId, string $operation, string $httpMethod, string $path, string $capability, string $kind, array $extra = []) use ($handler, $scopes): array {
            $upper = strtoupper($httpMethod);
            $mutating = array_key_exists('mutating', $extra)
                ? (bool) $extra['mutating']
                : (in_array($upper, ['POST', 'PATCH', 'PUT', 'DELETE'], true) && ($extra['readOnlyPost'] ?? false) !== true);
            $base = [
                'operation' => $operation,
                'httpMethod' => $upper,
                'path' => $path,
                'handler' => $handler($objectId, $operation, $kind),
                'capability' => $capability,
                'scopeKinds' => $extra['scopeKinds'] ?? $scopes,
                'metadata' => ['target' => 'provider', 'mutating' => $mutating],
            ];
            if (isset($extra['query'])) {
                $base['query'] = $extra['query'];
            }
            if (isset($extra['action'])) {
                $base['action'] = $extra['action'];
            }
            return $base;
        };
        $objectId = static fn (string $name): string => 'app:tiny_tickets:' . $name;

        $capabilityMap = [
            'app:tiny_tickets:approvals.decide' => 'Approvals Decide',
            'app:tiny_tickets:approvals.manage' => 'Approvals Manage',
            'app:tiny_tickets:approvals.request' => 'Approvals Request',
            'app:tiny_tickets:approvals.view' => 'Approvals View',
            'app:tiny_tickets:assets.manage' => 'Assets Manage',
            'app:tiny_tickets:assets.view' => 'Assets View',
            'app:tiny_tickets:changes.approve' => 'Changes Approve',
            'app:tiny_tickets:changes.manage' => 'Changes Manage',
            'app:tiny_tickets:changes.viewAll' => 'Changes Viewall',
            'app:tiny_tickets:changes.viewBasic' => 'Changes Viewbasic',
            'app:tiny_tickets:ci.register' => 'Ci Register',
            'app:tiny_tickets:ci.updateAny' => 'Ci Updateany',
            'app:tiny_tickets:contracts.manage' => 'Contracts Manage',
            'app:tiny_tickets:contracts.view' => 'Contracts View',
            'app:tiny_tickets:customers.manage' => 'Customers Manage',
            'app:tiny_tickets:customers.sale_sail.read' => 'Customers Sale Sail Read',
            'app:tiny_tickets:customers.sale_sail.transfer' => 'Customers Sale Sail Transfer',
            'app:tiny_tickets:customers.view' => 'Customers View',
            'app:tiny_tickets:data.approve' => 'Data Approve',
            'app:tiny_tickets:data.manage' => 'Data Manage',
            'app:tiny_tickets:improvement.manage' => 'Improvement Manage',
            'app:tiny_tickets:improvement.view' => 'Improvement View',
            'app:tiny_tickets:knowledge.access' => 'Knowledge Access',
            'app:tiny_tickets:knowledge.archive' => 'Knowledge Archive',
            'app:tiny_tickets:knowledge.create' => 'Knowledge Create',
            'app:tiny_tickets:knowledge.manage' => 'Knowledge Manage',
            'app:tiny_tickets:knowledge.publish' => 'Knowledge Publish',
            'app:tiny_tickets:knowledge.viewAll' => 'Knowledge Viewall',
            'app:tiny_tickets:knowledge.viewPublished' => 'Knowledge Viewpublished',
            'app:tiny_tickets:major_incidents.manage' => 'Major Incidents Manage',
            'app:tiny_tickets:notification_settings.manage' => 'Notification Settings Manage',
            'app:tiny_tickets:problems.close' => 'Problems Close',
            'app:tiny_tickets:problems.create' => 'Problems Create',
            'app:tiny_tickets:problems.manage' => 'Problems Manage',
            'app:tiny_tickets:problems.viewAll' => 'Problems Viewall',
            'app:tiny_tickets:reports.view' => 'Reports View',
            'app:tiny_tickets:service_catalog.manage' => 'Service Catalog Manage',
            'app:tiny_tickets:service_desk.access' => 'Service Desk Access',
            'app:tiny_tickets:service_requests.approve' => 'Service Requests Approve',
            'app:tiny_tickets:service_requests.create' => 'Service Requests Create',
            'app:tiny_tickets:service_requests.createOnBehalf' => 'Service Requests Createonbehalf',
            'app:tiny_tickets:service_requests.manage' => 'Service Requests Manage',
            'app:tiny_tickets:service_requests.viewAll' => 'Service Requests Viewall',
            'app:tiny_tickets:service_requests.viewGroup' => 'Service Requests Viewgroup',
            'app:tiny_tickets:service_requests.viewOwn' => 'Service Requests Viewown',
            'app:tiny_tickets:sla.access' => 'Sla Access',
            'app:tiny_tickets:tasks.manage' => 'Tasks Manage',
            'app:tiny_tickets:tasks.update' => 'Tasks Update',
            'app:tiny_tickets:tasks.view' => 'Tasks View',
            'app:tiny_tickets:tickets.assign' => 'Tickets Assign',
            'app:tiny_tickets:tickets.commentInternal' => 'Tickets Commentinternal',
            'app:tiny_tickets:tickets.create' => 'Tickets Create',
            'app:tiny_tickets:tickets.createOnBehalf' => 'Tickets Createonbehalf',
            'app:tiny_tickets:tickets.update' => 'Tickets Update',
            'app:tiny_tickets:tickets.viewAll' => 'Tickets Viewall',
            'app:tiny_tickets:tickets.viewGroup' => 'Tickets Viewgroup',
            'app:tiny_tickets:views.manage' => 'Views Manage',
            'app:tiny_tickets:vulnerabilities.manage' => 'Vulnerabilities Manage',
            'app:tiny_tickets:vulnerabilities.view' => 'Vulnerabilities View',
            'app:tiny_tickets:workflow.access' => 'Workflow Access',
        ];
        $capabilities = [];
        foreach ($capabilityMap as $capId => $capLabel) {
            $capabilities[] = ['id' => $capId, 'label' => $capLabel, 'description' => 'Tiny Tickets service-desk capability ' . $capId . '.', 'scopeKinds' => $scopes, 'actorKinds' => $actors];
        }
        $roleDefs = [];
            $roleDefs['app:tiny_tickets:change_manager'] = [
                'id' => 'app:tiny_tickets:change_manager', 'label' => 'Change Manager',
                'description' => 'Authorises changes through the approval procedure, manages the change schedule and sees every change in full. Combine with another role for day-to-day work.',
                'capabilities' => ["app:tiny_tickets:approvals.decide", "app:tiny_tickets:approvals.manage", "app:tiny_tickets:approvals.request", "app:tiny_tickets:approvals.view", "app:tiny_tickets:changes.approve", "app:tiny_tickets:changes.manage", "app:tiny_tickets:changes.viewAll", "app:tiny_tickets:contracts.view", "app:tiny_tickets:customers.view", "app:tiny_tickets:improvement.manage", "app:tiny_tickets:improvement.view", "app:tiny_tickets:reports.view", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:sla.access", "app:tiny_tickets:tasks.manage", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:views.manage", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 42, 'color' => 'danger'],
            ];
            $roleDefs['app:tiny_tickets:problem_manager'] = [
                'id' => 'app:tiny_tickets:problem_manager', 'label' => 'Problem Manager',
                'description' => 'Owns the problem process, closes problems and publishes known errors.',
                'capabilities' => ["app:tiny_tickets:approvals.decide", "app:tiny_tickets:approvals.manage", "app:tiny_tickets:approvals.request", "app:tiny_tickets:approvals.view", "app:tiny_tickets:contracts.view", "app:tiny_tickets:customers.view", "app:tiny_tickets:improvement.manage", "app:tiny_tickets:improvement.view", "app:tiny_tickets:problems.close", "app:tiny_tickets:problems.create", "app:tiny_tickets:problems.manage", "app:tiny_tickets:problems.viewAll", "app:tiny_tickets:reports.view", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:sla.access", "app:tiny_tickets:tasks.manage", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:views.manage", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 41, 'color' => 'danger'],
            ];
            $roleDefs['app:tiny_tickets:incident_manager'] = [
                'id' => 'app:tiny_tickets:incident_manager', 'label' => 'Incident Manager',
                'description' => 'Sees every incident in the tenant, declares and commands major incidents, manages configuration items, routing rules and groups, and can review the email outbox.',
                'capabilities' => ["app:tiny_tickets:approvals.decide", "app:tiny_tickets:approvals.manage", "app:tiny_tickets:approvals.request", "app:tiny_tickets:approvals.view", "app:tiny_tickets:assets.manage", "app:tiny_tickets:assets.view", "app:tiny_tickets:changes.viewBasic", "app:tiny_tickets:contracts.view", "app:tiny_tickets:customers.view", "app:tiny_tickets:improvement.manage", "app:tiny_tickets:improvement.view", "app:tiny_tickets:knowledge.access", "app:tiny_tickets:knowledge.create", "app:tiny_tickets:knowledge.manage", "app:tiny_tickets:knowledge.viewAll", "app:tiny_tickets:major_incidents.manage", "app:tiny_tickets:problems.create", "app:tiny_tickets:problems.manage", "app:tiny_tickets:problems.viewAll", "app:tiny_tickets:reports.view", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:service_requests.create", "app:tiny_tickets:service_requests.createOnBehalf", "app:tiny_tickets:service_requests.manage", "app:tiny_tickets:service_requests.viewAll", "app:tiny_tickets:sla.access", "app:tiny_tickets:tasks.manage", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:tickets.assign", "app:tiny_tickets:tickets.commentInternal", "app:tiny_tickets:tickets.create", "app:tiny_tickets:tickets.createOnBehalf", "app:tiny_tickets:tickets.update", "app:tiny_tickets:tickets.viewAll", "app:tiny_tickets:views.manage", "app:tiny_tickets:vulnerabilities.manage", "app:tiny_tickets:vulnerabilities.view", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 40, 'color' => 'info'],
            ];
            $roleDefs['app:tiny_tickets:service_request_manager'] = [
                'id' => 'app:tiny_tickets:service_request_manager', 'label' => 'Service Request Manager',
                'description' => 'Manages the service request catalogue, approves and closes service requests.',
                'capabilities' => ["app:tiny_tickets:approvals.decide", "app:tiny_tickets:approvals.manage", "app:tiny_tickets:approvals.request", "app:tiny_tickets:approvals.view", "app:tiny_tickets:contracts.view", "app:tiny_tickets:customers.view", "app:tiny_tickets:improvement.manage", "app:tiny_tickets:improvement.view", "app:tiny_tickets:reports.view", "app:tiny_tickets:service_catalog.manage", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:service_requests.approve", "app:tiny_tickets:service_requests.create", "app:tiny_tickets:service_requests.createOnBehalf", "app:tiny_tickets:service_requests.manage", "app:tiny_tickets:service_requests.viewAll", "app:tiny_tickets:sla.access", "app:tiny_tickets:tasks.manage", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:views.manage", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 39, 'color' => 'danger'],
            ];
            $roleDefs['app:tiny_tickets:knowledge_manager'] = [
                'id' => 'app:tiny_tickets:knowledge_manager', 'label' => 'Knowledge Manager',
                'description' => 'Owns the knowledge process, reviews, publishes and archives KCS articles.',
                'capabilities' => ["app:tiny_tickets:approvals.view", "app:tiny_tickets:contracts.view", "app:tiny_tickets:customers.view", "app:tiny_tickets:improvement.manage", "app:tiny_tickets:improvement.view", "app:tiny_tickets:knowledge.access", "app:tiny_tickets:knowledge.archive", "app:tiny_tickets:knowledge.create", "app:tiny_tickets:knowledge.manage", "app:tiny_tickets:knowledge.publish", "app:tiny_tickets:knowledge.viewAll", "app:tiny_tickets:reports.view", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:sla.access", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:views.manage", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 38, 'color' => 'danger'],
            ];
            $roleDefs['app:tiny_tickets:change_coordinator'] = [
                'id' => 'app:tiny_tickets:change_coordinator', 'label' => 'Change Coordinator',
                'description' => 'Creates and coordinates changes, submits them for approval and records implementation. Sees every change in full but cannot approve changes.',
                'capabilities' => ["app:tiny_tickets:approvals.request", "app:tiny_tickets:approvals.view", "app:tiny_tickets:changes.manage", "app:tiny_tickets:changes.viewAll", "app:tiny_tickets:contracts.view", "app:tiny_tickets:customers.view", "app:tiny_tickets:improvement.view", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:tasks.manage", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:views.manage", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 36, 'color' => 'primary'],
            ];
            $roleDefs['app:tiny_tickets:problem_coordinator'] = [
                'id' => 'app:tiny_tickets:problem_coordinator', 'label' => 'Problem Coordinator',
                'description' => 'Investigates problems, links incidents/changes/CIs and records workarounds and root causes.',
                'capabilities' => ["app:tiny_tickets:approvals.request", "app:tiny_tickets:approvals.view", "app:tiny_tickets:contracts.view", "app:tiny_tickets:customers.view", "app:tiny_tickets:improvement.view", "app:tiny_tickets:problems.create", "app:tiny_tickets:problems.manage", "app:tiny_tickets:problems.viewAll", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:tasks.manage", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:views.manage", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 35, 'color' => 'primary'],
            ];
            $roleDefs['app:tiny_tickets:service_request_coordinator'] = [
                'id' => 'app:tiny_tickets:service_request_coordinator', 'label' => 'Service Request Coordinator',
                'description' => 'Coordinates service-request queues: starts, assigns and fulfils requests in their support queues.',
                'capabilities' => ["app:tiny_tickets:approvals.request", "app:tiny_tickets:approvals.view", "app:tiny_tickets:contracts.view", "app:tiny_tickets:customers.view", "app:tiny_tickets:improvement.view", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:service_requests.create", "app:tiny_tickets:service_requests.createOnBehalf", "app:tiny_tickets:service_requests.manage", "app:tiny_tickets:service_requests.viewGroup", "app:tiny_tickets:tasks.manage", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:views.manage", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 33, 'color' => 'primary'],
            ];
            $roleDefs['app:tiny_tickets:support_agent'] = [
                'id' => 'app:tiny_tickets:support_agent', 'label' => 'Support Agent',
                'description' => 'Frontline support engineer/agent: works incidents and service requests assigned to them or in their support queues, adds internal/public updates, links CIs and contributes to fulfilment.',
                'capabilities' => ["app:tiny_tickets:approvals.decide", "app:tiny_tickets:approvals.request", "app:tiny_tickets:approvals.view", "app:tiny_tickets:assets.view", "app:tiny_tickets:changes.viewBasic", "app:tiny_tickets:knowledge.access", "app:tiny_tickets:knowledge.viewPublished", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:service_requests.create", "app:tiny_tickets:service_requests.createOnBehalf", "app:tiny_tickets:service_requests.manage", "app:tiny_tickets:service_requests.viewGroup", "app:tiny_tickets:tasks.manage", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:tickets.assign", "app:tiny_tickets:tickets.commentInternal", "app:tiny_tickets:tickets.create", "app:tiny_tickets:tickets.createOnBehalf", "app:tiny_tickets:tickets.update", "app:tiny_tickets:tickets.viewGroup", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 30, 'color' => 'primary', 'authContextPermissions' => ['app:governance:respond', 'app:governance:compliance.access']],
            ];
            $roleDefs['app:tiny_tickets:knowledge_coordinator'] = [
                'id' => 'app:tiny_tickets:knowledge_coordinator', 'label' => 'Knowledge Coordinator',
                'description' => 'Creates and edits knowledge articles and KCS drafts.',
                'capabilities' => ["app:tiny_tickets:knowledge.access", "app:tiny_tickets:knowledge.create", "app:tiny_tickets:knowledge.manage", "app:tiny_tickets:knowledge.viewAll", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:views.manage"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 32, 'color' => 'primary'],
            ];
            $roleDefs['app:tiny_tickets:configuration_manager'] = [
                'id' => 'app:tiny_tickets:configuration_manager', 'label' => 'Configuration Manager',
                'description' => 'Maintains configuration items, services, dependencies, racks/DCIM and CI lifecycle under Service Configuration Management.',
                'capabilities' => ["app:tiny_tickets:approvals.view", "app:tiny_tickets:assets.manage", "app:tiny_tickets:assets.view", "app:tiny_tickets:changes.viewBasic", "app:tiny_tickets:contracts.view", "app:tiny_tickets:customers.view", "app:tiny_tickets:reports.view", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:sla.access", "app:tiny_tickets:tasks.manage", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:views.manage", "app:tiny_tickets:vulnerabilities.manage", "app:tiny_tickets:vulnerabilities.view", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 30, 'color' => 'primary'],
            ];
            $roleDefs['app:tiny_tickets:security_manager'] = [
                'id' => 'app:tiny_tickets:security_manager', 'label' => 'Security Manager',
                'description' => 'Owns vulnerability management: imports external vulnerability data, reviews matched CI findings and tracks exposure across services.',
                'capabilities' => ["app:tiny_tickets:assets.view", "app:tiny_tickets:reports.view", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:sla.access", "app:tiny_tickets:views.manage", "app:tiny_tickets:vulnerabilities.manage", "app:tiny_tickets:vulnerabilities.view"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 31, 'color' => 'danger'],
            ];
            $roleDefs['app:tiny_tickets:data_manager'] = [
                'id' => 'app:tiny_tickets:data_manager', 'label' => 'Data Manager',
                'description' => 'Head of tenant data management: approves or rejects all submitted data-management changes and owns data governance in the Tiny Tickets workspace. No Administration access.',
                'capabilities' => ["app:tiny_tickets:approvals.decide", "app:tiny_tickets:approvals.manage", "app:tiny_tickets:approvals.view", "app:tiny_tickets:contracts.manage", "app:tiny_tickets:contracts.view", "app:tiny_tickets:customers.manage", "app:tiny_tickets:customers.view", "app:tiny_tickets:data.approve", "app:tiny_tickets:data.manage", "app:tiny_tickets:reports.view", "app:tiny_tickets:service_catalog.manage", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:sla.access", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 34, 'color' => 'danger', 'authContextPermissions' => ['core:data.manage', 'core:data.approve']],
            ];
            $roleDefs['app:tiny_tickets:data_admin'] = [
                'id' => 'app:tiny_tickets:data_admin', 'label' => 'Data Administrator',
                'description' => 'Implements and submits all data-management changes (support groups/queues, routing rules, categories, option lists, SLA levels, customers and contracts) for data manager approval.',
                'capabilities' => ["app:tiny_tickets:approvals.request", "app:tiny_tickets:approvals.view", "app:tiny_tickets:contracts.manage", "app:tiny_tickets:contracts.view", "app:tiny_tickets:customers.manage", "app:tiny_tickets:customers.view", "app:tiny_tickets:data.manage", "app:tiny_tickets:service_catalog.manage", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:sla.access", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:views.manage", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 27, 'color' => 'primary', 'authContextPermissions' => ['core:data.manage']],
            ];
            $roleDefs['app:tiny_tickets:incident_coordinator'] = [
                'id' => 'app:tiny_tickets:incident_coordinator', 'label' => 'Incident Coordinator',
                'description' => 'Works on incidents assigned to them or routed to their support queues, coordinates major incident command roles and can view configuration items to relate them to incidents.',
                'capabilities' => ["app:tiny_tickets:approvals.decide", "app:tiny_tickets:approvals.request", "app:tiny_tickets:approvals.view", "app:tiny_tickets:assets.view", "app:tiny_tickets:changes.viewBasic", "app:tiny_tickets:knowledge.access", "app:tiny_tickets:knowledge.viewPublished", "app:tiny_tickets:major_incidents.manage", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:service_requests.create", "app:tiny_tickets:service_requests.viewOwn", "app:tiny_tickets:tasks.manage", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:tickets.assign", "app:tiny_tickets:tickets.commentInternal", "app:tiny_tickets:tickets.create", "app:tiny_tickets:tickets.createOnBehalf", "app:tiny_tickets:tickets.update", "app:tiny_tickets:tickets.viewGroup", "app:tiny_tickets:views.manage", "app:tiny_tickets:vulnerabilities.view", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 26, 'color' => 'success'],
            ];
            $roleDefs['app:tiny_tickets:problem_user'] = [
                'id' => 'app:tiny_tickets:problem_user', 'label' => 'Problem User',
                'description' => 'Creates and follows problem investigations.',
                'capabilities' => ["app:tiny_tickets:approvals.view", "app:tiny_tickets:problems.create", "app:tiny_tickets:problems.viewAll", "app:tiny_tickets:service_desk.access", "app:tiny_tickets:tasks.update", "app:tiny_tickets:tasks.view", "app:tiny_tickets:workflow.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 24, 'color' => 'info'],
            ];
            $roleDefs['app:tiny_tickets:knowledge_user'] = [
                'id' => 'app:tiny_tickets:knowledge_user', 'label' => 'Knowledge User',
                'description' => 'Contributes knowledge articles and views the knowledge base.',
                'capabilities' => ["app:tiny_tickets:knowledge.access", "app:tiny_tickets:knowledge.create", "app:tiny_tickets:knowledge.viewAll", "app:tiny_tickets:service_desk.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 22, 'color' => 'info'],
            ];
            $roleDefs['app:tiny_tickets:ci_discovery'] = [
                'id' => 'app:tiny_tickets:ci_discovery', 'label' => 'CI Discovery',
                'description' => 'Application role for CI discovery/autoregistration tokens. Tokens restrict access to registering new CIs or registering and updating any CI.',
                'capabilities' => ["app:tiny_tickets:ci.register", "app:tiny_tickets:ci.updateAny", "app:tiny_tickets:service_desk.access"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 20, 'color' => 'info'],
            ];
            $roleDefs['app:tiny_tickets:monitoring_ingestor'] = [
                'id' => 'app:tiny_tickets:monitoring_ingestor', 'label' => 'Monitoring Ingestor',
                'description' => 'Application principal for an external monitoring/alert-management tool: creates incidents for qualified alerts, updates or resolves the incidents it reported, and adds internal occurrence notes through the normal incident API. No administration, other-module or tenant-wide read access.',
                'capabilities' => ["app:tiny_tickets:service_desk.access", "app:tiny_tickets:tickets.commentInternal", "app:tiny_tickets:tickets.create", "app:tiny_tickets:tickets.update"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 19, 'color' => 'info'],
            ];
            $roleDefs['app:tiny_tickets:service_requester'] = [
                'id' => 'app:tiny_tickets:service_requester', 'label' => 'Service Requester',
                'description' => 'Self-service user who can report incidents and follow up on their own tickets.',
                'capabilities' => ["app:tiny_tickets:service_desk.access", "app:tiny_tickets:service_requests.create", "app:tiny_tickets:service_requests.viewOwn", "app:tiny_tickets:tickets.create"],
                'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                'metadata' => ['rank' => 10, 'color' => 'secondary', 'authContextPermissions' => ['app:governance:respond.assigned', 'app:governance:compliance.access']],
            ];

        $roleDefs['app:tiny_tickets:notification_admin'] = [
            'id' => 'app:tiny_tickets:notification_admin', 'label' => 'Tiny Tickets notification administrator',
            'description' => 'Derived binding for tenant administrators/delegated mail administrators managing app notification bindings; mail/notification service policy enforces the bounded area.',
            'capabilities' => ['app:tiny_tickets:notification_settings.manage', 'app:tiny_tickets:service_desk.access'],
            'allowedScopes' => ['tenant', 'all_tenants', 'platform', 'global'], 'allowedActorKinds' => ['user', 'service_account'],
            'metadata' => ['assignable' => false, 'rank' => 45, 'color' => 'secondary'],
        ];
        $roleDefs['app:tiny_tickets:tenant_admin'] = [
            'id' => 'app:tiny_tickets:tenant_admin', 'label' => 'Tiny Tickets tenant administrator',
            'description' => 'Derived tenant administrator binding for Tiny Tickets service-desk routes; not directly assignable.',
            'capabilities' => ['app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage', 'app:tiny_tickets:approvals.request', 'app:tiny_tickets:approvals.view', 'app:tiny_tickets:assets.manage', 'app:tiny_tickets:assets.view', 'app:tiny_tickets:changes.viewBasic', 'app:tiny_tickets:contracts.manage', 'app:tiny_tickets:contracts.view', 'app:tiny_tickets:customers.manage', 'app:tiny_tickets:customers.sale_sail.read', 'app:tiny_tickets:customers.sale_sail.transfer', 'app:tiny_tickets:customers.view', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:improvement.manage', 'app:tiny_tickets:improvement.view', 'app:tiny_tickets:knowledge.access', 'app:tiny_tickets:knowledge.archive', 'app:tiny_tickets:knowledge.create', 'app:tiny_tickets:knowledge.manage', 'app:tiny_tickets:knowledge.publish', 'app:tiny_tickets:knowledge.viewAll', 'app:tiny_tickets:major_incidents.manage', 'app:tiny_tickets:notification_settings.manage', 'app:tiny_tickets:problems.close', 'app:tiny_tickets:problems.create', 'app:tiny_tickets:problems.manage', 'app:tiny_tickets:problems.viewAll', 'app:tiny_tickets:reports.view', 'app:tiny_tickets:service_catalog.manage', 'app:tiny_tickets:service_desk.access', 'app:tiny_tickets:service_requests.approve', 'app:tiny_tickets:service_requests.create', 'app:tiny_tickets:service_requests.createOnBehalf', 'app:tiny_tickets:service_requests.manage', 'app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:sla.access', 'app:tiny_tickets:tasks.manage', 'app:tiny_tickets:tasks.update', 'app:tiny_tickets:tasks.view', 'app:tiny_tickets:tickets.assign', 'app:tiny_tickets:tickets.commentInternal', 'app:tiny_tickets:tickets.create', 'app:tiny_tickets:tickets.createOnBehalf', 'app:tiny_tickets:tickets.update', 'app:tiny_tickets:tickets.viewAll', 'app:tiny_tickets:views.manage', 'app:tiny_tickets:vulnerabilities.manage', 'app:tiny_tickets:vulnerabilities.view', 'app:tiny_tickets:workflow.access'],
            'allowedScopes' => ['tenant', 'all_tenants', 'platform', 'global'], 'allowedActorKinds' => ['user', 'service_account'],
            'metadata' => ['assignable' => false, 'rank' => 50, 'color' => 'primary'],
        ];
        $roleDefs['app:tiny_tickets:workflow_partner'] = [
            'id' => 'app:tiny_tickets:workflow_partner', 'label' => 'Tiny Tickets workflow partner',
            'description' => 'Derived role mapping Governance/Skywriter principals to shared tasks and approvals routes; service hooks enforce domain permissions.',
            'capabilities' => ['app:tiny_tickets:service_desk.access', 'app:tiny_tickets:workflow.access', 'app:tiny_tickets:tasks.view', 'app:tiny_tickets:tasks.manage', 'app:tiny_tickets:tasks.update', 'app:tiny_tickets:approvals.view', 'app:tiny_tickets:approvals.request', 'app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage'],
            'allowedScopes' => ['tenant', 'team', 'team_subtree', 'owner', 'resource'], 'allowedActorKinds' => ['user', 'service_account'],
            'metadata' => ['assignable' => false, 'rank' => 15, 'color' => 'secondary'],
        ];
        $rolePacks = [[
            'id' => 'app:tiny_tickets:role_pack.service_desk',
            'label' => 'Tiny Tickets service-desk roles',
            'version' => '2026.12',
            'description' => 'App-owned Tiny Tickets role pack covering requester, support agent, managers/coordinators, knowledge/data/bot roles and derived tenant/workflow administrator mappings.',
            'metadata' => [
                'capabilityRoleMappings' => [
                    'core:master_administrator' => ['roleId' => 'app:tiny_tickets:tenant_admin', 'scopeType' => 'tenant'],
                    'core:tenant_administrator' => ['roleId' => 'app:tiny_tickets:tenant_admin', 'scopeType' => 'tenant'],
                    'core:platform_administrator' => ['roleId' => 'app:tiny_tickets:tenant_admin', 'scopeType' => 'tenant'],
                    'core:delegated_admin' => ['roleId' => 'app:tiny_tickets:notification_admin', 'scopeType' => 'tenant'],
                    'app:governance:manager' => ['roleId' => 'app:tiny_tickets:workflow_partner', 'scopeType' => 'tenant'],
                    'app:governance:risk_manager' => ['roleId' => 'app:tiny_tickets:workflow_partner', 'scopeType' => 'tenant'],
                    'app:governance:reviewer' => ['roleId' => 'app:tiny_tickets:workflow_partner', 'scopeType' => 'tenant'],
                    'app:governance:board' => ['roleId' => 'app:tiny_tickets:workflow_partner', 'scopeType' => 'tenant'],
                    'app:governance:auditor' => ['roleId' => 'app:tiny_tickets:workflow_partner', 'scopeType' => 'tenant'],
                    'app:governance:privacy_officer' => ['roleId' => 'app:tiny_tickets:workflow_partner', 'scopeType' => 'tenant'],
                    'app:skywriter:approver' => ['roleId' => 'app:tiny_tickets:workflow_partner', 'scopeType' => 'tenant'],
                    'app:skywriter:viewer' => ['roleId' => 'app:tiny_tickets:workflow_partner', 'scopeType' => 'tenant'],
                ],
            ],
            'roles' => $roleDefs,
        ]];


        $relationDefs = [
            ['id' => 'app:tiny_tickets:rel.member_teams', 'label' => 'Service-desk member teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:tiny_tickets:rel.manager_teams', 'label' => 'Service-desk manager teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
        ];
        $attributeDefs = [
            ['id' => 'app:tiny_tickets:attr.actor.team_ids', 'label' => 'Service-desk actor teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.member_teams', 'label' => 'Service-desk member teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.manager_teams', 'label' => 'Service-desk managed teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.service_roles', 'label' => 'Active service-desk roles', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.is_staff', 'label' => 'Service-desk staff actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.is_agent', 'label' => 'Service-desk agent actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.is_manager', 'label' => 'Service-desk manager actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.is_requester', 'label' => 'Service-desk requester actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.is_data_manager', 'label' => 'Service-desk data manager actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.workspace.type', 'label' => 'Active service-desk workspace type', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.workspace.id', 'label' => 'Active service-desk workspace id', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.ticket.id', 'label' => 'Active ticket id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.ticket.status', 'label' => 'Active ticket status', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.ticket.priority', 'label' => 'Active ticket priority', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.ticket.group_id', 'label' => 'Active ticket support queue', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.ticket.major_incident', 'label' => 'Active major incident', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.ticket.sla_breached', 'label' => 'Active ticket SLA breached', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.ticket.sla_at_risk', 'label' => 'Active ticket SLA at risk', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.ticket.requester_email', 'label' => 'Active ticket requester email', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.queue.id', 'label' => 'Active support queue id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.workflow.parent_type', 'label' => 'Workflow parent type', 'namespace' => 'workflow', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.workflow.parent_id', 'label' => 'Workflow parent id', 'namespace' => 'workflow', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.approval.status', 'label' => 'Pending approval status', 'namespace' => 'workflow', 'type' => 'string', 'source' => 'context'],
        ];
        $contextProviderDefs = [[
            'id' => 'app:tiny_tickets:context.service_desk', 'label' => 'Service-desk actor/ticket/queue/workflow context', 'source' => 'app',
            'description' => 'Supplies requester/staff/agent/manager/data flags, Service-desk roles, active ticket/queue/workflow/parent/SLA attributes and team relations.',
            'attributes' => array_column($attributeDefs, 'id'),
            'relations' => array_column($relationDefs, 'id'),
        ]];

        $ticketQueryFields = ['id', 'status', 'statuses', 'priority', 'category', 'groupId', 'groupIds', 'assigneeId', 'assetId', 'search', 'openedBy', 'archived', 'from', 'to', 'unassigned', 'sort', 'order', 'limit', 'offset'];
        $ticketFields = $fields(array_merge(['id', 'tenantId', 'number', 'reference', 'title', 'description', 'type', 'status', 'priority', 'category', 'channel', 'groupId', 'groupIdLabel', 'assigneeId', 'assigneeName', 'reportedById', 'requester' => $json, 'requesterName', 'requesterEmail', 'requesterPhone', 'requesterLocation', 'requesterJobTitle', 'assetIds' => $json, 'assets' => $json, 'majorIncident', 'majorStatus', 'incidentCommanderId', 'commsLeadId', 'scribeId', 'sla' => $json, 'slaState' => $json, 'comments' => $json, 'events' => $json, 'timeline' => $json, 'attachments' => $json, 'linkedKnowledge' => $json, 'knowledgeArticles' => $json, 'knowledgeArticleIds' => $json, 'access' => $json, 'permissions' => $json, 'allowedTransitions' => $json, 'archived', 'version' => ['type' => 'integer'], 'createdAt', 'updatedAt', 'resolvedAt', 'closedAt', 'resolutionCode', 'resolutionNotes', 'dashboard' => $json, 'stats' => $json, 'recent' => $json, 'attention' => $json, 'myOpen' => $json, 'majorIncidents' => $json, 'panel' => $json], $ticketQueryFields));
        $majorFields = $fields(array_merge(['id', 'ticketId', 'status', 'majorStatus', 'majorIncident', 'incidentCommanderId', 'commsLeadId', 'scribeId', 'stakeholderSummary', 'nextUpdateDueAt', 'updates' => $json, 'children' => $json, 'events' => $json, 'permissions' => $json, 'access' => $json], ['id', 'status']));
        $taskFields = $fields(['id', 'tenantId', 'parentType', 'parentId', 'parent' => $json, 'title', 'description', 'status', 'priority', 'assigneeId', 'assigneeName', 'groupId', 'groupIdLabel', 'dueAt', 'completedAt', 'completedById', 'completedByName', 'checklist' => $json, 'events' => $json, 'permissions' => $json, 'access' => $json, 'tasks' => $json, 'task' => $json, 'total' => ['type' => 'integer'], 'search', 'sort', 'order', 'limit', 'offset', 'createdAt', 'updatedAt']);
        $approvalFields = $fields(['id', 'tenantId', 'parentType', 'parentId', 'parent' => $json, 'chainName', 'title', 'mode', 'status', 'requestedById', 'requestedByName', 'requestedAt', 'dueAt', 'steps' => $json, 'events' => $json, 'approval' => $json, 'approvals' => $json, 'permissions' => $json, 'access' => $json, 'total' => ['type' => 'integer'], 'decisionNote', 'search', 'sort', 'order', 'limit', 'offset', 'createdAt', 'updatedAt']);
        $catalogFields = $fields(['id', 'tenantId', 'code', 'name', 'description', 'category', 'visibility', 'active', 'ownerId', 'ownerName', 'cost', 'currency', 'billingModel', 'pricing' => $json, 'formFields' => $json, 'eligibility' => $json, 'approvalRequired', 'approverType', 'approvalThresholdCost', 'supportGroupId', 'defaultPriority', 'version' => ['type' => 'integer'], 'items' => $json, 'permissions' => $json, 'access' => $json, 'manage', 'location', 'organisationId', 'contractId', 'ciId', 'search']);
        $requestFields = $fields(['id', 'tenantId', 'reference', 'title', 'description', 'status', 'priority', 'category', 'catalogItem', 'catalogueItemId', 'catalogueItemName', 'catalogueItemVersion' => ['type' => 'integer'], 'requestedById', 'requesterName', 'requesterEmail', 'supportGroupId', 'supportGroupName', 'assigneeId', 'assigneeName', 'assetIds' => $json, 'assets' => $json, 'catalog' => $json, 'items' => $json, 'rows' => $json, 'counts' => $json, 'total' => ['type' => 'integer'], 'type', 'version' => ['type' => 'integer'], 'events' => $json, 'attachments' => $json, 'sla' => $json, 'access' => $json, 'permissions' => $json, 'formData' => $json, 'catalogueSnapshot' => $json, 'createdAt', 'updatedAt', 'fulfilledAt', 'archived', 'table', 'openedBy', 'search', 'sort', 'order', 'limit', 'offset']);
        $queueFields = $fields(['id', 'tenantId', 'name', 'code', 'description', 'active', 'routingStrategy', 'mailAccountId', 'inboundEnabled', 'memberCount' => ['type' => 'integer'], 'queues' => $json, 'mailAccounts' => $json, 'routingStrategies' => $json, 'permissions' => $json, 'queue' => $json]);
        $routingFields = $fields(['id', 'tenantId', 'name', 'description', 'order' => ['type' => 'integer'], 'active', 'match', 'category', 'priority', 'channel', 'keywords' => $json, 'groupId', 'groupName', 'strategy', 'strategyLabel', 'rows' => $json, 'total' => ['type' => 'integer'], 'deleted', 'rule' => $json, 'preview' => $json]);
        $slaLevelFields = $fields(['id', 'tenantId', 'name', 'criticality', 'environment', 'responseMinutes' => ['type' => 'integer'], 'resolutionMinutes' => ['type' => 'integer'], 'availabilityTarget', 'levels' => $json, 'updatedAt']);
        $slaCalendarFields = $fields(['id', 'tenantId', 'name', 'timezone', 'is24x7', 'isDefault', 'active', 'intervals' => $json, 'holidays' => $json, 'supportGroupIds' => $json, 'assetIds' => $json, 'contractIds' => $json, 'items' => $json, 'deleted', 'activeOnly']);
        $slaPolicyFields = $fields(['id', 'tenantId', 'incidentPauseStatuses' => $json, 'requestPauseStatuses' => $json, 'changePauseStatuses' => $json, 'nearBreachPercent' => ['type' => 'integer'], 'requestResponseMinutes' => $json, 'requestFulfilmentMinutes' => $json, 'changeImplementationMinutes' => $json, 'alerts' => $json, 'counts' => $json, 'total' => ['type' => 'integer'], 'items' => $json, 'limit', 'offset', 'search', 'sort', 'order']);
        $profileFields = $fields(['id', 'tenantId', 'ciNumber', 'name', 'type', 'description', 'criticality', 'environment', 'ownerId', 'ownerName', 'supportGroupId', 'supportGroupName', 'serviceHours', 'availabilityTarget', 'lifecycleStatus', 'access' => $json, 'permissions' => $json, 'items' => $json, 'rows' => $json, 'total' => ['type' => 'integer'], 'service' => $json, 'commitments' => $json, 'health' => $json, 'counts' => $json, 'satisfaction' => $json, 'kcs' => $json, 'dependencies' => $json, 'risks' => $json, 'vulnerabilities' => $json, 'backlog' => $json, 'recent' => $json, 'improvementActions' => $json, 'metrics' => $json, 'serviceHealth' => $json, 'workload' => $json, 'priorityIncidents' => $json, 'activeChanges' => $json, 'scope' => $json]);
        $knowledgeFields = $fields(['id', 'tenantId', 'reference', 'title', 'summary', 'description', 'body', 'category', 'tags' => $json, 'status', 'audience', 'authorId', 'authorName', 'ownerId', 'ownerName', 'assetIds' => $json, 'assets' => $json, 'archivedAt', 'publishedAt', 'reviewIntervalDays' => ['type' => 'integer'], 'reviewDueAt', 'lastReviewedAt', 'helpfulCount' => ['type' => 'integer'], 'notHelpfulCount' => ['type' => 'integer'], 'version' => ['type' => 'integer'], 'versions' => $json, 'feedback' => $json, 'feedbackSummary' => $json, 'myFeedback' => $json, 'linkedIncidentCount' => ['type' => 'integer'], 'events' => $json, 'access' => $json, 'permissions' => $json, 'items' => $json, 'counts' => $json, 'suggestions' => $json, 'article' => $json, 'canRate' => ['type' => 'boolean'], 'search', 'reviewStatus', 'tag', 'assetId', 'mine', 'query', 'subcategory', 'ticketId', 'tagsQuery' => $json, 'assetIdsQuery' => $json, 'limit', 'offset', 'sort', 'order', 'createdAt', 'updatedAt']);
        $viewFields = $fields(['id', 'tenantId', 'ownerId', 'ownerName', 'name', 'description', 'icon', 'visibility', 'isDefault', 'isPersonalDefault', 'sections' => $json, 'views' => $json, 'defaultViewId', 'sharedDefaultViewId', 'view' => $json, 'results' => $json, 'sectionsResults' => $json, 'total' => ['type' => 'integer'], 'deleted', 'default']);
        $attachmentFields = $fields(['id', 'tenantId', 'entityType', 'entityId', 'filename', 'mime', 'extension', 'sizeBytes' => ['type' => 'integer'], 'description', 'uploadedById', 'uploadedByName', 'uploadedAt', 'scanStatus', 'scanError', 'canDelete', 'access' => $json, 'items' => $json, 'attachments' => $json, 'audit' => $json, 'total' => ['type' => 'integer'], 'deleted', 'action', 'search', 'limit', 'offset', 'sort', 'order', 'createdAt']);

        $objects = [
            [
                'id' => $objectId('ticket'), 'label' => 'Incident', 'icon' => 'bi-ticket-perforated-fill', 'scope' => 'tenant',
                'description' => 'Service-desk incident with timeline, comments, SLA, attachments, knowledge links and major-incident command.',
                'fields' => $ticketFields, 'metadata' => ['target' => 'provider', 'treeRoot' => true],
                'methods' => [
                    $method($objectId('ticket'), 'browse', 'GET', '/api/tickets', 'app:tiny_tickets:service_desk.access', 'ticket.browse', ['query' => $query(['status' => 'status', 'statuses' => 'statuses', 'priority' => 'priority', 'category' => 'category', 'groupId' => 'groupId', 'groupIds' => 'groupIds', 'assigneeId' => 'assigneeId', 'assetId' => 'assetId', 'openedBy' => 'openedBy', 'archived' => 'archived', 'from' => 'from', 'to' => 'to', 'unassigned' => 'unassigned'], ['search'], ['updatedAt', 'createdAt', 'priority', 'status', 'number', 'reference'], 'updatedAt', 'desc', 25, 100)]),
                    $method($objectId('ticket'), 'dashboard', 'GET', '/api/tickets/dashboard', 'app:tiny_tickets:service_desk.access', 'ticket.dashboard'),
                    $method($objectId('ticket'), 'create', 'POST', '/api/tickets', 'app:tiny_tickets:tickets.create', 'ticket.create'),
                    $method($objectId('ticket'), 'read', 'GET', '/api/tickets/{id}', 'app:tiny_tickets:service_desk.access', 'ticket.read'),
                    $method($objectId('ticket'), 'update', 'PATCH', '/api/tickets/{id}', 'app:tiny_tickets:tickets.update', 'ticket.update'),
                    $method($objectId('ticket'), 'comment', 'POST', '/api/tickets/{id}/comments', 'app:tiny_tickets:service_desk.access', 'ticket.comment'),
                ],
            ],
            [
                'id' => $objectId('major_incident'), 'label' => 'Major incident command', 'icon' => 'bi-broadcast', 'scope' => 'tenant',
                'parent' => $objectId('ticket'),
                'description' => 'Major-incident declaration, command roles, stakeholder updates and linked children.',
                'fields' => $majorFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('major_incident'), 'panel', 'GET', '/api/tickets/{id}/major-incident', 'app:tiny_tickets:service_desk.access', 'major.panel'),
                    $method($objectId('major_incident'), 'declare', 'POST', '/api/tickets/{id}/major-incident/declare', 'app:tiny_tickets:major_incidents.manage', 'major.declare'),
                    $method($objectId('major_incident'), 'undeclare', 'POST', '/api/tickets/{id}/major-incident/undeclare', 'app:tiny_tickets:major_incidents.manage', 'major.undeclare'),
                    $method($objectId('major_incident'), 'update', 'PATCH', '/api/tickets/{id}/major-incident', 'app:tiny_tickets:major_incidents.manage', 'major.update'),
                    $method($objectId('major_incident'), 'add_update', 'POST', '/api/tickets/{id}/major-incident/updates', 'app:tiny_tickets:service_desk.access', 'major.add_update'),
                    $method($objectId('major_incident'), 'link_child', 'POST', '/api/tickets/{id}/major-incident/children', 'app:tiny_tickets:major_incidents.manage', 'major.link_child'),
                    $method($objectId('major_incident'), 'unlink_child', 'DELETE', '/api/tickets/{id}/major-incident/children/{childId}', 'app:tiny_tickets:major_incidents.manage', 'major.unlink_child'),
                ],
            ],
            [
                'id' => $objectId('task'), 'label' => 'Task', 'icon' => 'bi-check2-square', 'scope' => 'tenant',
                'description' => 'Shared workflow task/checklist attached to incidents, changes, requests, PIRs and governance records.',
                'fields' => $taskFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('task'), 'browse', 'GET', '/api/tasks', 'app:tiny_tickets:workflow.access', 'task.list', ['query' => $query(['parentType' => 'parentType', 'parentId' => 'parentId', 'status' => 'status', 'assigneeId' => 'assigneeId', 'groupId' => 'groupId'], [], ['updatedAt', 'dueAt', 'status', 'priority'], 'updatedAt', 'desc', 25, 100)]),
                    $method($objectId('task'), 'create', 'POST', '/api/tasks', 'app:tiny_tickets:tasks.manage', 'task.create'),
                    $method($objectId('task'), 'read', 'GET', '/api/tasks/{id}', 'app:tiny_tickets:workflow.access', 'task.show'),
                    $method($objectId('task'), 'update', 'PATCH', '/api/tasks/{id}', 'app:tiny_tickets:tasks.update', 'task.update'),
                    $method($objectId('task'), 'complete', 'POST', '/api/tasks/{id}/complete', 'app:tiny_tickets:tasks.update', 'task.complete'),
                    $method($objectId('task'), 'delete', 'DELETE', '/api/tasks/{id}', 'app:tiny_tickets:tasks.manage', 'task.delete'),
                ],
            ],
            [
                'id' => $objectId('approval'), 'label' => 'Approval request', 'icon' => 'bi-person-check', 'scope' => 'tenant',
                'description' => 'Shared declarative single/all/any/ordered approval chain with four-eyes decisions.',
                'fields' => $approvalFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('approval'), 'browse', 'GET', '/api/approvals', 'app:tiny_tickets:workflow.access', 'approval.list', ['query' => $query(['parentType' => 'parentType', 'parentId' => 'parentId', 'status' => 'status'], [], ['updatedAt', 'createdAt', 'dueAt', 'status'], 'updatedAt', 'desc', 25, 100)]),
                    $method($objectId('approval'), 'create', 'POST', '/api/approvals', 'app:tiny_tickets:approvals.request', 'approval.create'),
                    $method($objectId('approval'), 'read', 'GET', '/api/approvals/{id}', 'app:tiny_tickets:workflow.access', 'approval.show'),
                    $method($objectId('approval'), 'decide', 'POST', '/api/approvals/{id}/decide', 'app:tiny_tickets:workflow.access', 'approval.decide'),
                    $method($objectId('approval'), 'cancel', 'POST', '/api/approvals/{id}/cancel', 'app:tiny_tickets:workflow.access', 'approval.cancel'),
                ],
            ],
            [
                'id' => $objectId('service_request'), 'label' => 'Service request', 'icon' => 'bi-cart-check', 'scope' => 'tenant',
                'description' => 'Service catalogue request with approvals, fulfilment hooks, attachments, SLA and scoped visibility.',
                'fields' => $requestFields, 'metadata' => ['target' => 'provider', 'treeRoot' => true],
                'methods' => [
                    $method($objectId('service_request'), 'browse', 'GET', '/api/service-requests', 'app:tiny_tickets:service_desk.access', 'service_request.list', ['query' => $query(['openedBy' => 'openedBy', 'supportGroupId' => 'supportGroupId', 'table' => 'table', 'status' => 'status', 'priority' => 'priority'], ['search'], ['reference', 'title', 'status', 'priority', 'updatedAt', 'createdAt', 'requesterName'], 'createdAt', 'desc', 25, 100)]),
                    $method($objectId('service_request'), 'create', 'POST', '/api/service-requests', 'app:tiny_tickets:service_requests.create', 'service_request.create'),
                    $method($objectId('service_request'), 'read', 'GET', '/api/service-requests/{id}', 'app:tiny_tickets:service_desk.access', 'service_request.read'),
                    $method($objectId('service_request'), 'action', 'POST', '/api/service-requests/{id}/action', 'app:tiny_tickets:service_desk.access', 'service_request.action'),
                ],
            ],
            [
                'id' => $objectId('service_catalog_item'), 'label' => 'Service catalogue item', 'icon' => 'bi-box-seam', 'scope' => 'tenant',
                'description' => 'Versioned service catalogue offering with request form, eligibility, pricing and fulfilment metadata.',
                'fields' => $catalogFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('service_catalog_item'), 'browse', 'GET', '/api/service-catalog', 'app:tiny_tickets:service_desk.access', 'catalog.list', ['query' => $query(['manage' => 'manage', 'location' => 'location', 'organisationId' => 'organisationId', 'contractId' => 'contractId', 'ciId' => 'ciId'], ['search'], ['name', 'code', 'category'], 'name', 'asc', 50, 100)]),
                    $method($objectId('service_catalog_item'), 'read', 'GET', '/api/service-catalog/{id}', 'app:tiny_tickets:service_desk.access', 'catalog.show'),
                    $method($objectId('service_catalog_item'), 'create', 'POST', '/api/service-catalog', 'app:tiny_tickets:service_catalog.manage', 'catalog.create'),
                    $method($objectId('service_catalog_item'), 'update', 'PATCH', '/api/service-catalog/{id}', 'app:tiny_tickets:service_catalog.manage', 'catalog.update'),
                    $method($objectId('service_catalog_item'), 'deactivate', 'DELETE', '/api/service-catalog/{id}', 'app:tiny_tickets:service_catalog.manage', 'catalog.deactivate'),
                ],
            ],
            [
                'id' => $objectId('support_queue'), 'label' => 'Support queue', 'icon' => 'bi-inboxes-fill', 'scope' => 'tenant',
                'description' => 'Support queue routing strategy, members and linked inbound mail account.',
                'fields' => $queueFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('support_queue'), 'browse', 'GET', '/api/support-queues', 'app:tiny_tickets:data.manage', 'support_queue.list'),
                    $method($objectId('support_queue'), 'update', 'PATCH', '/api/support-queues/{id}', 'app:tiny_tickets:data.manage', 'support_queue.update'),
                ],
            ],
            [
                'id' => $objectId('routing_rule'), 'label' => 'Routing rule', 'icon' => 'bi-signpost-split-fill', 'scope' => 'tenant',
                'description' => 'Ordered incident-routing condition and target assignment rule.',
                'fields' => $routingFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('routing_rule'), 'browse', 'GET', '/api/routing-rules', 'app:tiny_tickets:data.manage', 'routing_rule.list'),
                    $method($objectId('routing_rule'), 'create', 'POST', '/api/routing-rules', 'app:tiny_tickets:data.manage', 'routing_rule.create'),
                    $method($objectId('routing_rule'), 'test', 'POST', '/api/routing-rules/test', 'app:tiny_tickets:data.manage', 'routing_rule.test', ['mutating' => false]),
                    $method($objectId('routing_rule'), 'update', 'PATCH', '/api/routing-rules/{id}', 'app:tiny_tickets:data.manage', 'routing_rule.update'),
                    $method($objectId('routing_rule'), 'delete', 'DELETE', '/api/routing-rules/{id}', 'app:tiny_tickets:data.manage', 'routing_rule.delete'),
                ],
            ],
            [
                'id' => $objectId('sla_level'), 'label' => 'SLA level', 'icon' => 'bi-speedometer2', 'scope' => 'tenant',
                'description' => 'Criticality x environment response/resolution and availability target.',
                'fields' => $slaLevelFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('sla_level'), 'browse', 'GET', '/api/sla-levels', 'app:tiny_tickets:sla.access', 'sla_level.list'),
                    $method($objectId('sla_level'), 'update', 'PATCH', '/api/sla-levels/{id}', 'app:tiny_tickets:data.manage', 'sla_level.update'),
                ],
            ],
            [
                'id' => $objectId('sla_calendar'), 'label' => 'SLA calendar', 'icon' => 'bi-calendar-week', 'scope' => 'tenant',
                'description' => 'Business calendar with working intervals, holidays and CI/group/contract applicability.',
                'fields' => $slaCalendarFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('sla_calendar'), 'browse', 'GET', '/api/sla-calendars', 'app:tiny_tickets:sla.access', 'sla_calendar.list', ['query' => $query(['activeOnly' => 'activeOnly'], [], [], null, 'asc', 50, 100)]),
                    $method($objectId('sla_calendar'), 'create', 'POST', '/api/sla-calendars', 'app:tiny_tickets:data.manage', 'sla_calendar.create'),
                    $method($objectId('sla_calendar'), 'update', 'PATCH', '/api/sla-calendars/{id}', 'app:tiny_tickets:data.manage', 'sla_calendar.update'),
                    $method($objectId('sla_calendar'), 'delete', 'DELETE', '/api/sla-calendars/{id}', 'app:tiny_tickets:data.manage', 'sla_calendar.delete'),
                ],
            ],
            [
                'id' => $objectId('sla_policy'), 'label' => 'SLA policy', 'icon' => 'bi-sliders', 'scope' => 'tenant',
                'description' => 'Tenant SLA pause statuses, near-breach threshold and response/fulfilment/change targets.',
                'fields' => $slaPolicyFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('sla_policy'), 'read', 'GET', '/api/sla-policy', 'app:tiny_tickets:sla.access', 'sla_policy.read'),
                    $method($objectId('sla_policy'), 'update', 'PATCH', '/api/sla-policy', 'app:tiny_tickets:data.manage', 'sla_policy.update'),
                ],
            ],
            [
                'id' => $objectId('sla_alert'), 'label' => 'SLA alert', 'icon' => 'bi-bell', 'scope' => 'tenant',
                'description' => 'Near-breach and breach alert issued for an incident, service request or change SLA clock.',
                'fields' => $slaPolicyFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('sla_alert'), 'browse', 'GET', '/api/sla-alerts', 'app:tiny_tickets:sla.access', 'sla_alert.list', ['query' => $query([], [], [], null, 'desc', 200, 500)]),
                ],
            ],
            [
                'id' => $objectId('service_profile'), 'label' => 'Service profile', 'icon' => 'bi-diagram-3', 'scope' => 'tenant',
                'description' => 'Live service-centric governance profile and operations rollup.',
                'fields' => $profileFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('service_profile'), 'browse', 'GET', '/api/services', 'app:tiny_tickets:service_desk.access', 'service_profile.list'),
                    $method($objectId('service_profile'), 'read', 'GET', '/api/services/{id}/profile', 'app:tiny_tickets:service_desk.access', 'service_profile.read'),
                ],
            ],
            [
                'id' => $objectId('operations_dashboard'), 'label' => 'Operations dashboard', 'icon' => 'bi-grid-1x2-fill', 'scope' => 'tenant',
                'description' => 'Cross-service operations dashboard with incident priorities, workload, active changes and risks.',
                'fields' => $profileFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('operations_dashboard'), 'read', 'GET', '/api/operations/dashboard', 'app:tiny_tickets:service_desk.access', 'operations.dashboard'),
                ],
            ],
            [
                'id' => $objectId('knowledge_article'), 'label' => 'Knowledge article', 'icon' => 'bi-journal-bookmark', 'scope' => 'tenant',
                'description' => 'KCS article with audience, versions, feedback and resolution suggestions.',
                'fields' => $knowledgeFields, 'metadata' => ['target' => 'provider', 'treeRoot' => true],
                'methods' => [
                    $method($objectId('knowledge_article'), 'browse', 'GET', '/api/knowledge', 'app:tiny_tickets:knowledge.access', 'knowledge.list', ['query' => $query(['search' => 'search', 'status' => 'status', 'category' => 'category', 'audience' => 'audience', 'tag' => 'tag', 'assetId' => 'assetId', 'reviewStatus' => 'reviewStatus', 'mine' => 'mine'], ['search'], ['updatedAt', 'createdAt', 'reference', 'title', 'status'], 'updatedAt', 'desc', 50, 100)]),
                    $method($objectId('knowledge_article'), 'suggestions', 'GET', '/api/knowledge/suggestions', 'app:tiny_tickets:knowledge.access', 'knowledge.suggestions', ['query' => $query(['query' => 'query', 'title' => 'title', 'description' => 'description', 'category' => 'category', 'subcategory' => 'subcategory', 'ticketId' => 'ticketId', 'assetIds' => ['field' => 'assetId', 'operators' => ['eq', 'in']], 'tags' => ['field' => 'tag', 'operators' => ['eq', 'in']]], [], [], null, 'desc', 5, 20)]),
                    $method($objectId('knowledge_article'), 'create', 'POST', '/api/knowledge', 'app:tiny_tickets:knowledge.create', 'knowledge.create'),
                    $method($objectId('knowledge_article'), 'read', 'GET', '/api/knowledge/{id}', 'app:tiny_tickets:knowledge.access', 'knowledge.show'),
                    $method($objectId('knowledge_article'), 'update', 'PATCH', '/api/knowledge/{id}', 'app:tiny_tickets:knowledge.create', 'knowledge.update'),
                    $method($objectId('knowledge_article'), 'action', 'POST', '/api/knowledge/{id}/action', 'app:tiny_tickets:knowledge.create', 'knowledge.action'),
                    $method($objectId('knowledge_article'), 'feedback_read', 'GET', '/api/knowledge/{id}/feedback', 'app:tiny_tickets:knowledge.access', 'knowledge.feedback_get'),
                    $method($objectId('knowledge_article'), 'feedback_submit', 'POST', '/api/knowledge/{id}/feedback', 'app:tiny_tickets:knowledge.access', 'knowledge.feedback_post'),
                    $method($objectId('knowledge_article'), 'versions', 'GET', '/api/knowledge/{id}/versions', 'app:tiny_tickets:knowledge.access', 'knowledge.versions'),
                    $method($objectId('knowledge_article'), 'restore_version', 'POST', '/api/knowledge/{id}/versions/{version}/restore', 'app:tiny_tickets:knowledge.create', 'knowledge.restore_version'),
                ],
            ],
            [
                'id' => $objectId('saved_view'), 'label' => 'Saved view', 'icon' => 'bi-collection', 'scope' => 'tenant',
                'description' => 'Saved cross-entity search profile with shared/private visibility and personal default.',
                'fields' => $viewFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('saved_view'), 'browse', 'GET', '/api/views', 'app:tiny_tickets:service_desk.access', 'view.list'),
                    $method($objectId('saved_view'), 'create', 'POST', '/api/views', 'app:tiny_tickets:views.manage', 'view.create'),
                    $method($objectId('saved_view'), 'results', 'GET', '/api/views/{id}/results', 'app:tiny_tickets:service_desk.access', 'view.results'),
                    $method($objectId('saved_view'), 'set_default', 'POST', '/api/views/{id}/default', 'app:tiny_tickets:views.manage', 'view.set_default'),
                    $method($objectId('saved_view'), 'read', 'GET', '/api/views/{id}', 'app:tiny_tickets:service_desk.access', 'view.show'),
                    $method($objectId('saved_view'), 'update', 'PATCH', '/api/views/{id}', 'app:tiny_tickets:views.manage', 'view.update'),
                    $method($objectId('saved_view'), 'delete', 'DELETE', '/api/views/{id}', 'app:tiny_tickets:views.manage', 'view.delete'),
                ],
            ],
            [
                'id' => $objectId('attachment'), 'label' => 'Attachment', 'icon' => 'bi-paperclip', 'scope' => 'tenant',
                'description' => 'Allow-listed attachment linked to incidents, requests, changes, problems, knowledge and CIs.',
                'fields' => $attachmentFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('attachment'), 'browse', 'GET', '/api/attachments', 'app:tiny_tickets:service_desk.access', 'attachment.list', ['query' => $query(['entityType' => 'entityType', 'entityId' => 'entityId'], [], [], null, 'desc', 100, 200)]),
                    $method($objectId('attachment'), 'audit', 'GET', '/api/attachments/audit', 'app:tiny_tickets:service_desk.access', 'attachment.audit', ['query' => $query(['entityType' => 'entityType', 'entityId' => 'entityId', 'action' => 'action'], ['search'], ['createdAt', 'action', 'filename'], 'createdAt', 'desc', 100, 200)]),
                    $method($objectId('attachment'), 'upload', 'POST', '/api/attachments', 'app:tiny_tickets:service_desk.access', 'attachment.upload'),
                    $method($objectId('attachment'), 'download', 'GET', '/api/attachments/{id}/download', 'app:tiny_tickets:service_desk.access', 'attachment.download'),
                    $method($objectId('attachment'), 'delete', 'DELETE', '/api/attachments/{id}', 'app:tiny_tickets:service_desk.access', 'attachment.delete'),
                ],
            ],
        ];

        $routes = [];
        $route = static function (string $id, string $httpMethod, string $path) use (&$routes, $routeHandler): void {
            $routes[] = [
                'id' => 'app:tiny_tickets:route.' . $id,
                'httpMethod' => $httpMethod,
                'path' => $path,
                'classification' => 'public',
                'handler' => $routeHandler($id),
                'description' => 'Public tokenised knowledge helpfulness feedback endpoint.',
                'metadata' => ['public' => true],
            ];
        };
        $route('knowledge_feedback_view', 'GET', '/api/public/knowledge-feedback/{token}');
        $route('knowledge_feedback_submit', 'POST', '/api/public/knowledge-feedback/{token}');

        $screen = static function (string $id, string $object, string $kind, string $title, string $subtitle, array $metadata, array $extra = []): array {
            return array_merge(['id' => 'app:tiny_tickets:screen.' . $id, 'object' => $object, 'kind' => $kind, 'title' => $title, 'subtitle' => $subtitle, 'metadata' => $metadata], $extra);
        };
        $nav = static fn (string $group, string $key, string $label, string $icon, int $order): array => [
            'group' => $group, 'key' => $key, 'label' => $label, 'icon' => $icon, 'order' => $order,
        ];
        $slot = static fn (string $id, string $component, string $label): array => [
            'id' => $id, 'region' => 'main', 'component' => $component, 'kind' => 'custom', 'label' => $label, 'metadata' => [],
        ];
        $screens = [
            $screen('dashboard', $objectId('ticket'), 'custom', 'Dashboard', 'Incident desk overview, SLA attention and recent activity', [
                'route' => '/dashboard', 'operation' => 'dashboard',
                'nav' => $nav('service_desk', 'dashboard', 'Dashboard', 'bi-grid-1x2-fill', 10),
            ], ['slots' => [$slot('tiny_tickets_dashboard_page', 'tiny-tickets-dashboard', 'Tiny Tickets dashboard')]]),
            $screen('tickets', $objectId('ticket'), 'custom', 'Incidents', 'Search, filter and assign service-desk incidents', [
                'route' => '/tickets', 'operation' => 'browse',
                'nav' => $nav('service_desk', 'tickets', 'Incidents', 'bi-ticket-perforated-fill', 20),
            ], ['slots' => [$slot('tiny_tickets_tickets_page', 'tiny-tickets-tickets', 'Tiny Tickets incident list')]]),
            $screen('ticket_new', $objectId('ticket'), 'custom', 'New incident', 'Report an incident with requester, CI and knowledge suggestions', [
                'route' => '/tickets/new', 'operation' => 'create',
            ], ['slots' => [$slot('tiny_tickets_ticket_new_page', 'tiny-tickets-ticket-new', 'Tiny Tickets new incident')]]),
            $screen('ticket_detail', $objectId('ticket'), 'custom', 'Incident', 'Incident timeline, comments, SLA, attachments, tasks, approvals and major-incident command', [
                'route' => '/tickets/:id', 'operation' => 'read',
            ], ['slots' => [$slot('tiny_tickets_ticket_detail_page', 'tiny-tickets-ticket-detail', 'Tiny Tickets incident detail')]]),
            $screen('views', $objectId('saved_view'), 'custom', 'Views', 'Saved cross-entity search profiles', [
                'route' => '/views', 'operation' => 'browse',
                'nav' => $nav('service_desk', 'views', 'Views', 'bi-collection', 15),
            ], ['slots' => [$slot('tiny_tickets_views_page', 'tiny-tickets-views', 'Tiny Tickets saved views')]]),
            $screen('service_requests', $objectId('service_request'), 'custom', 'Service requests', 'Service catalogue requests, approvals and fulfilment', [
                'route' => '/service-requests', 'operation' => 'browse',
                'nav' => $nav('service_desk', 'service_requests', 'Service requests', 'bi-cart-check', 50),
            ], ['slots' => [$slot('tiny_tickets_service_requests_page', 'tiny-tickets-service-requests', 'Tiny Tickets service requests')]]),
            $screen('knowledge', $objectId('knowledge_article'), 'custom', 'Knowledge', 'KCS knowledge articles, feedback and review lifecycle', [
                'route' => '/knowledge', 'operation' => 'browse',
                'nav' => $nav('service_desk', 'knowledge', 'Knowledge', 'bi-journal-bookmark', 60),
            ], ['slots' => [$slot('tiny_tickets_knowledge_page', 'tiny-tickets-knowledge', 'Tiny Tickets knowledge')]]),
            $screen('routing_rules', $objectId('routing_rule'), 'custom', 'Routing rules', 'Ordered incident routing conditions and test previews', [
                'route' => '/data/routing', 'operation' => 'browse',
                'nav' => $nav('data', 'routing_rules', 'Routing rules', 'bi-signpost-split-fill', 20),
            ], ['slots' => [$slot('tiny_tickets_routing_page', 'tiny-tickets-routing', 'Tiny Tickets routing rules')]]),
            $screen('support_queues', $objectId('support_queue'), 'custom', 'Support queues', 'Support queue routing strategy, members and inbound mail bindings', [
                'route' => '/data/support-queues', 'operation' => 'browse',
                'nav' => $nav('data', 'support_queues', 'Support queues', 'bi-inboxes-fill', 30),
            ], ['slots' => [$slot('tiny_tickets_support_queues_page', 'tiny-tickets-support-queues', 'Tiny Tickets support queues')]]),
            $screen('sla', $objectId('sla_policy'), 'custom', 'SLA & calendars', 'SLA levels, business calendars, policy and alerts', [
                'route' => '/sla', 'operation' => 'read',
                'nav' => $nav('service_management', 'sla', 'SLA & calendars', 'bi-hourglass-split', 45),
            ], ['slots' => [$slot('tiny_tickets_sla_page', 'tiny-tickets-sla', 'Tiny Tickets SLA')]]),
            $screen('services', $objectId('service_profile'), 'custom', 'Services', 'Service governance profiles and live health rollups', [
                'route' => '/services', 'operation' => 'browse',
                'nav' => $nav('service_management', 'services', 'Services', 'bi-diagram-3', 40),
            ], ['slots' => [$slot('tiny_tickets_services_page', 'tiny-tickets-services', 'Tiny Tickets services')]]),
            $screen('service_profile', $objectId('service_profile'), 'custom', 'Service profile', 'Service commitments, health, risks, dependencies and linked actions', [
                'route' => '/services/:id', 'operation' => 'read',
            ], ['slots' => [$slot('tiny_tickets_service_profile_page', 'tiny-tickets-service-profile', 'Tiny Tickets service profile')]]),
            $screen('operations', $objectId('operations_dashboard'), 'custom', 'Operations', 'Operations dashboard across visible services, incidents, workload and changes', [
                'route' => '/reports/operations', 'operation' => 'read',
            ], ['slots' => [$slot('tiny_tickets_operations_page', 'tiny-tickets-operations', 'Tiny Tickets operations dashboard')]]),
        ];

        return [
            'appId' => 'tiny_tickets',
            'schemaVersion' => 1,
            'modelVersion' => '2026.12',
            'objects' => $objects,
            'capabilities' => $capabilities,
            'rolePacks' => $rolePacks,
            'roleSlots' => [],
            'attributes' => $attributeDefs,
            'relations' => $relationDefs,
            'contextProviders' => $contextProviderDefs,
            'screens' => $screens,
            'routes' => $routes,
            'metadata' => [
                'apiPrefix' => '/api',
                'workspaceType' => 'service_desk',
                'navigationGroups' => [
                    ['id' => 'service_desk', 'label' => 'Service desk', 'labelKey' => 'nav.section.service_desk', 'icon' => 'bi-ticket-perforated-fill', 'order' => 10],
                    ['id' => 'service_management', 'label' => 'Service management', 'labelKey' => 'nav.section.service_management', 'icon' => 'bi-diagram-3', 'order' => 20],
                    ['id' => 'data', 'label' => 'Data', 'labelKey' => 'nav.section.data', 'icon' => 'bi-database', 'order' => 30],
                    ['id' => 'reports', 'label' => 'Reports', 'labelKey' => 'nav.section.reports', 'icon' => 'bi-graph-up-arrow', 'order' => 40],
                ],
            ],
        ];
    }
}
