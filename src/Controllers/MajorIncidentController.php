<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\MajorIncidentService;

final class MajorIncidentController
{
    public function __construct(
        private readonly MajorIncidentService $majorIncidents,
        private readonly AuthService $auth,
    ) {
    }

    public function panel(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->majorIncidents->panel($ctx, (string) $params['id'])]);
    }

    public function declare(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->majorIncidents->declare($ctx, (string) $params['id'], $request->json())]);
    }

    public function undeclare(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->majorIncidents->undeclare($ctx, (string) $params['id'])]);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->majorIncidents->updateCommand($ctx, (string) $params['id'], $request->json())]);
    }

    public function addUpdate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->majorIncidents->addUpdate($ctx, (string) $params['id'], $request->json())], 201);
    }

    public function linkChild(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->majorIncidents->linkChild($ctx, (string) $params['id'], $request->json())], 201);
    }

    public function unlinkChild(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->majorIncidents->unlinkChild($ctx, (string) $params['id'], (string) $params['childId'])]);
    }
}
