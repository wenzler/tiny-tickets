<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\FeedbackDTO;
use TinyTickets\Dto\KnowledgeArticleDTO;
use TinyTickets\Dto\ServiceCatalogItemDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\WorkPlazaProductDTO;

/** Core policy descriptors for Work Plaza offerings, inventory, requests, incidents, approvals and help. */
final class WorkPlazaPolicies
{
    public const OFFERING_OPERATIONS = ['read', 'manage', 'own_manage', 'update'];
    public const PRODUCT_OPERATIONS = ['read', 'manage', 'update', 'remove'];
    public const REQUEST_OPERATIONS = ['read', 'create', 'message', 'cancel', 'reopen'];
    public const INCIDENT_OPERATIONS = ['read', 'reply'];
    public const APPROVAL_OPERATIONS = ['read', 'decide', 'delegate'];
    public const HELP_OPERATIONS = ['read', 'view_body'];
    public const FEEDBACK_OPERATIONS = ['read'];
    public const OVERVIEW_OPERATIONS = ['read'];
    public const CATEGORY_OPERATIONS = ['read'];
    public const ADMIN_OPERATIONS = ['read', 'manage'];

    /** @return array<string, mixed> */
    public static function offeringObject(ServiceCatalogItemDTO|array $item, ?bool $visible = null): array
    {
        if ($item instanceof ServiceCatalogItemDTO) {
            return [
                'id' => $item->id,
                'tenantId' => $item->tenantId,
                'ownerId' => $item->ownerId,
                'active' => $item->active,
                'visibility' => $item->visibility,
                'visible' => $visible ?? true,
            ];
        }
        return [
            'id' => (string) ($item['id'] ?? ''),
            'tenantId' => (string) ($item['tenantId'] ?? ''),
            'ownerId' => $item['ownerId'] ?? null,
            'active' => (bool) ($item['active'] ?? true),
            'visibility' => (string) ($item['visibility'] ?? 'public'),
            'visible' => $visible ?? (bool) ($item['visible'] ?? true),
        ];
    }

    /** @return array<string, mixed> */
    public static function productObject(WorkPlazaProductDTO $product): array
    {
        return [
            'id' => $product->id,
            'tenantId' => $product->tenantId,
            'userId' => $product->userId,
            'userEmail' => $product->userEmail,
            'status' => $product->status,
            'removalCatalogItemId' => $product->removalCatalogItemId,
        ];
    }

    /** @return array<string, mixed> */
    public static function requestObject(ServiceRequestDTO $request): array
    {
        return [
            'id' => $request->id,
            'tenantId' => $request->tenantId,
            'requesterEmail' => strtolower(trim((string) $request->requesterEmail)),
            'requestedById' => $request->requestedById,
            'status' => $request->status,
            'archived' => $request->archived,
        ];
    }

    /** @return array<string, mixed> */
    public static function incidentObject(TicketDTO $ticket): array
    {
        return [
            'id' => $ticket->id,
            'tenantId' => $ticket->tenantId,
            'requesterEmail' => strtolower(trim((string) ($ticket->requester->email ?? ''))),
            'status' => $ticket->status,
            'archived' => $ticket->archived,
            'replyReopens' => $ticket->isReopenable(),
        ];
    }

    /** @return array<string, mixed> */
    public static function feedbackObject(FeedbackDTO $feedback): array
    {
        return [
            'id' => $feedback->id,
            'tenantId' => $feedback->tenantId,
            'requesterEmail' => strtolower(trim((string) ($feedback->requesterEmail ?? '')),),
        ];
    }

    /** @return array<string, mixed> */
    public static function helpObject(KnowledgeArticleDTO $article, bool $detail = false): array
    {
        return [
            'id' => $article->id,
            'tenantId' => $article->tenantId,
            'status' => $article->status,
            'audience' => $article->audience,
            'archived' => $article->archivedAt !== null,
            'detail' => $detail,
        ];
    }

    /** @return array<string, mixed> */
    public static function approvalObject(array $approval = [], ?array $request = null): array
    {
        return [
            'id' => (string) ($approval['id'] ?? ''),
            'tenantId' => (string) ($approval['tenantId'] ?? ''),
            'status' => (string) ($approval['status'] ?? 'pending'),
            'parentStatus' => (string) ($request['status'] ?? ''),
            'parentArchived' => (bool) ($request['archived'] ?? false),
        ];
    }

