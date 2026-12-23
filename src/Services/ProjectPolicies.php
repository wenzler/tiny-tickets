<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\SprintDTO;
use TinyTickets\Dto\WorkItemDTO;

/**
 * Core policy descriptors for Scope Crepe projects, work items, sprints,
 * standups, ceremonies, PRINCE2 governance, project access previews and
 * portfolio roadmaps/reports.
 *
 * The project role -> operation matrix lives here and is exposed through the
 * JSON security catalog; ProjectAccessService only adapts stored project ACLs
 * and project metadata into these policy operations.
 */
final class ProjectPolicies
{
    public const ROLE_MANAGER = 'app:scope_crepe:project_manager';
    public const ROLE_PRODUCT_OWNER = 'app:scope_crepe:project_product_owner';
    public const ROLE_COORDINATOR = 'app:scope_crepe:project_coordinator';
    public const ROLE_MEMBER = 'app:scope_crepe:project_member';

    public const CORE_OPERATIONS = ['view', 'work', 'ceremony', 'manage'];

    public const CORE_OPERATION_PERMISSIONS = [
        'view' => 'app:scope_crepe:projects.view',
        'work' => 'app:scope_crepe:projects.work',
        'ceremony' => 'app:scope_crepe:projects.ceremonies',
        'manage' => 'app:scope_crepe:projects.manage',
    ];

    public const PROJECT_OPERATIONS = [
        'view',
        'work',
        'ceremony',
        'manage',
        'create',
        'update',
        'archive',
        'restore',
        'access_manage',
        'preview',
    ];

    public const WORK_ITEM_OPERATIONS = [
        'read',
        'create',
        'update',
        'move',
        'comment',
        'delete',
        'dependency_reference',
    ];

    public const SPRINT_OPERATIONS = [
        'read',
        'create',
        'update',
        'start',
        'complete',
        'delete',
        'manage',
    ];

    public const STANDUP_OPERATIONS = ['read', 'prepare', 'moderate', 'set_order'];
    public const STANDUP_SESSION_OPERATIONS = ['read', 'manage'];
    public const CEREMONY_OPERATIONS = ['read', 'facilitate', 'edit', 'refine_items', 'start_new', 'manage'];
    public const CEREMONY_RECORD_OPERATIONS = ['read', 'edit', 'export'];
    public const PRINCE2_OPERATIONS = ['read', 'manage', 'edit', 'decide'];
    public const PRINCE2_ITEM_OPERATIONS = ['read', 'create', 'update', 'delete'];
    public const PRINCE2_DECISION_OPERATIONS = ['read', 'create', 'decide'];
    public const ACCESS_PREVIEW_OPERATIONS = ['read', 'manage'];
    public const PORTFOLIO_OPERATIONS = ['read', 'create_epic'];

    public const ROLE_LABELS = [
        self::ROLE_MANAGER => 'Project manager',
        self::ROLE_PRODUCT_OWNER => 'Project product owner',
        self::ROLE_COORDINATOR => 'Project coordinator',
        self::ROLE_MEMBER => 'Project member',
    ];

