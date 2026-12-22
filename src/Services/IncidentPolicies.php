<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\ApprovalDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Dto\TaskDTO;
use TinyTickets\Dto\TicketDTO;

/**
 * Shared core policy descriptors and object projections for Tiny Tickets
 * incidents, service requests and shared workflow objects. Domain workflow,
 * SLA and approval rules remain in their services; these hooks encode the
 * legacy visibility/ownership/command-role rules so both decisions and the
 * JSON security catalog use one source of truth.
 */
final class IncidentPolicies
{
    private const TICKET_VIEW_PERMISSIONS = [
        'app:tiny_tickets:tickets.viewAll',
        'app:tiny_tickets:tickets.viewGroup',
        'app:tiny_tickets:tickets.update',
    ];

    private const TASK_VIEW_PERMISSIONS = [
        'app:tiny_tickets:tasks.view',
        'app:tiny_tickets:tasks.manage',
        'core:governance.view',
        'core:governance.manage',
        'core:governance.review',
        'core:governance.approve',
        'core:governance.risk.manage',
    ];

    private const APPROVAL_VIEW_PERMISSIONS = [
        'app:tiny_tickets:approvals.view',
        'app:tiny_tickets:approvals.request',
        'app:tiny_tickets:approvals.decide',
        'app:tiny_tickets:approvals.manage',
        'core:governance.view',
        'core:governance.manage',
        'core:governance.review',
        'core:governance.approve',
        'core:governance.risk.manage',
    ];

    /** @return array<string, mixed> */
    public static function ticketObject(TicketDTO $ticket): array
    {
        return [
            'id' => $ticket->id,
            'tenantId' => $ticket->tenantId,
            'type' => $ticket->type,
            'status' => $ticket->status,
            'archived' => $ticket->archived,
            'reportedById' => $ticket->reportedById,
            'assigneeId' => $ticket->assigneeId,
            'requesterEmail' => strtolower(trim((string) ($ticket->requester->email ?? ''))),
            'groupId' => $ticket->groupId,
            'assetIds' => array_values($ticket->assetIds),
            'majorIncident' => $ticket->majorIncident,
            'incidentCommanderId' => $ticket->incidentCommanderId,
            'commsLeadId' => $ticket->commsLeadId,
            'scribeId' => $ticket->scribeId,
        ];
    }

    /** @return array<string, mixed> */
    public static function majorIncidentObject(TicketDTO $ticket): array
    {
        return self::ticketObject($ticket);
    }

    /** @return array<string, mixed> */
    public static function serviceRequestObject(ServiceRequestDTO $request): array
    {
        return [
            'id' => $request->id,
            'tenantId' => $request->tenantId,
            'status' => $request->status,
            'archived' => $request->archived,
            'requestedById' => $request->requestedById,
            'requesterEmail' => strtolower(trim((string) $request->requesterEmail)),
            'assigneeId' => $request->assigneeId,
            'supportGroupId' => $request->supportGroupId,
            'groupId' => $request->supportGroupId,
            'assetIds' => array_values($request->assetIds),
        ];
    }

    /** @return array<string, mixed> */
    public static function taskObject(TaskDTO $task): array
    {
        return [
            'id' => $task->id,
            'tenantId' => $task->tenantId,
            'parentType' => $task->parentType,
            'parentId' => $task->parentId,
            'assigneeId' => $task->assigneeId,
            'groupId' => $task->groupId,
            'status' => $task->status,
            'createdById' => $task->createdById,
        ];
    }

    /** @return array<string, mixed> */
    public static function approvalObject(ApprovalDTO $approval, ?array $parent = null): array
    {
        return [
            'id' => $approval->id,
            'tenantId' => $approval->tenantId,
            'parentType' => $approval->parentType,
            'parentId' => $approval->parentId,
            'requestedById' => $approval->requestedById,
            'parentCreatedById' => $parent['createdById'] ?? null,
            'status' => $approval->status,
        ];
    }