    /** @return array<string, mixed> */
    public static function overviewObject(string $tenantId): array
    {
        return ['id' => 'overview', 'tenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function categoryObject(string $tenantId, string $id = 'categories'): array
    {
        return ['id' => $id, 'tenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function adminObject(string $tenantId, string $id = 'work_plaza_admin'): array
    {
        return ['id' => $id, 'tenantId' => $tenantId];
    }

    public static function requestOwned($ctx, array $object): bool
    {
        $email = strtolower(trim((string) ($ctx->user?->email ?? '')));
        return $email !== '' && strtolower(trim((string) ($object['requesterEmail'] ?? ''))) === $email;
    }

    public static function productVisible($ctx, array $object): bool
    {
        if (($ctx->can('app:work_plaza:products.manage') || $ctx->isMasterAdmin())) {
            return true;
        }
        if ($ctx->isActorless()) {
            return false;
        }
        if ((string) ($object['userId'] ?? '') === (string) ($ctx->user?->id ?? '')) {
            return true;
        }
        $email = strtolower(trim((string) ($ctx->user?->email ?? '')));
        return $email !== '' && strtolower(trim((string) ($object['userEmail'] ?? ''))) === $email;
    }

    public static function helpVisible($ctx, array $object, bool $detail = false): bool
    {
        if (($object['status'] ?? '') !== 'published' || !empty($object['archived']) || ($object['audience'] ?? '') !== 'end_user') {
            return false;
        }
        return true;
    }

    /** @return array<string, mixed> */
    public static function policy(): array
    {
        $cap = static fn (array $permissions): array => [
            'permissions' => array_values(array_unique($permissions)),
            'capabilityOnly' => true,
        ];
        $free = ['permissions' => [], 'skipTokenCheck' => true, 'scopeTypes' => []];
        $denyUnless = static fn (callable $check): callable => static function ($ctx, $obj) use ($check) {
            if (!is_array($obj)) {
                return false;
            }
            return $check($ctx, $obj) ? true : false;
        };
        $offeringRead = $denyUnless(static fn ($ctx, array $obj): bool => (bool) ($obj['visible'] ?? true));
        $offeringOwn = $denyUnless(static fn ($ctx, array $obj): bool => $ctx->user !== null && ($obj['ownerId'] ?? null) !== null && ($obj['ownerId'] ?? null) === $ctx->user->id);
        $offeringUpdate = $denyUnless(static fn ($ctx, array $obj): bool => $ctx->can('app:tiny_tickets:service_catalog.manage')
            || ($ctx->user !== null && $ctx->can('app:tiny_tickets:service_catalog.manageOwn') && ($obj['ownerId'] ?? null) === $ctx->user->id));
        $productRead = $denyUnless(static fn ($ctx, array $obj): bool => self::productVisible($ctx, $obj));
        $productRemove = $denyUnless(static function ($ctx, array $obj): bool {
            $own = self::productVisible($ctx, $obj) && ((string) ($obj['userId'] ?? '') === (string) ($ctx->user?->id ?? '')
                || (strtolower((string) ($obj['userEmail'] ?? '')) !== '' && strtolower((string) ($obj['userEmail'] ?? '')) === strtolower((string) ($ctx->user?->email ?? ''))));
            return $own && ($obj['status'] ?? '') === 'active'
                && trim((string) ($obj['removalCatalogItemId'] ?? '')) !== '';
        });
        $requestOwn = $denyUnless(static fn ($ctx, array $obj): bool => self::requestOwned($ctx, $obj));
        $requestWritable = $denyUnless(static fn ($ctx, array $obj): bool => self::requestOwned($ctx, $obj) && empty($obj['archived']));
        $incidentOwn = $denyUnless(static fn ($ctx, array $obj): bool => self::requestOwned($ctx, $obj));
        $incidentReply = $denyUnless(static function ($ctx, array $obj): bool {
            if (!self::requestOwned($ctx, $obj) || !empty($obj['archived']) || ($obj['status'] ?? '') === 'cancelled') {
                return false;
            }
            return $ctx->can('app:tiny_tickets:tickets.create') || $ctx->can('app:tiny_tickets:tickets.update');
        });
        $helpRead = $denyUnless(static fn ($ctx, array $obj): bool => self::helpVisible($ctx, $obj, false));
        $helpBody = $denyUnless(static fn ($ctx, array $obj): bool => self::helpVisible($ctx, $obj, true));
        $approvalRead = static fn ($ctx, $obj): bool => $ctx->canAny(['app:tiny_tickets:approvals.view', 'app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage']);
        $approvalDecide = static function ($ctx, $obj): bool {
            if (!is_array($obj) || !empty($obj['parentArchived']) || (string) ($obj['parentStatus'] ?? '') !== '' && (string) ($obj['parentStatus'] ?? '') !== 'new') {
                return false;
            }
            return $ctx->canAny(['app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage', 'app:tiny_tickets:service_requests.approve']);
        };

        $objectTypes = [
            'work_plaza_offering' => [
                'label' => 'Work Plaza offering',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $free,
                    'manage' => $cap(['app:tiny_tickets:service_catalog.manage']),
                    'own_manage' => $cap(['app:tiny_tickets:service_catalog.manageOwn']),
                    'update' => $cap(['app:tiny_tickets:service_catalog.manage', 'app:tiny_tickets:service_catalog.manageOwn']),
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $offeringRead],
                    ['operations' => ['own_manage'], 'check' => $offeringOwn],
                    ['operations' => ['update'], 'check' => $offeringUpdate],
                ],
                'roleGrants' => [
                    'app:work_plaza:offering_owner' => ['read', 'own_manage', 'update'],
                ],
            ],
            'work_plaza_product' => [
                'label' => 'Work Plaza product inventory entry',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $free,
                    'manage' => $cap(['app:work_plaza:products.manage']),
                    'update' => $cap(['app:work_plaza:products.manage']),
                    'remove' => $free,
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $productRead],
                    ['operations' => ['remove'], 'check' => $productRemove],
                ],
                'roleGrants' => [
                    'app:work_plaza:product_manager' => ['read', 'manage', 'update', 'remove'],
                ],
            ],
            'work_plaza_request' => [
                'label' => 'Work Plaza service request',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $free,
                    'create' => $cap(['app:tiny_tickets:service_requests.create', 'app:tiny_tickets:service_requests.manage']),
                    'message' => $free,
                    'cancel' => $free,
                    'reopen' => $free,
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $requestOwn],
                    ['operations' => ['message'], 'check' => $requestWritable],
                    ['operations' => ['cancel'], 'check' => static function ($ctx, $obj) {
                        if (!is_array($obj) || !self::requestOwned($ctx, $obj) || !empty($obj['archived'])) {
                            return false;
                        }
                        return !in_array((string) ($obj['status'] ?? ''), ['fulfilled', 'rejected', 'cancelled'], true) ? true : false;
                    }],
                    ['operations' => ['reopen'], 'check' => static function ($ctx, $obj) {
                        if (!is_array($obj) || !self::requestOwned($ctx, $obj) || !empty($obj['archived'])) {
                            return false;
                        }
                        return in_array((string) ($obj['status'] ?? ''), ['rejected', 'cancelled'], true) ? true : false;
                    }],
                ],
            ],
            'work_plaza_incident' => [
                'label' => 'Work Plaza portal incident',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $free,
                    'reply' => $cap(['app:tiny_tickets:tickets.create', 'app:tiny_tickets:tickets.update']),
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $incidentOwn],
                    ['operations' => ['reply'], 'check' => $incidentReply],
                ],
            ],
            'work_plaza_approval' => [
                'label' => 'Work Plaza approval decision',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $cap(['app:tiny_tickets:approvals.view', 'app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage']),
                    'decide' => $cap(['app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage', 'app:tiny_tickets:service_requests.approve']),
                    'delegate' => $cap(['app:tiny_tickets:approvals.view', 'app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage']),
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => static function ($ctx, $obj) use ($approvalRead) {
                        return is_array($obj) && $approvalRead($ctx, $obj) ? true : false;
                    }],
                    ['operations' => ['decide'], 'check' => static function ($ctx, $obj) use ($approvalDecide) {
                        return $approvalDecide($ctx, $obj) ? true : false;
                    }],
                ],
            ],
            'work_plaza_feedback' => [
                'label' => 'Work Plaza closure feedback',
                'allowMasterOverride' => true,
                'operations' => ['read' => $free],
                'constraints' => [['operations' => ['read'], 'check' => $denyUnless(static fn ($ctx, array $obj): bool => self::requestOwned($ctx, $obj))]],
            ],
            'work_plaza_help' => [
                'label' => 'Work Plaza published help article',
                'allowMasterOverride' => true,
                'operations' => ['read' => $free, 'view_body' => $free],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $helpRead],
                    ['operations' => ['view_body'], 'check' => $helpBody],
                ],
            ],
            'work_plaza_overview' => [
                'label' => 'Work Plaza overview',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $free,
                    'submit_request' => $cap(['app:tiny_tickets:service_requests.create', 'app:tiny_tickets:service_requests.manage']),
                    'view_approvals' => $cap(['app:tiny_tickets:approvals.view', 'app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage']),
                    'decide_approvals' => $cap(['app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage', 'app:tiny_tickets:service_requests.approve']),
                    'reply_incidents' => $cap(['app:tiny_tickets:tickets.create', 'app:tiny_tickets:tickets.update']),
                    'manage_products' => $cap(['app:work_plaza:products.manage']),
                ],
            ],
            'work_plaza_category' => [
                'label' => 'Work Plaza category',
                'allowMasterOverride' => true,
                'operations' => ['read' => $free],
            ],
            'work_plaza_admin' => [
                'label' => 'Work Plaza admin mail/profile route',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $cap(['core:admin.tenant', 'core:admin.mail']),
                    'manage' => $cap(['core:admin.tenant', 'core:admin.mail']),
                ],
            ],
        ];
        $aliases = ['offering' => 'work_plaza_offering', 'product' => 'work_plaza_product', 'plaza_request' => 'work_plaza_request', 'plaza_incident' => 'work_plaza_incident', 'plaza_approval' => 'work_plaza_approval', 'plaza_help' => 'work_plaza_help'];
        foreach ($aliases as $alias => $primary) {
            $objectTypes[$alias] = $objectTypes[$primary];
        }
        return ['appId' => 'work_plaza', 'objectTypes' => $objectTypes];
    }
}