    /**
     * Operation -> minimum project capability level. Every project role has
     * view/work, manager/product owner/coordinator have ceremony, and only the
     * manager has manage.
     */
    private const OPERATION_LEVELS = [
        'project' => [
            'view' => 'view',
            'work' => 'work',
            'ceremony' => 'ceremony',
            'manage' => 'manage',
            'create' => 'manage',
            'update' => 'manage',
            'archive' => 'manage',
            'restore' => 'manage',
            'access_manage' => 'manage',
            'preview' => 'manage',
        ],
        'work_item' => [
            'read' => 'view',
            'create' => 'work',
            'update' => 'work',
            'move' => 'work',
            'comment' => 'work',
            'delete' => 'work',
            'dependency_reference' => 'view',
        ],
        'sprint' => [
            'read' => 'view',
            'create' => 'ceremony',
            'update' => 'ceremony',
            'start' => 'ceremony',
            'complete' => 'ceremony',
            'delete' => 'ceremony',
            'manage' => 'ceremony',
        ],
        'standup' => [
            'read' => 'view',
            'prepare' => 'work',
            'moderate' => 'work',
            'set_order' => 'work',
        ],
        'standup_session' => [
            'read' => 'view',
            'manage' => 'work',
        ],
        'ceremony' => [
            'read' => 'view',
            'facilitate' => 'work',
            'edit' => 'work',
            'refine_items' => 'work',
            'start_new' => 'work',
            'manage' => 'work',
        ],
        'ceremony_record' => [
            'read' => 'view',
            'edit' => 'none',
            'export' => 'view',
        ],
        'prince2_governance' => [
            'read' => 'view',
            'manage' => 'manage',
            'edit' => 'work',
            'decide' => 'work',
        ],
        'prince2_product' => [
            'read' => 'view',
            'create' => 'work',
            'update' => 'work',
            'delete' => 'work',
        ],
        'prince2_register' => [
            'read' => 'view',
            'create' => 'work',
            'update' => 'work',
            'delete' => 'work',
        ],
        'prince2_decision' => [
            'read' => 'view',
            'create' => 'work',
            'decide' => 'work',
        ],
        'project_access_preview' => [
            'read' => 'manage',
            'manage' => 'manage',
        ],
        'portfolio_roadmap' => [
            'read' => 'view',
            'create_epic' => 'work',
        ],
        'portfolio_report' => [
            'read' => 'view',
            'create_epic' => 'work',
        ],
    ];

    /** @return string[] */
    public static function roleIds(): array
    {
        return array_keys(self::ROLE_LABELS);
    }

    public static function roleLabel(string $role): string
    {
        if (isset(self::ROLE_LABELS[$role])) {
            return self::ROLE_LABELS[$role];
        }
        $tail = str_contains($role, ':') ? substr($role, strrpos($role, ':') + 1) : $role;
        return ucfirst(str_replace('_', ' ', $tail));
    }

    /** @return array<string, string[]> */
    public static function roleOperationGrants(): array
    {
        return self::roleGrantsForType('project', self::PROJECT_OPERATIONS);
    }

    /** @return array<int, array{value:string,label:string,operations:string[]}> */
    public static function roleOptions(?array $roleGrants = null): array
    {
        $grants = $roleGrants ?? self::roleOperationGrants();
        $roles = array_keys(self::ROLE_LABELS);
        foreach (array_keys($grants) as $role) {
            if (is_string($role) && !in_array($role, $roles, true)) {
                $roles[] = $role;
            }
        }
        $out = [];
        foreach ($roles as $role) {
            if (!in_array($role, array_keys(self::ROLE_LABELS), true) && !array_key_exists($role, $grants)) {
                continue;
            }
            $out[] = [
                'value' => $role,
                'label' => self::roleLabel($role),
                'operations' => array_values(is_array($grants[$role] ?? null) ? $grants[$role] : []),
            ];
        }
        return $out;
    }

    public static function operationPermission(string $operation): string
    {
        return self::CORE_OPERATION_PERMISSIONS[$operation] ?? '';
    }

    public static function operationForPermission(string $permission): ?string
    {
        foreach (self::CORE_OPERATION_PERMISSIONS as $operation => $candidate) {
            if ($candidate === $permission) {
                return $operation;
            }
        }
        return null;
    }

    public static function effectiveCoreFromRoles(array $roleGrants, array $roles): array
    {
        $core = array_fill_keys(self::CORE_OPERATIONS, false);
        foreach ($roles as $role) {
            $ops = is_array($roleGrants[$role] ?? null) ? $roleGrants[$role] : [];
            foreach (self::CORE_OPERATIONS as $operation) {
                if (in_array($operation, $ops, true)) {
                    $core[$operation] = true;
                }
            }
        }
        return $core;
    }