    /** @return array<string, mixed> */
    public static function incidentPolicy(): array
    {
        $readHook = static fn ($ctx, $obj): bool => self::incidentReadAllowed($ctx, is_array($obj) ? $obj : []);
        $updateHook = static fn ($ctx, $obj): bool => self::incidentUpdateOwned($ctx, is_array($obj) ? $obj : []);
        $internalHook = static function ($ctx, $obj): bool {
            $object = is_array($obj) ? $obj : [];
            return $ctx->can('app:tiny_tickets:tickets.commentInternal')
                && $ctx->can('app:tiny_tickets:tickets.update')
                && self::ticketWorkAllowed($ctx, $object, 'app:tiny_tickets:tickets.update');
        };
        $majorPostHook = static fn ($ctx, $obj): bool => self::majorPostAllowed($ctx, is_array($obj) ? $obj : []);
        $majorInternalHook = static fn ($ctx, $obj): bool => $ctx->can('app:tiny_tickets:tickets.commentInternal')
            && self::majorPostAllowed($ctx, is_array($obj) ? $obj : []);
        $majorNonArchived = static function ($ctx, $obj, string $operation = '', array $context = []) {
            $object = is_array($obj) ? $obj : [];
            if (!empty($object['archived'])) {
                return false;
            }
            if ($operation === 'post_update' && empty($object['majorIncident'])) {
                return false;
            }
            if ($operation === 'post_internal' && empty($object['majorIncident'])) {
                return false;
            }
            return null;
        };
        $updateScoped = [
            'permissions' => ['app:tiny_tickets:tickets.update'],
            'scopeTypes' => ['queue', 'ci'],
            'scopeFields' => ['queue' => ['groupId'], 'ci' => ['assetIds']],
        ];
        $readScoped = [
            'permissions' => self::TICKET_VIEW_PERMISSIONS,
            'tenantPermissions' => ['app:tiny_tickets:tickets.viewAll'],
            'scopeTypes' => ['queue', 'ci'],
            'scopeFields' => ['queue' => ['groupId'], 'ci' => ['assetIds']],
            'skipTokenCheck' => true,
        ];

        return [
            'appId' => 'tiny_tickets',
            'objectTypes' => [
                'incident' => [
                    'label' => 'Incident',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['queue', 'ci'],
                    'operations' => [
                        'read' => $readScoped,
                        'create' => [
                            'permissions' => ['app:tiny_tickets:tickets.create'],
                            'capabilityOnly' => true,
                        ],
                        'update' => $updateScoped,
                        'comment' => $readScoped,
                        'comment_internal' => [
                            'permissions' => ['app:tiny_tickets:tickets.commentInternal'],
                            'tenantPermissions' => [],
                            'scopeTypes' => [],
                        ],
                        'assign' => [
                            'permissions' => ['app:tiny_tickets:tickets.assign'],
                            'capabilityOnly' => true,
                        ],
                        'major_manage' => [
                            'permissions' => ['app:tiny_tickets:major_incidents.manage'],
                            'capabilityOnly' => true,
                        ],
                    ],
                    'acl' => [
                        ['operations' => ['read', 'comment'], 'grants' => $readHook],
                        ['operations' => ['comment_internal'], 'grants' => $internalHook],
                    ],
                    'ownership' => [
                        ['operations' => ['update'], 'matches' => $updateHook],
                    ],
                ],
                'major_incident' => [
                    'label' => 'Major incident command',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['tenant'],
                    'operations' => [
                        'read' => $readScoped,
                        'manage' => [
                            'permissions' => ['app:tiny_tickets:major_incidents.manage'],
                            'capabilityOnly' => true,
                        ],
                        'post_update' => [
                            'permissions' => ['app:tiny_tickets:major_incidents.manage', 'app:tiny_tickets:tickets.update'],
                            'tenantPermissions' => [],
                            'skipTokenCheck' => true,
                        ],
                        'post_internal' => [
                            'permissions' => ['app:tiny_tickets:major_incidents.manage', 'app:tiny_tickets:tickets.update'],
                            'tenantPermissions' => [],
                            'skipTokenCheck' => true,
                        ],
                    ],
                    'acl' => [
                        ['operations' => ['read'], 'grants' => $readHook],
                        ['operations' => ['post_update'], 'grants' => $majorPostHook],
                        ['operations' => ['post_internal'], 'grants' => $majorInternalHook],
                    ],
                    'constraints' => [
                        ['operations' => ['manage', 'post_update', 'post_internal'], 'check' => $majorNonArchived],
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function serviceRequestPolicy(): array
    {
        $readHook = static fn ($ctx, $obj): bool => self::serviceRequestReadAllowed($ctx, is_array($obj) ? $obj : []);
        $ownerHook = static function ($ctx, $obj): bool {
            $object = is_array($obj) ? $obj : [];
            return self::serviceRequestIsOwner($ctx, $object) || $ctx->tenantCan('app:tiny_tickets:service_requests.viewAll');
        };
        $readScoped = [
            'permissions' => [
                'app:tiny_tickets:service_requests.viewOwn',
                'app:tiny_tickets:service_requests.viewAll',
                'app:tiny_tickets:service_requests.viewGroup',
                'app:tiny_tickets:service_requests.manage',
            ],
            'tenantPermissions' => ['app:tiny_tickets:service_requests.viewAll'],
            'scopeTypes' => ['queue'],
            'scopeFields' => ['queue' => ['supportGroupId', 'groupId']],
            'skipTokenCheck' => true,
        ];
        $approve = [
            'permissions' => ['app:tiny_tickets:service_requests.approve'],
            'capabilityOnly' => true,
        ];
        $manage = [
            'permissions' => ['app:tiny_tickets:service_requests.manage'],
            'capabilityOnly' => true,
        ];

        return [
            'appId' => 'tiny_tickets',
            'objectTypes' => [
                'service_request' => [
                    'label' => 'Service request',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['queue'],
                    'operations' => [
                        'read' => $readScoped,
                        'create' => [
                            'permissions' => ['app:tiny_tickets:service_requests.create', 'app:tiny_tickets:service_requests.manage'],
                            'capabilityOnly' => true,
                        ],
                        'approve' => $approve,
                        'reject' => $approve,
                        'start' => $manage,
                        'fulfill' => $manage,
                        'manage' => $manage,
                        'cancel' => $manage + ['skipTokenCheck' => true],
                        'reopen' => $manage + ['skipTokenCheck' => true],
                    ],
                    'acl' => [
                        ['operations' => ['read'], 'grants' => $readHook],
                        ['operations' => ['cancel', 'reopen'], 'grants' => $ownerHook],
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function workflowPolicy(): array
    {
        $taskManageHook = static function ($ctx, $obj): bool {
            $parentType = is_array($obj) ? (string) ($obj['parentType'] ?? '') : '';
            return in_array($parentType, ['governance_finding', 'governance_assessment'], true)
                && ($ctx->can('core:governance.manage') || $ctx->can('core:governance.risk.manage') || $ctx->can('core:governance.review'));
        };
        $taskAssigneeHook = static function ($ctx, $obj): bool {
            $object = is_array($obj) ? $obj : [];
            return $ctx->can('app:tiny_tickets:tasks.view')
                && ($object['assigneeId'] ?? null) === $ctx->user->id;
        };
        $approvalRequestHook = static function ($ctx, $obj): bool {
            $parentType = is_array($obj) ? (string) ($obj['parentType'] ?? '') : '';
            return in_array($parentType, ['governance_assessment', 'governance_finding'], true)
                && ($ctx->can('core:governance.manage') || $ctx->can('core:governance.review') || $ctx->can('core:governance.risk.manage'));
        };
        $approvalCancelHook = static function ($ctx, $obj): bool {
            $object = is_array($obj) ? $obj : [];
            if (($object['requestedById'] ?? null) === $ctx->user->id) {
                return true;
            }
            if (($object['parentCreatedById'] ?? null) !== null && ($object['parentCreatedById'] ?? null) === $ctx->user->id) {
                return true;
            }
            if ($ctx->can('app:tiny_tickets:approvals.manage')) {
                return true;
            }
            return in_array((string) ($object['parentType'] ?? ''), ['governance_assessment', 'governance_finding'], true)
                && $ctx->can('core:governance.manage');
        };

        $readTask = self::TASK_VIEW_PERMISSIONS;
        $readApproval = self::APPROVAL_VIEW_PERMISSIONS;

        return [
            'appId' => 'tiny_tickets',
            'objectTypes' => [
                'task' => [
                    'label' => 'Task',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['tenant'],
                    'operations' => [
                        'read' => ['permissions' => $readTask],
                        'manage' => [
                            'permissions' => ['app:tiny_tickets:tasks.manage'],
                            'capabilityOnly' => true,
                        ],
                        'update' => [
                            'permissions' => ['app:tiny_tickets:tasks.manage'],
                            'scopeTypes' => [],
                            'capabilityOnly' => true,
                        ],
                        'complete' => [
                            'permissions' => ['app:tiny_tickets:tasks.manage'],
                            'scopeTypes' => [],
                            'capabilityOnly' => true,
                        ],
                    ],
                    'acl' => [
                        ['operations' => ['manage'], 'grants' => $taskManageHook],
                        ['operations' => ['update', 'complete'], 'grants' => $taskManageHook],
                        ['operations' => ['update', 'complete'], 'grants' => $taskAssigneeHook],
                    ],
                ],
                'approval' => [
                    'label' => 'Approval request',
                    'allowMasterOverride' => true,
                    'scopeTypes' => ['tenant'],
                    'operations' => [
                        'read' => ['permissions' => $readApproval],
                        'request' => [
                            'permissions' => ['app:tiny_tickets:approvals.request'],
                            'scopeTypes' => [],
                        ],
                        'cancel' => [
                            'permissions' => ['app:tiny_tickets:approvals.manage'],
                            'capabilityOnly' => true,
                            'skipTokenCheck' => true,
                        ],
                        'decide' => [
                            'permissions' => ['app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage'],
                            'scopeTypes' => [],
                        ],
                    ],
                    'acl' => [
                        ['operations' => ['request'], 'grants' => $approvalRequestHook],
                        ['operations' => ['cancel'], 'grants' => $approvalCancelHook],
                    ],
                ],
            ],
        ];
    }

    private static function incidentReadAllowed($ctx, array $object): bool
    {
        $userId = (string) ($ctx->user->id ?? '');
        $email = strtolower((string) ($ctx->user->email ?? ''));
        $requesterEmail = strtolower(trim((string) ($object['requesterEmail'] ?? '')));
        if ($requesterEmail !== '' && $requesterEmail === $email) {
            return true;
        }
        if (!empty($object['majorIncident'])) {
            $command = array_values(array_filter([
                $object['incidentCommanderId'] ?? null,
                $object['commsLeadId'] ?? null,
                $object['scribeId'] ?? null,
            ], static fn ($id): bool => is_string($id) && $id !== ''));
            if (in_array($userId, $command, true)) {
                return true;
            }
        }
        if (!$ctx->canAny(self::TICKET_VIEW_PERMISSIONS)) {
            return false;
        }
        if (($object['assigneeId'] ?? null) === $userId || ($object['reportedById'] ?? null) === $userId) {
            return true;
        }
        $groupId = $object['groupId'] ?? null;
        if (is_string($groupId) && $groupId !== '') {
            if (in_array($groupId, $ctx->user->groupIds, true)) {
                return true;
            }
            foreach (self::TICKET_VIEW_PERMISSIONS as $permission) {
                if ($ctx->allowsScoped($permission, 'queue', [$groupId])) {
                    return true;
                }
            }
        }
        $assetIds = array_values(array_filter(is_array($object['assetIds'] ?? null) ? $object['assetIds'] : [], static fn ($id): bool => is_string($id) && $id !== ''));
        if ($assetIds !== []) {
            foreach (self::TICKET_VIEW_PERMISSIONS as $permission) {
                if ($ctx->allowsScoped($permission, 'ci', $assetIds)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function incidentUpdateOwned($ctx, array $object): bool
    {
        if (!$ctx->can('app:tiny_tickets:tickets.update')) {
            return false;
        }
        $userId = (string) ($ctx->user->id ?? '');
        return ($object['assigneeId'] ?? null) === $userId || ($object['reportedById'] ?? null) === $userId;
    }

    private static function ticketWorkAllowed($ctx, array $object, string $permission): bool
    {
        if ($ctx->tenantCan($permission)) {
            return true;
        }
        if (!$ctx->can($permission)) {
            return false;
        }
        $groupId = $object['groupId'] ?? null;
        if (is_string($groupId) && $groupId !== '' && $ctx->allowsScoped($permission, 'queue', [$groupId])) {
            return true;
        }
        $assetIds = array_values(array_filter(is_array($object['assetIds'] ?? null) ? $object['assetIds'] : [], static fn ($id): bool => is_string($id) && $id !== ''));
        if ($assetIds !== [] && $ctx->allowsScoped($permission, 'ci', $assetIds)) {
            return true;
        }
        $userId = (string) ($ctx->user->id ?? '');
        return ($object['assigneeId'] ?? null) === $userId || ($object['reportedById'] ?? null) === $userId;
    }

    private static function majorPostAllowed($ctx, array $object): bool
    {
        if (empty($object['majorIncident']) || !empty($object['archived'])) {
            return false;
        }
        $canManage = $ctx->can('app:tiny_tickets:major_incidents.manage');
        $canUpdate = $ctx->can('app:tiny_tickets:tickets.update');
        if (!$canManage && !$canUpdate) {
            return false;
        }
        if ($canManage) {
            return true;
        }
        $assigned = array_values(array_filter([
            $object['incidentCommanderId'] ?? null,
            $object['commsLeadId'] ?? null,
            $object['scribeId'] ?? null,
        ], static fn ($id): bool => is_string($id) && $id !== ''));
        return in_array((string) ($ctx->user->id ?? ''), $assigned, true);
    }

    private static function serviceRequestReadAllowed($ctx, array $object): bool
    {
        if ($ctx->tenantCan('app:tiny_tickets:service_requests.viewAll')) {
            return true;
        }
        $userId = (string) ($ctx->user->id ?? '');
        if (self::serviceRequestIsOwner($ctx, $object)) {
            return true;
        }
        if (($object['assigneeId'] ?? null) !== null && ($object['assigneeId'] ?? null) === $userId) {
            return true;
        }
        $groupId = $object['supportGroupId'] ?? $object['groupId'] ?? null;
        if (is_string($groupId) && $groupId !== '') {
            $queuePerm = $ctx->tenantCan('app:tiny_tickets:service_requests.viewGroup')
                || $ctx->tenantCan('app:tiny_tickets:service_requests.manage');
            if ($queuePerm && in_array($groupId, $ctx->user->groupIds, true)) {
                return true;
            }
            $scopedQueues = $ctx->scopedQueueIds([
                'app:tiny_tickets:service_requests.viewGroup',
                'app:tiny_tickets:service_requests.manage',
            ]);
            if (in_array($groupId, $scopedQueues, true)) {
                return true;
            }
        }
        return false;
    }

    private static function serviceRequestIsOwner($ctx, array $object): bool
    {
        $userId = (string) ($ctx->user->id ?? '');
        $email = strtolower((string) ($ctx->user->email ?? ''));
        return ($object['requestedById'] ?? null) === $userId
            || (strtolower((string) ($object['requesterEmail'] ?? '')) !== '' && strtolower((string) ($object['requesterEmail'] ?? '')) === $email);
    }
}
