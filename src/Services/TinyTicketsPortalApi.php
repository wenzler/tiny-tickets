<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\ApprovalRepositoryInterface;
use TinyTickets\Contracts\FeedbackRepositoryInterface;
use TinyTickets\Contracts\KnowledgeRepositoryInterface;
use TinyTickets\Contracts\ServiceRequestRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\ApprovalDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\FeedbackDTO;
use TinyTickets\Dto\KnowledgeArticleDTO;
use TinyTickets\Dto\ServiceCatalogItemDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Tiny Tickets portal API provider for Work Plaza (and future portal consumers).
 *
 * This service owns the Tiny Tickets side of the cross-app boundary: every
 * public operation enforces Work Plaza's tenant grant scopes and then the
 * acting user's permissions plus own-scoped/portal-safe projections. Work Plaza
 * itself never receives repositories or domain services directly; its client
 * adapter consumes these operations through a standalone-ready interface.
 */
final class TinyTicketsPortalApi
{
    private const SAFE_REQUEST_EVENTS = [
        'service_request_created', 'service_request_approval_requested', 'service_request_approved',
        'service_request_rejected', 'service_request_started', 'service_request_fulfilled',
        'service_request_cancelled', 'service_request_reopened', 'service_request_message',
    ];

    public function __construct(
        private readonly TicketRepositoryInterface $tickets,
        private readonly TicketService $ticketService,
        private readonly ServiceRequestRepositoryInterface $serviceRequestsRepo,
        private readonly ServiceRequestService $serviceRequests,
        private readonly ServiceCatalogService $catalogue,
        private readonly ApprovalRepositoryInterface $approvalsRepo,
        private readonly ApprovalService $approvalService,
        private readonly FeedbackRepositoryInterface $feedbackRepo,
        private readonly FeedbackService $feedbackService,
        private readonly KnowledgeRepositoryInterface $knowledgeRepo,
        private readonly NotificationService $notifications,
        private readonly ItsmConfig $config,
        private readonly AppGrantService $grants,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?UserNotificationService $userNotifications = null,
        private readonly ?DomainEventPipeline $domainEvents = null,
    ) {
    }

    private function allows(AuthContextDTO $ctx, string $permission): bool
    {
        return $this->authorization !== null ? $this->authorization->allowsCapability($ctx, $permission) : $ctx->can($permission);
    }

    /** @param string[] $permissions */
    private function allowsAny(AuthContextDTO $ctx, array $permissions): bool
    {
        return $this->authorization !== null ? $this->authorization->allowsAnyCapability($ctx, $permissions) : $ctx->canAny($permissions);
    }

    private function accessMap(AuthContextDTO $ctx, string $type, array $object, array $operations): array
    {
        if ($this->authorization !== null) {
            return $this->authorization->accessMap($ctx, $type, $object, $operations);
        }
        return array_fill_keys($operations, false);
    }