    public static function projectOperationMap(array $core, bool $archived = false): array
    {
        $view = (bool) ($core['view'] ?? false);
        $work = (bool) ($core['work'] ?? false) || (bool) ($core['manage'] ?? false);
        $ceremony = (bool) ($core['ceremony'] ?? false) || (bool) ($core['manage'] ?? false);
        $manage = (bool) ($core['manage'] ?? false);
        return [
            'view' => $view,
            'work' => $work && !$archived,
            'ceremony' => $ceremony && !$archived,
            'manage' => $manage && !$archived,
            'create' => $manage,
            'update' => $manage && !$archived,
            'archive' => $manage && !$archived,
            'restore' => $manage,
            'access_manage' => $manage && !$archived,
            'preview' => $manage,
        ];
    }

    public static function workItemOperationMap(array $core, bool $itemArchived, bool $projectArchived): array
    {
        $read = (bool) ($core['view'] ?? false);
        $work = ((bool) ($core['work'] ?? false) || (bool) ($core['manage'] ?? false)) && !$projectArchived;
        $writable = $work && !$itemArchived;
        return [
            'read' => $read,
            'create' => $work,
            'update' => $writable,
            'move' => $writable,
            'comment' => $writable,
            'delete' => $writable,
            'dependency_reference' => $read,
        ];
    }

    public static function sprintOperationMap(array $core, ?SprintDTO $sprint = null, bool $projectArchived = false): array
    {
        $read = (bool) ($core['view'] ?? false);
        $ceremony = ((bool) ($core['ceremony'] ?? false) || (bool) ($core['manage'] ?? false)) && !$projectArchived;
        $archived = $sprint?->archived ?? false;
        $status = $sprint?->status ?? '';
        return [
            'read' => $read,
            'create' => $ceremony,
            'update' => $ceremony && !$archived && $status !== 'completed',
            'start' => $ceremony && !$archived && ($status === '' || $status === 'planned'),
            'complete' => $ceremony && !$archived && ($status === '' || $status === 'active'),
            'delete' => $ceremony && !$archived && $status !== 'active',
            'manage' => $ceremony && ($status === '' || $status === 'active'),
        ];
    }

    public static function standupOperationMap(array $core, bool $projectArchived = false): array
    {
        $read = (bool) ($core['view'] ?? false);
        $work = ((bool) ($core['work'] ?? false) || (bool) ($core['manage'] ?? false)) && !$projectArchived;
        return [
            'read' => $read,
            'prepare' => $work,
            'moderate' => $work,
            'set_order' => $work,
        ];
    }

    public static function ceremonyOperationMap(array $core, bool $projectArchived = false, bool $isRecord = false): array
    {
        $read = (bool) ($core['view'] ?? false);
        $work = ((bool) ($core['work'] ?? false) || (bool) ($core['manage'] ?? false)) && !$projectArchived;
        return [
            'read' => $read,
            'facilitate' => $work,
            'edit' => $work && !$isRecord,
            'refine_items' => $work && !$isRecord,
            'start_new' => $work,
            'manage' => $work,
        ];
    }

    public static function prince2OperationMap(array $core, bool $projectArchived = false, bool $assignedBoardRole = false): array
    {
        $read = (bool) ($core['view'] ?? false);
        $work = ((bool) ($core['work'] ?? false) || (bool) ($core['manage'] ?? false)) && !$projectArchived;
        $manage = ((bool) ($core['manage'] ?? false)) && !$projectArchived;
        $canDecide = !$projectArchived && ($assignedBoardRole || $manage);
        return [
            'read' => $read,
            'manage' => $manage,
            'edit' => $work,
            'decide' => $canDecide,
        ];
    }

