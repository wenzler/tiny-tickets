<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

/**
 * Declarative Scope Crepe AppModel (#145): projects, work items, sprints,
 * standups, ceremonies/records, portfolio roadmap/report and PRINCE2 v7
 * governance objects, role pack, contextual PRINCE2 role slots, context
 * provider declarations, queries, screens/custom slots and generated routes.
 */
final class ScopeCrepeAppModel
{
    /** @param callable(string,string,string): mixed $handler */
    public static function definition(callable $handler): array
    {
        $scopes = ['tenant', 'project', 'team', 'team_subtree', 'owner', 'consuming_team'];
        $actors = ['user', 'service_account', 'delegated_app'];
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
                    $type = in_array($name, ['archived', 'isEpic', 'isDone', 'isBoard', 'board', 'done', 'canManage'], true)
                        ? 'boolean'
                        : 'string';
                    if (in_array($name, ['capacityPoints', 'storyPoints', 'sprintLengthDays', 'doneCount', 'itemCount', 'total', 'number', 'rank', 'version'], true)) {
                        $type = 'integer';
                    } elseif (in_array($name, ['hourlyRate', 'estimateHours', 'remainingHours', 'committedPoints', 'completedPoints'], true)) {
                        $type = 'number';
                    }
                    $out[] = $field($name, $type);
                }
            }
            return $out;
        };
        $query = static function (array $filters = [], array $search = [], array $sorts = [], ?string $defaultSort = null, string $defaultOrder = 'desc', int $defaultLimit = 100, ?array $scopeKinds = null) use ($scopes): array {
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
                'scopeKinds' => $scopeKinds ?? $scopes,
            ];
        };
        $method = static function (string $objectId, string $operation, string $httpMethod, string $path, string $capability, string $kind, array $extra = []) use ($handler, $scopes): array {
            $base = [
                'operation' => $operation,
                'httpMethod' => $httpMethod,
                'path' => $path,
                'handler' => $handler($objectId, $operation, $kind),
                'capability' => $capability,
                'scopeKinds' => $extra['scopeKinds'] ?? $scopes,
                'metadata' => ['target' => 'provider'],
            ];
            if (isset($extra['query'])) $base['query'] = $extra['query'];
            if (isset($extra['action'])) $base['action'] = $extra['action'];
            if (isset($extra['input'])) $base['input'] = $extra['input'];
            if (array_key_exists('mutating', $extra)) $base['metadata']['mutating'] = (bool) $extra['mutating'];
            return $base;
        };
        $objectId = static fn (string $name): string => 'app:scope_crepe:' . $name;

        $capabilities = [
            ['id' => 'app:scope_crepe:projects.view', 'label' => 'View Scope Crepe projects', 'description' => 'Read accessible projects, work items, sprints, ceremonies, roadmaps and PRINCE2 governance.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:scope_crepe:projects.work', 'label' => 'Work on Scope Crepe projects', 'description' => 'Create and update work items, standups, PRINCE2 products/registers/decisions and project work.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:scope_crepe:projects.ceremonies', 'label' => 'Facilitate Scope Crepe ceremonies', 'description' => 'Plan, start, complete and delete sprints and run methodology ceremonies.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:scope_crepe:projects.manage', 'label' => 'Manage Scope Crepe projects', 'description' => 'Create, configure, archive, restore and administer project access and PRINCE2 governance settings.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:scope_crepe:prince2.board.decide', 'label' => 'Decide PRINCE2 board decisions', 'description' => 'Contextual decision right for assigned PRINCE2 project board roles.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:scope_crepe:prince2.govern', 'label' => 'Direct PRINCE2 governance', 'description' => 'Contextual decision right for PRINCE2 board direction and tolerance oversight.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:scope_crepe:prince2.manage', 'label' => 'Manage PRINCE2 governance', 'description' => 'Contextual decision right for PRINCE2 project management products and tolerances.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:scope_crepe:prince2.assure', 'label' => 'Assure PRINCE2 governance', 'description' => 'Contextual decision right for independent PRINCE2 project assurance.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
            ['id' => 'app:scope_crepe:prince2.deliver', 'label' => 'Deliver PRINCE2 products', 'description' => 'Contextual decision right for PRINCE2 team management and product delivery.', 'scopeKinds' => $scopes, 'actorKinds' => $actors],
        ];

        $allCaps = array_column($capabilities, 'id');
        $managerCaps = ['app:scope_crepe:projects.view','app:scope_crepe:projects.work','app:scope_crepe:projects.ceremonies','app:scope_crepe:projects.manage','app:scope_crepe:prince2.board.decide','app:scope_crepe:prince2.govern','app:scope_crepe:prince2.manage'];
        $ceremonyCaps = ['app:scope_crepe:projects.view','app:scope_crepe:projects.work','app:scope_crepe:projects.ceremonies'];
        $memberCaps = ['app:scope_crepe:projects.view','app:scope_crepe:projects.work','app:scope_crepe:prince2.deliver'];
        $rolePacks = [[
            'id' => 'app:scope_crepe:role_pack.core',
            'label' => 'Scope Crepe roles',
            'version' => '2026.12',
            'description' => 'App-owned Scope Crepe project capability roles with tenant/project/team/owner/consuming scopes and contextual PRINCE2 role slots.',
            'metadata' => [
                // Project-scoped persisted assignments and project ACLs are
                // projected to tenant-scoped AppModel capability edges so the
                // generic runtime can reach ProjectAccessService, which keeps
                // the fine-grained project/ACL row scope boundary.
                'capabilityRoleMappings' => [
                    'core:master_administrator' => ['roleId' => 'app:scope_crepe:tenant_admin', 'scopeType' => 'tenant'],
                    'core:tenant_administrator' => ['roleId' => 'app:scope_crepe:tenant_admin', 'scopeType' => 'tenant'],
                    'core:platform_administrator' => ['roleId' => 'app:scope_crepe:tenant_admin', 'scopeType' => 'tenant'],
                    'app:scope_crepe:project_manager' => ['roleId' => 'app:scope_crepe:project_manager', 'scopeType' => 'tenant'],
                    'app:scope_crepe:project_product_owner' => ['roleId' => 'app:scope_crepe:project_product_owner', 'scopeType' => 'tenant'],
                    'app:scope_crepe:project_coordinator' => ['roleId' => 'app:scope_crepe:project_coordinator', 'scopeType' => 'tenant'],
                    'app:scope_crepe:project_member' => ['roleId' => 'app:scope_crepe:project_member', 'scopeType' => 'tenant'],
                ],
            ],
            'roles' => [
                'app:scope_crepe:project_manager' => [
                    'id' => 'app:scope_crepe:project_manager', 'label' => 'Project Manager',
                    'description' => 'Owns delivery projects: configures methodology, work items, sprints, roadmap, PRINCE2 governance and team membership.',
                    'capabilities' => $managerCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 37, 'color' => 'primary', 'landingRoutes' => ['scope_crepe' => '/projects']],
                ],
                'app:scope_crepe:project_product_owner' => [
                    'id' => 'app:scope_crepe:project_product_owner', 'label' => 'Project Product Owner',
                    'description' => 'Prioritises the project backlog and roadmap and runs project planning and review ceremonies.',
                    'capabilities' => $ceremonyCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 34, 'color' => 'info'],
                ],
                'app:scope_crepe:project_coordinator' => [
                    'id' => 'app:scope_crepe:project_coordinator', 'label' => 'Project Coordinator',
                    'description' => 'Plans sprints, facilitates standups and sprint reviews and keeps delivery work items moving.',
                    'capabilities' => $ceremonyCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 31, 'color' => 'primary'],
                ],
                'app:scope_crepe:project_member' => [
                    'id' => 'app:scope_crepe:project_member', 'label' => 'Project Member',
                    'description' => 'Updates assigned work items, comments, posts standup notes and delivers PRINCE2 team products.',
                    'capabilities' => $memberCaps,
                    'allowedScopes' => $scopes, 'allowedActorKinds' => $actors,
                    'metadata' => ['rank' => 21, 'color' => 'success'],
                ],
                'app:scope_crepe:tenant_admin' => [
                    'id' => 'app:scope_crepe:tenant_admin', 'label' => 'Scope Crepe tenant administrator',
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
                'id' => 'app:scope_crepe:slot.executive', 'label' => 'PRINCE2 Executive', 'objectType' => $objectId('project'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => ['app:scope_crepe:slot.project_manager', 'app:scope_crepe:slot.project_assurance'],
                'decisionRights' => ['app:scope_crepe:prince2.board.decide', 'app:scope_crepe:prince2.govern'],
                'metadata' => ['roleKey' => 'executive', 'board' => true, 'stage' => 'directing', 'obligations' => [['type' => 'audit']]],
                'eligibility' => [
                    ['attribute' => 'app:scope_crepe:attr.project.governance_framework', 'op' => 'eq', 'value' => 'prince2'],
                    ['attribute' => 'app:scope_crepe:attr.project.archived', 'op' => 'eq', 'value' => false],
                ],
            ],
            [
                'id' => 'app:scope_crepe:slot.senior_user', 'label' => 'PRINCE2 Senior User', 'objectType' => $objectId('project'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => [],
                'decisionRights' => ['app:scope_crepe:prince2.board.decide', 'app:scope_crepe:prince2.govern'],
                'metadata' => ['roleKey' => 'senior_user', 'board' => true, 'stage' => 'directing', 'obligations' => [['type' => 'audit']]],
                'eligibility' => [
                    ['attribute' => 'app:scope_crepe:attr.project.governance_framework', 'op' => 'eq', 'value' => 'prince2'],
                    ['attribute' => 'app:scope_crepe:attr.project.archived', 'op' => 'eq', 'value' => false],
                ],
            ],
            [
                'id' => 'app:scope_crepe:slot.senior_supplier', 'label' => 'PRINCE2 Senior Supplier', 'objectType' => $objectId('project'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => [],
                'decisionRights' => ['app:scope_crepe:prince2.board.decide', 'app:scope_crepe:prince2.govern'],
                'metadata' => ['roleKey' => 'senior_supplier', 'board' => true, 'stage' => 'directing', 'obligations' => [['type' => 'audit']]],
                'eligibility' => [
                    ['attribute' => 'app:scope_crepe:attr.project.governance_framework', 'op' => 'eq', 'value' => 'prince2'],
                    ['attribute' => 'app:scope_crepe:attr.project.archived', 'op' => 'eq', 'value' => false],
                ],
            ],
            [
                'id' => 'app:scope_crepe:slot.project_manager', 'label' => 'PRINCE2 Project Manager', 'objectType' => $objectId('project'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => ['app:scope_crepe:slot.executive', 'app:scope_crepe:slot.project_assurance'],
                'decisionRights' => ['app:scope_crepe:prince2.manage'],
                'metadata' => ['roleKey' => 'project_manager', 'board' => false, 'stage' => 'managing', 'toleranceAuthority' => 'within', 'obligations' => [['type' => 'audit']]],
                'eligibility' => [
                    ['attribute' => 'app:scope_crepe:attr.project.governance_framework', 'op' => 'eq', 'value' => 'prince2'],
                    ['attribute' => 'app:scope_crepe:attr.project.archived', 'op' => 'eq', 'value' => false],
                ],
            ],
            [
                'id' => 'app:scope_crepe:slot.team_manager', 'label' => 'PRINCE2 Team Manager', 'objectType' => $objectId('project'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => ['app:scope_crepe:slot.project_assurance'],
                'decisionRights' => ['app:scope_crepe:prince2.deliver'],
                'metadata' => ['roleKey' => 'team_manager', 'board' => false, 'stage' => 'delivering', 'obligations' => [['type' => 'audit']]],
                'eligibility' => [
                    ['attribute' => 'app:scope_crepe:attr.project.governance_framework', 'op' => 'eq', 'value' => 'prince2'],
                    ['attribute' => 'app:scope_crepe:attr.project.archived', 'op' => 'eq', 'value' => false],
                ],
            ],
            [
                'id' => 'app:scope_crepe:slot.project_assurance', 'label' => 'PRINCE2 Project Assurance', 'objectType' => $objectId('project'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => ['app:scope_crepe:slot.executive', 'app:scope_crepe:slot.project_manager', 'app:scope_crepe:slot.team_manager'],
                'decisionRights' => ['app:scope_crepe:prince2.assure'],
                'metadata' => ['roleKey' => 'project_assurance', 'board' => false, 'stage' => 'controlling', 'independent' => true, 'obligations' => [['type' => 'audit']]],
                'eligibility' => [
                    ['attribute' => 'app:scope_crepe:attr.project.governance_framework', 'op' => 'eq', 'value' => 'prince2'],
                    ['attribute' => 'app:scope_crepe:attr.project.archived', 'op' => 'eq', 'value' => false],
                ],
            ],
            [
                'id' => 'app:scope_crepe:slot.change_authority', 'label' => 'PRINCE2 Change Authority', 'objectType' => $objectId('project'),
                'allowedPrincipalKinds' => ['user'], 'minOccupants' => 0, 'maxOccupants' => 1,
                'incompatibleWith' => ['app:scope_crepe:slot.project_manager'],
                'decisionRights' => ['app:scope_crepe:prince2.board.decide', 'app:scope_crepe:prince2.govern'],
                'metadata' => ['roleKey' => 'change_authority', 'board' => true, 'stage' => 'controlling', 'toleranceAuthority' => 'delegated', 'obligations' => [['type' => 'audit']]],
                'eligibility' => [
                    ['attribute' => 'app:scope_crepe:attr.project.governance_framework', 'op' => 'eq', 'value' => 'prince2'],
                    ['attribute' => 'app:scope_crepe:attr.project.archived', 'op' => 'eq', 'value' => false],
                ],
            ],
        ];

        $attributes = [
            ['id' => 'app:scope_crepe:attr.actor.team_ids', 'label' => 'Scope Crepe actor teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.actor.member_teams', 'label' => 'Scope Crepe member teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.actor.manager_teams', 'label' => 'Scope Crepe managed teams', 'namespace' => 'team', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.actor.is_manager', 'label' => 'Scope Crepe team manager', 'namespace' => 'subject', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.actor.project_ids', 'label' => 'Scope Crepe accessible project ids', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.actor.project_roles', 'label' => 'Scope Crepe project roles', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.project.id', 'label' => 'Active project id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.project.type', 'label' => 'Project methodology', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.project.status', 'label' => 'Project status', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.project.archived', 'label' => 'Project archived', 'namespace' => 'resource', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.project.governance_framework', 'label' => 'Project governance framework', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.project.lead_id', 'label' => 'Project lead id', 'namespace' => 'resource', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.project.member_ids', 'label' => 'Project member ids', 'namespace' => 'resource', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.prince2.board_roles', 'label' => 'Assigned PRINCE2 board roles', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.prince2.roles', 'label' => 'Assigned PRINCE2 roles', 'namespace' => 'subject', 'type' => 'string_list', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.prince2.stage', 'label' => 'PRINCE2 stage', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.prince2.tailoring_size', 'label' => 'PRINCE2 tailoring size', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.prince2.tolerance_status', 'label' => 'PRINCE2 tolerance status', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.prince2.tolerance_exceeded', 'label' => 'PRINCE2 tolerance exceeded', 'namespace' => 'environment', 'type' => 'boolean', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.workspace.type', 'label' => 'Active workspace type', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
            ['id' => 'app:scope_crepe:attr.workspace.id', 'label' => 'Active workspace id', 'namespace' => 'environment', 'type' => 'string', 'source' => 'context'],
        ];
        $relations = [
            ['id' => 'app:scope_crepe:rel.manager_teams', 'label' => 'Manager teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:scope_crepe:rel.member_teams', 'label' => 'Member teams', 'fromType' => 'principal', 'toType' => 'team', 'scopeKind' => 'team', 'traversal' => 'direct', 'resolver' => 'membership', 'maxDepth' => 1],
            ['id' => 'app:scope_crepe:rel.project_owner_teams', 'label' => 'Project owner teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'owner', 'traversal' => 'direct', 'resolver' => 'ownership', 'maxDepth' => 1],
            ['id' => 'app:scope_crepe:rel.project_shared_teams', 'label' => 'Project shared teams', 'fromType' => '*', 'toType' => 'team', 'scopeKind' => 'consuming_team', 'traversal' => 'direct', 'resolver' => 'sharing', 'maxDepth' => 1],
        ];
        $contextProviders = [[
            'id' => 'app:scope_crepe:context.project', 'label' => 'Scope Crepe project/PRINCE2/team context', 'source' => 'app',
            'description' => 'Supplies project methodology/state/archive/lead/members, PRINCE2 roles/tailoring/tolerances, accessible project ids and team ownership context.',
            'attributes' => array_column($attributes, 'id'),
            'relations' => array_column($relations, 'id'),
        ]];

        $projectFields = $fields([
            'id', 'tenantId', 'key', 'name', 'description', 'type', 'typeLabel', 'typeIcon', 'typeColor', 'status', 'statusLabel', 'statusColor', 'statusIcon',
            'leadId', 'leadName', 'memberIds' => ['type' => 'json'], 'members' => ['type' => 'json'], 'startDate', 'targetDate', 'currentPhase', 'currentPhaseLabel',
            'sprintLengthDays', 'wipLimits' => ['type' => 'json'], 'hourlyRate', 'currency', 'effectiveCurrency', 'governanceFramework', 'prince2Governance' => ['type' => 'boolean'],
            'archived', 'stats' => ['type' => 'json'], 'forecast' => ['type' => 'json'], 'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'],
            'capabilities' => ['type' => 'json'], 'ceremonies' => ['type' => 'json'], 'allowedStatuses' => ['type' => 'json'], 'phases' => ['type' => 'json'], 'methodology' => ['type' => 'json'],
            'linkedIncidents' => ['type' => 'json'], 'linkedProblems' => ['type' => 'json'], 'recentCeremonyRecords' => ['type' => 'json'], 'ceremonyRecordCount' => ['type' => 'integer'],
            'projects' => ['type' => 'json'], 'counts' => ['type' => 'json'], 'total' => ['type' => 'integer'],
            'createdAt', 'updatedAt', 'includeArchived' => ['type' => 'boolean'], 'from', 'to', 'interval',
        ]);
        $roadmapFields = $fields([
            'id', 'tenantId', 'epics' => ['type' => 'json'], 'projects' => ['type' => 'json'], 'availableProjects' => ['type' => 'json'],
            'dependencies' => ['type' => 'json'], 'range' => ['type' => 'json'], 'total' => ['type' => 'integer'], 'filters' => ['type' => 'json'],
            'access' => ['type' => 'json'], 'projectId', 'type', 'projectStatus', 'status', 'reference',
        ]);
        $reportFields = $fields([
            'id', 'tenantId', 'projects' => ['type' => 'json'], 'availableProjects' => ['type' => 'json'], 'totals' => ['type' => 'json'],
            'currencyTotals' => ['type' => 'json'], 'total' => ['type' => 'integer'], 'generatedAt', 'access' => ['type' => 'json'],
            'projectId', 'type', 'status', 'includeArchived' => ['type' => 'boolean'],
        ]);
        $workItemFields = $fields([
            'id', 'tenantId', 'projectId', 'projectKey', 'projectName', 'number', 'reference', 'type', 'typeLabel', 'typeIcon', 'typeColor', 'isEpic',
            'title', 'description', 'status', 'statusLabel', 'statusIcon', 'statusColor', 'statusCategory', 'isDone', 'priority', 'priorityLabel', 'priorityRank',
            'assigneeId', 'assigneeName', 'reporterId', 'reporterName', 'epicId', 'epicReference', 'epicTitle', 'parentId', 'parentReference', 'parentTitle',
            'sprintId', 'sprintName', 'storyPoints', 'estimateHours', 'remainingHours', 'startDate', 'dueDate', 'labels' => ['type' => 'json'],
            'dependsOnIds' => ['type' => 'json'], 'dependsOn' => ['type' => 'json'], 'dependencyBlocked' => ['type' => 'boolean'], 'acceptanceCriteria',
            'phase', 'phaseLabel', 'rank', 'completedAt', 'commentCount', 'comments' => ['type' => 'json'], 'events' => ['type' => 'json'],
            'createdAt', 'updatedAt', 'archived', 'access' => ['type' => 'json'], 'permissions' => ['type' => 'json'],
            'dependents' => ['type' => 'json'], 'epic' => ['type' => 'json'], 'parent' => ['type' => 'json'], 'children' => ['type' => 'json'],
        ]);
        $sprintFields = $fields([
            'id', 'tenantId', 'projectId', 'name', 'goal', 'status', 'statusLabel', 'statusColor', 'startDate', 'endDate',
            'capacityPoints', 'committedPoints', 'completedPoints', 'itemCount', 'doneCount', 'reviewNotes', 'retrospective',
            'checklistChecked', 'checklistTotal', 'startedAt', 'completedAt', 'createdAt', 'updatedAt', 'requestedBy', 'backdrop', 'backdropSize',
            'items' => ['type' => 'json'], 'access' => ['type' => 'json'], 'permissions' => ['type' => 'json'],
            'sprints' => ['type' => 'json'], 'plannedSprints' => ['type' => 'json'], 'completedSprints' => ['type' => 'json'], 'backlog' => ['type' => 'json'],
            'project' => ['type' => 'json'], 'total' => ['type' => 'integer'], 'from', 'to', 'interval',
        ]);
        $standupFields = $fields([
            'id', 'tenantId', 'projectId', 'date', 'userId', 'yesterday', 'today', 'blockers', 'createdAt', 'updatedAt',
            'project' => ['type' => 'json'], 'checklist' => ['type' => 'json'], 'own' => ['type' => 'json'], 'currentNotes' => ['type' => 'json'],
            'session' => ['type' => 'json'], 'team' => ['type' => 'json'], 'totalPrepared' => ['type' => 'integer'], 'recent' => ['type' => 'json'],
            'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'],
        ]);
        $ceremonyFields = $fields([
            'id', 'tenantId', 'projectId', 'ceremonyId', 'contextId', 'sprintId', 'status', 'definition' => ['type' => 'json'], 'definitions' => ['type' => 'json'],
            'session' => ['type' => 'json'], 'items' => ['type' => 'json'], 'sprints' => ['type' => 'json'], 'users' => ['type' => 'json'],
            'project' => ['type' => 'json'], 'recordCount' => ['type' => 'integer'], 'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'],
            'date', 'createdAt', 'updatedAt',
        ]);
        $ceremonyRecordFields = $fields([
            'id', 'tenantId', 'projectId', 'ceremonyId', 'sprintId', 'contextId', 'status', 'summary', 'facilitatorId', 'facilitatorName',
            'startedAt', 'completedAt', 'createdAt', 'updatedAt', 'steps' => ['type' => 'json'], 'decisionLog' => ['type' => 'json'],
            'actionItems' => ['type' => 'json'], 'refinedItems' => ['type' => 'json'], 'definition' => ['type' => 'json'],
            'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'], 'records' => ['type' => 'json'], 'total' => ['type' => 'integer'],
            'counts' => ['type' => 'json'], 'selectedId', 'sprints' => ['type' => 'json'], 'project' => ['type' => 'json'], 'record' => ['type' => 'json'],
            'date',
        ]);
        $prince2Fields = $fields([
            'id', 'tenantId', 'projectId', 'framework', 'tailoring' => ['type' => 'json'], 'principles' => ['type' => 'json'], 'roles' => ['type' => 'json'],
            'tolerances' => ['type' => 'json'], 'escalations' => ['type' => 'json'], 'products' => ['type' => 'json'], 'registers' => ['type' => 'json'],
            'decisions' => ['type' => 'json'], 'events' => ['type' => 'json'], 'processes' => ['type' => 'json'], 'config' => ['type' => 'json'],
            'options' => ['type' => 'json'], 'summary' => ['type' => 'json'], 'permissions' => ['type' => 'json'], 'access' => ['type' => 'json'],
            'project' => ['type' => 'json'], 'prince2Governance' => ['type' => 'boolean'],
        ]);
        $prince2ProductFields = $fields([
            'id', 'tenantId', 'projectId', 'type', 'typeLabel', 'title', 'description', 'status', 'statusLabel', 'version', 'ownerId', 'ownerName',
            'stage', 'dueDate', 'content', 'linkedWorkItemIds' => ['type' => 'json'], 'linkedSprintIds' => ['type' => 'json'],
            'linkedProductIds' => ['type' => 'json'], 'linkedProductId', 'linkedWorkItemId', 'approvedBy', 'approvedByName', 'approvedAt',
            'createdBy', 'createdByName', 'createdAt', 'updatedAt', 'events' => ['type' => 'json'], 'access' => ['type' => 'json'], 'product' => ['type' => 'json'],
        ]);
        $prince2RegisterFields = $fields([
            'id', 'tenantId', 'projectId', 'registerType', 'registerTypeLabel', 'reference', 'title', 'description', 'status', 'priority', 'severity',
            'likelihood', 'impact', 'ownerId', 'ownerName', 'dueDate', 'linkedProductId', 'linkedWorkItemId', 'plannedValue', 'actualValue',
            'createdBy', 'createdByName', 'createdAt', 'updatedAt', 'events' => ['type' => 'json'], 'access' => ['type' => 'json'], 'entry' => ['type' => 'json'],
        ]);
        $prince2DecisionFields = $fields([
            'id', 'tenantId', 'projectId', 'type', 'typeLabel', 'title', 'context', 'stage', 'status', 'statusLabel', 'toleranceStatus', 'exceededTolerances' => ['type' => 'json'],
            'requestedBy', 'requestedByName', 'requestedAt', 'decidedBy', 'decidedByName', 'decidedAt', 'decision', 'rationale', 'snapshot' => ['type' => 'json'],
            'finalSnapshot' => ['type' => 'json'], 'events' => ['type' => 'json'], 'access' => ['type' => 'json'], 'decisionRecord' => ['type' => 'json'],
        ]);

        $objects = [
            [
                'id' => $objectId('project'), 'label' => 'Project', 'icon' => 'bi-kanban-fill', 'scope' => 'tenant',
                'description' => 'Scope Crepe delivery project with methodology, portfolio stats and linked delivery governance.',
                'fields' => $projectFields, 'forms' => ['create' => 'project', 'edit' => 'project'],
                'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('project'), 'list', 'GET', '/api/projects', 'app:scope_crepe:projects.view', 'project.overview', [
                        'query' => $query(['type' => 'type', 'status' => 'status', 'includeArchived' => 'includeArchived'], ['name', 'key', 'description'], ['key', 'name', 'updatedAt'], 'key', 'asc'),
                    ]),
                    $method($objectId('project'), 'create', 'POST', '/api/projects', 'app:scope_crepe:projects.manage', 'project.create', [
                        'action' => ['placement' => 'global', 'label' => 'New project'],
                    ]),
                    $method($objectId('project'), 'read', 'GET', '/api/projects/{id}', 'app:scope_crepe:projects.view', 'project.show'),
                    $method($objectId('project'), 'update', 'PATCH', '/api/projects/{id}', 'app:scope_crepe:projects.manage', 'project.update'),
                    $method($objectId('project'), 'access', 'GET', '/api/projects/{id}/access', 'app:scope_crepe:projects.manage', 'project.access'),
                    $method($objectId('project'), 'update_access', 'PATCH', '/api/projects/{id}/access', 'app:scope_crepe:projects.manage', 'project.update_access'),
                    $method($objectId('project'), 'archive', 'POST', '/api/projects/{id}/archive', 'app:scope_crepe:projects.manage', 'project.archive'),
                    $method($objectId('project'), 'restore', 'POST', '/api/projects/{id}/restore', 'app:scope_crepe:projects.manage', 'project.restore'),
                    $method($objectId('project'), 'forecast', 'GET', '/api/projects/{id}/forecast', 'app:scope_crepe:projects.view', 'project.forecast'),
                    $method($objectId('project'), 'forecast_series', 'GET', '/api/projects/{id}/forecast-series', 'app:scope_crepe:projects.view', 'project.forecast_series', [
                        'query' => $query(['from' => 'from', 'to' => 'to', 'interval' => 'interval'], [], ['createdAt'], 'createdAt', 'asc', 100),
                    ]),
                    $method($objectId('project'), 'board', 'GET', '/api/projects/{id}/board', 'app:scope_crepe:projects.view', 'project.board'),
                    $method($objectId('project'), 'backlog', 'GET', '/api/projects/{id}/backlog', 'app:scope_crepe:projects.view', 'project.backlog'),
                ],
            ],
            [
                'id' => $objectId('roadmap'), 'label' => 'Roadmap', 'icon' => 'bi-signpost-split', 'scope' => 'tenant',
                'fields' => $roadmapFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('roadmap'), 'list', 'GET', '/api/projects/roadmap', 'app:scope_crepe:projects.view', 'roadmap.list', [
                        'query' => $query(['projectId' => 'projectId', 'type' => 'type', 'projectStatus' => 'projectStatus', 'status' => 'status'], [], ['reference'], 'reference', 'asc'),
                    ]),
                ],
            ],
            [
                'id' => $objectId('portfolio_report'), 'label' => 'Portfolio delivery report', 'icon' => 'bi-clipboard-data', 'scope' => 'tenant',
                'fields' => $reportFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('portfolio_report'), 'list', 'GET', '/api/projects/report', 'app:scope_crepe:projects.view', 'report.list', [
                        'query' => $query(['projectId' => 'projectId', 'type' => 'type', 'status' => 'status', 'includeArchived' => 'includeArchived'], [], ['id'], 'id', 'asc'),
                    ]),
                ],
            ],
            [
                'id' => $objectId('work_item'), 'label' => 'Work item', 'icon' => 'bi-list-task', 'scope' => 'tenant', 'parent' => $objectId('project'),
                'fields' => $workItemFields, 'forms' => ['create' => 'work_item', 'edit' => 'work_item'],
                'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('work_item'), 'list', 'GET', '/api/work-items', 'app:scope_crepe:projects.view', 'work_item.list', [
                        'query' => $query(['projectId' => 'projectId', 'type' => 'type', 'status' => 'status', 'sprintId' => 'sprintId', 'epicId' => 'epicId', 'assigneeId' => 'assigneeId'], ['reference', 'title', 'description'], ['reference', 'rank', 'title', 'updatedAt'], 'reference', 'asc'),
                    ]),
                    $method($objectId('work_item'), 'create', 'POST', '/api/projects/{id}/work-items', 'app:scope_crepe:projects.work', 'work_item.create', [
                        'action' => ['placement' => 'global', 'label' => 'New work item'],
                    ]),
                    $method($objectId('work_item'), 'read', 'GET', '/api/work-items/{id}', 'app:scope_crepe:projects.view', 'work_item.show'),
                    $method($objectId('work_item'), 'update', 'PATCH', '/api/work-items/{id}', 'app:scope_crepe:projects.work', 'work_item.update'),
                    $method($objectId('work_item'), 'move', 'POST', '/api/work-items/{id}/move', 'app:scope_crepe:projects.work', 'work_item.move', [
                        'action' => ['placement' => 'detail', 'label' => 'Move work item'],
                    ]),
                    $method($objectId('work_item'), 'comment', 'POST', '/api/work-items/{id}/comments', 'app:scope_crepe:projects.work', 'work_item.comment', [
                        'action' => ['placement' => 'detail', 'label' => 'Add comment'],
                    ]),
                    $method($objectId('work_item'), 'delete', 'DELETE', '/api/work-items/{id}', 'app:scope_crepe:projects.work', 'work_item.delete'),
                ],
            ],
            [
                'id' => $objectId('sprint'), 'label' => 'Sprint', 'icon' => 'bi-calendar2-range', 'scope' => 'tenant', 'parent' => $objectId('project'),
                'fields' => $sprintFields, 'forms' => ['create' => 'sprint', 'edit' => 'sprint'],
                'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('sprint'), 'list', 'GET', '/api/projects/{id}/sprints', 'app:scope_crepe:projects.view', 'sprint.list', [
                        'query' => $query(['status' => 'status'], ['name'], ['startDate', 'name'], 'startDate', 'desc'),
                    ]),
                    $method($objectId('sprint'), 'planning', 'GET', '/api/projects/{id}/planning', 'app:scope_crepe:projects.view', 'sprint.planning'),
                    $method($objectId('sprint'), 'create', 'POST', '/api/projects/{id}/sprints', 'app:scope_crepe:projects.ceremonies', 'sprint.create', [
                        'action' => ['placement' => 'global', 'label' => 'New sprint'],
                    ]),
                    $method($objectId('sprint'), 'review', 'GET', '/api/sprints/{id}/review', 'app:scope_crepe:projects.view', 'sprint.review'),
                    $method($objectId('sprint'), 'update', 'PATCH', '/api/sprints/{id}', 'app:scope_crepe:projects.ceremonies', 'sprint.update'),
                    $method($objectId('sprint'), 'start', 'POST', '/api/sprints/{id}/start', 'app:scope_crepe:projects.ceremonies', 'sprint.start', [
                        'action' => ['placement' => 'detail', 'label' => 'Start sprint'],
                    ]),
                    $method($objectId('sprint'), 'complete', 'POST', '/api/sprints/{id}/complete', 'app:scope_crepe:projects.ceremonies', 'sprint.complete', [
                        'action' => ['placement' => 'detail', 'label' => 'Complete sprint'],
                    ]),
                    $method($objectId('sprint'), 'burndown', 'GET', '/api/sprints/{id}/burndown', 'app:scope_crepe:projects.view', 'sprint.burndown', [
                        'query' => $query(['from' => 'from', 'to' => 'to', 'interval' => 'interval'], [], ['createdAt'], 'createdAt', 'asc', 100),
                    ]),
                    $method($objectId('sprint'), 'delete', 'DELETE', '/api/sprints/{id}', 'app:scope_crepe:projects.ceremonies', 'sprint.delete'),
                ],
            ],
            [
                'id' => $objectId('standup'), 'label' => 'Standup', 'icon' => 'bi-people', 'scope' => 'tenant', 'parent' => $objectId('project'),
                'fields' => $standupFields, 'forms' => ['create' => 'standup', 'edit' => 'standup'],
                'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('standup'), 'read', 'GET', '/api/projects/{id}/standup', 'app:scope_crepe:projects.view', 'standup.read', [
                        'query' => $query(['date' => 'date'], [], ['createdAt'], 'createdAt', 'asc'),
                    ]),
                    $method($objectId('standup'), 'save', 'POST', '/api/projects/{id}/standup', 'app:scope_crepe:projects.work', 'standup.save', [
                        'action' => ['placement' => 'global', 'label' => 'Prepare standup'],
                    ]),
                    $method($objectId('standup'), 'set_order', 'POST', '/api/projects/{id}/standup/order', 'app:scope_crepe:projects.work', 'standup.set_order'),
                    $method($objectId('standup'), 'session', 'POST', '/api/projects/{id}/standup/session', 'app:scope_crepe:projects.work', 'standup.session'),
                ],
            ],
            [
                'id' => $objectId('ceremony'), 'label' => 'Ceremony', 'icon' => 'bi-clipboard-check', 'scope' => 'tenant', 'parent' => $objectId('project'),
                'fields' => $ceremonyFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('ceremony'), 'read', 'GET', '/api/projects/{id}/ceremonies', 'app:scope_crepe:projects.view', 'ceremony.read', [
                        'query' => $query(['ceremonyId' => 'ceremonyId', 'sprintId' => 'sprintId', 'contextId' => 'contextId', 'date' => 'date'], [], ['createdAt'], 'createdAt', 'asc'),
                    ]),
                    $method($objectId('ceremony'), 'action', 'POST', '/api/projects/{id}/ceremonies/{ceremonyId}', 'app:scope_crepe:projects.work', 'ceremony.action', [
                        'action' => ['placement' => 'detail', 'label' => 'Facilitate ceremony'],
                    ]),
                ],
            ],
            [
                'id' => $objectId('ceremony_record'), 'label' => 'Ceremony record', 'icon' => 'bi-archive', 'scope' => 'tenant', 'parent' => $objectId('ceremony'),
                'fields' => $ceremonyRecordFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('ceremony_record'), 'list', 'GET', '/api/projects/{id}/ceremonies/records', 'app:scope_crepe:projects.view', 'ceremony_record.list', [
                        'query' => $query(['ceremonyId' => 'ceremonyId', 'sprintId' => 'sprintId', 'date' => 'date', 'recordId' => 'selectedId'], ['summary'], ['completedAt'], 'completedAt', 'desc'),
                    ]),
                    $method($objectId('ceremony_record'), 'read', 'GET', '/api/projects/{id}/ceremonies/records/{recordId}', 'app:scope_crepe:projects.view', 'ceremony_record.read'),
                ],
            ],
            [
                'id' => $objectId('prince2_governance'), 'label' => 'PRINCE2 governance', 'icon' => 'bi-shield-check', 'scope' => 'tenant', 'parent' => $objectId('project'),
                'fields' => $prince2Fields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('prince2_governance'), 'read', 'GET', '/api/projects/{id}/prince2', 'app:scope_crepe:projects.view', 'prince2.read', [
                        'action' => ['placement' => 'detail', 'label' => 'PRINCE2 governance'],
                    ]),
                    $method($objectId('prince2_governance'), 'update', 'PATCH', '/api/projects/{id}/prince2', 'app:scope_crepe:projects.manage', 'prince2.update'),
                ],
            ],
            [
                'id' => $objectId('prince2_product'), 'label' => 'PRINCE2 product', 'icon' => 'bi-file-earmark-text', 'scope' => 'tenant', 'parent' => $objectId('prince2_governance'),
                'fields' => $prince2ProductFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('prince2_product'), 'create', 'POST', '/api/projects/{id}/prince2/products', 'app:scope_crepe:projects.work', 'prince2_product.create', [
                        'action' => ['placement' => 'detail', 'label' => 'New management product'],
                    ]),
                    $method($objectId('prince2_product'), 'update', 'PATCH', '/api/projects/{id}/prince2/products/{productId}', 'app:scope_crepe:projects.work', 'prince2_product.update'),
                    $method($objectId('prince2_product'), 'delete', 'DELETE', '/api/projects/{id}/prince2/products/{productId}', 'app:scope_crepe:projects.work', 'prince2_product.delete'),
                ],
            ],
            [
                'id' => $objectId('prince2_register'), 'label' => 'PRINCE2 register entry', 'icon' => 'bi-journal-text', 'scope' => 'tenant', 'parent' => $objectId('prince2_governance'),
                'fields' => $prince2RegisterFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('prince2_register'), 'create', 'POST', '/api/projects/{id}/prince2/registers', 'app:scope_crepe:projects.work', 'prince2_register.create', [
                        'action' => ['placement' => 'detail', 'label' => 'New register entry'],
                    ]),
                    $method($objectId('prince2_register'), 'update', 'PATCH', '/api/projects/{id}/prince2/registers/{registerId}', 'app:scope_crepe:projects.work', 'prince2_register.update'),
                    $method($objectId('prince2_register'), 'delete', 'DELETE', '/api/projects/{id}/prince2/registers/{registerId}', 'app:scope_crepe:projects.work', 'prince2_register.delete'),
                ],
            ],
            [
                'id' => $objectId('prince2_decision'), 'label' => 'PRINCE2 decision', 'icon' => 'bi-check2-square', 'scope' => 'tenant', 'parent' => $objectId('prince2_governance'),
                'fields' => $prince2DecisionFields, 'metadata' => ['target' => 'provider'],
                'methods' => [
                    $method($objectId('prince2_decision'), 'create', 'POST', '/api/projects/{id}/prince2/decisions', 'app:scope_crepe:projects.work', 'prince2_decision.create', [
                        'action' => ['placement' => 'detail', 'label' => 'Propose PRINCE2 decision'],
                    ]),
                    $method($objectId('prince2_decision'), 'decide', 'POST', '/api/projects/{id}/prince2/decisions/{decisionId}/decide', 'app:scope_crepe:projects.view', 'prince2_decision.decide', [
                        'action' => ['placement' => 'detail', 'label' => 'Decide PRINCE2 decision'],
                    ]),
                ],
            ],
        ];

        $screen = static function (string $id, string $object, string $kind, string $title, string $subtitle, array $metadata, array $extra = []): array {
            return array_merge(['id' => 'app:scope_crepe:screen.' . $id, 'object' => $object, 'kind' => $kind, 'title' => $title, 'subtitle' => $subtitle, 'metadata' => $metadata], $extra);
        };
        $nav = static fn (string $group, string $key, string $label, string $icon, int $order): array => [
            'group' => $group, 'key' => $key, 'label' => $label, 'icon' => $icon, 'order' => $order,
        ];
        $slot = static fn (string $id, string $component, string $label): array => [
            'id' => $id, 'region' => 'main', 'component' => $component, 'kind' => 'custom', 'label' => $label, 'metadata' => [],
        ];
        $screens = [
            $screen('portfolio', $objectId('project'), 'custom', 'Projects', 'Portfolio delivery workspace', [
                'route' => '/projects', 'operation' => 'list',
                'nav' => $nav('portfolio', 'projects', 'Projects', 'bi-kanban-fill', 10),
            ], ['slots' => [$slot('portfolio_page', 'projects-portfolio', 'Projects portfolio')]]),
            $screen('portfolio_roadmap', $objectId('roadmap'), 'custom', 'Portfolio roadmap', 'Accessible project epics, dependencies and timeline', [
                'route' => '/portfolio/roadmap', 'operation' => 'list',
                'nav' => $nav('portfolio', 'portfolio-roadmap', 'Portfolio roadmap', 'bi-signpost-split', 20),
            ], ['slots' => [$slot('portfolio_roadmap_page', 'projects-roadmap', 'Portfolio roadmap')]]),
            $screen('portfolio_report', $objectId('portfolio_report'), 'custom', 'Delivery report', 'Portfolio delivery, ceremony, risk and PRINCE2 rollup', [
                'route' => '/portfolio/report', 'operation' => 'list',
                'nav' => $nav('portfolio', 'portfolio-report', 'Delivery report', 'bi-clipboard-data', 30),
            ], ['slots' => [$slot('portfolio_report_page', 'projects-portfolio-report', 'Portfolio delivery report')]]),
            $screen('roadmap', $objectId('roadmap'), 'custom', 'Roadmap', 'Project-local epic roadmap', [
                'route' => '/roadmap', 'operation' => 'list',
            ], ['slots' => [$slot('roadmap_page', 'projects-roadmap', 'Project roadmap')]]),
            $screen('project_overview', $objectId('project'), 'custom', 'Project', 'Project delivery overview', [
                'route' => '/projects/:id', 'operation' => 'read',
            ], ['slots' => [$slot('project_overview_page', 'project-overview', 'Project overview')]]),
            $screen('project_create', $objectId('project'), 'create', 'New project', 'Create a delivery project', [
                'route' => '/projects/new', 'operation' => 'create',
            ], ['form' => 'project']),
            $screen('project_edit', $objectId('project'), 'edit', 'Edit project', 'Edit project settings', [
                'route' => '/projects/:id/edit', 'operation' => 'update',
            ], ['form' => 'project']),
            $screen('project_backlog', $objectId('project'), 'custom', 'Backlog & epics', 'Project backlog and epics', [
                'route' => '/projects/:id/backlog', 'operation' => 'backlog',
            ], ['slots' => [$slot('project_backlog_page', 'project-backlog', 'Project backlog')]]),
            $screen('project_board', $objectId('project'), 'custom', 'Board', 'Project work board', [
                'route' => '/projects/:id/board', 'operation' => 'board',
            ], ['slots' => [$slot('project_board_page', 'project-board', 'Project board')]]),
            $screen('project_planning', $objectId('project'), 'custom', 'Sprint planning', 'Scrum sprint planning workspace', [
                'route' => '/projects/:id/planning', 'operation' => 'read',
            ], ['slots' => [$slot('project_planning_page', 'project-planning', 'Project planning')]]),
            $screen('project_standup', $objectId('standup'), 'custom', 'Standup', 'Private prep notes and shared-screen standup facilitation', [
                'route' => '/projects/:id/standup', 'operation' => 'read',
            ], ['slots' => [$slot('project_standup_page', 'project-standup', 'Project standup')]]),
            $screen('project_ceremonies', $objectId('ceremony'), 'custom', 'Ceremonies', 'Methodology-driven ceremony facilitation', [
                'route' => '/projects/:id/ceremonies', 'operation' => 'read',
            ], ['slots' => [$slot('project_ceremonies_page', 'project-ceremonies', 'Project ceremonies')]]),
            $screen('project_ceremony_records', $objectId('ceremony_record'), 'custom', 'Ceremony records', 'Immutable ceremony artifacts', [
                'route' => '/projects/:id/ceremonies/records', 'operation' => 'list',
            ], ['slots' => [$slot('project_ceremony_records_page', 'project-ceremony-records', 'Project ceremony records')]]),
            $screen('project_prince2', $objectId('prince2_governance'), 'custom', 'PRINCE2 governance', 'Tailoring, roles, tolerances, products, registers and decisions', [
                'route' => '/projects/:id/prince2', 'operation' => 'read',
            ], ['slots' => [$slot('project_prince2_page', 'project-prince2', 'PRINCE2 governance workspace')]]),
            $screen('sprint_review', $objectId('sprint'), 'custom', 'Sprint review', 'Sprint outcomes, review checklist and burndown', [
                'route' => '/sprints/:id/review', 'operation' => 'review',
            ], ['slots' => [$slot('sprint_review_page', 'sprint-review', 'Sprint review')]]),
            $screen('sprint_create', $objectId('sprint'), 'create', 'New sprint', 'Plan a Scrum sprint', [
                'route' => '/projects/:id/sprints/new', 'operation' => 'create',
            ], ['form' => 'sprint']),
            $screen('sprint_edit', $objectId('sprint'), 'edit', 'Edit sprint', 'Edit a planned sprint', [
                'route' => '/sprints/:id/edit', 'operation' => 'update',
            ], ['form' => 'sprint']),
            $screen('sprint_list', $objectId('sprint'), 'list', 'Sprints', 'Project sprint list', [
                'route' => '/projects/:id/sprints', 'operation' => 'list',
            ], ['form' => 'sprint']),
            $screen('work_items', $objectId('work_item'), 'list', 'Work items', 'Accessible project work items', [
                'route' => '/work-items', 'operation' => 'list',
                'nav' => $nav('delivery', 'work-items', 'Work items', 'bi-list-task', 10),
            ], ['form' => 'work_item']),
            $screen('work_item_detail', $objectId('work_item'), 'custom', 'Work item', 'Work item detail and activity', [
                'route' => '/work-items/:id', 'operation' => 'read',
            ], ['form' => 'work_item', 'slots' => [$slot('work_item_detail_page', 'work-item-detail', 'Work item detail')]]),
            $screen('work_item_create', $objectId('work_item'), 'create', 'New work item', 'Create an epic, story, task or bug', [
                'route' => '/projects/:id/work-items/new', 'operation' => 'create',
            ], ['form' => 'work_item']),
            $screen('work_item_edit', $objectId('work_item'), 'edit', 'Edit work item', 'Edit work item fields', [
                'route' => '/work-items/:id/edit', 'operation' => 'update',
            ], ['form' => 'work_item']),
        ];

        return [
            'appId' => 'scope_crepe',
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
            'routes' => [],
            'metadata' => [
                'apiPrefix' => '/api/projects',
                'landing' => 'app:scope_crepe:screen.portfolio',
                'navigationGroups' => [
                    ['id' => 'portfolio', 'label' => 'Portfolio', 'icon' => 'bi-kanban-fill', 'order' => 10],
                    ['id' => 'delivery', 'label' => 'Delivery', 'icon' => 'bi-list-task', 'order' => 20],
                ],
            ],
        ];
    }
}
