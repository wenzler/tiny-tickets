<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\FeedbackDTO;
use TinyTickets\Dto\ImprovementActionDTO;
use TinyTickets\Dto\PirDTO;

/** Core policy descriptors for PIRs, feedback and continual improvement actions. */
final class ImprovementPolicies
{
    public const ACTION_ACCESS_OPERATIONS = [
        'read',
        'create',
        'create_from_governance',
        'update',
        'delete',
    ];

    public const PIR_ACCESS_OPERATIONS = ['read', 'create', 'update'];

    public const FEEDBACK_ACCESS_OPERATIONS = ['read'];

    /** @return array<string, mixed> */
    public static function actionObject(ImprovementActionDTO $action): array
    {
        return [
            'id' => $action->id,
            'tenantId' => $action->tenantId,
            'status' => $action->status,
            'sourceType' => $action->sourceType,
            'ownerId' => $action->ownerId,
            'createdById' => $action->createdById,
        ];
    }

    /** @return array<string, mixed> */
    public static function pirObject(PirDTO $pir): array
    {
        return [
            'id' => $pir->id,
            'tenantId' => $pir->tenantId,
            'status' => $pir->status,
            'ticketId' => $pir->ticketId,
            'facilitatorId' => $pir->facilitatorId,
            'createdById' => $pir->createdById,
        ];
    }

    /** @return array<string, mixed> */
    public static function feedbackObject(FeedbackDTO $feedback): array
    {
        return [
            'id' => $feedback->id,
            'tenantId' => $feedback->tenantId,
            'status' => $feedback->status,
            'ticketId' => $feedback->ticketId,
        ];
    }

    /** @return array<string, mixed> */
    public static function improvementPolicy(): array
    {
        $capability = static fn (array $permissions): array => [
            'permissions' => $permissions,
            'capabilityOnly' => true,
        ];
        $actionManage = $capability(['app:tiny_tickets:improvement.manage', 'app:tiny_tickets:tickets.viewAll']);
        $pirManage = $capability(['app:tiny_tickets:improvement.manage', 'app:tiny_tickets:problems.manage', 'app:tiny_tickets:tickets.viewAll']);
        $governanceCreate = $capability(['core:governance.manage', 'core:governance.review', 'app:tiny_tickets:improvement.manage']);
        $governanceCreate['skipTokenCheck'] = true;

        return [
            'appId' => 'tiny_tickets',
            'objectTypes' => [
                'improvement_action' => [
                    'label' => 'Improvement action',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $capability(['app:tiny_tickets:improvement.view', 'app:tiny_tickets:tickets.viewAll']),
                        'create' => $actionManage,
                        'create_from_governance' => $governanceCreate,
                        'update' => $actionManage,
                        'delete' => $actionManage,
                    ],
                ],
                'pir' => [
                    'label' => 'Post-incident review',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $capability(['app:tiny_tickets:improvement.view', 'app:tiny_tickets:problems.viewAll', 'app:tiny_tickets:tickets.viewAll']),
                        'create' => $pirManage,
                        'update' => $pirManage,
                    ],
                ],
                'feedback' => [
                    'label' => 'Post-closure feedback',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $capability(['app:tiny_tickets:improvement.view', 'app:tiny_tickets:tickets.viewAll']),
                    ],
                ],
            ],
        ];
    }
}
