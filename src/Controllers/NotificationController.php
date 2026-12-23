<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Contracts\OutboxRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\OutboxMessageDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\AuthorizationService;
use TinyTickets\Services\NotificationService;
use TinyTickets\Transformers\OutboxTransformer;

final class NotificationController
{
    public function __construct(
        private readonly OutboxRepositoryInterface $outbox,
        private readonly NotificationService $notifications,
        private readonly OutboxTransformer $transformer,
        private readonly AuthService $auth,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->requireReviewer();
        $offset = $request->queryInt('offset', 0, 0, 1_000_000);
        $limit = $request->queryInt('limit', 25, 1, 100);
        $sort = $request->queryString('sort', 'createdAt') ?? 'createdAt';
        $order = strtolower($request->queryString('order', 'desc') ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $search = $request->queryString('search', '');
        $result = $this->outbox->search(
            $ctx->tenant->id,
            $search !== null && $search !== '' ? $search : null,
            $sort,
            $order,
            $offset,
            $limit
        );
        $rows = array_map(fn (OutboxMessageDTO $m): array => $this->transformer->toApi($m), $result['items']);
        return Response::json(['total' => $result['total'], 'rows' => $rows]);
    }

    public function retry(Request $request, array $params): Response
    {
        $ctx = $this->requireReviewer();
        $message = $this->notifications->retry($ctx->tenant->id, (string) $params['id']);
        return Response::json(['data' => $this->transformer->toApi($message)]);
    }

    private function requireReviewer(): \TinyTickets\Dto\AuthContextDTO
    {
        $ctx = $this->auth->requireContext();
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_outbox', 'read')
            : $ctx->can('core:admin.notifications');
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to review the email outbox.');
        }
        return $ctx;
    }
}