    /** @return array<string, mixed> */
    public static function projectObject(ProjectDTO|array $project, array $effective = []): array
    {
        if ($project instanceof ProjectDTO) {
            return [
                'id' => $project->id,
                'tenantId' => $project->tenantId,
                'key' => $project->key,
                'name' => $project->name,
                'type' => $project->type,
                'status' => $project->status,
                'archived' => $project->archived,
                'leadId' => $project->leadId,
                'memberIds' => array_values($project->memberIds),
                'effectivePermissions' => $effective,
            ];
        }
        return [
            'id' => (string) ($project['id'] ?? ''),
            'tenantId' => (string) ($project['tenantId'] ?? ''),
            'key' => (string) ($project['key'] ?? ''),
            'name' => (string) ($project['name'] ?? ''),
            'type' => (string) ($project['type'] ?? ''),
            'status' => (string) ($project['status'] ?? ''),
            'archived' => (bool) ($project['archived'] ?? false),
            'leadId' => $project['leadId'] ?? null,
            'memberIds' => array_values(is_array($project['memberIds'] ?? null) ? $project['memberIds'] : []),
            'effectivePermissions' => $effective,
        ];
    }

    /** @return array<string, mixed> */
    public static function workItemObject(WorkItemDTO $item, ?ProjectDTO $project, array $effective = []): array
    {
        return [
            'id' => $item->id,
            'tenantId' => $item->tenantId,
            'projectId' => $item->projectId,
            'type' => $item->type,
            'status' => $item->status,
            'archived' => $item->archived,
            'projectArchived' => (bool) ($project?->archived ?? false),
            'effectivePermissions' => $effective,
        ];
    }

    /** @return array<string, mixed> */
    public static function sprintObject(SprintDTO $sprint, ?ProjectDTO $project, array $effective = []): array
    {
        return [
            'id' => $sprint->id,
            'tenantId' => $sprint->tenantId,
            'projectId' => $sprint->projectId,
            'status' => $sprint->status,
            'archived' => $sprint->archived,
            'projectArchived' => (bool) ($project?->archived ?? false),
            'effectivePermissions' => $effective,
        ];
    }

    /** @return array<string, mixed> */
    public static function standupObject(ProjectDTO $project, array $effective = []): array
    {
        return [
            'id' => $project->id,
            'tenantId' => $project->tenantId,
            'projectId' => $project->id,
            'archived' => $project->archived,
            'effectivePermissions' => $effective,
        ];
    }

    /** @return array<string, mixed> */
    public static function ceremonyObject(ProjectDTO $project, ?string $ceremonyId = null, bool $isRecord = false, array $effective = []): array
    {
        return [
            'id' => $ceremonyId !== null && $ceremonyId !== '' ? $project->id . ':' . $ceremonyId : $project->id,
            'tenantId' => $project->tenantId,
            'projectId' => $project->id,
            'archived' => $project->archived,
            'isRecord' => $isRecord,
            'effectivePermissions' => $effective,
        ];
    }

    /** @return array<string, mixed> */
    public static function prince2Object(string $tenantId, ProjectDTO $project, bool $assignedBoardRole = false, array $effective = []): array
    {
        return [
            'id' => $project->id,
            'tenantId' => $tenantId,
            'projectId' => $project->id,
            'archived' => $project->archived,
            'assignedBoardRole' => $assignedBoardRole,
            'effectivePermissions' => $effective,
        ];
    }

    /** @return array<string, mixed> */
    public static function prince2ItemObject(string $id, string $tenantId, string $projectId, bool $projectArchived, string $status = 'open', array $effective = []): array
    {
        return [
            'id' => $id,
            'tenantId' => $tenantId,
            'projectId' => $projectId,
            'projectArchived' => $projectArchived,
            'status' => $status,
            'effectivePermissions' => $effective,
        ];
    }

