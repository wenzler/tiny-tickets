<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\ViewDTO;

/** Core policy descriptors for shared and private saved views. */
final class ViewPolicies
{
    public const ACCESS_OPERATIONS = ['read', 'manage', 'create', 'update', 'delete'];

    /** @return array<string, mixed> */
    public static function viewObject(ViewDTO $view): array
    {
        return [
            'id' => $view->id,
            'tenantId' => $view->tenantId,
            'ownerId' => $view->ownerId,
            'visibility' => $view->visibility,
            'isDefault' => $view->isDefault,
        ];
    }

    /** @return array<string, mixed> */
    public static function viewPolicy(): array
    {
        $manage = [
            'permissions' => ['app:tiny_tickets:views.manage'],
            'capabilityOnly' => true,
            'skipTokenCheck' => true,
        ];
        $readAccess = static fn ($ctx, $obj): bool => is_array($obj)
            && ((string) ($obj['visibility'] ?? '') === 'shared'
                || (string) ($obj['ownerId'] ?? '') === (string) ($ctx->user->id ?? ''));
        $editConstraint = static function ($ctx, $obj) {
            $allowed = is_array($obj)
                && ($ctx->isMasterAdmin()
                    || (string) ($obj['ownerId'] ?? '') === (string) ($ctx->user->id ?? '')
                    || $ctx->can('core:admin.tenant'));
            return $allowed ? null : false;
        };

        return [
            'appId' => 'tiny_tickets',
            'objectTypes' => [
                'saved_view' => [
                    'label' => 'Saved view',
                    'allowMasterOverride' => true,
                    'operations' => [
                        'read' => [
                            'permissions' => [],
                            'skipTokenCheck' => true,
                        ],
                        'manage' => $manage,
                        'create' => $manage,
                        'update' => $manage,
                        'delete' => $manage,
                    ],
                    'ownership' => [
                        ['operations' => ['read'], 'matches' => $readAccess],
                    ],
                    'constraints' => [
                        ['operations' => ['update', 'delete'], 'check' => $editConstraint],
                    ],
                ],
            ],
        ];
    }
}
