<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\TicketService;

final class TicketController
{
    public function __construct(
        private readonly TicketService $tickets,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json($this->tickets->list($ctx, $request->query));
    }

    public function dashboard(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->tickets->dashboard($ctx)]);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->tickets->show($ctx, (string) $params['id'])]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->tickets->create($ctx, $request->json())], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->tickets->update($ctx, (string) $params['id'], $request->json())]);
    }

    public function addComment(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->tickets->addComment($ctx, (string) $params['id'], $request->json())], 201);
    }
}
