<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\SprintDTO;
use TinyTickets\Dto\WorkItemDTO;

/**
 * Scope Crepe project role -> operation matrix and operation maps.
 *
 * AppModel capabilities/role pack own project role capabilities; this class
 * supplies the deterministic role-to-operation projection used by
 * ProjectAccessService for stored project assignments, ACL entries and row
 * access maps. Legacy AuthorizationPolicy descriptors were removed (#145).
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
            'facilitate' => $work && !$isRecord,
            'edit' => $work && !$isRecord,
            'refine_items' => $work && !$isRecord,
            'start_new' => $work && $isRecord,
            'manage' => $work && !$isRecord,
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
}
