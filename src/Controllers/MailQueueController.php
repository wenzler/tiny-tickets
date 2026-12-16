<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\MailQueueDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\MailQueueService;

final class MailQueueController
{
    public function __construct(
        private readonly MailQueueService $queues,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $rows = array_map(static fn (MailQueueDTO $q): array => $q->toArray(), $this->queues->list($ctx));
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $queue = $this->queues->create($ctx, $request->json());
        return Response::json(['data' => $queue->toArray()], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $queue = $this->queues->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $queue->toArray()]);
    }
}
