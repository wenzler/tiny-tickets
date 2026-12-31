<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/**
 * Declarative Governance AppModel (#147): lifecycle policies/runs/holds/approvals,
 * compliance frameworks/templates/assessments/obligations/findings/schedules,
 * service dossiers, evidence manifests, unified audit ledger, privacy request
 * queue/public intake routes, app-owned role pack, contextual Governance role
 * slots/context declarations and screens/custom slots.
 */
final class GovernanceAppModel
{
    /** @param callable(string,string,string): mixed $handler @param callable(string): mixed $routeHandler */
    public static function definition(callable $handler, callable $routeHandler): array
    {
        $scopes = ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team'];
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
                    if (substr($name, -2) === 'At' && !in_array($name, ['format', 'state', 'status', 'count', 'limit', 'priority'], true)) {
                        $type = 'datetime';
                    } elseif (in_array($name, ['active', 'optional', 'builtIn', 'frameworkActive', 'enabled', 'verified', 'overdue', 'restrictedEmail', 'exportReady', 'requiresBoardApproval', 'canView', 'canManage', 'canApprove', 'canExport', 'canManageRisk', 'canRespond', 'canReview', 'canAudit', 'dryRun', 'deleted', 'ok', 'download', 'editable', 'boardReview', 'available', 'exists', 'multiPage'], true)) {
                        $type = 'boolean';
                    } elseif (in_array($name, ['version', 'questionCount', 'total', 'count', 'ageDays', 'stage1RetainDays', 'stage2RetainDays', 'riskScore', 'residualScore', 'likelihood', 'impact', 'ageDays', 'limit', 'offset', 'reviewCount', 'eventCount', 'evidenceCount', 'assessmentCount', 'openAssessmentCount', 'overdueAssessmentCount', 'openFindingCount', 'sizeBytes', 'pages', 'files', 'blobs'], true)) {
                        $type = 'integer';
                    } else {
                        $type = 'string';
                    }
                    $out[] = $field($name, $type);
                } else {
                    $out[] = $field((string) $key, 'string');
                }
            }
            return $out;
        };
        $query = static function (array $filters = [], array $search = [], array $sorts = [], ?string $defaultSort = null, string $defaultOrder = 'desc', int $defaultLimit = 100) use ($scopes): array {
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
                'maxLimit' => 100,
                'scopeKinds' => $scopes,
            ];
        };
        $method = static function (string $objectId, string $operation, string $httpMethod, string $path, string $capability, string $kind, array $extra = []) use ($handler, $scopes): array {
            $upper = strtoupper($httpMethod);
            $base = [
                'operation' => $operation,
                'httpMethod' => $upper,
                'path' => $path,
                'handler' => $handler($objectId, $operation, $kind),
                'capability' => $capability,
                'scopeKinds' => $extra['scopeKinds'] ?? $scopes,
                'metadata' => [
                    'target' => 'provider',
                    'mutating' => array_key_exists('mutating', $extra)
                        ? (bool) $extra['mutating']
                        : (in_array($upper, ['POST', 'PATCH', 'PUT', 'DELETE'], true) && !str_starts_with($kind, 'download.')),
                ],
            ];
            if (isset($extra['query'])) {
                $base['query'] = $extra['query'];
            }
            if (isset($extra['action'])) {
                $base['action'] = $extra['action'];
            }
            return $base;
        };
        $objectId = static fn (string $name): string => 'app:governance:' . $name;

        $capabilities = [
            ['id' => 'app:governance:view', 'label' => 'View Governance records', 'description' => 'Read governance lifecycle, compliance and audit views within granted scope.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:governance:manage', 'label' => 'Manage Governance configuration', 'description' => 'Manage lifecycle policies, compliance settings, frameworks, templates, schedules and privacy requests.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:governance:privacy.manage', 'label' => 'Manage privacy requests', 'description' => 'Process cross-app privacy requests, exports, erasure previews/execution, rectification and restrictions.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:governance:respond', 'label' => 'Respond to Governance assessments', 'description' => 'Complete assigned assessments, evidence obligations and owned findings.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:governance:respond.assigned', 'label' => 'Respond to assigned Governance work', 'description' => 'Scoped responder capability for owned services, assigned assessments, findings and evidence obligations.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:governance:review', 'label' => 'Review Governance compliance', 'description' => 'Review submitted assessments, verify evidence and request changes.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:governance:approve', 'label' => 'Approve Governance actions', 'description' => 'Approve high-risk assessments, risk acceptance, lifecycle early actions and hold release four-eyes decisions.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:governance:audit', 'label' => 'Audit Governance evidence', 'description' => 'Read audit/evidence ledgers and export governance audit bundles.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:governance:risk.manage', 'label' => 'Manage Governance risk', 'description' => 'Create risk/control assessments, findings, treatment plans, obligation register entries and notification clocks.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:governance:compliance.access', 'label' => 'Open Governance compliance screens', 'description' => 'Route/screen reachability for compliance and service dossier workspaces; fine-grained row scope is enforced by governance services.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:governance:audit.access', 'label' => 'Open Governance audit ledger screen', 'description' => 'Route/screen reachability for the tenant-wide audit and evidence ledger.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
        ];
        $allCaps = array_column($capabilities, 'id');
        $managerCaps = ['app:governance:view','app:governance:manage','app:governance:privacy.manage','app:governance:respond','app:governance:review','app:governance:compliance.access','app:governance:audit.access'];
        $riskCaps = ['app:governance:respond','app:governance:risk.manage','app:governance:compliance.access','app:governance:audit.access'];
        $reviewerCaps = ['app:governance:view','app:governance:respond','app:governance:review','app:governance:compliance.access','app:governance:audit.access'];
        $boardCaps = ['app:governance:view','app:governance:approve','app:governance:audit','app:governance:compliance.access','app:governance:audit.access'];
        $auditorCaps = ['app:governance:view','app:governance:audit','app:governance:compliance.access','app:governance:audit.access'];
        $privacyCaps = ['app:governance:privacy.manage'];
        $responderCaps = ['app:governance:respond.assigned','app:governance:compliance.access'];
        $mappings = [
            'core:master_administrator' => ['roleId' => 'app:governance:tenant_admin', 'scopeType' => 'tenant'],
            'core:tenant_administrator' => ['roleId' => 'app:governance:tenant_admin', 'scopeType' => 'tenant'],
            'core:platform_administrator' => ['roleId' => 'app:governance:tenant_admin', 'scopeType' => 'tenant'],
            'app:governance:manager' => ['roleId' => 'app:governance:manager', 'scopeType' => 'tenant'],
            'app:governance:risk_manager' => ['roleId' => 'app:governance:risk_manager', 'scopeType' => 'tenant'],
            'app:governance:reviewer' => ['roleId' => 'app:governance:reviewer', 'scopeType' => 'tenant'],
            'app:governance:board' => ['roleId' => 'app:governance:board', 'scopeType' => 'tenant'],
            'app:governance:auditor' => ['roleId' => 'app:governance:auditor', 'scopeType' => 'tenant'],
            'app:governance:privacy_officer' => ['roleId' => 'app:governance:privacy_officer', 'scopeType' => 'tenant'],
            'app:tiny_tickets:service_requester' => ['roleId' => 'app:governance:scoped_responder', 'scopeType' => 'tenant'],
            'app:tiny_tickets:configuration_manager' => ['roleId' => 'app:governance:scoped_responder', 'scopeType' => 'tenant'],
        ];
        $rolePacks = [[
            'id' => 'app:governance:role_pack.core',
            'label' => 'Governance roles',
            'version' => '2026.12',
            'description' => 'App-owned Governance capability roles (manager, risk manager, reviewer, board, auditor, privacy officer, scoped responder and derived non-assignable tenant administrator).',
            'metadata' => [
                'capabilityRoleMappings' => $mappings,
                // Every authenticated user can reach the compliance workspace as a
                // potential service owner/respondent; GovernancePolicies enforces row scope.
                'defaultRoleMapping' => ['roleId' => 'app:governance:scoped_responder', 'scopeType' => 'tenant'],
            ],
            'roles' => [
                'app:governance:manager' => [
                    'id' => 'app:governance:manager', 'label' => 'Governance Manager',
                    'description' => 'Governance/GRC lead: manages lifecycle policies, assessment templates/schedules and reviews, and facilitates governance evidence.',
                    'capabilities' => $managerCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 44, 'color' => 'info', 'landingRoutes' => ['governance' => '/governance']],
                ],
                'app:governance:risk_manager' => [
                    'id' => 'app:governance:risk_manager', 'label' => 'Governance Risk Manager',
                    'description' => 'Risk and obligation owner: manages risk/control assessments, findings and treatment plans, the tenant obligation register and notification clocks; proposes risk acceptance to the board and does not manage archive lifecycle or approve its own high risks.',
                    'capabilities' => $riskCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 44, 'color' => 'warning'],
                ],
                'app:governance:reviewer' => [
                    'id' => 'app:governance:reviewer', 'label' => 'Governance Reviewer',
                    'description' => 'Governance team reviewer: reviews assessment submissions, requests changes, verifies evidence and findings, and can respond to assigned assessments.',
                    'capabilities' => $reviewerCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 43, 'color' => 'info'],
                ],
                'app:governance:board' => [
                    'id' => 'app:governance:board', 'label' => 'Governance Board',
                    'description' => 'Governing Body member: directs governance, approves risk treatment/acceptance, exceptions and management-review outputs, and reads governance evidence.',
                    'capabilities' => $boardCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 45, 'color' => 'secondary'],
                ],
                'app:governance:auditor' => [
                    'id' => 'app:governance:auditor', 'label' => 'Governance Auditor',
                    'description' => 'Read-only internal or external auditor: reads approved governance evidence, audit history and reports without editing.',
                    'capabilities' => $auditorCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 42, 'color' => 'secondary'],
                ],
                'app:governance:privacy_officer' => [
                    'id' => 'app:governance:privacy_officer', 'label' => 'Privacy Officer',
                    'description' => 'Governance privacy handler: manages cross-app GDPR/privacy data-subject requests, cross-archive exports, erasure previews and privacy audit workflows.',
                    'capabilities' => $privacyCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => [
                        'rank' => 46, 'color' => 'success',
                        'authContextPermissions' => ['app:tiny_tickets:tickets.viewAll','app:tiny_tickets:customers.view','app:tiny_tickets:reports.view','app:tiny_tickets:tasks.view','app:tiny_tickets:approvals.view'],
                    ],
                ],
                'app:governance:scoped_responder' => [
                    'id' => 'app:governance:scoped_responder', 'label' => 'Governance Scoped Responder',
                    'description' => 'Default route-reachability role for assigned assessments, owned services, findings and evidence obligations; services enforce row ownership scope.',
                    'capabilities' => $responderCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 12, 'color' => 'secondary', 'assignable' => false],
                ],
                'app:governance:tenant_admin' => [
                    'id' => 'app:governance:tenant_admin', 'label' => 'Governance tenant administrator',
                    'description' => 'Derived administrator binding for tenant administrators; not directly assignable.',
                    'capabilities' => $allCaps,
                    'allowedScopes' => ['tenant', 'all_tenants', 'platform', 'global'],
                    'allowedActorKinds' => ['user', 'service_account'],
                    'metadata' => ['assignable' => false, 'rank' => 50, 'color' => 'primary'],
                ],
            ],
        ]];

        $roleSlots = [
            [
                'id' => 'app:governance:slot.service_owner', 'label' => 'Service owner', 'objectType' => $objectId('service_dossier'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => [], 'decisionRights' => ['app:governance:respond', 'app:governance:compliance.access'],
                'metadata' => ['roleKey' => 'service_owner', 'scope' => 'service', 'obligations' => [['type' => 'audit']]],
                'eligibility' => [['attribute' => 'app:governance:attr.dossier.exists', 'op' => 'eq', 'value' => true]],
            ],
            [
                'id' => 'app:governance:slot.evidence_owner', 'label' => 'Obligation evidence owner', 'objectType' => $objectId('obligation'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => [], 'decisionRights' => ['app:governance:respond'],
                'metadata' => ['roleKey' => 'evidence_owner', 'scope' => 'obligation', 'obligations' => [['type' => 'audit']]],
                'eligibility' => [['attribute' => 'app:governance:attr.obligation.active', 'op' => 'eq', 'value' => true]],
            ],
            [
                'id' => 'app:governance:slot.assessor', 'label' => 'Assessment assessor / respondent', 'objectType' => $objectId('assessment'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => [], 'decisionRights' => ['app:governance:respond'],
                'metadata' => ['roleKey' => 'assessor', 'scope' => 'assessment', 'obligations' => [['type' => 'audit']]],
                'eligibility' => [['attribute' => 'app:governance:attr.assessment.editable', 'op' => 'eq', 'value' => true]],
            ],
            [
                'id' => 'app:governance:slot.reviewer', 'label' => 'Assessment reviewer', 'objectType' => $objectId('assessment'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => ['app:governance:slot.assessor'], 'decisionRights' => ['app:governance:review'],
                'metadata' => ['roleKey' => 'reviewer', 'scope' => 'assessment', 'fourEyes' => true, 'obligations' => [['type' => 'audit']]],
                'eligibility' => [['attribute' => 'app:governance:attr.assessment.editable', 'op' => 'eq', 'value' => true]],
            ],
            [
                'id' => 'app:governance:slot.board', 'label' => 'Governing body board member', 'objectType' => $objectId('assessment'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => ['app:governance:slot.assessor'], 'decisionRights' => ['app:governance:approve'],
                'metadata' => ['roleKey' => 'board', 'scope' => 'tenant', 'board' => true, 'fourEyes' => true, 'obligations' => [['type' => 'audit']]],
                'eligibility' => [['attribute' => 'app:governance:attr.assessment.requires_board_approval', 'op' => 'eq', 'value' => true]],
            ],
            [
                'id' => 'app:governance:slot.risk', 'label' => 'Risk and finding owner', 'objectType' => $objectId('finding'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => ['app:governance:slot.board'], 'decisionRights' => ['app:governance:risk.manage'],
                'metadata' => ['roleKey' => 'risk', 'scope' => 'finding', 'obligations' => [['type' => 'audit']]],
                'eligibility' => [['attribute' => 'app:governance:attr.finding.board_review', 'op' => 'eq', 'value' => true]],
            ],
            [
                'id' => 'app:governance:slot.auditor', 'label' => 'Governance auditor', 'objectType' => $objectId('audit_ledger'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => [], 'decisionRights' => ['app:governance:audit'],
                'metadata' => ['roleKey' => 'auditor', 'scope' => 'tenant', 'readOnly' => true, 'obligations' => [['type' => 'audit']]],
                'eligibility' => [['attribute' => 'app:governance:attr.audit.available', 'op' => 'eq', 'value' => true]],
            ],
            [
                'id' => 'app:governance:slot.privacy', 'label' => 'Privacy officer', 'objectType' => $objectId('privacy_request'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => [], 'decisionRights' => ['app:governance:privacy.manage'],
                'metadata' => ['roleKey' => 'privacy', 'scope' => 'tenant', 'obligations' => [['type' => 'audit']]],
                'eligibility' => [['attribute' => 'app:governance:attr.privacy.active', 'op' => 'eq', 'value' => true]],
            ],
        ];

        $attributes = [
            ['id' => 'app:governance:attr.actor.team_ids', 'label' => 'Governance actor teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:governance:attr.actor.member_teams', 'label' => 'Governance member teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:governance:attr.actor.manager_teams', 'label' => 'Governance managed teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:governance:attr.actor.governance_roles', 'label' => 'Active governance roles', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:governance:attr.actor.is_governance_staff', 'label' => 'Governance staff actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.actor.is_responder', 'label' => 'Governance responder actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.actor.is_reviewer', 'label' => 'Governance reviewer actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.actor.is_board', 'label' => 'Governance board actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.actor.is_auditor', 'label' => 'Governance auditor actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.actor.is_privacy_officer', 'label' => 'Privacy officer actor', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.workspace.type', 'label' => 'Active governance workspace type', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.workspace.id', 'label' => 'Active governance workspace id', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.assessment.id', 'label' => 'Active assessment id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.assessment.status', 'label' => 'Active assessment status', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.assessment.template_type', 'label' => 'Active assessment template type', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.assessment.requires_board_approval', 'label' => 'Assessment requires board approval', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.assessment.editable', 'label' => 'Assessment editable', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.finding.id', 'label' => 'Active finding id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.finding.status', 'label' => 'Active finding status', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.finding.severity', 'label' => 'Active finding severity', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.finding.board_review', 'label' => 'Finding board review', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.obligation.id', 'label' => 'Active obligation id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.obligation.evidence_owner_id', 'label' => 'Obligation evidence owner id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.obligation.active', 'label' => 'Obligation active', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.dossier.id', 'label' => 'Active service dossier id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.dossier.owner_id', 'label' => 'Service dossier owner id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.dossier.exists', 'label' => 'Service dossier exists', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.audit.available', 'label' => 'Audit ledger available', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:governance:attr.privacy.id', 'label' => 'Active privacy request id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:governance:attr.privacy.active', 'label' => 'Privacy request active', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
        ];
        $relations = [
            ['id' => 'app:governance:rel.manager_teams', 'label' => 'Manager teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:governance:rel.member_teams', 'label' => 'Member teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:governance:rel.governance_owner_teams', 'label' => 'Governance owner teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'owner', 'traversal' => 'direct', 'resolver' => 'ownership', 'maxDepth' => 1],
            ['id' => 'app:governance:rel.governance_shared_teams', 'label' => 'Governance shared teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'consuming_team', 'traversal' => 'direct', 'resolver' => 'sharing', 'maxDepth' => 1],
        ];
        $contextProviders = [[
            'id' => 'app:governance:context.governance', 'label' => 'Governance role/workspace/object context', 'source' => 'app',
            'description' => 'Supplies governance roles/staff/responder flags, target assessment/finding/obligation/dossier/audit/privacy attributes and team ownership context.',
            'attributes' => array_column($attributes, 'id'),
            'relations' => array_column($relations, 'id'),
        ]];

        $privacyFields = $fields([
            'id', 'tenantId', 'reference', 'type', 'status', 'requesterName', 'requesterEmail', 'subjectName', 'subjectEmail',
            'verified', 'dueAt', 'overdue', 'assignedToId', 'createdAt', 'updatedAt', 'events' => $json, 'linked' => $json,
            'export' => $json, 'permissions' => $json, 'access' => $json, 'canManage', 'downloadUrl', 'requests' => $json,
            'total' => ['type' => 'integer'], 'providers' => $json, 'policy' => $json, 'filters' => $json, 'count' => ['type' => 'integer'],
            'exportReady', 'verificationState', 'outcomeMessage', 'downloadPath', 'restrictedEmail', 'submittedAt', 'details',
            'preferredContact', 'language', 'incidentReferences' => $json, 'eventsCount' => ['type' => 'integer'],
        ]);
        $lifecycleFields = $fields([
            'id', 'tenantId', 'action', 'objectType', 'objectId', 'stage', 'dryRun', 'run' => $json, 'policyRevision' => ['type' => 'integer'],
            'policies' => $json, 'ledger' => $json, 'drawerArchives' => $json, 'stage1Entries' => $json, 'stage2Entries' => $json,
            'pendingDestruction' => $json, 'reviews' => $json, 'approvals' => $json, 'holds' => $json, 'releasedHolds' => $json,
            'tombstones' => $json, 'counts' => $json, 'storageProvider' => $json, 'permissions' => $json, 'access' => $json,
            'moved' => $json, 'stage2' => ['type' => 'integer'], 'expired' => ['type' => 'integer'], 'skippedHeld' => ['type' => 'integer'],
            'anonymized' => ['type' => 'integer'], 'reviewRequired' => ['type' => 'integer'], 'errors' => $json, 'restored' => ['type' => 'integer'],
        ]);
        $policyFields = $fields([
            'id', 'tenantId', 'objectType', 'label', 'description', 'enabled', 'ageDays' => ['type' => 'integer'],
            'stage1RetainDays' => ['type' => 'integer'], 'stage1Next', 'stage2RetainDays' => ['type' => 'integer'], 'stage2Next', 'expireMode',
            'provider', 'policyRevision' => ['type' => 'integer'], 'policy' => $json, 'access' => $json, 'reviewRequiredBy' => $json,
        ]);
        $approvalFields = $fields([
            'id', 'tenantId', 'action', 'stage', 'objectType', 'objectId', 'status', 'requestedBy', 'requestedByName', 'requestedAt',
            'reason', 'note', 'decision', 'decidedBy', 'decidedByName', 'decidedAt', 'createdAt', 'approvals' => $json, 'access' => $json,
            'resource' => $json, 'holdId', 'payload' => $json,
        ]);
        $holdFields = $fields([
            'id', 'tenantId', 'objectType', 'objectId', 'subjectEmail', 'subjectName', 'reason', 'reference', 'createdAt',
            'createdBy', 'createdByName', 'releasedAt', 'releasedBy', 'release' => $json, 'hold' => $json, 'holds' => $json,
            'access' => $json, 'legalHold', 'status',
        ]);
        $complianceFields = $fields([
            'id', 'tenantId', 'frameworks' => $json, 'templates' => $json, 'settings' => $json, 'mappings' => $json,
            'obligations' => $json, 'assessments' => $json, 'myAssessments' => $json, 'reviewQueue' => $json, 'findings' => $json,
            'schedules' => $json, 'schedulePresets' => $json, 'counts' => $json, 'findingCounts' => $json, 'serviceDossiers' => $json,
            'permissions' => $json, 'access' => $json, 'canView', 'canManage', 'canManageRisk', 'canRespond', 'canReview', 'canApprove', 'canAudit',
            'enabledOptionalFrameworks' => $json, 'filters' => $json,
        ]);
        $frameworkFields = $fields([
            'id', 'tenantId', 'label', 'version', 'category', 'optional', 'active', 'baselineNote', 'obligations' => $json,
            'mappings' => $json, 'sourceFramework', 'sourceRef', 'sourceLabel', 'targetFramework', 'targetRef', 'targetLabel',
            'relationship', 'note', 'ref', 'frameworkId',
        ]);
        $templateFields = $fields([
            'id', 'tenantId', 'frameworkId', 'frameworkLabel', 'frameworkVersion', 'title', 'description', 'type', 'version' => ['type' => 'integer'],
            'questionCount' => ['type' => 'integer'], 'defaultIntervalMonths' => ['type' => 'integer'], 'builtIn', 'frameworkActive', 'active',
            'sections' => $json, 'questions' => $json, 'template' => $json, 'templates' => $json, 'frameworks' => $json, 'settings' => $json,
            'versions' => $json, 'scopeTypes' => $json, 'defaultDueDays' => ['type' => 'integer'],
        ]);
        $assessmentFields = $fields([
            'id', 'tenantId', 'reference', 'title', 'description', 'templateId', 'templateTitle', 'templateType', 'frameworkId',
            'frameworkLabel', 'frameworkVersion', 'status', 'subject' => $json, 'subjectType', 'subjectId', 'subjectName',
            'assignedToId', 'assignedToName', 'owner' => $json, 'dueAt', 'overdue', 'riskScore' => ['type' => 'integer'],
            'residualScore' => ['type' => 'integer'], 'riskLevel', 'answers' => $json, 'questions' => $json, 'sections' => $json,
            'evidence' => $json, 'events' => $json, 'approval' => $json, 'approvalChain' => $json, 'requiresBoardApproval',
            'submittedById', 'createdById', 'permissions' => $json, 'access' => $json, 'capabilities' => $json,
            'templateVersion' => ['type' => 'integer'], 'riskThreshold' => ['type' => 'integer'], 'reviewNote', 'completedAt',
            'createdAt', 'updatedAt', 'items' => $json, 'total' => ['type' => 'integer'],
        ]);
        $obligationFields = $fields([
            'id', 'tenantId', 'title', 'description', 'frameworkId', 'regulator', 'reference', 'recurrence', 'evidenceOwnerId',
            'evidenceOwnerName', 'serviceIds' => $json, 'services' => $json, 'evidence', 'evidenceStatus', 'active', 'nextDueAt',
            'dueAt', 'clocks' => $json, 'obligations' => $json, 'mergedObligations' => $json, 'permissions' => $json, 'access' => $json,
            'filters' => $json, 'total' => ['type' => 'integer'], 'source', 'baseline', 'version' => ['type' => 'integer'],
            'createdAt', 'updatedAt', 'scope', 'status',
        ]);
        $findingFields = $fields([
            'id', 'tenantId', 'reference', 'title', 'description', 'severity', 'status', 'treatment', 'ownerId', 'ownerName',
            'dueDate', 'overdue', 'riskScore' => ['type' => 'integer'], 'residualScore' => ['type' => 'integer'],
            'likelihood' => ['type' => 'integer'], 'impact' => ['type' => 'integer'], 'subject' => $json, 'assessmentId',
            'assessmentAccessible', 'capabilities' => $json, 'access' => $json, 'permissions' => $json, 'approvalChain' => $json,
            'approvalStatus', 'improvementActionId', 'taskIds' => $json, 'events' => $json, 'findings' => $json, 'total' => ['type' => 'integer'],
            'createdById', 'createdAt', 'updatedAt', 'boardApprovalRequired', 'note', 'treatmentPlan',
        ]);
        $scheduleFields = $fields([
            'id', 'tenantId', 'title', 'templateId', 'templateTitle', 'frameworkId', 'subject' => $json, 'subjectType', 'subjectId',
            'subjectName', 'assignedToId', 'assignedToName', 'interval', 'intervalDays' => ['type' => 'integer'], 'dueAt', 'nextDueAt',
            'lastRunAt', 'active', 'presetId', 'presets' => $json, 'schedules' => $json, 'access' => $json, 'permissions' => $json,
            'total' => ['type' => 'integer'], 'description', 'dueInDays' => ['type' => 'integer'], 'scopeTypes' => $json, 'templateIds' => $json,
            'createdAt', 'updatedAt', 'run' => $json,
        ]);
        $dossierFields = $fields([
            'id', 'tenantId', 'ciNumber', 'name', 'criticality', 'environment', 'ownerId', 'ownerName', 'unowned',
            'assessmentCount' => ['type' => 'integer'], 'openAssessmentCount' => ['type' => 'integer'],
            'overdueAssessmentCount' => ['type' => 'integer'], 'openFindingCount' => ['type' => 'integer'], 'nextDueAt',
            'sections' => $json, 'compliance' => $json, 'evidence' => $json, 'risks' => $json, 'events' => $json, 'exceptions' => $json,
            'services' => $json, 'total' => ['type' => 'integer'], 'access' => $json, 'permissions' => $json, 'pack' => $json,
            'filename', 'mime', 'generatedAt', 'summary' => $json, 'obligations' => $json, 'assessments' => $json, 'findings' => $json,
        ]);
        $evidenceFields = $fields([
            'id', 'tenantId', 'manifestId', 'title', 'reference', 'hash', 'verified', 'status', 'assessmentId', 'drawerNodeId',
            'bundle' => $json, 'manifest' => $json, 'download', 'filename', 'mime', 'summary' => $json, 'integrity', 'generatedAt',
        ]);
        $auditFields = $fields([
            'id', 'tenantId', 'generatedAt', 'from', 'to', 'source', 'category', 'severity', 'search', 'q', 'evidenceSource', 'entity', 'events' => $json,
            'evidence' => $json, 'sources' => $json, 'exceptions' => $json, 'kpis' => $json, 'retention' => $json, 'filters' => $json,
            'counts' => $json, 'permissions' => $json, 'access' => $json, 'canView', 'canExport', 'export' => $json, 'content',
            'filename', 'contentType', 'format', 'total' => ['type' => 'integer'],
        ]);

        $objects = [
            [
                'id' => $objectId('privacy_request'), 'label' => 'Privacy request', 'icon' => 'bi-person-lock', 'scope' => 'tenant',
                'description' => 'Cross-app GDPR/privacy data-subject request with verification, exports, erasure, rectification and restrictions.',
                'fields' => $privacyFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('privacy_request'), 'list', 'GET', '/api/governance/privacy/requests', 'app:governance:privacy.manage', 'privacy.list', [
                        'query' => $query(['status' => 'status', 'type' => 'type'], ['reference', 'requesterName', 'requesterEmail'], ['updatedAt', 'createdAt'], 'updatedAt', 'desc'),
                    ]),
                    $method($objectId('privacy_request'), 'read', 'GET', '/api/governance/privacy/requests/{id}', 'app:governance:privacy.manage', 'privacy.read'),
                    $method($objectId('privacy_request'), 'update', 'PATCH', '/api/governance/privacy/requests/{id}', 'app:governance:privacy.manage', 'privacy.update'),
                    $method($objectId('privacy_request'), 'verify', 'POST', '/api/governance/privacy/requests/{id}/verify', 'app:governance:privacy.manage', 'privacy.verify'),
                    $method($objectId('privacy_request'), 'prepare_export', 'POST', '/api/governance/privacy/requests/{id}/export', 'app:governance:privacy.manage', 'privacy.prepare_export'),
                    $method($objectId('privacy_request'), 'download_export', 'GET', '/api/governance/privacy/requests/{id}/export', 'app:governance:privacy.manage', 'download.privacy_export'),
                    $method($objectId('privacy_request'), 'erasure_preview', 'POST', '/api/governance/privacy/requests/{id}/erasure/preview', 'app:governance:privacy.manage', 'privacy.erasure_preview'),
                    $method($objectId('privacy_request'), 'erasure_execute', 'POST', '/api/governance/privacy/requests/{id}/erasure/execute', 'app:governance:privacy.manage', 'privacy.erasure_execute'),
                    $method($objectId('privacy_request'), 'links', 'GET', '/api/governance/privacy/requests/{id}/links', 'app:governance:privacy.manage', 'privacy.links'),
                ],
            ],
            [
                'id' => $objectId('lifecycle'), 'label' => 'Data lifecycle', 'icon' => 'bi-archive', 'scope' => 'tenant',
                'description' => 'Tenant retention/lifecycle policies, stage-1/stage-2 archive operations, reviews and ledger overview.',
                'fields' => $lifecycleFields, 'metadata' => ['target' => 'provider', 'treeRoot' => true],
                'methods' => [
                    $method($objectId('lifecycle'), 'read', 'GET', '/api/governance/lifecycle', 'app:governance:view', 'lifecycle.read'),
                    $method($objectId('lifecycle'), 'run', 'POST', '/api/governance/lifecycle/run', 'app:governance:manage', 'lifecycle.run'),
                    $method($objectId('lifecycle'), 'restore_drawer', 'POST', '/api/governance/lifecycle/drawers/{id}/restore', 'app:governance:manage', 'lifecycle.restore_drawer'),
                    $method($objectId('lifecycle'), 'restore_stage1', 'POST', '/api/governance/lifecycle/stage1/{objectType}/{id}/restore', 'app:governance:manage', 'lifecycle.restore_stage1'),
                    $method($objectId('lifecycle'), 'restore_stage2', 'POST', '/api/governance/lifecycle/stage2/{id}/restore', 'app:governance:manage', 'lifecycle.restore_stage2'),
                ],
            ],
            [
                'id' => $objectId('lifecycle_policy'), 'label' => 'Lifecycle policy', 'icon' => 'bi-sliders', 'scope' => 'tenant',
                'parent' => $objectId('lifecycle'),
                'description' => 'Per-object-type retention policy controlling active, stage-1 and stage-2 handling.',
                'fields' => $policyFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('lifecycle_policy'), 'update', 'PATCH', '/api/governance/lifecycle/policies/{objectType}', 'app:governance:manage', 'lifecycle_policy.update'),
                ],
            ],
            [
                'id' => $objectId('lifecycle_approval'), 'label' => 'Lifecycle approval', 'icon' => 'bi-person-check', 'scope' => 'tenant',
                'parent' => $objectId('lifecycle'),
                'description' => 'Four-eyes approval request for early lifecycle expiry, anonymisation or legal hold release.',
                'fields' => $approvalFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('lifecycle_approval'), 'list', 'GET', '/api/governance/lifecycle/approvals', 'app:governance:view', 'lifecycle_approval.list', [
                        'query' => $query(['status' => 'status'], ['action', 'reason'], ['createdAt'], 'createdAt', 'desc'),
                    ]),
                    $method($objectId('lifecycle_approval'), 'create', 'POST', '/api/governance/lifecycle/approvals', 'app:governance:manage', 'lifecycle_approval.create'),
                    $method($objectId('lifecycle_approval'), 'decide', 'POST', '/api/governance/lifecycle/approvals/{id}/decision', 'app:governance:approve', 'lifecycle_approval.decide'),
                ],
            ],
            [
                'id' => $objectId('lifecycle_hold'), 'label' => 'Legal or retention hold', 'icon' => 'bi-shield-lock', 'scope' => 'tenant',
                'parent' => $objectId('lifecycle'),
                'description' => 'Legal/retention hold blocking archive stage moves, expiry, privacy erasure and destruction.',
                'fields' => $holdFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('lifecycle_hold'), 'create', 'POST', '/api/governance/lifecycle/holds', 'app:governance:manage', 'lifecycle_hold.create'),
                    $method($objectId('lifecycle_hold'), 'release', 'POST', '/api/governance/lifecycle/holds/{id}/release', 'app:governance:manage', 'lifecycle_hold.release'),
                ],
            ],
            [
                'id' => $objectId('compliance'), 'label' => 'Governance compliance', 'icon' => 'bi-clipboard2-check', 'scope' => 'tenant',
                'description' => 'Compliance workspace overview spanning frameworks, templates, assessments, findings, schedules, obligations and dossiers.',
                'fields' => $complianceFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('compliance'), 'read', 'GET', '/api/governance/compliance', 'app:governance:compliance.access', 'compliance.read'),
                    $method($objectId('compliance'), 'update_settings', 'PATCH', '/api/governance/compliance/settings', 'app:governance:manage', 'compliance.update_settings'),
                ],
            ],
            [
                'id' => $objectId('compliance_framework'), 'label' => 'Compliance framework', 'icon' => 'bi-diagram-2', 'scope' => 'tenant',
                'description' => 'Data-driven compliance framework pack, mappings and optional activation settings.',
                'fields' => $frameworkFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('compliance_framework'), 'mappings', 'GET', '/api/governance/compliance/mappings', 'app:governance:compliance.access', 'framework.mappings', [
                        'query' => $query(['frameworkId' => 'frameworkId', 'ref' => 'ref'], ['sourceLabel', 'targetLabel'], ['sourceFramework', 'sourceRef'], 'sourceFramework', 'asc'),
                    ]),
                ],
            ],
            [
                'id' => $objectId('compliance_template'), 'label' => 'Assessment template', 'icon' => 'bi-file-earmark-ruled', 'scope' => 'tenant',
                'parent' => $objectId('compliance_framework'),
                'description' => 'Built-in and tenant-authored versioned compliance assessment template with questions/sections.',
                'fields' => $templateFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('compliance_template'), 'list', 'GET', '/api/governance/compliance/templates', 'app:governance:compliance.access', 'template.list', [
                        'query' => $query(['frameworkId' => 'frameworkId', 'type' => 'type', 'active' => 'active'], ['title', 'description'], ['title', 'version'], 'title', 'asc'),
                    ]),
                    $method($objectId('compliance_template'), 'create', 'POST', '/api/governance/compliance/templates', 'app:governance:manage', 'template.create'),
                    $method($objectId('compliance_template'), 'versions', 'GET', '/api/governance/compliance/templates/{id}/versions', 'app:governance:compliance.access', 'template.versions'),
                    $method($objectId('compliance_template'), 'create_version', 'POST', '/api/governance/compliance/templates/{id}/versions', 'app:governance:manage', 'template.create_version'),
                ],
            ],
            [
                'id' => $objectId('assessment'), 'label' => 'Compliance assessment', 'icon' => 'bi-clipboard-check', 'scope' => 'tenant',
                'description' => 'Compliance assessment cycle with questions, answers, evidence, workflow, review and board approval.',
                'fields' => $assessmentFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('assessment'), 'list', 'GET', '/api/governance/compliance/assessments', 'app:governance:compliance.access', 'assessment.list', [
                        'query' => $query(['status' => 'status', 'frameworkId' => 'frameworkId', 'assignedToId' => 'assignedToId', 'templateType' => 'templateType'], ['title', 'reference'], ['updatedAt', 'dueAt'], 'updatedAt', 'desc'),
                    ]),
                    $method($objectId('assessment'), 'create', 'POST', '/api/governance/compliance/assessments', 'app:governance:compliance.access', 'assessment.create'),
                    $method($objectId('assessment'), 'read', 'GET', '/api/governance/compliance/assessments/{id}', 'app:governance:compliance.access', 'assessment.read'),
                    $method($objectId('assessment'), 'save_answers', 'PATCH', '/api/governance/compliance/assessments/{id}/answers', 'app:governance:compliance.access', 'assessment.save_answers'),
                    $method($objectId('assessment'), 'submit', 'POST', '/api/governance/compliance/assessments/{id}/submit', 'app:governance:compliance.access', 'assessment.submit'),
                    $method($objectId('assessment'), 'review', 'POST', '/api/governance/compliance/assessments/{id}/review', 'app:governance:compliance.access', 'assessment.review'),
                    $method($objectId('assessment'), 'withdraw', 'POST', '/api/governance/compliance/assessments/{id}/withdraw', 'app:governance:compliance.access', 'assessment.withdraw'),
                    $method($objectId('assessment'), 'extend', 'POST', '/api/governance/compliance/assessments/{id}/extend', 'app:governance:compliance.access', 'assessment.extend'),
                    $method($objectId('assessment'), 'assign', 'POST', '/api/governance/compliance/assessments/{id}/assign', 'app:governance:compliance.access', 'assessment.assign'),
                    $method($objectId('assessment'), 'upload_evidence', 'POST', '/api/governance/compliance/assessments/{id}/evidence', 'app:governance:compliance.access', 'assessment.upload_evidence'),
                    $method($objectId('assessment'), 'migrate_2022', 'POST', '/api/governance/compliance/assessments/{id}/migrate-2022', 'app:governance:compliance.access', 'assessment.migrate_2022'),
                ],
            ],
            [
                'id' => $objectId('obligation'), 'label' => 'Compliance obligation', 'icon' => 'bi-journal-check', 'scope' => 'tenant',
                'description' => 'Tenant obligation register entry with regulator, recurrence, evidence owner, service scope and notification clocks.',
                'fields' => $obligationFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('obligation'), 'list', 'GET', '/api/governance/compliance/obligations', 'app:governance:compliance.access', 'obligation.list', [
                        'query' => $query(['frameworkId' => 'frameworkId', 'active' => 'active', 'evidenceOwnerId' => 'evidenceOwnerId', 'recurrence' => 'recurrence'], ['title', 'reference'], ['title', 'nextDueAt'], 'title', 'asc'),
                    ]),
                    $method($objectId('obligation'), 'create', 'POST', '/api/governance/compliance/obligations', 'app:governance:compliance.access', 'obligation.create'),
                    $method($objectId('obligation'), 'clocks', 'GET', '/api/governance/compliance/obligations/{id}/clocks', 'app:governance:compliance.access', 'obligation.clocks'),
                    $method($objectId('obligation'), 'acknowledge', 'POST', '/api/governance/compliance/obligations/{id}/acknowledge', 'app:governance:compliance.access', 'obligation.acknowledge'),
                    $method($objectId('obligation'), 'update', 'PATCH', '/api/governance/compliance/obligations/{id}', 'app:governance:compliance.access', 'obligation.update'),
                    $method($objectId('obligation'), 'delete', 'DELETE', '/api/governance/compliance/obligations/{id}', 'app:governance:compliance.access', 'obligation.delete'),
                ],
            ],
            [
                'id' => $objectId('finding'), 'label' => 'Compliance finding', 'icon' => 'bi-exclamation-diamond', 'scope' => 'tenant',
                'description' => 'Audit/compliance finding with severity, risk scoring, treatment plan, board risk acceptance, improvement action and task links.',
                'fields' => $findingFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('finding'), 'list', 'GET', '/api/governance/compliance/findings', 'app:governance:compliance.access', 'finding.list', [
                        'query' => $query(['status' => 'status', 'severity' => 'severity', 'ownerId' => 'ownerId', 'assessmentId' => 'assessmentId'], ['title', 'reference'], ['dueDate', 'updatedAt'], 'dueDate', 'asc'),
                    ]),
                    $method($objectId('finding'), 'create', 'POST', '/api/governance/compliance/findings', 'app:governance:compliance.access', 'finding.create'),
                    $method($objectId('finding'), 'update', 'PATCH', '/api/governance/compliance/findings/{id}', 'app:governance:compliance.access', 'finding.update'),
                    $method($objectId('finding'), 'create_improvement', 'POST', '/api/governance/compliance/findings/{id}/improvement-action', 'app:governance:compliance.access', 'finding.create_improvement'),
                    $method($objectId('finding'), 'create_task', 'POST', '/api/governance/compliance/findings/{id}/task', 'app:governance:compliance.access', 'finding.create_task'),
                ],
            ],
            [
                'id' => $objectId('schedule'), 'label' => 'Assessment schedule', 'icon' => 'bi-calendar2-check', 'scope' => 'tenant',
                'description' => 'Recurring or event-driven compliance assessment schedule with presets and deterministic generation.',
                'fields' => $scheduleFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('schedule'), 'list', 'GET', '/api/governance/compliance/schedules', 'app:governance:compliance.access', 'schedule.list', [
                        'query' => $query(['active' => 'active', 'templateId' => 'templateId', 'presetId' => 'presetId'], ['title', 'templateTitle'], ['nextDueAt'], 'nextDueAt', 'asc'),
                    ]),
                    $method($objectId('schedule'), 'create', 'POST', '/api/governance/compliance/schedules', 'app:governance:compliance.access', 'schedule.create'),
                    $method($objectId('schedule'), 'update', 'PATCH', '/api/governance/compliance/schedules/{id}', 'app:governance:compliance.access', 'schedule.update'),
                    $method($objectId('schedule'), 'presets', 'GET', '/api/governance/compliance/schedules/presets', 'app:governance:compliance.access', 'schedule.presets'),
                    $method($objectId('schedule'), 'apply_preset', 'POST', '/api/governance/compliance/schedules/presets/{id}/apply', 'app:governance:compliance.access', 'schedule.apply_preset'),
                    $method($objectId('schedule'), 'run', 'POST', '/api/governance/compliance/schedules/run', 'app:governance:compliance.access', 'schedule.run'),
                ],
            ],
            [
                'id' => $objectId('service_dossier'), 'label' => 'Service compliance dossier', 'icon' => 'bi-diagram-3', 'scope' => 'tenant',
                'description' => 'Live service compliance dossier and management review pack derived from service CI ownership and governance records.',
                'fields' => $dossierFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('service_dossier'), 'list', 'GET', '/api/governance/compliance/services', 'app:governance:compliance.access', 'dossier.list', [
                        'query' => $query(['criticality' => 'criticality', 'environment' => 'environment'], ['name', 'ciNumber'], ['name'], 'name', 'asc'),
                    ]),
                    $method($objectId('service_dossier'), 'read', 'GET', '/api/governance/compliance/services/{id}', 'app:governance:compliance.access', 'dossier.read'),
                    $method($objectId('service_dossier'), 'management_review_pack', 'GET', '/api/governance/compliance/services/{id}/management-review-pack', 'app:governance:compliance.access', 'dossier.review_pack'),
                    $method($objectId('service_dossier'), 'management_review_pack_pdf', 'GET', '/api/governance/compliance/services/{id}/management-review-pack/pdf', 'app:governance:compliance.access', 'download.review_pack_pdf'),
                ],
            ],
            [
                'id' => $objectId('evidence'), 'label' => 'Evidence manifest', 'icon' => 'bi-file-earmark-lock', 'scope' => 'tenant',
                'description' => 'Verified evidence manifest/bundle pinned to an approved assessment and Doc Drawer evidence snapshot.',
                'fields' => $evidenceFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('evidence'), 'read', 'GET', '/api/governance/compliance/evidence/{id}', 'app:governance:compliance.access', 'evidence.read'),
                    $method($objectId('evidence'), 'bundle', 'GET', '/api/governance/compliance/evidence/{id}/bundle', 'app:governance:compliance.access', 'download.evidence_bundle'),
                ],
            ],
            [
                'id' => $objectId('audit_ledger'), 'label' => 'Audit and evidence ledger', 'icon' => 'bi-journal-text', 'scope' => 'tenant',
                'description' => 'Unified governance audit/evidence ledger, sources, evidence index, retention KPIs, exceptions and JSON/CSV exports.',
                'fields' => $auditFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('audit_ledger'), 'compliance_audit', 'GET', '/api/governance/compliance/audit', 'app:governance:compliance.access', 'audit.compliance', [
                        'query' => $query(['q' => 'q', 'source' => 'source', 'evidenceSource' => 'evidenceSource', 'category' => 'category', 'severity' => 'severity', 'from' => 'from', 'to' => 'to'], ['search'], ['generatedAt'], 'generatedAt', 'desc'),
                    ]),
                    $method($objectId('audit_ledger'), 'read', 'GET', '/api/governance/audit', 'app:governance:audit.access', 'audit.ledger', [
                        'query' => $query(['q' => 'q', 'source' => 'source', 'evidenceSource' => 'evidenceSource', 'category' => 'category', 'severity' => 'severity', 'from' => 'from', 'to' => 'to'], ['search'], ['generatedAt'], 'generatedAt', 'desc'),
                    ]),
                    $method($objectId('audit_ledger'), 'export', 'GET', '/api/governance/audit/export', 'app:governance:audit.access', 'download.audit_export', [
                        'query' => $query(['format' => ['field' => 'format', 'operators' => ['eq']], 'entity' => ['field' => 'entity', 'operators' => ['eq']], 'q' => 'q', 'source' => 'source', 'evidenceSource' => 'evidenceSource', 'category' => 'category', 'severity' => 'severity', 'from' => 'from', 'to' => 'to'], ['search'], ['generatedAt'], 'generatedAt', 'desc'),
                    ]),
                ],
            ],
        ];

        $routes = [];
        $route = static function (string $id, string $httpMethod, string $path) use (&$routes, $routeHandler): void {
            $routes[] = [
                'id' => 'app:governance:route.' . $id,
                'httpMethod' => $httpMethod,
                'path' => $path,
                'classification' => 'public',
                'handler' => $routeHandler($id),
                'description' => 'Public privacy trust-centre route; tenant resolution and signed-token validation are enforced by PrivacyRequestService/PrivacyController.',
                'metadata' => ['public' => true],
            ];
        };
        $route('privacy_unsubscribe', 'POST', '/api/privacy/unsubscribe');
        $route('privacy_request_options', 'GET', '/api/privacy/request-options');
        $route('privacy_request_submit', 'POST', '/api/privacy/requests');
        $route('privacy_request_status', 'GET', '/api/privacy/requests/status');
        $route('privacy_request_verify', 'POST', '/api/privacy/requests/verify');
        $route('privacy_request_export', 'GET', '/api/privacy/requests/export');

        $screen = static function (string $id, string $object, string $kind, string $title, string $subtitle, array $metadata, array $extra = []): array {
            return array_merge(['id' => 'app:governance:screen.' . $id, 'object' => $object, 'kind' => $kind, 'title' => $title, 'subtitle' => $subtitle, 'metadata' => $metadata], $extra);
        };
        $nav = static fn (string $group, string $key, string $label, string $icon, int $order): array => [
            'group' => $group, 'key' => $key, 'label' => $label, 'icon' => $icon, 'order' => $order,
        ];
        $slot = static fn (string $id, string $component, string $label): array => [
            'id' => $id, 'region' => 'main', 'component' => $component, 'kind' => 'custom', 'label' => $label, 'metadata' => [],
        ];
        $screens = [
            $screen('lifecycle', $objectId('lifecycle'), 'custom', 'Data lifecycle', 'Retention policies, archive stages, legal holds and lifecycle approvals', [
                'route' => '/governance', 'operation' => 'read',
                'nav' => $nav('governance', 'lifecycle', 'Lifecycle', 'bi-archive', 10),
            ], ['slots' => [$slot('governance_lifecycle_page', 'governance-lifecycle', 'Governance lifecycle')]]),
            $screen('compliance', $objectId('compliance'), 'custom', 'Compliance', 'Frameworks, templates, assessments, findings, obligations and schedules', [
                'route' => '/governance/compliance', 'operation' => 'read',
                'nav' => $nav('governance', 'compliance', 'Compliance', 'bi-clipboard2-check', 20),
            ], ['slots' => [$slot('governance_compliance_page', 'governance-compliance', 'Governance compliance')]]),
            $screen('services', $objectId('service_dossier'), 'custom', 'Service governance', 'Service compliance dossiers and management review packs', [
                'route' => '/governance/services', 'operation' => 'list',
                'nav' => $nav('governance', 'services', 'Services', 'bi-diagram-3', 30),
            ], ['slots' => [$slot('governance_service_dossiers_page', 'governance-service-dossiers', 'Governance service dossiers')]]),
            $screen('service_dossier', $objectId('service_dossier'), 'custom', 'Service dossier', 'Service compliance dossier and management review pack', [
                'route' => '/governance/services/:id', 'operation' => 'read',
            ], ['slots' => [$slot('governance_service_dossier_page', 'governance-service-dossier', 'Governance service dossier')]]),
            $screen('audit', $objectId('audit_ledger'), 'custom', 'Audit & evidence', 'Unified governance audit/evidence ledger, sources and exports', [
                'route' => '/governance/audit', 'operation' => 'read',
                'nav' => $nav('governance', 'audit', 'Audit & evidence', 'bi-journal-text', 40),
            ], ['slots' => [$slot('governance_audit_page', 'governance-audit', 'Governance audit ledger')]]),
            $screen('privacy', $objectId('privacy_request'), 'custom', 'Privacy & data rights queue', 'Cross-app privacy request queue and subject-rights workflows', [
                'route' => '/governance/privacy', 'operation' => 'list',
                'nav' => $nav('governance', 'privacy', 'Privacy & data rights', 'bi-person-lock', 50),
            ], ['slots' => [$slot('governance_privacy_page', 'governance-privacy', 'Governance privacy queue')]]),
        ];

        return [
            'appId' => 'governance',
            'schemaVersion' => 1,
            'modelVersion' => '2026.12',
            'objects' => $objects,
            'capabilities' => $capabilities,
            'rolePacks' => $rolePacks,
            'roleSlots' => $roleSlots,
            'attributes' => $attributes,
            'relations' => $relations,
            'contextProviders' => $contextProviders,
            'screens' => $screens,
            'routes' => $routes,
            'metadata' => [
                'apiPrefix' => '/api/governance',
                'landing' => 'app:governance:screen.lifecycle',
                'navigationGroups' => [
                    ['id' => 'governance', 'label' => 'Governance', 'icon' => 'bi-shield-check', 'order' => 10],
                ],
            ],
        ];
    }
}