    /** @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx, string $callingApp): array
    {
        $this->grants->authorize($ctx, $callingApp, AppGrantService::PROVIDER_TINY_TICKETS, [], 'overview');
        $effective = $this->grants->effectiveScopesForContext($ctx, $callingApp, AppGrantService::PROVIDER_TINY_TICKETS);
        $has = static fn (string $scope): bool => in_array($scope, $effective, true);
        $catalogue = $has('service_catalog:read') ? $this->catalogueItems($ctx) : [];
        $requests = $has('service_requests:read') ? $this->ownRequests($ctx) : [];
        $incidents = $has('incidents:read') ? $this->ownTickets($ctx) : [];
        $feedback = $has('feedback:read') ? $this->ownFeedback($ctx) : [];
        $help = $has('knowledge:read') ? $this->publishedHelp($ctx, []) : [];
        $canViewApprovals = $has('approvals:read') && $this->canViewApprovals($ctx);
        $approvalsCount = 0;
        if ($canViewApprovals) {
            try {
                $approvalsCount = $this->approvalService->inbox($ctx, ['service_request'])['total'];
            } catch (\Throwable) {
                $approvalsCount = 0;
            }
        }
        $openIncidentCount = 0;
        $active = $this->config->activeStatuses();
        foreach ($incidents as $incident) {
            if (in_array($incident->status, $active, true)) {
                $openIncidentCount++;
            }
        }
        $pendingFeedback = count(array_filter($feedback, static fn (array $row): bool => ($row['status'] ?? '') === 'pending' && empty($row['expired'])));
        return [
            'portal' => [
                'name' => 'Work Plaza',
                'tenantName' => $ctx->tenant->name,
                'brandColor' => $ctx->tenant->brandColor,
                'userName' => $ctx->user->name,
                'userEmail' => $ctx->user->email,
            ],
            'permissions' => $overviewPermissions = [
                'canSubmitRequests' => $has('service_requests:write') && $has('service_catalog:read')
                    && $this->allowsAny($ctx, ['app:tiny_tickets:service_requests.create', 'app:tiny_tickets:service_requests.manage']),
                'canViewApprovals' => $canViewApprovals,
                'canDecideApprovals' => $has('approvals:write') && $canViewApprovals
                    && $this->allowsAny($ctx, ['app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage', 'app:tiny_tickets:service_requests.approve']),
                'canReplyIncidents' => $has('incidents:write')
                    && $this->allowsAny($ctx, ['app:tiny_tickets:tickets.create', 'app:tiny_tickets:tickets.update']),
                'canManageProducts' => $this->allows($ctx, 'app:work_plaza:products.manage') || $ctx->isMasterAdmin(),
            ],
            'access' => [
                'read' => true,
                'submit_request' => $overviewPermissions['canSubmitRequests'],
                'view_approvals' => $overviewPermissions['canViewApprovals'],
                'decide_approvals' => $overviewPermissions['canDecideApprovals'],
                'reply_incidents' => $overviewPermissions['canReplyIncidents'],
                'manage_products' => $overviewPermissions['canManageProducts'],
            ],
            'counts' => [
                'offerings' => count($catalogue),
                'myRequests' => count($requests),
                'openIncidents' => $openIncidentCount,
                'pendingApprovals' => $approvalsCount,
                'feedback' => $pendingFeedback,
                'help' => count($help),
            ],
            'integration' => [
                'app' => $callingApp,
                'provider' => AppGrantService::PROVIDER_TINY_TICKETS,
                'scopes' => $effective,
            ],
        ];
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int,limit:int,offset:int} */
    public function catalogueList(AuthContextDTO $ctx, string $callingApp, array $params = []): array
    {
        $this->authorize($ctx, $callingApp, ['service_catalog:read'], 'catalogue.list');
        $items = $this->catalogueItems($ctx);
        $search = mb_strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
        $category = strtolower(trim((string) ($params['category'] ?? '')));
        $items = array_values(array_filter($items, static function (array $item) use ($search, $category): bool {
            if ($category !== '' && strtolower((string) ($item['category'] ?? '')) !== $category) {
                return false;
            }
            if ($search !== '' && !str_contains(mb_strtolower(($item['name'] ?? '') . ' ' . ($item['description'] ?? '') . ' ' . ($item['category'] ?? '')), $search)) {
                return false;
            }
            return true;
        }));
        usort($items, static function (array $a, array $b): int {
            $cmp = ((int) ($a['sortOrder'] ?? 100)) <=> ((int) ($b['sortOrder'] ?? 100));
            return $cmp !== 0 ? $cmp : strnatcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });
        $total = count($items);
        $limit = isset($params['limit']) && $params['limit'] !== '' && $params['limit'] !== null ? (int) $params['limit'] : 50;
        $limit = max(1, min(100, $limit));
        $offset = max(0, (int) ($params['offset'] ?? 0));
        return ['items' => array_slice($items, $offset, $limit), 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    /** @return array{items:array<int,array<string,mixed>>,total:int} */
    public function categories(AuthContextDTO $ctx, string $callingApp): array
    {
        $this->authorize($ctx, $callingApp, ['service_catalog:read'], 'catalogue.categories');
        $items = $this->catalogue->categories($ctx);
        return ['items' => $items, 'total' => count($items)];
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int,limit:int,offset:int} */
    public function ciReferences(AuthContextDTO $ctx, string $callingApp, array $params = []): array
    {
        $this->authorize($ctx, $callingApp, ['cmdb:reference'], 'cmdb.reference');
        return $this->catalogue->referenceableCis($ctx, $params);
    }

    /** @return array<int, array<string, mixed>> */
    private function catalogueItems(AuthContextDTO $ctx): array
    {
        $items = [];
        foreach ($this->catalogue->listForRequester($ctx) as $item) {
            $items[] = $this->safeCatalogueItem($item, $ctx);
        }
        return $items;
    }

    /** @return array<string, mixed> */
    public function catalogueShow(AuthContextDTO $ctx, string $callingApp, string $id): array
    {
        $this->authorize($ctx, $callingApp, ['service_catalog:read'], 'catalogue.show');
        foreach ($this->catalogue->listForRequester($ctx) as $item) {
            if (($item['id'] ?? '') === $id) {
                return $this->safeCatalogueItem($item, $ctx);
            }
        }
        throw HttpException::notFound('Offering not found or not available to you.', 'work_plaza_offering_not_found');
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function submitRequest(AuthContextDTO $ctx, string $callingApp, array $input): array
    {
        $this->authorize($ctx, $callingApp, ['service_requests:write', 'service_catalog:read'], 'request.create');
        $itemId = trim((string) ($input['catalogueItemId'] ?? ''));
        if ($itemId === '') {
            throw HttpException::validation(['catalogueItemId' => 'Select an offering from Work Plaza.']);
        }
        $payload = [
            'catalogueItemId' => $itemId,
            'formData' => is_array($input['formData'] ?? null) ? $input['formData'] : [],
        ];
        if (array_key_exists('productId', $input)) {
            $payload['productId'] = $input['productId'];
        }
        if (array_key_exists('productAction', $input)) {
            $payload['productAction'] = $input['productAction'];
        }
        $request = $this->serviceRequests->create($ctx, $payload);
        return $this->safeRequestDetail($ctx, $request);
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function requestList(AuthContextDTO $ctx, string $callingApp): array
    {
        $this->authorize($ctx, $callingApp, ['service_requests:read'], 'request.list');
        $rows = array_map(fn (ServiceRequestDTO $r): array => $this->safeRequestSummary($r, $ctx), $this->ownRequests($ctx));
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? '')));
        $counts = ['total' => count($rows)];
        foreach (['new', 'approved', 'in_progress', 'fulfilled', 'rejected', 'cancelled'] as $status) {
            $counts[$status] = count(array_filter($rows, static fn (array $row): bool => ($row['status'] ?? '') === $status));
        }
        return ['items' => $rows, 'counts' => $counts];
    }

    /** @return array<string, mixed> */
    public function requestShow(AuthContextDTO $ctx, string $callingApp, string $id): array
    {
        $this->authorize($ctx, $callingApp, ['service_requests:read'], 'request.show');
        $request = $this->ownRequestOrFail($ctx, $id);
        return $this->safeRequestDetail($ctx, $request);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function requestAction(AuthContextDTO $ctx, string $callingApp, string $id, array $input): array
    {
        $this->authorize($ctx, $callingApp, ['service_requests:write'], 'request.action');
        $request = $this->ownRequestOrFail($ctx, $id);
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        if (!in_array($action, ['cancel', 'reopen'], true)) {
            throw HttpException::validation(['action' => 'Select cancel or reopen.']);
        }
        $note = trim((string) ($input['reason'] ?? $input['note'] ?? ''));
        $updated = $this->serviceRequests->action($ctx, $request->id, ['action' => $action, 'reason' => $note, 'note' => $note]);
        return $this->safeRequestDetail($ctx, $updated);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function requestMessage(AuthContextDTO $ctx, string $callingApp, string $id, array $input): array
    {
        $this->authorize($ctx, $callingApp, ['service_requests:write'], 'request.message');
        $request = $this->ownRequestOrFail($ctx, $id);
        if ($request->archived) {
            throw HttpException::conflict('Archived service requests are read-only.', 'record_archived');
        }
        $body = is_string($input['body'] ?? null) ? trim((string) $input['body']) : '';
        $errors = [];
        if (mb_strlen($body) < 3 || mb_strlen($body) > 2000) {
            $errors['body'] = 'Enter a message between 3 and 2000 characters.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $eventId = Ids::new('evt');
        $request->events[] = new TimelineEventDTO(
            $eventId, 'service_request_message', $now, $ctx->user->id, $ctx->user->name,
            TimelineEventDTO::VISIBILITY_PUBLIC, 'Requester follow-up: ' . $body, ['visibility' => 'public', 'body' => $body]
        );
        $request->updatedAt = $now;
        $this->serviceRequestsRepo->save($request);
        foreach ($this->approvalsRepo->forParent($ctx->tenant->id, 'service_request', $request->id) as $approval) {
            if ($approval->status !== 'pending') {
                continue;
            }
            $actionHref = UserNotificationService::actionHrefFor('service_request', $request->id, true);
            if ($this->domainEvents !== null) {
                $this->domainEvents->notifyApprovalPending(
                    $ctx,
                    $approval,
                    $request->reference,
                    $actionHref,
                    $ctx->user->id,
                    $ctx->user->name,
                    'work_plaza',
                    [],
                    'service_request_follow_up',
                    'follow_up:' . $eventId
                );
            } elseif ($this->userNotifications !== null) {
                $this->userNotifications->notifyApprovalPending(
                    $ctx->tenant->id,
                    $approval,
                    $request->reference,
                    $actionHref,
                    $ctx->user->id,
                    $ctx->user->name,
                    'work_plaza',
                    [],
                    'service_request_follow_up',
                    'follow_up:' . $eventId
                );
            }
        }
        return $this->safeRequestDetail($ctx, $request);
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function incidentList(AuthContextDTO $ctx, string $callingApp): array
    {
        $this->authorize($ctx, $callingApp, ['incidents:read'], 'incident.list');
        $rows = array_map(fn (TicketDTO $ticket): array => $this->safeIncidentSummary($ticket, $ctx), $this->ownTickets($ctx));
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? '')));
        $counts = ['total' => count($rows), 'open' => 0];
        $active = $this->config->activeStatuses();
        foreach ($rows as $row) {
            if (in_array($row['status'] ?? '', $active, true)) {
                $counts['open']++;
            }
        }
        return ['items' => $rows, 'counts' => $counts];
    }

    /** @return array<string, mixed> */
    public function incidentShow(AuthContextDTO $ctx, string $callingApp, string $id): array
    {
        $this->authorize($ctx, $callingApp, ['incidents:read'], 'incident.show');
        return $this->safeIncidentDetail($this->ownTicketOrFail($ctx, $id), $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function incidentReply(AuthContextDTO $ctx, string $callingApp, string $id, array $input): array
    {
        $this->authorize($ctx, $callingApp, ['incidents:write'], 'incident.reply');
        if (!$this->allowsAny($ctx, ['app:tiny_tickets:tickets.create', 'app:tiny_tickets:tickets.update'])) {
            throw HttpException::forbidden('You do not have permission to reply to incidents.');
        }
        $ticket = $this->ownTicketOrFail($ctx, $id);
        $body = is_string($input['body'] ?? null) ? trim((string) $input['body']) : '';
        if (mb_strlen($body) < 2 || mb_strlen($body) > 5000) {
            throw HttpException::validation(['body' => 'Enter a reply between 2 and 5000 characters.']);
        }
        $this->ticketService->addComment($ctx, $ticket->id, ['body' => $body, 'visibility' => 'public', 'viaEmail' => false]);
        $fresh = $this->tickets->find($ctx->tenant->id, $ticket->id);
        if ($fresh === null) {
            throw HttpException::notFound('Incident not found.', 'ticket_not_found');
        }
        return $this->safeIncidentDetail($fresh, $ctx);
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function feedbackList(AuthContextDTO $ctx, string $callingApp): array
    {
        $this->authorize($ctx, $callingApp, ['feedback:read'], 'feedback.list');
        $rows = $this->ownFeedback($ctx);
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
        $pending = count(array_filter($rows, static fn (array $row): bool => ($row['status'] ?? '') === 'pending' && empty($row['expired'])));
        $submitted = count(array_filter($rows, static fn (array $row): bool => ($row['status'] ?? '') === 'submitted'));
        return ['items' => $rows, 'counts' => ['total' => count($rows), 'pending' => $pending, 'submitted' => $submitted]];
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function approvalInbox(AuthContextDTO $ctx, string $callingApp): array
    {
        $this->authorize($ctx, $callingApp, ['approvals:read'], 'approval.inbox');
        if (!$this->canViewApprovals($ctx)) {
            throw HttpException::forbidden('Manager approval inbox is not available to this account.');
        }
        $inbox = $this->approvalService->inbox($ctx, ['service_request']);
        $rows = [];
        foreach ($inbox['approvals'] as $approval) {
            $requestId = (string) ($approval['parentId'] ?? '');
            $request = $requestId !== '' ? $this->serviceRequestsRepo->find($ctx->tenant->id, $requestId) : null;
            $approvalRow = $approval;
            $approvalRow['access'] = $this->accessMap($ctx, 'work_plaza_approval', WorkPlazaPolicies::approvalObject($approval, $request?->toArray()), WorkPlazaPolicies::APPROVAL_OPERATIONS);
            $rows[] = [
                'approval' => $approvalRow,
                'request' => $request !== null ? $this->safeRequestSummary($request, $ctx) : null,
            ];
        }
        return ['items' => $rows, 'counts' => ['total' => count($rows)]];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function decideApproval(AuthContextDTO $ctx, string $callingApp, string $approvalId, array $input): array
    {
        $this->authorize($ctx, $callingApp, ['approvals:write'], 'approval.decide');
        if (!$this->canViewApprovals($ctx)) {
            throw HttpException::forbidden('Manager approval inbox is not available to this account.');
        }
        $action = strtolower(trim((string) ($input['action'] ?? 'approve')));
        if (!in_array($action, ['approve', 'reject', 'delegate'], true)) {
            throw HttpException::validation(['action' => 'Select approve, reject or delegate.']);
        }
        $approvalBefore = $this->approvalsRepo->find($ctx->tenant->id, $approvalId);
        if ($approvalBefore === null) {
            throw HttpException::notFound('Approval not found.', 'approval_not_found');
        }
        if (!in_array($action, ['approve', 'reject', 'delegate'], true)) {
            throw HttpException::validation(['action' => 'Select approve, reject or delegate.']);
        }
        if (!in_array($action, ['delegate'], true) && !$this->allowsAny($ctx, ['app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage', 'app:tiny_tickets:service_requests.approve'])) {
            throw HttpException::forbidden('You do not have permission to decide approvals.');
        }
        $parentRequest = null;
        if ($approvalBefore->parentType === 'service_request') {
            $parentRequest = $this->serviceRequestsRepo->find($ctx->tenant->id, $approvalBefore->parentId);
            if ($parentRequest === null) {
                throw HttpException::notFound('Service request not found.', 'service_request_not_found');
            }
            if ($parentRequest->archived) {
                throw HttpException::conflict('Archived service requests are read-only.', 'record_archived');
            }
            if ($parentRequest->status !== 'new') {
                throw HttpException::conflict('Only service requests awaiting approval can be decided.', 'service_request_invalid_transition');
            }
        }
        $decisionInput = ['action' => $action, 'note' => trim((string) ($input['note'] ?? $input['reason'] ?? ''))];
        if ($action === 'delegate') {
            $decisionInput['userId'] = trim((string) ($input['userId'] ?? ''));
        }
        $result = $this->approvalService->decide($ctx, $approvalId, $decisionInput);
        $approval = $result['approval'];
        $parent = $result['parent'];
        $request = $parentRequest;
        if (($parent['type'] ?? '') === 'service_request' && in_array((string) ($approval['status'] ?? ''), ['approved', 'rejected'], true)) {
            try {
                $request = $this->serviceRequests->applyApprovalDecision($ctx, (string) $parent['id'], (string) $approval['status'], (string) ($decisionInput['note'] ?? ''));
            } catch (\Throwable $e) {
                // Restore the approval chain if applying the parent decision fails.
                $this->approvalsRepo->save($approvalBefore);
                throw $e;
            }
            $approved = $approval['status'] === 'approved';
            $this->notifications->queueServiceRequestUpdate(
                $ctx->tenant,
                $request,
                'service_request_decided',
                $approved ? 'Service request approved' : 'Service request rejected',
                $approved
                    ? sprintf('Your service request %s has been approved and will move to fulfilment.', $request->reference)
                    : sprintf('Your service request %s was not approved.', $request->reference),
                $approved ? null : (string) ($decisionInput['note'] ?? ''),
                $approved ? 'Approved' : 'Rejected'
            );
        } elseif ($parentRequest === null) {
            $request = $this->serviceRequestsRepo->find($ctx->tenant->id, (string) ($parent['id'] ?? ''));
        }
        return [
            'approval' => $approval,
            'request' => $request !== null ? $this->safeRequestSummary($request, $ctx) : null,
        ];
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function helpList(AuthContextDTO $ctx, string $callingApp, array $params = []): array
    {
        $this->authorize($ctx, $callingApp, ['knowledge:read'], 'help.list');
        $items = $this->publishedHelp($ctx, $params);
        return ['items' => $items, 'counts' => ['total' => count($items)]];
    }

    /** @return array<string, mixed> */
    public function helpShow(AuthContextDTO $ctx, string $callingApp, string $id): array
    {
        $this->authorize($ctx, $callingApp, ['knowledge:read'], 'help.show');
        $article = $this->knowledgeRepo->find($ctx->tenant->id, $id);
        if ($article === null || $article->status !== 'published' || $article->archivedAt !== null || $article->audience !== 'end_user') {
            throw HttpException::notFound('Help article not found.', 'work_plaza_help_not_found');
        }
        return $this->safeHelpArticle($article, true, $ctx);
    }

    /** @return array<string, mixed> */
    private function safeCatalogueItem(array $item, ?AuthContextDTO $ctx = null): array
    {
        $row = [
            'id' => (string) ($item['id'] ?? ''),
            'name' => (string) ($item['name'] ?? ''),
            'code' => (string) ($item['code'] ?? ''),
            'description' => (string) ($item['description'] ?? ''),
            'category' => (string) ($item['category'] ?? 'other'),
            'icon' => (string) ($item['icon'] ?? 'bi-box-seam'),
            'color' => (string) ($item['color'] ?? 'primary'),
            'sortOrder' => (int) ($item['sortOrder'] ?? 100),
            'version' => (int) ($item['version'] ?? 1),
            'formFields' => is_array($item['formFields'] ?? null) ? $item['formFields'] : [],
            'cost' => $item['cost'] ?? null,
            'currency' => $item['currency'] ?? null,
            'billingModel' => (string) ($item['billingModel'] ?? 'one_time'),
            'pricing' => is_array($item['pricing'] ?? null) ? $item['pricing'] : [],
            'quantityField' => $item['quantityField'] ?? null,
            'productKey' => $item['productKey'] ?? null,
            'approvalRequired' => (bool) ($item['approvalRequired'] ?? false),
            'approverType' => (string) ($item['approverType'] ?? 'none'),
            'fulfilmentDurationMinutes' => $item['fulfilmentDurationMinutes'] ?? null,
        ];
        if ($ctx !== null) {
            $row['access'] = $this->accessMap($ctx, 'work_plaza_offering', WorkPlazaPolicies::offeringObject($item, true), WorkPlazaPolicies::OFFERING_OPERATIONS);
        }
        return $row;
    }

    /** @return ServiceRequestDTO[] */
    private function ownRequests(AuthContextDTO $ctx): array
    {
        $email = strtolower($ctx->user->email);
        return array_values(array_filter(
            $this->serviceRequestsRepo->forTenant($ctx->tenant->id),
            static fn (ServiceRequestDTO $r): bool => strtolower($r->requesterEmail) === $email
        ));
    }

    private function ownRequestOrFail(AuthContextDTO $ctx, string $id): ServiceRequestDTO
    {
        $request = $this->serviceRequestsRepo->find($ctx->tenant->id, $id);
        if ($request === null || strtolower($request->requesterEmail) !== strtolower($ctx->user->email)) {
            throw HttpException::notFound('Service request not found.', 'service_request_not_found');
        }
        return $request;
    }

    /** @return TicketDTO[] */
    private function ownTickets(AuthContextDTO $ctx): array
    {
        $email = strtolower($ctx->user->email);
        return array_values(array_filter(
            $this->tickets->forTenant($ctx->tenant->id),
            static fn (TicketDTO $t): bool => !$t->archived && strtolower($t->requester->email) === $email
        ));
    }

    private function ownTicketOrFail(AuthContextDTO $ctx, string $id): TicketDTO
    {
        $ticket = $this->tickets->find($ctx->tenant->id, $id);
        if ($ticket === null || strtolower($ticket->requester->email) !== strtolower($ctx->user->email)) {
            throw HttpException::notFound('Incident not found.', 'ticket_not_found');
        }
        return $ticket;
    }

    private function requestStatusLabel(ServiceRequestDTO $request, bool $approvalPending): string
    {
        return match ($request->status) {
            'new' => $approvalPending ? 'Awaiting approval' : 'Submitted',
            'approved' => 'Approved',
            'in_progress' => 'In progress',
            'fulfilled' => 'Fulfilled',
            'rejected' => 'Rejected',
            'cancelled' => 'Cancelled',
            default => ucfirst(str_replace('_', ' ', $request->status)),
        };
    }

    /** @return array{0: bool, 1: string} */
    private function approvalState(ServiceRequestDTO $request): array
    {
        $approvals = $this->approvalsRepo->forParent($request->tenantId, 'service_request', $request->id);
        $pending = false;
        $latestStatus = 'none';
        foreach ($approvals as $approval) {
            if ($approval->status === 'pending') {
                $pending = true;
            }
            if (in_array($approval->status, ['approved', 'rejected'], true)) {
                $latestStatus = $approval->status;
            }
        }
        if ($pending) {
            $latestStatus = 'pending';
        }
        return [$pending, $latestStatus];
    }

    /** @return array<string, mixed> */
    private function safeRequestSummary(ServiceRequestDTO $request, ?AuthContextDTO $ctx = null): array
    {
        [$approvalPending, $approvalStatus] = $this->approvalState($request);
        $row = [
            'id' => $request->id,
            'reference' => $request->reference,
            'title' => $request->title,
            'description' => $request->description,
            'status' => $request->status,
            'priority' => $request->priority,
            'catalogueItemName' => $request->catalogueItemName ?? $request->catalogItem,
            'estimatedCost' => $request->estimatedCost,
            'currency' => $request->currency,
            'pricing' => $request->pricing,
            'billingModel' => $request->billingModel,
            'quantity' => $request->quantity,
            'productKey' => $request->productKey,
            'productId' => $request->productId,
            'productAction' => $request->productAction,
            'requesterName' => $request->requesterName,
            'requesterEmail' => $request->requesterEmail,
            'approvalPending' => $approvalPending,
            'approvalStatus' => $approvalStatus,
            'createdAt' => $request->createdAt,
            'updatedAt' => $request->updatedAt,
            'fulfilledAt' => $request->fulfilledAt,
            'cancelledAt' => $request->cancelledAt,
            'archived' => $request->archived,
        ];
        if (in_array($request->status, ['rejected', 'cancelled'], true) && $request->decisionNote !== '') {
            $row['decisionNote'] = $request->decisionNote;
        }
        if ($ctx !== null) {
            $row['access'] = $this->accessMap($ctx, 'work_plaza_request', WorkPlazaPolicies::requestObject($request), WorkPlazaPolicies::REQUEST_OPERATIONS);
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function safeRequestDetail(AuthContextDTO $ctx, ServiceRequestDTO $request): array
    {
        $row = $this->safeRequestSummary($request, $ctx);
        $row['formData'] = $request->formData;
        $row['approvalRequired'] = (bool) ($request->approvalPolicy['required'] ?? false);
        $events = [];
        foreach ($request->events as $event) {
            if (!in_array($event->type, self::SAFE_REQUEST_EVENTS, true)) {
                continue;
            }
            $events[] = [
                'id' => $event->id,
                'type' => $event->type,
                'at' => $event->at,
                'actorName' => $event->actorName,
                'message' => $event->message,
                'meta' => $event->meta,
            ];
        }
        usort($events, static fn (array $a, array $b): int => strcmp((string) ($a['at'] ?? ''), (string) ($b['at'] ?? '')));
        $row['events'] = $events;
        $row['permissions'] = [
            'canCancel' => !$request->archived && !in_array($request->status, ['fulfilled', 'rejected', 'cancelled'], true),
            'canReopen' => !$request->archived && in_array($request->status, ['rejected', 'cancelled'], true),
            'canMessage' => !$request->archived,
        ];
        $row['access'] = $this->accessMap($ctx, 'work_plaza_request', WorkPlazaPolicies::requestObject($request), WorkPlazaPolicies::REQUEST_OPERATIONS);
        return $row;
    }

    /** @return array<string, mixed> */
    private function safeIncidentSummary(TicketDTO $ticket, ?AuthContextDTO $ctx = null): array
    {
        $row = [
            'id' => $ticket->id,
            'number' => $ticket->number,
            'title' => $ticket->title,
            'status' => $ticket->status,
            'priority' => $ticket->priority,
            'createdAt' => $ticket->createdAt,
            'updatedAt' => $ticket->updatedAt,
            'resolvedAt' => $ticket->resolvedAt,
            'closedAt' => $ticket->closedAt,
            'expectedResponseAt' => $ticket->sla->firstResponseAt === null ? $ticket->sla->responseDueAt : null,
            'expectedResolutionAt' => $ticket->resolvedAt === null ? $ticket->sla->resolutionDueAt : null,
            'replyReopens' => $ticket->isReopenable(),
        ];
        if ($ctx !== null) {
            $row['access'] = $this->accessMap($ctx, 'work_plaza_incident', WorkPlazaPolicies::incidentObject($ticket), WorkPlazaPolicies::INCIDENT_OPERATIONS);
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function safeIncidentDetail(TicketDTO $ticket, ?AuthContextDTO $ctx = null): array
    {
        $row = $this->safeIncidentSummary($ticket, $ctx);
        $row['description'] = $ticket->description;
        $row['requesterName'] = $ticket->requester->name;
        $row['requesterEmail'] = $ticket->requester->email;
        $timeline = [];
        foreach ($ticket->comments as $comment) {
            if ($comment->isInternal()) {
                continue;
            }
            $timeline[] = [
                'id' => $comment->id, 'kind' => 'reply', 'at' => $comment->createdAt,
                'authorName' => $comment->authorName, 'body' => $comment->body, 'message' => null,
            ];
        }
        foreach ($ticket->events as $event) {
            if ($event->visibility !== TimelineEventDTO::VISIBILITY_PUBLIC || $event->type === 'comment_added') {
                continue;
            }
            $timeline[] = [
                'id' => $event->id, 'kind' => 'event', 'type' => $event->type, 'at' => $event->at,
                'authorName' => $event->actorName, 'body' => null, 'message' => $event->message,
                'meta' => $event->meta,
            ];
        }
        usort($timeline, static fn (array $a, array $b): int => strcmp((string) ($a['at'] ?? ''), (string) ($b['at'] ?? '')));
        $row['timeline'] = $timeline;
        $row['replyReopens'] = $ticket->isReopenable();
        $row['permissions'] = [
            'canReply' => !$ticket->archived && $ticket->status !== 'cancelled',
            'replyReopens' => $ticket->isReopenable(),
        ];
        if ($ctx !== null) {
            $row['access'] = $this->accessMap($ctx, 'work_plaza_incident', WorkPlazaPolicies::incidentObject($ticket), WorkPlazaPolicies::INCIDENT_OPERATIONS);
        }
        $feedback = $this->feedbackService->forTicket($ticket->tenantId, $ticket->id);
        $row['feedback'] = $feedback !== null ? $this->safeFeedback($feedback, $ctx) : null;
        return $row;
    }

    /** @return array<int, array<string, mixed>> */
    private function ownFeedback(AuthContextDTO $ctx): array
    {
        $email = strtolower($ctx->user->email);
        $rows = [];
        foreach ($this->feedbackRepo->forTenant($ctx->tenant->id) as $feedback) {
            $ticket = $this->tickets->find($ctx->tenant->id, $feedback->ticketId);
            if ($ticket === null || strtolower($ticket->requester->email) !== $email) {
                continue;
            }
            $rows[] = $this->safeFeedback($feedback, $ctx);
        }
        return $rows;
    }

    /** @return array<string, mixed> */
    private function safeFeedback(FeedbackDTO $feedback, ?AuthContextDTO $ctx = null): array
    {
        $expired = $feedback->status === 'pending' && $feedback->expiresAt !== '' && Dates::isPast($feedback->expiresAt);
        $url = null;
        if ($feedback->status === 'pending' && !$expired) {
            $url = '#/feedback?token=' . rawurlencode($this->feedbackService->tokenFor($feedback));
        }
        $row = [
            'id' => $feedback->id,
            'ticketId' => $feedback->ticketId,
            'ticketNumber' => $feedback->ticketNumber,
            'ticketTitle' => $feedback->ticketTitle,
            'status' => $feedback->status,
            'score' => $feedback->score,
            'resolved' => $feedback->resolved,
            'comment' => $feedback->comment,
            'submittedAt' => $feedback->submittedAt,
            'expiresAt' => $feedback->expiresAt,
            'expired' => $expired,
            'url' => $url,
            'createdAt' => $feedback->createdAt,
        ];
        if ($ctx !== null) {
            $row['access'] = $this->accessMap($ctx, 'work_plaza_feedback', WorkPlazaPolicies::feedbackObject($feedback) + ['requesterEmail' => strtolower((string) $ctx->user->email)], WorkPlazaPolicies::FEEDBACK_OPERATIONS);
        }
        return $row;
    }

    /** @return array<int, array<string, mixed>> */
    private function publishedHelp(AuthContextDTO $ctx, array $params): array
    {
        $search = mb_strtolower(trim((string) ($params['search'] ?? '')));
        $rows = [];
        foreach ($this->knowledgeRepo->forTenant($ctx->tenant->id) as $article) {
            if ($article->status !== 'published' || $article->archivedAt !== null || $article->audience !== 'end_user') {
                continue;
            }
            if ($search !== '' && !str_contains(mb_strtolower($article->title . ' ' . $article->summary . ' ' . $article->body . ' ' . implode(' ', $article->tags)), $search)) {
                continue;
            }
            $rows[] = $this->safeHelpArticle($article, false, $ctx);
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? '')));
        return $rows;
    }

    /** @return array<string, mixed> */
    private function safeHelpArticle(KnowledgeArticleDTO $article, bool $detail, ?AuthContextDTO $ctx = null): array
    {
        $row = [
            'id' => $article->id,
            'reference' => $article->reference,
            'title' => $article->title,
            'summary' => $article->summary,
            'category' => $article->category,
            'audience' => $article->audience,
            'tags' => $article->tags,
            'publishedAt' => $article->publishedAt,
            'updatedAt' => $article->updatedAt,
        ];
        if ($detail) {
            $row['body'] = $article->body;
        }
        if ($ctx !== null) {
            $row['access'] = $this->accessMap($ctx, 'work_plaza_help', WorkPlazaPolicies::helpObject($article, $detail), WorkPlazaPolicies::HELP_OPERATIONS);
        }
        return $row;
    }

    /** @param string[] $scopes */
    private function authorize(AuthContextDTO $ctx, string $callingApp, array $scopes, string $action): void
    {
        $this->grants->authorize($ctx, $callingApp, AppGrantService::PROVIDER_TINY_TICKETS, $scopes, $action);
    }

    private function canViewApprovals(AuthContextDTO $ctx): bool
    {
        return $this->allowsAny($ctx, [
            'app:tiny_tickets:approvals.view', 'app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage',
        ]);
    }
}