    /** @return array<string, mixed> */
    public static function prince2DecisionObject(string $id, string $tenantId, string $projectId, bool $projectArchived, bool $isException, bool $canDecide, array $effective = []): array
    {
        return [
            'id' => $id,
            'tenantId' => $tenantId,
            'projectId' => $projectId,
            'projectArchived' => $projectArchived,
            'isException' => $isException,
            'canDecide' => $canDecide,
            'effectivePermissions' => $effective,
        ];
    }

    /** @return array<string, mixed> */
    public static function portfolioObject(string $tenantId): array
    {
        return ['id' => 'portfolio', 'tenantId' => $tenantId];
    }

    /** @return array<string, string[]> */
    private static function roleGrantsForType(string $type, array $operations): array
    {
        $levels = self::OPERATION_LEVELS[$type] ?? [];
        $base = [
            self::ROLE_MANAGER => ['view' => true, 'work' => true, 'ceremony' => true, 'manage' => true],
            self::ROLE_PRODUCT_OWNER => ['view' => true, 'work' => true, 'ceremony' => true, 'manage' => false],
            self::ROLE_COORDINATOR => ['view' => true, 'work' => true, 'ceremony' => true, 'manage' => false],
            self::ROLE_MEMBER => ['view' => true, 'work' => true, 'ceremony' => false, 'manage' => false],
        ];
        $out = [];
        foreach ($base as $role => $allowed) {
            $granted = [];
            foreach ($operations as $operation) {
                $level = $levels[$operation] ?? 'manage';
                if ($level === 'none') {
                    continue;
                }
                if (!empty($allowed[$level])) {
                    $granted[] = $operation;
                }
            }
            if ($granted !== []) {
                $out[$role] = $granted;
            }
        }
        return $out;
    }

    private static function effectiveAllows(mixed $object, string $operation): bool
    {
        if (!is_array($object)) {
            return false;
        }
        $effective = $object['effectivePermissions'] ?? null;
        if (!is_array($effective)) {
            return false;
        }
        if (array_key_exists($operation, $effective)) {
            return (bool) $effective[$operation];
        }
        return false;
    }

