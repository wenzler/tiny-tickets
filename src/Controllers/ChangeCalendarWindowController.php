<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ChangeCalendarWindowService;

final class ChangeCalendarWindowController
{
    public function __construct(private readonly ChangeCalendarWindowService $windows, private readonly AuthService $auth)
    {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $activeOnly = ($request->queryString('activeOnly', '') ?? '') === '1';
        return Response::json(['data' => $this->windows->listApi($ctx, $activeOnly)]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $window = $this->windows->create($ctx, $request->json());
        return Response::json(['data' => $this->windows->toApi($window)], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $window = $this->windows->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->windows->toApi($window)]);
    }

    public function delete(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $this->windows->delete($ctx, (string) $params['id']);
        return Response::json(['data' => ['deleted' => true]]);
    }
}
