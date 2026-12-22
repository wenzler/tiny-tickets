<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ImprovementActionService;

final class ImprovementActionController
{
    public function __construct(private readonly ImprovementActionService $actions, private readonly AuthService $auth)
    {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->actions->overview($ctx, $request->query)]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $action = $this->actions->create($ctx, $request->json());
        return Response::json(['data' => $this->actions->toApi($action, [], $ctx)], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $action = $this->actions->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->actions->toApi($action, [], $ctx)]);
    }

    public function delete(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $this->actions->delete($ctx, (string) $params['id']);
        return Response::json(['data' => ['deleted' => true]]);
    }
}
