<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\MailAgentService;

final class MailAgentController
{
    public function __construct(
        private readonly MailAgentService $agents,
        private readonly AuthService $auth,
    ) {
    }

    public function queues(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => ['queues' => $this->agents->queues($ctx)]]);
    }

    public function lease(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->agents->lease($ctx, $request->json())]);
    }

    public function ack(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->agents->ack($ctx, (string) $params['id'], $request->json())]);
    }

    public function fail(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->agents->fail($ctx, (string) $params['id'], $request->json())]);
    }

    public function bounce(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->agents->bounce($ctx, $request->json())]);
    }

    public function heartbeat(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->agents->heartbeat($ctx, $request->json())]);
    }

    public function inbound(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->agents->inbound($ctx, $request->json())]);
    }

    public function agents(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $rows = $this->agents->agents($ctx);
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }
}
