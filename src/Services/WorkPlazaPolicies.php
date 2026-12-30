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
    public const OVERVIEW_OPERATIONS = ['read', 'submit_request', 'view_approvals', 'decide_approvals', 'reply_incidents', 'manage_products'];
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
            'ownerId' => $product->ownerId ?? $product->userId,
            'ownerTeamId' => $product->ownerTeamId,
            'sharedWith' => $product->sharedWith,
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

    private static function allows($ctx, string $capability, array $legacy = []): bool
    {
        if ($legacy === []) {
            return $ctx->can($capability);
        }
        if (!$ctx->can($capability)) {
            return false;
        }
        foreach ($legacy as $permission) {
            if ($ctx->can($permission)) {
                return true;
            }
        }
        return false;
    }

    public static function productOwnerId(array $object): string
    {
        $ownerId = $object['ownerId'] ?? $object['userId'] ?? '';
        return is_scalar($ownerId) ? trim((string) $ownerId) : '';
    }

    public static function productOwns($ctx, array $object): bool
    {
        if ($ctx->user === null) {
            return false;
        }
        $ownerId = self::productOwnerId($object);
        if ($ownerId !== '' && $ownerId === (string) $ctx->user->id) {
            return true;
        }
        $email = strtolower(trim((string) ($object['userEmail'] ?? '')));
        return $email !== '' && $email === strtolower(trim((string) $ctx->user->email));
    }

    /** @param array<string,mixed> $object */
    public static function productManageAllowed($ctx, array $object): bool
    {
        if ($ctx->isMasterAdmin()) {
            return true;
        }
        $capability = 'app:work_plaza:products.manage';
        $ownerId = self::productOwnerId($object);
        $ownerTeamId = is_scalar($object['ownerTeamId'] ?? null) ? trim((string) $object['ownerTeamId']) : '';
        $sharedTeams = \TinyTickets\Support\ResourceOwnership::sharedTeams($object);
        foreach (($ctx->user?->assignments ?? []) as $assignment) {
            if (!$ctx->roleAllows($assignment->role, $capability)) {
                continue;
            }
            if (in_array($assignment->scopeType, ['tenant', 'all_tenants'], true)) {
                return true;
            }
            $scopeId = $assignment->scopeId;
            if ($scopeId === null || $scopeId === '') {
                continue;
            }
            if (in_array($assignment->scopeType, ['team', 'team_subtree'], true) && $ownerTeamId !== '' && $scopeId === $ownerTeamId) {
                return true;
            }
            if ($assignment->scopeType === 'owner' && $ownerId !== '' && $scopeId === $ownerId) {
                return true;
            }
            if ($assignment->scopeType === 'consuming_team' && in_array($scopeId, $sharedTeams, true) && $ctx->isTeamMember($scopeId)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $object */
    public static function productVisible($ctx, array $object): bool
    {
        if (self::productManageAllowed($ctx, $object)) {
            return true;
        }
        if ($ctx->isActorless()) {
            return false;
        }
        if (self::productOwns($ctx, $object)) {
            return true;
        }
        $sharedTeams = \TinyTickets\Support\ResourceOwnership::sharedTeams($object);
        if ($sharedTeams !== [] && self::allows($ctx, 'app:work_plaza:portal.read')) {
            foreach ($ctx->teamIds() as $teamId) {
                if (in_array($teamId, $sharedTeams, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @param array<string,mixed> $object */
    public static function productCanRemove($ctx, array $object): bool
    {
        return self::productOwns($ctx, $object)
            && ($object['status'] ?? '') === 'active'
            && trim((string) ($object['removalCatalogItemId'] ?? '')) !== ''
            && self::allows($ctx, 'app:work_plaza:products.remove', ['app:tiny_tickets:service_requests.create', 'app:tiny_tickets:service_requests.manage']);
    }

    /** @param array<string,mixed> $object */
    public static function requestOwn($ctx, array $object): bool
    {
        $email = strtolower(trim((string) ($ctx->user?->email ?? '')));
        return $email !== '' && strtolower(trim((string) ($object['requesterEmail'] ?? ''))) === $email;
    }

    public static function requestOwned($ctx, array $object): bool
    {
        return self::requestOwn($ctx, $object);
    }

    public static function helpVisible($ctx, array $object, bool $detail = false): bool
    {
        unset($ctx, $detail);
        return ($object['status'] ?? '') === 'published'
            && empty($object['archived'])
            && ($object['audience'] ?? '') === 'end_user';
    }

    /**
     * Direct domain access map for Work Plaza portal projections. Replaces the
     * legacy AuthorizationPolicyRegistry descriptors with the same own-scope,
     * product scope, approval-step, four-eyes and help visibility constraints.
     *
     * @param array<string,mixed> $object
     * @param string[] $operations
     * @return array<string,bool>
     */
    public static function accessMap($ctx, string $type, array $object, array $operations): array
    {
        $aliases = [
            'offering' => 'work_plaza_offering',
            'product' => 'work_plaza_product',
            'plaza_request' => 'work_plaza_request',
            'request' => 'work_plaza_request',
            'plaza_incident' => 'work_plaza_incident',
            'incident' => 'work_plaza_incident',
            'plaza_approval' => 'work_plaza_approval',
            'approval' => 'work_plaza_approval',
            'plaza_feedback' => 'work_plaza_feedback',
            'feedback' => 'work_plaza_feedback',
            'plaza_help' => 'work_plaza_help',
            'help' => 'work_plaza_help',
            'overview' => 'work_plaza_overview',
            'category' => 'work_plaza_category',
        ];
        $type = $aliases[strtolower(trim($type))] ?? strtolower(trim($type));
        $out = [];
        $portalRead = $ctx->can('app:work_plaza:portal.read');
        $requestSubmit = self::allows($ctx, 'app:work_plaza:request.submit', ['app:tiny_tickets:service_requests.create', 'app:tiny_tickets:service_requests.manage']);
        $requestManage = self::allows($ctx, 'app:work_plaza:request.manage', ['app:tiny_tickets:service_requests.create', 'app:tiny_tickets:service_requests.manage']);
        $incidentReply = self::allows($ctx, 'app:work_plaza:incidents.reply', ['app:tiny_tickets:tickets.create', 'app:tiny_tickets:tickets.update']);
        $approvalView = self::allows($ctx, 'app:work_plaza:approvals.view', ['app:tiny_tickets:approvals.view', 'app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage']);
        $approvalDecide = self::allows($ctx, 'app:work_plaza:approvals.decide', ['app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage', 'app:tiny_tickets:service_requests.approve']);
        $catalogueManage = self::allows($ctx, 'app:work_plaza:catalogue.manage', ['app:tiny_tickets:service_catalog.manage']);
        $catalogueOwn = self::allows($ctx, 'app:work_plaza:catalogue.manageOwn', ['app:tiny_tickets:service_catalog.manageOwn']);
        $ownRequest = self::requestOwn($ctx, $object);
        $requestWritable = $ownRequest && empty($object['archived']);
        $status = (string) ($object['status'] ?? '');
        $manageProducts = self::allows($ctx, 'app:work_plaza:products.manage');
        foreach ($operations as $operation) {
            $ok = match ($type) {
                'work_plaza_offering' => match ($operation) {
                    'read' => (bool) ($object['visible'] ?? true),
                    'manage' => $catalogueManage,
                    'own_manage' => $catalogueOwn && $ctx->user !== null && ($object['ownerId'] ?? null) !== null && ($object['ownerId'] ?? null) === $ctx->user->id,
                    'update' => $catalogueManage || ($catalogueOwn && $ctx->user !== null && ($object['ownerId'] ?? null) !== null && ($object['ownerId'] ?? null) === $ctx->user->id),
                    default => false,
                },
                'work_plaza_product' => match ($operation) {
                    'read' => self::productVisible($ctx, $object),
                    'manage', 'update' => self::productManageAllowed($ctx, $object),
                    'remove' => self::productCanRemove($ctx, $object),
                    default => false,
                },
                'work_plaza_request' => match ($operation) {
                    'read' => $portalRead && $ownRequest,
                    'create' => $requestSubmit,
                    'message' => $requestManage && $requestWritable,
                    'cancel' => $requestManage && $requestWritable && !in_array($status, ['fulfilled', 'rejected', 'cancelled'], true),
                    'reopen' => $requestManage && $requestWritable && in_array($status, ['rejected', 'cancelled'], true),
                    default => false,
                },
                'work_plaza_incident' => match ($operation) {
                    'read' => $ownRequest,
                    'reply' => $ownRequest && empty($object['archived']) && $status !== 'cancelled' && $incidentReply,
                    default => false,
                },
                'work_plaza_approval' => match ($operation) {
                    'read' => $approvalView,
                    'decide' => !empty($object) && empty($object['parentArchived']) && (($object['parentStatus'] ?? '') === '' || ($object['parentStatus'] ?? '') === 'new') && $approvalDecide,
                    'delegate' => $approvalView,
                    default => false,
                },
                'work_plaza_feedback' => $operation === 'read' ? $ownRequest : false,
                'work_plaza_help' => match ($operation) {
                    'read' => self::helpVisible($ctx, $object, false),
                    'view_body' => self::helpVisible($ctx, $object, true),
                    default => false,
                },
                'work_plaza_overview' => match ($operation) {
                    'read' => true,
                    'submit_request' => $requestSubmit,
                    'view_approvals' => $approvalView,
                    'decide_approvals' => $approvalDecide,
                    'reply_incidents' => $incidentReply,
                    'manage_products' => $manageProducts,
                    default => false,
                },
                'work_plaza_category' => $operation === 'read',
                'work_plaza_admin' => in_array($operation, ['read', 'manage'], true)
                    && ($ctx->tenantCan('core:admin.tenant') || $ctx->tenantCan('core:admin.mail') || $ctx->isMasterAdmin()),
                default => false,
            };
            $out[$operation] = (bool) $ok;
        }
        return $out;
    }
}
