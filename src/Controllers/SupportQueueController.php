<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\SupportQueueService;

final class SupportQueueController
{
    public function __construct(private readonly SupportQueueService $queues, private readonly AuthService $auth)
    {
    }

    public function index(Request $request): Response
    {
        return Response::json(['data' => $this->queues->list($this->auth->requireContext())]);
    }

    public function update(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->queues->update($this->auth->requireContext(), (string) $params['id'], $request->json())]);
    }
}