    /** @return array<string, mixed> */
    public static function projectPolicy(): array
    {
        $acl = static fn (array $operations) => [[
            'operations' => $operations,
            'grants' => static fn ($ctx, $obj, $operation = '') => self::effectiveAllows($obj, (string) $operation),
        ]];
        $scopeProject = static fn (array $permissions) => [
            'permissions' => $permissions,
            'tenantPermissions' => $permissions,
            'scopeTypes' => ['project'],
            'scopeFields' => ['project' => ['id', 'projectId', 'projectIds']],
        ];
        $nonArchived = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            return empty($obj['archived']) ? null : false;
        };
        $notArchivedObject = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            $projectArchived = !empty($obj['projectArchived']);
            $objectArchived = !empty($obj['archived']);
            return ($projectArchived || $objectArchived) ? false : null;
        };
        $projectAclOps = array_values(array_diff(self::PROJECT_OPERATIONS, ['create']));
        $operations = [
            'view' => $scopeProject(['app:scope_crepe:projects.view']),
            'work' => $scopeProject(['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage']),
            'ceremony' => $scopeProject(['app:scope_crepe:projects.ceremonies', 'app:scope_crepe:projects.manage']),
            'manage' => $scopeProject(['app:scope_crepe:projects.manage']),
            'create' => [
                'permissions' => ['app:scope_crepe:projects.manage'],
                'tenantPermissions' => ['app:scope_crepe:projects.manage'],
                'scopeTypes' => [],
            ],
            'update' => $scopeProject(['app:scope_crepe:projects.manage']),
            'archive' => $scopeProject(['app:scope_crepe:projects.manage']),
            'restore' => $scopeProject(['app:scope_crepe:projects.manage']),
            'access_manage' => $scopeProject(['app:scope_crepe:projects.manage']),
            'preview' => $scopeProject(['app:scope_crepe:projects.manage']),
        ];

        $workItemOps = [];
        foreach (self::WORK_ITEM_OPERATIONS as $operation) {
            $workItemOps[$operation] = $scopeProject($operation === 'read' || $operation === 'dependency_reference'
                ? ['app:scope_crepe:projects.view']
                : ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage']);
        }
        $sprintOps = [];
        foreach (self::SPRINT_OPERATIONS as $operation) {
            $sprintOps[$operation] = $scopeProject($operation === 'read'
                ? ['app:scope_crepe:projects.view']
                : ['app:scope_crepe:projects.ceremonies', 'app:scope_crepe:projects.manage']);
        }
        $standupOps = [];
        foreach (self::STANDUP_OPERATIONS as $operation) {
            $standupOps[$operation] = $scopeProject($operation === 'read'
                ? ['app:scope_crepe:projects.view']
                : ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage']);
        }
        $standupSessionOps = [];
        foreach (self::STANDUP_SESSION_OPERATIONS as $operation) {
            $standupSessionOps[$operation] = $scopeProject($operation === 'read'
                ? ['app:scope_crepe:projects.view']
                : ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage']);
        }
        $ceremonyOps = [];
        foreach (self::CEREMONY_OPERATIONS as $operation) {
            $ceremonyOps[$operation] = $scopeProject($operation === 'read'
                ? ['app:scope_crepe:projects.view']
                : ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage']);
        }
        $ceremonyRecordOps = [];
        foreach (self::CEREMONY_RECORD_OPERATIONS as $operation) {
            $ceremonyRecordOps[$operation] = $scopeProject($operation === 'edit'
                ? ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage']
                : ['app:scope_crepe:projects.view']);
        }
        $prince2Ops = [];
        foreach (self::PRINCE2_OPERATIONS as $operation) {
            $prince2Ops[$operation] = $scopeProject(match ($operation) {
                'read', 'decide' => ['app:scope_crepe:projects.view', 'app:scope_crepe:projects.manage'],
                'manage' => ['app:scope_crepe:projects.manage'],
                default => ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'],
            });
        }
        $prince2ItemOps = [];
        foreach (self::PRINCE2_ITEM_OPERATIONS as $operation) {
            $prince2ItemOps[$operation] = $scopeProject($operation === 'read'
                ? ['app:scope_crepe:projects.view']
                : ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage']);
        }
        $prince2DecisionOps = [];
        foreach (self::PRINCE2_DECISION_OPERATIONS as $operation) {
            $prince2DecisionOps[$operation] = $scopeProject(match ($operation) {
                'read', 'decide' => ['app:scope_crepe:projects.view', 'app:scope_crepe:projects.manage'],
                default => ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'],
            });
        }
        $accessPreviewOps = [];
        foreach (self::ACCESS_PREVIEW_OPERATIONS as $operation) {
            $accessPreviewOps[$operation] = $scopeProject(['app:scope_crepe:projects.manage']);
        }
        $portfolioOps = [
            'read' => [
                'permissions' => ['app:scope_crepe:projects.view', 'app:scope_crepe:projects.manage'],
                'capabilityOnly' => true,
            ],
            'create_epic' => [
                'permissions' => ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'],
                'capabilityOnly' => true,
            ],
        ];

        $prince2Decide = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            if (!empty($obj['projectArchived'])) {
                return false;
            }
            return !empty($obj['canDecide']) ? null : false;
        };
        $sprintConstraint = static function ($ctx, $obj, string $operation = '') {
            if (!is_array($obj)) {
                return false;
            }
            if (!empty($obj['projectArchived']) || !empty($obj['archived'])) {
                return false;
            }
            $status = (string) ($obj['status'] ?? '');
            if ($operation === 'update' && $status === 'completed') {
                return false;
            }
            if ($operation === 'start' && !in_array($status, ['', 'planned'], true)) {
                return false;
            }
            if ($operation === 'complete' && $status !== 'active') {
                return false;
            }
            if ($operation === 'delete' && $status === 'active') {
                return false;
            }
            return null;
        };
        $ceremonyRecordEdit = static function ($ctx, $obj) {
            return is_array($obj) ? false : false;
        };

        return [
            'appId' => 'scope_crepe',
            'objectTypes' => [
                'project' => [
                    'label' => 'Project',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $operations,
                    'acl' => $acl($projectAclOps),
                    'constraints' => [
                        ['operations' => ['update', 'archive', 'access_manage'], 'check' => $nonArchived],
                    ],
                    'roleGrants' => self::roleGrantsForType('project', self::PROJECT_OPERATIONS),
                ],
                'work_item' => [
                    'label' => 'Project work item',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $workItemOps,
                    'acl' => $acl(self::WORK_ITEM_OPERATIONS),
                    'constraints' => [
                        ['operations' => ['create', 'update', 'move', 'comment', 'delete'], 'check' => $notArchivedObject],
                    ],
                    'roleGrants' => self::roleGrantsForType('work_item', self::WORK_ITEM_OPERATIONS),
                ],
                'sprint' => [
                    'label' => 'Sprint',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $sprintOps,
                    'acl' => $acl(self::SPRINT_OPERATIONS),
                    'constraints' => [
                        ['operations' => ['create', 'update', 'start', 'complete', 'delete', 'manage'], 'check' => static function ($ctx, $obj, $operation = '') use ($sprintConstraint) {
                            return $sprintConstraint($ctx, $obj, (string) $operation);
                        }],
                    ],
                    'roleGrants' => self::roleGrantsForType('sprint', self::SPRINT_OPERATIONS),
                ],
                'standup' => [
                    'label' => 'Daily standup',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $standupOps,
                    'acl' => $acl(self::STANDUP_OPERATIONS),
                    'constraints' => [
                        ['operations' => ['prepare', 'moderate', 'set_order'], 'check' => $notArchivedObject],
                    ],
                    'roleGrants' => self::roleGrantsForType('standup', self::STANDUP_OPERATIONS),
                ],
                'standup_session' => [
                    'label' => 'Standup session',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $standupSessionOps,
                    'acl' => $acl(self::STANDUP_SESSION_OPERATIONS),
                    'constraints' => [
                        ['operations' => ['manage'], 'check' => $notArchivedObject],
                    ],
                    'roleGrants' => self::roleGrantsForType('standup_session', self::STANDUP_SESSION_OPERATIONS),
                ],
                'ceremony' => [
                    'label' => 'Project ceremony',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $ceremonyOps,
                    'acl' => $acl(self::CEREMONY_OPERATIONS),
                    'constraints' => [
                        ['operations' => ['facilitate', 'edit', 'refine_items', 'start_new', 'manage'], 'check' => static function ($ctx, $obj, $operation = '') {
                            if (!is_array($obj)) {
                                return false;
                            }
                            if (!empty($obj['archived'])) {
                                return false;
                            }
                            if (!empty($obj['isRecord']) && in_array((string) $operation, ['edit', 'refine_items'], true)) {
                                return false;
                            }
                            if ((string) $operation === 'start_new' && empty($obj['isRecord'])) {
                                return false;
                            }
                            return null;
                        }],
                    ],
                    'roleGrants' => self::roleGrantsForType('ceremony', self::CEREMONY_OPERATIONS),
                ],
                'ceremony_record' => [
                    'label' => 'Ceremony record',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $ceremonyRecordOps,
                    'acl' => $acl(['read', 'export']),
                    'constraints' => [
                        ['operations' => ['edit'], 'check' => $ceremonyRecordEdit],
                    ],
                    'roleGrants' => self::roleGrantsForType('ceremony_record', self::CEREMONY_RECORD_OPERATIONS),
                ],
                'prince2_governance' => [
                    'label' => 'PRINCE2 governance workspace',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $prince2Ops,
                    'acl' => $acl(self::PRINCE2_OPERATIONS),
                    'constraints' => [
                        ['operations' => ['manage', 'edit'], 'check' => $notArchivedObject],
                        ['operations' => ['decide'], 'check' => static function ($ctx, $obj) {
                            if (!is_array($obj)) {
                                return false;
                            }
                            if (!empty($obj['archived'])) {
                                return false;
                            }
                            $allowed = !empty($obj['assignedBoardRole']) || !empty($obj['effectivePermissions']['manage']);
                            return $allowed ? null : false;
                        }],
                    ],
                    'roleGrants' => self::roleGrantsForType('prince2_governance', self::PRINCE2_OPERATIONS),
                ],
                'prince2_product' => [
                    'label' => 'PRINCE2 management product',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $prince2ItemOps,
                    'acl' => $acl(self::PRINCE2_ITEM_OPERATIONS),
                    'constraints' => [
                        ['operations' => ['create', 'update', 'delete'], 'check' => static function ($ctx, $obj) {
                            if (!is_array($obj)) {
                                return false;
                            }
                            if (!empty($obj['projectArchived'])) {
                                return false;
                            }
                            if (in_array((string) ($obj['status'] ?? ''), ['closed'], true)) {
                                return false;
                            }
                            return null;
                        }],
                    ],
                    'roleGrants' => self::roleGrantsForType('prince2_product', self::PRINCE2_ITEM_OPERATIONS),
                ],
                'prince2_register' => [
                    'label' => 'PRINCE2 register entry',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $prince2ItemOps,
                    'acl' => $acl(self::PRINCE2_ITEM_OPERATIONS),
                    'constraints' => [
                        ['operations' => ['create', 'update', 'delete'], 'check' => static function ($ctx, $obj) {
                            if (!is_array($obj)) {
                                return false;
                            }
                            if (!empty($obj['projectArchived'])) {
                                return false;
                            }
                            return in_array((string) ($obj['status'] ?? ''), ['closed', 'realised'], true) ? false : null;
                        }],
                    ],
                    'roleGrants' => self::roleGrantsForType('prince2_register', self::PRINCE2_ITEM_OPERATIONS),
                ],
                'prince2_decision' => [
                    'label' => 'PRINCE2 decision',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $prince2DecisionOps,
                    'acl' => $acl(self::PRINCE2_DECISION_OPERATIONS),
                    'constraints' => [
                        ['operations' => ['create'], 'check' => static function ($ctx, $obj) {
                            return is_array($obj) && empty($obj['projectArchived']) ? null : false;
                        }],
                        ['operations' => ['decide'], 'check' => $prince2Decide],
                    ],
                    'roleGrants' => self::roleGrantsForType('prince2_decision', self::PRINCE2_DECISION_OPERATIONS),
                ],
                'project_access_preview' => [
                    'label' => 'Project access preview',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['project'],
                    'operations' => $accessPreviewOps,
                    'acl' => $acl(self::ACCESS_PREVIEW_OPERATIONS),
                    'constraints' => [
                        ['operations' => ['manage'], 'check' => $nonArchived],
                    ],
                    'roleGrants' => self::roleGrantsForType('project_access_preview', self::ACCESS_PREVIEW_OPERATIONS),
                ],
                'portfolio_roadmap' => [
                    'label' => 'Portfolio roadmap',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['tenant'],
                    'operations' => $portfolioOps,
                    'roleGrants' => self::roleGrantsForType('portfolio_roadmap', self::PORTFOLIO_OPERATIONS),
                ],
                'portfolio_report' => [
                    'label' => 'Portfolio delivery report',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['tenant'],
                    'operations' => $portfolioOps,
                    'roleGrants' => self::roleGrantsForType('portfolio_report', self::PORTFOLIO_OPERATIONS),
                ],
            ],
        ];
    }
}
