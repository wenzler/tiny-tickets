<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/**
 * Tiny Tickets ITSM/CMDB/customers/reporting AppModel extension (#149):
 * configuration items/DCIM, changes/templates/calendar/releases, problems,
 * closure feedback/PIRs/improvement actions, vulnerabilities, customers and
 * contracts, service-owner/KPI reports and scheduled report subscriptions.
 */
final class TinyTicketsItsmAppModel
{
    /** @param array<string,mixed> $model @param callable(string,string,string): mixed $handler @param callable(string): mixed $routeHandler @return array<string,mixed> */
    public static function extend(array $model, callable $handler, callable $routeHandler): array
    {
        $scopes = ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team', 'project', 'queue', 'ci', 'service', 'resource'];
        $json = ['type' => 'json'];
        $field = static function (string $name, string $type = 'string', array $meta = []): array {
            if (!isset($meta['label'])) {
                $meta['label'] = ucfirst(trim((string) preg_replace('/[^A-Za-z0-9]+/', ' ', preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $name) ?? $name)));
            }
            return ['name' => $name, 'type' => $type, 'metadata' => $meta];
        };
        $fields = static function (array $list) use ($field): array {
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
                    } elseif (in_array($name, ['active', 'archived', 'overdue', 'deleted', 'default', 'isDefault', 'is24x7', 'preApproved', 'isKnownError', 'selfApproved', 'canViewAll', 'expired', 'vip', 'hasCollisions', 'hasFreezeConflict', 'overdue', 'needsReview'], true)) {
                        $type = 'boolean';
                    } elseif (in_array($name, ['limit', 'offset', 'total', 'version', 'priority', 'riskScore', 'collisionCount', 'freezeCount', 'ownedCiCount', 'ownedServiceCount', 'responseMinutes', 'resolutionMinutes', 'availabilityTarget', 'nearBreachPercent', 'score', 'incidentResponseMinutes', 'incidentResolutionMinutes'], true)) {
                        $type = 'integer';
                    }
                    $out[] = $field($name, $type);
                } else {
                    $out[] = $field((string) $key);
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
            $mutating = array_key_exists('mutating', $extra) ? (bool) $extra['mutating'] : in_array($upper, ['POST', 'PATCH', 'PUT', 'DELETE'], true);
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
            return $base;
        };
        $objectId = static fn (string $name): string => 'app:tiny_tickets:' . $name;

        $assetFields = $fields([
            'id', 'tenantId', 'ciNumber', 'name', 'type', 'description', 'lifecycleStatus', 'criticality', 'environment',
            'ownerId', 'ownerName', 'ownerEmail', 'supportGroupId', 'supportGroupName', 'location', 'country', 'serviceHours',
            'availabilityTarget', 'vendor', 'version', 'licenseType', 'licenseCount' => ['type' => 'integer'], 'licenseExpiry',
            'hostname', 'ipAddress', 'operatingSystem', 'model', 'serialNumber', 'assetTag', 'goLiveDate', 'endOfSupportDate',
            'reviewDate', 'notes', 'category', 'refreshDate', 'vendorSupportEndDate', 'complianceStatus', 'complianceExpiry',
            'lastVerifiedAt', 'rackCapacity', 'rackCapacityU', 'heightU', 'rackPositionU', 'powerDrawWatts', 'portCount',
            'roomId', 'rackId', 'networkId', 'roomName', 'rackName', 'networkName', 'dependsOnIds' => $json, 'dependencies' => $json,
            'networkInterfaces' => $json, 'customFields' => $json, 'decommissionedAt', 'decommissionReason', 'decommissionedById',
            'createdAt', 'updatedAt', 'linkedIncidents' => $json, 'linkedTotal' => ['type' => 'integer'], 'access' => $json,
            'permissions' => $json, 'total' => ['type' => 'integer'], 'rows' => $json, 'stats' => $json, 'labels' => $json,
        ]);
        $changeFields = $fields([
            'id', 'tenantId', 'reference', 'title', 'description', 'reason', 'type', 'status', 'risk', 'impact', 'category',
            'assetIds' => $json, 'assets' => $json, 'createdById', 'createdByName', 'assignedToId', 'assignedToName',
            'supportGroupId', 'supportGroupName', 'templateId', 'templateName', 'customerOrganisationId', 'contractId',
            'plannedStart', 'plannedEnd', 'actualStart', 'actualEnd', 'implementationPlan', 'rollbackPlan', 'testPlan',
            'approval', 'approvals' => $json, 'decidedById', 'decidedByName', 'decidedAt', 'decisionNotes', 'selfApproved',
            'collisions' => $json, 'freezeConflicts' => $json, 'events' => $json, 'access' => $json, 'permissions' => $json,
            'scope', 'buckets' => $json, 'counts' => $json, 'ownedCiCount' => ['type' => 'integer'], 'activeCollisionCount' => ['type' => 'integer'],
            'rows' => $json, 'bucket', 'total' => ['type' => 'integer'], 'changes' => $json, 'windows' => $json, 'releases' => $json,
            'from', 'to', 'version' => ['type' => 'integer'], 'createdAt', 'updatedAt', 'archived', 'search', 'sort', 'order', 'limit', 'offset',
            'priority', 'groupId', 'assetId', 'openedBy', 'table', 'tab',
        ]);
        $templateFields = $fields([
            'id', 'tenantId', 'name', 'description', 'changeType', 'risk', 'impact', 'category', 'titleTemplate',
            'descriptionTemplate', 'reasonTemplate', 'implementationPlan', 'rollbackPlan', 'testPlan', 'scheduleDay',
            'scheduleStartTime', 'scheduleDurationMinutes', 'preApproved', 'active', 'version', 'createdById', 'updatedById',
            'createdAt', 'updatedAt', 'search', 'sort', 'order', 'limit', 'offset', 'includeInactive',
        ]);
        $windowFields = $fields([
            'id', 'tenantId', 'name', 'type', 'start', 'end', 'description', 'assetIds' => $json, 'assets' => $json,
            'appliesToAll', 'active', 'createdById', 'createdAt', 'updatedAt', 'search', 'sort', 'order', 'limit', 'offset', 'activeOnly',
        ]);
        $releaseFields = $fields([
            'id', 'tenantId', 'reference', 'name', 'description', 'version', 'status', 'outcome', 'verificationResult',
            'ownerId', 'ownerName', 'supportGroupId', 'supportGroupName', 'changeIds' => $json, 'changes' => $json,
            'incidentIds' => $json, 'incidents' => $json, 'maintenanceWindowId', 'maintenanceWindow' => $json,
            'goNoGo' => $json, 'checks' => $json, 'scheduledStart', 'scheduledEnd', 'startedAt', 'completedAt',
            'deploymentNotes', 'verificationNotes', 'rollbackReason', 'failureReason', 'cancelledAt', 'cancelReason',
            'createdById', 'createdByName', 'events' => $json, 'access' => $json, 'permissions' => $json,
            'items' => $json, 'counts' => $json, 'summary' => $json, 'rows' => $json, 'total' => ['type' => 'integer'],
            'tab', 'table', 'statusFilter', 'search', 'sort', 'order', 'limit', 'offset', 'createdAt', 'updatedAt', 'archived',
            'plannedStart', 'plannedEnd', 'hasCollisions', 'hasFreezeConflict',
        ]);
        $problemFields = $fields([
            'id', 'tenantId', 'reference', 'title', 'description', 'category', 'priority', 'status', 'ownerId', 'ownerName',
            'supportGroupId', 'assetIds' => $json, 'assets' => $json, 'incidentIds' => $json, 'changeIds' => $json,
            'isKnownError', 'workaround', 'symptoms', 'knownErrorAt', 'resolvedAt', 'closedAt', 'rootCause', 'resolutionNotes',
            'events' => $json, 'linkedIncidents' => $json, 'linkedChanges' => $json, 'customerOrganisationId', 'contractId',
            'projectId', 'workItemId', 'createdById', 'createdByName', 'access' => $json, 'permissions' => $json,
            'open' => $json, 'knownErrors' => $json, 'past' => $json, 'counts' => $json, 'bucket', 'rows' => $json,
            'total' => ['type' => 'integer'], 'scanned' => ['type' => 'integer'], 'truncated', 'search', 'sort', 'order',
            'limit', 'offset', 'createdAt', 'updatedAt', 'archived', 'table', 'tab', 'openedBy',
        ]);
        $feedbackFields = $fields([
            'id', 'tenantId', 'ticketId', 'ticketNumber', 'ticketTitle', 'status', 'score', 'resolved', 'comment',
            'consentContact', 'expiresAt', 'submittedAt', 'expired', 'submittedByName', 'access' => $json,
            'items' => $json, 'summary' => $json, 'total' => ['type' => 'integer'], 'search', 'sort', 'order', 'limit', 'offset',
            'createdAt', 'updatedAt', 'alreadySubmitted', 'submitted',
        ]);
        $pirFields = $fields([
            'id', 'tenantId', 'ticketId', 'ticketNumber', 'title', 'status', 'summary', 'timelineNotes', 'rootCause',
            'whatWentWell', 'whatWentPoorly', 'lessonsLearned', 'facilitatorId', 'facilitatorName', 'publishedAt',
            'releaseId', 'changeId', 'createdById', 'createdByName', 'createdAt', 'updatedAt', 'access' => $json,
            'items' => $json, 'total' => ['type' => 'integer'], 'search', 'sort', 'order', 'limit', 'offset',
        ]);
        $improvementFields = $fields([
            'id', 'tenantId', 'title', 'description', 'sourceType', 'sourceId', 'sourceLabel', 'priority', 'status',
            'ownerId', 'ownerName', 'dueDate', 'benefit', 'progressNotes', 'completedAt', 'overdue', 'createdById',
            'createdAt', 'updatedAt', 'access' => $json, 'items' => $json, 'summary' => $json,
            'total' => ['type' => 'integer'], 'source', 'search', 'sort', 'order', 'limit', 'offset', 'deleted',
        ]);
        $vulnFields = $fields([
            'id', 'tenantId', 'cveId', 'title', 'description', 'severity', 'cvssScore', 'cvssVector', 'publishedAt',
            'modifiedAt', 'references' => $json, 'source', 'summary' => $json, 'findings' => $json, 'cves' => $json,
            'imported', 'updated', 'skipped', 'severityFilter', 'provider', 'error', 'search', 'sort', 'order', 'limit', 'offset',
        ]);
        $customerFields = $fields([
            'id', 'tenantId', 'code', 'name', 'status', 'description', 'source', 'accountManagerId', 'accountManagerName',
            'industry', 'website', 'phone', 'email', 'address', 'country', 'notes', 'active', 'organisationId',
            'organisationName', 'userId', 'userName', 'jobTitle', 'location', 'preferredContactMethod', 'vip', 'phone',
            'timezone', 'serviceHours', 'reference', 'ownerId', 'ownerName', 'startDate', 'endDate', 'availabilityTarget',
            'incidentResponseMinutes', 'incidentResolutionMinutes', 'coveredAssetIds' => $json, 'coveredAssets' => $json,
            'access' => $json, 'total' => ['type' => 'integer'], 'search', 'sort', 'order', 'limit', 'offset',
            'createdAt', 'updatedAt',
        ]);
        $reportFields = $fields([
            'id', 'tenantId', 'userId', 'name', 'description', 'generatedAt', 'owner' => $json, 'serviceId', 'canViewAll',
            'access' => $json, 'satisfaction' => $json, 'ownedCiCount', 'ownedServiceCount', 'ownedStuff' => $json,
            'cmdbHealth' => $json, 'services' => $json, 'kcsMissingCoverage' => $json, 'backlog' => $json,
            'vulnerabilities' => $json, 'definitions' => $json, 'limits' => $json, 'metricFormats' => $json,
            'parameters' => $json, 'scope' => $json, 'kpis' => $json, 'generatedIn', 'rows' => $json,
            'from', 'to', 'timezone', 'fromUtc', 'toUtc', 'format', 'content', 'filename', 'contentType',
            'search', 'sort', 'order', 'limit', 'offset', 'serviceOwner', 'kpiRead', 'serviceOwnerAll',
            'groupId', 'customerOrganisationId', 'contractId', 'priority', 'category',
        ]);
        $reportSubFields = $fields([
            'id', 'tenantId', 'targetTenantId', 'name', 'description', 'reportKey', 'format', 'schedule', 'frequency',
            'timezone', 'filters' => $json, 'recipients' => $json, 'recipientRoleIds' => $json, 'active', 'nextRunAt',
            'lastRunAt', 'lastRunStatus', 'lastRunId', 'createdById', 'createdByName', 'createdAt', 'updatedAt',
            'access' => $json, 'items' => $json, 'total' => ['type' => 'integer'], 'runs' => $json, 'schedules' => $json,
            'filterKeys' => $json, 'subscriptions' => $json, 'runTotal' => ['type' => 'integer'], 'run' => $json,
            'search', 'sort', 'order', 'limit', 'offset', 'deleted', 'status', 'queued', 'subscriptionId',
        ]);

        $objects = [
            [
                'id' => $objectId('asset'), 'label' => 'Configuration item', 'icon' => 'bi-hdd-stack-fill', 'scope' => 'tenant',
                'description' => 'CMDB configuration item, dependencies, lifecycle and DCIM room/rack/network metadata.',
                'fields' => $assetFields, 'metadata' => ['target' => 'provider', 'treeRoot' => true],
                'methods' => [
                    $method($objectId('asset'), 'browse', 'GET', '/api/assets', 'app:tiny_tickets:service_desk.access', 'asset.list'),
                    $method($objectId('asset'), 'create', 'POST', '/api/assets', 'app:tiny_tickets:service_desk.access', 'asset.create'),
                    $method($objectId('asset'), 'read', 'GET', '/api/assets/{id}', 'app:tiny_tickets:service_desk.access', 'asset.show'),
                    $method($objectId('asset'), 'update', 'PATCH', '/api/assets/{id}', 'app:tiny_tickets:service_desk.access', 'asset.update'),
                    $method($objectId('asset'), 'decommission', 'POST', '/api/assets/{id}/decommission', 'app:tiny_tickets:service_desk.access', 'asset.decommission'),
                    $method($objectId('asset'), 'reactivate', 'POST', '/api/assets/{id}/reactivate', 'app:tiny_tickets:service_desk.access', 'asset.reactivate'),
                ],
            ],
            [
                'id' => $objectId('change'), 'label' => 'Change', 'icon' => 'bi-arrow-left-right', 'scope' => 'tenant',
                'description' => 'ITIL change request with approval, collisions, freeze checks, implementation and audit timeline.',
                'fields' => $changeFields, 'metadata' => ['target' => 'provider', 'treeRoot' => true],
                'methods' => [
                    $method($objectId('change'), 'browse', 'GET', '/api/changes', 'app:tiny_tickets:service_desk.access', 'change.overview', ['query' => $query(['search' => 'search', 'status' => 'status', 'type' => 'type', 'risk' => 'risk', 'priority' => 'priority', 'groupId' => 'groupId', 'assetId' => 'assetId', 'openedBy' => 'openedBy', 'table' => 'table', 'bucket' => 'bucket', 'tab' => 'tab'], ['search'], ['updatedAt', 'createdAt', 'plannedStart', 'reference', 'title', 'status', 'risk'], 'updatedAt', 'desc', 25, 100)]),
                    $method($objectId('change'), 'calendar', 'GET', '/api/changes/calendar', 'app:tiny_tickets:service_desk.access', 'change.calendar', ['query' => $query(['from' => 'from', 'to' => 'to'], [], [], null, 'desc', 100, 500)]),
                    $method($objectId('change'), 'create', 'POST', '/api/changes', 'app:tiny_tickets:changes.manage', 'change.create'),
                    $method($objectId('change'), 'read', 'GET', '/api/changes/{id}', 'app:tiny_tickets:service_desk.access', 'change.show'),
                    $method($objectId('change'), 'update', 'PATCH', '/api/changes/{id}', 'app:tiny_tickets:changes.manage', 'change.update'),
                    $method($objectId('change'), 'submit', 'POST', '/api/changes/{id}/submit', 'app:tiny_tickets:changes.manage', 'change.submit'),
                    $method($objectId('change'), 'approve', 'POST', '/api/changes/{id}/approve', 'app:tiny_tickets:changes.approve', 'change.approve'),
                    $method($objectId('change'), 'reject', 'POST', '/api/changes/{id}/reject', 'app:tiny_tickets:changes.approve', 'change.reject'),
                    $method($objectId('change'), 'start', 'POST', '/api/changes/{id}/start', 'app:tiny_tickets:changes.manage', 'change.start'),
                    $method($objectId('change'), 'complete', 'POST', '/api/changes/{id}/complete', 'app:tiny_tickets:changes.manage', 'change.complete'),
                    $method($objectId('change'), 'cancel', 'POST', '/api/changes/{id}/cancel', 'app:tiny_tickets:changes.manage', 'change.cancel'),
                ],
            ],
            [
                'id' => $objectId('change_template'), 'label' => 'Change template', 'icon' => 'bi-file-earmark-text', 'scope' => 'tenant',
                'description' => 'Reusable change template with prefilled fields and optional pre-approved recurring slot.',
                'fields' => $templateFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('change_template'), 'browse', 'GET', '/api/change-templates', 'app:tiny_tickets:service_desk.access', 'change_template.list', ['query' => $query(['includeInactive' => 'includeInactive'], [], [], null, 'asc', 100, 200)]),
                    $method($objectId('change_template'), 'create', 'POST', '/api/change-templates', 'app:tiny_tickets:changes.manage', 'change_template.create'),
                    $method($objectId('change_template'), 'update', 'PATCH', '/api/change-templates/{id}', 'app:tiny_tickets:changes.manage', 'change_template.update'),
                    $method($objectId('change_template'), 'deactivate', 'DELETE', '/api/change-templates/{id}', 'app:tiny_tickets:changes.manage', 'change_template.deactivate'),
                ],
            ],
            [
                'id' => $objectId('change_calendar_window'), 'label' => 'Change calendar window', 'icon' => 'bi-calendar3', 'scope' => 'tenant',
                'description' => 'Freeze/blackout or maintenance window used by change and release scheduling.',
                'fields' => $windowFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('change_calendar_window'), 'browse', 'GET', '/api/change-calendar/windows', 'app:tiny_tickets:service_desk.access', 'change_calendar_window.list', ['query' => $query(['activeOnly' => 'activeOnly'], [], [], null, 'asc', 100, 200)]),
                    $method($objectId('change_calendar_window'), 'create', 'POST', '/api/change-calendar/windows', 'app:tiny_tickets:changes.manage', 'change_calendar_window.create'),
                    $method($objectId('change_calendar_window'), 'update', 'PATCH', '/api/change-calendar/windows/{id}', 'app:tiny_tickets:changes.manage', 'change_calendar_window.update'),
                    $method($objectId('change_calendar_window'), 'delete', 'DELETE', '/api/change-calendar/windows/{id}', 'app:tiny_tickets:changes.manage', 'change_calendar_window.delete'),
                ],
            ],
            [
                'id' => $objectId('release'), 'label' => 'Release', 'icon' => 'bi-rocket-takeoff', 'scope' => 'tenant',
                'description' => 'Deployment release grouping approved changes with go/no-go checks, readiness, outcomes and PIR links.',
                'fields' => $releaseFields, 'metadata' => ['target' => 'provider', 'treeRoot' => true],
                'methods' => [
                    $method($objectId('release'), 'browse', 'GET', '/api/releases', 'app:tiny_tickets:service_desk.access', 'release.overview', ['query' => $query(['table' => 'table', 'tab' => 'tab', 'status' => 'status', 'search' => 'search'], ['search'], ['reference', 'name', 'status', 'plannedStart', 'updatedAt', 'createdAt', 'version'], 'updatedAt', 'desc', 25, 100)]),
                    $method($objectId('release'), 'create', 'POST', '/api/releases', 'app:tiny_tickets:changes.manage', 'release.create'),
                    $method($objectId('release'), 'read', 'GET', '/api/releases/{id}', 'app:tiny_tickets:service_desk.access', 'release.show'),
                    $method($objectId('release'), 'update', 'PATCH', '/api/releases/{id}', 'app:tiny_tickets:changes.manage', 'release.update'),
                    $method($objectId('release'), 'mark_ready', 'POST', '/api/releases/{id}/ready', 'app:tiny_tickets:changes.manage', 'release.ready'),
                    $method($objectId('release'), 'start', 'POST', '/api/releases/{id}/start', 'app:tiny_tickets:changes.manage', 'release.start'),
                    $method($objectId('release'), 'record_outcome', 'POST', '/api/releases/{id}/outcome', 'app:tiny_tickets:changes.manage', 'release.outcome'),
                    $method($objectId('release'), 'cancel', 'POST', '/api/releases/{id}/cancel', 'app:tiny_tickets:changes.manage', 'release.cancel'),
                ],
            ],
            [
                'id' => $objectId('problem'), 'label' => 'Problem', 'icon' => 'bi-life-preserver', 'scope' => 'tenant',
                'description' => 'Problem investigation with known-error workaround, root cause, linked incidents/changes and lifecycle.',
                'fields' => $problemFields, 'metadata' => ['target' => 'provider', 'treeRoot' => true],
                'methods' => [
                    $method($objectId('problem'), 'browse', 'GET', '/api/problems', 'app:tiny_tickets:service_desk.access', 'problem.overview', ['query' => $query(['table' => 'table', 'bucket' => 'bucket', 'tab' => 'tab', 'openedBy' => 'openedBy', 'status' => 'status', 'priority' => 'priority'], ['search'], ['reference', 'title', 'priority', 'status', 'updatedAt', 'createdAt'], 'updatedAt', 'desc', 25, 100)]),
                    $method($objectId('problem'), 'create', 'POST', '/api/problems', 'app:tiny_tickets:problems.create', 'problem.create'),
                    $method($objectId('problem'), 'read', 'GET', '/api/problems/{id}', 'app:tiny_tickets:service_desk.access', 'problem.show'),
                    $method($objectId('problem'), 'update', 'PATCH', '/api/problems/{id}', 'app:tiny_tickets:problems.manage', 'problem.update'),
                    $method($objectId('problem'), 'transition', 'POST', '/api/problems/{id}/transition', 'app:tiny_tickets:problems.manage', 'problem.transition'),
                ],
            ],
            [
                'id' => $objectId('feedback'), 'label' => 'Post-closure feedback', 'icon' => 'bi-chat-heart', 'scope' => 'tenant',
                'description' => 'Post-closure CSAT invitation and anonymous tokenised response.',
                'fields' => $feedbackFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('feedback'), 'browse', 'GET', '/api/feedback', 'app:tiny_tickets:service_desk.access', 'feedback.list', ['query' => $query(['status' => 'status', 'search' => 'search'], ['search'], ['createdAt', 'updatedAt', 'score', 'status'], 'createdAt', 'desc', 100, 200)]),
                ],
            ],
            [
                'id' => $objectId('pir'), 'label' => 'Post-incident review', 'icon' => 'bi-journal-text', 'scope' => 'tenant',
                'description' => 'Post-incident or post-release review with root cause, lessons learned and linked incident/release/change.',
                'fields' => $pirFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('pir'), 'browse', 'GET', '/api/pirs', 'app:tiny_tickets:service_desk.access', 'pir.list', ['query' => $query(['status' => 'status', 'search' => 'search'], ['search'], ['updatedAt', 'createdAt', 'status', 'title'], 'updatedAt', 'desc', 100, 200)]),
                    $method($objectId('pir'), 'create', 'POST', '/api/pirs', 'app:tiny_tickets:service_desk.access', 'pir.create'),
                    $method($objectId('pir'), 'read', 'GET', '/api/pirs/{id}', 'app:tiny_tickets:service_desk.access', 'pir.show'),
                    $method($objectId('pir'), 'update', 'PATCH', '/api/pirs/{id}', 'app:tiny_tickets:service_desk.access', 'pir.update'),
                ],
            ],
            [
                'id' => $objectId('improvement_action'), 'label' => 'Improvement action', 'icon' => 'bi-clipboard2-check', 'scope' => 'tenant',
                'description' => 'Owned continual-improvement action with source, due date, status and progress notes.',
                'fields' => $improvementFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('improvement_action'), 'browse', 'GET', '/api/improvement-actions', 'app:tiny_tickets:service_desk.access', 'improvement_action.list', ['query' => $query(['sourceType' => 'sourceType', 'status' => 'status', 'search' => 'search'], ['search'], ['dueDate', 'updatedAt', 'createdAt', 'priority', 'status'], 'updatedAt', 'desc', 100, 200)]),
                    $method($objectId('improvement_action'), 'create', 'POST', '/api/improvement-actions', 'app:tiny_tickets:service_desk.access', 'improvement_action.create'),
                    $method($objectId('improvement_action'), 'update', 'PATCH', '/api/improvement-actions/{id}', 'app:tiny_tickets:service_desk.access', 'improvement_action.update'),
                    $method($objectId('improvement_action'), 'delete', 'DELETE', '/api/improvement-actions/{id}', 'app:tiny_tickets:service_desk.access', 'improvement_action.delete'),
                ],
            ],
            [
                'id' => $objectId('vulnerability'), 'label' => 'Vulnerability', 'icon' => 'bi-shield-exclamation', 'scope' => 'tenant',
                'description' => 'Imported vulnerability definitions, live CI-matched findings and severity exposure summary.',
                'fields' => $vulnFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('vulnerability'), 'browse', 'GET', '/api/vulnerabilities', 'app:tiny_tickets:vulnerabilities.view', 'vulnerability.list', ['query' => $query(['severity' => 'severity', 'search' => 'search'], ['search'], [], null, 'desc', 200, 500)]),
                    $method($objectId('vulnerability'), 'import', 'POST', '/api/vulnerabilities/import', 'app:tiny_tickets:vulnerabilities.manage', 'vulnerability.import'),
                ],
            ],
            [
                'id' => $objectId('customer_organisation'), 'label' => 'Customer organisation', 'icon' => 'bi-buildings', 'scope' => 'tenant',
                'description' => 'Customer organisation with account manager, sites, contacts and contracts.',
                'fields' => $customerFields, 'metadata' => ['target' => 'provider', 'treeRoot' => true],
                'methods' => [
                    $method($objectId('customer_organisation'), 'browse', 'GET', '/api/customers/organisations', 'app:tiny_tickets:service_desk.access', 'customer_organisation.list'),
                    $method($objectId('customer_organisation'), 'create', 'POST', '/api/customers/organisations', 'app:tiny_tickets:service_desk.access', 'customer_organisation.create'),
                    $method($objectId('customer_organisation'), 'update', 'PATCH', '/api/customers/organisations/{id}', 'app:tiny_tickets:service_desk.access', 'customer_organisation.update'),
                ],
            ],
            [
                'id' => $objectId('customer_contact'), 'label' => 'Customer contact', 'icon' => 'bi-person-rolodex', 'scope' => 'tenant',
                'description' => 'Customer contact linked to an organisation and optional tenant user.',
                'fields' => $customerFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('customer_contact'), 'browse', 'GET', '/api/customers/contacts', 'app:tiny_tickets:service_desk.access', 'customer_contact.list'),
                    $method($objectId('customer_contact'), 'create', 'POST', '/api/customers/contacts', 'app:tiny_tickets:service_desk.access', 'customer_contact.create'),
                    $method($objectId('customer_contact'), 'update', 'PATCH', '/api/customers/contacts/{id}', 'app:tiny_tickets:service_desk.access', 'customer_contact.update'),
                ],
            ],
            [
                'id' => $objectId('customer_site'), 'label' => 'Customer site', 'icon' => 'bi-geo-alt', 'scope' => 'tenant',
                'description' => 'Customer site or delivery location belonging to an organisation.',
                'fields' => $customerFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('customer_site'), 'browse', 'GET', '/api/customers/sites', 'app:tiny_tickets:service_desk.access', 'customer_site.list'),
                    $method($objectId('customer_site'), 'create', 'POST', '/api/customers/sites', 'app:tiny_tickets:service_desk.access', 'customer_site.create'),
                    $method($objectId('customer_site'), 'update', 'PATCH', '/api/customers/sites/{id}', 'app:tiny_tickets:service_desk.access', 'customer_site.update'),
                ],
            ],
            [
                'id' => $objectId('contract'), 'label' => 'Customer contract', 'icon' => 'bi-file-earmark-text', 'scope' => 'tenant',
                'description' => 'Customer contract/entitlement with service levels, coverage and lifecycle dates.',
                'fields' => $customerFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('contract'), 'browse', 'GET', '/api/customers/contracts', 'app:tiny_tickets:service_desk.access', 'contract.list'),
                    $method($objectId('contract'), 'create', 'POST', '/api/customers/contracts', 'app:tiny_tickets:service_desk.access', 'contract.create'),
                    $method($objectId('contract'), 'update', 'PATCH', '/api/customers/contracts/{id}', 'app:tiny_tickets:service_desk.access', 'contract.update'),
                ],
            ],
            [
                'id' => $objectId('report'), 'label' => 'Report', 'icon' => 'bi-graph-up-arrow', 'scope' => 'tenant',
                'description' => 'Service-owner report and bounded KPI report with CSV export and report definitions.',
                'fields' => $reportFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('report'), 'service_owner', 'GET', '/api/reports/service-owner', 'app:tiny_tickets:service_desk.access', 'report.service_owner', ['query' => $query(['serviceId' => 'serviceId'], [], [], null, 'desc', 50, 100)]),
                    $method($objectId('report'), 'definitions', 'GET', '/api/reports/definitions', 'app:tiny_tickets:reports.view', 'report.definitions'),
                    $method($objectId('report'), 'kpis', 'GET', '/api/reports/kpis', 'app:tiny_tickets:reports.view', 'report.kpis', ['query' => $query(['from' => 'from', 'to' => 'to', 'timezone' => 'timezone', 'serviceId' => 'serviceId', 'groupId' => 'groupId', 'customerOrganisationId' => 'customerOrganisationId', 'contractId' => 'contractId', 'priority' => 'priority', 'category' => 'category', 'limit' => 'limit', 'format' => 'format'], [], [], null, 'desc', 2000, 5000)]),
                    $method($objectId('report'), 'export', 'GET', '/api/reports/kpis/export', 'app:tiny_tickets:reports.view', 'report.export', ['query' => $query(['from' => 'from', 'to' => 'to', 'timezone' => 'timezone', 'serviceId' => 'serviceId', 'groupId' => 'groupId', 'customerOrganisationId' => 'customerOrganisationId', 'contractId' => 'contractId', 'priority' => 'priority', 'category' => 'category', 'limit' => 'limit', 'format' => 'format'], [], [], null, 'desc', 2000, 5000)]),
                ],
            ],
            [
                'id' => $objectId('report_subscription'), 'label' => 'Report subscription', 'icon' => 'bi-envelope-paper', 'scope' => 'tenant',
                'description' => 'Scheduled KPI report subscription with bounded run history and delivery queueing.',
                'fields' => $reportSubFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('report_subscription'), 'browse', 'GET', '/api/reports/subscriptions', 'app:tiny_tickets:reports.view', 'report_subscription.list'),
                    $method($objectId('report_subscription'), 'create', 'POST', '/api/reports/subscriptions', 'app:tiny_tickets:reports.view', 'report_subscription.create'),
                    $method($objectId('report_subscription'), 'read', 'GET', '/api/reports/subscriptions/{id}', 'app:tiny_tickets:reports.view', 'report_subscription.show'),
                    $method($objectId('report_subscription'), 'update', 'PATCH', '/api/reports/subscriptions/{id}', 'app:tiny_tickets:reports.view', 'report_subscription.update'),
                    $method($objectId('report_subscription'), 'delete', 'DELETE', '/api/reports/subscriptions/{id}', 'app:tiny_tickets:reports.view', 'report_subscription.delete'),
                    $method($objectId('report_subscription'), 'run', 'POST', '/api/reports/subscriptions/{id}/run', 'app:tiny_tickets:reports.view', 'report_subscription.run'),
                    $method($objectId('report_subscription'), 'runs', 'GET', '/api/reports/runs', 'app:tiny_tickets:reports.view', 'report_subscription.runs', ['query' => $query(['subscriptionId' => 'subscriptionId', 'status' => 'status'], [], ['createdAt', 'status'], 'createdAt', 'desc', 25, 100)]),
                ],
            ],
        ];

        $routes = [];
        $publicRoute = static function (string $id, string $httpMethod, string $path, string $description) use (&$routes, $routeHandler): void {
            $routes[] = [
                'id' => 'app:tiny_tickets:route.' . $id,
                'httpMethod' => $httpMethod,
                'path' => $path,
                'classification' => 'public',
                'handler' => $routeHandler($id),
                'description' => $description,
                'metadata' => ['public' => true],
            ];
        };
        $publicRoute('feedback_view', 'GET', '/api/feedback/{token}', 'Public tokenised post-closure feedback view endpoint.');
        $publicRoute('feedback_submit', 'POST', '/api/feedback/{token}', 'Public tokenised post-closure feedback submission endpoint.');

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
            $screen('assets', $objectId('asset'), 'custom', 'Configuration items', 'CMDB configuration items, dependencies and lifecycle', ['route' => '/configuration', 'operation' => 'browse', 'nav' => $nav('service_management', 'configuration', 'Configuration items', 'bi-hdd-stack-fill', 30)], ['slots' => [$slot('tiny_tickets_assets_page', 'tiny-tickets-assets', 'Tiny Tickets configuration items')]]),
            $screen('my_cis', $objectId('asset'), 'custom', 'My CIs', 'Configuration items you own or support', ['route' => '/my-cis', 'operation' => 'browse'], ['slots' => [$slot('tiny_tickets_my_cis_page', 'tiny-tickets-assets', 'Tiny Tickets my configuration items')]]),
            $screen('dcim', $objectId('asset'), 'custom', 'DCIM', 'Data-centre rooms, racks, power, capacity and network topology', ['route' => '/dcim', 'operation' => 'browse', 'nav' => $nav('service_management', 'dcim', 'DCIM', 'bi-hdd-rack-fill', 50)], ['slots' => [$slot('tiny_tickets_dcim_page', 'tiny-tickets-dcim', 'Tiny Tickets DCIM')]]),
            $screen('changes', $objectId('change'), 'custom', 'Changes', 'Current, upcoming and past changes with collisions and freeze checks', ['route' => '/changes', 'operation' => 'browse', 'nav' => $nav('service_desk', 'changes', 'Changes', 'bi-arrow-left-right', 30)], ['slots' => [$slot('tiny_tickets_changes_page', 'tiny-tickets-changes', 'Tiny Tickets changes')]]),
            $screen('change_new', $objectId('change'), 'custom', 'New change', 'Create a change from a template with collision and calendar checks', ['route' => '/changes/new', 'operation' => 'create'], ['slots' => [$slot('tiny_tickets_change_new_page', 'tiny-tickets-change-new', 'Tiny Tickets new change')]]),
            $screen('change_detail', $objectId('change'), 'custom', 'Change', 'Change plan, approvals, collisions, attachments and workflow', ['route' => '/changes/:id', 'operation' => 'read'], ['slots' => [$slot('tiny_tickets_change_detail_page', 'tiny-tickets-change-detail', 'Tiny Tickets change detail')]]),
            $screen('change_templates', $objectId('change_template'), 'custom', 'Change templates', 'Reusable change templates and pre-approved schedules', ['route' => '/change-templates', 'operation' => 'browse'], ['slots' => [$slot('tiny_tickets_change_templates_page', 'tiny-tickets-change-templates', 'Tiny Tickets change templates')]]),
            $screen('change_calendar', $objectId('change_calendar_window'), 'custom', 'Change calendar', 'Freeze, maintenance windows, changes and releases', ['route' => '/change-calendar', 'operation' => 'browse'], ['slots' => [$slot('tiny_tickets_change_calendar_page', 'tiny-tickets-change-calendar', 'Tiny Tickets change calendar')]]),
            $screen('problems', $objectId('problem'), 'custom', 'Problems', 'Problem investigations, known errors and workarounds', ['route' => '/problems', 'operation' => 'browse', 'nav' => $nav('service_desk', 'problems', 'Problems', 'bi-life-preserver', 40)], ['slots' => [$slot('tiny_tickets_problems_page', 'tiny-tickets-problems', 'Tiny Tickets problems')]]),
            $screen('problem_detail', $objectId('problem'), 'custom', 'Problem', 'Problem investigation, known error, root cause and linked work', ['route' => '/problems/:id', 'operation' => 'read'], ['slots' => [$slot('tiny_tickets_problem_detail_page', 'tiny-tickets-problem-detail', 'Tiny Tickets problem detail')]]),
            $screen('releases', $objectId('release'), 'custom', 'Releases', 'Release readiness, deployment windows and outcomes', ['route' => '/releases', 'operation' => 'browse', 'nav' => $nav('service_desk', 'releases', 'Releases', 'bi-rocket-takeoff', 31)], ['slots' => [$slot('tiny_tickets_releases_page', 'tiny-tickets-releases', 'Tiny Tickets releases')]]),
            $screen('release_detail', $objectId('release'), 'custom', 'Release', 'Release checks, deployment outcome, PIR and improvement actions', ['route' => '/releases/:id', 'operation' => 'read'], ['slots' => [$slot('tiny_tickets_release_detail_page', 'tiny-tickets-release-detail', 'Tiny Tickets release detail')]]),
            $screen('improvement', $objectId('improvement_action'), 'custom', 'Continual improvement', 'CSAT feedback, post-incident reviews and improvement actions', ['route' => '/improvement', 'operation' => 'browse'], ['slots' => [$slot('tiny_tickets_improvement_page', 'tiny-tickets-improvement', 'Tiny Tickets continual improvement')]]),
            $screen('improvement_report', $objectId('improvement_action'), 'custom', 'Continual improvement', 'CSAT feedback, post-incident reviews and improvement actions', ['route' => '/reports/improvement', 'operation' => 'browse'], ['slots' => [$slot('tiny_tickets_improvement_report_page', 'tiny-tickets-improvement', 'Tiny Tickets continual improvement report')]]),
            $screen('customers', $objectId('customer_organisation'), 'custom', 'Customers', 'Customer organisations, contacts, sites and contracts', ['route' => '/customers', 'operation' => 'browse', 'nav' => $nav('data', 'customers', 'Customers', 'bi-buildings', 85)], ['slots' => [$slot('tiny_tickets_customers_page', 'tiny-tickets-customers', 'Tiny Tickets customers')]]),
            $screen('reports', $objectId('report'), 'custom', 'Reports', 'Service-owner reports, CMDB health, vulnerabilities and improvement coverage', ['route' => '/reports', 'operation' => 'service_owner', 'nav' => $nav('reports', 'reports', 'Reports', 'bi-graph-up-arrow', 10)], ['slots' => [$slot('tiny_tickets_reports_page', 'tiny-tickets-reports', 'Tiny Tickets reports')]]),
            $screen('report_kpis', $objectId('report'), 'custom', 'KPI report', 'Bounded KPI report, CSV export and scheduled subscriptions', ['route' => '/reports/kpis', 'operation' => 'kpis'], ['slots' => [$slot('tiny_tickets_report_kpis_page', 'tiny-tickets-report-kpis', 'Tiny Tickets KPI report')]]),
        ];

        $attributeDefs = [
            ['id' => 'app:tiny_tickets:attr.actor.is_change_manager', 'label' => 'Change manager actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.is_change_coordinator', 'label' => 'Change coordinator actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.is_problem_manager', 'label' => 'Problem manager actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.is_configuration_manager', 'label' => 'Configuration manager actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.actor.is_security_manager', 'label' => 'Security manager actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.asset.id', 'label' => 'Active asset id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.asset.type', 'label' => 'Active asset type', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.asset.lifecycle_status', 'label' => 'Active asset lifecycle status', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.asset.owner_id', 'label' => 'Active asset owner', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.asset.support_group_id', 'label' => 'Active asset support queue', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.change.id', 'label' => 'Active change id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.change.status', 'label' => 'Active change status', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.change.type', 'label' => 'Active change type', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.change.risk', 'label' => 'Active change risk', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.change.created_by_id', 'label' => 'Active change creator', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.change.asset_ids', 'label' => 'Active change CIs', 'namespace' => 'resource', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.problem.id', 'label' => 'Active problem id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.problem.status', 'label' => 'Active problem status', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.problem.priority', 'label' => 'Active problem priority', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.problem.owner_id', 'label' => 'Active problem owner', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.release.id', 'label' => 'Active release id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.release.status', 'label' => 'Active release status', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.release.owner_id', 'label' => 'Active release owner', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.customer.organisation_id', 'label' => 'Active customer organisation', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.contract.id', 'label' => 'Active contract id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:tiny_tickets:attr.contract.status', 'label' => 'Active contract status', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
        ];

        $categoryFields = $fields(['id', 'tenantId', 'objectType', 'key', 'label', 'name', 'description', 'active', 'base', 'icon', 'color', 'sortOrder' => ['type' => 'integer'], 'version' => ['type' => 'integer'], 'objectTypes', 'categories', 'createdAt', 'updatedAt', 'search', 'sort', 'order', 'limit', 'offset']);
        $notificationSettingFields = $fields(['id', 'tenantId', 'defaultMailAccountId', 'groupAccounts', 'mailAccounts', 'groups', 'settings', 'permissions', 'access', 'version' => ['type' => 'integer'], 'createdAt', 'updatedAt']);
        $objects[] = [
            'id' => $objectId('category'), 'label' => 'Category option', 'icon' => 'bi-tags-fill', 'scope' => 'tenant',
            'description' => 'Tenant category entries layered over base option catalogues (incident, change, problem, service request, knowledge and asset categories).',
            'fields' => $categoryFields, 'metadata' => ['target' => 'provider'],
            'methods' => [
                $method($objectId('category'), 'browse', 'GET', '/api/categories', 'app:tiny_tickets:data.manage', 'category.browse'),
                $method($objectId('category'), 'create', 'POST', '/api/categories', 'app:tiny_tickets:data.manage', 'category.create'),
                $method($objectId('category'), 'update', 'PATCH', '/api/categories/{id}', 'app:tiny_tickets:data.manage', 'category.update'),
                $method($objectId('category'), 'deactivate', 'DELETE', '/api/categories/{id}', 'app:tiny_tickets:data.manage', 'category.deactivate'),
            ],
        ];
        $objects[] = [
            'id' => $objectId('notification_setting'), 'label' => 'Notification binding', 'icon' => 'bi-envelope-at-fill', 'scope' => 'tenant',
            'description' => 'Tiny Tickets app-level default and per-support-queue mail account bindings.',
            'fields' => $notificationSettingFields, 'metadata' => ['target' => 'provider'],
            'methods' => [
                $method($objectId('notification_setting'), 'read', 'GET', '/api/notifications/settings', 'app:tiny_tickets:notification_settings.manage', 'notification_settings.show'),
                $method($objectId('notification_setting'), 'update', 'PATCH', '/api/notifications/settings', 'app:tiny_tickets:notification_settings.manage', 'notification_settings.update'),
            ],
        ];
        $portalBase = '/api/tiny-tickets/v1/portal';
        $portalScopes = [
            'portal_overview' => [],
            'portal_categories' => ['service_catalog:read'],
            'portal_cis' => ['cmdb:reference'],
            'portal_catalogue' => ['service_catalog:read'],
            'portal_catalogue_show' => ['service_catalog:read'],
            'portal_requests' => ['service_requests:read'],
            'portal_create_request' => ['service_requests:write', 'service_catalog:read'],
            'portal_show_request' => ['service_requests:read'],
            'portal_action_request' => ['service_requests:write'],
            'portal_message_request' => ['service_requests:write'],
            'portal_incidents' => ['incidents:read'],
            'portal_show_incident' => ['incidents:read'],
            'portal_reply_incident' => ['incidents:write'],
            'portal_feedback' => ['feedback:read'],
            'portal_approvals' => ['approvals:read'],
            'portal_decide_approval' => ['approvals:write'],
            'portal_help' => ['knowledge:read'],
            'portal_help_show' => ['knowledge:read'],
        ];
        $portalActorless = [
            'portal_categories' => true, 'portal_cis' => true, 'portal_catalogue' => true, 'portal_catalogue_show' => true,
            'portal_help' => true, 'portal_help_show' => true,
        ];
        $portalRoute = static function (string $id, string $httpMethod, string $path, string $description) use (&$routes, $routeHandler, $portalScopes, $portalActorless): void {
            $routes[] = [
                'id' => 'app:tiny_tickets:route.' . $id,
                'httpMethod' => $httpMethod,
                'path' => $path,
                'classification' => 'provider',
                'handler' => $routeHandler($id),
                'description' => $description,
                'metadata' => ['provider' => 'tiny_tickets', 'actorless' => (bool) ($portalActorless[$id] ?? false), 'appScopes' => $portalScopes[$id] ?? []],
            ];
        };
        $portalRoute('portal_overview', 'GET', $portalBase . '/overview', 'Delegated app-token portal overview.');
        $portalRoute('portal_categories', 'GET', $portalBase . '/categories', 'Delegated app-token catalogue categories.');
        $portalRoute('portal_cis', 'GET', $portalBase . '/cis', 'Delegated app-token CMDB CI references.');
        $portalRoute('portal_catalogue', 'GET', $portalBase . '/catalogue', 'Delegated app-token eligible catalogue list.');
        $portalRoute('portal_catalogue_show', 'GET', $portalBase . '/catalogue/{id}', 'Delegated app-token catalogue detail.');
        $portalRoute('portal_requests', 'GET', $portalBase . '/requests', 'Delegated app-token own service requests.');
        $portalRoute('portal_create_request', 'POST', $portalBase . '/requests', 'Delegated app-token catalogue request submission.');
        $portalRoute('portal_show_request', 'GET', $portalBase . '/requests/{id}', 'Delegated app-token service request detail.');
        $portalRoute('portal_action_request', 'POST', $portalBase . '/requests/{id}/action', 'Delegated app-token service request action.');
        $portalRoute('portal_message_request', 'POST', $portalBase . '/requests/{id}/messages', 'Delegated app-token service request message.');
        $portalRoute('portal_incidents', 'GET', $portalBase . '/incidents', 'Delegated app-token own incidents.');
        $portalRoute('portal_show_incident', 'GET', $portalBase . '/incidents/{id}', 'Delegated app-token incident detail.');
        $portalRoute('portal_reply_incident', 'POST', $portalBase . '/incidents/{id}/replies', 'Delegated app-token public incident reply.');
        $portalRoute('portal_feedback', 'GET', $portalBase . '/feedback', 'Delegated app-token closure feedback.');
        $portalRoute('portal_approvals', 'GET', $portalBase . '/approvals', 'Delegated app-token approval inbox.');
        $portalRoute('portal_decide_approval', 'POST', $portalBase . '/approvals/{id}/decision', 'Delegated app-token approval decision.');
        $portalRoute('portal_help', 'GET', $portalBase . '/help', 'Delegated app-token help list.');
        $portalRoute('portal_help_show', 'GET', $portalBase . '/help/{id}', 'Delegated app-token help detail.');

        $model['objects'] = array_merge($model['objects'], $objects);
        $model['screens'] = array_merge($model['screens'], $screens);
        $model['routes'] = array_merge($model['routes'], $routes);
        $model['attributes'] = array_merge($model['attributes'], $attributeDefs);
        $newAttributeIds = array_column($attributeDefs, 'id');
        foreach ($model['contextProviders'] as &$provider) {
            $provider['attributes'] = array_values(array_unique(array_merge($provider['attributes'] ?? [], $newAttributeIds)));
        }
        unset($provider);
        $model['metadata']['workspaceType'] = 'service_desk';
        return $model;
    }
}
