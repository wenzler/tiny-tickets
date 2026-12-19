<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\SlaCalendarService;

final class SlaCalendarController
{
    public function __construct(
        private readonly SlaCalendarService $calendars,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $activeOnly = ($request->queryString('activeOnly', '') ?? '') === '1';
        return Response::json(['data' => ['items' => $this->calendars->listApi($ctx, $activeOnly)]]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $calendar = $this->calendars->create($ctx, $request->json());
        return Response::json(['data' => $this->calendars->toApi($calendar, $ctx->tenant->id)], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $calendar = $this->calendars->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->calendars->toApi($calendar, $ctx->tenant->id)]);
    }

    public function delete(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $this->calendars->delete($ctx, (string) $params['id']);
        return Response::json(['data' => ['deleted' => true]]);
    }
}
