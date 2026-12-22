<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\ProblemDTO;

/** Core policy descriptors for problem management. */
final class ProblemPolicies
{
    public const ACCESS_OPERATIONS = [
        'read',
        'create',
        'update',
        'close',
        'upload_attachment',
        'delete_attachment',
    ];

    /** @return array<string, mixed> */
    public static function problemObject(ProblemDTO $problem): array
    {
        return [
            'id' => $problem->id,
            'tenantId' => $problem->tenantId,
            'status' => $problem->status,
            'archived' => $problem->archived,
            'ownerId' => $problem->ownerId,
            'supportGroupId' => $problem->supportGroupId,
            'groupId' => $problem->supportGroupId,
            'assetIds' => array_values($problem->assetIds),
            'createdById' => $problem->createdById,
        ];
    }

    /** @return array<string, mixed> */
    public static function problemPolicy(): array
    {
        $capability = static fn (array $permissions): array => [
            'permissions' => $permissions,
            'capabilityOnly' => true,
        ];
        $manage = $capability(['app:tiny_tickets:problems.manage']);
        $manage['skipTokenCheck'] = true;

        return [
            'appId' => 'tiny_tickets',
            'objectTypes' => [
                'problem' => [
                    'label' => 'Problem',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => $capability(['app:tiny_tickets:problems.viewAll', 'app:tiny_tickets:problems.create']),
                        'create' => $capability(['app:tiny_tickets:problems.create', 'app:tiny_tickets:problems.manage']),
                        'manage' => $manage,
                        'update' => $manage,
                        'close_capability' => $capability(['app:tiny_tickets:problems.close']),
                        'close' => $manage,
                        'upload_attachment' => $capability(['app:tiny_tickets:problems.manage', 'app:tiny_tickets:problems.create']),
                        'delete_attachment' => $capability(['app:tiny_tickets:problems.manage']),
                    ],
                    'constraints' => [
                        [
                            'operations' => ['update'],
                            'check' => static function ($ctx, $obj) {
                                if (!is_array($obj)) {
                                    return null;
                                }
                                $ok = !(bool) ($obj['archived'] ?? false)
                                    && !in_array((string) ($obj['status'] ?? ''), ['closed', 'cancelled'], true);
                                return $ok ? null : false;
                            },
                        ],
                        [
                            'operations' => ['close'],
                            'check' => static function ($ctx, $obj) {
                                if (!is_array($obj)) {
                                    return false;
                                }
                                $ok = !(bool) ($obj['archived'] ?? false)
                                    && $ctx->can('app:tiny_tickets:problems.close')
                                    && (string) ($obj['status'] ?? '') === 'resolved';
                                return $ok ? null : false;
                            },
                        ],
                    ],
                ],
            ],
        ];
    }
}
